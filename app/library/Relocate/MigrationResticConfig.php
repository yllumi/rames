<?php
declare(strict_types=1);

namespace app\library\Relocate;

use RuntimeException;

/**
 * Konfigurasi **repo restic migrasi per server** (relokasi fase 4a) — dapat
 * dikelola dari dashboard (control plane) tanpa menyunting `secrets/agent.env`
 * lalu me-recreate container agent.
 *
 * Control plane menyimpan nilai efektif di registry server (kunci rahasia
 * disimpan seperti token agent: **tidak pernah** dirender/dicatat), lalu
 * mengirimkannya ke agent lewat endpoint admin `/system/restic-config`. Agent
 * menulis berkas `secrets/agent-restic.env` (mode 0600) + berkas passphrase,
 * dan {@see MigrationRepo} **membaca berkas itu lebih dulu** daripada env
 * (`env_file` compose hanya dibaca saat container dibuat sehingga perubahan env
 * butuh recreate; berkas ini dibaca ulang setiap operasi restic).
 *
 * Bentuk berkas (nilai TIDAK pernah dicetak ke log/UI):
 *
 * ```
 * RESTIC_MIGRATION_REPOSITORY=s3:https://…/bucket/rames-migration
 * RESTIC_MIGRATION_PASSWORD_FILE=/opt/rames-agent/database/restic/migration-password
 * AWS_ACCESS_KEY_ID=…
 * AWS_SECRET_ACCESS_KEY=…
 * AWS_DEFAULT_REGION=…
 * ```
 *
 * Kelas ini statis murni (tanpa state lintas-request) dan path dasar dapat
 * di-override saat uji (larangan #15: jangan menyentuh data runtime nyata).
 */
final class MigrationResticConfig
{
    /** Path berkas relatif terhadap root repo agent. */
    public const FILE_RELATIVE = 'secrets/agent-restic.env';

    /** Path passphrase relatif terhadap root repo agent (default). */
    public const PASSWORD_FILE_RELATIVE = 'database/restic/migration-password';

    /** Kunci yang dikenal di berkas (urutan tulis). */
    public const KEYS = [
        'RESTIC_MIGRATION_REPOSITORY',
        'RESTIC_MIGRATION_PASSWORD_FILE',
        'AWS_ACCESS_KEY_ID',
        'AWS_SECRET_ACCESS_KEY',
        'AWS_DEFAULT_REGION',
    ];

    private const MAX_VALUE_LENGTH = 1024;

    /**
     * Path berkas konfigurasi restic migrasi server ini.
     */
    public static function filePath(?string $baseDir = null): string
    {
        $base = self::baseDir($baseDir);

        return $base . '/' . self::FILE_RELATIVE;
    }

    /**
     * Path passphrase default server ini.
     */
    public static function passwordFilePath(?string $baseDir = null): string
    {
        $base = self::baseDir($baseDir);

        return $base . '/' . self::PASSWORD_FILE_RELATIVE;
    }

    /**
     * Baca konfigurasi tersimpan (`[]` bila berkas belum ada/rusak).
     *
     * Nilai yang dikembalikan sudah dinormalisasi: kunci tidak dikenal
     * diabaikan dan nilai tanpa baris baru.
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
        $config['repository'] = $values['RESTIC_MIGRATION_REPOSITORY'] ?? '';
        $config['password_file'] = $values['RESTIC_MIGRATION_PASSWORD_FILE'] ?? '';
        $config['access_key_id'] = $values['AWS_ACCESS_KEY_ID'] ?? '';
        $config['secret_access_key'] = $values['AWS_SECRET_ACCESS_KEY'] ?? '';
        $config['region'] = $values['AWS_DEFAULT_REGION'] ?? '';

        return $config;
    }

    /**
     * Apakah berkas konfigurasi ada dan memuat repo + passphrase.
     */
    public static function configured(?string $baseDir = null): bool
    {
        $config = self::load($baseDir);
        if ($config['repository'] === '') {
            return false;
        }

        $passwordFile = self::passwordFileFor($config);

        return $passwordFile !== '' && is_file($passwordFile) && filesize($passwordFile) > 0;
    }

    /**
     * Path passphrase efektif: nilai berkas, selain itu path default server.
     *
     * @param array{password_file?:mixed} $config
     */
    public static function passwordFileFor(array $config): string
    {
        $path = is_scalar($config['password_file'] ?? null) ? trim((string) $config['password_file']) : '';

        return $path !== '' ? $path : self::passwordFilePath();
    }

    /**
     * Normalisasi + validasi satu set nilai (dipakai control plane **dan**
     * agent, satu implementasi). Nilai kosong diperbolehkan untuk kredensial
     * (mis. endpoint publik/S3 tanpa kunci) tetapi `repository` wajib sah bila
     * diisi.
     *
     * @param array<string,mixed> $input
     * @return array{repository:string,password_file:string,access_key_id:string,secret_access_key:string,region:string,passphrase:string}
     * @throws RuntimeException nilai tidak sah (pesan siap tampil, tanpa mencetak nilai)
     */
    public static function normalize(array $input): array
    {
        $repository = self::clean($input['repository'] ?? $input['restic_repository'] ?? '', 'Repository');
        if ($repository !== '') {
            // Restic menerima banyak backend (`s3:https://…`, `sftp:`, `rest:`,
            // `local:`, path absolut). URL HTTP polos bukan repo restic — tolak
            // lebih awal daripada gagal di agent dengan pesan membingungkan.
            if (preg_match('#^(https?|ftp)://#i', $repository) === 1) {
                throw new RuntimeException(
                    'Repository restic harus memakai skema backend (mis. `s3:https://<endpoint>/<bucket>/<path>`) '
                    . 'atau path absolut — bukan URL http(s) polos.'
                );
            }
            try {
                MigrationRepo::assertRepository($repository);
            } catch (\InvalidArgumentException $e) {
                throw new RuntimeException($e->getMessage());
            }
        }

        $region = self::clean($input['region'] ?? $input['restic_region'] ?? '', 'Region');
        if ($region !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $region) !== 1) {
            throw new RuntimeException('Region S3 tidak sah (huruf/angka/titik/strip, maks 64 karakter).');
        }

