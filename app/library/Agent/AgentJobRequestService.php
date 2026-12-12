<?php
declare(strict_types=1);

namespace app\library\Agent;

use app\library\Backup\BackupSelection;
use app\library\Backup\ResticRunner;
use app\library\Backup\VolumeStateGuard;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Domain\ParkedJobPayload;
use app\library\Relocate\MigrationRepo;
use app\library\Template\TemplateCatalog;
use app\library\Template\TemplatePullService;
use app\library\Template\TemplatePullState;
use app\library\Update\AgentVersionGate;
use app\library\Update\UpdateService;
use InvalidArgumentException;
use Webman\Http\Response;

/**
 * Logika **pembuatan job** agent (`POST /jobs`) — dipindahkan dari
 * `AgentJobController` supaya controller tinggal mediator:
 * `prepare()` (validasi payload + rakit `jobPayload` ⇒ {@see AgentJobDraft}) →
 * controller memproyeksikan app → `start()` (catat job, materialisasi artefak,
 * spawn worker). Op **tingkat server** ({@see DeployWorkerLauncher::SERVER_OPS})
 * selesai di `prepare()` karena tidak ada app yang diproyeksikan.
 *
 * Urutan materialisasi → spawn **wajib**: worker langsung membaca direktori app
 * & deploy key; gagal ⇒ job ditandai `error` (`materialize_failed`/
 * `spawn_failed`) dan tidak pernah mengaku sukses.
 *
 * Stateless: dependensi hanya yang disuntikkan (seam uji controller); tanpa
 * cache/state lintas-request.
 */
final class AgentJobRequestService
{
    /**
     * Op job yang **butuh** `domain` di payload (F2) — selaras
     * `AgentJobController::SSL_OPS`.
     */
    private const SSL_OPS = ['ssl_issue', 'ssl_revoke'];

    /** Selaras `AgentJobController::DATA_OPS` (backup/restore/dump volume). */
    private const DATA_OPS = ['backup_run', 'restore', 'db_dump'];

    /** Selaras `AgentJobController::MIGRATION_OPS` (migrasi app fase 4a). */
    private const MIGRATION_OPS = ['migration_push', 'migration_pull'];

    /** Selaras `AgentJobController::VOLUME_TARGET_OPS`. */
    private const VOLUME_TARGET_OPS = ['restore_archived'];

    /** Selaras `AgentJobController::TARGET_PATTERN` (anti path traversal). */
    private const TARGET_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/';

    /** Selaras `AgentJobController::TRIGGERS` (selain itu ⇒ `manual`). */
    private const TRIGGERS = ['manual', 'schedule'];

    /**
     * @param AgentJobPresenter          $presenter    penyusun respons/offset (satu implementasi)
     * @param TemplatePullService|null   $templatePull seam uji preflight `template_pull`; null ⇒ bawaan
     */
    public function __construct(
        private AgentJobStore $jobs,
        private DeployWorkerLauncher $launcher,
        private AgentArtifactMaterializer $materializer,
        private ?TemplatePullService $templatePull,
        private AgentJobPresenter $presenter,
    ) {
    }

