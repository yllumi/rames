<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Docker\ComposeParser;
use app\library\Storage\AppStore;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Allowlist **root folder project** + penelusuran (browse) dan inspeksi folder
 * yang siap dideploy in-place (mode "Folder project" di `/apps/create`).
 *
 * Keamanan adalah inti kelas ini:
 *  - path dari request hanya diterima bila `realpath()`-nya **sama dengan atau
 *    di bawah** salah satu root allowlist (env `LOCAL_PROJECTS_ROOTS` /
 *    `LOCAL_PROJECTS_ROOT`) — symlink yang menunjuk keluar root ditolak;
 *  - path relatif, mengandung `\0`/`..`, terlalu panjang, bukan direktori, atau
 *    tidak terbaca ditolak dengan pesan **generik** (tidak membocorkan isi
 *    filesystem);
 *  - browse hanya mengembalikan **nama direktori**, bukan isi berkas.
 *
 * Semua metode browse/inspect **read-only** (tanpa efek samping). Instance
 * (bukan statik) karena root dapat di-inject saat pengujian, pola sama dengan
 * `EnvManager`/`TemplateCatalog`.
 */
final class LocalProjectFolder
{
    /** Batas panjang path yang diterima dari request (byte). */
    public const MAX_PATH_LENGTH = 4096;

    /** Batas default jumlah entri per listing. */
    public const DEFAULT_MAX_ENTRIES = 300;

    private const OUTSIDE_MESSAGE = 'Folder tidak dapat diakses: di luar direktori proyek yang diizinkan.';
    private const INVALID_MESSAGE = 'Folder tidak dapat diakses.';

    /** @var array<int,string> */
    private array $roots;

    private int $maxEntries;

    /**
     * @param array<int,string>|null $roots      null = config `deploy.local_project_roots`
     * @param int|null               $maxEntries null = config `deploy.local_project_max_entries`
     */
    public function __construct(?array $roots = null, ?int $maxEntries = null)
    {
        $roots ??= (array) config('deploy.local_project_roots', []);
        $this->roots = self::normalizeRoots($roots);
        $this->maxEntries = max(1, $maxEntries ?? (int) config('deploy.local_project_max_entries', self::DEFAULT_MAX_ENTRIES));
    }

    /**
     * Root folder project yang **benar-benar ada** di host (realpath, urut env).
     *
     * @return array<int,string>
     */
    public function roots(): array
    {
        $result = [];
        foreach ($this->roots as $root) {
            $real = realpath($root);
            if ($real === false || !is_dir($real)) {
                continue;
            }
            $result[] = rtrim(str_replace('\\', '/', $real), '/');
        }

        return array_values(array_unique($result));
    }

    /**
     * Apakah mode folder project aktif (allowlist berisi minimal satu direktori).
     */
    public function enabled(): bool
    {
        return $this->roots() !== [];
    }

    /**
     * Daftar direktori (untuk modal browser di wizard create).
     *
     * `$path === ''` ⇒ daftar root allowlist. Selain itu `$path` harus berada di
     * dalam salah satu root.
     *
     * @return array{
     *     path:string,
     *     parent:?string,
     *     roots:array<int,string>,
     *     entries:array<int,array{name:string,path:string,has_compose:bool}>,
     *     truncated:bool
     * }
     * @throws RuntimeException path tidak sah / di luar allowlist / tidak terbaca
     */
    public function browse(string $path): array
    {
        $roots = $this->roots();
        if ($roots === []) {
            throw new RuntimeException('Mode folder project tidak aktif: belum ada root folder project yang diizinkan.');
        }

        $path = trim($path);
        if ($path === '') {
            $entries = [];
            foreach ($roots as $root) {
                $entries[] = [
                    'name' => basename($root),
                    'path' => $root,
                    'has_compose' => ComposeSource::detectMainFile($root) !== '',
                ];
            }

            return [
                'path' => '',
                'parent' => null,
                'roots' => $roots,
                'entries' => $entries,
                'truncated' => false,
            ];
        }

        $dir = $this->resolveWithinRoots($path);

        /** @var array<int,array{name:string,path:string,has_compose:bool}> $candidates */
        $candidates = [];
        foreach ($this->directoryNames($dir) as $name) {
            $child = $dir . '/' . $name;
            $real = realpath($child);
            if ($real === false || !is_dir($real)) {
                continue;
            }
            $real = rtrim(str_replace('\\', '/', $real), '/');
            // Symlink yang keluar allowlist tidak pernah ditampilkan.
            if (!$this->isWithinRoots($real, $roots)) {
                continue;
            }
            $candidates[] = [
                'name' => $name,
                'path' => $real,
                'has_compose' => ComposeSource::detectMainFile($real) !== '',
            ];
        }

        $truncated = count($candidates) > $this->maxEntries;
        $entries = $truncated ? array_slice($candidates, 0, $this->maxEntries) : $candidates;

        $parent = null;
        $parentDir = rtrim(str_replace('\\', '/', dirname($dir)), '/');
        if ($parentDir !== $dir && $parentDir !== '/' && $this->isWithinRoots($parentDir, $roots)) {
            $parent = $parentDir;
        }

        return [
            'path' => $dir,
            'parent' => $parent,
            'roots' => $roots,
            'entries' => $entries,
            'truncated' => $truncated,
        ];
    }

