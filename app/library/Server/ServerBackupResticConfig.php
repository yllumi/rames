<?php
declare(strict_types=1);

namespace app\library\Server;

use app\library\Agent\AgentError;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\ServerResolver;
use app\library\Relocate\MigrationResticConfig;
use RuntimeException;

/**
 * Konfigurasi restic **backup volume per server agent** — terpisah dari repo
 * restic migrasi global (`ServerResticConfig`). Disimpan di dokumen server
 * pada key `backup_restic`.
 *
 * Semantik form (penting untuk secret):
 *  - field rahasia/repo yang kosong = "pertahankan nilai tersimpan";
 *  - tidak ada checkbox clear;
 *  - semua field HTML berawalan `backup_restic_` tanpa kata "secret"
 *    (`backup_restic_s3_access_key`), nilai rahasia tidak pernah dikembalikan
 *    ke UI — hanya ringkasan publik (`MigrationResticConfig::publicView()`).
 */
final class ServerBackupResticConfig
{
    /** Kunci konfigurasi backup restic per server (`servers.backup_restic`). */
    public const STORED_KEYS = ['repository', 'region', 'access_key_id', 'secret_access_key', 'passphrase'];

    /** Field form yang dikirim dari halaman detail server (agent). */
    public const FORM_FIELDS = [
        'backup_restic_repository',
        'backup_restic_region',
        'backup_restic_access_key_id',
        'backup_restic_s3_access_key',
        'backup_restic_passphrase',
    ];

    /**
     * Gabungkan input form dengan konfigurasi tersimpan.
     *
     * @param array<string,mixed>      $input    hasil {@see self::fromForm()}
     * @param array<string,mixed>|null $existing entri `backup_restic` tersimpan
     * @return array<string,mixed>|null `null` = tidak ada konfigurasi
     * @throws RuntimeException nilai tidak sah (pesan siap tampil)
     */
    public static function merge(array $input, ?array $existing): ?array
    {
        $existing = is_array($existing) ? $existing : [];

        $merged = [];
        foreach (self::STORED_KEYS as $key) {
            $submitted = is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';
            $stored = is_scalar($existing[$key] ?? null) ? trim((string) $existing[$key]) : '';
            $merged[$key] = $submitted !== '' ? $submitted : $stored;
        }

        if ($merged['repository'] === '' && $merged['passphrase'] === ''
            && $merged['access_key_id'] === '' && $merged['secret_access_key'] === ''
        ) {
            return null;
        }

        $normalized = MigrationResticConfig::normalize($merged);
        $stored = [
            'repository' => $normalized['repository'],
            'region' => $normalized['region'],
            'access_key_id' => $normalized['access_key_id'],
            'secret_access_key' => $normalized['secret_access_key'],
            'passphrase' => $normalized['passphrase'],
            'updated_at' => date('c'),
        ];

        // Jejak sinkronisasi lama tidak berlaku setelah nilai berubah.
        $stored['synced_at'] = (string) ($existing['synced_at'] ?? '');
        $stored['sync_error'] = (string) ($existing['sync_error'] ?? '');

        return $stored;
    }

    /**
     * Ambil field backup restic dari POST form detail server.
     *
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    public static function fromForm(array $post): array
    {
        $read = static function (string $key) use ($post): string {
            $value = $post[$key] ?? null;

            return is_scalar($value) ? trim((string) $value) : '';
        };

        return [
            'repository' => $read('backup_restic_repository'),
            'region' => $read('backup_restic_region'),
            'access_key_id' => $read('backup_restic_access_key_id'),
            // Nama field HTML sengaja tanpa kata "secret"; maknanya tetap
            // S3 secret access key.
            'secret_access_key' => $read('backup_restic_s3_access_key'),
            'passphrase' => $read('backup_restic_passphrase'),
        ];
    }

    /**
     * Form mengirim field backup restic? (tanpa field itu, simpan server tidak
     * boleh menyentuh konfigurasi tersimpan).
     *
     * @param array<string,mixed> $post
     */
    public static function submitted(array $post): bool
    {
        foreach (self::FORM_FIELDS as $field) {
            if (array_key_exists($field, $post)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ringkasan publik (aman dirender) untuk satu entri tersimpan.
     *
     * @param array<string,mixed>|null $stored
     * @return array<string,mixed>
     */
    public static function publicView(?array $stored): array
    {
        return MigrationResticConfig::publicView($stored);
    }

    /**
     * Konfigurasi lengkap untuk didorong ke agent (repo + passphrase).
     *
     * @param array<string,mixed>|null $stored
     */
    public static function isComplete(?array $stored): bool
    {
        if (!is_array($stored)) {
            return false;
        }

        $repository = is_scalar($stored['repository'] ?? null) ? trim((string) $stored['repository']) : '';
        $passphrase = is_scalar($stored['passphrase'] ?? null) ? trim((string) $stored['passphrase']) : '';

        return $repository !== '' && $passphrase !== '';
    }

    /**
     * Periksa kredensial S3 + inisialisasi repo backup volume di agent.
     *
     * Tidak pernah melempar untuk kegagalan agent: hasilnya dilaporkan sebagai
     * `['ok' => false, 'error' => …]` agar pemanggil dapat fail-fast sebelum
     * menulis dokumen server. Pesan sudah disanitasi.
     *
     * @param array<string,mixed> $server dokumen server (agent)
     * @param array<string,mixed> $config entri `backup_restic` tersimpan
     * @return array{ok:bool,error:string,action:string,repository:string,snapshots:?int}
     */
    public static function sync(array $server, array $config): array
    {
        $result = [
            'ok' => false,
            'error' => '',
            'action' => 'init',
            'repository' => (string) ($config['repository'] ?? ''),
            'snapshots' => null,
        ];

        if (ServerResolver::isLocal($server)) {
            $result['error'] = 'Server lokal tidak mendukung backup volume restic per server.';

            return $result;
        }

        if (!self::isComplete($config)) {
            $result['error'] = 'Konfigurasi backup volume restic belum lengkap: repository + passphrase wajib diisi.';

            return $result;
        }

        try {
            $agent = AgentDeployer::forServer($server);
            if ($agent === null) {
                $result['error'] = 'Server ini bukan agent — konfigurasi backup volume restic tidak bisa didorong.';

                return $result;
            }

            $repo = $agent->applyVolumeBackupRepo([
                'repository' => (string) ($config['repository'] ?? ''),
                'region' => (string) ($config['region'] ?? ''),
                'access_key_id' => (string) ($config['access_key_id'] ?? ''),
                'secret_access_key' => (string) ($config['secret_access_key'] ?? ''),
                'passphrase' => (string) ($config['passphrase'] ?? ''),
            ]);

            $result['ok'] = true;
            $result['action'] = 'init';
            $result['repository'] = (string) ($repo['repository'] ?? $result['repository']);
            $result['snapshots'] = isset($repo['snapshots']) ? (int) $repo['snapshots'] : null;

            return $result;
        } catch (\Throwable $e) {
            $result['error'] = AgentError::sanitizeForServer(
                trim((string) preg_replace('/\s+/', ' ', $e->getMessage())),
                $server
            );

            return $result;
        }
    }
}
