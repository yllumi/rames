<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Storage\SchemaMigrations;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Preflight restore state: repo/snapshot restic, staging → manifest + sha256,
 * `integrity_check` DB bundle, worker dashboard mati, dan konflik state tujuan.
 *
 * Semua method **tanpa efek samping destruktif** — hanya membaca/memvalidasi
 * (kecuali `resolveSnapshot` yang memanggil `restic snapshots`). Instance =
 * satu run; path restic/worker/mode di-inject lewat konstruktor.
 */
final class StateRestoreBundleVerifier
{
    /**
     * Pola umum staging StateBackup relatif terhadap target restore:
     * `…/staging/<timestamp>-<hex>/manifest.json` (fallback; preferensi
     * kandidat turunan `state_backup_dir` lihat
     * {@see self::locateBundleRoot()}).
     */
    private const STAGING_BUNDLE_PATTERN = '#(^|/)staging/\d{14}(-[0-9a-f]{4,16})?/manifest\.json$#';

    private const MAX_BUNDLE_DEPTH = 12;

    private StateRestic $restic;

    private string $stateDir;

    private string $basePath;

    private string $workerPidFile;

    private string $mode;

    private string $sqliteFile;

    public function __construct(
        StateRestic $restic,
        string $stateDir,
        string $basePath,
        string $workerPidFile,
        string $mode,
        string $sqliteFile
    ) {
        $this->restic = $restic;
        $this->stateDir = $stateDir;
        $this->basePath = $basePath;
        $this->workerPidFile = $workerPidFile;
        $this->mode = $mode;
        $this->sqliteFile = $sqliteFile;
    }

    public function assertNotAgentMode(): void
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
    public function resolveSnapshot(string $ref): string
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
    public function locateBundleRoot(string $staging): string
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
    public function readManifest(string $root): array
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
    public function assertSchemaSupported(array $manifest): void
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
    public function verifyBundle(string $root, array $manifest): array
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
                $link = StateRestoreFiles::bundleLinkPath($root, $relative);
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
    public function assertDatabaseIntegrity(string $dbPath): void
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
                'PRAGMA integrity_check tidak bisa dijalankan — basis data bundle rusak: ' . StateRestoreFiles::cleanMessage($e),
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
    public function assertWorkerStopped(): void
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

    private function pidAlive(int $pid): bool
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
    public function targetDatabaseHasRows(string $file): bool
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
                'Basis data tujuan tidak bisa dibaca (' . $file . '): ' . StateRestoreFiles::cleanMessage($e) . '.',
                0,
                $e
            );
        }

        return false;
    }
}
