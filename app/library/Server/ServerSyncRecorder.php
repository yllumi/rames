<?php
declare(strict_types=1);

namespace app\library\Server;

use app\library\Storage\ServerStore;
use Throwable;

/**
 * Pencatat hasil observasi/sinkronisasi ke baris server — dipindahkan apa adanya
 * dari `ServerController`.
 *
 * Semua penulisan **best-effort**: baris server bisa sudah hilang (admin lain
 * menghapus bersamaan) atau store sibuk; kegagalan pencatatan tidak boleh
 * menggagalkan aksi yang sedang berjalan. Tidak ada state lintas-request (store
 * dipegang lewat konstruktor, bukan properti statis).
 */
final class ServerSyncRecorder
{
    public function __construct(
        private readonly ServerStore $servers,
        private readonly ServerPayload $payload,
    ) {
    }

    /**
     * Simpan hasil observasi koneksi dan kembalikan bentuk ringkasnya untuk UI.
     *
     * `$agentVersion`/`$capabilities` `null` = **tidak** ditulis (dipakai saat
     * gagal: nilai terakhir yang diketahui dibiarkan, tidak dikosongkan).
     *
     * @param array<int,string>|null $capabilities
     * @return array<string,mixed>
     */
    public function recordResult(
        string $id,
        string $status,
        ?string $agentVersion,
        ?array $capabilities,
        ?string $minControlPlaneVersion = null,
    ): array {
        $seenAt = date('c');

        $this->servers->update($id, static function (array &$row) use ($status, $agentVersion, $capabilities, $minControlPlaneVersion, $seenAt): void {
            $row['status'] = $status;
            if ($agentVersion !== null && $agentVersion !== '') {
                $row['agent_version'] = $agentVersion;
            }
            if ($capabilities !== null) {
                $row['capabilities'] = $capabilities;
            }
            if ($minControlPlaneVersion !== null && $minControlPlaneVersion !== '') {
                $row['min_control_plane_version'] = $minControlPlaneVersion;
            }
            if ($status === 'online') {
                $row['last_seen_at'] = $seenAt;
            }
        });

        $stored = $this->servers->find($id) ?? [];

        return [
            'id' => $id,
            'status' => $status,
            'agent_version' => (string) ($stored['agent_version'] ?? ''),
            'capabilities' => $this->payload->capabilities($stored['capabilities'] ?? []),
            'min_control_plane_version' => (string) ($stored['min_control_plane_version'] ?? ''),
            'last_seen_at' => (string) ($stored['last_seen_at'] ?? ''),
        ];
    }

    /**
     * Catat hasil sinkronisasi pengaturan agent (best-effort).
     *
     * @param array{ok:bool,error:string} $result
     */
    public function recordAgentSettingsSync(string $id, array $result): void
    {
        try {
            $this->servers->update($id, static function (array &$row) use ($result): void {
                if (!is_array($row['agent_settings'] ?? null)) {
                    return;
                }
                if ($result['ok']) {
                    $row['agent_settings']['synced_at'] = date('c');
                    $row['agent_settings']['sync_error'] = '';
                } else {
                    $row['agent_settings']['sync_error'] = $result['error'];
                }
            });
        } catch (Throwable) {
            // baris hilang / store sibuk — hanya jejak diagnostik
        }
    }

    /**
     * Catat hasil sinkronisasi restic ke baris server (best-effort; baris bisa
     * sudah hilang bila admin menghapus server bersamaan).
     *
     * @param array{ok:bool,error:string} $result
     */
    public function recordResticSync(string $id, array $result): void
    {
        try {
            $this->servers->update($id, static function (array &$row) use ($result): void {
                if (!is_array($row['restic'] ?? null)) {
                    return;
                }
                if ($result['ok']) {
                    $row['restic']['synced_at'] = date('c');
                    $row['restic']['sync_error'] = '';
                } else {
                    $row['restic']['sync_error'] = $result['error'];
                }
            });
        } catch (Throwable) {
            // baris hilang / store sibuk — hanya jejak diagnostik
        }
    }
}
