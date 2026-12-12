#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Background worker deploy app.
 *
 *   php cli/deploy.php <appId> [deploy|rebuild|rollback|switch_branch|apply|stop|start|teardown|apply_env|apply_limits|apply_ports|adopt|nginx_write|nginx_remove|nginx_reload|ssl_issue|ssl_revoke|backup_run|restore|db_dump|restore_archived|template_pull|self_update|migration_push|migration_pull|parked_nginx_write|parked_nginx_remove|parked_ssl_issue|parked_ssl_revoke] [ref] [actorId]
 *
 * Untuk op **tingkat server** (`template_pull`, `self_update` — op yang tidak
 * terikat satu app) slot `appId` berisi *target*: slug template (pull) atau
 * `agent` (self-update). Keduanya dijalankan SEBELUM pemuatan app di store.
 *
 * Dipanggil detached oleh AppControllerBase (pcntl_fork + pcntl_exec) supaya request
 * HTTP tidak terblokir oleh operasi build yang lama. Pipeline:
 *   - muat app dari apps.json
 *   - update status tiap tahap (deploying / running / error)
 *   - jalankan deployer (deploy/rebuild/rollback/apply/apply_env/apply_limits/apply_ports/stop/start/teardown)
 *   - simpan hasil (containers, deploy_history, status) kembali ke apps.json
 * Log per-app ditulis ke runtime/logs/deploy/{appId}.log.
 *
 * Mode `apply` dipakai app mode compose (tanpa repo Git): ciptakan ulang
 * container dari file compose yang ada + image prebuilt (tanpa build).
 *
 * Sejak multi-server F1 worker ini juga dipakai **di server agent** (spawn oleh
 * `AgentJobController`): env `RAMES_JOB_ID` berisi id job agent sehingga status
 * job di `AgentJobStore` ditandai `running` → `done`/`error`. Tanpa env itu
 * (jalur control plane/manual) kelas `AgentJobStore` **tidak disentuh sama
 * sekali**. Mode `stop|start|teardown|apply_env` adalah op job yang sama —
 * daftar mode di bawah adalah **satu-satunya** sumbernya
 * (`DeployWorkerLauncher::MODES` mengikuti berkas ini, diverifikasi
 * `DeployWorkerLauncherTest`).
 *
 * F2 multi-server (Nginx/SSL): mode `nginx_write|nginx_remove|nginx_reload|
 * ssl_issue|ssl_revoke` menjalankan library Nginx/SSL **di server tempat worker
 * ini berjalan** (di agent: server itu sendiri). Tidak ada operasi container,
 * jadi mode ini tidak melewati gerbang kredit. Domain SSL dibaca dari
 * **payload job** (`domain`), dan kredensial DNS tidak pernah ikut payload —
 * agent memakai berkas kredensialnya sendiri.
 *
 * F4 multi-server (data): mode `backup_run|restore|db_dump` menjalankan backup
 * volume (restic/helper container), restore sadar-strategi, dan dump logis DB
 * **di daemon server itu** lewat `BackupJobRunner`. Payload job hanya memuat
 * `volume`/`snapshot`/`trigger` — kredensial restic/S3/DB/Cloudflare **tidak
 * pernah** dikirim control plane: server ini memakai env & berkas
 * kredensialnya sendiri.
 *
 * Fase 3 relokasi (klaim app lama): mode `adopt` **TIDAK men-deploy**. Worker
 * mencatat app ke proyeksi agent (metadata + managed env), memakai deploy key
 * yang sudah ditulis materializer sebelum spawn, lalu mengamati project compose
 * `apps.name` di Engine server ini untuk mengisi `containers`/`host_ports`.
 * Tidak ada `docker compose up/build`, tidak ada container/volume/vhost yang
 * disentuh — app sudah berjalan sebelum dashboard dipulihkan di server lain,
 * jadi adopsi hanya menyelaraskan state.
 *
 * F4 lanjutan (op tingkat server): mode `restore_archived` memulihkan volume
 * **arsip** (volume yang sudah dihapus, tanpa app) ke volume target BARU **di
 * server ini** — `VolumeArchiveRestore` (restic + `docker volume create`),
 * `VolumeStateGuard` tetap ditegakkan. Slot `appId` berisi **nama volume arsip**
 * dan `snapshot`/`target_name` dibaca dari payload job.
 *
 * Fase 4a relokasi (migrasi satu app): mode `migration_push|migration_pull`
 * memindahkan data app lewat repo restic migrasi (`RESTIC_MIGRATION_REPOSITORY`)
 * **di server ini** — `MigrationVolumes` + `MigrationFiles`, payload job hanya
 * `migration_id` + `include_files` + `include_volumes` + `include_app_dir`
 * (tanpa kredensial). `include_volumes=false` (default true) mematikan snapshot
 * named volume — `localize` di host yang sama hanya memindahkan berkas.
 * `include_app_dir=true` (default false) mem-backup/restore **seluruh direktori
 * app** (bukan hanya bind) karena root app agent ≠ root app lokal di host yang
 * sama. `push` berjalan di server sumber, `pull` di server tujuan (volume sudah
 * dibuat deploy target). Kedua mode tidak menyentuh compose/container/Nginx;
 * hasil mesin ditulis ke `result` rekaman job. Seam uji:
 * `RAMES_MIGRATION_VOLUMES_CLASS`, `RAMES_MIGRATION_FILES_CLASS`.
 *
 * Fase 5c (domain parkir di server agent): mode
 * `parked_nginx_write|parked_nginx_remove|parked_ssl_issue|parked_ssl_revoke`
 * **tidak terikat app** — slot `appId` berisi **id entri domain parkir** dan
 * payload job hanya memuat metadata entri (lihat
 * `app\library\Domain\ParkedJobPayload`): `{target, domain, parked_mode, …}`
 * untuk op yang merender vhost (write/issue) dan **hanya** `{target, domain}`
 * untuk `parked_nginx_remove` (hapus vhost) serta `parked_ssl_revoke` (cabut
 * sertifikat saja — vhost tidak disentuh). Worker ini menulis/menghapus
 * `_parked_{id}.conf` + berkas konten HTML, menerbitkan/mencabut sertifikat
 * Let's Encrypt **di server ini**, lalu reload Nginx di sini
 * (`app\library\Nginx\ParkedNginxOps`). Dashboard tidak lagi menulis Nginx
 * atau menjalankan certbot host-nya sendiri untuk domain parkir; tanggal
 * kedaluwarsa sertifikat dikembalikan lewat `result` rekaman job. Op ini
 * ditolak di luar mode runtime agent (`RAMES_MODE=agent`). Seam uji:
 * `RAMES_MODE` (self-update) tetap berlaku, dan reloader dapat diganti lewat
 * `RAMES_PARKED_RELOADER_CLASS` supaya uji worker tidak menuntut `docker`/Nginx
 * host; kelas `ParkedNginxOps` diuji langsung dengan fake penulis/reloader/issuer.
 */

use app\library\Agent\AgentAdoption;
use app\library\Agent\AgentAppProjection;
use app\library\Agent\AgentArtifactMaterializer;
use app\library\Agent\AgentJobStore;
use app\library\Auth\UserStore;
use app\library\Billing\BillingGate;
use app\library\Billing\InsufficientCredits;
use app\library\Deploy\DeployerFactory;
use app\library\Domain\AppDomains;
use app\library\Nginx\NginxReloader;
use app\library\SSL\SslChallengeVhost;
use app\library\SSL\SslIssuer;
use app\library\SSL\SslStateGuard;
use app\library\Storage\AppStore;
use app\library\Support\ProcessRunner;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../support/bootstrap.php';