    /**
     * Validasi payload `POST /jobs` + rakit draf job app.
     *
     * Op tingkat server ({@see DeployWorkerLauncher::SERVER_OPS}) langsung
     * dicatat & diluncurkan di sini (tanpa app ⇒ tanpa proyeksi/draf).
     *
     * @param array<string,mixed> $payload payload mentah dari klien
     */
    public function prepare(array $payload): AgentJobDraft|Response
    {
        $op = is_string($payload['op'] ?? null) ? trim($payload['op']) : '';
        if (!in_array($op, DeployWorkerLauncher::MODES, true)) {
            // Pesan sengaja tidak menggemakan nilai op yang dikirim klien.
            return $this->presenter->error('Op tidak didukung agent ini.', 'unsupported', 501);
        }

        // Op tingkat server (F4 lanjutan: `template_pull`, `self_update`) tidak
        // terikat satu app ⇒ jalur terpisah: `target` + payload op, tanpa
        // proyeksi app & tanpa artefak.
        if (in_array($op, DeployWorkerLauncher::SERVER_OPS, true)) {
            return $this->createServerJob($op, $payload);
        }

        $app = $payload['app'] ?? null;
        if (!is_array($app) || !is_scalar($app['id'] ?? null) || trim((string) $app['id']) === ''
            || !is_scalar($app['name'] ?? null) || trim((string) $app['name']) === '') {
            return $this->presenter->error('`app.id` dan `app.name` wajib diisi.', 'invalid_request', 400);
        }

        $appId = trim((string) $app['id']);
        $ref = is_string($payload['ref'] ?? null) ? trim($payload['ref']) : '';
        $actorId = is_string($payload['actor_id'] ?? null) ? trim($payload['actor_id']) : '';

        // Domain (F2): wajib untuk op SSL, opsional untuk op lain. Validasi
        // bentuk dilakukan di sini supaya worker di agent tidak pernah menerima
        // domain kosong/tak masuk akal; pesan galat tidak menggemakan nilainya.
        $domain = '';
        if (array_key_exists('domain', $payload)) {
            $rawDomain = $payload['domain'];
            $domain = is_scalar($rawDomain) ? strtolower(rtrim(trim((string) $rawDomain), '.')) : '';
            if (!$this->presenter->validDomainShape($domain)) {
                return $this->presenter->error('`domain` tidak sah (harus FQDN tanpa skema/path/port).', 'invalid_request', 400);
            }
        }
        if ($domain === '' && in_array($op, self::SSL_OPS, true)) {
            return $this->presenter->error('`domain` wajib untuk operasi SSL.', 'invalid_request', 400);
        }

        // Volume/snapshot/trigger (F4, op data): `volume` wajib untuk semua op
        // data; `restore` tambahan butuh `snapshot`. Bentuknya divalidasi library
        // yang sama dengan jalur lokal (`VolumeStateGuard` / `ResticRunner`) —
        // tidak ada jalur tebakan, dan pesan galat tidak menggemakan isinya.
        $volume = '';
        if (array_key_exists('volume', $payload) && is_scalar($payload['volume'])) {
            $volume = trim((string) $payload['volume']);
        }
        $snapshot = '';
        if (array_key_exists('snapshot', $payload) && is_scalar($payload['snapshot'])) {
            $snapshot = trim((string) $payload['snapshot']);
        }
        $trigger = 'manual';
        if (array_key_exists('trigger', $payload) && is_scalar($payload['trigger'])) {
            $candidate = trim((string) $payload['trigger']);
            if (in_array($candidate, self::TRIGGERS, true)) {
                $trigger = $candidate;
            }
        }

        // `backup_mode` (op `backup_run`): mode retensi yang diputuskan control
        // plane. Nilai tak dikenal/absen ⇒ `snapshot` (perilaku lama), bukan
        // 400 — kontrak agent lama tetap kompatibel. Hanya penanda, bukan
        // kredensial, dan hanya direkam untuk `backup_run`.
        $backupMode = BackupSelection::MODE_SNAPSHOT;
        if (array_key_exists('backup_mode', $payload) && is_scalar($payload['backup_mode'])) {
            $backupMode = BackupSelection::normalizeMode((string) $payload['backup_mode']);
        }

        if (in_array($op, self::DATA_OPS, true)) {
            try {
                VolumeStateGuard::assertVolumeName($volume);
            } catch (\Throwable) {
                return $this->presenter->error('`volume` wajib/tidak sah untuk operasi backup.', 'invalid_request', 400);
            }
            if ($op === 'restore') {
                try {
                    ResticRunner::assertSnapshotId($snapshot);
                } catch (\Throwable) {
                    return $this->presenter->error('`snapshot` wajib/tidak sah untuk operasi restore.', 'invalid_request', 400);
                }
            }
        } else {
            // Op lain tidak boleh membawa penanda volume (kontrak payload sempit).
            $volume = '';
            $snapshot = '';
        }

        // Migrasi app fase 4a: penanda sempit `migration_id` (16 hex) +
        // `include_files` (bool) + `include_volumes` (bool, default true —
        // kompatibilitas payload lama) + `include_app_dir` (bool, default false
        // — cakupan seluruh direktori app untuk `localize`). Tidak ada
        // kredensial yang diteruskan — server agent memakai env/berkas passphrase
        // repo migrasinya sendiri.
        $migrationId = '';
        $includeFiles = true;
        $includeVolumes = true;
        $includeAppDir = false;
        if (in_array($op, self::MIGRATION_OPS, true)) {
            $rawMigration = is_scalar($payload['migration_id'] ?? null) ? trim((string) $payload['migration_id']) : '';
            try {
                $migrationId = MigrationRepo::assertMigrationId($rawMigration);
            } catch (InvalidArgumentException) {
                return $this->presenter->error('`migration_id` wajib 16 karakter hex huruf kecil.', 'invalid_request', 400);
            }

            if (array_key_exists('include_files', $payload)) {
                $rawInclude = $payload['include_files'];
                if (!is_bool($rawInclude)) {
                    return $this->presenter->error('`include_files` harus boolean.', 'invalid_request', 400);
                }
                $includeFiles = $rawInclude;
            }

            // `include_volumes` opsional: absen = true (perilaku lama). Payload
            // `false` (files-only, mis. `localize` di host yang sama) bukan
            // kredensial — hanya penanda cakupan snapshot.
            if (array_key_exists('include_volumes', $payload)) {
                $rawVolumes = $payload['include_volumes'];
                if (!is_bool($rawVolumes)) {
                    return $this->presenter->error('`include_volumes` harus boolean.', 'invalid_request', 400);
                }
                $includeVolumes = $rawVolumes;
            }

            // `include_app_dir` opsional: absen = false (perilaku lama). `true`
            // memperluas cakupan berkas ke seluruh direktori app (`localize`).
            // Bukan kredensial — hanya penanda cakupan snapshot/restore.
            if (array_key_exists('include_app_dir', $payload)) {
                $rawAppDir = $payload['include_app_dir'];
                if (!is_bool($rawAppDir)) {
                    return $this->presenter->error('`include_app_dir` harus boolean.', 'invalid_request', 400);
                }
                $includeAppDir = $rawAppDir;
            }
        }

        // Artefak app (file compose / deploy key / template) divalidasi di
        // library — controller hanya mediator. Bentuk salah ⇒ 400 tanpa
        // menggemakan isi payload (bisa memuat kunci deploy).
        $rawArtifacts = $payload['artifacts'] ?? [];
        if (!is_array($rawArtifacts)) {
            return $this->presenter->error('`artifacts` harus objek JSON.', 'invalid_request', 400);
        }
        try {
            $artifacts = AgentArtifactMaterializer::validate($rawArtifacts);
        } catch (InvalidArgumentException) {
            return $this->presenter->error('Artefak job tidak valid.', 'invalid_request', 400);
        }

        // `preserve_volumes` (op `teardown`): null = hapus semua volume; array =
        // nama volume yang dipertahankan. Diteruskan lewat rekaman job — worker
        // agent (`cli/deploy.php`) membacanya dari sana.
        $preserve = null;
        if (is_array($payload['preserve_volumes'] ?? null)) {
            $preserve = array_values(array_map('strval', $payload['preserve_volumes']));
        }

        // `forget` (op `teardown`): control plane memberitahu bahwa app **dihapus
        // di sana**, jadi proyeksinya di server ini dibuang worker setelah
        // teardown sukses (§5.25). Hanya bermakna untuk `teardown`; op lain
        // tidak menghapus app sehingga penandanya diabaikan (bukan error).
        $forget = $op === 'teardown' && ($payload['forget'] ?? null) === true;

        // `custom_domain` (dan field metadata lain) diproyeksikan
        // `AgentAppProjection::METADATA` oleh controller — satu daftar field,
        // tidak ada salinan manual di sini.

        $jobPayload = [
            'app_id' => $appId,
            'name' => (string) $app['name'],
            'ref' => $ref,
            'actor_id' => $actorId,
            'preserve_volumes' => $preserve,
        ];
        if ($domain !== '') {
            $jobPayload['domain'] = $domain;
        }
        if ($volume !== '') {
            $jobPayload['volume'] = $volume;
            $jobPayload['trigger'] = $trigger;
            if ($op === 'backup_run') {
                $jobPayload['backup_mode'] = $backupMode;
            }
        }
        if ($snapshot !== '') {
            $jobPayload['snapshot'] = $snapshot;
        }
        if ($migrationId !== '') {
            $jobPayload['migration_id'] = $migrationId;
            $jobPayload['include_files'] = $includeFiles;
            $jobPayload['include_volumes'] = $includeVolumes;
            $jobPayload['include_app_dir'] = $includeAppDir;
        }
        if ($forget) {
            $jobPayload['forget'] = true;
        }

        return new AgentJobDraft($op, $appId, $app, $artifacts, $ref, $actorId, $jobPayload);
    }

