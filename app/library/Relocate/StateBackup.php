<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Storage\JsonStore;
use app\library\Storage\SchemaMigrations;
use app\library\Storage\SqliteDatabase;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Orkestrasi satu run backup state dashboard ke repo restic terpisah
 * (relokasi, Fase 1).
 *
 * Alur: lock `flock` non-blocking → staging 0700 → salin state (snapshot SQLite
 * via `VACUUM INTO`, env/keys/parked/branding/`.env`/Let's Encrypt/opsional
 * `apps/`) → `manifest.json` tanpa rahasia → `restic backup` → retensi →
 * `status.json`. Staging selalu dihapus di `finally`; kegagalan tidak pernah
 * menyentuh data runtime nyata (test memakai path temp).
 *
 * Skip (bukan error): lock busy (`busy`), fitur mati (`disabled`), dan repo
 * belum dikonfigurasi (`not_configured`). `--dry-run` hanya memvalidasi &
 * menghitung manifest — tanpa restic, tanpa status.
 */
final class StateBackup
{
    public const LOCK_FILE = 'run.lock';

    public const STATUS_FILE = 'status.json';

    public const STAGING_DIR = 'staging';

    private const RUN_HISTORY = 20;

    /** Segmen path yang tidak pernah ikut bundle (state turunan/berat). */
    private const EXCLUDED_SEGMENTS = ['.git', 'runtime', 'nginx-status', 'vendor'];

    private const SQLITE_SUFFIX_PATTERN = '/\.sqlite(-wal|-shm)?$/';

    private StateRestic $restic;

    private string $stateDir;

    private string $basePath;

    private string $databasePath;

    private string $sqliteFile;

    private string $brandingDir;

    private string $appsPath;

    private string $letsencryptPath;

    private bool $enabled;

    private bool $includeDotenv;

    private bool $includeLetsencrypt;

    private bool $includeApps;

    private int $keepDaily;

    private int $keepWeekly;

    private int $keepMonthly;

