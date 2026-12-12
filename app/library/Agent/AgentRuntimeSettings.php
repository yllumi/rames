<?php
declare(strict_types=1);

namespace app\library\Agent;

use RuntimeException;

/**
 * Pengaturan runtime **agent** yang dikelola dashboard — berkas
 * `secrets/agent-settings.env` (mode 0600).
 *
 * Berbeda dari `secrets/agent.env` (dibaca `env_file` compose **saat container
 * dibuat**), berkas ini dibaca ulang setiap kali nilainya dipakai. Implementasi
 * pertama: `UPDATE_ALLOW_ROOT` untuk self-update agen — opt-in eksplisit agar
 * helper update boleh berjalan `--user 0:0` pada instalasi yang seluruhnya
 * dijalankan sebagai root (repo + `.git` sama-sama root). Tanpa berkas ini,
 * admin harus menyunting env + recreate container untuk mengubahnya.
 *
 * Statis murni, tanpa state lintas-request; `RAMES_AGENT_SETTINGS_BASE_DIR`
 * adalah **seam uji** (produksi selalu `base_path()`).
 */
final class AgentRuntimeSettings
{
    public const FILE_RELATIVE = 'secrets/agent-settings.env';

    public const KEY_UPDATE_ALLOW_ROOT = 'UPDATE_ALLOW_ROOT';

    /**
     * Path berkas pengaturan agent.
     */
    public static function filePath(?string $baseDir = null): string
    {
        return self::baseDir($baseDir) . '/' . self::FILE_RELATIVE;
    }

    /**
     * `UPDATE_ALLOW_ROOT` dari berkas; `null` = tidak diatur (pemanggil memakai
     * `config('deploy.update_allow_root')` sebagai fallback).
     */
    public static function updateAllowRoot(?string $baseDir = null): ?bool
    {
        $values = self::load($baseDir);
        if (!array_key_exists(self::KEY_UPDATE_ALLOW_ROOT, $values)) {
            return null;
        }

        return self::truthy($values[self::KEY_UPDATE_ALLOW_ROOT]);
    }

    /**
     * Tulis `UPDATE_ALLOW_ROOT` (kunci lain di berkas dipertahankan).
     *
     * @throws RuntimeException gagal menulis
     */
    public static function writeUpdateAllowRoot(bool $allow, ?string $baseDir = null): void
    {
        $values = self::load($baseDir);
        $values[self::KEY_UPDATE_ALLOW_ROOT] = $allow ? 'true' : 'false';

        $lines = [];
        foreach ($values as $key => $value) {
            $lines[] = $key . '=' . $value;
        }

        self::writeFile(self::filePath($baseDir), implode("\n", $lines) . "\n");
    }

    /**
     * @return array<string,string>
     */
    public static function load(?string $baseDir = null): array
    {
        $path = self::filePath($baseDir);
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $pos));
            if ($key !== self::KEY_UPDATE_ALLOW_ROOT) {
                continue;
            }
            $out[$key] = trim(substr($line, $pos + 1));
        }

        return $out;
    }

    /**
     * Tulis atomik 0600 (tmp → rename).
     *
     * @throws RuntimeException
     */
    private static function writeFile(string $path, string $content): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Direktori pengaturan agent tidak bisa dibuat: ' . $dir . '.');
        }

        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        $handle = @fopen($tmp, 'w');
        if ($handle === false) {
            throw new RuntimeException('Berkas pengaturan agent tidak bisa ditulis: ' . $path . '.');
        }

        try {
            @chmod($tmp, 0600);
            if (@fwrite($handle, $content) !== strlen($content)) {
                throw new RuntimeException('Berkas pengaturan agent tidak bisa ditulis penuh: ' . $path . '.');
            }
        } finally {
            @fclose($handle);
        }

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Berkas pengaturan agent tidak bisa dipasang: ' . $path . '.');
        }
        @chmod($path, 0600);
    }

    private static function truthy(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes', 'ya'], true);
    }

    private static function baseDir(?string $baseDir = null): string
    {
        $base = trim((string) $baseDir);
        if ($base === '') {
            $seam = getenv('RAMES_AGENT_SETTINGS_BASE_DIR');
            $base = is_string($seam) ? trim($seam) : '';
        }
        if ($base === '') {
            $base = function_exists('base_path') ? base_path() : '';
        }

        return rtrim($base, '/');
    }
}