    /**
     * Ekor jalur app: catat job, materialisasi artefak, spawn worker.
     *
     * Dipanggil controller **sesudah** proyeksi app berhasil, sehingga urutan
     * efek samping sama seperti sebelumnya (validasi → proyeksi → job →
     * artefak → spawn).
     */
    public function start(AgentJobDraft $draft): Response
    {
        $op = $draft->op;
        $app = $draft->app;
        $artifacts = $draft->artifacts;

        $job = $this->jobs->create($op, $draft->appId, $draft->jobPayload);
        $jobId = (string) $job['id'];

        // Ukuran log deploy app SAAT job dibuat — control plane wajib mulai
        // membaca dari sini (log dipakai bersama antar-job, plan §12 butir 5).
        $logOffset = $this->presenter->logOffset($draft->appId);

        // Artefak WAJIB siap sebelum worker di-spawn: worker langsung membaca
        // direktori app & deploy key. Gagal ⇒ job ditandai error (jangan ada job
        // `pending` yang tidak pernah dikerjakan) dan worker TIDAK dijalankan.
        try {
            if ($op === 'adopt') {
                // Fase 3 relokasi: adopsi app yang **sudah berjalan** di server
                // ini. Direktori/compose/repo yang ada adalah artefak hidup app
                // itu — jangan di-drop, jangan di-clone, jangan ditimpa. Hanya
                // deploy key (bila dikirim) yang ditulis; env ditulis worker
                // dari metadata proyeksi.
                $this->materializer->materializeSecrets($app, $artifacts);
            } elseif (in_array($op, self::MIGRATION_OPS, true)) {
                // Migrasi fase 4a: direktori app/compose adalah artefak hidup
                // yang sudah ada (sumber) atau baru dibuat deploy target. Jangan
                // materialisasi/drop — job ini hanya menyentuh data volume/berkas.
                $this->materializer->materializeSecrets($app, $artifacts);
            } else {
                // Direktori `apps/<name>` sisa app lain (app yang sudah dihapus di
                // control plane, mis. instalasi lama / penghapusan yang gagal
                // separuh) dibuang LEBIH DULU. Proyeksi di controller menjamin
                // tidak ada app lain yang memegang nama ini di store agent, jadi
                // direktori ber-penanda id lain itu bukan milik app sah mana pun
                // di server ini — tanpa dibuang, materialisasi ditolak penanda
                // kepemilikan dan nama app tidak bisa dipakai lagi
                // (GOTCHA §8 no. 35).
                $this->materializer->dropStaleDir($app);
                $this->materializer->materialize($app, $artifacts);
            }
        } catch (\Throwable $e) {
            $message = AgentArtifactMaterializer::sanitizeError($e->getMessage(), $artifacts);
            $this->jobs->update($jobId, static function (array &$record) use ($message): void {
                $record['status'] = 'error';
                $record['stage'] = 'materialize';
                $record['message'] = $message;
                $record['error'] = $message;
                $record['finished_at'] = date('c');
            });

            return $this->presenter->error($message, 'materialize_failed', 500, $jobId);
        }

        $workerPid = 0;
        if (!$this->launcher->launch($draft->appId, $op, $draft->ref, $draft->actorId, $jobId, $workerPid)) {
            // Jangan pernah mengaku sukses: job ditandai error agar control plane
            // tidak menunggu pekerjaan yang tidak pernah berjalan.
            $this->jobs->update($jobId, static function (array &$record): void {
                $record['status'] = 'error';
                $record['message'] = 'Gagal menjalankan worker deploy di server agent.';
                $record['error'] = 'Gagal spawn worker deploy.';
                $record['finished_at'] = date('c');
            });

            return $this->presenter->error('Gagal menjalankan worker deploy di server agent.', 'spawn_failed', 500, $jobId);
        }

        // PID worker disimpan agar control plane bisa membatalkan job ini
        // (`POST /jobs/{id}/cancel` → `DeployCanceller`).
        if ($workerPid > 0) {
            $this->jobs->update($jobId, static function (array &$record) use ($workerPid): void {
                $record['worker_pid'] = $workerPid;
            });
        }

        return json(['code' => 0, 'job_id' => $jobId, 'op' => $op, 'log_offset' => $logOffset]);
    }