    /**
     * @param array<string,mixed> $options override path/flag (uji): `state_dir`,
     *        `base_path`, `database_path`, `sqlite_file`, `branding_dir`,
     *        `apps_path`, `letsencrypt_path`, `enabled`, `include_dotenv`,
     *        `include_letsencrypt`, `include_apps`, `keep_daily`, `keep_weekly`,
     *        `keep_monthly`
     */
    public function __construct(StateRestic $restic, array $options = [])
    {
        $this->restic = $restic;

        $this->basePath = rtrim(self::optionString($options, 'base_path', (string) base_path()), '/');
        $this->stateDir = rtrim(
            self::optionString($options, 'state_dir', (string) config('deploy.state_backup_dir', $this->basePath . '/runtime/state-backup')),
            '/'
        );
        $this->databasePath = rtrim(
            self::optionString($options, 'database_path', (string) config('deploy.database_path', $this->basePath . '/database')),
            '/'
        );
        $this->sqliteFile = self::optionString($options, 'sqlite_file', (string) config('deploy.sqlite_file', ''));
        $this->brandingDir = rtrim(
            self::optionString(
                $options,
                'branding_dir',
                (string) config('deploy.branding_dir', $this->sqliteFile !== '' ? dirname($this->sqliteFile) . '/branding' : '')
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
        $this->enabled = self::optionBool($options, 'enabled', (bool) config('deploy.state_backup_enabled', true));
        $this->includeDotenv = self::optionBool(
            $options,
            'include_dotenv',
            (bool) config('deploy.state_backup_include_dotenv', true)
        );
        $this->includeLetsencrypt = self::optionBool(
            $options,
            'include_letsencrypt',
            (bool) config('deploy.state_backup_include_letsencrypt', true)
        );
        $this->includeApps = self::optionBool($options, 'include_apps', (bool) config('deploy.state_backup_include_apps', false));
        $this->keepDaily = max(0, self::optionInt($options, 'keep_daily', (int) config('deploy.state_backup_keep_daily', 7)));
        $this->keepWeekly = max(0, self::optionInt($options, 'keep_weekly', (int) config('deploy.state_backup_keep_weekly', 4)));
        $this->keepMonthly = max(0, self::optionInt($options, 'keep_monthly', (int) config('deploy.state_backup_keep_monthly', 3)));
    }

    public static function fromConfig(?StateRestic $restic = null): self
    {
        return new self($restic ?? StateRestic::fromConfig());
    }

    public function stateDir(): string
    {
        return $this->stateDir;
    }

    public function lockPath(): string
    {
        return $this->stateDir . '/' . self::LOCK_FILE;
    }

    public function statusFile(): string
    {
        return $this->stateDir . '/' . self::STATUS_FILE;
    }

    /**
     * Status run terakhir (kosong bila belum pernah).
     *
     * @return array<string,mixed>
     */
    public function status(): array
    {
        return (new JsonStore($this->statusFile()))->read();
    }

    /**
     * Jalankan satu siklus backup.
     *
     * @param array{with_apps?:bool,no_dotenv?:bool,no_letsencrypt?:bool,dry_run?:bool} $flags
     * @return array{skipped:bool,reason:?string,snapshot:?string,bytes:int,duration_ms:int,error:?string,files:int,retention_error?:?string,manifest?:array<string,mixed>}
     * @throws InvalidArgumentException retensi tidak valid (semua `STATE_BACKUP_KEEP_*` = 0)
     * @throws RuntimeException kegagalan nyata (lock tidak bisa dibuat, salin gagal, restic gagal)
     */
    public function run(array $flags = []): array
    {
        $startedAt = microtime(true);
        $dryRun = !empty($flags['dry_run']);

        // Fail-fast sebelum efek samping apa pun (termasuk dry-run).
        $this->assertRetentionConfigured();

        if (!$dryRun && !$this->enabled) {
            return $this->skip('disabled', $startedAt);
        }
        if (!$dryRun && !$this->restic->configured()) {
            return $this->skip('not_configured', $startedAt);
        }
        if (!$dryRun) {
            // Fail-fast sebelum lock/staging: konfigurasi setengah jadi = error.
            $this->restic->assertConfigured();
        }

        $withApps = !empty($flags['with_apps']) || $this->includeApps;
        $includeDotenv = empty($flags['no_dotenv']) && $this->includeDotenv;
        $includeLetsencrypt = empty($flags['no_letsencrypt']) && $this->includeLetsencrypt;

        // Dry-run sepenuhnya read-only: tanpa stateDir, tanpa lock, staging di /tmp.
        if ($dryRun) {
            return $this->doRun($startedAt, true, $withApps, $includeDotenv, $includeLetsencrypt);
        }

        $this->ensureDir($this->stateDir);
        $lock = $this->acquireLock();
        if ($lock === null) {
            return $this->skip('busy', $startedAt);
        }

        try {
            return $this->doRun($startedAt, false, $withApps, $includeDotenv, $includeLetsencrypt);
        } finally {
            $this->releaseLock($lock);
        }
    }

    /**
     * @return array{skipped:bool,reason:string,snapshot:?string,bytes:int,duration_ms:int,error:?string,files:int,retention_error?:?string,manifest?:array<string,mixed>}
     */
    private function doRun(
        float $startedAt,
        bool $dryRun,
        bool $withApps,
        bool $includeDotenv,
        bool $includeLetsencrypt
    ): array {
        $staging = $dryRun
            ? $this->createStaging(sys_get_temp_dir(), 'rames-state-')
            : $this->createStaging();
        try {
            $staged = $this->stage($staging, $withApps, $includeDotenv, $includeLetsencrypt);
            $metadata = $this->readStateMetadata();
            $manifest = StateBundle::buildManifest([
                'root' => $staging,
                'base_path' => $this->basePath,
                'includes' => $staged['includes'],
                'counts' => $metadata['counts'],
                'servers' => $metadata['servers'],
                'apps' => $metadata['apps'],
                'warnings' => array_merge($staged['warnings'], $metadata['warnings']),
            ]);
            $this->writeManifest($staging, $manifest);

            $bytes = self::totalBytes($manifest['files']);
            $files = count($manifest['files']);

            if ($dryRun) {
                return [
                    'skipped' => false,
                    'reason' => 'dry_run',
                    'snapshot' => null,
                    'bytes' => $bytes,
                    'duration_ms' => self::elapsed($startedAt),
                    'error' => null,
                    'files' => $files,
                    'manifest' => $manifest,
                ];
            }

            $snapshot = $this->restic->backup($staging, $this->backupTags());
            $retentionError = null;
            try {
                $this->restic->applyRetention($this->keepDaily, $this->keepWeekly, $this->keepMonthly);
            } catch (Throwable $e) {
                // Snapshot sudah sah — kegagalan retensi tidak boleh membuangnya.
                $retentionError = self::cleanMessage($e);
            }

            $summary = [
                'skipped' => false,
                'reason' => 'backup',
                'snapshot' => $snapshot,
                'bytes' => $bytes,
                'duration_ms' => self::elapsed($startedAt),
                'error' => null,
                'files' => $files,
                'retention_error' => $retentionError,
            ];
            $this->writeStatus($summary, $manifest);

            return $summary;
        } catch (Throwable $e) {
            if (!$dryRun) {
                $this->recordFailure($startedAt, self::cleanMessage($e));
            }
            throw $e;
        } finally {
            self::removeTree($staging);
        }
    }

    /**
     * Retensi `restic forget --prune` tanpa satu pun `--keep-*` akan menghapus
     * SELURUH snapshot state — tolak sebelum snapshot dibuat.
     */
    private function assertRetentionConfigured(): void
    {
        if ($this->keepDaily > 0 || $this->keepWeekly > 0 || $this->keepMonthly > 0) {
            return;
        }
        throw new InvalidArgumentException(
            'minimal satu STATE_BACKUP_KEEP_* harus > 0 (daily/weekly/monthly semuanya 0).'
        );
    }

    // ==================================================================
    // Staging & salin state
    // ==================================================================

    /**
     * @param string|null $parent direktori induk; null = `stateDir/staging`
     * @param string      $prefix prefiks nama (dry-run: `rames-state-` agar sisa
     *                            proses yang terbunuh mudah dikenali di /tmp)
     */
    private function createStaging(?string $parent = null, string $prefix = ''): string
    {
        if ($parent === null) {
            $parent = $this->stateDir . '/' . self::STAGING_DIR;
            $this->ensureDir($parent, 0700);
            @chmod($parent, 0700);
        }

        $dir = rtrim($parent, '/') . '/' . $prefix . date('YmdHis') . '-' . bin2hex(random_bytes(3));
        $this->ensureDir($dir, 0700);
        @chmod($dir, 0700);

        return $dir;
    }

    /**
     * Salin state yang ada ke staging dan kumpulkan warning non-rahasia.
     *
     * @return array{includes:array<int,string>,warnings:array<int,string>}
     */
    private function stage(string $staging, bool $withApps, bool $includeDotenv, bool $includeLetsencrypt): array
    {
        $includes = [];
        $warnings = [];

        if ($this->sqliteFile !== '' && is_file($this->sqliteFile)) {
            $dest = $staging . '/' . StateBundle::DIR_DB . '/rames.sqlite';
            $this->ensureDir(dirname($dest), 0750);
            (new SqliteDatabase($this->sqliteFile))->snapshot($dest);
            @chmod($dest, 0640);
            $includes[] = StateBundle::DIR_DB . '/rames.sqlite';
        }

        $directories = [
            StateBundle::DIR_DATA . '/env' => $this->databasePath . '/env',
            StateBundle::DIR_DATA . '/keys' => $this->databasePath . '/keys',
            StateBundle::DIR_DATA . '/parked' => $this->databasePath . '/parked',
            StateBundle::DIR_DATA . '/branding' => $this->brandingDir,
        ];
        foreach ($directories as $dest => $source) {
            if ($source === '' || !is_dir($source)) {
                continue;
            }
            $this->copyTree($source, $staging . '/' . $dest, $dest, $warnings);
            $includes[] = $dest;
        }

        $resticPassword = $this->databasePath . '/restic/password';
        if (is_file($resticPassword)) {
            $this->copyFile($resticPassword, $staging . '/' . StateBundle::DIR_DATA . '/restic/password', 0600);
            $includes[] = StateBundle::DIR_DATA . '/restic/password';
        }

        $dashboardEnv = $this->basePath . '/.env';
        if ($includeDotenv && is_file($dashboardEnv)) {
            $this->copyFile($dashboardEnv, $staging . '/' . StateBundle::DIR_ETC . '/dashboard.env', 0600);
            $includes[] = StateBundle::DIR_ETC . '/dashboard.env';
        }

        if ($includeLetsencrypt && $this->letsencryptPath !== '/' && is_dir($this->letsencryptPath)) {
            $dest = StateBundle::DIR_ETC . '/letsencrypt';
            $this->copyTree($this->letsencryptPath, $staging . '/' . $dest, $dest, $warnings);
            $includes[] = $dest;
        }

        if ($withApps && is_dir($this->appsPath)) {
            $dest = StateBundle::DIR_DATA . '/apps';
            $this->copyTree($this->appsPath, $staging . '/' . $dest, $dest, $warnings);
            $includes[] = $dest;
        }

        return ['includes' => $includes, 'warnings' => $warnings];
    }

    /**
     * Salin isi direktori secara rekursif. Symlink relatif yang targetnya tetap
     * di dalam root sumber dibuat ulang identik (layout certbot `live/` →
     * `../../archive/…`); symlink absolut/keluar root dilewati + warning.
     * Isi symlink TIDAK pernah diikuti (hindari loop/escape).
     *
     * @param array<int,string> $warnings
     */
    private function copyTree(
        string $source,
        string $dest,
        string $destRelative,
        array &$warnings,
        string $relative = ''
    ): void {
        $this->ensureDir($dest, 0750);
        $entries = scandir($source);
        if ($entries === false) {
            throw new RuntimeException('Tidak bisa membaca direktori state: ' . $source . '.');
        }
        sort($entries);

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $src = $source . '/' . $entry;
            $rel = $relative === '' ? $entry : $relative . '/' . $entry;
            $bundleRel = $destRelative . '/' . $rel;

            if (self::isExcluded($rel)) {
                continue;
            }
            if (is_link($src)) {
                $target = @readlink($src);
                if (!is_string($target) || $target === '') {
                    $warnings[] = 'symlink dilewati: ' . $bundleRel . ' (target tidak terbaca)';
                    continue;
                }
                try {
                    StateBundle::resolveSymlinkTarget($rel, $target);
                } catch (RuntimeException $e) {
                    $warnings[] = 'symlink dilewati: ' . $bundleRel . ' (' . $e->getMessage() . ')';
                    continue;
                }
                $linkPath = $dest . '/' . $entry;
                $this->ensureDir(dirname($linkPath), 0750);
                if (!@symlink($target, $linkPath)) {
                    $warnings[] = 'symlink dilewati: ' . $bundleRel . ' (gagal membuat symlink)';
                }
                continue;
            }
            if (is_dir($src)) {
                $this->copyTree($src, $dest . '/' . $entry, $destRelative, $warnings, $rel);
                continue;
            }
            if (is_file($src)) {
                $this->copyFile($src, $dest . '/' . $entry);
            }
        }
    }

    private function copyFile(string $source, string $dest, int $mode = 0): void
    {
        $this->ensureDir(dirname($dest), 0750);
        $mode = $mode > 0 ? $mode : self::sourceMode($source);

        $in = @fopen($source, 'rb');
        if ($in === false) {
            throw new RuntimeException('Tidak bisa membaca berkas state: ' . $source . '.');
        }
        $out = @fopen($dest, 'wb');
        if ($out === false) {
            @fclose($in);
            throw new RuntimeException('Tidak bisa menulis staging: ' . $dest . '.');
        }
        // Izin dibatasi SEBELUM isi ditulis (hindari jendela singkat terlalu longgar).
        @chmod($dest, $mode);

        try {
            if (stream_copy_to_stream($in, $out) === false) {
                throw new RuntimeException('Gagal menyalin berkas state: ' . $source . '.');
            }
        } finally {
            @fclose($in);
            @fclose($out);
        }
    }

    private static function sourceMode(string $source): int
    {
        $perms = @fileperms($source);
        $mode = $perms !== false ? ($perms & 0777) : 0640;
        if (($mode & 0007) !== 0) {
            return 0640; // jangan pernah mewarisi izin world-accessible
        }

        return $mode === 0 ? 0640 : $mode;
    }

    /**
     * Path relatif di dalam sumber tidak pernah membawa state turunan/berat.
     */
    private static function isExcluded(string $relative): bool
    {
        foreach (explode('/', $relative) as $segment) {
            if (in_array($segment, self::EXCLUDED_SEGMENTS, true)) {
                return true;
            }
        }

        return preg_match(self::SQLITE_SUFFIX_PATTERN, basename($relative)) === 1;
    }

    /**
     * Total byte berkas biasa (symlink tidak punya ukuran isi sendiri).
     *
     * @param array<int,array<string,mixed>> $files
     */
    private static function totalBytes(array $files): int
    {
        $total = 0;
        foreach ($files as $file) {
            if (($file['type'] ?? 'file') === 'file') {
                $total += (int) ($file['bytes'] ?? 0);
            }
        }

        return $total;
    }

    private function writeManifest(string $staging, array $manifest): void
    {
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('Gagal encode manifest: ' . json_last_error_msg());
        }
        $path = $staging . '/' . StateBundle::MANIFEST_NAME;
        if (@file_put_contents($path, $json . "\n") === false) {
            throw new RuntimeException('Gagal menulis manifest: ' . $path . '.');
        }
        @chmod($path, 0640);
    }

