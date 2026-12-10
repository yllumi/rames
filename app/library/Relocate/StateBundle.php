<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Storage\SchemaMigrations;
use RuntimeException;

/**
 * Layout & manifest bundle state dashboard untuk relokasi (Fase 1).
 *
 * Bundle adalah direktori staging berisi:
 *
 *   db/rames.sqlite            snapshot konsisten basis data dashboard
 *   data/env/                  env terkelola per app (0600)
 *   data/keys/                 deploy key SSH
 *   data/parked/               konten halaman domain parkir
 *   data/branding/             berkas logo brand
 *   data/restic/password       passphrase restic volume (0600, bila ada)
 *   data/apps/                 salinan project app (opsional, `--with-apps`)
 *   etc/dashboard.env          `.env` dashboard (opsional)
 *   etc/letsencrypt/           sertifikat Let's Encrypt (opsional)
 *   manifest.json              manifest JSON TANPA rahasia
 *
 * Symlink relatif yang targetnya tetap di dalam root ikut sebagai entri
 * `{path, type:"symlink", target}` (layout certbot `live/` → `../../archive/…`);
 * symlink absolut/keluar root dilewati dan dicatat di `manifest.warnings[]`.
 *
 * Semua method statik murni (tanpa state instance) agar mudah diuji. Manifest
 * hanya memuat metadata yang tidak sensitif — token server, PEM, password hash,
 * nilai env, dan isi berkas rahasia **tidak pernah** dimasukkan.
 *
 * {@see self::RESTORE_ROOTS} adalah allowlist root yang boleh dipulihkan pada
 * fase restore; {@see self::assertSafeRelativePath()} menjaga path manifest
 * tidak keluar dari root bundle.
 */
final class StateBundle
{
    /** Versi format bundle/manifest yang ditulis & diterima. */
    public const BUNDLE_VERSION = 1;

    /** Nama berkas manifest di akar bundle. */
    public const MANIFEST_NAME = 'manifest.json';

    public const DIR_DB = 'db';

    public const DIR_DATA = 'data';

    public const DIR_ETC = 'etc';

    /** Root bundle yang boleh dipulihkan (allowlist fase restore). */
    public const RESTORE_ROOTS = [self::DIR_DB, self::DIR_DATA, self::DIR_ETC];

    /** Dokumen app/servers diambil hanya field ini (tanpa rahasia). */
    private const SERVER_FIELDS = ['id', 'kind', 'name', 'domain'];

    private const APP_FIELDS = ['id', 'name', 'server_id'];

    /** Kunci dokumen yang tidak boleh masuk manifest. */
    private const FORBIDDEN_KEYS = [
        'token',
        'tls_cert_pem',
        'tls_fingerprint',
        'tls_key',
        'base_url',
        'password',
        'password_hash',
        'secret',
        'env',
        'aws_access_key_id',
        'aws_secret_access_key',
    ];

    private const COUNT_FIELDS = ['apps', 'users', 'servers', 'parked'];

    /**
     * Bangun manifest JSON dari isi direktori staging.
     *
     * @param array<string,mixed> $ctx kunci: `root` (wajib), `includes`, `counts`
     *        (array atau null), `servers`, `apps`, `warnings`, `base_path`/`git_root`,
     *        `app_domain`, `created_at`
     * @return array<string,mixed>
     */
    public static function buildManifest(array $ctx): array
    {
        $root = self::stringValue($ctx['root'] ?? '');
        if ($root === '' || !is_dir($root)) {
            throw new RuntimeException('buildManifest butuh direktori staging yang sudah ada.');
        }

        $basePath = self::stringValue($ctx['base_path'] ?? (defined('BASE_PATH') ? (string) BASE_PATH : ''));
        $gitRoot = self::stringValue($ctx['git_root'] ?? $basePath);
        $git = self::gitInfo($gitRoot);

        $createdAt = self::stringValue($ctx['created_at'] ?? '');
        if ($createdAt === '') {
            $createdAt = date('c');
        }

        $appDomain = self::stringValue($ctx['app_domain'] ?? (string) config('deploy.app_domain', ''));
        $hostname = gethostname();

        $scan = self::scanFiles($root);
        $counts = array_key_exists('counts', $ctx) ? $ctx['counts'] : [];

        return [
            'bundle_version' => self::BUNDLE_VERSION,
            'created_at' => $createdAt,
            'hostname' => is_string($hostname) ? $hostname : '',
            'app_domain' => $appDomain,
            'git_ref' => $git['ref'],
            'git_commit' => $git['commit'],
            'schema_version' => SchemaMigrations::LATEST,
            'includes' => self::normalizeIncludes($ctx['includes'] ?? []),
            'counts' => self::normalizeCounts($counts),
            'servers' => self::mapDocuments($ctx['servers'] ?? [], self::SERVER_FIELDS),
            'apps' => self::mapDocuments($ctx['apps'] ?? [], self::APP_FIELDS),
            'warnings' => array_values(array_unique(array_merge(
                self::normalizeWarnings($ctx['warnings'] ?? []),
                $scan['warnings']
            ))),
            'files' => $scan['files'],
        ];
    }