$appId = $argv[1] ?? '';
$mode = $argv[2] ?? 'deploy';
$ref = $argv[3] ?? '';

// Daftar mode = satu sumber untuk `DeployWorkerLauncher::MODES` (capabilities
// agent) — jangan menyalinnya di tempat lain.
if ($appId === '' || !in_array($mode, ['deploy', 'rebuild', 'rollback', 'switch_branch', 'apply', 'stop', 'start', 'teardown', 'apply_env', 'apply_limits', 'apply_ports', 'adopt', 'nginx_write', 'nginx_remove', 'nginx_reload', 'ssl_issue', 'ssl_revoke', 'backup_run', 'restore', 'db_dump', 'restore_archived', 'template_pull', 'self_update', 'migration_push', 'migration_pull', 'parked_nginx_write', 'parked_nginx_remove', 'parked_ssl_issue', 'parked_ssl_revoke'], true) || (in_array($mode, ['rollback', 'switch_branch'], true) && $ref === '')) {
    fwrite(STDERR, "Usage: php cli/deploy.php <appId|target> [deploy|rebuild|rollback|switch_branch|apply|stop|start|teardown|apply_env|apply_limits|apply_ports|adopt|nginx_write|nginx_remove|nginx_reload|ssl_issue|ssl_revoke|backup_run|restore|db_dump|restore_archived|template_pull|self_update|migration_push|migration_pull|parked_nginx_write|parked_nginx_remove|parked_ssl_issue|parked_ssl_revoke] [ref] [actorId]\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Job-awareness agent (multi-server F1) — hanya aktif bila worker di-spawn oleh
// AgentJobController (env RAMES_JOB_ID). Jalur control plane/manual: env kosong
// ⇒ AgentJobStore TIDAK PERNAH disentuh (termasuk tidak dibaca/dibuat).
// `RAMES_JOB_DIR` (opsional) mengarahkan store ke direktori lain — dipakai uji
// supaya tidak menyentuh `runtime/agent-jobs` nyata; produksi memakai default.
// Seluruh penandaan bersifat best-effort: kegagalan menulis rekaman job tidak
// boleh menggagalkan deploy yang sedang berjalan.
// ---------------------------------------------------------------------------
$jobId = trim((string) getenv('RAMES_JOB_ID'));
$jobStore = null;
if ($jobId !== '') {
    $jobDir = trim((string) getenv('RAMES_JOB_DIR'));
    try {
        $jobStore = new AgentJobStore($jobDir !== '' ? $jobDir : null);
    } catch (\Throwable $ignored) {
        $jobStore = null;
    }
}

/**
 * Tandai rekaman job agent (no-op bila worker bukan bagian dari job agent).
 *
 * @param array<string,mixed> $patch
 */
$markJob = static function (array $patch) use ($jobStore, $jobId): void {
    if ($jobStore === null || $jobId === '') {
        return;
    }
    try {
        $jobStore->update($jobId, static function (array &$record) use ($patch): void {
            foreach ($patch as $key => $value) {
                $record[$key] = $value;
            }
        });
    } catch (\Throwable $ignored) {
        // job-awareness bukan bagian dari hasil deploy — jangan menggagalkannya.
    }
};

$markJob(['status' => 'running', 'started_at' => date('c')]);

// Payload job agent (mis. `preserve_volumes` untuk mode teardown) — hanya ada
// bila worker ini milik job agent.
$jobPayload = [];
if ($jobStore !== null && $jobId !== '') {
    try {
        $record = $jobStore->find($jobId);
        $jobPayload = is_array($record['payload'] ?? null) ? $record['payload'] : [];
    } catch (\Throwable $ignored) {
        $jobPayload = [];
    }
}

// ---------------------------------------------------------------------------
// Op **tingkat server** (F4 lanjutan): tarik image template, self-update agen,
// dan restore volume arsip. Tidak terikat satu app ⇒ slot `appId` berisi *target*
// (slug template / `agent` / nama volume arsip) dan blok ini berjalan SEBELUM
// pemuatan app di store. Semuanya adalah mode nyata
// `DeployWorkerLauncher::MODES` (capabilities agent ikut otomatis).
// ---------------------------------------------------------------------------
if ($mode === 'template_pull' || $mode === 'self_update' || $mode === 'restore_archived'
    || in_array($mode, \app\library\Deploy\DeployWorkerLauncher::PARKED_OPS, true)) {
    $target = trim($appId);
    $serverOpActor = trim((string) ($argv[4] ?? ''));

    $logDir = runtime_path('logs/deploy');
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }
    $logFile = $logDir . '/' . $target . '.log';
    file_put_contents($logFile, '[' . date('c') . "] start mode={$mode} target={$target}\n", FILE_APPEND);

    /** @var callable(string,string):void $logServerOp */
    $logServerOp = static function (string $stage, string $message) use ($logFile, $markJob): void {
        file_put_contents($logFile, '[' . date('c') . "] [{$stage}] {$message}" . PHP_EOL, FILE_APPEND);
        $markJob(['status' => 'running', 'stage' => $stage, 'message' => $message]);
    };

    try {
        if ($mode === 'template_pull') {
            // Mekanisme SAMA dengan jalur lokal (`/nginx` tab Template): preflight
            // `TemplatePullService` + worker `cli/pull.php` (TemplateCatalog +
            // `docker pull` per image). Bedanya di sini worker dijalankan
            // **sinkron** karena kita sendiri adalah worker job-nya — image tetap
            // masuk ke daemon server INI, bukan daemon control plane.
            $runDir = (string) config('deploy.template_pull_run_dir', runtime_path('logs/template-pull'));
            $pullScript = base_path(\app\library\Template\TemplatePullService::WORKER_SCRIPT);
            $service = new \app\library\Template\TemplatePullService(
                new \app\library\Template\TemplateCatalog(),
                new \app\library\Template\TemplatePullState($runDir),
                null,
                $pullScript
            );

            $preflight = $service->preflight($target);
            if (!$preflight['ok']) {
                throw new RuntimeException((string) $preflight['error']);
            }

            $images = $preflight['images'];
            $timeout = (int) config('deploy.template_pull_timeout', 1800);
            $logServerOp('template', 'Menarik ' . count($images) . ' image template "' . $target . '" di server ini …');

            $result = (new ProcessRunner())->run(
                [PHP_BINARY, $pullScript, $target, $serverOpActor],
                null,
                // Batas total = batas PER image × jumlah image + kelonggaran;
                // batas per image ditegakkan worker `cli/pull.php` sendiri.
                max(60, count($images) * ($timeout + 30))
            );

            // Laporan worker pull (state + log mentah `docker pull`) dicerminkan
            // ke log job supaya control plane melihat keluaran yang sesungguhnya.
            $pullState = new \app\library\Template\TemplatePullState($runDir);
            $pullRun = $pullState->run();
            if ($pullRun['log'] !== null) {
                $raw = $pullState->logTail($pullRun['log'], 200000);
                if ($raw !== '') {
                    file_put_contents($logFile, $raw, FILE_APPEND);
                }
            }
            foreach ($pullRun['results'] as $image) {
                $logServerOp('template', 'image ' . $image['image'] . ': ' . ($image['ok'] ? 'OK' : $image['message']));
            }

            if ($result['code'] !== 0 || $pullRun['result'] !== 'success') {
                $why = (string) ($pullRun['error'] ?? '');
                if ($why === '') {
                    $why = trim($result['stderr']) !== ''
                        ? trim($result['stderr'])
                        : 'worker tarik image keluar dengan kode ' . $result['code'] . ($result['timedOut'] ? ' (timeout)' : '');
                }
                throw new RuntimeException($why);
            }

            $markJob(['status' => 'done', 'stage' => null, 'message' => 'Selesai', 'error' => '', 'finished_at' => date('c')]);
            file_put_contents($logFile, '[' . date('c') . "] done\n", FILE_APPEND);
            exit(0);
        }

        // --- parked_* (domain parkir, fase 5c) -------------------------------
        // Aksi tulis domain parkir dijalankan DI SINI (server agent): vhost
        // `_parked_{id}.conf`, berkas konten HTML, certbot, dan reload Nginx
        // host ini. Payload job hanya memuat penanda (id/domain + mode/redirect/
        // HTML untuk op yang merender vhost; op hapus cukup domain) — path
        // berasal dari konfigurasi server ini sehingga tidak ada path traversal,
        // dan kredensial certbot dibaca dari berkas milik server ini (tidak
        // pernah melintas HTTP).
        if (in_array($mode, \app\library\Deploy\DeployWorkerLauncher::PARKED_OPS, true)) {
            // Defense-in-depth: aksi tulis domain parkir hanya bermakna di server
            // pemilik vhost (agent). Control plane tidak pernah menulis Nginx
            // domain parkir (entri `local` legacy read-only) — permintaan op ini
            // di dashboard ditolak alih-alih menulis Nginx host dashboard.
            if ((string) config('deploy.mode') !== 'agent') {
                throw new RuntimeException(
                    'Op domain parkir hanya berlaku di server agent (RAMES_MODE=agent); '
                    . 'dashboard tidak menulis vhost domain parkir.'
                );
            }

            $parkedId = \app\library\Domain\ParkedJobPayload::assertTarget($target);

            // Seam uji (pola `RAMES_BACKUP_RUNNER_CLASS`): reloader pengganti
            // supaya uji worker tidak menuntut `docker`/Nginx host. Produksi:
            // `NginxReloader` (helper container di server ini).
            $parkedReloader = new NginxReloader();
            $parkedReloaderClass = trim((string) getenv('RAMES_PARKED_RELOADER_CLASS'));
            if ($parkedReloaderClass !== '' && class_exists($parkedReloaderClass)) {
                $candidate = new $parkedReloaderClass();
                if ($candidate instanceof NginxReloader) {
                    $parkedReloader = $candidate;
                }
            }

            // Direktori Nginx host pemilik vhost: **selalu** dari konfigurasi
            // server ini (bukan payload). `RAMES_PARKED_NGINX_*` hanya seam uji
            // (env `.env` produksi memakai `NGINX_CONF_PATH`/`NGINX_ENABLED_PATH`
            // yang tidak bisa ditimpa env proses) supaya uji worker memakai
            // direktori temp, bukan `/etc/nginx` host.
            $parkedConfPath = trim((string) getenv('RAMES_PARKED_NGINX_CONF_PATH'));
            if ($parkedConfPath === '') {
                $parkedConfPath = (string) config('deploy.nginx_conf_path', '/etc/nginx/sites-available');
            }
            $parkedEnabledPath = trim((string) getenv('RAMES_PARKED_NGINX_ENABLED_PATH'));
            if ($parkedEnabledPath === '') {
                $parkedEnabledPath = (string) config('deploy.nginx_enabled_path', '/etc/nginx/sites-enabled');
            }

            $parkedOps = new \app\library\Nginx\ParkedNginxOps(
                new \app\library\Nginx\ParkedNginxConfig(
                    new \app\library\Nginx\NginxConfigGenerator($parkedConfPath, $parkedEnabledPath)
                ),
                new \app\library\Domain\ParkedDomainContent(
                    (string) config('deploy.parked_root', base_path() . '/database/parked')
                ),
                $parkedReloader,
                new SslIssuer(),
                (string) config('deploy.ssl_webroot', base_path() . '/webroot'),
                (string) config('deploy.letsencrypt_path', '/etc/letsencrypt')
            );

            // Dua kontrak payload yang tidak saling bertentangan:
            //  - `parked_nginx_remove`/`parked_ssl_revoke` ⇒ `{target, domain}`
            //    saja (remove menghapus vhost, revoke hanya mencabut sertifikat;
            //    mode/redirect/HTML tidak pernah dikirim);
            //  - op yang merender vhost (write/issue) ⇒ dokumen entri penuh + HTML.
            if (\app\library\Domain\ParkedJobPayload::needsEntry($mode)) {
                $parkedEntry = \app\library\Domain\ParkedJobPayload::entry($mode, $parkedId, $jobPayload);
                $parkedHtml = \app\library\Domain\ParkedJobPayload::html($jobPayload);
            } else {
                $parkedEntry = \app\library\Domain\ParkedJobPayload::targetOnly($mode, $parkedId, $jobPayload);
                $parkedHtml = '';
            }
            $logServerOp('parked', 'Menjalankan ' . $mode . ' untuk ' . $parkedEntry['domain'] . ' di server ini …');

            $result = match ($mode) {
                'parked_nginx_write' => $parkedOps->write($parkedEntry, $parkedHtml),
                'parked_nginx_remove' => $parkedOps->remove($parkedEntry),
                'parked_ssl_issue' => $parkedOps->issueSsl($parkedEntry, $parkedHtml),
                'parked_ssl_revoke' => $parkedOps->revoke($parkedEntry),
                default => throw new RuntimeException('Op domain parkir tidak dikenal: ' . $mode . '.'),
            };

            $markJob([
                'status' => 'done',
                'stage' => null,
                'message' => (string) ($result['message'] ?? 'Selesai'),
                'error' => '',
                'finished_at' => date('c'),
                // Tanggal kedaluwarsa sertifikat (bila ada) dibaca control plane
                // lewat `GET /jobs/{id}` → `result`.
                'result' => is_array($result) ? array_filter(
                    ['expires_at' => $result['expires_at'] ?? null],
                    static fn (mixed $value): bool => $value !== null
                ) : [],
            ]);
            file_put_contents($logFile, '[' . date('c') . "] done\n", FILE_APPEND);
            exit(0);
        }

        // --- restore_archived ------------------------------------------------
        // Restore volume ARSIP (volume yang sudah dihapus, tanpa app) ke volume
        // target BARU — dijalankan DI SINI (worker di server agent), memakai repo
        // restic & daemon server ini. `VolumeStateGuard` tetap ditegakkan:
        // snapshot filesystem hanya sah bila tidak ada container yang me-mount
        // volume itu. Kelas yang sama dipakai jalur lokal (`cli/backup.php`).
        if ($mode === 'restore_archived') {
            $snapshot = trim((string) ($jobPayload['snapshot'] ?? ''));
            $targetName = trim((string) ($jobPayload['target_name'] ?? ''));
            if ($snapshot === '' || $targetName === '') {
                throw new RuntimeException('Payload job tidak memuat `snapshot`/`target_name` — restore arsip dibatalkan.');
            }

            /** @var callable(string,string):void $projectLog */
            $projectLog = static function (string $project, string $message) use ($logServerOp): void {
                $logServerOp('restore', $message);
            };

            // Seam uji (pola `RAMES_BACKUP_RUNNER_CLASS`): kelas pengganti
            // `VolumeArchiveRestore` supaya uji CLI tidak menuntut Docker/restic
            // nyata. Produksi: kosong.
            $restorerClass = trim((string) getenv('RAMES_BACKUP_ARCHIVE_RESTORE_CLASS'));
            /** @var app\library\Backup\VolumeArchiveRestore $restorer */
            $restorer = ($restorerClass !== '' && class_exists($restorerClass))
                ? new $restorerClass(null, null, null, null, null, $projectLog)
                : new \app\library\Backup\VolumeArchiveRestore(null, null, null, null, null, $projectLog);

            $logServerOp('restore', "Memulihkan volume arsip {$target} → {$targetName} di server ini (snapshot {$snapshot}) ...");
            $result = $restorer->run($target, $snapshot, $targetName);

            $markJob([
                'status' => 'done',
                'stage' => null,
                'message' => (string) ($result['message'] ?? 'Selesai'),
                'error' => '',
                'finished_at' => date('c'),
            ]);
            file_put_contents($logFile, '[' . date('c') . "] done\n", FILE_APPEND);
            exit(0);
        }

        // --- self_update -----------------------------------------------------
        // Self-update agen dijalankan DI SINI (pola yang sama dengan self-update
        // dashboard): helper container di luar compose project lewat
        // `UpdateService` — proses ini tidak pernah me-recreate container yang
        // menjalankannya sendiri, dan control plane tidak pernah menjalankannya.
        if ((string) config('deploy.mode') !== 'agent') {
            throw new RuntimeException(
                'Op `self_update` hanya berlaku di server agent (RAMES_MODE=agent); dashboard diperbarui lewat '
                . 'halaman Config → tab Update.'
            );
        }

        // Gerbang kompatibilitas: control plane yang terlalu tua tidak boleh
        // memperbarui agen ini (satu sumber: AgentVersionGate).
        \app\library\Update\AgentVersionGate::assertControlPlaneCompatibleWithAgent(
            (string) ($jobPayload['control_plane_version'] ?? '')
        );

        $updateMode = trim((string) ($jobPayload['update_mode'] ?? 'update'));
        if (!in_array($updateMode, selfUpdateModes(), true)) {
            throw new RuntimeException('Mode self-update tidak dikenal: ' . $updateMode . '.');
        }

        $updater = selfUpdateRunner();
        $preflight = $updater->preflight();
        if (!$preflight['ok']) {
            throw new RuntimeException('Prasyarat self-update belum terpenuhi: ' . implode(' ', $preflight['errors']));
        }

        $logServerOp('update', 'Menjalankan self-update agen (mode ' . $updateMode . ') lewat helper container …');
        $started = $updater->start($updateMode, $serverOpActor);

        $markJob([
            'status' => 'done',
            'stage' => null,
            'message' => 'Self-update agen dijalankan (helper ' . (string) ($started['container'] ?? '-') . ').',
            'error' => '',
            'finished_at' => date('c'),
        ]);
        file_put_contents($logFile, '[' . date('c') . "] done\n", FILE_APPEND);
        exit(0);
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        file_put_contents($logFile, '[' . date('c') . "] ERROR: {$msg}\n", FILE_APPEND);
        $markJob(['status' => 'error', 'stage' => null, 'message' => $msg, 'error' => $msg, 'finished_at' => date('c')]);
        exit(1);
    }
}

$store = new AppStore();
$app = $store->find($appId);
if ($app === null) {
    $markJob(['status' => 'error', 'error' => "App tidak ditemukan: {$appId}", 'message' => "App tidak ditemukan: {$appId}", 'finished_at' => date('c')]);
    fwrite(STDERR, "App tidak ditemukan: {$appId}\n");
    exit(1);
}

$logDir = runtime_path('logs/deploy');
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
$logFile = $logDir . '/' . $appId . '.log';
file_put_contents($logFile, '[' . date('c') . "] start mode={$mode}\n", FILE_APPEND);

// ---------------------------------------------------------------------------
// Guard SSL **host-local** (dijalankan SEBELUM dispatch mode terikat app).
//
// Sertifikat Let's Encrypt tinggal di host yang menerbitkannya; metadata SSL
// di apps.json ikut tersalin saat migrasi/restore/clone sedangkan
// `/etc/letsencrypt` tidak. Vhost 443 yang dirender dari status `active` basi
// membuat `nginx -t` di host ini gagal (`cannot load certificate …`), sehingga
// reload SEBELUM penerbitan (`SslChallengeVhost::ensure()` pada `ssl_issue`)
// dan SEMUA penulisan vhost/reload berikutnya ikut gagal — domain baru lalu
// tampil sebagai "Welcome to Nginx". Guard menonaktifkan slot yang
// sertifikatnya tidak ada (domain tidak diubah), lalu `$app` dimuat ulang agar
// renderer/deployer memakai state yang sudah bersih.
//
// Best-effort: kegagalan guard tidak boleh menggagalkan mode apa pun.
// ---------------------------------------------------------------------------
try {
    $sslWarnings = (new SslStateGuard())->pruneMissing($store, $appId);
} catch (\Throwable $ignored) {
    $sslWarnings = [];
}
foreach ($sslWarnings as $sslWarning) {
    file_put_contents($logFile, '[' . date('c') . "] [ssl] {$sslWarning}" . PHP_EOL, FILE_APPEND);
    $markJob(['status' => 'running', 'stage' => 'ssl', 'message' => $sslWarning]);
}
// Muat ulang dokumen app supaya mode berikutnya memakai status SSL terbaru
// (guard sudah menonaktifkan slot tanpa sertifikat).
$app = $store->find($appId) ?? $app;

// ---------------------------------------------------------------------------
// Adopsi app lama (Fase 3 relokasi) — **bukan deploy**.
//
// Server ini dulu dashboard; container app-nya masih berjalan. Control plane
// baru (hasil restore) hanya perlu menyelaraskan state: proyeksi app di server
// ini (metadata + managed env, deploy key sudah ditulis materializer SEBELUM
// spawn — payload job tidak pernah memuat secret) lalu observasi Engine untuk
// `containers`/`host_ports`. Tidak ada `docker compose up/build`, tidak ada
// container/volume/vhost yang disentuh, dan tidak melewati gerbang kredit
// (gerbang itu menilai operasi build/up).
//
// Seam uji `RAMES_ADOPTION_CLASS` (pola `RAMES_BACKUP_RUNNER_CLASS`): kelas
// pengganti `AgentAdoption` supaya uji worker tidak menuntut Docker/Engine
// nyata. Produksi tidak pernah mengisinya.
// ---------------------------------------------------------------------------
if ($mode === 'adopt') {
    /** @var callable(string,string):void $logAdopt */
    $logAdopt = function (string $stage, string $message) use ($logFile, $markJob): void {
        file_put_contents($logFile, '[' . date('c') . "] [{$stage}] {$message}" . PHP_EOL, FILE_APPEND);
        $markJob(['status' => 'running', 'stage' => $stage, 'message' => $message]);
    };

    try {
        $adoptionClass = trim((string) getenv('RAMES_ADOPTION_CLASS'));
        /** @var AgentAdoption $adoption */
        $adoption = ($adoptionClass !== '' && class_exists($adoptionClass))
            ? new $adoptionClass()
            : new AgentAdoption();

        $logAdopt('adopt', 'Mencatat app "' . (string) ($app['name'] ?? $appId) . '" di server ini (tanpa deploy ulang) ...');
        $result = $adoption->adopt($app, []);

        $message = trim((string) ($result['message'] ?? '')) !== ''
            ? (string) $result['message']
            : 'App diadopsi tanpa deploy ulang.';

        $store->update($appId, static function (array &$s) use ($result, $message): void {
            $s['stage'] = null;
            $s['error'] = null;
            $s['message'] = $message;

            // State hanya ditimpa bila pengamatan Engine berhasil; kegagalan
            // membaca Engine TIDAK mengosongkan data yang sudah ada (adopt
            // bukan deploy — jangan merusak salinan state control plane).
            if (is_string($result['status'] ?? null) && $result['status'] !== '') {
                $s['status'] = (string) $result['status'];
            }
            if (is_array($result['containers'] ?? null)) {
                $s['containers'] = $result['containers'];
            }
            if (array_key_exists('host_ports', $result)) {
                if (is_array($result['host_ports']) && $result['host_ports'] !== []) {
                    $s['host_ports'] = $result['host_ports'];
                } elseif (is_array($result['host_ports'])) {
                    unset($s['host_ports']);
                }
            }
        });

        $logAdopt('done', $message);
        $markJob(['status' => 'done', 'stage' => null, 'message' => $message, 'error' => '', 'finished_at' => date('c')]);
        file_put_contents($logFile, '[' . date('c') . "] done\n", FILE_APPEND);
        exit(0);
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        file_put_contents($logFile, '[' . date('c') . "] ERROR: {$msg}\n", FILE_APPEND);
        try {
            // Status deploy TIDAK diubah: adopsi gagal tidak berarti app-nya
            // mati (container lama masih berjalan). Cukup pesan galatnya.
            $store->update($appId, static function (array &$s) use ($msg): void {
                $s['stage'] = null;
                $s['message'] = $msg;
                $s['error'] = $msg;
            });
        } catch (\Throwable $ignored) {
            // Store bermasalah: jangan menutupi galat adopsi yang sebenarnya.
        }
        $markJob(['status' => 'error', 'stage' => null, 'message' => $msg, 'error' => $msg, 'finished_at' => date('c')]);
        exit(1);
    }
}

// ---------------------------------------------------------------------------
// Migrasi data app antar-server (relokasi fase 4a) — dijalankan **DI server
// tempat worker ini berjalan**: `migration_push` di server sumber,
// `migration_pull` di server tujuan. Memakai repo restic migrasi server ini
// (`RESTIC_MIGRATION_REPOSITORY`) dan daemon/berkas kredensialnya sendiri —
// payload job tidak pernah memuat kredensial.
//
// Tidak menyentuh compose/container/Nginx: hanya volume project + berkas bind
// di dalam direktori app. `VolumeStateGuard` menolak bila masih ada container
// project berjalan (pemanggil sudah menghentikan app). Ringkasan mesin ditulis
// ke `result` rekaman job agar control plane tidak perlu menebak dari log.
// ---------------------------------------------------------------------------
if (in_array($mode, ['migration_push', 'migration_pull'], true)) {
    /** @var callable(string,string):void $logMigration */
    $logMigration = function (string $stage, string $message) use ($logFile, $markJob): void {
        file_put_contents($logFile, '[' . date('c') . "] [{$stage}] {$message}" . PHP_EOL, FILE_APPEND);
        $markJob(['status' => 'running', 'stage' => $stage, 'message' => $message]);
    };

    try {
        $migrationId = (string) ($jobPayload['migration_id'] ?? '');
        try {
            $migrationId = \app\library\Relocate\MigrationRepo::assertMigrationId($migrationId);
        } catch (\InvalidArgumentException) {
            throw new RuntimeException('Payload job tidak memuat `migration_id` yang sah — migrasi dibatalkan.');
        }

        $includeFiles = array_key_exists('include_files', $jobPayload)
            ? (bool) $jobPayload['include_files']
            : true;
        // `include_volumes` opsional (default true). `false` = snapshot berkas
        // saja (mis. `localize` di host yang sama): volume bernama TIDAK
        // di-snapshot maupun di-restore.
        $includeVolumes = array_key_exists('include_volumes', $jobPayload)
            ? (bool) $jobPayload['include_volumes']
            : true;
        // `include_app_dir` opsional (default false): `true` = snapshot/restore
        // **seluruh direktori app**, bukan hanya bind yang dideklarasikan
        // compose. `localize` memakai ini karena root app agent berbeda dari
        // root app lokal (container dashboard tidak me-mount direktori agent).
        $includeAppDir = array_key_exists('include_app_dir', $jobPayload)
            ? (bool) $jobPayload['include_app_dir']
            : false;

        $repo = new \app\library\Relocate\MigrationRepo();
        // Pesan actionable bila repo migrasi server ini belum dikonfigurasi.
        $repo->assertConfigured();

        /** @var callable(string,string):void $projectLog */
        $projectLog = static function (string $project, string $message) use ($logMigration): void {
            $logMigration('migration', $message);
        };

        // Seam uji (pola `RAMES_BACKUP_RUNNER_CLASS`): kelas pengganti service
        // supaya uji worker tidak menuntut Docker/restic nyata. Produksi: kosong.
        $volumesClass = trim((string) getenv('RAMES_MIGRATION_VOLUMES_CLASS'));
        $filesClass = trim((string) getenv('RAMES_MIGRATION_FILES_CLASS'));

        /** @var \app\library\Relocate\MigrationVolumes $volumes */
        $volumes = ($volumesClass !== '' && class_exists($volumesClass))
            ? new $volumesClass(null, $repo, null, null, $projectLog)
            : new \app\library\Relocate\MigrationVolumes(null, $repo, null, null, $projectLog);
        /** @var \app\library\Relocate\MigrationFiles $files */
        $files = ($filesClass !== '' && class_exists($filesClass))
            ? new $filesClass(null, $repo, null, null, $projectLog)
            : new \app\library\Relocate\MigrationFiles(null, $repo, null, null, $projectLog);

        $logMigration('migration', ($mode === 'migration_push' ? 'Mengirim' : 'Memulihkan')
            . ' data app "' . (string) ($app['name'] ?? $appId) . '" (migrasi ' . $migrationId . ') ...');

        if ($mode === 'migration_push') {
            $volumesResult = $includeVolumes ? $volumes->push($app, $migrationId) : [];
            $filesResult = $includeFiles
                ? $files->push($app, $migrationId, $includeAppDir)
                : ['status' => 'skipped', 'paths' => [], 'snapshot' => null];
        } else {
            $volumesResult = $includeVolumes ? $volumes->pull($app, $migrationId) : [];
            $filesResult = $includeFiles
                ? $files->pull($app, $migrationId, $includeAppDir)
                : ['status' => 'skipped', 'paths' => [], 'snapshot' => null];
        }

        $filesStatus = (string) ($filesResult['status'] ?? 'skipped');
        $message = 'volume: ' . count($volumesResult) . ', files: ' . $filesStatus;
        $logMigration('done', $message);

        $markJob([
            'status' => 'done',
            'stage' => null,
            'message' => $message,
            'error' => '',
            'result' => ['volumes' => $volumesResult, 'files' => $filesResult],
            'finished_at' => date('c'),
        ]);
        file_put_contents($logFile, '[' . date('c') . "] done\n", FILE_APPEND);
        exit(0);
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        file_put_contents($logFile, '[' . date('c') . "] ERROR: {$msg}\n", FILE_APPEND);
        $markJob(['status' => 'error', 'stage' => null, 'message' => $msg, 'error' => $msg, 'finished_at' => date('c')]);
        exit(1);
    }
}

// ---------------------------------------------------------------------------
// Operasi Nginx & SSL (multi-server F2) — dijalankan DI server tempat worker ini
// berjalan (di server agent: server itu sendiri), memakai library Nginx/SSL yang
// sama dengan jalur deploy (`DeployerFactory::createForApp()` ⇒ `LocalDeployer`
// + `NginxReloader`/`SslIssuer`). Tidak menyentuh container ⇒ tidak melewati
// gerbang kredit (gerbang itu menilai operasi build/up).
//
// Domain SSL datang dari **payload job** (`domain`); kredensial DNS tidak pernah
// ikut payload — agent memakai berkas kredensial yang sudah ada di server itu
// (`CLOUDFLARE_CREDS` pada konfigurasi server tersebut).
// ---------------------------------------------------------------------------
if (in_array($mode, ['nginx_write', 'nginx_remove', 'nginx_reload', 'ssl_issue', 'ssl_revoke'], true)) {
    /** @var callable(string,string):void */
    $logOp = function (string $stage, string $message) use ($logFile, $markJob): void {
        file_put_contents($logFile, '[' . date('c') . "] [{$stage}] {$message}" . PHP_EOL, FILE_APPEND);
        $markJob(['status' => 'running', 'stage' => $stage, 'message' => $message]);
    };

    /** Reload Nginx host ini (best-effort; kegagalan dilaporkan, tidak melempar). */
    $reloadNginx = function () use ($logOp): bool {
        try {
            $reload = (new NginxReloader())->reload();
            $logOp('nginx', $reload['ok'] ? 'Reload Nginx berhasil.' : 'Reload Nginx GAGAL: ' . ($reload['error'] ?? ''));

            return (bool) $reload['ok'];
        } catch (\Throwable $e) {
            $logOp('nginx', 'Reload Nginx gagal: ' . $e->getMessage());

            return false;
        }
    };

    /** Domain target SSL dari payload job (dinormalisasi). */
    $jobDomain = AppDomains::normalizeDomain((string) ($jobPayload['domain'] ?? ''));

    /** Slot SSL app untuk domain tersebut; melempar bila domain bukan milik app ini. */
    $sslSlotFor = static function (array $state) use ($jobDomain, $appId): string {
        if ($jobDomain === '') {
            throw new RuntimeException('Operasi SSL tanpa `domain` di payload job — penerbitan dibatalkan.');
        }

        $slot = AppDomains::slotOf($state, $jobDomain);
        if ($slot === null) {
            throw new RuntimeException("Domain {$jobDomain} bukan subdomain/custom domain/domain tambahan app {$appId}.");
        }

        return $slot;
    };

    try {
        $deployer = DeployerFactory::createForApp($app);

        if ($mode === 'nginx_write') {
            $logOp('nginx', 'Menulis config Nginx ...');
            $deployer->writeNginxConfig($app);
            $reloadNginx();
        } elseif ($mode === 'nginx_remove') {
            $logOp('nginx', 'Menghapus config Nginx ...');
            $deployer->removeNginxConfig($app);
            $reloadNginx();
        } elseif ($mode === 'nginx_reload') {
            $logOp('nginx', 'Reload Nginx ...');
            if (!$reloadNginx()) {
                throw new RuntimeException('Reload Nginx di server ini GAGAL (lihat log di atas).');
            }
        } else {
            // ssl_issue / ssl_revoke — sertifikat diterbitkan/dicabut DI SERVER INI
            // (certbot + {deploy.letsencrypt_path} milik server ini).
            $slot = $sslSlotFor($app);
            $issuer = new SslIssuer();

            if ($mode === 'ssl_issue') {
                if (!SslIssuer::isPublicDomain($jobDomain)) {
                    throw new RuntimeException("Domain {$jobDomain} bukan domain publik — SSL otomatis tidak didukung (mis. TLD .local).");
                }
                $logOp('issue', "Menerbitkan sertifikat untuk {$jobDomain} ...");
                // Vhost ditulis ulang + Nginx di-reload SEBELUM certbot: blok
                // `location ^~ /.well-known/acme-challenge/` harus dimuat dari
                // webroot yang dipakai certbot SEKARANG. Vhost basi membuat
                // nginx menyajikan path itu dari `root` lama ⇒ Let's Encrypt
                // menerima 404 walau berkasnya ada. Kegagalan reload di sini
                // sengaja FATAL (beda dengan mode `nginx_write`).
                (new SslChallengeVhost())->ensure($app, $deployer, $logOp);
                $issuer->issue($jobDomain);
                $expires = $issuer->certExpiry($jobDomain);
                $store->update($appId, static function (array &$s) use ($slot, $expires): void {
                    AppDomains::writeStatus($s, $slot, [
                        'ssl_status' => 'active',
                        'ssl_stage' => null,
                        'ssl_message' => null,
                        'ssl_error' => null,
                        'ssl_expires_at' => $expires,
                    ]);
                    if ($slot === AppDomains::SLOT_PRIMARY) {
                        $s['custom_needs_ssl'] = false;
                    } elseif ($slot === AppDomains::SLOT_SUBDOMAIN) {
                        $s['needs_ssl'] = false;
                    }
                });
            } else {
                $logOp('revoke', "Mencabut sertifikat {$jobDomain} ...");
                $issuer->revoke($jobDomain);
                $store->update($appId, static function (array &$s) use ($slot): void {
                    AppDomains::writeStatus($s, $slot, [
                        'ssl_status' => 'disabled',
                        'ssl_stage' => null,
                        'ssl_message' => null,
                        'ssl_error' => null,
                        'ssl_expires_at' => null,
                    ]);
                });
            }

            // Config ditulis ulang dari state SSL yang baru (vhost dengan/tanpa
            // 443) lalu di-reload. Pakai state terbaru, bukan $app lama.
            $fresh = $store->find($appId) ?? $app;
            $logOp('nginx', 'Menulis ulang config Nginx ...');
            $deployer->writeNginxConfig($fresh);
            $reloadNginx();
        }

        $markJob(['status' => 'done', 'stage' => null, 'message' => 'Selesai', 'finished_at' => date('c')]);
        file_put_contents($logFile, '[' . date('c') . "] done\n", FILE_APPEND);
        exit(0);
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        file_put_contents($logFile, '[' . date('c') . "] ERROR: {$msg}\n", FILE_APPEND);
        $markJob(['status' => 'error', 'stage' => null, 'message' => $msg, 'error' => $msg, 'finished_at' => date('c')]);
        exit(1);
    }
}

// ---------------------------------------------------------------------------
// Backup/restore/dump volume (multi-server F4, plan §4.3/§5) — dijalankan **DI
// server tempat worker ini berjalan** (di server agent: server itu sendiri),
// memakai daemon & kredensial server itu (`VolumeBackupService`/
// `VolumeRestoreService`/`DumpRunner` lewat `BackupJobRunner`).
//
// Kredensial: payload job **tidak pernah** memuat kredensial restic/S3/DB —
// hanya `volume` (dan `snapshot`/`trigger`/`backup_mode`). Server ini memakai
// env/berkas kredensialnya sendiri (`CredentialEnvFile`, 0600), sama seperti
// jalur lokal.
// Nama volume & id snapshot divalidasi library (`VolumeStateGuard`,
// `ResticRunner::assertSnapshotId`) sebelum efek samping apa pun.
//
// Tidak melewati gerbang kredit: gerbang itu menilai operasi build/up container
// app, sedangkan backup/restore memakai jalur `cli/backup.php` yang juga tidak
// digerbang (biaya backup ditagih lewat `BackupUsage` dari registry).
// ---------------------------------------------------------------------------
if (in_array($mode, ['backup_run', 'restore', 'db_dump'], true)) {
    /** @var callable(string,string):void */
    $logOp = function (string $stage, string $message) use ($logFile, $markJob): void {
        file_put_contents($logFile, '[' . date('c') . "] [{$stage}] {$message}" . PHP_EOL, FILE_APPEND);
        $markJob(['status' => 'running', 'stage' => $stage, 'message' => $message]);
    };

    try {
        $volume = trim((string) ($jobPayload['volume'] ?? ''));
        $trigger = trim((string) ($jobPayload['trigger'] ?? 'manual'));
        // Mode retensi diputuskan control plane dan dikirim sebagai penanda
        // `backup_mode` (op `backup_run` saja). Absen/invalid ⇒ `snapshot`
        // (kompatibel dengan control plane lama).
        $backupMode = (string) ($jobPayload['backup_mode'] ?? 'snapshot');
        $snapshot = trim((string) ($jobPayload['snapshot'] ?? ''));
        if ($volume === '') {
            throw new RuntimeException('Payload job tidak memuat `volume` — operasi backup/restore dibatalkan.');
        }

        // Seam uji (pola `DEPLOYER_CLASS`): kelas pengganti `BackupJobRunner`
        // supaya uji CLI tidak menuntut Docker/restic nyata. Produksi: kosong.
        $runnerClass = trim((string) getenv('RAMES_BACKUP_RUNNER_CLASS'));
        /** @var app\library\Backup\BackupJobRunner $runner */
        $runner = ($runnerClass !== '' && class_exists($runnerClass))
            ? new $runnerClass()
            : new \app\library\Backup\BackupJobRunner();

        /** @var callable(string,string):void $projectLog */
        $projectLog = static function (string $project, string $message) use ($logOp): void {
            $logOp('backup', $message);
        };

        if ($mode === 'backup_run') {
            $logOp('backup', "Menjalankan backup volume {$volume} (trigger {$trigger}, mode {$backupMode}) ...");
            $result = $runner->runBackup($volume, $trigger, $projectLog, $backupMode);
        } elseif ($mode === 'restore') {
            if ($snapshot === '') {
                throw new RuntimeException('Payload job tidak memuat `snapshot` — restore dibatalkan.');
            }
            $logOp('restore', "Memulihkan volume {$volume} dari snapshot {$snapshot} ...");
            $result = $runner->restoreVolume($volume, $snapshot, $appId, $projectLog);
        } else {
            $logOp('dump', "Dump database volume {$volume} ...");
            $result = $runner->dbDump($volume, $appId, $projectLog);
        }

        $message = (string) ($result['message'] ?? 'Selesai');
        $markJob(['status' => 'done', 'stage' => null, 'message' => $message, 'error' => '', 'finished_at' => date('c')]);
        file_put_contents($logFile, '[' . date('c') . "] done\n", FILE_APPEND);
        exit(0);
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        file_put_contents($logFile, '[' . date('c') . "] ERROR: {$msg}\n", FILE_APPEND);
        $markJob(['status' => 'error', 'stage' => null, 'message' => $msg, 'error' => $msg, 'finished_at' => date('c')]);
        exit(1);
    }
}

// Gerbang kredit (pertahanan berlapis) — jalankan SEBELUM compose/dispatcher.
// Aturan SAMA dengan controller (AppControllerBase::billingAssertCanStart()) — DUA
// subjek berurutan, agar controller & worker tidak berbeda putusan:
//   - aktor admin (argv[4]) ATAU owner admin ⇒ tidak pernah diblokir kredit;
//   - (4) aktor dinilai lebih dulu (bila ada) — member tanpa saldo diblokir di
//     sini walau ownernya kaya; tanpa aktor (pemanggil lama) ⇒ owner saja;
//   - (5) pembayar/owner dinilai bila berbeda dari aktor — app yang dibagikan
//     tetap ditagih ke ownernya; owner tak diketahui ⇒ jatuh ke aktor (selaras
//     `billingPayerFor()`), dan tanpa aktor maupun owner ⇒ dilewati (jangan
//     mengunci app).
// Saldo kurang ⇒ app ditandai error & worker keluar non-zero tanpa menyentuh
// Docker. `findPublicById` me-resolve role (migrasi lazy user pertama = admin)
// agar admin legacy tetap bebas, sama seperti jalur HTTP. InsufficientCredits =
// blokir fungsional (bukan otorisasi — itu urusan AppAccess/AuthMiddleware).
try {
    $actorId = trim((string) ($argv[4] ?? ''));
    $ownerId = (string) ($app['owner_id'] ?? '');
    $users = new UserStore();
    $gate = new BillingGate(null, null, $users);
    $owner = $ownerId === '' ? null : $users->findPublicById($ownerId);
    $actor = $actorId === '' ? null : $users->findPublicById($actorId);

    $exempt = static fn (?array $u): bool => $u !== null && $gate->isExempt($u);

    if (!$exempt($actor) && !$exempt($owner)) {
        // (4) Aktor dinilai lebih dulu (bila ada); tanpa aktor ⇒ owner saja.
        $gate->assertCanStart($app, $actor ?? $owner);
        // (5) Pembayar/owner bila berbeda dari aktor.
        if ($owner !== null && $actor !== null && (string) $actor['id'] !== (string) $owner['id']) {
            $gate->assertCanStart($app, $owner);
        }
    }
} catch (InsufficientCredits $e) {
    $msg = $e->getMessage();
    file_put_contents($logFile, '[' . date('c') . "] BILLING: {$msg}\n", FILE_APPEND);
    try {
        $store->update($appId, function (array &$s) use ($msg): void {
            $s['status'] = 'error';
            $s['stage'] = null;
            $s['message'] = $msg;
            $s['error'] = $msg;
        });
    } catch (\Throwable $ignored) {
        // abaikan jika store juga bermasalah
    }
    $markJob(['status' => 'error', 'stage' => null, 'message' => $msg, 'error' => $msg, 'finished_at' => date('c')]);
    exit(1);
}

/** @var callable(string,string):void */
$logger = function (string $stage, string $message) use ($store, $appId, $logFile, $markJob): void {
    // Stage `job` = id job agent untuk app remote (dikirim AgentDeployer) —
    // disimpan agar pembatalan deploy tahu job mana yang harus dihentikan di
    // server agent. Bukan perubahan status.
    if ($stage === 'job') {
        $agentJobId = trim($message);
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/', $agentJobId) === 1) {
            $store->update($appId, static function (array &$s) use ($agentJobId): void {
                $s['agent_job_id'] = $agentJobId;
            });
        }

        return;
    }
    // Stage `output` = output mentah proses (mis. progres build `docker compose`).
    // Tulis apa adanya ke log TANPA memperbarui apps.json: satu baris build bukan
    // perubahan status app, dan menulis ulang JSON tiap baris akan membanjiri
    // store (flock + backup) selama build.
    if ($stage === 'output') {
        $message = str_replace(["\r\n", "\r"], "\n", $message);
        if ($message !== '') {
            if (!str_ends_with($message, "\n")) {
                $message .= "\n";
            }
            file_put_contents($logFile, $message, FILE_APPEND);
        }

        return;
    }
    file_put_contents($logFile, '[' . date('c') . "] [{$stage}] {$message}" . PHP_EOL, FILE_APPEND);
    $store->update($appId, function (array &$s) use ($stage, $message): void {
        $s['status'] = 'deploying';
        $s['stage'] = $stage;
        $s['message'] = $message;
        $s['error'] = null;
    });
    $markJob(['status' => 'running', 'stage' => $stage, 'message' => $message]);
};

