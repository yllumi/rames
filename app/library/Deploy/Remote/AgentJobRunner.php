<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Agent\AgentAppProjection;
use app\library\Agent\AgentError;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Update\AgentVersionGate;
use RuntimeException;

/**
 * Job async di agent: `POST /jobs` → polling `GET /jobs/{id}` +
 * `GET /jobs/{id}/log?offset=N`, lalu penarikan state eksekusi app.
 *
 * Hasil pemecahan `AgentDeployer` (facade `app\library\Deploy\AgentDeployer`).
 * Offset log mulai dari `log_offset` respons `POST /jobs` dan maju hanya sampai
 * newline terakhir, sehingga baris diteruskan tepat sekali. `postJob()` dan
 * `pollJob()` publik karena dipakai {@see AgentBackupOps} (job `restore_archived`).
 */
final class AgentJobRunner extends AgentService
{
    /** Interval polling default (ms) — cukup responsif, hemat panggilan HTTP. */
    public const DEFAULT_POLL_INTERVAL_MS = 1000;

    /** Batas bawah/atas interval polling (ms) — menahan nilai absurd dari pemanggil. */
    public const MIN_POLL_INTERVAL_MS = 50;
    public const MAX_POLL_INTERVAL_MS = 30000;

    /** Batas kegagalan polling **berturut-turut** sebelum job dianggap gagal. */
    public const MAX_POLL_FAILURES = 5;

    /** Batas total waktu satu job (detik) bila config tidak tersedia. */
    public const DEFAULT_TIMEOUT_SECONDS = 600;

    /** Galat polling job yang dianggap sementara (boleh diulang). */
    private const TRANSIENT_REASONS = [AgentError::UNREACHABLE, AgentError::SERVER_ERROR];

    /**
     * Galat sementara saat **memantau** job tingkat server: transien biasa plus
     * `not_found` (agen di-recreate saat `self_update`, rekaman job lama lenyap).
     * Sengaja beda dari `TRANSIENT_REASONS` — pada loop tunggu job sinkron
     * `not_found` tetap permanen.
     */
    private const JOB_POLL_TRANSIENT_REASONS = [
        AgentError::UNREACHABLE,
        AgentError::SERVER_ERROR,
        AgentError::NOT_FOUND,
    ];

    /** Field state eksekusi yang ditarik dari agent (satu sumber proyeksi agent). */
    private const PULL_FIELDS = AgentAppProjection::EXECUTION;

    /**
     * Op job yang membawa artefak app (compose/deploy key/template/override port)
     * di payloadnya.
     *
     * @var array<int,string>
     */
    private const ARTIFACT_OPS = ['deploy', 'rebuild', 'rollback', 'switch_branch', 'apply', 'apply_ports'];