    // ==================================================================
    // Metadata (counts/apps/servers) dari SQLite, read-only
    // ==================================================================

    /**
     * Metadata read-only. Bila berkas SQLite tidak ada, DB **tidak** dibuka /
     * dimigrasi (tidak boleh membuat berkas): counts `null` + warning.
     *
     * @return array{counts:?array<string,int>,servers:array<int,array<string,mixed>>,apps:array<int,array<string,mixed>>,warnings:array<int,string>}
     */
    private function readStateMetadata(): array
    {
        $unknown = [
            'counts' => null,
            'servers' => [],
            'apps' => [],
            'warnings' => ['basis data dashboard tidak ditemukan; counts tidak tersedia'],
        ];
        if ($this->sqliteFile === '' || !is_file($this->sqliteFile)) {
            return $unknown;
        }

        try {
            $pdo = (new SqliteDatabase($this->sqliteFile))->pdo();
            $apps = self::documents($pdo, SchemaMigrations::tableName('apps', 'apps'));
            $servers = self::documents($pdo, SchemaMigrations::tableName('servers', 'servers'));

            return [
                'counts' => [
                    'apps' => count($apps),
                    'users' => self::rowCount($pdo, SchemaMigrations::tableName('auth', 'users')),
                    'servers' => count($servers),
                    'parked' => self::rowCount($pdo, SchemaMigrations::tableName('parked', 'domains')),
                ],
                'servers' => $servers,
                'apps' => $apps,
                'warnings' => [],
            ];
        } catch (Throwable) {
            // Metadata bersifat informatif; bundle tetap sah tanpa counts.
            return [
                'counts' => null,
                'servers' => [],
                'apps' => [],
                'warnings' => ['basis data dashboard tidak bisa dibaca; counts tidak tersedia'],
            ];
        }
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function documents(PDO $pdo, string $table): array
    {
        $rows = $pdo->query('SELECT "data" FROM "' . str_replace('"', '', $table) . '"')->fetchAll(PDO::FETCH_COLUMN);
        $documents = [];
        foreach ($rows as $row) {
            $decoded = is_string($row) ? json_decode($row, true) : null;
            if (is_array($decoded)) {
                $documents[] = $decoded;
            }
        }

        return $documents;
    }

    private static function rowCount(PDO $pdo, string $table): int
    {
        return (int) $pdo->query('SELECT COUNT(*) FROM "' . str_replace('"', '', $table) . '"')->fetchColumn();
    }

    // ==================================================================
    // Lock, status, util
    // ==================================================================

    /**
     * @return resource|null null = lock dipegang proses lain (busy)
     */
    private function acquireLock(): mixed
    {
        $path = $this->lockPath();
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            throw new RuntimeException('Tidak bisa membuka berkas lock: ' . $path . '.');
        }
        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            @fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * @param resource $handle
     */
    private function releaseLock(mixed $handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * @return array{skipped:bool,reason:string,snapshot:null,bytes:int,duration_ms:int,error:null,files:int,manifest?:array<string,mixed>}
     */
    private function skip(string $reason, float $startedAt): array
    {
        try {
            (new JsonStore($this->statusFile()))->update(static function (array &$data) use ($reason): void {
                $data['last_status'] = 'skipped';
                $data['last_skip_reason'] = $reason;
                $data['last_skipped_at'] = date('c');
                $data['last_error'] = null;
                $data['updated_at'] = date('c');
            });
        } catch (Throwable) {
            // Status adalah telemetri; skip tidak boleh berubah menjadi error.
        }

        return [
            'skipped' => true,
            'reason' => $reason,
            'snapshot' => null,
            'bytes' => 0,
            'duration_ms' => self::elapsed($startedAt),
            'error' => null,
            'files' => 0,
        ];
    }

    /**
     * @param array<string,mixed> $summary
     * @param array<string,mixed> $manifest
     */
    private function writeStatus(array $summary, array $manifest): void
    {
        $run = [
            'at' => date('c'),
            'status' => 'ok',
            'snapshot' => $summary['snapshot'],
            'bytes' => $summary['bytes'],
            'duration_ms' => $summary['duration_ms'],
            'files' => $summary['files'] ?? 0,
            'retention_error' => $summary['retention_error'] ?? null,
            'error' => null,
            'hostname' => (string) ($manifest['hostname'] ?? ''),
            'bundle_version' => (int) ($manifest['bundle_version'] ?? StateBundle::BUNDLE_VERSION),
        ];

        (new JsonStore($this->statusFile()))->update(static function (array &$data) use ($run): void {
            $runs = is_array($data['runs'] ?? null) ? $data['runs'] : [];
            $runs[] = $run;
            if (count($runs) > self::RUN_HISTORY) {
                $runs = array_slice($runs, -self::RUN_HISTORY);
            }

            $data['last_run_at'] = $run['at'];
            $data['last_status'] = $run['status'];
            $data['last_snapshot'] = $run['snapshot'];
            $data['last_bytes'] = $run['bytes'];
            $data['last_duration_ms'] = $run['duration_ms'];
            $data['last_files'] = $run['files'];
            $data['last_retention_error'] = $run['retention_error'];
            $data['last_error'] = null;
            $data['updated_at'] = date('c');
            $data['runs'] = array_values($runs);
        });
    }

    private function recordFailure(float $startedAt, string $error): void
    {
        try {
            (new JsonStore($this->statusFile()))->update(static function (array &$data) use ($error, $startedAt): void {
                $run = [
                    'at' => date('c'),
                    'status' => 'error',
                    'snapshot' => null,
                    'bytes' => 0,
                    'duration_ms' => self::elapsed($startedAt),
                    'files' => 0,
                    'error' => $error,
                ];
                $runs = is_array($data['runs'] ?? null) ? $data['runs'] : [];
                $runs[] = $run;
                if (count($runs) > self::RUN_HISTORY) {
                    $runs = array_slice($runs, -self::RUN_HISTORY);
                }

                $data['last_run_at'] = $run['at'];
                $data['last_status'] = 'error';
                $data['last_error'] = $error;
                $data['last_duration_ms'] = $run['duration_ms'];
                $data['updated_at'] = date('c');
                $data['runs'] = array_values($runs);
            });
        } catch (Throwable) {
            // error asli lebih penting daripada kegagalan menulis status
        }
    }

    /**
     * @return array<int,string>
     */
    private function backupTags(): array
    {
        $host = (string) (gethostname() ?: '');
        $host = preg_replace('/[^A-Za-z0-9._-]+/', '-', $host) ?? '';
        $host = trim($host, '-');

        return [
            'host:' . ($host !== '' ? $host : 'unknown'),
            'bundle:v' . StateBundle::BUNDLE_VERSION,
        ];
    }

    private function ensureDir(string $dir, int $mode = 0775): void
    {
        if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new RuntimeException('Tidak bisa membuat direktori: ' . $dir . '.');
        }
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);

            return;
        }
        $entries = scandir($path);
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

    private static function optionBool(array $options, string $key, bool $default): bool
    {
        return array_key_exists($key, $options) ? (bool) $options[$key] : $default;
    }

    private static function optionInt(array $options, string $key, int $default): int
    {
        return array_key_exists($key, $options) && is_numeric($options[$key]) ? (int) $options[$key] : $default;
    }
}
