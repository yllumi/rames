<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Storage\DbBackup;
use app\library\Storage\JsonStore;
use app\library\Storage\ServerStore;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Restore bundle **state dashboard** dari repo restic ke server baru
 * (relokasi, Fase 2 — pasangan {@see StateBackup}).
 *
 * Alur: preflight **fail-fast tanpa efek samping** (mode agent, repo/snapshot,
 * staging + manifest + sha256, `integrity_check`, worker hidup, konflik state
 * tujuan, symlink tujuan) → `--dry-run` berhenti di sini → safety snapshot DB
 * (`DbBackup`, reason `pre-relocate-restore`) → salin env/keys/parked/branding/
 * passphrase/`data/apps` → merge `.env` rahasia → Let's Encrypt → **ganti DB
 * atomik paling akhir** → re-identitas server `local` → reset state turunan app
 * → bersihkan cache runtime → tulis `restore-status.json`.
 *
 * Vhost Nginx **tidak** ditulis/diaktifkan di sini: host port per server belum
 * dialokasikan (metadata `containers`/`host_ports` sengaja dikosongkan), jadi
 * vhost baru dibuat saat deploy ulang.
 *
 * Aturan keras:
 *  - semua eksekusi proses lewat {@see StateRestic} (argv array + timeout);
 *  - tidak ada rahasia di argv/stdout/log/status JSON;
 *  - operasi destruktif **hanya** setelah seluruh validasi + safety snapshot;
 *  - berkas biasa tidak pernah menimpa symlink (dan sebaliknya) di tujuan;
 *  - berkas rahasia tujuan (`database/env/*.env`, `database/keys/*`,
 *    `database/restic/password`) **tidak ditimpa tanpa `--force`**; versi bundle
 *    ditulis ke `<nama>.restored` + warning;
 *  - symlink hanya dibuat ulang bila target relatif & tetap di dalam root tujuan
 *    ({@see StateBundle::resolveSymlinkTarget()}), isi target tidak pernah disalin.
 *
 * Semua path dapat di-override lewat konstruktor (uji memakai direktori temp).
 * Kelas tidak menyimpan state lintas-request; satu instance = satu run.
 *
 * Kelas ini hanya memegang kontrak publik + orkestrasi {@see self::restore()};
 * detail tiap fase ada di {@see StateRestoreBundleVerifier} (preflight),
 * {@see StateRestorePlanner} (rencana + ganti DB), {@see StateRestoreApplier}
 * (salin/merge), {@see StateRestoreStatus} (DB baru + status), dan
 * {@see StateRestoreFiles} (util statik). Aturan keras di atas tetap berlaku
 * untuk seluruh kelas pendamping tersebut.
 */
final class StateRestore
{
    /** Berkas status run restore terakhir (di `state_backup_dir`). */
    public const STATUS_FILE = 'restore-status.json';

    /** Prefiks direktori staging (sys_get_temp_dir). */
    public const STAGING_PREFIX = 'rames-restore-';

    /** Alasan safety snapshot DB sebelum DB ditimpa. */
    public const SAFETY_REASON = 'pre-relocate-restore';

    /** Kunci `.env` yang boleh ditambahkan dari bundle (nilai tidak pernah dicetak). */
    public const DOTENV_ALLOWLIST = [
        'SESSION_SECRET',
        'AWS_ACCESS_KEY_ID',
        'AWS_SECRET_ACCESS_KEY',
        'AWS_DEFAULT_REGION',
        'RESTIC_REPOSITORY',
        'RESTIC_PASSWORD_FILE',
        'CLOUDFLARE_CREDS',
    ];

    /** Prefiks kunci `.env` yang boleh ditambahkan (varian per app/integrasi). */
    public const DOTENV_ALLOWED_PREFIXES = ['DUITKUG_', 'DUITKU_', 'SMTP_'];

    /** Pesan state app setelah restore (tidak rahasia). */
    public const APP_RESET_MESSAGE = 'State dipulihkan dari backup relokasi — deploy ulang untuk menyegarkan status.';

    private StateRestic $restic;

