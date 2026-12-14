<?php
declare(strict_types=1);

namespace app\library\Backup;

use app\library\Relocate\MigrationResticConfig;
use RuntimeException;

/**
 * Konfigurasi **repo restic backup volume per server agent** — terpisah dari
 * repo migrasi (`MigrationResticConfig`, `RESTIC_MIGRATION_REPOSITORY`).
 *
 * Control plane mengirim konfigurasi lewat endpoint agent
 * `POST /system/restic-config` dengan `kind=volume`; agent menulis berkas
 * `secrets/agent-volume-restic.env` (0600) + berkas passphrase
 * `database/restic/password` (0600). Semua operasi backup/restore volume di
 * agent **membaca berkas ini lebih dulu** daripada env (`RESTIC_REPOSITORY`,
 * `RESTIC_PASSWORD_FILE`, `AWS_*`); env lama tetap menjadi fallback sehingga
 * instalasi yang belum memakai fitur ini tidak berubah.
 *
 * Kelas ini statis murni (tanpa state lintas-request) dan path dasar dapat
 * di-override saat uji lewat seam `RAMES_RESTIC_BASE_DIR` (pola
 * `MigrationResticConfig`).
 */
final class VolumeBackupResticConfig
{
    /** Path berkas relatif terhadap root repo agent. */
    public const FILE_RELATIVE = 'secrets/agent-volume-restic.env';

    /** Path passphrase relatif terhadap root repo agent. */
    public const PASSWORD_FILE_RELATIVE = 'database/restic/password';

    /** Kunci yang dikenal di berkas (urutan tulis). */
    public const KEYS = [
        'RESTIC_REPOSITORY',
        'RESTIC_PASSWORD_FILE',
        'AWS_ACCESS_KEY_ID',
        'AWS_SECRET_ACCESS_KEY',
        'AWS_DEFAULT_REGION',
    ];

    /**
     * Path berkas konfigurasi restic backup volume server ini.
     */
    public static function filePath(?string $baseDir = null): string
    {
        return self::baseDir($baseDir) . '/' . self::FILE_RELATIVE;
    }

    /**
     * Path passphrase default server ini.
     */
    public static function passwordFilePath(?string $baseDir = null): string
    {
        return self::baseDir($baseDir) . '/' . self::PASSWORD_FILE_RELATIVE;
    }

    /**
     * Baca konfigurasi tersimpan (`[]`-shape kosong bila berkas belum ada/rusak).
     *
     * @return array{repository:string,password_file:string,access_key_id:string,secret_access_key:string,region:string}
     */
    public static function load(?string $baseDir = null): array
    {
        $config = self::empty();

        $path = self::filePath($baseDir);
        if (!is_file($path) || !is_readable($path)) {
            return $config;
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return $config;
        }

        $values = self::parse($raw);
        $config['repository'] = $values['RESTIC_REPOSITORY'] ?? '';
        $config['password_file'] = $values['RESTIC_PASSWORD_FILE'] ?? '';
        $config['access_key_id'] = $values['AWS_ACCESS_KEY_ID'] ?? '';
        $config['secret_access_key'] = $values['AWS_SECRET_ACCESS_KEY'] ?? '';
        $config['region'] = $values['AWS_DEFAULT_REGION'] ?? '';

        return $config;
    }

    /**
     * Nilai efektif: berkas volume menang atas env/config; env/config menjadi
     * fallback. Kredensial S3 dari berkas hanya dipakai bila pasangan
     * access+secret lengkap (pasangan setengah jadi jatuh ke config server agar
     * tidak membentuk kredensial rusak).
     *
     * @return array{repository:string,password_file:string,credentials:array<string,string>}
     */
    public static function effective(?string $baseDir = null): array
    {
        $file = self::load($baseDir);

        $repository = $file['repository'] !== ''
            ? $file['repository']
            : self::configString('deploy.restic_repository');
        $passwordFile = $file['password_file'] !== ''
            ? $file['password_file']
            : self::configString('deploy.restic_password_file');

        if ($file['access_key_id'] !== '' && $file['secret_access_key'] !== '') {
            $credentials = array_filter([
                'AWS_ACCESS_KEY_ID' => $file['access_key_id'],
                'AWS_SECRET_ACCESS_KEY' => $file['secret_access_key'],
                'AWS_DEFAULT_REGION' => $file['region'],
            ], static fn (string $value): bool => $value !== '');
        } else {
            $credentials = CredentialEnvFile::credentialsFromConfig();
        }

        return [
            'repository' => $repository,
            'password_file' => $passwordFile,
            'credentials' => $credentials,
        ];
    }