    /**
     * Validasi manifest sebelum dipakai (mis. `inspect`/restore fase berikut).
     *
     * @param array<string,mixed> $manifest
     * @throws RuntimeException manifest rusak atau versi tidak didukung
     */
    public static function validateManifest(array $manifest): void
    {
        $version = $manifest['bundle_version'] ?? null;
        if (!is_int($version) || $version !== self::BUNDLE_VERSION) {
            throw new RuntimeException(
                'Versi bundle tidak didukung: ' . self::describe($version) . ' (didukung: ' . self::BUNDLE_VERSION . ').'
            );
        }

        $createdAt = $manifest['created_at'] ?? null;
        if (!is_string($createdAt) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $createdAt) !== 1) {
            throw new RuntimeException('Manifest rusak: `created_at` harus ISO-8601.');
        }

        foreach (['hostname', 'app_domain'] as $key) {
            if (!is_string($manifest[$key] ?? null)) {
                throw new RuntimeException("Manifest rusak: `{$key}` harus string.");
            }
        }
        foreach (['git_ref', 'git_commit'] as $key) {
            $value = $manifest[$key] ?? null;
            if ($value !== null && !is_string($value)) {
                throw new RuntimeException("Manifest rusak: `{$key}` harus string atau null.");
            }
        }

        $schema = $manifest['schema_version'] ?? null;
        if (!is_int($schema) || $schema < 1) {
            throw new RuntimeException('Manifest rusak: `schema_version` harus bilangan bulat positif.');
        }

        if (!is_array($manifest['includes'] ?? null)) {
            throw new RuntimeException('Manifest rusak: `includes` harus array.');
        }
        self::normalizeIncludes($manifest['includes']);

        if ($manifest['counts'] === null) {
            // DB tidak terbaca/tidak ada → counts tidak diketahui (plus warning).
        } elseif (!is_array($manifest['counts'])) {
            throw new RuntimeException('Manifest rusak: `counts` harus array atau null.');
        } else {
            $counts = $manifest['counts'];
            foreach (self::COUNT_FIELDS as $field) {
                if (!isset($counts[$field]) || !is_int($counts[$field]) || $counts[$field] < 0) {
                    throw new RuntimeException("Manifest rusak: `counts.{$field}` harus bilangan bulat >= 0.");
                }
            }
        }

        self::normalizeWarnings($manifest['warnings'] ?? []);

        foreach (['servers' => self::SERVER_FIELDS, 'apps' => self::APP_FIELDS] as $key => $fields) {
            if (!is_array($manifest[$key] ?? null)) {
                throw new RuntimeException("Manifest rusak: `{$key}` harus array.");
            }
            foreach ($manifest[$key] as $row) {
                if (!is_array($row)) {
                    throw new RuntimeException("Manifest rusak: entri `{$key}` harus objek.");
                }
                foreach (self::FORBIDDEN_KEYS as $forbidden) {
                    if (array_key_exists($forbidden, $row)) {
                        throw new RuntimeException("Manifest memuat rahasia terlarang: `{$key}.{$forbidden}`.");
                    }
                }
                foreach ($fields as $field) {
                    if (!is_string($row[$field] ?? null)) {
                        throw new RuntimeException("Manifest rusak: `{$key}.{$field}` harus string.");
                    }
                }
            }
        }