    /** Kirim job ke agent, tunggu `done`/`error` (polling status + log), lalu tarik state eksekusi. */
    public function runJob(string $op, array $app, ?callable $logger, array $payload = [], bool $pullState = true): array
    {
        // Gerbang versi/kapabilitas control plane (F4 lanjutan) — fail-fast
        // SEBELUM efek samping apa pun. Bila agen sudah pernah melaporkan
        // `capabilities` dan op ini tidak ada di daftar itu, op ditolak
        // `unsupported` dengan pesan jelas; agen yang belum pernah melaporkan
        // (capabilities kosong) tidak ditolak di sini — keputusan akhir di agen.
        AgentVersionGate::assertCompatible($this->ctx->server, $op);

        // Op yang menulis vhost di agent (deploy & turunannya) ikut memakai
        // aturan F2 §5: app ber-subdomain bawaan di server agent tanpa `domain`
        // akan menulis config dengan domain yang salah ⇒ tolak lebih awal.
        if (in_array($op, self::ARTIFACT_OPS, true)) {
            AgentNginxSslOps::assertDomainBase($this->ctx->server, $app);
        }

        $appId = $this->appId($app);
        $body = $payload;
        $body['op'] = $op;
        $body['app'] = $app;

        // Artefak app (file compose / deploy key / template) DIKIRIM bersama job:
        // agent tidak bisa meregenerasinya dari metadata (plan §4.3). Gagal
        // memaketkan ⇒ job tidak dikirim sama sekali (jangan mengirim job yang
        // pasti gagal di tengah).
        if (in_array($op, self::ARTIFACT_OPS, true)) {
            $body['artifacts'] = $this->packArtifacts($op, $app);
        }

        $data = $this->ctx->client->post('/jobs', $body);
        $jobId = trim((string) ($data['job_id'] ?? $data['data']['job_id'] ?? ''));
        if (preg_match(AgentContext::ID_PATTERN, $jobId) !== 1) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan `job_id` yang valid untuk op `' . $op . '`.'
            );
        }

        $offset = $this->initialOffset($data, $appId, $logger);
        if ($logger !== null) {
            $logger('agent', "Job `{$op}` dikirim ke {$this->label()} (job {$jobId}).");
        }

        $this->pollJob($jobId, $op, $offset, $logger);

        if (!$pullState) {
            return $app;
        }

        // State eksekusi milik agent (plan §4.3) — best-effort: job sudah sukses,
        // kegagalan menarik salinannya tidak boleh menggagalkan deploy.
        return $this->mergeExecutionState($app, $logger);
    }

    /** Jalankan op data (backup/restore/dump) sebagai job agent; kembalikan ringkasan rekaman job. */
    public function dataJob(string $op, array $app, ?callable $logger, array $payload): array
    {
        $appId = $this->appId($app);
        $body = $payload;
        $body['op'] = $op;
        $body['app'] = $app;

        $data = $this->ctx->client->post('/jobs', $body);
        $jobId = trim((string) ($data['job_id'] ?? $data['data']['job_id'] ?? ''));
        if (preg_match(AgentContext::ID_PATTERN, $jobId) !== 1) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan `job_id` yang valid untuk op `' . $op . '`.'
            );
        }

        $offset = $this->initialOffset($data, $appId, $logger);
        if ($logger !== null) {
            $logger('agent', "Job `{$op}` dikirim ke {$this->label()} (job {$jobId}).");
        }

        $job = $this->pollJob($jobId, $op, $offset, $logger);

        return [
            'status' => 'done',
            'message' => trim((string) ($job['message'] ?? '')),
            // Hasil mesin opsional (mis. daftar snapshot migrasi). Rekaman job
            // sudah diredaksi `AgentJobStore`; tidak pernah memuat kredensial.
            'result' => is_array($job['result'] ?? null) ? $job['result'] : [],
        ];
    }

    /** Kirim job tingkat server **tanpa menunggu** selesai (`template_pull`, `self_update`). */
    public function startServerJob(string $op, string $target, array $payload = [], ?callable $logger = null): array
    {
        $op = trim($op);
        if (!in_array($op, DeployWorkerLauncher::SERVER_OPS, true)) {
            throw new RuntimeException(
                $this->label() . ': op "' . $op . '" bukan op tingkat server yang dikenal ('
                . implode('|', DeployWorkerLauncher::SERVER_OPS) . ').'
            );
        }

        $target = trim($target);
        if (preg_match(AgentContext::ID_PATTERN, $target) !== 1) {
            throw new RuntimeException($this->label() . ': target op tingkat server tidak sah.');
        }

        AgentVersionGate::assertCompatible($this->ctx->server, $op);

        $body = $payload;
        $body['op'] = $op;
        $body['target'] = $target;

        return $this->postJob($op, $body, $target, $logger);
    }

    /**
     * Jalankan op tingkat server **sinkron**: kirim job, polling sampai
     * `done`/`error`, kembalikan rekaman job final (termasuk `result` bila op
     * melaporkannya).
     *
     * Dipakai aksi domain parkir fase 5c (`parked_nginx_write` dkk.) —
     * tulis/hapus vhost cepat, sedangkan penerbitan sertifikat panjang
     * dijalankan dari worker `cli/parked-ssl.php` (bukan dari request HTTP).
     *
     * Fail-fast: op di luar {@see DeployWorkerLauncher::SERVER_OPS}, target
     * yang tidak sah, dan agen yang **sudah** melaporkan `capabilities` tanpa
     * op ini (versi lama) ditolak sebelum satu pun panggilan HTTP.
     *
     * @param array<string,mixed> $payload field payload sempit op (tanpa `op`/`target`)
     * @return array<string,mixed> rekaman job final dari agent
     *
     * @throws RuntimeException op/target tidak sah atau job gagal di agent
     * @throws AgentError       gerbang versi/kapabilitas agen menolak op ini
     */
    public function serverOpJob(string $op, string $target, array $payload = [], ?callable $logger = null): array
    {
        $op = trim($op);
        if (!in_array($op, DeployWorkerLauncher::SERVER_OPS, true)) {
            throw new RuntimeException(
                $this->label() . ': op "' . $op . '" bukan op tingkat server yang dikenal ('
                . implode('|', DeployWorkerLauncher::SERVER_OPS) . ').'
            );
        }

        $target = trim($target);
        if (preg_match(AgentContext::ID_PATTERN, $target) !== 1) {
            throw new RuntimeException($this->label() . ': target op tingkat server tidak sah.');
        }

        AgentVersionGate::assertCompatible($this->ctx->server, $op);

        $body = $payload;
        $body['op'] = $op;
        $body['target'] = $target;

        $data = $this->ctx->client->post('/jobs', $body);
        $jobId = trim((string) ($data['job_id'] ?? $data['data']['job_id'] ?? ''));
        if (preg_match(AgentContext::ID_PATTERN, $jobId) !== 1) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan `job_id` yang valid untuk op `' . $op . '`.'
            );
        }

        $offset = $this->initialOffset($data, $target, $logger);
        if ($logger !== null) {
            $logger('agent', "Job `{$op}` dikirim ke {$this->label()} (job {$jobId}, target {$target}).");
        }

        return $this->pollJob($jobId, $op, $offset, $logger);
    }

    /** Kirim satu job ke agent, kembalikan id + offset log awal (dipakai `AgentBackupOps`). */
    public function postJob(string $op, array $body, string $logKey, ?callable $logger): array
    {
        $data = $this->ctx->client->post('/jobs', $body);
        $jobId = trim((string) ($data['job_id'] ?? $data['data']['job_id'] ?? ''));
        if (preg_match(AgentContext::ID_PATTERN, $jobId) !== 1) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan `job_id` yang valid untuk op `' . $op . '`.'
            );
        }

        $offset = $this->initialOffset($data, $logKey, $logger);
        if ($logger !== null) {
            // Stage `job`: worker deploy mencatat id ini (`apps.agent_job_id`)
            // supaya pembatalan tahu job mana yang harus dihentikan di agent.
            $logger('job', $jobId);
            $logger('agent', "Job `{$op}` dikirim ke {$this->label()} (job {$jobId}, target {$logKey}).");
        }

        return ['job_id' => $jobId, 'log_offset' => $offset];
    }

    /** Polling sampai job `done`/`error` atau deadline total tercapai. */
    public function pollJob(string $jobId, string $op, int $offset, ?callable $logger): array
    {
        $deadline = $this->ctx->now() + $this->ctx->timeout;
        $job = [];

        $failures = 0;

        while (true) {
            try {
                $job = $this->jobRecord($jobId);
                $offset = $this->drainLog($jobId, $offset, $logger);
                $failures = 0;
            } catch (AgentError $e) {
                // Gangguan jaringan/5xx sesaat tidak boleh menggagalkan job yang
                // masih berjalan di agent: ulangi sampai batas berturut-turut.
                // Galat permanen (token, TLS, config) tetap langsung dilempar.
                if (!in_array($e->reason, self::TRANSIENT_REASONS, true)
                    || ++$failures > self::MAX_POLL_FAILURES
                    || $this->ctx->now() >= $deadline) {
                    throw $e;
                }
                $this->ctx->pause($this->ctx->pollIntervalMs * 1000 * min($failures, 5));
                continue;
            }
            $status = strtolower(trim((string) ($job['status'] ?? 'pending')));

            if ($status === 'done') {
                break;
            }

            if ($status === 'error') {
                throw new RuntimeException($this->jobError($job, $op));
            }

            if ($status !== 'pending' && $status !== 'running') {
                throw AgentError::badResponse(
                    $this->label() . ": status job agent `{$status}` tidak dikenal (kontrak: pending|running|done|error)."
                );
            }

            if ($this->ctx->now() >= $deadline) {
                throw new RuntimeException(
                    $this->label() . " tidak menyelesaikan job `{$op}` ({$jobId}) dalam {$this->ctx->timeout} detik. "
                    . 'Job kemungkinan MASIH berjalan di server agent — periksa log deploy di sana sebelum mengulang.'
                );
            }

            $this->ctx->pause($this->ctx->pollIntervalMs * 1000);
        }

        // Sisa baris terakhir sesudah job selesai (jangan ada log yang hilang).
        $this->drainLog($jobId, $offset, $logger);

        return $job;
    }

    /** Teruskan baris log **lengkap** yang baru ke `$logger`, lalu kembalikan offset lanjutan. */
    private function drainLog(string $jobId, int $offset, ?callable $logger): int
    {
        $chunk = $this->ctx->client->jobLog($jobId, $offset);
        if ($chunk === '') {
            return $offset;
        }

        $lastNewline = strrpos($chunk, "\n");
        if ($lastNewline === false) {
            return $offset; // belum ada baris lengkap: baca ulang mulai offset ini
        }

        $complete = substr($chunk, 0, $lastNewline + 1);
        $this->forwardLines($complete, $logger);

        return $offset + strlen($complete);
    }

    /** Teruskan setiap baris log agent ke `$logger` sebagai `(stage, message)`. */
    private function forwardLines(string $text, ?callable $logger): void
    {
        if ($logger === null) {
            return;
        }

        foreach (explode("\n", rtrim($text, "\n")) as $line) {
            $line = rtrim($line, "\r");
            if (trim($line) === '') {
                continue;
            }

            [$stage, $message] = $this->parseLogLine($line);
            $logger($stage, $message);
        }
    }

    /** Pisahkan baris log agent menjadi `[stage, message]`. */
    private function parseLogLine(string $line): array
    {
        if (preg_match('/^\[[^\]]*\]\s*\[(?<stage>[A-Za-z0-9_.-]{1,32})\]\s*(?<message>.*)$/', $line, $match) === 1) {
            return [
                (string) $match['stage'],
                $this->sanitize(trim((string) $match['message'])),
            ];
        }

        $stripped = trim((string) preg_replace('/^\[[^\]]*\]\s*/', '', $line));
        if (stripos($stripped, 'ERROR:') === 0) {
            return ['error', $this->sanitize(trim(substr($stripped, 6)))];
        }
        if (strcasecmp($stripped, 'done') === 0) {
            return ['done', 'done'];
        }

        return ['output', $this->sanitize($stripped)];
    }

    /** Offset awal pembacaan log = `log_offset` respons `POST /jobs`. */
    private function initialOffset(array $data, string $appId, ?callable $logger): int
    {
        $raw = $data['log_offset'] ?? $data['data']['log_offset'] ?? null;
        if (is_int($raw) || is_float($raw) || (is_string($raw) && is_numeric($raw))) {
            return max(0, (int) $raw);
        }

        if ($logger !== null) {
            $logger(
                'agent',
                'Agent tidak mengembalikan `log_offset` (versi lama) — log dibaca dari awal, '
                . 'baris log lama app ' . $appId . ' mungkin terulang di log ini.'
            );
        }

        return 0;
    }

    /** Payload artefak app untuk satu op; gagal paket ⇒ RuntimeException sebelum HTTP. */
    private function packArtifacts(string $op, array $app): array
    {
        try {
            return $this->ctx->packager->pack($app);
        } catch (RuntimeException $e) {
            throw new RuntimeException(
                $this->label() . ': artefak app tidak bisa dikirim untuk op `' . $op . '`: '
                . $this->sanitize($e->getMessage()),
                0,
                $e
            );
        }
    }

    /** Rekaman job dari agent (`GET /jobs/{id}`). */
    private function jobRecord(string $jobId): array
    {
        $data = $this->ctx->client->jobStatus($jobId);
        $job = $data['job'] ?? $data;

        return is_array($job) ? $job : [];
    }

    /** Pesan galat job dari agent — disanitasi (tanpa token/`Authorization`). */
    private function jobError(array $job, string $op): string
    {
        $message = trim((string) ($job['error'] ?? ''));
        if ($message === '') {
            $message = trim((string) ($job['message'] ?? ''));
        }
        if ($message === '') {
            $message = 'agent tidak melaporkan pesan galat';
        }

        return $this->label() . " gagal menjalankan `{$op}`: " . $this->sanitize($message);
    }

    /** Tarik state eksekusi app dari agent lalu gabungkan ke dokumen app. */
    public function mergeExecutionState(array $app, ?callable $logger): array
    {
        try {
            $doc = $this->pullApp($app);
        } catch (AgentError $e) {
            // Job sudah selesai; salinan state bisa menyusul (refresh berikutnya).
            if ($logger !== null) {
                $logger('agent', 'Gagal menarik state app dari agent: ' . $e->getMessage());
            }

            return $app;
        }

        foreach (self::PULL_FIELDS as $field) {
            if (array_key_exists($field, $doc)) {
                $app[$field] = $doc[$field];
            }
        }

        return $app;
    }

    /** Dokumen app dari agent (`GET /apps/{id}`) — `[]` bila app tidak dikenal. */
    public function pullApp(array $app): array
    {
        $appId = $this->appId($app);

        try {
            $data = $this->ctx->client->get('/apps/' . rawurlencode($appId));
        } catch (AgentError $e) {
            if ($e->reason === AgentError::NOT_FOUND) {
                return [];
            }

            throw $e;
        }

        $doc = $data['app'] ?? $data;

        return is_array($doc) ? $doc : [];
    }

    /** `POST /jobs/{id}/cancel` — hentikan job yang berjalan di server agent. */
    public function cancelJob(string $jobId): void
    {
        $jobId = trim($jobId);
        if (preg_match(AgentContext::ID_PATTERN, $jobId) !== 1) {
            throw new RuntimeException($this->label() . ': id job agent tidak valid.');
        }

        $data = $this->short('membatalkan job', fn (): array => $this->ctx->client->post(
            '/jobs/' . rawurlencode($jobId) . '/cancel',
            []
        ));
        $this->ok($data, 'membatalkan job');
    }

    /** Status + potongan log baru satu job tingkat server (hanya baris lengkap). */
    public function serverJobProgress(string $jobId, int $offset = 0): array
    {
        // Validasi **dan** normalisasi sekali di awal: `AgentClient` menolak id
        // ber-spasi, jadi id mentah tidak boleh diteruskan ke `jobRecord()`/log.
        $jobId = trim($jobId);
        if (!self::isValidJobId($jobId)) {
            throw AgentError::badResponse($this->label() . ': id job tidak sah.');
        }

        $offset = max(0, $offset);
        $job = $this->jobRecord($jobId);

        $chunk = $this->ctx->client->jobLog($jobId, $offset);
        $log = '';
        if ($chunk !== '') {
            $lastNewline = strrpos($chunk, "\n");
            if ($lastNewline !== false) {
                $log = substr($chunk, 0, $lastNewline + 1);
                $offset += strlen($log);
            }
        }

        return ['job' => $job, 'log' => $log, 'offset' => $offset];
    }

    /** Pesan galat job tingkat server (disanitasi). */
    public function serverJobFailure(array $job, string $op): string
    {
        return $this->jobError($job, $op);
    }

    /** Bentuk id job yang boleh dipakai untuk membaca progres job agent. */
    public static function isValidJobId(string $jobId): bool
    {
        return preg_match(AgentContext::ID_PATTERN, trim($jobId)) === 1;
    }

    /** Galat agent yang boleh dianggap **sementara** saat memantau job tingkat server. */
    public static function isTransientJobPollError(AgentError $error): bool
    {
        return in_array($error->reason, self::JOB_POLL_TRANSIENT_REASONS, true);
    }
}