    /**
     * Inspeksi folder yang akan didaftarkan sebagai app folder — **read-only**,
     * tidak menulis apa pun ke folder user.
     *
     * @return array{
     *     path:string,
     *     compose_file:string,
     *     compose_files:array<int,string>,
     *     services:array<string,array>,
     *     has_build:bool,
     *     is_git:bool,
     *     suggested_name:string
     * }
     * @throws RuntimeException folder tidak sah, tidak bisa ditulis, atau tidak
     *                          punya file compose di root-nya
     */
    public function inspect(string $path): array
    {
        $dir = $this->resolveWithinRoots(trim($path));

        if (!is_writable($dir)) {
            throw new RuntimeException(
                'Folder "' . $dir . '" tidak dapat ditulis dashboard. Rames menulis berkas override compose ke '
                . 'subdirektori ' . ComposeOverrides::DIR . '/, jadi folder project wajib bisa ditulis.'
            );
        }

        $main = ComposeSource::detectMainFile($dir);
        if ($main === '') {
            throw new RuntimeException(
                'Folder "' . $dir . '" tidak berisi file compose di root-nya ('
                . implode('/', ComposeSource::MAIN_FILES)
                . '). Daftarkan root folder project — bukan subfolder aplikasi.'
            );
        }

        // Ruang tulis Rames = `<folder>/.rames/`. `.rames` yang berupa symlink
        // (bisa menunjuk `/etc`) atau bukan direktori ditolak di sini, bukan
        // setelah record app dibuat.
        $overrideDir = $dir . '/' . ComposeOverrides::DIR;
        if (is_link($overrideDir)) {
            throw new RuntimeException(
                'Folder "' . $dir . '" berisi ' . ComposeOverrides::DIR . '/ berupa symlink. Rames menulis override di '
                . 'subdirektori itu dan menolak menulis menembus symlink — hapus symlink tersebut lebih dulu.'
            );
        }
        if (file_exists($overrideDir) && !is_dir($overrideDir)) {
            throw new RuntimeException(
                'Folder "' . $dir . '" berisi ' . ComposeOverrides::DIR . ' yang bukan direktori. Rames menulis override '
                . 'di subdirektori itu — pindahkan/rename berkas tersebut lebih dulu.'
            );
        }

        $composeFiles = [$main];
        // Override milik user (nama sama dengan berkas reset dashboard) ikut
        // didaftarkan secara read-only agar semantik compose user dihormati.
        if (is_file($dir . '/' . ComposeSource::RESET_OVERRIDE_FILE)) {
            $composeFiles[] = ComposeSource::RESET_OVERRIDE_FILE;
        }

        $services = (new ComposeParser())->parse($dir . '/' . $main)['services'];

        // `has_build` dibaca dari YAML mentah: `ComposeParser` hanya
        // mengekstrak port, bukan kunci `build`.
        $declared = Yaml::parseFile($dir . '/' . $main, Yaml::PARSE_CUSTOM_TAGS);
        $hasBuild = false;
        foreach ((array) (is_array($declared) ? ($declared['services'] ?? []) : []) as $service) {
            if (is_array($service) && array_key_exists('build', $service)) {
                $hasBuild = true;
                break;
            }
        }

        return [
            'path' => $dir,
            'compose_file' => $main,
            'compose_files' => $composeFiles,
            'services' => $services,
            'has_build' => $hasBuild,
            'is_git' => is_dir($dir . '/.git'),
            'suggested_name' => self::suggestName($dir),
        ];
    }

