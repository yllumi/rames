<?php
declare(strict_types=1);

namespace app\library\Server;

use app\library\Agent\AgentError;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Deploy\ServerResolver;
use app\library\Update\AgentVersionGate;
use app\library\Update\UpdateService;
use RuntimeException;

/**
 * Aksi `POST /servers/{id}/agent-update` — perbarui **agen** di server itu
 * (dipindahkan apa adanya dari `ServerController`).
 *
 * Update dijalankan **di agen** (job async `self_update` → worker
 * `cli/deploy.php self_update` di sana, yang memakai helper container di luar
 * compose project — pola self-update dashboard). Control plane **tidak pernah**
 * me-recreate container agen dan tidak menjalankan update apa pun untuk server
 * itu di sini.
 *
 * Urutan penjagaan (fail-fast sebelum efek samping):
 *  1. otorisasi & keberadaan server = milik controller (404);
 *  2. baris `local` ditolak (dashboard-nya diupdate lewat `Config → Update`);
 *  3. `mode` ∈ `update|rollback`;
 *  4. gerbang versi & kapabilitas ({@see AgentVersionGate::check()} dengan op
 *     `self_update`): agen yang terlalu tua, control plane yang terlalu tua
 *     untuk agen itu, atau agen yang belum melaporkan dukungan `self_update`
 *     ditolak dengan pesan jelas — agen **tidak** akan diperbarui ke versi yang
 *     tidak kompatibel dengan dashboard ini.
 *
 * Deployer datang lewat callable (bukan dibuat di sini) supaya seam uji
 * `ServerController::agentDeployerForServer()` tetap dipakai & dapat di-override.
 */
final class ServerAgentUpdate
{
    /**
     * Mulai job update agen: `[status HTTP, body JSON]`.
     *
     * Semua jalur menjawab **200** dengan `code` di body (kontrak lama
     * `agentUpdate()`); pemanggil mengirimnya lewat `json($body)`.
     *
     * @param array<string,mixed>            $server            dokumen server (bukan lokal)
     * @param callable(array):?AgentDeployer $deployerForServer seam controller
     * @return array{0:int,1:array<string,mixed>}
     */
    public function start(array $server, string $id, mixed $rawMode, callable $deployerForServer): array
    {
        if (ServerResolver::isLocal($server)) {
            return [200, [
                'code' => 400,
                'msg' => 'Server lokal adalah dashboard ini sendiri — perbarui lewat halaman Config → tab Update, bukan lewat agen.',
            ]];
        }

        $mode = trim((string) $rawMode);
        if (!in_array($mode, UpdateService::MODES, true)) {
            return [200, ['code' => 400, 'msg' => 'Mode update tidak dikenal (update|rollback).']];
        }

        $compat = AgentVersionGate::check($server, DeployWorkerLauncher::AGENT_UPDATE_OP);
        if (!$compat['ok']) {
            return [200, ['code' => 400, 'msg' => implode(' ', $compat['errors'])]];
        }

        try {
            $deployer = $deployerForServer($server);
            if (!$deployer instanceof AgentDeployer) {
                throw new RuntimeException('Update agen membutuhkan server `kind=agent` yang valid.');
            }

            $result = $deployer->startServerJob(
                DeployWorkerLauncher::AGENT_UPDATE_OP,
                DeployWorkerLauncher::AGENT_UPDATE_TARGET,
                [
                    'update_mode' => $mode,
                    // Versi control plane pemanggil: gerbang kompatibilitas sisi
                    // agen (bukan kredensial) — agen menolak perintah dari
                    // dashboard yang terlalu tua untuknya.
                    'control_plane_version' => AgentVersionGate::CODEBASE_VERSION,
                ]
            );
        } catch (AgentError $e) {
            return [200, [
                'code' => 400,
                'msg' => AgentError::sanitizeForServer($e->getMessage(), $server),
                'reason' => $e->reason,
            ]];
        } catch (RuntimeException $e) {
            return [200, [
                'code' => 400,
                'msg' => AgentError::sanitizeForServer($e->getMessage(), $server),
            ]];
        }

        return [200, [
            'code' => 0,
            'data' => [
                'job_id' => $result['job_id'],
                'server_id' => $id,
                'mode' => $mode,
                'agent_version' => (string) ($server['agent_version'] ?? ''),
            ],
            'msg' => 'Update agen dimulai di server "' . (string) ($server['name'] ?? $id)
                . '" (job ' . $result['job_id'] . '). Agen akan restart; jalankan Test connection setelahnya '
                . 'untuk memverifikasi versi baru.',
        ]];
    }
}
