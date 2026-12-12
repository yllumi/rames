<?php
declare(strict_types=1);

namespace app\library\Agent;

use app\library\Agent\AgentError;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\ServerResolver;

/**
 * Pengaturan runtime agent yang **dikelola dashboard** (control-plane side):
 * gabungkan input form dengan nilai tersimpan, lalu dorong ke agent.
 *
 * Nilai disimpan di subdokumen `agent_settings` dokumen server — bukan rahasia,
 * jadi boleh dirender; tetap tidak pernah memuat kredensial.
 *
 * Alasan fitur: `UPDATE_ALLOW_ROOT` hanya dibaca dari env saat container dibuat,
 * sehingga mengubahnya dulu menuntut recreate container. Sekarang agent menulis
 * `secrets/agent-settings.env` yang dibaca **setiap preflight** self-update.
 */
final class AgentSettingsConfig
{
    /** Field form checkbox. */
    public const FORM_FIELD = 'agent_update_allow_root';

    /**
     * @param array<string,mixed> $post
     */
    public static function submitted(array $post): bool
    {
        return array_key_exists(self::FORM_FIELD, $post);
    }

    /**
     * @param array<string,mixed> $post
     */
    public static function fromForm(array $post): bool
    {
        $value = $post[self::FORM_FIELD] ?? null;

        if (is_bool($value)) {
            return $value;
        }
        if (!is_scalar($value)) {
            return false;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'on', 'true', 'yes', 'ya'], true);
    }

    /**
     * Entri tersimpan untuk nilai yang dikirim (`null` = tidak ada field).
     *
     * @param array<string,mixed>|null $existing
     * @return array<string,mixed>
     */
    public static function merge(bool $allow, ?array $existing = null): array
    {
        $existing = is_array($existing) ? $existing : [];

        return [
            'update_allow_root' => $allow,
            'updated_at' => date('c'),
            'synced_at' => (string) ($existing['synced_at'] ?? ''),
            'sync_error' => (string) ($existing['sync_error'] ?? ''),
        ];
    }

    /**
     * Ringkasan aman untuk view/JSON.
     *
     * @param array<string,mixed>|null $stored
     * @return array{update_allow_root:bool,updated_at:string,synced_at:string,sync_error:string}
     */
    public static function publicView(?array $stored): array
    {
        $stored = is_array($stored) ? $stored : [];

        return [
            'update_allow_root' => (bool) ($stored['update_allow_root'] ?? false),
            'updated_at' => is_scalar($stored['updated_at'] ?? null) ? (string) $stored['updated_at'] : '',
            'synced_at' => is_scalar($stored['synced_at'] ?? null) ? (string) $stored['synced_at'] : '',
            'sync_error' => is_scalar($stored['sync_error'] ?? null) ? (string) $stored['sync_error'] : '',
        ];
    }

    /**
     * Dorong saklar ke agent. Kegagalan **tidak** dilempar: pemanggil (simpan
     * form) tidak boleh gagal total karena agent sedang mati.
     *
     * @param array<string,mixed> $server
     * @return array{ok:bool,error:string}
     */
    public static function sync(array $server, bool $allow): array
    {
        if (ServerResolver::isLocal($server)) {
            return [
                'ok' => false,
                'error' => 'Server lokal memakai environment dashboard (tidak dikelola dari form).',
            ];
        }

        try {
            $agent = AgentDeployer::forServer($server);
            if ($agent === null) {
                return ['ok' => false, 'error' => 'Server ini bukan agent.'];
            }

            $agent->pushAgentSettings(['update_allow_root' => $allow]);

            return ['ok' => true, 'error' => ''];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'error' => AgentError::sanitizeForServer(
                    trim((string) preg_replace('/\s+/', ' ', $e->getMessage())),
                    $server
                ),
            ];
        }
    }
}
