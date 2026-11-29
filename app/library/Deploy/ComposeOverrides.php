<?php
declare(strict_types=1);

namespace app\library\Deploy;

use RuntimeException;

/**
 * **Layout berkas override compose** yang ditulis dashboard (ports, nama
 * container, limits, env, entitlement build).
 *
 * Dua layout:
 *  - **managed** (perilaku lama, app clone/unggah compose): berkas override
 *    hidup langsung di direktori app (`apps/{name}/docker-compose.override*.yml`),
 *    `prefix()` = `''`;
 *  - **folder** (mode folder project): berkas override hidup di subdirektori
 *    `<folder>/.rames/`, `prefix()` = `.rames/`. Folder user tidak boleh ditimpa
 *    atau dikotori berkas baru di root-nya.
 *
 * Entri `compose_files` memakai {@see self::name()} (`.rames/...`) sehingga
 * seluruh pembaca lama (`$dir . '/' . $file`) tetap bekerja tanpa perubahan,
 * sedangkan perbandingan nama/basename tetap benar karena semua kelas
 * membandingkan `basename()`.
 *
 * Tanpa state lintas-request (immutable), aman untuk worker Webman persistent.
 */
final class ComposeOverrides
{
    /** Nama subdirektori override untuk app mode folder project. */
    public const DIR = '.rames';

    private function __construct(
        private readonly string $appDir,
        private readonly string $prefix,
    ) {
    }

    /**
     * Layout lama: override di direktori app itu sendiri.
     */
    public static function managed(string $appDir): self
    {
        return new self(self::normalizeDir($appDir), '');
    }

    /**
     * Layout app folder project: override di `<appDir>/.rames/`.
     */
    public static function forFolder(string $appDir): self
    {
        return new self(self::normalizeDir($appDir), self::DIR . '/');
    }

    /**
     * Layout yang sesuai dengan record app (`origin === folder` ⇒ folder).
     */
    public static function forApp(array $app, string $appDir): self
    {
        return AppDirectory::isFolder($app) ? self::forFolder($appDir) : self::managed($appDir);
    }

    /**
     * Sama seperti {@see self::forApp()} untuk data `pending_app` wizard.
     */
    public static function forPending(array $pending, string $appDir): self
    {
        return self::forApp($pending, $appDir);
    }

    public function appDir(): string
    {
        return $this->appDir;
    }

    /**
     * Prefix entri `compose_files`: `''` (managed) atau `.rames/` (folder).
     */
    public function prefix(): string
    {
        return $this->prefix;
    }

    /**
     * Direktori tujuan tulis/hapus override. Subdirektori `.rames/` dibuat
     * otomatis saat pertama kali diperlukan (gagal ⇒ RuntimeException, fail-fast
     * karena folder tanpa izin tulis tidak bisa menerima override).
     */
    public function outDir(): string
    {
        if ($this->prefix === '') {
            return $this->appDir;
        }

        $dir = $this->appDir . '/' . self::DIR;
        // Symlink ditolak: folder project milik user bisa berisi `.rames` →
        // direktori lain (mis. `/etc`) dan dashboard menulis sebagai root.
        // Ruang tulis Rames HANYA direktori nyata di dalam folder project.
        if (is_link($dir)) {
            throw new RuntimeException(
                'Direktori override ' . $dir . ' adalah symlink — ditolak. Hapus symlink itu agar Rames bisa menulis override.'
            );
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Gagal membuat direktori override ' . $dir . '.');
        }
        // Verifikasi hasil nyata: direktori override wajib tepat `<appDir>/.rames`
        // (tidak menembus symlink/point-mount di tengah path).
        $realApp = realpath($this->appDir);
        $realDir = realpath($dir);
        if ($realApp === false || $realDir !== $realApp . '/' . self::DIR) {
            throw new RuntimeException('Direktori override ' . $dir . ' tidak berada di folder project — ditolak.');
        }

        return $dir;
    }

    /**
     * Direktori override yang **sudah ada** dan aman dipakai untuk baca/hapus
     * ('' = belum ada atau tidak aman: symlink / keluar folder project).
     *
     * Berbeda dari {@see self::outDir()}: tidak pernah membuat direktori —
     * jalur hapus (`remove()`, `prune()`, cleanup delete app) tidak boleh
     * meninggalkan `.rames/` baru pada folder yang belum memilikinya.
     */
    public function existingOutDir(): string
    {
        if ($this->prefix === '') {
            return $this->appDir;
        }

        $dir = $this->appDir . '/' . self::DIR;
        if (is_link($dir) || !is_dir($dir)) {
            return '';
        }
        $realApp = realpath($this->appDir);
        $realDir = realpath($dir);
        if ($realApp === false || $realDir !== $realApp . '/' . self::DIR) {
            return '';
        }

        return $dir;
    }

