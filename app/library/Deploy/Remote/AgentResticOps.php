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
        try {
            $data = $this->short('mengirim konfigurasi restic', fn (): array => $this->ctx->client->post(
                '/system/restic-config',
                $config
            ));
            $data = $this->ok($data, 'mengirim konfigurasi restic');
        } catch (AgentError $e) {
            throw $this->translateNotFound($e, '/system/restic-config');
        }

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

        try {
            $data = $this->short('memeriksa repo restic', fn (): array => $this->ctx->client->post(
                '/system/restic-repo',
                ['action' => $action]
            ));
            $data = $this->ok($data, 'memeriksa repo restic');
        } catch (AgentError $e) {
            throw $this->translateNotFound($e, '/system/restic-repo');
        }

        $out = [
            'action' => (string) ($data['action'] ?? $action),
            'repository' => (string) ($data['repository'] ?? ''),
        ];
        if ($action === 'status') {
            $out['snapshots'] = (int) ($data['snapshots'] ?? 0);
        }

        return $out;
    }

    /**
     * Tulis konfigurasi repo backup volume di agent
     * (`POST /system/volume-restic-config`) lalu inisialisasi + probe. Bentuk
     * respons sama dengan `pushConfig` ditambah `action`/`repository`/`snapshots`.
     * Endpoint khusus volume dipakai agar agen lama menjawab 404 tanpa efek
     * samping (tidak menulis konfigurasi volume ke berkas migrasi).
     *
     * @param array<string,mixed> $config
     * @return array{action:string,repository:string,snapshots:int,config:array<string,mixed>}
     * @throws AgentError
     */
    public function applyVolumeConfig(array $config): array
    {
        try {
            $data = $this->short('mengirim konfigurasi restic backup volume', fn (): array => $this->ctx->client->post(
                '/system/volume-restic-config',
                $config
            ));
            $data = $this->ok($data, 'mengirim konfigurasi restic backup volume');
        } catch (AgentError $e) {
            throw $this->translateNotFound($e, '/system/volume-restic-config', 'volume restic');
        }

        $public = $data['config'] ?? null;

        return [
            'action' => (string) ($data['action'] ?? 'init'),
            'repository' => (string) ($data['repository'] ?? ''),
            'snapshots' => (int) ($data['snapshots'] ?? 0),
            'config' => is_array($public) ? $public : [],
        ];
    }

    /**
     * Probe/inisialisasi repo backup volume (`POST /system/volume-restic-repo`).
     *
     * @param string $action `status` | `init`
     * @return array{action:string,repository:string,snapshots:int}
     * @throws AgentError
     */
    public function volumeRepoAction(string $action): array
    {
        $action = strtolower(trim($action));
        if (!in_array($action, ['status', 'init'], true)) {
            throw AgentError::invalidConfig('Aksi repo restic backup volume tidak dikenal: gunakan `status` atau `init`.');
        }

        try {
            $data = $this->short('memeriksa repo restic backup volume', fn (): array => $this->ctx->client->post(
                '/system/volume-restic-repo',
                ['action' => $action]
            ));
            $data = $this->ok($data, 'memeriksa repo restic backup volume');
        } catch (AgentError $e) {
            throw $this->translateNotFound($e, '/system/volume-restic-repo', 'volume restic');
        }

        return [
            'action' => (string) ($data['action'] ?? $action),
            'repository' => (string) ($data['repository'] ?? ''),
            'snapshots' => (int) ($data['snapshots'] ?? 0),
        ];
    }

    /**
     * 404 dari agen **versi lama** (endpoint belum ada) ⇒ pesan actionable,
     * bukan "404 Not Found" yang membingungkan operator.
     */
    private function translateNotFound(AgentError $e, string $endpoint, ?string $scope = null): AgentError
    {
        if ($e->reason !== AgentError::NOT_FOUND) {
            return $e;
        }

        $what = $scope !== null
            ? ' endpoint `' . $endpoint . '` (' . $scope . ')'
            : ' `' . $endpoint . '`';

        return AgentError::unsupported(
            $this->label() . ': agen versi lama belum mendukung' . $what . '. Perbarui agen di server '
            . 'itu (`git pull` + `docker compose -f docker-compose.agent.yml -p rames-agent up -d`), lalu jalankan '
            . 'Test connection sebelum mengulangi.'
        );
    }
}
