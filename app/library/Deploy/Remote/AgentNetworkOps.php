<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Agent\AgentError;

/**
 * Operasi network Docker **di server agent** (`GET /networks*`,
 * `POST /networks/*`): proteksi berlapis (built-in/dipakai app) tetap di control
 * plane; agent hanya mengeksekusi.
 *
 * Hasil pemecahan `AgentDeployer` (facade `app\library\Deploy\AgentDeployer`).
 */
final class AgentNetworkOps extends AgentService
{
    /** Bentuk nama project compose / network / alias yang boleh masuk URL & query. */
    public const PROJECT_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$/';

    /** Bentuk id/nama network (Engine memakai hash 64-hex; CLI juga menerima nama). */
    public const ENGINE_ID_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,127}$/';

    /**
     * Daftar network Docker **server agent** (`GET /networks`) — halaman
     * `/networks` control plane memakainya untuk cakupan per server.
     *
     * @return array<int,array<string,mixed>>
     * @throws AgentError
     */
    public function networks(): array
    {
        $data = $this->short('membaca daftar network', fn (): array => $this->ctx->client->get('/networks'));
        $data = $this->ok($data, 'membaca daftar network');

        $rows = $data['data']['networks'] ?? null;
        if (!is_array($rows)) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan daftar network (kontrak: `{code:0,data:{networks}}`).'
            );
        }

        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * Detail satu network **server agent** (`GET /networks/{id}`):
     * `{network, attached, candidates}` — bentuknya sama dengan data yang
     * dirakit jalur lokal (`NetworkController::detail()`).
     *
     * @return array{network:array<string,mixed>,attached:array<int,array<string,mixed>>,candidates:array<int,array<string,mixed>>}
     * @throws AgentError
     */
    public function networkDetail(string $id): array
    {
        $data = $this->short('membaca detail network', fn (): array => $this->ctx->client->get(
            '/networks/' . $this->assertEngineRef($id)
        ));
        $data = $this->ok($data, 'membaca detail network');

        $payload = $data['data'] ?? null;
        if (!is_array($payload) || !is_array($payload['network'] ?? null)) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan detail network (kontrak: `{code:0,data:{network,…}}`).'
            );
        }

        return [
            'network' => $payload['network'],
            'attached' => is_array($payload['attached'] ?? null) ? array_values($payload['attached']) : [],
            'candidates' => is_array($payload['candidates'] ?? null) ? array_values($payload['candidates']) : [],
        ];
    }

    /**
     * Buat network **di server agent** (`POST /networks/create`).
     *
     * @param array<string,mixed> $config konfigurasi Engine (sudah divalidasi
     *                                    control plane: nama/driver/IPAM)
     * @throws AgentError
     */
    public function createNetwork(array $config): void
    {
        $name = trim((string) ($config['Name'] ?? ''));
        if ($name === '' || preg_match(self::PROJECT_PATTERN, $name) !== 1) {
            throw new AgentError($this->label() . ': nama network tidak sah.', AgentError::BAD_RESPONSE);
        }

        $data = $this->short('membuat network', fn (): array => $this->ctx->client->post('/networks/create', ['config' => $config]));
        $this->ok($data, 'membuat network');
    }

    /**
     * Sambungkan container ke network **di server agent** (`POST /networks/{id}/connect`).
     *
     * @throws AgentError
     */
    public function connectNetwork(string $id, string $container, string $alias = ''): void
    {
        $payload = ['container' => $this->assertContainerName($container)];
        $alias = trim($alias);
        if ($alias !== '') {
            if (preg_match(self::PROJECT_PATTERN, $alias) !== 1) {
                throw new AgentError($this->label() . ': alias network tidak sah.', AgentError::BAD_RESPONSE);
            }
            $payload['alias'] = $alias;
        }

        $data = $this->short('menghubungkan container ke network', fn (): array => $this->ctx->client->post(
            '/networks/' . $this->assertEngineRef($id) . '/connect',
            $payload
        ));
        $this->ok($data, 'menghubungkan container ke network');
    }

    /**
     * Putuskan container dari network **di server agent**
     * (`POST /networks/{id}/disconnect`).
     *
     * @throws AgentError
     */
    public function disconnectNetwork(string $id, string $container): void
    {
        $data = $this->short('memutus container dari network', fn (): array => $this->ctx->client->post(
            '/networks/' . $this->assertEngineRef($id) . '/disconnect',
            ['container' => $this->assertContainerName($container)]
        ));
        $this->ok($data, 'memutus container dari network');
    }

    /**
     * Hapus network **di server agent** (`POST /networks/{id}/delete`) —
     * proteksi berlapis (built-in / dikelola app / masih dipakai) tetap di
     * control plane yang memegang `AppStore`; agent hanya mengeksekusi.
     *
     * @throws AgentError
     */
    public function deleteNetwork(string $id): void
    {
        $data = $this->short('menghapus network', fn (): array => $this->ctx->client->post(
            '/networks/' . $this->assertEngineRef($id) . '/delete',
            []
        ));
        $this->ok($data, 'menghapus network');
    }

    /**
     * Bentuk id/nama network yang boleh masuk URL agent (anti path traversal).
     *
     * @throws AgentError
     */
    private function assertEngineRef(string $ref): string
    {
        $ref = trim($ref);
        if ($ref === '' || preg_match(self::ENGINE_ID_PATTERN, $ref) !== 1) {
            throw new AgentError($this->label() . ': id network tidak sah.', AgentError::BAD_RESPONSE);
        }

        return $ref;
    }

    /**
     * Bentuk nama container dari permintaan connect/disconnect — validasi
     * control plane tanpa I/O (keanggotaan container pada app tetap diputuskan
     * halaman yang menyusun daftar kandidat dari server itu).
     *
     * @throws AgentError
     */
    private function assertContainerName(string $container): string
    {
        $container = trim($container);
        if ($container === '' || preg_match(self::CONTAINER_PATTERN, $container) !== 1) {
            throw new AgentError($this->label() . ': nama container tidak sah.', AgentError::BAD_RESPONSE);
        }

        return $container;
    }
}