    /**
     * Tolak pendaftaran folder yang sudah dipakai app lain (`origin === folder`).
     *
     * @param string      $path      folder project (absolut)
     * @param AppStore|null $store   seam uji / store yang sedang dipakai pemanggil
     * @param string      $excludeId id app yang tidak ikut diperiksa (mis. edit)
     * @throws RuntimeException folder sudah terdaftar
     */
    public function assertNotRegistered(string $path, ?AppStore $store = null, string $excludeId = ''): void
    {
        $target = $this->resolveWithinRoots(trim($path));
        $store ??= new AppStore();

        foreach ($store->all() as $app) {
            if (!is_array($app) || !AppDirectory::isFolder($app)) {
                continue;
            }
            if ($excludeId !== '' && (string) ($app['id'] ?? '') === $excludeId) {
                continue;
            }
            $registered = trim((string) ($app['compose_dir'] ?? ''));
            if ($registered === '') {
                continue;
            }
            $registeredReal = realpath($registered);
            $registeredDir = $registeredReal !== false
                ? rtrim(str_replace('\\', '/', $registeredReal), '/')
                : rtrim(str_replace('\\', '/', $registered), '/');
            if ($registeredDir !== '' && $registeredDir === $target) {
                throw new RuntimeException(
                    'Folder "' . $target . '" sudah terdaftar sebagai app "' . (string) ($app['name'] ?? '?')
                    . '". Satu folder hanya boleh dipakai satu app.'
                );
            }
        }
    }

    // ==================================================================
    // Internal
    // ==================================================================

    /**
     * Validasi path & containment terhadap allowlist; mengembalikan realpath
     * absolut tanpa trailing slash.
     *
     * @throws RuntimeException
     */
    private function resolveWithinRoots(string $path): string
    {
        $roots = $this->roots();
        if ($roots === []) {
            throw new RuntimeException('Mode folder project tidak aktif: belum ada root folder project yang diizinkan.');
        }
        if ($path === '' || strlen($path) > self::MAX_PATH_LENGTH || str_contains($path, "\0") || str_contains($path, '..') || !str_starts_with($path, '/')) {
            throw new RuntimeException(self::INVALID_MESSAGE);
        }

        $real = realpath($path);
        if ($real === false || !is_dir($real)) {
            throw new RuntimeException(self::INVALID_MESSAGE);
        }
        $real = rtrim(str_replace('\\', '/', $real), '/');
        if (!$this->isWithinRoots($real, $roots)) {
            throw new RuntimeException(self::OUTSIDE_MESSAGE);
        }
        if (!is_readable($real)) {
            throw new RuntimeException(self::INVALID_MESSAGE);
        }

        return $real;
    }

    /**
     * @param array<int,string> $roots
     */
    private function isWithinRoots(string $path, array $roots): bool
    {
        foreach ($roots as $root) {
            if ($path === $root || str_starts_with($path, $root . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Nama subdirektori (tanpa `.`/`..`, tanpa nama berawalan titik), terurut.
     *
     * @return array<int,string>
     */
    private function directoryNames(string $dir): array
    {
        $raw = @scandir($dir);
        if ($raw === false) {
            throw new RuntimeException('Folder tidak dapat dibaca.');
        }

        $names = [];
        foreach ($raw as $name) {
            $name = (string) $name;
            if ($name === '' || $name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            if (!is_dir($dir . '/' . $name)) {
                continue;
            }
            $names[] = $name;
        }
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /**
     * Slug nama app dari nama folder (`[^a-z0-9-]` → `-`, trim `-`, maks 63).
     */
    private static function suggestName(string $dir): string
    {
        $base = strtolower(basename($dir));
        $slug = trim((string) preg_replace('/[^a-z0-9-]+/', '-', $base), '-');

        return substr($slug, 0, 63);
    }

    /**
     * Normalisasi daftar root: absolut, tanpa trailing slash, bukan `/`, unik.
     *
     * @param array<int|string,mixed> $roots
     * @return array<int,string>
     */
    private static function normalizeRoots(array $roots): array
    {
        $result = [];
        foreach ($roots as $root) {
            if (!is_string($root) && !is_scalar($root)) {
                continue;
            }
            $root = rtrim(str_replace('\\', '/', trim((string) $root)), '/');
            if ($root === '' || $root === '/' || !str_starts_with($root, '/')) {
                continue;
            }
            $result[] = $root;
        }

        return array_values(array_unique($result));
    }
}