    private string $basePath;

    private string $sqliteFile;

    private string $databasePath;

    private string $brandingDir;

    private string $parkedRoot;

    private string $appsPath;

    private string $letsencryptPath;

    private string $stateDir;

    private string $runtimeDir;

    private string $dotenvPath;

    private string $workerPidFile;

    private string $appDomain;

    /** @var array{start:int,end:int} */
    private array $portRange;

    private string $hostname;

    private string $mode;

    private string $dbBackupDir;

    private ?ServerStore $servers;

    private ?DbBackup $dbBackup;

    /**
     * @param array<string,mixed> $options override path/flag (uji): `base_path`,
     *        `sqlite_file`, `database_path`, `branding_dir`, `parked_root`,
     *        `apps_path`, `letsencrypt_path`, `state_dir`, `runtime_dir`,
     *        `dotenv_path`, `worker_pid_file`, `app_domain`, `port_range`,
     *        `hostname`, `mode`, `db_backup_dir`
     */
    public function __construct(
        StateRestic $restic,
        array $options = [],
        ?ServerStore $servers = null,
        ?DbBackup $dbBackup = null
    ) {
        $this->restic = $restic;

        $this->basePath = rtrim(StateRestoreFiles::optionString($options, 'base_path', (string) base_path()), '/');
        $this->sqliteFile = StateRestoreFiles::optionString($options, 'sqlite_file', (string) config('deploy.sqlite_file', ''));
        $this->databasePath = rtrim(
            StateRestoreFiles::optionString($options, 'database_path', (string) config('deploy.database_path', $this->basePath . '/database')),
            '/'
        );
        $this->brandingDir = rtrim(
            StateRestoreFiles::optionString(
                $options,
                'branding_dir',
                (string) config('deploy.branding_dir', $this->sqliteFile !== '' ? dirname($this->sqliteFile) . '/branding' : '')
            ),
            '/'
        );
        $this->parkedRoot = rtrim(
            StateRestoreFiles::optionString(
                $options,
                'parked_root',
                (string) config('deploy.parked_root', $this->databasePath . '/parked')
            ),
            '/'
        );
        $this->appsPath = rtrim(
            StateRestoreFiles::optionString($options, 'apps_path', (string) config('deploy.apps_path', $this->basePath . '/apps')),
            '/'
        );
        $this->letsencryptPath = rtrim(
            StateRestoreFiles::optionString(
                $options,
                'letsencrypt_path',
                (string) config('deploy.state_backup_letsencrypt_path', (string) config('deploy.letsencrypt_path', '/etc/letsencrypt'))
            ),
            '/'
        );
        $this->stateDir = rtrim(
            StateRestoreFiles::optionString($options, 'state_dir', (string) config('deploy.state_backup_dir', $this->basePath . '/runtime/state-backup')),
            '/'
        );
        $this->runtimeDir = rtrim(
            StateRestoreFiles::optionString($options, 'runtime_dir', $this->basePath . '/runtime'),
            '/'
        );
        $this->dotenvPath = StateRestoreFiles::optionString($options, 'dotenv_path', $this->basePath . '/.env');
        $this->workerPidFile = StateRestoreFiles::optionString($options, 'worker_pid_file', $this->runtimeDir . '/webman.pid');
        $this->appDomain = strtolower(rtrim(
            StateRestoreFiles::optionString($options, 'app_domain', (string) config('deploy.app_domain', 'example.com')),
            '.'
        ));
        $this->portRange = StateRestoreFiles::normalizePortRange($options['port_range'] ?? config('deploy.port_range', ['start' => 30000, 'end' => 30999]));
        $hostname = gethostname();
        $this->hostname = StateRestoreFiles::optionString($options, 'hostname', is_string($hostname) ? $hostname : 'server');
        $this->mode = strtolower(trim(StateRestoreFiles::optionString($options, 'mode', (string) config('deploy.mode', 'dashboard'))));
        $this->dbBackupDir = rtrim(
            StateRestoreFiles::optionString(
                $options,
                'db_backup_dir',
                (string) config('deploy.db_backup_dir', $this->sqliteFile !== '' ? dirname($this->sqliteFile) . '/backup' : '')
            ),
            '/'
        );

        $this->servers = $servers;
        $this->dbBackup = $dbBackup;
    }

