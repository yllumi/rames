<?php
declare(strict_types=1);

namespace app\library\Agent;

use app\library\Deploy\DeployWorkerLauncher;
use support\Request;
use Webman\Http\Response;

/**
 * Penyusun **respons** endpoint job agent (dipindahkan dari
 * `AgentJobController` supaya bentuk respons punya satu implementasi dan
 * controller tetap mediator):
 *
 *  - `error()` — envelope galat seragam `{code:1, error, reason, job_id?}`;
 *  - `publicJob()`/`publicApp()` — rekaman job & dokumen app publik (whitelist,
 *    tanpa rahasia);
 *  - `offsetOf()`/`intQuery()`/`logOffset()` — pembacaan offset query & ukuran
 *    log deploy (sumber `log_offset` job);
 *  - `sanitizeMessage()`/`validDomainShape()` — sanitasi pesan galat library &
 *    bentuk domain payload.
 *
 * Stateless: seluruh nilai datang dari pemanggil (tanpa cache/state
 * lintas-request), aman di worker Webman persistent.
 */
final class AgentJobPresenter
{
    /**
     * Op domain parkir yang melaporkan hasil mesin (`result.expires_at`) —
     * selaras `AgentJobController::PARKED_RESULT_OPS`.
     */
    private const PARKED_RESULT_OPS = ['parked_ssl_issue'];

    /** Selaras `AgentJobController::MIGRATION_OPS`. */
    private const MIGRATION_OPS = ['migration_push', 'migration_pull'];

    /** Selaras `AgentJobController::DOMAIN_PATTERN`. */
    private const DOMAIN_PATTERN = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/';

    /** Selaras `AgentJobController::DOMAIN_MAX_LENGTH`. */
    private const DOMAIN_MAX_LENGTH = 253;

    /**
     * @param DeployWorkerLauncher|null $launcher  sumber path log deploy (`log_offset`); null ⇒ bawaan
     * @param array<int,string>         $appFields whitelist field `GET /apps/{id}` (dari controller, satu sumber)
     */
    public function __construct(
        private ?DeployWorkerLauncher $launcher = null,
        private array $appFields = [],
    ) {
    }

    /** Respons galat seragam (`code:1`) — pesan tetap, tanpa isi payload. */
    public function error(string $message, string $reason, int $status, string $jobId = ''): Response
    {
        $body = ['code' => 1, 'error' => $message, 'reason' => $reason];
        if ($jobId !== '') {
            $body['job_id'] = $jobId;
        }

        return json($body)->withStatus($status);
    }

    /**
     * Rekaman job untuk respons — hanya field yang stabil & tidak sensitif.
     *
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public function publicJob(array $job): array
    {
        $out = [
            'id' => (string) ($job['id'] ?? ''),
            'op' => (string) ($job['op'] ?? ''),
            'app_id' => (string) ($job['app_id'] ?? ''),
            'status' => (string) ($job['status'] ?? 'pending'),
            'stage' => (string) ($job['stage'] ?? ''),
            'message' => (string) ($job['message'] ?? ''),
            'error' => (string) ($job['error'] ?? ''),
            'created_at' => (string) ($job['created_at'] ?? ''),
            'started_at' => (string) ($job['started_at'] ?? ''),
            'finished_at' => (string) ($job['finished_at'] ?? ''),
        ];

        // Op domain parkir (fase 5c): `domain` penanda job ikut respons supaya
        // operator/control plane bisa mencocokkan job dengan vhost yang
        // ditulis/dihapus tanpa membaca rekaman mentah. Hanya field itu yang
        // diekspos — payload lain (redirect/HTML) tetap internal rekaman job.
        if (in_array($out['op'], DeployWorkerLauncher::PARKED_OPS, true)) {
            $domain = is_scalar($job['payload']['domain'] ?? null)
                ? trim((string) $job['payload']['domain'])
                : '';
            if ($domain !== '') {
                $out['domain'] = $domain;
            }
        }

        // Hasil mesin op migrasi (snapshot volume/berkas) WAJIB diteruskan:
        // control plane (`AgentJobRunner::dataJob()` → `AgentMigrationOps`)
        // membacanya dari respons ini. Tanpa `result`, `localize`/`migrate`
        // selalu melihat "tidak ada snapshot" walau worker sukses.
        //
        // Hanya op migrasi dan hanya bila berupa array — bentuk respons op
        // lain tidak berubah. Isi `result` ditulis worker dan hanya memuat
        // status/paths relatif/id snapshot/nama volume (tanpa `payload`).
        if (in_array($out['op'], self::MIGRATION_OPS, true) && is_array($job['result'] ?? null)) {
            $out['result'] = $job['result'];
        }

        // Op domain parkir yang melaporkan hasil mesin (fase 5c): tanggal
        // kedaluwarsa sertifikat yang benar-benar terbit **di server ini**.
        // Control plane (`AgentParkedOps::issueSsl()`) mencatatnya ke store
        // supaya UI menampilkan tanggal nyata, bukan tebakan.
        if (in_array($out['op'], self::PARKED_RESULT_OPS, true) && is_array($job['result'] ?? null)) {
            $out['result'] = $job['result'];
        }

        return $out;
    }

    /**
     * Dokumen app untuk respons — hanya field whitelist (tanpa secret).
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     */
    public function publicApp(array $app): array
    {
        $out = [];
        foreach ($this->appFields as $field) {
            if (array_key_exists($field, $app)) {
                $out[$field] = $app[$field];
            }
        }

        return $out;
    }