    /**
     * Job **tingkat server** ({@see DeployWorkerLauncher::SERVER_OPS}) —
     * validasi target/payload, preflight op di library, catat job, luncurkan
     * worker. Tanpa app ⇒ tanpa proyeksi & tanpa materialisasi artefak.
     *
     * `restore_archived` (plan §5): volume arsip sudah **tidak punya app**, jadi
     * op ini tidak boleh menuntut proyeksi app — `target` = nama volume arsip
     * (divalidasi aturan volume, bukan pola slug) dan payload membawa
     * `snapshot` + `target_name`. Worker di agent yang membuat volume target &
     * menjalankan restic, dengan `VolumeStateGuard` tetap ditegakkan di sana.
     *
     * @param array<string,mixed> $payload payload mentah dari klien
     */
    private function createServerJob(string $op, array $payload): Response
    {
        $target = is_scalar($payload['target'] ?? null) ? trim((string) $payload['target']) : '';
        $volumeTarget = in_array($op, self::VOLUME_TARGET_OPS, true);

        if ($volumeTarget) {
            try {
                VolumeStateGuard::assertVolumeName($target);
            } catch (\Throwable) {
                return $this->presenter->error('`target` op `' . $op . '` wajib nama volume yang sah.', 'invalid_request', 400);
            }
        } elseif ($target === '' || preg_match(self::TARGET_PATTERN, $target) !== 1) {
            return $this->presenter->error('`target` wajib diisi untuk op tingkat server.', 'invalid_request', 400);
        }

        $actorId = is_string($payload['actor_id'] ?? null) ? trim($payload['actor_id']) : '';
        $jobPayload = ['target' => $target];

        if (in_array($op, DeployWorkerLauncher::PARKED_OPS, true)) {
            // Op domain parkir (fase 5c): target = id entri (`pd_` + 12 hex),
            // payload = metadata entri yang divalidasi satu pintu
            // (`ParkedJobPayload`). Tanpa path filesystem & tanpa kredensial.
            return $this->createParkedServerJob($op, $target, $payload, $actorId);
        }

        if ($op === 'restore_archived') {
            // Dua penanda saja (`snapshot`, `target_name`) — bentuknya divalidasi
            // library yang sama dengan jalur lokal (`ResticRunner` /
            // `VolumeStateGuard`), jadi worker di agent tidak perlu menebak.
            $snapshot = is_scalar($payload['snapshot'] ?? null) ? trim((string) $payload['snapshot']) : '';
            $targetName = is_scalar($payload['target_name'] ?? null) ? trim((string) $payload['target_name']) : '';
            try {
                ResticRunner::assertSnapshotId($snapshot);
                VolumeStateGuard::assertVolumeName($targetName);
            } catch (\Throwable) {
                return $this->presenter->error(
                    'Op `restore_archived` butuh `snapshot` dan `target_name` (nama volume baru) yang sah.',
                    'invalid_request',
                    400
                );
            }

            $jobPayload['snapshot'] = $snapshot;
            $jobPayload['target_name'] = $targetName;

            return $this->launchServerJob($op, $target, $jobPayload, $actorId);
        }

        if ($op === 'template_pull') {
            // Fail-fast: slug wajib ada di checkout template **server ini**
            // (preflight library yang sama dengan jalur lokal `/nginx` tab
            // Template: slug dikenal, template valid, ada image, tidak ada run
            // yang masih berjalan). Pesan galatnya sudah menjelaskan sebabnya.
            $preflight = $this->templatePull()->preflight($target);
            if (!$preflight['ok']) {
                return $this->presenter->error((string) $preflight['error'], 'invalid_request', 400);
            }
        } else {
            // `self_update`: mode update + gerbang kompatibilitas **sisi agen**
            // (control plane yang terlalu tua tidak boleh memperbarui agen ini).
            if ($target !== DeployWorkerLauncher::AGENT_UPDATE_TARGET) {
                return $this->presenter->error(
                    '`target` op `self_update` wajib "' . DeployWorkerLauncher::AGENT_UPDATE_TARGET . '".',
                    'invalid_request',
                    400
                );
            }

            $updateMode = is_scalar($payload['update_mode'] ?? null) ? trim((string) $payload['update_mode']) : 'update';
            if (!in_array($updateMode, UpdateService::MODES, true)) {
                return $this->presenter->error('`update_mode` tidak dikenal (update|rollback).', 'invalid_request', 400);
            }

            $controlPlaneVersion = is_scalar($payload['control_plane_version'] ?? null)
                ? trim((string) $payload['control_plane_version'])
                : '';

            try {
                AgentVersionGate::assertControlPlaneCompatibleWithAgent($controlPlaneVersion);
            } catch (AgentError $e) {
                return $this->presenter->error($e->getMessage(), 'unsupported', 501);
            }

            $jobPayload['update_mode'] = $updateMode;
            $jobPayload['control_plane_version'] = $controlPlaneVersion;
        }

        return $this->launchServerJob($op, $target, $jobPayload, $actorId);
    }