/**
 * Logger tanpa efek samping status app (mode stop/start/teardown: app tidak
 * sedang "deploying") — hanya menulis log + menyegarkan rekaman job agent.
 *
 * @var callable(string,string):void
 */
$logOnly = function (string $stage, string $message) use ($logFile, $markJob): void {
    file_put_contents($logFile, '[' . date('c') . "] [{$stage}] {$message}" . PHP_EOL, FILE_APPEND);
    $markJob(['status' => 'running', 'stage' => $stage, 'message' => $message]);
};

try {
    $deployer = DeployerFactory::createForApp($app);

    // Mode yang tidak menghasilkan dokumen app (void): stop/start/teardown.
    if (in_array($mode, ['stop', 'start', 'teardown'], true)) {
        $forgetProjection = false;

        if ($mode === 'stop') {
            $deployer->stop($app);
            $patch = ['status' => 'stopped', 'stage' => null, 'message' => 'Stopped', 'error' => null];
        } elseif ($mode === 'start') {
            $deployer->start($app);
            $patch = ['status' => 'running', 'stage' => null, 'message' => 'Running', 'error' => null];
        } else {
            // `preserve_volumes` dari payload job agent: null = hapus semua
            // volume (`down -v`); array = volume yang dipertahankan.
            $preserve = is_array($jobPayload['preserve_volumes'] ?? null)
                ? array_values(array_map('strval', $jobPayload['preserve_volumes']))
                : null;
            $deployer->teardown($app, $preserve, $logOnly);
            $patch = ['status' => 'stopped', 'stage' => null, 'message' => 'Container app dihentikan & dihapus.', 'error' => null];

            // `forget` (penanda payload job `teardown`, dikirim
            // `AgentDeployer::teardown()`): app DIHAPUS di control plane, jadi
            // proyeksi **dan artefaknya** di server ini dibuang — nama app
            // dibebaskan untuk app berikutnya (tanpa ini semua job dengan nama
            // itu ditolak, dan direktori sisa membuat create berikutnya ditolak
            // penanda kepemilikan). Dijalankan SESUDAH `$store->update()` di
            // bawah: tidak ada lagi yang menulis dokumen app ini.
            $forgetProjection = ($jobPayload['forget'] ?? null) === true;
        }

        $store->update($appId, function (array &$s) use ($patch): void {
            foreach ($patch as $key => $value) {
                $s[$key] = $value;
            }
        });

        // Best-effort: teardown sudah sukses (container & network project sudah
        // dibersihkan), jadi kegagalan pembersihan TIDAK boleh membuat control
        // plane membatalkan penghapusan app (app akan tertinggal setengah mati)
        // — tetapi juga TIDAK diam: dicatat sebagai peringatan di log deploy app
        // ini. Sisa yang tertinggal tetap direkonsiliasi job berikutnya untuk
        // nama yang sama (`AgentArtifactMaterializer::dropStaleDir()` +
        // `AgentAppProjection::upsert()`).
        if ($forgetProjection) {
            /** @var callable(string,\Throwable):void $warnCleanup */
            $warnCleanup = static function (string $what, \Throwable $e) use ($logFile): void {
                file_put_contents(
                    $logFile,
                    '[' . date('c') . '] [cleanup] PERINGATAN: ' . $what . ' app ini gagal dibuang di server ini: '
                    . $e->getMessage()
                    . ' — sisa itu akan dibereskan otomatis saat app dengan nama sama dibuat lagi di server ini.'
                    . PHP_EOL,
                    FILE_APPEND
                );
            };

            try {
                (new AgentArtifactMaterializer())->forget($app);
            } catch (\Throwable $e) {
                $warnCleanup('direktori & deploy key', $e);
            }

            try {
                (new AgentAppProjection())->forget($appId);
            } catch (\Throwable $e) {
                $warnCleanup('proyeksi', $e);
            }
        }

        $markJob(['status' => 'done', 'stage' => null, 'message' => (string) $patch['message'], 'finished_at' => date('c')]);
        file_put_contents($logFile, '[' . date('c') . "] done\n", FILE_APPEND);
        exit(0);
    }

    $app = match ($mode) {
        'rebuild'   => $deployer->rebuild($app, $logger),
        'rollback'  => $deployer->rollback($app, $ref, $logger),
        'switch_branch' => $deployer->switchBranch($app, $ref, $logger),
        'apply'     => $deployer->apply($app, $logger),
        'apply_env' => $deployer->applyEnv($app, $logger),
        'apply_limits' => $deployer->applyLimits($app, $logger),
        'apply_ports' => $deployer->applyPorts($app, $logger),
        default     => $deployer->deploy($app, $logger),
    };

    $store->update($appId, function (array &$s) use ($app, $mode): void {
        $s['status'] = (string) ($app['status'] ?? 'running');
        $s['stage'] = null;
        $s['message'] = $s['status'] === 'running' ? 'Running' : (string) ($app['message'] ?? '');
        $s['error'] = null;
        $s['containers'] = $app['containers'] ?? [];
        $s['deploy_history'] = $app['deploy_history'] ?? $s['deploy_history'] ?? [];
        if ($mode === 'switch_branch' && array_key_exists('branch', $app)) {
            $s['branch'] = (string) $app['branch'];
        }
        unset($s['worker_pid'], $s['worker_mode'], $s['worker_started_at'], $s['agent_job_id']);
    });

    // Reload nginx host agar config baru (subdomain/custom domain) aktif.
    // Best-effort: kegagalan reload tidak menggagalkan deploy — hanya dicatat.
    try {
        $reload = (new NginxReloader())->reload();
        file_put_contents($logFile, '[' . date('c') . "] [nginx] " . ($reload['ok'] ? 'Reload Nginx berhasil.' : 'Reload Nginx GAGAL: ' . ($reload['error'] ?? '')) . "\n", FILE_APPEND);
    } catch (\Throwable $e) {
        file_put_contents($logFile, '[' . date('c') . "] [nginx] Reload Nginx gagal: " . $e->getMessage() . "\n", FILE_APPEND);
    }

    $markJob(['status' => 'done', 'stage' => null, 'message' => (string) ($app['message'] ?? ''), 'error' => '', 'finished_at' => date('c')]);
    file_put_contents($logFile, '[' . date('c') . "] done\n", FILE_APPEND);
    exit(0);
} catch (\Throwable $e) {
    $msg = $e->getMessage();
    file_put_contents($logFile, '[' . date('c') . "] ERROR: {$msg}\n", FILE_APPEND);
    try {
        $store->update($appId, function (array &$s) use ($msg): void {
            $s['status'] = 'error';
            $s['stage'] = null;
            $s['message'] = $msg;
            $s['error'] = $msg;
            unset($s['worker_pid'], $s['worker_mode'], $s['worker_started_at'], $s['agent_job_id']);
        });
    } catch (\Throwable $ignored) {
        // abaikan jika store juga bermasalah
    }
    $markJob(['status' => 'error', 'stage' => null, 'message' => $msg, 'error' => $msg, 'finished_at' => date('c')]);
    exit(1);
}

