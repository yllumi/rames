<?php
declare(strict_types=1);

namespace app\library\Backup;

use app\library\Docker\DockerClient;
use app\library\Storage\AppStore;
use app\library\Support\ProcessRunner;
use RuntimeException;

/**
 * Orkestrasi SATU run backup volume ke S3 via restic
 * (PLAN_VOLUME_BACKUP.md §2, §3, §4, §5.3).
 *
 * Alur:
 *   1. ambil `BackupRunLock` (tolak run ganda: timer harian vs manual);
 *   2. volume ber-label compose (`DockerClient::listVolumes`) + apps (`AppStore`)
 *      → `VolumeTargetMap::build()`;
 *   3. proses **serial per app** (project):
 *        - strategi `dump`  → `DumpRunner` (container DB hidup) lalu
 *          `ResticRunner::backup()` atas direktori staging;
 *        - strategi `snapshot` → bila policy `stop`: `stopProject` →
 *          `assertStopped` → `restic backup` → `startProject` **di `finally`**;
 *          bila policy `skip`: dicatat `skipped`;
 *   4. `forget` retensi **per mode** volume: `snapshot` ⇒ `--keep-daily` +
 *      `--keep-weekly` (`volume_backup_keep_daily|weekly`), `sync` ⇒
 *      `--keep-last 1` (hanya snapshot terbaru);
 *   5. tulis `BackupReport` (status + run); staging dump **dipertahankan**
 *      (dump terbaru dibutuhkan endpoint unduh agent `GET /backups/dump`) dan
 *      dibersihkan lewat retensi `DumpStaging::pruneFromConfig()` setelah dump
 *      sukses (`volume_backup_dump_keep` / `volume_backup_dump_max_age_days`).
 *
 * Kegagalan satu volume **tidak** menghentikan volume lain, dan app tidak
 * pernah ditinggalkan dalam keadaan mati (start ulang dijamin `finally`).
 *
 * Instance per pemakaian (tanpa state lintas-request). Semua dependensi dapat
 * di-inject agar teruji tanpa Docker/restic nyata. Kelas ini adalah **fasad**
 * publik; orkestrasi run, operasi per volume, penulisan katalog, dan bacaan
 * status didelegasikan ke kolaborator internal (`VolumeBackupRunner`,
 * `VolumeBackupWorker`, `VolumeBackupCatalogWriter`, `VolumeBackupView`).
 */
class VolumeBackupService
{
    /**
     * Timeout (detik) panggilan Engine **read-only** yang menyegarkan
     * `container_state` live pada `GET /api/backups/status` (satu panggilan
     * `GET /containers/json?all=1` per respons). Sengaja pendek: Engine yang
     * menggantung tidak boleh menahan polling UI — gagal/timeout ⇒ pemanggil
     * jatuh ke nilai cache, halaman tetap jalan.
     */
    private const LIVE_STATE_TIMEOUT = 5;

    private DockerClient $docker;
    private AppStore $apps;
    private VolumeStateGuard $guard;
    private DumpRunner $dumper;
    private ProcessRunner $process;
    private BackupRunLock $lock;
    private BackupReport $report;
    private HelperImageResolver $imageResolver;

    /** Override policy snapshot (`stop`/`skip`); null = baca config. */
    private ?string $snapshotPolicy;

    /** Override spec restic (image/repository/password_file/…); kosong = config. */
    private array $resticOverrides;

    /** Env-file kredensial S3 per-run (satu sumber kebenaran bersama restore). */
    private CredentialEnvFile $envFiles;

    /** Seleksi volume untuk run berkala (opt-in per volume; default OFF). */
    private BackupSelection $selection;

    /** Cache baris ringkasan (ditulis saat run/refresh, dibaca saat polling status). */
    private BackupCatalog $catalog;

    /** Riwayat volume yang pernah ter-backup (restore volume yang sudah dihapus). */
    private BackupRegistry $registry;

    /**
     * Menulis riwayat (`BackupRegistry`) setelah run sukses?
     *
     * `true` (default) = host **control plane** (satu-satunya penulis riwayat,
     * plan §4.3). Server **agent** menjalankan run lewat `false`: di sana riwayat
     * bukan miliknya (control plane mencatatnya), sehingga store `backup` agent
     * tidak ikut tumbuh.
     */
    private bool $recordHistory = true;

    private \Closure $logger;

    /** Penyusun spec restic + env-file kredensial per-run. */
    private VolumeBackupResticSpec $resticSpec;