        if (!is_array($manifest['files'] ?? null)) {
            throw new RuntimeException('Manifest rusak: `files` harus array.');
        }
        foreach ($manifest['files'] as $file) {
            if (!is_array($file)) {
                throw new RuntimeException('Manifest rusak: entri `files` harus objek.');
            }
            if (!is_string($file['path'] ?? null)) {
                throw new RuntimeException('Manifest rusak: `files.path` harus string.');
            }
            $path = self::assertSafeRelativePath($file['path']);
            $type = $file['type'] ?? 'file';
            if ($type === 'symlink') {
                if (!is_string($file['target'] ?? null)) {
                    throw new RuntimeException('Manifest rusak: `files.target` symlink harus string.');
                }
                self::resolveSymlinkTarget($path, $file['target']);
                continue;
            }
            if ($type !== 'file') {
                throw new RuntimeException('Manifest rusak: `files.type` tidak dikenal: ' . self::describe($type) . '.');
            }
            if (!is_int($file['bytes'] ?? null) || $file['bytes'] < 0) {
                throw new RuntimeException('Manifest rusak: `files.bytes` harus bilangan bulat >= 0.');
            }
            if (!is_string($file['sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $file['sha256']) !== 1) {
                throw new RuntimeException('Manifest rusak: `files.sha256` harus 64 hex huruf kecil.');
            }
        }
    }

    /**
     * Pastikan path relatif aman dipakai di dalam bundle.
     *
     * Menolak path absolut (POSIX/Windows), `..`, backslash, NUL/karakter
     * kontrol, segmen kosong/`.`/`..`, dan `//`.
     *
     * @return string path apa adanya bila aman
     * @throws RuntimeException
     */
    public static function assertSafeRelativePath(string $path): string
    {
        $label = self::describe($path);
        if ($path === '') {
            throw new RuntimeException('Path bundle kosong tidak sah.');
        }
        if (str_contains($path, "\0") || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            throw new RuntimeException('Path bundle memuat karakter kontrol/NUL: ' . $label . '.');
        }
        if (str_contains($path, '\\')) {
            throw new RuntimeException('Path bundle memuat backslash: ' . $label . '.');
        }
        if (str_starts_with($path, '/') || preg_match('#^[A-Za-z]:#', $path) === 1) {
            throw new RuntimeException('Path bundle absolut tidak sah: ' . $label . '.');
        }
        if (str_contains($path, '//')) {
            throw new RuntimeException('Path bundle memuat segmen kosong: ' . $label . '.');
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException('Path bundle memuat traversal: ' . $label . '.');
            }
        }

        return $path;
    }

    /**
     * Gabungkan path relatif ke root dan tolak symlink di sepanjang komponen.
     *
     * Dipakai restore fase berikut: berkas bundle tidak boleh menunjuk keluar
     * root lewat symlink.
     *
     * @throws RuntimeException
     */
    public static function safeJoin(string $root, string $relative): string
    {
        $relative = self::assertSafeRelativePath($relative);
        $root = rtrim($root, '/');
        $current = $root;
        foreach (explode('/', $relative) as $segment) {
            $current .= '/' . $segment;
            if (is_link($current)) {
                throw new RuntimeException('Path bundle melewati symlink: ' . $relative . '.');
            }
        }

        $realRoot = realpath($root);
        $realTarget = realpath($current);
        if ($realRoot !== false && $realTarget !== false
            && $realTarget !== $realRoot
            && !str_starts_with($realTarget, rtrim($realRoot, '/') . '/')) {
            throw new RuntimeException('Path bundle keluar dari root: ' . $relative . '.');
        }

        return $current;
    }

    /**
     * Normalisasi target symlink relatif terhadap path link dan pastikan hasilnya
     * tetap di dalam **basis anchor yang diberikan pemanggil** (bukan root
     * filesystem). `$linkPath` adalah path link relatif terhadap anchor itu:
     *
     *  - `StateBackup::copyTree()` mengirim path relatif terhadap **subtree yang
     *    sedang disalin** (mis. `live/<dom>/fullchain.pem` di bawah
     *    `/etc/letsencrypt`) — lebih ketat dari bundle root, sehingga symlink
     *    tidak bisa keluar dari direktori sumber yang di-backup;
     *  - `StateBundle::scan()` mengirim path relatif terhadap **root bundle**
     *    (staging) saat memvalidasi ulang isi manifest.
     *
     * Target absolut (POSIX/Windows), backslash, NUL, atau traversal yang keluar
     * anchor ditolak. Nilai kembalian adalah path anchor-relative hasil resolusi
     * (mis. `archive/<dom>/cert1.pem`); target mentah di manifest tetap relatif
     * dari direktori link agar symlink dapat dibuat ulang identik.
     *
     * @throws RuntimeException target tidak aman / keluar dari anchor pemanggil
     */
    public static function resolveSymlinkTarget(string $linkPath, string $target): string
    {
        $linkPath = self::assertSafeRelativePath($linkPath);
        if ($target === '') {
            throw new RuntimeException('Target symlink kosong.');
        }
        if (str_contains($target, "\0") || preg_match('/[\x00-\x1f\x7f]/', $target) === 1) {
            throw new RuntimeException('Target symlink memuat karakter kontrol/NUL.');
        }
        if (str_contains($target, '\\')) {
            throw new RuntimeException('Target symlink memuat backslash.');
        }
        if (str_starts_with($target, '/') || preg_match('#^[A-Za-z]:#', $target) === 1) {
            throw new RuntimeException('Target symlink absolut tidak diizinkan.');
        }

        $segments = explode('/', trim($linkPath, '/'));
        array_pop($segments); // direktori link
        foreach (explode('/', $target) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    throw new RuntimeException('Target symlink keluar dari root bundle.');
                }
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        $resolved = implode('/', $segments);
        if ($resolved === '') {
            throw new RuntimeException('Target symlink menunjuk akar bundle.');
        }

        return $resolved;
    }