    /**
     * Cabang {@see self::createServerJob()} untuk op **domain parkir**
     * (`parked_nginx_write|parked_nginx_remove|parked_ssl_issue|parked_ssl_revoke`).
     *
     * Kontrak payload (satu pintu {@see ParkedJobPayload}; hanya penanda, tanpa
     * path/kredensial) — satu bentuk per op: `target` (id `pd_` + 12 hex) untuk
     * semua op; `domain` + `parked_mode`/`parked_redirect_to`/
     * `parked_redirect_code`/`parked_ssl_active`/`parked_html` untuk op yang
     * merender vhost ({@see ParkedJobPayload::entry()}); `{target, domain}` saja
     * untuk remove/revoke ({@see ParkedJobPayload::targetOnly()}). Semua tolak ⇒
     * **400** `invalid_request` dengan pesan statis (tidak menggemakan nilai
     * payload).
     *
     * @param array<string,mixed> $payload payload mentah `POST /jobs`
     */
    private function createParkedServerJob(string $op, string $target, array $payload, string $actorId): Response
    {
        try {
            $parkedId = ParkedJobPayload::assertTarget($target);
        } catch (\Throwable) {
            return $this->presenter->error(
                '`target` op domain parkir wajib id entri ("pd_" + 12 karakter heksadesimal).',
                'invalid_request',
                400
            );
        }

        $jobPayload = ['target' => $parkedId];

        if (!ParkedJobPayload::needsEntry($op)) {
            // `parked_nginx_remove`/`parked_ssl_revoke`: `{target, domain}` —
            // domain tetap wajib (log/jejak operator menyebut vhost/sertifikat
            // mana yang diproses) tetapi mode/redirect/HTML tidak diminta.
            try {
                $targetOnly = ParkedJobPayload::targetOnly($op, $parkedId, $payload);
            } catch (\Throwable) {
                return $this->presenter->error(
                    'Payload op domain parkir tanpa render vhost tidak sah (domain wajib FQDN).',
                    'invalid_request',
                    400
                );
            }

            $jobPayload['domain'] = $targetOnly['domain'];

            return $this->launchServerJob($op, $parkedId, $jobPayload, $actorId);
        }

        try {
            $entry = ParkedJobPayload::entry($op, $parkedId, $payload);
            $html = ParkedJobPayload::html($payload);
        } catch (\Throwable) {
            return $this->presenter->error(
                'Payload op domain parkir tidak sah (domain/mode/redirect/HTML).',
                'invalid_request',
                400
            );
        }

        $jobPayload['domain'] = $entry['domain'];
        $jobPayload[ParkedJobPayload::MODE_FIELD] = $entry['mode'];
        if ($entry['mode'] === 'redirect') {
            $jobPayload[ParkedJobPayload::REDIRECT_TO_FIELD] = (string) $entry['redirect_to'];
            $jobPayload[ParkedJobPayload::REDIRECT_CODE_FIELD] = (int) $entry['redirect_code'];
        }
        $jobPayload[ParkedJobPayload::SSL_ACTIVE_FIELD] = $entry['ssl_status'] === 'active';
        if ($html !== '') {
            $jobPayload[ParkedJobPayload::HTML_FIELD] = $html;
        }

        return $this->launchServerJob($op, $parkedId, $jobPayload, $actorId);
    }