    /** Penulis cache katalog + riwayat volume. */
    private VolumeBackupCatalogWriter $catalogWriter;

    /** Bacaan status/ringkasan untuk UI. */
    private VolumeBackupView $view;

    /** Operasi backup per volume/project. */
    private VolumeBackupWorker $worker;

    /** Orkestrasi satu run backup. */
    private VolumeBackupRunner $runner;

    /**
     * @param array<string,mixed> $resticOverrides override spec `ResticRunner::normalizeSpec()`
     * @param callable(string,string):void|null $logger dipanggil `(project, message)` per volume
     * @param HelperImageResolver|null $imageResolver penentu image helper (default: override → image dashboard)
     * @param string|null $snapshotPolicy override policy snapshot (`stop`/`skip`); null = config
     * @param string|null $envDir direktori env-file kredensial per-run; null = `<runtime>/backup/tmp`
     * @param int $staleEnvMaxAge umur (detik) env-file yatim sebelum dibersihkan best-effort
     * @param array<string,string>|null $credentialEnv override nilai env kredensial (uji); null = config
     * @param BackupSelection|null $selection seleksi volume run berkala (default: store `backup` di SQLite)
     * @param BackupCatalog|null $catalog cache ringkasan (default: `<report dir>/catalog.json`)
     * @param BackupRegistry|null $registry riwayat volume ter-backup (default: path sama dengan seleksi)
     */
    public function __construct(
        ?DockerClient $docker = null,
        ?AppStore $apps = null,
        ?VolumeStateGuard $guard = null,
        ?DumpRunner $dumper = null,
        ?ProcessRunner $process = null,
        ?BackupRunLock $lock = null,
        ?BackupReport $report = null,
        array $resticOverrides = [],
        ?callable $logger = null,
        ?HelperImageResolver $imageResolver = null,
        ?string $snapshotPolicy = null,
        ?string $envDir = null,
        int $staleEnvMaxAge = 3600,
        ?array $credentialEnv = null,
        ?BackupSelection $selection = null,
        ?BackupCatalog $catalog = null,
        ?BackupRegistry $registry = null,
        ?bool $recordHistory = null,
    ) {
        $this->recordHistory = $recordHistory ?? true;
        $this->docker = $docker ?? new DockerClient((string) config('deploy.docker_socket', '/var/run/docker.sock'), 30);
        $this->apps = $apps ?? new AppStore();
        $this->guard = $guard ?? new VolumeStateGuard($this->docker, null, $this->apps);
        $this->dumper = $dumper ?? new DumpRunner($this->docker);
        $this->process = $process ?? new ProcessRunner();
        $this->lock = $lock ?? new BackupRunLock();
        $this->report = $report ?? new BackupReport();
        $this->imageResolver = $imageResolver ?? new HelperImageResolver($this->docker);
        $this->snapshotPolicy = $snapshotPolicy;

        // Konfigurasi repo backup volume yang dikelola control plane
        // (`secrets/agent-volume-restic.env`) menang atas env, tetapi override
        // eksplisit pemanggil/tes tetap menang (termasuk string kosong).
        $volumeConfig = VolumeBackupResticConfig::effective();
        if (!array_key_exists('repository', $resticOverrides)) {
            $resticOverrides['repository'] = $volumeConfig['repository'];
        }
        if (!array_key_exists('password_file', $resticOverrides)) {
            $resticOverrides['password_file'] = $volumeConfig['password_file'];
        }
        $this->resticOverrides = $resticOverrides;

        if ($credentialEnv === null) {
            $credentialEnv = $volumeConfig['credentials'];
        }
        $this->envFiles = new CredentialEnvFile(
            CredentialEnvFile::credentialsFromConfig($credentialEnv),
            $envDir,
            $this->report->dir(),
            $staleEnvMaxAge,
        );
        $this->logger = $logger !== null
            ? \Closure::fromCallable($logger)
            : static function (string $project, string $message): void {
            };
        $this->selection = $selection ?? new BackupSelection();
        // Default cache ikut direktori laporan (runtime/backup) agar tes dengan
        // `BackupReport($tmp)` otomatis terisolasi — tanpa menyentuh runtime nyata.
        $this->catalog = $catalog ?? new BackupCatalog($this->report->dir() . '/catalog.json');
        // Registry berbagi store dengan seleksi (store `backup` di SQLite) — turunkan
        // path dari instans seleksi agar override temp pada tes ikut terisolasi
        // (larangan #15: jangan menyentuh store `backup`/DB nyata saat tes).
        $this->registry = $registry ?? new BackupRegistry($this->selection->path());

        // Rakit kolaborator internal SETELAH properti terisi; signature publik
        // konstruktor tidak berubah (pemanggil/tes lama tetap sah).
        $this->resticSpec = new VolumeBackupResticSpec(
            $this->process,
            $this->envFiles,
            $this->imageResolver,
            $this->resticOverrides,
        );
        $this->catalogWriter = new VolumeBackupCatalogWriter(
            $this->catalog,
            $this->registry,
            $this->selection,
            $this->resticSpec,
        );
        $this->worker = new VolumeBackupWorker($this->guard, $this->dumper, $this->resticSpec, $this->selection);
        $this->view = new VolumeBackupView(
            $this->docker,
            $this->apps,
            $this->guard,
            $this->report,
            $this->catalog,
            $this->registry,
            $this->resticSpec,
            $this->catalogWriter,
        );
        $this->runner = new VolumeBackupRunner(
            $this->docker,
            $this->apps,
            $this->guard,
            $this->selection,
            $this->worker,
            $this->catalogWriter,
            $this->view,
            $this->report,
            $this->resticSpec,
            $this->logger,
            $this->snapshotPolicy,
            $this->recordHistory,
        );
    }

