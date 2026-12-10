<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Storage\AppStore;
use app\library\Storage\DbBackup;
use app\library\Storage\JsonStore;
use app\library\Storage\SchemaMigrations;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use InvalidArgumentException;
use PDO;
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

    /** Direktori cache runtime yang menunjuk host lama (dibersihkan best-effort). */
    private const RUNTIME_CACHE_DIRS = [
        'agent-tls',
        'agent-jobs',
        'terminal',
        'adminer-helper',
        'adminer-proxy',
        'files-transfer',
        'sessions',
    ];

    /**
     * Path bundle yang berisi rahasia per server — tidak pernah ditimpa tanpa
     * `--force` (passphrase repo volume, env app, deploy key).
     */
    private const PROTECTED_PREFIXES = ['data/env/', 'data/keys/', 'data/restic/password'];

    /**
     * Pola umum staging StateBackup relatif terhadap target restore:
     * `…/staging/<timestamp>-<hex>/manifest.json` (fallback; preferensi
     * kandidat turunan `state_backup_dir` lihat
     * {@see self::locateBundleRoot()}).
     */
    private const STAGING_BUNDLE_PATTERN = '#(^|/)staging/\d{14}(-[0-9a-f]{4,16})?/manifest\.json$#';

    private const MAX_BUNDLE_DEPTH = 12;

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

        $this->basePath = rtrim(self::optionString($options, 'base_path', (string) base_path()), '/');
        $this->sqliteFile = self::optionString($options, 'sqlite_file', (string) config('deploy.sqlite_file', ''));
        $this->databasePath = rtrim(
            self::optionString($options, 'database_path', (string) config('deploy.database_path', $this->basePath . '/database')),
            '/'
        );
        $this->brandingDir = rtrim(
            self::optionString(
                $options,
                'branding_dir',
                (string) config('deploy.branding_dir', $this->sqliteFile !== '' ? dirname($this->sqliteFile) . '/branding' : '')
            ),
            '/'
        );
        $this->parkedRoot = rtrim(
            self::optionString(
                $options,
                'parked_root',
                (string) config('deploy.parked_root', $this->databasePath . '/parked')
            ),
            '/'
        );
        $this->appsPath = rtrim(
            self::optionString($options, 'apps_path', (string) config('deploy.apps_path', $this->basePath . '/apps')),
            '/'
        );
        $this->letsencryptPath = rtrim(
            self::optionString(
                $options,
                'letsencrypt_path',
                (string) config('deploy.state_backup_letsencrypt_path', (string) config('deploy.letsencrypt_path', '/etc/letsencrypt'))
            ),
            '/'
        );
        $this->stateDir = rtrim(
            self::optionString($options, 'state_dir', (string) config('deploy.state_backup_dir', $this->basePath . '/runtime/state-backup')),
            '/'
        );
        $this->runtimeDir = rtrim(
            self::optionString($options, 'runtime_dir', $this->basePath . '/runtime'),
            '/'
        );
        $this->dotenvPath = self::optionString($options, 'dotenv_path', $this->basePath . '/.env');
        $this->workerPidFile = self::optionString($options, 'worker_pid_file', $this->runtimeDir . '/webman.pid');
        $this->appDomain = strtolower(rtrim(
            self::optionString($options, 'app_domain', (string) config('deploy.app_domain', 'example.com')),
            '.'
        ));
        $this->portRange = self::normalizePortRange($options['port_range'] ?? config('deploy.port_range', ['start' => 30000, 'end' => 30999]));
        $hostname = gethostname();
        $this->hostname = self::optionString($options, 'hostname', is_string($hostname) ? $hostname : 'server');
        $this->mode = strtolower(trim(self::optionString($options, 'mode', (string) config('deploy.mode', 'dashboard'))));
        $this->dbBackupDir = rtrim(
            self::optionString(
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

        // Kegagalan konfigurasi repo/passphrase = preflight TANPA jejak status
        // (jangan membuat direktori status bila repo belum dikonfigurasi).
        $this->assertNotAgentMode();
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
            $snapshot = $this->resolveSnapshot($snapshotRef);
            $this->assertWorkerStopped();
            if ($this->targetDatabaseHasRows($this->sqliteFile) && !$force) {
                throw new InvalidArgumentException(
                    'Basis data tujuan sudah berisi data (' . $this->sqliteFile . '). '
                    . 'Jalankan ulang dengan --force untuk menimpanya (safety snapshot dibuat lebih dulu).'
                );
            }
            $this->assertWritable(dirname($this->sqliteFile), 'Direktori basis data tujuan');
            if ($letsencrypt && is_dir($this->letsencryptPath)) {
                // Gate isi menunggu manifest (bundle mungkin tidak memuat LE).
                $this->assertWritable($this->letsencryptPath, 'Direktori Let\'s Encrypt tujuan');
            }

            // ---------- A2. Unduh & validasi bundle ----------
            $staging = $this->createStaging();
            try {
                $this->restic->restore($snapshot, $staging);
                $root = $this->locateBundleRoot($staging);
                $manifest = $this->readManifest($root);
                $this->assertSchemaSupported($manifest);
                $verify = $this->verifyBundle($root, $manifest);

                $dbSource = $root . '/' . StateBundle::DIR_DB . '/rames.sqlite';
                $this->assertDatabaseIntegrity($dbSource);

                $warnings = self::manifestWarnings($manifest);
                $plans = $this->buildPlan($root, $manifest, $letsencrypt);
                $warnings = array_merge($warnings, $plans['warnings']);

                if ($letsencrypt && $plans['letsencrypt']) {
                    if (!is_dir($this->letsencryptPath)) {
                        throw new InvalidArgumentException(
                            'Direktori Let\'s Encrypt tujuan tidak ditemukan: ' . $this->letsencryptPath
                            . '. Buat dulu, atau jalankan restore dengan --no-letsencrypt.'
                        );
                    }
                    if (self::dirHasEntries($this->letsencryptPath)) {
                        if (!$force) {
                            throw new InvalidArgumentException(
                                'Direktori Let\'s Encrypt tujuan sudah berisi (' . $this->letsencryptPath . '). '
                                . 'Jalankan ulang dengan --force untuk menimpanya, atau pakai --no-letsencrypt.'
                            );
                        }
                        $warnings[] = 'Let\'s Encrypt tujuan ditimpa (--force): berkas sertifikat lama diganti.';
                    }
                }
                if ($plans['apps'] && is_dir($this->appsPath) && self::dirHasEntries($this->appsPath) && !$force) {
                    throw new InvalidArgumentException(
                        'Direktori app tujuan (' . $this->appsPath . ') sudah berisi. '
                        . 'Jalankan ulang dengan --force untuk menimpanya.'
                    );
                }

                $dotenvPlan = $this->planDotenv($root, $dotenv);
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
                        'duration_ms' => self::elapsed($startedAt),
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
                $dataCopy = $this->applyPlan($root, $this->planEntries($plans['files'], false), $force);
                $copied += $dataCopy['copied'];
                $warnings = array_merge($warnings, $dataCopy['warnings']);

                // 3) Merge `.env` (hanya rahasia yang belum ada).
                $dotenvResult = $this->applyDotenv($root, $dotenv);

                // 4) Let's Encrypt (berkas + symlink live/).
                if ($letsencrypt) {
                    $leCopy = $this->applyPlan($root, $this->planEntries($plans['files'], true), $force);
                    $copied += $leCopy['copied'];
                    $warnings = array_merge($warnings, $leCopy['warnings']);
                }

                // 5) Ganti DB atomik PALING AKHIR.
                $dbTarget = $this->replaceDatabase($dbSource);

                // 6) Langkah bergantung DB baru.
                $local = $this->reidentifyLocal();
                $appsReset = $this->resetApps($manifest);
                $cleaned = $this->cleanRuntimeCaches();

                // 7) Vhost tidak ditulis di sini (host port belum dialokasikan).
                $warnings = array_merge($warnings, $this->vhostWarnings());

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
                    'duration_ms' => self::elapsed($startedAt),
                ];
                $this->writeStatus($summary, $manifest);

                return $summary;
            } finally {
                self::removeTree($staging);
            }
        } catch (Throwable $e) {
            // Jangan tinggalkan restore (preflight maupun apply) tanpa jejak.
            if (!$dryRun) {
                $this->writeStatusError($snapshot, $e, $safetySnapshot);
            }
            throw $e;
        }
    }

    // ==================================================================
    // Preflight
    // ==================================================================

    private function assertNotAgentMode(): void
    {
        if ($this->mode === 'agent') {
            throw new InvalidArgumentException(
                'Restore state dashboard tidak bisa dijalankan di mode agent (RAMES_MODE=agent). '
                . 'Jalankan di kontrol plane (dashboard).'
            );
        }
    }

    /**
     * Resolusi `latest`/id pendek ke id snapshot penuh yang ada di repo.
     */
    private function resolveSnapshot(string $ref): string
    {
        if ($this->sqliteFile === '') {
            throw new InvalidArgumentException('Lokasi basis data tujuan belum dikonfigurasi (deploy.sqlite_file).');
        }

        $snapshots = [];
        foreach ($this->restic->snapshots() as $row) {
            $id = strtolower(trim((string) ($row['id'] ?? '')));
            if ($id === '' || preg_match('/^[0-9a-f]{4,64}$/', $id) !== 1) {
                continue;
            }
            $snapshots[] = $id;
        }
        if ($snapshots === []) {
            throw new InvalidArgumentException(
                'Repo state tidak memuat snapshot (tag ' . StateRestic::TAG . '). Jalankan backup state lebih dulu.'
            );
        }
        if ($ref === 'latest') {
            return (string) end($snapshots);
        }

        $needle = strtolower($ref);
        foreach ($snapshots as $id) {
            if ($id === $needle) {
                return $id;
            }
        }
        foreach ($snapshots as $id) {
            if (str_starts_with($id, $needle)) {
                return $id;
            }
        }

        throw new InvalidArgumentException('Snapshot "' . $ref . '" tidak ditemukan di repo state.');
    }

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

    /**
     * Cari direktori bundle hasil `restic restore` dengan **urutan preferensi**:
     *
     *  1. `manifest.json` tepat di root target ⇒ menang (eksplisit).
     *  2. Kandidat yang cocok pola **turunan `state_backup_dir`** yang
     *     dikonfigurasi (`relative(base_path)/staging/<ts>/manifest.json`, atau
     *     path absolut tanpa `/` bila di luar base) ⇒ tepat satu menang;
     *     >1 = ambigu.
     *  3. Pola umum `…/staging/<14 digit>(-hex)?/manifest.json` ⇒ tepat satu
     *     menang; >1 = ambigu.
     *  4. Selain itu = tidak ada bundle sah.
     *
     * Batas yang disengaja: decoy di path umum `staging/<ts>` **tidak menang**
     * bila bundle asli berada di `state_backup_dir` yang dikonfigurasi, tetapi
     * bila hanya decoy itu yang ada (tanpa kandidat turunan) ia tetap diterima —
     * membedakannya butuh informasi tambahan yang tidak ada di snapshot.
     */
    private function locateBundleRoot(string $staging): string
    {
        $staging = rtrim($staging, '/');

        // 1) Manifest di root target — eksplisit, tanpa heuristik.
        if (is_file($staging . '/' . StateBundle::MANIFEST_NAME)) {
            return $staging;
        }

        /** @var array<int,string> $candidates */
        $candidates = [];
        $walk = function (string $dir, string $relative, int $depth) use (&$walk, &$candidates): void {
            if ($depth > self::MAX_BUNDLE_DEPTH) {
                return;
            }
            $entries = @scandir($dir);
            if ($entries === false) {
                return;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $dir . '/' . $entry;
                if (is_link($path) || !is_dir($path)) {
                    continue;
                }
                $rel = $relative === '' ? $entry : $relative . '/' . $entry;
                if (is_file($path . '/' . StateBundle::MANIFEST_NAME)) {
                    $manifestRel = $rel . '/' . StateBundle::MANIFEST_NAME;
                    if ($this->matchesDerivedStateDir($manifestRel)
                        || preg_match(self::STAGING_BUNDLE_PATTERN, $manifestRel) === 1) {
                        $candidates[] = $rel;
                    }
                    continue;
                }
                $walk($path, $rel, $depth + 1);
            }
        };
        $walk($staging, '', 0);
        $candidates = array_values(array_unique($candidates));

        // 2) Preferensi: kandidat di `state_backup_dir` yang dikonfigurasi.
        $derived = array_values(array_filter(
            $candidates,
            fn (string $rel): bool => $this->matchesDerivedStateDir($rel . '/' . StateBundle::MANIFEST_NAME)
        ));
        if (count($derived) === 1) {
            return $staging . '/' . $derived[0];
        }
        if (count($derived) > 1) {
            throw $this->ambiguousBundle($derived);
        }

        // 3) Pola umum staging.
        $general = array_values(array_filter(
            $candidates,
            static fn (string $rel): bool => preg_match(
                self::STAGING_BUNDLE_PATTERN,
                $rel . '/' . StateBundle::MANIFEST_NAME
            ) === 1
        ));
        if (count($general) === 1) {
            return $staging . '/' . $general[0];
        }
        if (count($general) > 1) {
            throw $this->ambiguousBundle($general);
        }

        throw new InvalidArgumentException(
            'Bundle hasil restore tidak memuat ' . StateBundle::MANIFEST_NAME
            . ' yang sah (root target atau …/staging/<timestamp>/).'
        );
    }

    /**
     * @param array<int,string> $candidates
     */
    private function ambiguousBundle(array $candidates): RuntimeException
    {
        $labels = array_map(
            static fn (string $rel): string => $rel === '' ? '(root target)' : $rel,
            $candidates
        );

        return new RuntimeException(
            'Bundle hasil restore ambigu — beberapa kandidat: ' . implode(', ', $labels) . '.'
        );
    }

    /**
     * Path relatif `…/manifest.json` cocok pola turunan `state_backup_dir` yang
     * dikonfigurasi? (`STATE_BACKUP_DIR` bisa dikustom.)
     */
    private function matchesDerivedStateDir(string $relative): bool
    {
        $dir = rtrim($this->stateDir, '/');
        if ($dir === '' || $dir === '/') {
            return false;
        }
        $base = rtrim($this->basePath, '/') . '/';
        if (str_starts_with($dir . '/', $base)) {
            $dir = substr($dir, strlen($base));
        }
        $dir = ltrim($dir, '/');
        if ($dir === '') {
            return false;
        }

        return preg_match(
            '#(^|/)' . preg_quote($dir, '#') . '/staging/\d{14}(-[0-9a-f]{4,16})?/manifest\.json$#',
            $relative
        ) === 1;
    }

    /**
     * @return array<string,mixed>
     */
    private function readManifest(string $root): array
    {
        $path = $root . '/' . StateBundle::MANIFEST_NAME;
        $raw = @file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            throw new InvalidArgumentException('Manifest bundle kosong/tidak terbaca.');
        }
        $manifest = json_decode($raw, true);
        if (!is_array($manifest)) {
            throw new InvalidArgumentException('Manifest bundle rusak (JSON tidak valid).');
        }
        try {
            StateBundle::validateManifest($manifest);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }

        return $manifest;
    }

    /**
     * @param array<string,mixed> $manifest
     */
    private function assertSchemaSupported(array $manifest): void
    {
        $schema = (int) ($manifest['schema_version'] ?? 0);
        if ($schema > SchemaMigrations::LATEST) {
            throw new InvalidArgumentException(
                'Bundle dibuat oleh dashboard versi lebih baru (schema_version ' . $schema
                . ' > ' . SchemaMigrations::LATEST . '): kode dashboard terlalu tua. '
                . 'Perbarui dashboard (self-update) lalu jalankan restore lagi.'
            );
        }
    }

    /**
     * Verifikasi sha256 setiap berkas & bentuk symlink SEBELUM menulis apa pun.
     *
     * @param array<string,mixed> $manifest
     * @return array{files:int,bytes:int,paths:array<int,string>}
     */
    private function verifyBundle(string $root, array $manifest): array
    {
        $files = 0;
        $bytes = 0;
        $paths = [];
        $entries = is_array($manifest['files'] ?? null) ? $manifest['files'] : [];

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new InvalidArgumentException('Manifest rusak: entri `files` harus objek.');
            }
            $relative = (string) ($entry['path'] ?? '');
            if (!StateBundle::isAllowedRestorePath($relative)) {
                throw new InvalidArgumentException('Manifest memuat path di luar root restore: ' . $relative . '.');
            }
            $type = (string) ($entry['type'] ?? 'file');
            $paths[] = $relative;

            if ($type === 'symlink') {
                $link = $this->bundleLinkPath($root, $relative);
                if (!is_link($link)) {
                    throw new InvalidArgumentException('Bundle tidak memuat symlink yang tercatat: ' . $relative . '.');
                }
                $target = @readlink($link);
                if (!is_string($target) || $target !== (string) ($entry['target'] ?? '')) {
                    throw new InvalidArgumentException('Symlink bundle berubah (target tidak sama): ' . $relative . '.');
                }
                try {
                    StateBundle::resolveSymlinkTarget($relative, $target);
                } catch (RuntimeException $e) {
                    throw new InvalidArgumentException($e->getMessage(), 0, $e);
                }
                continue;
            }

            $absolute = StateBundle::safeJoin($root, $relative);
            if (!is_file($absolute)) {
                throw new InvalidArgumentException('Berkas bundle hilang: ' . $relative . '.');
            }
            $expected = (string) ($entry['sha256'] ?? '');
            $actual = StateBundle::sha256File($absolute);
            if (!hash_equals($expected, $actual)) {
                throw new InvalidArgumentException(
                    'Checksum bundle tidak cocok untuk ' . $relative . ' (sha256 berbeda) — restore dibatalkan.'
                );
            }
            $files++;
            $bytes += (int) (filesize($absolute) ?: 0);
        }

        return ['files' => $files, 'bytes' => $bytes, 'paths' => $paths];
    }

    /**
     * `PRAGMA integrity_check` pada DB staging — dibuka **read-only** (tanpa
     * membuat berkas / migrasi).
     */
    private function assertDatabaseIntegrity(string $dbPath): void
    {
        if (!is_file($dbPath)) {
            throw new InvalidArgumentException('Bundle tidak memuat db/rames.sqlite — restore dibatalkan.');
        }
        try {
            $pdo = new PDO('sqlite:file:' . $dbPath . '?mode=ro', null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 10,
            ]);
            $result = $pdo->query('PRAGMA integrity_check')->fetchColumn();
        } catch (Throwable $e) {
            throw new InvalidArgumentException(
                'PRAGMA integrity_check tidak bisa dijalankan — basis data bundle rusak: ' . self::cleanMessage($e),
                0,
                $e
            );
        }
        if (!is_string($result) || strtolower(trim($result)) !== 'ok') {
            throw new InvalidArgumentException(
                'PRAGMA integrity_check gagal pada db/rames.sqlite bundle: ' . (is_string($result) ? $result : 'unknown') . '.'
            );
        }
    }

    /**
     * Worker dashboard (proses yang memegang handle DB lama) harus berhenti.
     * Pid file kosong/tidak menunjuk proses hidup ⇒ diabaikan.
     */
    private function assertWorkerStopped(): void
    {
        if (!is_file($this->workerPidFile)) {
            return;
        }
        $raw = @file_get_contents($this->workerPidFile);
        if (!is_string($raw)) {
            return;
        }
        $pid = (int) trim($raw);
        if ($pid <= 0 || $pid === getmypid()) {
            return;
        }
        if (!self::pidAlive($pid)) {
            return;
        }

        throw new InvalidArgumentException(
            'Worker dashboard masih berjalan (pid ' . $pid . ', ' . $this->workerPidFile . '). '
            . 'Hentikan container dulu: docker compose stop webman — lalu jalankan restore lagi.'
        );
    }

    private static function pidAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (is_dir('/proc/' . $pid)) {
            return true;
        }

        return function_exists('posix_kill') && @posix_kill($pid, 0);
    }

    /**
     * DB tujuan sudah berisi baris pada tabel inti?
     */
    private function targetDatabaseHasRows(string $file): bool
    {
        if ($file === '' || !is_file($file)) {
            return false;
        }
        try {
            $pdo = new PDO('sqlite:file:' . $file . '?mode=ro', null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 10,
            ]);
            foreach (['apps_apps', 'auth_users', 'billing_users'] as $table) {
                $exists = $pdo->query(
                    'SELECT COUNT(*) FROM sqlite_master WHERE type = \'table\' AND name = ' . $pdo->quote($table)
                )->fetchColumn();
                if ((int) $exists === 0) {
                    continue;
                }
                $count = (int) $pdo->query('SELECT COUNT(*) FROM "' . $table . '"')->fetchColumn();
                if ($count > 0) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            throw new InvalidArgumentException(
                'Basis data tujuan tidak bisa dibaca (' . $file . '): ' . self::cleanMessage($e) . '.',
                0,
                $e
            );
        }

        return false;
    }

    /**
     * Rencana penulisan: berkas mana ke mana, symlink, gates `data/apps` &
     * Let's Encrypt, plus validasi symlink sisi tujuan SEBELUM efek samping.
     *
     * @param array<string,mixed> $manifest
     * @return array{files:array<int,array{bundle:string,root:string,relative:string,type:string,target:string}>,apps:bool,letsencrypt:bool,warnings:array<int,string>}
     */
    private function buildPlan(string $root, array $manifest, bool $letsencrypt): array
    {
        $plan = [];
        $warnings = [];
        $hasApps = false;
        $hasLetsencrypt = false;
        $entries = is_array($manifest['files'] ?? null) ? $manifest['files'] : [];

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $relative = (string) ($entry['path'] ?? '');
            $type = (string) ($entry['type'] ?? 'file');

            if (str_starts_with($relative, 'etc/letsencrypt/')) {
                $hasLetsencrypt = true;
                if (!$letsencrypt) {
                    continue;
                }
            }
            if (str_starts_with($relative, 'data/apps/')) {
                $hasApps = true;
            }

            $destination = $this->destinationFor($relative, $letsencrypt);
            if ($destination === null) {
                continue;
            }
            $target = self::assertPlainPath($destination['root'], $destination['relative'], $type === 'symlink');
            $plan[] = [
                'bundle' => $relative,
                'root' => $destination['root'],
                'relative' => $destination['relative'],
                'type' => $type,
                'target' => $type === 'symlink' ? (string) ($entry['target'] ?? '') : '',
            ];
        }

        if ($hasLetsencrypt && !$letsencrypt) {
            $warnings[] = 'Let\'s Encrypt dilewati (--no-letsencrypt): sertifikat tidak disalin.';
        }
        if ($hasApps && !is_dir($this->appsPath)) {
            $warnings[] = 'Direktori app tujuan belum ada: ' . $this->appsPath . ' (akan dibuat).';
        }

        return [
            'files' => $plan,
            'apps' => $hasApps,
            'letsencrypt' => $hasLetsencrypt,
            'warnings' => $warnings,
        ];
    }

    /**
     * Pemetaan path bundle → lokasi konfigurasi tujuan.
     *
     * @return array{root:string,relative:string}|null
     */
    private function destinationFor(string $path, bool $letsencrypt): ?array
    {
        foreach ([
            'data/env/' => $this->databasePath . '/env',
            'data/keys/' => $this->databasePath . '/keys',
            'data/parked/' => $this->parkedRoot,
            'data/branding/' => $this->brandingDir,
            'data/apps/' => $this->appsPath,
        ] as $prefix => $root) {
            if (str_starts_with($path, $prefix)) {
                return ['root' => $root, 'relative' => substr($path, strlen($prefix))];
            }
        }
        if ($path === 'data/restic/password') {
            return ['root' => $this->databasePath . '/restic', 'relative' => 'password'];
        }
        if (str_starts_with($path, 'etc/letsencrypt/')) {
            return $letsencrypt
                ? ['root' => $this->letsencryptPath, 'relative' => substr($path, strlen('etc/letsencrypt/'))]
                : null;
        }

        return null;
    }

    /**
     * @return array{mode:string,added:array<int,string>,warnings:array<int,string>}
     */
    private function planDotenv(string $root, string $dotenv): array
    {
        $bundleEnv = $root . '/etc/dashboard.env';
        if (!is_file($bundleEnv)) {
            return ['mode' => $dotenv, 'added' => [], 'warnings' => []];
        }
        if ($dotenv === 'none') {
            return [
                'mode' => 'none',
                'added' => [],
                'warnings' => ['etc/dashboard.env di bundle dilewati (--dotenv=none).'],
            ];
        }

        // Berkas biasa tidak boleh menimpa symlink — validasi sebelum efek samping.
        foreach ([$this->dotenvPath, $this->basePath . '/.env.restored'] as $target) {
            if (is_link($target)) {
                throw new InvalidArgumentException(
                    'Tujuan ' . $target . ' adalah symlink — restore tidak menimpa symlink dengan berkas biasa.'
                );
            }
        }

        $existing = $this->readDotenvKeys($this->dotenvPath);
        $values = self::parseDotenv((string) file_get_contents($bundleEnv));
        $added = [];
        foreach ($values as $key => $value) {
            if (!$this->isSecretDotenvKey($key) || array_key_exists($key, $existing)) {
                continue;
            }
            $added[] = $key;
        }

        return ['mode' => 'merge', 'added' => $added, 'warnings' => []];
    }

    // ==================================================================
    // Terapkan
    // ==================================================================

    /**
     * Ganti DB secara atomik: tulis ke berkas temp di direktori yang sama,
     * chmod 0600, lalu `rename()`. Hanya setelah itu WAL/SHM lama dibuang.
     */
    private function replaceDatabase(string $source): string
    {
        $dir = dirname($this->sqliteFile);
        $this->ensureDir($dir, 0750);
        $this->assertWritable($dir, 'Direktori basis data tujuan');

        $tmp = $dir . '/.rames-restore-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $this->copyFile($source, $tmp, 0600);
            // Tutup handle SQLite proses ini SEBELUM berkas diganti: penutupan
            // connection bisa melakukan checkpoint WAL ke path lama, dan sidecar
            // yang lahir setelah rename akan menempel ke DB baru.
            SqliteDatabase::reset();
            if (!@rename($tmp, $this->sqliteFile)) {
                @unlink($tmp);
                throw new RuntimeException('Gagal mengganti basis data tujuan dengan hasil restore: ' . $this->sqliteFile . '.');
            }
        } catch (Throwable $e) {
            @unlink($tmp);
            throw $e instanceof RuntimeException ? $e : new RuntimeException(self::cleanMessage($e), 0, $e);
        }

        // Sidecar WAL/SHM lama milik inode DB sebelumnya.
        @unlink($this->sqliteFile . '-wal');
        @unlink($this->sqliteFile . '-shm');

        return $this->sqliteFile;
    }

    /**
     * Pisahkan rencana menjadi entri data dan entri Let's Encrypt.
     *
     * @param array<int,array{bundle:string,root:string,relative:string,type:string,target:string}> $files
     * @return array<int,array{bundle:string,root:string,relative:string,type:string,target:string}>
     */
    private function planEntries(array $files, bool $letsencrypt): array
    {
        return array_values(array_filter(
            $files,
            static fn (array $entry): bool => str_starts_with($entry['bundle'], 'etc/letsencrypt/') === $letsencrypt
        ));
    }

    /**
     * Terapkan sekumpulan entri rencana.
     *
     * Kebijakan kolisi: berkas rahasia per server (`data/env/*`, `data/keys/*`,
     * `data/restic/password`) yang sudah ada dengan isi BERBEDA tidak ditimpa
     * tanpa `--force` — versi bundle ditulis ke `<nama>.restored` + warning.
     * Dengan `--force` berkas asli di-backup ke `<nama>.bak` (nama tetap, 0600) lebih dulu.
     *
     * @param array<int,array{bundle:string,root:string,relative:string,type:string,target:string}> $entries
     * @return array{copied:int,warnings:array<int,string>}
     */
    private function applyPlan(string $root, array $entries, bool $force): array
    {
        $copied = 0;
        $warnings = [];
        foreach ($entries as $entry) {
            $relative = $entry['bundle'];
            $destination = $entry['root'] . '/' . $entry['relative'];

            if ($entry['type'] === 'symlink') {
                // Validasi ulang dengan anchor root tujuan (bukan root bundle).
                try {
                    StateBundle::resolveSymlinkTarget($entry['relative'], $entry['target']);
                } catch (RuntimeException $e) {
                    throw new InvalidArgumentException($e->getMessage(), 0, $e);
                }
                $this->writeSymlink($destination, $entry['target']);
                $copied++;
                continue;
            }

            $source = StateBundle::safeJoin($root, $relative);
            $mode = $this->destinationMode($relative, $source);

            if (self::isProtectedBundlePath($relative)) {
                $result = $this->copyProtected($source, $destination, $mode, $force, $relative);
                $copied += $result['copied'] ? 1 : 0;
                if ($result['warning'] !== null) {
                    $warnings[] = $result['warning'];
                }
                continue;
            }

            if (str_starts_with($relative, 'data/branding/') && is_file($destination)
                && !self::sameContent($source, $destination)) {
                $warnings[] = 'branding "' . $relative . '" ditimpa versi bundle.';
            }
            $this->copyFile($source, $destination, $mode);
            $copied++;
        }

        return ['copied' => $copied, 'warnings' => $warnings];
    }

    /**
     * Salin berkas rahasia dengan kebijakan kolisi (lihat {@see self::applyPlan()}).
     *
     * @return array{copied:bool,warning:?string}
     */
    private function copyProtected(string $source, string $destination, int $mode, bool $force, string $label): array
    {
        if (!file_exists($destination) && !is_link($destination)) {
            $this->copyFile($source, $destination, $mode);

            return ['copied' => true, 'warning' => null];
        }
        if (is_link($destination) || !is_file($destination)) {
            // Preflight sudah menolak symlink; direktori di posisi berkas = gagal.
            throw new InvalidArgumentException('Tujuan ' . $destination . ' bukan berkas biasa — restore dibatalkan.');
        }
        if (self::sameContent($source, $destination)) {
            return ['copied' => false, 'warning' => null];
        }

        $review = $destination . '.restored';
        if (!$force) {
            $this->copyFile($source, $review, 0600);

            return [
                'copied' => false,
                'warning' => $label . ' target dipertahankan (isi berbeda) — versi dari bundle di ' . basename($review) . '.',
            ];
        }

        // Nama tetap (bukan `.bak.<hex>`) supaya restore berulang tidak
        // menumpuk salinan; mode 0600.
        $backup = $destination . '.bak';
        $this->copyFile($destination, $backup, 0600);
        $this->copyFile($source, $destination, $mode);

        return [
            'copied' => true,
            'warning' => $label . ' ditimpa (--force) — salinan asli di ' . basename($backup) . '.',
        ];
    }

    private static function isProtectedBundlePath(string $relative): bool
    {
        foreach (self::PROTECTED_PREFIXES as $prefix) {
            if ($relative === $prefix || str_starts_with($relative, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function sameContent(string $a, string $b): bool
    {
        $hashA = @hash_file('sha256', $a);
        $hashB = @hash_file('sha256', $b);
        if (!is_string($hashA) || !is_string($hashB)) {
            return false;
        }

        return hash_equals($hashA, $hashB);
    }

    /**
     * Mode tujuan: env/keys/passphrase selalu 0600; selain itu warisi sumber
     * dengan izin grup/lainnya dibatasi (`StateBackup::sourceMode()`).
     */
    private function destinationMode(string $relative, string $source): int
    {
        foreach (['data/env/', 'data/keys/'] as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                return 0600;
            }
        }
        if ($relative === 'data/restic/password') {
            return 0600;
        }

        return self::sourceMode($source);
    }

    /**
     * Tulis isi berkas ke tujuan (menolak menimpa symlink).
     */
    private function copyFile(string $source, string $destination, int $mode): void
    {
        if (is_link($destination)) {
            throw new InvalidArgumentException(
                'Tujuan ' . $destination . ' adalah symlink — restore tidak menimpa symlink dengan berkas biasa.'
            );
        }
        $this->ensureDir(dirname($destination), $this->dirModeFor(dirname($source)));

        $in = @fopen($source, 'rb');
        if ($in === false) {
            throw new RuntimeException('Tidak bisa membaca berkas bundle: ' . $source . '.');
        }
        $out = @fopen($destination, 'wb');
        if ($out === false) {
            @fclose($in);
            throw new RuntimeException('Tidak bisa menulis berkas tujuan: ' . $destination . '.');
        }
        // Batasi izin SEBELUM isi ditulis (hindari jendela terlalu longgar).
        @chmod($destination, $mode);

        try {
            if (stream_copy_to_stream($in, $out) === false) {
                throw new RuntimeException('Gagal menyalin berkas: ' . $source . ' → ' . $destination . '.');
            }
        } finally {
            @fclose($in);
            @fclose($out);
        }
    }

    /**
     * Buat ulang symlink (layout certbot `live/`). Symlink lama diganti; berkas
     * biasa di posisi yang sama DITOLAK (jangan menimpa berkas dengan symlink).
     */
    private function writeSymlink(string $destination, string $target): void
    {
        if (is_link($destination)) {
            if (@readlink($destination) === $target) {
                return;
            }
            @unlink($destination);
        } elseif (file_exists($destination)) {
            throw new InvalidArgumentException(
                'Tujuan ' . $destination . ' sudah ada sebagai berkas biasa — tidak boleh ditimpa symlink.'
            );
        }

        $this->ensureDir(dirname($destination), 0750);
        if (!@symlink($target, $destination)) {
            throw new RuntimeException('Gagal membuat symlink: ' . $destination . ' → ' . $target . '.');
        }
    }

    /**
     * @return array{mode:string,added:array<int,string>,review_file:?string}
     */
    private function applyDotenv(string $root, string $dotenv): array
    {
        $bundleEnv = $root . '/etc/dashboard.env';
        if ($dotenv === 'none' || !is_file($bundleEnv)) {
            return ['mode' => $dotenv, 'added' => [], 'review_file' => null];
        }

        $existingContent = is_file($this->dotenvPath) ? (string) @file_get_contents($this->dotenvPath) : '';
        $existingKeys = $this->readDotenvKeys($this->dotenvPath);
        $bundleValues = self::parseDotenv((string) file_get_contents($bundleEnv));

        $additions = [];
        foreach ($bundleValues as $key => $value) {
            if (!$this->isSecretDotenvKey($key) || array_key_exists($key, $existingKeys)) {
                continue;
            }
            $additions[$key] = $value;
        }

        $merged = $existingContent;
        if ($additions !== []) {
            if ($merged !== '' && !str_ends_with($merged, "\n")) {
                $merged .= "\n";
            }
            foreach ($additions as $key => $value) {
                $merged .= $key . '=' . self::encodeDotenvValue($value) . "\n";
            }
            $this->writeFileAtomic($this->dotenvPath, $merged, 0600);
        }

        $review = $this->basePath . '/.env.restored';
        $this->writeFileAtomic($review, $merged, 0600);

        return ['mode' => 'merge', 'added' => array_keys($additions), 'review_file' => $review];
    }

    /**
     * Re-identitas baris server `local` (nama host, domain, rentang port).
     * `id`/`kind` tidak disentuh (dipaksa `ServerStore`).
     *
     * @return array{name:string,domain:string,port_range:array{start:int,end:int}}
     */
    private function reidentifyLocal(): array
    {
        $env = $this->readDotenvValues($this->dotenvPath);
        $domain = strtolower(rtrim(trim((string) ($env['APP_DOMAIN'] ?? '')), '.'));
        if ($domain === '') {
            $domain = $this->appDomain;
        }
        $range = $this->portRange;
        $start = (int) ($env['PORT_RANGE_START'] ?? 0);
        $end = (int) ($env['PORT_RANGE_END'] ?? 0);
        if ($start > 0 && $end > $start && $end <= 65535) {
            $range = ['start' => $start, 'end' => $end];
        }

        $servers = $this->servers();
        if ($servers->find(ServerStore::LOCAL_ID) === null) {
            // Snapshot lama/rusak tanpa baris lokal: self-heal dulu.
            $servers->local();
        }
        $servers->update(ServerStore::LOCAL_ID, function (array &$server) use ($domain, $range): void {
            $server['name'] = $this->hostname;
            $server['domain'] = $domain;
            $server['port_range'] = ['start' => $range['start'], 'end' => $range['end']];
        });

        return ['name' => $this->hostname, 'domain' => $domain, 'port_range' => $range];
    }

    /**
     * Reset state turunan (status/containers/port/SSL) seluruh app hasil
     * restore; `deploy_history` dipertahankan + entri penanda; `server_id` tetap.
     *
     * Entri penanda memakai `status='info'` (bukan `success`/`restored`) supaya
     * {@see \app\controller\app\AppControllerBase::resolveActiveSha()} tidak
     * menganggap restore sebagai deploy aktif berkode kosong; `sha` diisi commit
     * bundle (bila ada) hanya sebagai konteks riwayat.
     *
     * @param array<string,mixed> $manifest
     */
    private function resetApps(array $manifest): int
    {
        $store = new AppStore($this->sqliteFile);
        $now = date('c');
        $commit = strtolower(trim((string) ($manifest['git_commit'] ?? '')));
        $sha = preg_match('/^[0-9a-f]{7,64}$/', $commit) === 1 ? $commit : '';
        $short = $sha !== '' ? substr($sha, 0, 7) : '';
        $count = 0;

        foreach ($store->all() as $app) {
            if (!is_array($app)) {
                continue;
            }
            $id = (string) ($app['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $store->update($id, static function (array &$doc) use ($now, $sha, $short): void {
                $doc['status'] = 'unknown';
                $doc['stage'] = 'restored';
                $doc['message'] = self::APP_RESET_MESSAGE;
                $doc['containers'] = [];
                unset($doc['host_ports']);
                $doc['ssl_status'] = 'unknown';
                unset($doc['ssl_stage'], $doc['ssl_message'], $doc['ssl_error'], $doc['ssl_expires_at']);

                $history = is_array($doc['deploy_history'] ?? null) ? $doc['deploy_history'] : [];
                $history[] = [
                    'sha' => $sha,
                    'short' => $short,
                    'action' => 'restore',
                    // Bukan status deploy: jangan jadi "versi aktif".
                    'status' => 'info',
                    'message' => self::APP_RESET_MESSAGE,
                    'created_at' => $now,
                ];
                $doc['deploy_history'] = array_values($history);
            });
            $count++;
        }

        return $count;
    }

    /**
     * Bersihkan cache runtime yang menunjuk host lama (best-effort). Direktori
     * backup (`runtime/backup`, `runtime/db-backup`, `runtime/state-backup`)
     * TIDAK pernah disentuh.
     *
     * @return array<int,string> nama direktori yang dibersihkan
     */
    private function cleanRuntimeCaches(): array
    {
        $cleaned = [];
        foreach (self::RUNTIME_CACHE_DIRS as $name) {
            $dir = $this->runtimeDir . '/' . $name;
            if (!is_dir($dir)) {
                continue;
            }
            $entries = @scandir($dir);
            if ($entries === false) {
                continue;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                self::removeTree($dir . '/' . $entry);
            }
            $cleaned[] = $name;
        }

        return $cleaned;
    }

    /**
     * Vhost TIDAK ditulis/diaktifkan saat restore: host port per server belum
     * dialokasikan (`containers`/`host_ports` dikosongkan), jadi
     * `proxy_pass 127.0.0.1:<primary_port>` akan menunjuk port container yang
     * salah. Vhost baru dibuat saat deploy ulang.
     *
     * @return array<int,string>
     */
    private function vhostWarnings(): array
    {
        $pending = 0;
        foreach ((new AppStore($this->sqliteFile))->all() as $app) {
            if (!is_array($app) || AppStore::serverIdOf($app) !== ServerStore::LOCAL_ID) {
                continue;
            }
            if ((int) ($app['primary_port'] ?? 0) > 0) {
                $pending++;
            }
        }
        if ($pending === 0) {
            return [];
        }

        return [
            'Vhost Nginx untuk ' . $pending . ' app lokal dibuat saat deploy ulang — restore tidak menulis/mengaktifkan vhost.',
        ];
    }

    /**
     * @param array<string,mixed> $summary
     * @param array<string,mixed> $manifest
     */
    private function writeStatus(array $summary, array $manifest): void
    {
        try {
            (new JsonStore($this->statusFile()))->update(static function (array &$data) use ($summary, $manifest): void {
                $data = [
                    'at' => date('c'),
                    'status' => 'ok',
                    'snapshot' => $summary['snapshot'],
                    'bundle_created_at' => (string) ($manifest['created_at'] ?? ''),
                    'bundle_hostname' => (string) ($manifest['hostname'] ?? ''),
                    'bundle_app_domain' => (string) ($manifest['app_domain'] ?? ''),
                    'schema_version' => (int) ($manifest['schema_version'] ?? 0),
                    'files' => (int) $summary['files'],
                    'bytes' => (int) $summary['bytes'],
                    'counts' => $summary['counts'] ?? null,
                    'apps_reset' => (int) $summary['apps_reset'],
                    'letsencrypt' => (bool) $summary['letsencrypt'],
                    'dotenv' => (string) $summary['dotenv'],
                    'dotenv_added' => array_values((array) $summary['dotenv_added']),
                    'safety_snapshot' => $summary['safety_snapshot'],
                    'server' => $summary['server'],
                    'warnings' => array_values((array) $summary['warnings']),
                    'duration_ms' => (int) $summary['duration_ms'],
                    'error' => null,
                ];
            });
        } catch (Throwable) {
            // Status adalah telemetri; kegagalan menulisnya tidak membatalkan restore.
        }
    }

    /**
     * Catat kegagalan restore (tanpa rahasia) agar restore setengah jadi tidak
     * hilang tanpa jejak. Kegagalan menulis status tidak membatalkan error asli.
     */
    private function writeStatusError(string $snapshot, Throwable $e, ?string $safetySnapshot): void
    {
        try {
            (new JsonStore($this->statusFile()))->update(static function (array &$data) use ($snapshot, $e, $safetySnapshot): void {
                $data = [
                    'at' => date('c'),
                    'status' => 'error',
                    'snapshot' => $snapshot,
                    'error' => self::cleanMessage($e),
                    'safety_snapshot' => $safetySnapshot,
                    'updated_at' => date('c'),
                ];
            });
        } catch (Throwable) {
            // Error asli lebih penting daripada kegagalan menulis status.
        }
    }

    // ==================================================================
    // Util
    // ==================================================================

    private function servers(): ServerStore
    {
        return $this->servers ??= new ServerStore($this->sqliteFile);
    }

    private function dbBackup(): DbBackup
    {
        return $this->dbBackup ??= new DbBackup($this->sqliteFile, $this->dbBackupDir);
    }

    /**
     * `StateBundle::safeJoin` tidak bisa dipakai untuk path symlink (komponen
     * terakhirnya link) — root bagian dirname divalidasi terpisah.
     */
    private function bundleLinkPath(string $root, string $relative): string
    {
        $dir = dirname($relative);
        $base = $dir === '.' ? rtrim($root, '/') : StateBundle::safeJoin($root, $dir);

        return $base . '/' . basename($relative);
    }

    /**
     * Jalankan path relatif terhadap root tujuan & tolak symlink di sepanjang
     * komponen. Komponen terakhir: berkas biasa tidak boleh menimpa symlink,
     * sedangkan symlink boleh menggantikan symlink lama (restore idempoten).
     */
    private static function assertPlainPath(string $root, string $relative, bool $finalLinkAllowed = false): string
    {
        $current = rtrim($root, '/');
        $segments = array_values(array_filter(explode('/', $relative), static fn (string $s): bool => $s !== ''));
        $last = count($segments) - 1;
        foreach ($segments as $index => $segment) {
            $current .= '/' . $segment;
            if (is_link($current) && ($index < $last || !$finalLinkAllowed)) {
                throw new InvalidArgumentException(
                    'Tujuan ' . $current . ' adalah symlink — restore tidak menimpa symlink dengan berkas biasa.'
                );
            }
        }
        if ($finalLinkAllowed && file_exists($current) && !is_link($current)) {
            throw new InvalidArgumentException(
                'Tujuan ' . $current . ' sudah ada sebagai berkas biasa — tidak boleh ditimpa symlink.'
            );
        }

        return $current;
    }

    private function assertWritable(string $dir, string $label): void
    {
        $probe = $dir;
        while (!is_dir($probe) && dirname($probe) !== $probe) {
            $probe = dirname($probe);
        }
        if (!is_dir($probe) || !is_writable($probe)) {
            throw new InvalidArgumentException($label . ' tidak writable: ' . $probe . '.');
        }
    }

    private function ensureDir(string $dir, int $mode = 0750): void
    {
        if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new RuntimeException('Tidak bisa membuat direktori: ' . $dir . '.');
        }
    }

    private function dirModeFor(string $sourceDir): int
    {
        $perms = @fileperms($sourceDir);
        if ($perms === false) {
            return 0750;
        }
        $mode = $perms & 0777;
        if (($mode & 0002) !== 0) {
            $mode &= ~0002; // jangan pernah mewarisi izin world-writable
        }

        return $mode === 0 ? 0750 : $mode;
    }

    private static function sourceMode(string $source): int
    {
        $perms = @fileperms($source);
        $mode = $perms !== false ? ($perms & 0777) : 0640;
        if (($mode & 0002) !== 0) {
            return 0640; // jangan pernah mewarisi izin world-writable
        }

        return $mode === 0 ? 0640 : $mode;
    }

    private function writeFileAtomic(string $path, string $content, int $mode): void
    {
        $this->ensureDir(dirname($path), 0750);
        if (is_link($path)) {
            throw new InvalidArgumentException(
                'Tujuan ' . $path . ' adalah symlink — restore tidak menimpa symlink dengan berkas biasa.'
            );
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
            @unlink($tmp);
            throw new RuntimeException('Gagal menulis berkas: ' . $path . '.');
        }
        @chmod($tmp, $mode);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Gagal menyimpan berkas: ' . $path . '.');
        }
    }

    /**
     * Nama kunci `.env` (tanpa nilai) — untuk deteksi "sudah ada".
     *
     * @return array<string,true>
     */
    private function readDotenvKeys(string $file): array
    {
        $values = $this->readDotenvValues($file);
        $keys = [];
        foreach (array_keys($values) as $key) {
            $keys[$key] = true;
        }

        return $keys;
    }

    /**
     * @return array<string,string>
     */
    private function readDotenvValues(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $raw = @file_get_contents($file);

        return is_string($raw) ? self::parseDotenv($raw) : [];
    }

    /**
     * Parse `.env` sederhana `KEY=VALUE` (komentar/baris kosong dilewati,
     * kutip tunggal/ganda di sekitar nilai dibuang).
     *
     * @return array<string,string>
     */
    private static function parseDotenv(string $raw): array
    {
        $values = [];
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $m) !== 1) {
                continue;
            }
            $value = trim($m[2]);
            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }
            $values[$m[1]] = $value;
        }

        return $values;
    }

    private function isSecretDotenvKey(string $key): bool
    {
        if (in_array($key, self::DOTENV_ALLOWLIST, true)) {
            return true;
        }
        foreach (self::DOTENV_ALLOWED_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function encodeDotenvValue(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_.,:\/@%+-]*$/', $value) === 1) {
            return $value;
        }

        return '"' . addcslashes($value, "\\\"\n\r") . '"';
    }

    private static function dirHasEntries(string $dir): bool
    {
        $entries = @scandir($dir);
        if ($entries === false) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $manifest
     * @return array<int,string>
     */
    private static function manifestWarnings(array $manifest): array
    {
        $warnings = [];
        foreach ((array) ($manifest['warnings'] ?? []) as $warning) {
            if (is_string($warning) && $warning !== '') {
                $warnings[] = 'bundle: ' . $warning;
            }
        }

        return $warnings;
    }

    /**
     * @param mixed $raw
     * @return array{start:int,end:int}
     */
    private static function normalizePortRange(mixed $raw): array
    {
        $start = is_array($raw) ? (int) ($raw['start'] ?? 0) : 0;
        $end = is_array($raw) ? (int) ($raw['end'] ?? 0) : 0;
        if ($start <= 0 || $end <= $start || $end > 65535) {
            return ['start' => 30000, 'end' => 30999];
        }

        return ['start' => $start, 'end' => $end];
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $entries = @scandir($path);
        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                self::removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }

    private static function elapsed(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }

    private static function cleanMessage(Throwable $e): string
    {
        $message = str_replace("\0", '', trim($e->getMessage()));

        return $message !== '' ? $message : get_class($e);
    }

    private static function optionString(array $options, string $key, string $default): string
    {
        if (array_key_exists($key, $options) && is_string($options[$key])) {
            $value = trim($options[$key]);

            return $value !== '' ? $value : $default;
        }

        return $default;
    }
}