    /** Offset query yang diterima: bilangan bulat ≥ 0 (sisanya ⇒ 0). */
    public function offsetOf(Request $request): int
    {
        $raw = $request->get('offset', '0');
        if (is_array($raw)) {
            return 0;
        }

        return is_numeric($raw) ? max(0, (int) $raw) : 0;
    }

    /** Nilai query numerik ≥ 0 (nilai tak sah ⇒ `$default`). */
    public function intQuery(Request $request, string $key, int $default = 0): int
    {
        $raw = $request->get($key);
        if (is_array($raw) || !is_numeric($raw)) {
            return $default;
        }

        return max(0, (int) $raw);
    }

    /**
     * Ukuran berkas log deploy app saat ini (0 bila belum ada) — dikirim sebagai
     * `log_offset` supaya control plane tidak mengulang baris log job lama.
     */
    public function logOffset(string $appId): int
    {
        $path = $this->launcher()->logPath($appId);
        clearstatcache(true, $path);
        $size = @filesize($path);

        return is_int($size) && $size > 0 ? $size : 0;
    }

    /**
     * Pesan galat dari library untuk respons API mesin: dipangkas (≤300 karakter)
     * supaya respons tetap ringkas. Dipakai apa adanya — endpoint ini hanya bisa
     * diakses pemegang token agent, dan tidak ada nilai sensitif di pesan
     * `NginxConfigGenerator` / `AgentArtifactMaterializer` (yang dilaporkan justru
     * path + saran izin).
     *
     * Fallback `'Operasi gagal di server agent.'` **sengaja generik** dan dipakai
     * beberapa endpoint (`checkNginx`, `checkApp`): pesan asli bisa kosong (mis.
     * `RuntimeException` tanpa argumen), dan pesan yang menyebut endpoint tertentu
     * akan menyesatkan pemanggil berikutnya.
     */
    public function sanitizeMessage(string $message): string
    {
        return substr(trim($message), 0, 300) ?: 'Operasi gagal di server agent.';
    }

    /**
     * Bentuk domain yang boleh diproses (FQDN huruf kecil tanpa skema/path/port).
     * Keberlakuannya terhadap app diputuskan worker di server agent.
     */
    public function validDomainShape(string $domain): bool
    {
        return $domain !== ''
            && strlen($domain) <= self::DOMAIN_MAX_LENGTH
            && preg_match(self::DOMAIN_PATTERN, $domain) === 1;
    }

    /** Launcher worker (sumber path log) — null ⇒ bawaan. */
    private function launcher(): DeployWorkerLauncher
    {
        return $this->launcher ??= new DeployWorkerLauncher();
    }
}