    // ==================================================================
    // Enumerasi
    // ==================================================================

    /**
     * Semua target backup (volume ber-label compose) + flag `orphaned`.
     *
     * @return array<int,array{name:string,project:string,app_id:?string,app_name:?string,orphaned:bool}>
     */
    public function targets(): array
    {
        return $this->view->targets();
    }

    /**
     * Apakah ada run backup yang sedang berjalan (status.json `running` atau
     * lock dipegang proses lain). Probe lock bersifat non-destruktif.
     */
    public function isRunning(): bool
    {
        $status = $this->report->readStatus();
        if (!empty($status['running'])) {
            return true;
        }

        $path = $this->lock->path();
        if (!is_file($path)) {
            return false;
        }
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return false;
        }
        $free = @flock($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            @flock($handle, LOCK_UN);
        }
        @fclose($handle);

        return !$free;
    }

    /**
     * Cache baris ringkasan terakhir — **tanpa** Engine/restic (murni baca file).
     * Dipakai `GET /api/backups/status`; polling hanya menyentuh Docker lewat
     * **satu** panggilan read-only untuk `container_state` (`overlayLiveContainerStates()`),
     * bukan Engine+restic penuh seperti "Segarkan" (`refreshCatalog()`).
     *
     * @return array{volumes:array<int,array<string,mixed>>,cached_at:?string}
     */
    public function catalog(): array
    {
        return $this->view->catalog();
    }

    /**
     * Status run terakhir **server ini** (`runtime/backup/status.json`).
     *
     * Dipakai `BackupJobRunner::volumeRows()` (agent) agar baris volume yang
     * dilaporkan ke control plane membawa `last_run_at`/`last_ok`/`last_message`
     * dari run terakhir server itu — tanpa ini kolom **Backup terakhir** selalu
     * "belum pernah" meski snapshot sudah ada.
     *
     * @return array<string,mixed>
     */
    public function lastStatus(): array
    {
        return $this->view->lastStatus();
    }

    /**
     * Cache ringkasan (seam baca/tulis). `BackupStatusController::status()` memakainya
     * untuk menyinkronkan baris volume server agent (TTL) — instance yang sama
     * dengan service, sehingga tes yang menyuntikkan cache temp tidak menyentuh
     * `runtime/` nyata.
     */
    public function catalogStore(): ?BackupCatalog
    {
        // `null` untuk implementasi tiruan/uji yang tidak memanggil konstruktor
        // induk (tanpa cache nyata) — pemanggil melewati sinkronisasi cache.
        return isset($this->catalog) ? $this->catalog : null;
    }

    /**
     * Hitung ulang ringkasan secara **live** (Engine + restic) lalu simpan ke
     * cache; mengembalikan baris live. Dipakai tombol "Segarkan"
     * (`POST /backups/refresh`) — bukan polling status.
     *
     * @return array<int,array<string,mixed>>
     */
    public function refreshCatalog(): array
    {
        return $this->view->refreshCatalog();
    }

    /**
     * Keadaan container **live** per volume — SATU panggilan read-only
     * `GET /containers/json?all=1` untuk **seluruh** volume sekaligus (bukan
     * satu panggilan per volume: `N` volume tidak boleh berarti `N` panggilan
     * Engine pada jalur polling).
     *
     * Kegagalan Engine (socket hilang, timeout, respons rusak) ⇒ `null`
     * (bukan exception): pemanggil memakai nilai cache agar halaman tetap jalan.
     *
     * @param int $timeoutSeconds timeout per-request panggilan Engine (detik)
     * @return array<string,string>|null nama volume ⇒ state; `null` = Engine tak terbaca
     */
    public function containerStatesLive(int $timeoutSeconds = self::LIVE_STATE_TIMEOUT): ?array
    {
        return $this->view->containerStatesLive($timeoutSeconds);
    }

    /**
     * Tempelkan `container_state` **live** ke baris ringkasan (hasil cache).
     *
     * @param array<int,array<string,mixed>> $rows baris ringkasan (hasil cache/`overview()`)
     * @param int $timeoutSeconds timeout per-request panggilan Engine (detik)
     * @return array<int,array<string,mixed>>
     */
    public function overlayLiveContainerStates(array $rows, int $timeoutSeconds = self::LIVE_STATE_TIMEOUT): array
    {
        return $this->view->overlayLiveContainerStates($rows, $timeoutSeconds);
    }

    /**
     * Entri riwayat (registry) yang namanya **tidak ada** di daftar volume aktif
     * (cache `BackupCatalog`) — mis. app sudah dihapus total beserta volumenya.
     *
     * @return array<int,array<string,mixed>>
     */
    public function archived(): array
    {
        return $this->view->archived();
    }

    /**
     * Snapshot restic untuk sebuah volume (tag `volume:<nama>`).
     *
     * @return array<int,array{id:string,time:string,tags:array<int,string>,size:int,paths:array<int,string>}>
     */
    public function snapshotsFor(string $volume): array
    {
        return $this->view->snapshotsFor($volume);
    }

    /**
     * Ringkasan per volume untuk UI (`GET /api/backups/status`).
     *
     * @param array<int,array{name:string,project:string,app_id:?string,app_name:?string,orphaned:bool}> $targets
     * @param array $lastStatus isi `status.json` (untuk `last_*`)
     * @return array<int,array<string,mixed>>
     */
    public function overview(array $targets, array $lastStatus = []): array
    {
        return $this->view->overview($targets, $lastStatus);
    }

    // ==================================================================
    // Run
    // ==================================================================

    /**
     * Jalankan satu run backup (ambil lock, proses semua volume yang diminta).
     *
     * Opsi `modes` (`nama volume ⇒ mode`) adalah **override eksplisit** dari
     * pemanggil (jalur agent: worker server menerima mode dari job). Tanpa
     * override, mode dibaca dari {@see BackupSelection::modeOf()} per volume
     * (default `snapshot`). Nilai tak dikenal dinormalisasi ke `snapshot`.
     *
     * @param array{trigger?:string,host?:string,volumes?:array<int,string>|null,modes?:array<string,string>} $options
     * @return array<string,mixed> ringkasan run (bentuk sama dengan `status.json`)
     * @throws RuntimeException fitur dimatikan / lock dipegang run lain
     */
    public function run(array $options = []): array
    {
        if (!(bool) config('deploy.volume_backup_enabled', true)) {
            throw new RuntimeException('Backup volume dimatikan (VOLUME_BACKUP_ENABLED=false).');
        }

        $this->lock->acquire();
        try {
            return $this->runner->execute($options);
        } catch (\Throwable $e) {
            $failed = [
                'run_id' => bin2hex(random_bytes(8)),
                'trigger' => (string) ($options['trigger'] ?? 'manual'),
                'host' => (string) ($options['host'] ?? (gethostname() ?: 'rames')),
                'status' => 'failed',
                'running' => false,
                'started_at' => date('c'),
                'finished_at' => date('c'),
                'duration_ms' => 0,
                'totals' => ['volumes' => 0, 'ok' => 0, 'failed' => 0, 'skipped' => 0, 'bytes' => 0],
                'summary' => ['ok' => 0, 'failed' => 0, 'skipped' => 0],
                'volumes' => [],
                'error' => $e->getMessage(),
            ];
            $this->report->writeStatus($failed);
            $this->report->appendRun($failed);
            throw $e;
        } finally {
            $this->lock->release();
        }
    }
}