    /**
     * Normalisasi + validasi satu set nilai (delegasi ke satu implementasi
     * bersama `MigrationResticConfig`; kunci input sama).
     *
     * @param array<string,mixed> $input
     * @return array{repository:string,password_file:string,access_key_id:string,secret_access_key:string,region:string,passphrase:string}
     * @throws RuntimeException nilai tidak sah (pesan siap tampil, tanpa nilai rahasia)
     */
    public static function normalize(array $input): array
    {
        return MigrationResticConfig::normalize($input);
    }

    /**
     * Nilai publik tanpa secret (delegasi ke `MigrationResticConfig::publicView`).
     *
     * @param array<string,mixed>|null $stored
     * @return array<string,mixed>
     */
    public static function publicView(?array $stored): array
    {
        return MigrationResticConfig::publicView($stored);
    }

    /**
     * Isi berkas env volume. **Rahasia — jangan pernah dicetak.**
     *
     * @param array{repository?:mixed,access_key_id?:mixed,secret_access_key?:mixed,region?:mixed} $config
     */
    public static function renderEnv(array $config, string $passwordFile): string
    {
        $lines = [
            'RESTIC_REPOSITORY=' . self::value($config['repository'] ?? ''),
            'RESTIC_PASSWORD_FILE=' . self::value($passwordFile),
        ];
        if (self::value($config['access_key_id'] ?? '') !== '') {
            $lines[] = 'AWS_ACCESS_KEY_ID=' . self::value($config['access_key_id'] ?? '');
        }
        if (self::value($config['secret_access_key'] ?? '') !== '') {
            $lines[] = 'AWS_SECRET_ACCESS_KEY=' . self::value($config['secret_access_key'] ?? '');
        }
        if (self::value($config['region'] ?? '') !== '') {
            $lines[] = 'AWS_DEFAULT_REGION=' . self::value($config['region'] ?? '');
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Tulis berkas 0600 secara atomik (delegasi ke penulis bersama).
     *
     * @throws RuntimeException gagal menulis
     */
    public static function writeFile(string $path, string $content): void
    {
        MigrationResticConfig::writeFile($path, $content);
    }

    /**
     * Sidik jari pendek satu arah (delegasi).
     */
    public static function fingerprint(string $secret): string
    {
        return MigrationResticConfig::fingerprint($secret);
    }

    /**
     * @return array{repository:string,password_file:string,access_key_id:string,secret_access_key:string,region:string}
     */
    private static function empty(): array
    {
        return [
            'repository' => '',
            'password_file' => '',
            'access_key_id' => '',
            'secret_access_key' => '',
            'region' => '',
        ];
    }

    private static function configString(string $key): string
    {
        if (!function_exists('config')) {
            return '';
        }
        $value = config($key, '');

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * Parser `KEY=value` sederhana (tanpa kutip/escape).
     *
     * @return array<string,string>
     */
    private static function parse(string $raw): array
    {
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
            if (!in_array($key, self::KEYS, true)) {
                continue;
            }
            $out[$key] = trim(substr($line, $pos + 1));
        }

        return $out;
    }

    /**
     * Nilai untuk berkas env (dijamin satu baris tanpa karakter kontrol).
     */
    private static function value(mixed $value): string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return (string) preg_replace('/[\x00-\x1F\x7F]/', '', $text);
    }

    /**
     * Root agent tempat `secrets/` & `database/` hidup.
     *
     * `RAMES_RESTIC_BASE_DIR` adalah seam uji (pola `MigrationResticConfig`):
     * produksi selalu memakai `base_path()`.
     */
    private static function baseDir(?string $baseDir = null): string
    {
        $base = trim((string) $baseDir);
        if ($base === '') {
            $seam = getenv('RAMES_RESTIC_BASE_DIR');
            $base = is_string($seam) ? trim($seam) : '';
        }
        if ($base === '') {
            $base = function_exists('base_path') ? base_path() : '';
        }

        return rtrim($base, '/');
    }
}
