<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Agent\AgentError;

/**
 * Konfigurasi repo restic migrasi **di server agent** (relokasi fase 4a):
 * kirim konfigurasi S3/restic yang dikelola dashboard, lalu probe atau
 * inisialisasi repo di server itu.
 *
 * Nilai rahasia hanya lewat body request HTTPS bertoken (bukan URL/argv) dan
 * tidak pernah dikembalikan/dilog; agent merespons ringkasan tanpa secret.
 *
 * Hasil pemecahan `AgentDeployer` (facade `app\library\Deploy\AgentDeployer`).
 */
final class AgentResticOps extends AgentService
{
    /**
     * Tulis konfigurasi restic di agent (`POST /system/restic-config`).
     *
     * @param array{repository:string,access_key_id:string,secret_access_key:string,region:string,passphrase:string} $config
     * @return array<string,mixed> ringkasan publik (`repository`, flag rahasia, sidik jari)
     * @throws AgentError
     */
    public function pushConfig(array $config): array
    {
        $data = $this->short('mengirim konfigurasi restic', fn (): array => $this->ctx->client->post(
            '/system/restic-config',
            $config
        ));
        $data = $this->ok($data, 'mengirim konfigurasi restic');

        $public = $data['config'] ?? null;

        return is_array($public) ? $public : [];
    }

    /**
     * Probe/inisialisasi repo (`POST /system/restic-repo`).
     *
     * @param string $action `status` | `init`
     * @return array{action:string,repository:string,snapshots?:int}
     * @throws AgentError
     */
    public function repoAction(string $action): array
    {
        $action = strtolower(trim($action));
        if (!in_array($action, ['status', 'init'], true)) {
            throw AgentError::invalidConfig('Aksi repo restic tidak dikenal: gunakan `status` atau `init`.');
        }

        $data = $this->short('memeriksa repo restic', fn (): array => $this->ctx->client->post(
            '/system/restic-repo',
            ['action' => $action]
        ));
        $data = $this->ok($data, 'memeriksa repo restic');

        $out = [
            'action' => (string) ($data['action'] ?? $action),
            'repository' => (string) ($data['repository'] ?? ''),
        ];
        if ($action === 'status') {
            $out['snapshots'] = (int) ($data['snapshots'] ?? 0);
        }

        return $out;
    }
}