        $passwordFile = self::clean($input['password_file'] ?? '', 'Path passphrase');
        if ($passwordFile !== '' && !str_starts_with($passwordFile, '/')) {
            throw new RuntimeException('Path passphrase harus absolut.');
        }

        return [
            'repository' => $repository,
            'password_file' => $passwordFile,
            'access_key_id' => self::clean($input['access_key_id'] ?? $input['restic_access_key_id'] ?? '', 'Access key'),
            'secret_access_key' => self::clean($input['secret_access_key'] ?? $input['restic_secret_access_key'] ?? '', 'Secret key'),
            'region' => $region,
            'passphrase' => self::clean($input['passphrase'] ?? $input['restic_passphrase'] ?? '', 'Passphrase'),
        ];
    }

    /**
     * Nilai publik (aman dirender/di-JSON-kan): tanpa secret, hanya penanda
     * sidik jari singkat supaya admin tahu nilai mana yang aktif.
     *
     * @param array<string,mixed>|null $stored entri `restic` dokumen server
     * @return array<string,mixed>
     */
    public static function publicView(?array $stored): array
    {
        $stored = is_array($stored) ? $stored : [];
        $secret = self::clean($stored['secret_access_key'] ?? '', '');
        $access = self::clean($stored['access_key_id'] ?? '', '');
        $passphrase = self::clean($stored['passphrase'] ?? '', '');

        return [
            'repository' => self::clean($stored['repository'] ?? '', ''),
            'region' => self::clean($stored['region'] ?? '', ''),
            'has_access_key' => $access !== '',
            'has_secret_key' => $secret !== '',
            'has_passphrase' => $passphrase !== '',
            'access_key_fingerprint' => $access !== '' ? self::fingerprint($access) : '',
            'passphrase_fingerprint' => $passphrase !== '' ? self::fingerprint($passphrase) : '',
            'updated_at' => is_scalar($stored['updated_at'] ?? null) ? (string) $stored['updated_at'] : '',
            'synced_at' => is_scalar($stored['synced_at'] ?? null) ? (string) $stored['synced_at'] : '',
            'sync_error' => is_scalar($stored['sync_error'] ?? null) ? (string) $stored['sync_error'] : '',
        ];
    }

    /**
     * Isi berkas env yang ditulis di agent. **Hanya** dipanggil di agent/jalur
     * tulis; isinya rahasia — jangan pernah dicetak.
     *
     * @param array{repository:string,access_key_id:string,secret_access_key:string,region:string} $config
     */
    public static function renderEnv(array $config, string $passwordFile): string
    {
        $lines = [
            'RESTIC_MIGRATION_REPOSITORY=' . self::value($config['repository'] ?? ''),
            'RESTIC_MIGRATION_PASSWORD_FILE=' . self::value($passwordFile),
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
     * Tulis berkas 0600 secara atomik (tmp → rename). Direktori dibuat 0775.
     *
     * @throws RuntimeException gagal menulis
     */
    public static function writeFile(string $path, string $content): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Direktori konfigurasi restic tidak bisa dibuat: ' . $dir . '.');
        }

        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        $handle = @fopen($tmp, 'w');
        if ($handle === false) {
            throw new RuntimeException('Berkas konfigurasi restic tidak bisa ditulis: ' . $path . '.');
        }

        try {
            @chmod($tmp, 0600);
            if (@fwrite($handle, $content) !== strlen($content)) {
                throw new RuntimeException('Berkas konfigurasi restic tidak bisa ditulis penuh: ' . $path . '.');
            }
        } finally {
            @fclose($handle);
        }

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Berkas konfigurasi restic tidak bisa dipasang: ' . $path . '.');
        }
        @chmod($path, 0600);
    }

    /**
     * Sidik jari pendek (8 hex) untuk ditampilkan — satu arah, tidak membocorkan nilai.
     */
    public static function fingerprint(string $secret): string
    {
        $secret = trim($secret);

        return $secret === '' ? '' : substr(hash('sha256', $secret), 0, 8);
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

    /**
     * Parser `KEY=value` sederhana (tanpa kutip/escape — nilai bertanda kutip
     * tidak pernah ditulis kelas ini). Nilai dengan CR/LF dibuang.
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
     * Nilai bersih: trim, buang CR/LF/NUL, batasi panjang.
     */
    private static function clean(mixed $value, string $label): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $text = trim((string) $value);
        if ($text === '') {
            return '';
        }
        if (strlen($text) > self::MAX_VALUE_LENGTH) {
            throw new RuntimeException(($label !== '' ? $label : 'Nilai') . ' terlalu panjang (maks '
                . self::MAX_VALUE_LENGTH . ' karakter).');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $text) === 1) {
            throw new RuntimeException(($label !== '' ? $label : 'Nilai') . ' tidak boleh memuat karakter kontrol/baris baru.');
        }

        return $text;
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
     * `RAMES_RESTIC_BASE_DIR` adalah **seam uji** (pola
     * `RAMES_PARKED_NGINX_CONF_PATH`): produksi selalu memakai `base_path()`
     * sehingga path tidak pernah datang dari request/payload.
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