    /**
     * Nama berkas untuk entri `compose_files` (berprefiks bila layout folder).
     */
    public function name(string $file): string
    {
        return $this->prefix . self::sanitize($file);
    }

    /**
     * @param array<int,string> $files
     * @return array<int,string>
     */
    public function names(array $files): array
    {
        $names = [];
        foreach ($files as $file) {
            $names[] = $this->name((string) $file);
        }

        return $names;
    }

    /**
     * Tulis satu berkas override (ikut membuat `outDir()`).
     */
    public function write(string $file, string $content): void
    {
        $file = self::sanitize($file);
        $path = $this->outDir() . '/' . $file;
        // Symlink berkas di dalam ruang override tidak boleh diikuti (bisa
        // menunjuk berkas di luar folder project). Buang link-nya lebih dulu,
        // lalu tulis berkas biasa.
        if (is_link($path)) {
            @unlink($path);
        }
        if (@file_put_contents($path, $content, LOCK_EX) === false) {
            throw new RuntimeException('Gagal menulis ' . $this->name($file) . '.');
        }
        // Berkas override folder memuat nilai env app (rahasia) dan hidup di
        // folder milik user — jangan bisa dibaca user lokal lain di host.
        if ($this->prefix !== '') {
            @chmod($path, 0600);
        }
    }

    /**
     * Hapus satu berkas override bila ada (idempoten). Subdirektori `.rames/`
     * ikut dibuang bila kosong agar folder user tidak menyisakan direktori yatim.
     */
    public function remove(string $file): void
    {
        $file = self::sanitize($file);
        // `existingOutDir()` menolak `.rames` yang symlink/tidak aman →
        // penghapusan tidak pernah menembus ke direktori lain.
        $outDir = $this->existingOutDir();
        if ($outDir !== '' && is_dir($outDir)) {
            $path = $outDir . '/' . $file;
            // `unlink()` tidak mengikuti symlink — link-nya sendiri yang dibuang
            // (aman: tidak menyentuh target di luar folder project).
            if (is_file($path) || is_link($path)) {
                @unlink($path);
            }
        }
        $this->prune();
    }

    /**
     * Buang subdirektori override bila kosong (hanya layout folder).
     */
    public function prune(): void
    {
        if ($this->prefix === '') {
            return;
        }
        $dir = $this->existingOutDir();
        if ($dir === '') {
            return;
        }
        $entries = @scandir($dir);
        if (is_array($entries) && array_values(array_diff($entries, ['.', '..'])) === []) {
            @rmdir($dir);
        }
    }

    /**
     * Apakah entri `compose_files` adalah berkas override **milik layout ini**
     * (boleh ditulis/dibersihkan Rames).
     *
     * Layout folder: hanya entri berprefiks `.rames/` — `docker-compose.override.yml`
     * milik user di root folder project BUKAN milik Rames walau namanya sama.
     * Layout managed: perilaku lama (basename berprefiks generated di direktori
     * app yang memang dikelola dashboard).
     */
    public function owns(string $file): bool
    {
        $file = str_replace('\\', '/', trim($file));
        if ($file === '') {
            return false;
        }
        if ($this->prefix !== '') {
            return str_starts_with($file, $this->prefix);
        }
        $pos = strrpos($file, '/');
        $base = $pos === false ? $file : substr($file, $pos + 1);

        return str_starts_with($base, ComposeSource::GENERATED_PREFIX);
    }

    private static function normalizeDir(string $appDir): string
    {
        return rtrim(str_replace('\\', '/', trim($appDir)), '/');
    }

    /**
     * Nama berkas override wajib nama polos (tanpa segmen path / traversal).
     */
    private static function sanitize(string $file): string
    {
        $file = trim($file);
        if ($file === '' || str_contains($file, '/') || str_contains($file, '\\') || str_contains($file, "\0") || $file === '.' || $file === '..') {
            throw new RuntimeException('Nama berkas override tidak valid: "' . $file . '".');
        }

        return $file;
    }
}
