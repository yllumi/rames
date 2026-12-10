<?php
declare(strict_types=1);

namespace app\library\Relocate;

use InvalidArgumentException;

/**
 * Lock migrasi **per app** (`runtime/relocate/migrations/.lock.<appId>`).
 *
 * Dua `relocate migrate` bersamaan pada app yang sama bisa saling menimpa
 * (push/stop/deploy/rollback bercampur). Lock ini non-blocking (`flock`
 * `LOCK_EX|LOCK_NB`): lock yang sudah dipegang proses lain ⇒
 * {@see MigrationBusyException} — bukan exception generik dan bukan tunggu
 * diam-diam.
 *
 * Lock hanya menyentuh berkas milik app itu sendiri; lock app lain tidak pernah
 * dibuka/dihapus. Pemanggil **wajib** memanggil `release()` di blok `finally`.
 */
final class MigrationLock
{
    /** Bentuk id app yang aman menjadi satu segmen nama berkas. */
    private const APP_ID_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/';

    private readonly string $dir;

    /**
     * @param string|null $dir direktori rekaman migrasi; null = `runtime/relocate/migrations`
     * @throws InvalidArgumentException path tidak sah
     */
    public function __construct(?string $dir = null)
    {
        $dir = trim((string) $dir);
        $this->dir = rtrim($dir !== '' ? $dir : runtime_path('relocate/migrations'), '/');
        if ($this->dir === '' || $this->dir === '/') {
            throw new InvalidArgumentException('Direktori lock migrasi tidak sah.');
        }
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /**
     * @throws InvalidArgumentException id app tidak sah
     */
    public function lockPath(string $appId): string
    {
        $appId = trim($appId);
        if (preg_match(self::APP_ID_PATTERN, $appId) !== 1) {
            throw new InvalidArgumentException('Id app tidak valid untuk lock migrasi.');
        }

        return $this->dir . '/.lock.' . $appId;
    }

    /**
     * Ambil lock non-blocking.
     *
     * @return resource handle lock (argumen `release()`)
     * @throws InvalidArgumentException direktori/berkas lock tidak bisa disiapkan (masalah I/O/konfigurasi)
     * @throws MigrationBusyException lock sudah dipegang proses/proses lain
     */
    public function acquire(string $appId): mixed
    {
        $path = $this->lockPath($appId);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            // Kegagalan setup I/O = konfigurasi/lingkungan, BUKAN "app sibuk".
            // Dipetakan ke InvalidArgumentException agar CLI keluar 2 ("Konfigurasi
            // tidak valid"), bukan "Migrasi ditolak" (exit 1).
            throw new InvalidArgumentException('Tidak bisa menyiapkan direktori lock migrasi: ' . $dir . '.');
        }

        $handle = @fopen($path, 'c');
        if ($handle === false) {
            throw new InvalidArgumentException(
                'Tidak bisa membuka berkas lock migrasi app ini: ' . $path . ' (periksa izin tulis direktori).'
            );
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new MigrationBusyException(
                'Migrasi app "' . $appId . '" sedang berjalan di proses lain (lock ' . $path . '). '
                . 'Tunggu sampai selesai, lalu ulangi.'
            );
        }

        return $handle;
    }

    /**
     * Lepaskan lock. Aman dipanggil sekali; handle tidak valid diabaikan.
     *
     * @param resource $handle
     */
    public function release(mixed $handle): void
    {
        if (!is_resource($handle)) {
            return;
        }

        @flock($handle, LOCK_UN);
        @fclose($handle);
    }
}
