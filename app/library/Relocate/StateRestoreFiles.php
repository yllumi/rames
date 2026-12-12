<?php
declare(strict_types=1);

namespace app\library\Relocate;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Utilitas statik murni restore state: validasi path/symlink, mode berkas,
 * parsing & encode `.env`, pembersihan pohon direktori, serta helper opsi/
 * pesan/waktu.
 *
 * Tanpa state: seluruh method menerima path sebagai argumen (mudah diuji dan
 * dipakai bersama oleh verifier, planner, applier, dan status).
 */
final class StateRestoreFiles
{
    /**
     * Jalankan path relatif terhadap root tujuan & tolak symlink di sepanjang
     * komponen. Komponen terakhir: berkas biasa tidak boleh menimpa symlink,
     * sedangkan symlink boleh menggantikan symlink lama (restore idempoten).
     */
    public static function assertPlainPath(string $root, string $relative, bool $finalLinkAllowed = false): string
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

    /**
     * `StateBundle::safeJoin` tidak bisa dipakai untuk path symlink (komponen
     * terakhirnya link) — root bagian dirname divalidasi terpisah.
     */
    public static function bundleLinkPath(string $root, string $relative): string
    {
        $dir = dirname($relative);
        $base = $dir === '.' ? rtrim($root, '/') : StateBundle::safeJoin($root, $dir);

        return $base . '/' . basename($relative);
    }

    public static function sourceMode(string $source): int
    {
        $perms = @fileperms($source);
        $mode = $perms !== false ? ($perms & 0777) : 0640;
        if (($mode & 0002) !== 0) {
            return 0640; // jangan pernah mewarisi izin world-writable
        }

        return $mode === 0 ? 0640 : $mode;
    }

    public static function dirModeFor(string $sourceDir): int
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

    /**
     * Nama kunci `.env` (tanpa nilai) — untuk deteksi "sudah ada".
     *
     * @return array<string,true>
     */
    public static function readDotenvKeys(string $file): array
    {
        $values = self::readDotenvValues($file);
        $keys = [];
        foreach (array_keys($values) as $key) {
            $keys[$key] = true;
        }

        return $keys;
    }

    /**
     * @return array<string,string>
     */
    public static function readDotenvValues(string $file): array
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
    public static function parseDotenv(string $raw): array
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

    public static function isSecretDotenvKey(string $key): bool
    {
        if (in_array($key, StateRestore::DOTENV_ALLOWLIST, true)) {
            return true;
        }
        foreach (StateRestore::DOTENV_ALLOWED_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public static function encodeDotenvValue(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_.,:\/@%+-]*$/', $value) === 1) {
            return $value;
        }

        return '"' . addcslashes($value, "\\\"\n\r") . '"';
    }

    public static function removeTree(string $path): void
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

    public static function dirHasEntries(string $dir): bool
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
    public static function manifestWarnings(array $manifest): array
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
    public static function normalizePortRange(mixed $raw): array
    {
        $start = is_array($raw) ? (int) ($raw['start'] ?? 0) : 0;
        $end = is_array($raw) ? (int) ($raw['end'] ?? 0) : 0;
        if ($start <= 0 || $end <= $start || $end > 65535) {
            return ['start' => 30000, 'end' => 30999];
        }

        return ['start' => $start, 'end' => $end];
    }

    public static function cleanMessage(Throwable $e): string
    {
        $message = str_replace("\0", '', trim($e->getMessage()));

        return $message !== '' ? $message : get_class($e);
    }

    public static function optionString(array $options, string $key, string $default): string
    {
        if (array_key_exists($key, $options) && is_string($options[$key])) {
            $value = trim($options[$key]);

            return $value !== '' ? $value : $default;
        }

        return $default;
    }

    public static function elapsed(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }

    public static function ensureDir(string $dir, int $mode = 0750): void
    {
        if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new RuntimeException('Tidak bisa membuat direktori: ' . $dir . '.');
        }
    }

    public static function assertWritable(string $dir, string $label): void
    {
        $probe = $dir;
        while (!is_dir($probe) && dirname($probe) !== $probe) {
            $probe = dirname($probe);
        }
        if (!is_dir($probe) || !is_writable($probe)) {
            throw new InvalidArgumentException($label . ' tidak writable: ' . $probe . '.');
        }
    }
}