    /**
     * Catat & luncurkan job tingkat server — bagian ekor {@see self::createServerJob()},
     * satu implementasi untuk **semua** op tingkat server (termasuk yang targetnya
     * nama volume).
     *
     * @param array<string,mixed> $jobPayload payload yang sudah tervalidasi (hanya penanda)
     */
    private function launchServerJob(string $op, string $target, array $jobPayload, string $actorId): Response
    {
        $job = $this->jobs->create($op, $target, $jobPayload);
        $jobId = (string) $job['id'];

        // Log job = log worker (`runtime/logs/deploy/{target}.log`) — sama seperti
        // op app, hanya kuncinya target (bukan id app). Offset dipakai control
        // plane supaya baris run sebelumnya tidak terulang.
        $logOffset = $this->presenter->logOffset($target);

        $workerPid = 0;
        if (!$this->launcher->launch($target, $op, null, $actorId, $jobId, $workerPid)) {
            $this->jobs->update($jobId, static function (array &$record): void {
                $record['status'] = 'error';
                $record['message'] = 'Gagal menjalankan worker di server agent.';
                $record['error'] = 'Gagal spawn worker.';
                $record['finished_at'] = date('c');
            });

            return $this->presenter->error('Gagal menjalankan worker di server agent.', 'spawn_failed', 500, $jobId);
        }

        if ($workerPid > 0) {
            $this->jobs->update($jobId, static function (array &$record) use ($workerPid): void {
                $record['worker_pid'] = $workerPid;
            });
        }

        return json(['code' => 0, 'job_id' => $jobId, 'op' => $op, 'log_offset' => $logOffset]);
    }

    /**
     * Preflight tarik image template **server ini** — seam uji (null ⇒ bawaan
     * dengan path dari config). Dipakai op `template_pull` sebelum job dicatat,
     * supaya slug yang tidak ada di checkout template server ini ditolak lebih
     * awal dengan pesan jelas (bukan job yang gagal di tengah).
     */
    private function templatePull(): TemplatePullService
    {
        return $this->templatePull ?? new TemplatePullService(
            new TemplateCatalog(),
            new TemplatePullState((string) config('deploy.template_pull_run_dir', runtime_path('logs/template-pull')))
        );
    }
}
