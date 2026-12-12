<?php
declare(strict_types=1);

namespace app\library\Server;

use app\library\Agent\AgentClient;
use app\library\Agent\AgentError;
use app\library\Deploy\ServerResolver;
use RuntimeException;

/**
 * Aksi `POST /servers/{id}/test` — uji koneksi ke agent & simpan hasil observasi
 * (dipindahkan apa adanya dari `ServerController`).
 *
 * Memanggil `GET /healthz` + `GET /version` (masing-masing ≤30 s) lalu menyimpan
 * `status`, `agent_version`, `capabilities`, `last_seen_at`, dan versi control
 * plane minimum yang diminta agen. Server lokal **tidak** dipanggil lewat
 * jaringan (ia adalah dashboard ini sendiri) dan langsung ditandai `online`.
 *
 * Klien agent datang lewat callable supaya seam uji
 * `ServerController::agentClient()` tetap dipakai (handler Guzzle tiruan + cert
 * di path temp). Pesan galat **tidak pernah** memuat token/PEM: sanitasi lewat
 * {@see ServerPayload::friendlyError()} / `AgentError::sanitizeForServer()`.
 */
final class ServerConnectionProbe
{
    public function __construct(
        private readonly ServerPayload $payload,
        private readonly ServerSyncRecorder $recorder,
    ) {
    }

    /**
     * Uji koneksi sekali: `[status HTTP, body JSON]`.
     *
     * Semua jalur menjawab **200** (kontrak lama `testConnection()`); kegagalan
     * dibawa oleh `code:1` + `error`/`reason` di body, dan status server
     * ditandai `offline` lebih dulu.
     *
     * @param array<string,mixed>          $server
     * @param callable(array):AgentClient  $clientForServer seam controller
     * @return array{0:int,1:array<string,mixed>}
     */
    public function check(array $server, string $id, callable $clientForServer): array
    {
        if (ServerResolver::isLocal($server)) {
            // Dashboard berjalan di server ini; tidak ada agent untuk dihubungi.
            return [200, ['code' => 0, 'server' => $this->recorder->recordResult($id, 'online', null, [], null)]];
        }

        try {
            $client = $clientForServer($server);
            $health = $client->health();
            $version = $client->version();
        } catch (AgentError $e) {
            $this->recorder->recordResult($id, 'offline', null, null, null);

            return [200, [
                'code' => 1,
                'error' => $this->payload->friendlyError($e, $server),
                'reason' => $e->reason,
            ]];
        } catch (RuntimeException $e) {
            $this->recorder->recordResult($id, 'offline', null, null, null);

            return [200, [
                'code' => 1,
                // Jalur agent juga bisa berakhir di sini (RuntimeException non-
                // AgentError): identitas server tetap dibuang lewat satu pintu.
                'error' => 'Konfigurasi server tidak bisa dipakai untuk menghubungi agent: '
                    . AgentError::sanitizeForServer($e->getMessage(), $server),
                'reason' => AgentError::INVALID_CONFIG,
            ]];
        }

        $agentVersion = trim((string) ($version['agent_version'] ?? $health['version'] ?? ''));
        $capabilities = $this->payload->capabilities($version['capabilities'] ?? []);
        // Versi control plane minimum yang diminta agen (F4 lanjutan): disimpan
        // per server supaya gerbang versi (`AgentVersionGate`) bisa menolak op
        // sebelum efek samping, tanpa memanggil agen tiap kali.
        $minControlPlane = is_scalar($version['min_control_plane_version'] ?? null)
            ? trim((string) $version['min_control_plane_version'])
            : '';

        return [200, [
            'code' => 0,
            'server' => $this->recorder->recordResult($id, 'online', $agentVersion, $capabilities, $minControlPlane),
        ]];
    }
}
