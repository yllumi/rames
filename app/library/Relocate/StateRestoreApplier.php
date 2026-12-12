<?php
declare(strict_types=1);

namespace app\library\Relocate;

use InvalidArgumentException;
use RuntimeException;

/**
 * Penerap rencana restore: salin berkas + symlink dengan kebijakan kolisi
 * (berkas rahasia per server tidak ditimpa tanpa `--force`), tulis berkas
 * atomik, dan merge `.env` rahasia.
 *
 * Tidak pernah menimpa symlink dengan berkas biasa (dan sebaliknya); semua
 * penulisan lewat berkas temp + `rename()`; mode rahasia 0600.
 */
final class StateRestoreApplier
{
    /**
     * Path bundle yang berisi rahasia per server — tidak pernah ditimpa tanpa
     * `--force` (passphrase repo volume, env app, deploy key).
     */
    private const PROTECTED_PREFIXES = ['data/env/', 'data/keys/', 'data/restic/password'];

    private string $basePath;

    private string $dotenvPath;

    public function __construct(string $basePath, string $dotenvPath)
    {
        $this->basePath = $basePath;
        $this->dotenvPath = $dotenvPath;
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
    public function applyPlan(string $root, array $entries, bool $force): array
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

    private function isProtectedBundlePath(string $relative): bool
    {
        foreach (self::PROTECTED_PREFIXES as $prefix) {
            if ($relative === $prefix || str_starts_with($relative, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function sameContent(string $a, string $b): bool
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

        return StateRestoreFiles::sourceMode($source);
    }

    /**
     * Tulis isi berkas ke tujuan (menolak menimpa symlink).
     */
    public function copyFile(string $source, string $destination, int $mode): void
    {
        if (is_link($destination)) {
            throw new InvalidArgumentException(
                'Tujuan ' . $destination . ' adalah symlink — restore tidak menimpa symlink dengan berkas biasa.'
            );
        }
        StateRestoreFiles::ensureDir(dirname($destination), StateRestoreFiles::dirModeFor(dirname($source)));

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

        StateRestoreFiles::ensureDir(dirname($destination), 0750);
        if (!@symlink($target, $destination)) {
            throw new RuntimeException('Gagal membuat symlink: ' . $destination . ' → ' . $target . '.');
        }
    }

    /**
     * @return array{mode:string,added:array<int,string>,review_file:?string}
     */
    public function applyDotenv(string $root, string $dotenv): array
    {
        $bundleEnv = $root . '/etc/dashboard.env';
        if ($dotenv === 'none' || !is_file($bundleEnv)) {
            return ['mode' => $dotenv, 'added' => [], 'review_file' => null];
        }

        $existingContent = is_file($this->dotenvPath) ? (string) @file_get_contents($this->dotenvPath) : '';
        $existingKeys = StateRestoreFiles::readDotenvKeys($this->dotenvPath);
        $bundleValues = StateRestoreFiles::parseDotenv((string) file_get_contents($bundleEnv));

        $additions = [];
        foreach ($bundleValues as $key => $value) {
            if (!StateRestoreFiles::isSecretDotenvKey($key) || array_key_exists($key, $existingKeys)) {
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
                $merged .= $key . '=' . StateRestoreFiles::encodeDotenvValue($value) . "\n";
            }
            $this->writeFileAtomic($this->dotenvPath, $merged, 0600);
        }

        $review = $this->basePath . '/.env.restored';
        $this->writeFileAtomic($review, $merged, 0600);

        return ['mode' => 'merge', 'added' => array_keys($additions), 'review_file' => $review];
    }

    private function writeFileAtomic(string $path, string $content, int $mode): void
    {
        StateRestoreFiles::ensureDir(dirname($path), 0750);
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
}