    /**
     * Apakah path relatif berada di root yang boleh dipulihkan (allowlist).
     *
     * Menerima path string maupun entri manifest (`{path, type, target}`) agar
     * entri symlink diperlakukan sama seperti berkas biasa.
     */
    public static function isAllowedRestorePath(string|array $entry): bool
    {
        $path = is_array($entry) ? (string) ($entry['path'] ?? '') : $entry;
        try {
            $path = self::assertSafeRelativePath($path);
        } catch (RuntimeException) {
            return false;
        }
        $root = explode('/', $path, 2)[0];

        return in_array($root, self::RESTORE_ROOTS, true);
    }

    /**
     * Hash SHA-256 sebuah berkas (huruf kecil).
     *
     * @throws RuntimeException berkas tidak ada / tidak terbaca
     */
    public static function sha256File(string $path): string
    {
        if (!is_file($path)) {
            throw new RuntimeException('Berkas tidak ditemukan untuk di-hash: ' . $path . '.');
        }
        $hash = @hash_file('sha256', $path);
        if ($hash === false || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            throw new RuntimeException('Gagal menghitung sha256: ' . $path . '.');
        }

        return $hash;
    }

    // ==================================================================
    // Helper statik
    // ==================================================================

    /**
     * Daftar berkas & symlink di dalam bundle (tanpa manifest.json),
     * diurutkan menurut path.
     *
     * @return array{files:array<int,array<string,mixed>>,warnings:array<int,string>}
     */
    private static function scanFiles(string $root): array
    {
        $files = [];
        $warnings = [];
        self::scan($root, '', $files, $warnings);
        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return ['files' => $files, 'warnings' => $warnings];
    }