    public static function fromConfig(?StateRestic $restic = null): self
    {
        return new self($restic ?? StateRestic::fromConfig());
    }

    public function stateDir(): string
    {
        return $this->stateDir;
    }

    public function statusFile(): string
    {
        return $this->stateDir . '/' . self::STATUS_FILE;
    }

    /**
     * Status restore terakhir (kosong bila belum pernah).
     *
     * @return array<string,mixed>
     */
    public function status(): array
    {
        return (new JsonStore($this->statusFile()))->read();
    }

    /**
     * Pulihkan state dashboard dari snapshot restic.
     *
     * @param array{snapshot?:string,force?:bool,letsencrypt?:bool,dotenv?:string,dry_run?:bool} $options
     *        `snapshot` default `latest`; `letsencrypt` default `true`; `dotenv`
     *        `merge` (default) | `none`
     * @return array<string,mixed> ringkasan (aman dicetak: tanpa nilai rahasia)
     * @throws InvalidArgumentException kesalahan konfigurasi/preflight (CLI exit 2)
     * @throws RuntimeException kegagalan saat menerapkan (CLI exit 1)
     */
    public function restore(array $options = []): array
    {
        $startedAt = microtime(true);
        $snapshotRef = trim((string) ($options['snapshot'] ?? 'latest'));
        if ($snapshotRef === '') {
            $snapshotRef = 'latest';
        }
        if (preg_match(StateRestic::SNAPSHOT_REF_PATTERN, $snapshotRef) !== 1) {
            throw new InvalidArgumentException('Id snapshot tidak valid: "' . $snapshotRef . '".');
        }
        $force = !empty($options['force']);
        $letsencrypt = array_key_exists('letsencrypt', $options) ? (bool) $options['letsencrypt'] : true;
        $dotenv = strtolower(trim((string) ($options['dotenv'] ?? 'merge')));
        if (!in_array($dotenv, ['merge', 'none'], true)) {
            throw new InvalidArgumentException('Nilai --dotenv tidak dikenal: "' . $dotenv . '" (pakai merge|none).');
        }
        $dryRun = !empty($options['dry_run']);

        // Layanan restore dibuat sekali per run; konstruktornya tanpa efek samping.
        $verifier = new StateRestoreBundleVerifier(
            $this->restic,
            $this->stateDir,
            $this->basePath,
            $this->workerPidFile,
            $this->mode,
            $this->sqliteFile
        );
        $applier = new StateRestoreApplier($this->basePath, $this->dotenvPath);
        $planner = new StateRestorePlanner(
            $applier,
            $this->databasePath,
            $this->parkedRoot,
            $this->brandingDir,
            $this->appsPath,
            $this->letsencryptPath,
            $this->basePath,
            $this->dotenvPath,
            $this->sqliteFile
        );
        $status = new StateRestoreStatus(
            $this->sqliteFile,
            $this->statusFile(),
            $this->runtimeDir,
            $this->dotenvPath,
            $this->appDomain,
            $this->portRange,
            $this->hostname,
            $this->servers
        );

        // Kegagalan konfigurasi repo/passphrase = preflight TANPA jejak status
        // (jangan membuat direktori status bila repo belum dikonfigurasi).
        $verifier->assertNotAgentMode();
        try {
            $this->restic->assertConfigured();
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }

        // Mulai dari sini setiap kegagalan dicatat ke `restore-status.json`
        // (kecuali `--dry-run`: nol efek samping).
        $snapshot = $snapshotRef;
        $safetySnapshot = null;
        try {
            // ---------- A1. Preflight murah (sebelum unduh bundle) ----------
            $snapshot = $verifier->resolveSnapshot($snapshotRef);
            $verifier->assertWorkerStopped();
            if ($verifier->targetDatabaseHasRows($this->sqliteFile) && !$force) {
                throw new InvalidArgumentException(
                    'Basis data tujuan sudah berisi data (' . $this->sqliteFile . '). '
                    . 'Jalankan ulang dengan --force untuk menimpanya (safety snapshot dibuat lebih dulu).'
                );
            }
            StateRestoreFiles::assertWritable(dirname($this->sqliteFile), 'Direktori basis data tujuan');
            if ($letsencrypt && is_dir($this->letsencryptPath)) {
                // Gate isi menunggu manifest (bundle mungkin tidak memuat LE).
                StateRestoreFiles::assertWritable($this->letsencryptPath, 'Direktori Let\'s Encrypt tujuan');
            }

            // ---------- A2. Unduh & validasi bundle ----------
            $staging = $this->createStaging();
            try {
                $this->restic->restore($snapshot, $staging);
                $root = $verifier->locateBundleRoot($staging);
                $manifest = $verifier->readManifest($root);
                $verifier->assertSchemaSupported($manifest);
                $verify = $verifier->verifyBundle($root, $manifest);

                $dbSource = $root . '/' . StateBundle::DIR_DB . '/rames.sqlite';
                $verifier->assertDatabaseIntegrity($dbSource);

                $warnings = StateRestoreFiles::manifestWarnings($manifest);
                $plans = $planner->buildPlan($root, $manifest, $letsencrypt);
                $warnings = array_merge($warnings, $plans['warnings']);

                if ($letsencrypt && $plans['letsencrypt']) {
                    if (!is_dir($this->letsencryptPath)) {
                        throw new InvalidArgumentException(
                            'Direktori Let\'s Encrypt tujuan tidak ditemukan: ' . $this->letsencryptPath
                            . '. Buat dulu, atau jalankan restore dengan --no-letsencrypt.'
                        );
                    }
                    if (StateRestoreFiles::dirHasEntries($this->letsencryptPath)) {
                        if (!$force) {
                            throw new InvalidArgumentException(
                                'Direktori Let\'s Encrypt tujuan sudah berisi (' . $this->letsencryptPath . '). '
                                . 'Jalankan ulang dengan --force untuk menimpanya, atau pakai --no-letsencrypt.'
                            );
                        }
                        $warnings[] = 'Let\'s Encrypt tujuan ditimpa (--force): berkas sertifikat lama diganti.';
                    }
                }
                if ($plans['apps'] && is_dir($this->appsPath) && StateRestoreFiles::dirHasEntries($this->appsPath) && !$force) {
                    throw new InvalidArgumentException(
                        'Direktori app tujuan (' . $this->appsPath . ') sudah berisi. '
                        . 'Jalankan ulang dengan --force untuk menimpanya.'
                    );
                }

                $dotenvPlan = $planner->planDotenv($root, $dotenv);
                $warnings = array_merge($warnings, $dotenvPlan['warnings']);

                $safetyPlanned = $force && is_file($this->sqliteFile) ? $this->dbBackupDir : null;

                if ($dryRun) {
                    return [
                        'dry_run' => true,
                        'snapshot' => $snapshot,
                        'bundle' => [
                            'created_at' => (string) ($manifest['created_at'] ?? ''),
                            'hostname' => (string) ($manifest['hostname'] ?? ''),
                            'app_domain' => (string) ($manifest['app_domain'] ?? ''),
                            'schema_version' => (int) ($manifest['schema_version'] ?? 0),
                        ],
                        'counts' => is_array($manifest['counts'] ?? null) ? $manifest['counts'] : null,
                        'files' => $verify['files'],
                        'bytes' => $verify['bytes'],
                        'paths' => $verify['paths'],
                        'apps_dir' => $plans['apps'],
                        'letsencrypt' => $letsencrypt && $plans['letsencrypt'],
                        'dotenv' => $dotenv,
                        'dotenv_added' => $dotenvPlan['added'],
                        'safety_snapshot_dir' => $safetyPlanned,
                        'warnings' => array_values(array_unique($warnings)),
                        'duration_ms' => StateRestoreFiles::elapsed($startedAt),
                    ];
                }

                // ---------- B. TERAPKAN ----------
                // Urutan penting: DB diganti PALING AKHIR supaya kegagalan
                // menyalin berkas tidak meninggalkan DB baru dengan data lama.
                $copied = 0;

                // 1) Safety snapshot DB lama SEBELUM apa pun ditimpa.
                if ($safetyPlanned !== null) {
                    $safety = $this->dbBackup()->run(self::SAFETY_REASON);
                    if (!empty($safety['skipped'])) {
                        throw new RuntimeException(
                            'Safety snapshot DB gagal dibuat (backup lain sedang berjalan) — restore dibatalkan sebelum menimpa data.'
                        );
                    }
                    $safetySnapshot = is_string($safety['path'] ?? null) ? $safety['path'] : null;
                }

                // 2) Salin berkas data (env/keys/parked/branding/passphrase/apps)
                //    dengan kebijakan kolisi: berkas rahasia tidak ditimpa tanpa
                //    --force.
                $dataCopy = $applier->applyPlan($root, $planner->planEntries($plans['files'], false), $force);
                $copied += $dataCopy['copied'];
                $warnings = array_merge($warnings, $dataCopy['warnings']);

                // 3) Merge `.env` (hanya rahasia yang belum ada).
                $dotenvResult = $applier->applyDotenv($root, $dotenv);

                // 4) Let's Encrypt (berkas + symlink live/).
                if ($letsencrypt) {
                    $leCopy = $applier->applyPlan($root, $planner->planEntries($plans['files'], true), $force);
                    $copied += $leCopy['copied'];
                    $warnings = array_merge($warnings, $leCopy['warnings']);
                }

                // 5) Ganti DB atomik PALING AKHIR.
                $dbTarget = $planner->replaceDatabase($dbSource);

                // 6) Langkah bergantung DB baru.
                $local = $status->reidentifyLocal();
                $appsReset = $status->resetApps($manifest);
                $cleaned = $status->cleanRuntimeCaches();

                // 7) Vhost tidak ditulis di sini (host port belum dialokasikan).
                $warnings = array_merge($warnings, $status->vhostWarnings());

                $summary = [
                    'dry_run' => false,
                    'snapshot' => $snapshot,
                    'database' => $dbTarget,
                    'files' => $verify['files'],
                    'bytes' => $verify['bytes'],
                    'copied' => $copied,
                    'counts' => is_array($manifest['counts'] ?? null) ? $manifest['counts'] : null,
                    'apps_dir' => $plans['apps'],
                    'letsencrypt' => $letsencrypt && $plans['letsencrypt'],
                    'dotenv' => $dotenvResult['mode'],
                    'dotenv_added' => $dotenvResult['added'],
                    'dotenv_restored_review' => $dotenvResult['review_file'],
                    'server' => $local,
                    'apps_reset' => $appsReset,
                    'runtime_cleared' => $cleaned,
                    'safety_snapshot' => $safetySnapshot,
                    'warnings' => array_values(array_unique($warnings)),
                    'duration_ms' => StateRestoreFiles::elapsed($startedAt),
                ];
                $status->writeStatus($summary, $manifest);

                return $summary;
            } finally {
                StateRestoreFiles::removeTree($staging);
            }
        } catch (Throwable $e) {
            // Jangan tinggalkan restore (preflight maupun apply) tanpa jejak.
            if (!$dryRun) {
                $status->writeStatusError($snapshot, $e, $safetySnapshot);
            }
            throw $e;
        }
    }

    // ==================================================================
    // Staging
    // ==================================================================

    private function createStaging(): string
    {
        $dir = rtrim(sys_get_temp_dir(), '/') . '/' . self::STAGING_PREFIX
            . date('YmdHis') . '-' . bin2hex(random_bytes(4));
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Tidak bisa membuat direktori staging restore: ' . $dir . '.');
        }
        @chmod($dir, 0700);

        return $dir;
    }

    // ==================================================================
    // Util
    // ==================================================================

    private function dbBackup(): DbBackup
    {
        return $this->dbBackup ??= new DbBackup($this->sqliteFile, $this->dbBackupDir);
    }
}