/**
 * Mode self-update yang didukung — dibaca dari kelas produksi
 * ({@see \app\library\Update\UpdateService::MODES}) supaya daftarnya tidak
 * disalin ke worker.
 *
 * @return array<int,string>
 */
function selfUpdateModes(): array
{
    return \app\library\Update\UpdateService::MODES;
}

/**
 * Runner self-update agen — seam uji `RAMES_SELF_UPDATE_CLASS` (pola sama
 * `DEPLOYER_CLASS` / `RAMES_BACKUP_RUNNER_CLASS`): kelas pengganti supaya uji
 * tidak menuntut helper container / `docker` nyata. Produksi: `UpdateService`
 * dengan path dari config server ini (`update_path`, `update_run_dir`) sehingga
 * update benar-benar berjalan di repo agen.
 */
function selfUpdateRunner(): \app\library\Update\UpdateRunner
{
    $override = trim((string) getenv('RAMES_SELF_UPDATE_CLASS'));
    if ($override !== '' && class_exists($override)) {
        $runner = new $override();
        if ($runner instanceof \app\library\Update\UpdateRunner) {
            return $runner;
        }
    }

    return new \app\library\Update\UpdateService(
        new \app\library\Update\RepoInfo((string) config('deploy.update_path', base_path())),
        new \app\library\Update\UpdateState(
            (string) config('deploy.update_check_file', runtime_path('update/check.json')),
            (string) config('deploy.update_run_dir', runtime_path('logs/update'))
        ),
        null,
        null,
        (string) config('deploy.update_branch', '')
    );
}