    /**
     * @param array<int,array<string,mixed>> $files
     * @param array<int,string>              $warnings
     */
    private static function scan(string $root, string $relative, array &$files, array &$warnings): void
    {
        $entries = scandir($root);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $absolute = $root . '/' . $entry;
            $rel = $relative === '' ? $entry : $relative . '/' . $entry;
            if (is_link($absolute)) {
                $safeRel = self::assertSafeRelativePath($rel);
                $target = @readlink($absolute);
                if (!is_string($target) || $target === '') {
                    $warnings[] = 'symlink dilewati: ' . $safeRel . ' (target tidak terbaca)';
                    continue;
                }
                try {
                    // Staging sudah divettir saat copy; validasi ulang agar
                    // manifest tidak pernah memuat symlink keluar root.
                    self::resolveSymlinkTarget($safeRel, $target);
                } catch (RuntimeException $e) {
                    $warnings[] = 'symlink dilewati: ' . $safeRel . ' (' . $e->getMessage() . ')';
                    continue;
                }
                $files[] = ['path' => $safeRel, 'type' => 'symlink', 'target' => $target];
                continue;
            }
            if (is_dir($absolute)) {
                self::scan($absolute, $rel, $files, $warnings);
                continue;
            }
            if (!is_file($absolute) || $rel === self::MANIFEST_NAME) {
                continue;
            }
            $files[] = [
                'path' => self::assertSafeRelativePath($rel),
                'bytes' => (int) (filesize($absolute) ?: 0),
                'sha256' => self::sha256File($absolute),
            ];
        }
    }

    /**
     * @param array<int,string> $includes
     * @return array<int,string>
     */
    private static function normalizeIncludes(array $includes): array
    {
        $clean = [];
        foreach ($includes as $include) {
            if (!is_string($include) || $include === '') {
                throw new RuntimeException('Manifest rusak: entri `includes` harus string path relatif.');
            }
            $clean[] = self::assertSafeRelativePath($include);
        }
        $clean = array_values(array_unique($clean));
        sort($clean);

        return $clean;
    }

    /**
     * @param mixed $counts array field counts, atau null bila tidak diketahui
     * @return array{apps:int,users:int,servers:int,parked:int}|null
     */
    private static function normalizeCounts(mixed $counts): ?array
    {
        if ($counts === null) {
            return null;
        }
        if (!is_array($counts)) {
            throw new RuntimeException('Manifest rusak: `counts` harus array atau null.');
        }
        $normalized = [];
        foreach (self::COUNT_FIELDS as $field) {
            $normalized[$field] = max(0, (int) ($counts[$field] ?? 0));
        }

        return $normalized;
    }

    /**
     * @param mixed $warnings
     * @return array<int,string>
     */
    private static function normalizeWarnings(mixed $warnings): array
    {
        if ($warnings === null) {
            return [];
        }
        if (!is_array($warnings)) {
            throw new RuntimeException('Manifest rusak: `warnings` harus array.');
        }
        $clean = [];
        foreach ($warnings as $warning) {
            if (!is_string($warning) || $warning === '') {
                throw new RuntimeException('Manifest rusak: entri `warnings` harus string.');
            }
            $clean[] = str_replace("\0", '', $warning);
        }

        return array_values($clean);
    }

    /**
     * Ambil hanya field yang diizinkan dari dokumen store (tanpa rahasia).
     *
     * @param array<int|string,mixed> $documents
     * @param array<int,string>       $fields
     * @return array<int,array<string,string>>
     */
    private static function mapDocuments(array $documents, array $fields): array
    {
        $rows = [];
        foreach ($documents as $document) {
            if (!is_array($document)) {
                continue;
            }
            $row = [];
            $hasId = false;
            foreach ($fields as $field) {
                $value = $document[$field] ?? '';
                $row[$field] = is_scalar($value) ? (string) $value : '';
                if ($field === 'id' && $row[$field] !== '') {
                    $hasId = true;
                }
            }
            if ($hasId) {
                $rows[] = $row;
            }
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

        return $rows;
    }

    /**
     * Ref & commit dari `.git` (best-effort; tanpa proses git, tanpa gagal).
     *
     * @return array{ref:?string,commit:?string}
     */
    private static function gitInfo(string $root): array
    {
        $gitDir = rtrim($root, '/') . '/.git';
        if (!is_dir($gitDir) || !is_file($gitDir . '/HEAD')) {
            return ['ref' => null, 'commit' => null];
        }
        $head = @file_get_contents($gitDir . '/HEAD');
        if (!is_string($head)) {
            return ['ref' => null, 'commit' => null];
        }
        $head = trim($head);
        if ($head === '') {
            return ['ref' => null, 'commit' => null];
        }

        if (!str_starts_with($head, 'ref:')) {
            return preg_match('/^[0-9a-f]{7,64}$/i', $head) === 1
                ? ['ref' => null, 'commit' => strtolower($head)]
                : ['ref' => null, 'commit' => null];
        }

        $ref = trim(substr($head, 4));
        if ($ref === '') {
            return ['ref' => null, 'commit' => null];
        }
        $name = str_starts_with($ref, 'refs/heads/') ? substr($ref, strlen('refs/heads/')) : $ref;

        $commit = null;
        $loose = @file_get_contents($gitDir . '/' . $ref);
        if (is_string($loose) && preg_match('/^[0-9a-f]{7,64}$/i', trim($loose)) === 1) {
            $commit = strtolower(trim($loose));
        } else {
            $packed = @file_get_contents($gitDir . '/packed-refs');
            if (is_string($packed)) {
                foreach (explode("\n", $packed) as $line) {
                    $parts = preg_split('/\s+/', trim($line)) ?: [];
                    if (count($parts) === 2 && $parts[1] === $ref && preg_match('/^[0-9a-f]{7,64}$/i', $parts[0]) === 1) {
                        $commit = strtolower($parts[0]);
                        break;
                    }
                }
            }
        }

        return ['ref' => $name, 'commit' => $commit];
    }

    private static function stringValue(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function describe(mixed $value): string
    {
        if (is_string($value)) {
            return '"' . $value . '"';
        }

        return json_encode($value, JSON_UNESCAPED_SLASHES) ?: gettype($value);
    }
}
