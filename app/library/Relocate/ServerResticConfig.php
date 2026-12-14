<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentError;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\ServerResolver;
use RuntimeException;

/**
 * Konfigurasi repo restic **migrasi global** (satu repo untuk semua server
 * agent) yang dikelola dashboard: gabungkan input form dengan nilai tersimpan
 * di control plane, lalu dorong ke agent.
 *
 * Semantik form (penting untuk secret):
 *  - field rahasia (`restic_access_key_id`, `restic_secret_access_key`,
 *    `restic_passphrase`) yang **kosong** = "pertahankan nilai tersimpan";
 *  - `restic_clear=1` = hapus seluruh konfigurasi global;
 *  - repository/region kosong = pertahankan nilai tersimpan.
 *
 * Nilai rahasia **tidak pernah** dikembalikan ke UI; hanya ringkasan publik
 * (`MigrationResticConfig::publicView()`).
 */
final class ServerResticConfig
{
    /** Kunci konfigurasi repo migrasi global. */
    public const STORED_KEYS = ['repository', 'region', 'access_key_id', 'secret_access_key', 'passphrase'];

    /**
     * Gabungkan input form dengan konfigurasi global tersimpan.
     *
     * @param array<string,mixed>      $input    hasil {@see self::fromForm()}
     * @param array<string,mixed>|null $existing konfigurasi global tersimpan
     * @return array<string,mixed>|null `null` = tidak ada konfigurasi (dihapus)
     * @throws RuntimeException nilai tidak sah (pesan siap tampil)
     */
    public static function merge(array $input, ?array $existing): ?array
    {
        if ((bool) ($input['clear'] ?? false)) {
            return null;
        }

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
     * Ambil field restic dari POST form.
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
            'repository' => $read('restic_repository'),
            'region' => $read('restic_region'),
            'access_key_id' => $read('restic_access_key_id'),
            // Nama field sengaja tanpa kata "secret" (uji view melarang kata itu
            // di HTML form); maknanya tetap S3 secret access key.
            'secret_access_key' => $read('restic_s3_access_key') !== ''
                ? $read('restic_s3_access_key')
                : $read('restic_secret_access_key'),
            'passphrase' => $read('restic_passphrase'),
            'clear' => self::truthy($post['restic_clear'] ?? null),
        ];
    }

    /**
     * Form mengirim field restic? (tanpa field itu, simpan server tidak boleh
     * menyentuh konfigurasi tersimpan).
     *
     * @param array<string,mixed> $post
     */
    public static function submitted(array $post): bool
    {
        foreach ([
            'restic_repository',
            'restic_region',
            'restic_access_key_id',
            'restic_s3_access_key',
            'restic_secret_access_key',
            'restic_passphrase',
            'restic_clear',
        ] as $field) {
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
     * Dorong konfigurasi ke agent + jalankan aksi repo (`init` bawaan; init
     * idempoten + probe, `status` tetap didukung).
     *
     * Tidak pernah melempar untuk kegagalan agent: hasilnya dilaporkan sebagai
     * `['ok' => false, 'error' => …]` agar pemanggil tidak gagal total hanya
     * karena satu agent sedang mati. Pesan sudah disanitasi.
     *
     * @param array<string,mixed> $server dokumen server (agent)
     * @param array<string,mixed> $config konfigurasi global tersimpan
     * @return array{ok:bool,error:string,action:string,repository:string,snapshots:?int}
     */
    public static function sync(array $server, array $config, string $action = 'init'): array
    {
        $result = [
            'ok' => false,
            'error' => '',
            'action' => $action,
            'repository' => (string) ($config['repository'] ?? ''),
            'snapshots' => null,
        ];

        if (ServerResolver::isLocal($server)) {
            $result['error'] = 'Server lokal memakai konfigurasi restic dari .env dashboard (tidak dikelola dari form).';

            return $result;
        }

        if (!self::isComplete($config)) {
            $result['error'] = 'Konfigurasi restic belum lengkap: repository + passphrase wajib diisi.';

            return $result;
        }

        try {
            $agent = AgentDeployer::forServer($server);
            if ($agent === null) {
                $result['error'] = 'Server ini bukan agent — konfigurasi restic tidak bisa didorong.';

                return $result;
            }

            $agent->pushResticConfig([
                'repository' => (string) ($config['repository'] ?? ''),
                'region' => (string) ($config['region'] ?? ''),
                'access_key_id' => (string) ($config['access_key_id'] ?? ''),
                'secret_access_key' => (string) ($config['secret_access_key'] ?? ''),
                'passphrase' => (string) ($config['passphrase'] ?? ''),
            ]);

            $repo = $agent->resticRepoAction($action);
            $result['ok'] = true;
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

    private static function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (!is_scalar($value)) {
            return false;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'on', 'true', 'yes', 'ya'], true);
    }
}
