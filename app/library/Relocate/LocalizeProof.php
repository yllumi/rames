<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentClient;
use app\library\Agent\AgentError;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\ContainerNames;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Deploy\ServerResolver;
use app\library\Docker\DockerClient;
use app\library\Domain\AppDomains;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Update\AgentVersionGate;
use InvalidArgumentException;
use RuntimeException;

/**
 * Preflight `localize`: bukti host/daemon sama, ketersediaan scope `local`, dan
 * validasi server agent.
 *
 * **Tanpa efek samping.** Bukti dijalankan sebelum apa pun diubah:
 *  - Docker lokal punya ≥1 container project `app.name`, dan **himpunan nama
 *    container** sama dengan `containers[].container_name` dari state agent
 *    (`GET /apps/{id}`);
 *  - nama volume project lokal (`com.docker.compose.project=<name>`) sama
 *    dengan daftar volume project agent (`GET /volumes?project=<name>`).
 *
 * Bila salah satu tidak terbukti ⇒ app ditolak dengan pesan "bukan host/daemon
 * yang sama atau volume/container tidak cocok". Galat **konektivitas**
 * Engine/agent tidak disamarkan menjadi mismatch; pesannya menyebut sumbernya
 * (disanitasi) dan app masuk `failed`.
 *
 * Hasil ekstraksi dari {@see LocalizeService} (deprecated) tanpa perubahan
 * perilaku maupun pesan galat.
 *
 * @internal
 */
final class LocalizeProof
{
    private readonly ?AppStore $apps;

    private readonly ?ServerStore $servers;

    private readonly ?DockerClient $docker;

    private readonly ?AgentClient $client;

    /**
     * @param AppStore|null     $apps    store app control plane
     * @param ServerStore|null  $servers registry server
     * @param DockerClient|null $docker  Engine **host ini** (seam uji)
     * @param AgentClient|null  $client  klien agent (seam uji)
     */
    public function __construct(
        ?AppStore $apps = null,
        ?ServerStore $servers = null,
        ?DockerClient $docker = null,
        ?AgentClient $client = null,
    ) {
        $this->apps = $apps;
        $this->servers = $servers;
        $this->docker = $docker;
        $this->client = $client;
    }

    /**
     * Bukti host/daemon sama: nama container project lokal == state agent, dan
     * nama volume project lokal == daftar volume project agent.
     *
     * Kegagalan **konektivitas** (Engine lokal/agent) dilempar apa adanya dengan
     * pesan yang menyebut sumbernya — bukan disamarkan sebagai mismatch.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $server
     * @return array{containers:array<int,string>,volumes:array<int,string>}
     * @throws InvalidArgumentException nama container/volume tidak cocok
     * @throws RuntimeException Engine lokal/agent tidak bisa dibaca
     */
    public function proveSameHost(array $app, AgentDeployer $agent, array $server): array
    {
        $name = trim((string) ($app['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('App tanpa nama — bukti host/daemon tidak bisa dijalankan.');
        }

        try {
            $localContainerRows = $this->docker()->listContainersForProject($name);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Gagal membaca container project "' . $name . '" dari Docker Engine host ini: '
                . RelocationSupport::errorText($e),
                0,
                $e
            );
        }

        $localNames = [];
        foreach ($localContainerRows as $row) {
            $container = RelocationSupport::containerNameOf($row);
            if ($container !== '') {
                $localNames[$container] = $container;
            }
        }
        if ($localNames === []) {
            throw new InvalidArgumentException(
                'Tidak ada container project "' . $name . '" di Docker host ini — bukan host/daemon yang sama '
                . 'atau volume/container tidak cocok.'
            );
        }

        try {
            $doc = $agent->appState($app);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Gagal membaca state app "' . $name . '" dari server agent: '
                . AgentError::sanitizeForServer(RelocationSupport::errorText($e), $server),
                0,
                $e
            );
        }
        if ($doc === []) {
            throw new InvalidArgumentException(
                'Server agent tidak mengembalikan state app "' . $name . '" — bukti host/daemon tidak bisa diambil.'
            );
        }

        $agentNames = [];
        foreach ((array) ($doc['containers'] ?? []) as $container) {
            if (!is_array($container)) {
                continue;
            }
            $containerName = is_scalar($container['container_name'] ?? null)
                ? trim((string) $container['container_name'])
                : '';
            if ($containerName !== '') {
                $agentNames[$containerName] = $containerName;
            }
        }
        if ($agentNames === []) {
            throw new InvalidArgumentException(
                'State agent app "' . $name . '" tidak memuat nama container — bukan host/daemon yang sama '
                . 'atau volume/container tidak cocok.'
            );
        }

        $local = array_values($localNames);
        $remote = array_values($agentNames);
        sort($local, SORT_STRING);
        sort($remote, SORT_STRING);
        if ($local !== $remote) {
            throw new InvalidArgumentException(
                'Nama container project "' . $name . '" tidak cocok antara Docker lokal (' . implode(', ', $local)
                . ') dan state agent (' . implode(', ', $remote) . ') — bukan host/daemon yang sama atau '
                . 'volume/container tidak cocok.'
            );
        }

        $localVolumes = [];
        try {
            $volumeRows = $this->docker()->listVolumesForProject($name);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Gagal membaca volume project "' . $name . '" dari Docker Engine host ini: '
                . RelocationSupport::errorText($e),
                0,
                $e
            );
        }
        foreach ($volumeRows as $row) {
            $volume = is_array($row) ? trim((string) ($row['Name'] ?? '')) : '';
            if ($volume !== '') {
                $localVolumes[$volume] = $volume;
            }
        }
        try {
            $remoteVolumeNames = $agent->getProjectVolumes($name);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Gagal membaca volume project "' . $name . '" dari server agent: '
                . AgentError::sanitizeForServer(RelocationSupport::errorText($e), $server),
                0,
                $e
            );
        }
        $remoteVolumes = [];
        foreach ($remoteVolumeNames as $volume) {
            $volume = trim((string) $volume);
            if ($volume !== '') {
                $remoteVolumes[$volume] = $volume;
            }
        }

        $localVolumes = array_values($localVolumes);
        $remoteVolumes = array_values($remoteVolumes);
        sort($localVolumes, SORT_STRING);
        sort($remoteVolumes, SORT_STRING);
        if ($localVolumes !== $remoteVolumes) {
            throw new InvalidArgumentException(
                'Daftar volume project "' . $name . '" tidak cocok antara Docker lokal ('
                . ($localVolumes === [] ? 'kosong' : implode(', ', $localVolumes)) . ') dan agent ('
                . ($remoteVolumes === [] ? 'kosong' : implode(', ', $remoteVolumes)) . ') — bukan host/daemon '
                . 'yang sama atau volume/container tidak cocok.'
            );
        }

        return ['containers' => $local, 'volumes' => $localVolumes];
    }

    /**
     * Konflik scope `local`: nama app, domain (subdomain/utama/alias), dan prefix
     * container. Port tidak diperiksa di sini — host port dialokasikan ulang dari
     * rentang local pada langkah apply.
     *
     * @param array<string,mixed> $app
     * @throws InvalidArgumentException bentrok
     */
    public function assertLocalAvailable(array $app, ServerResolver $resolver): void
    {
        $appId = (string) ($app['id'] ?? '');
        $name = trim((string) ($app['name'] ?? ''));
        $apps = $this->apps()->all();

        if ($name !== '' && $this->apps()->nameExistsOnServer($name, ServerStore::LOCAL_ID)) {
            throw new InvalidArgumentException(
                'Nama app "' . $name . '" sudah dipakai app lain di server lokal — localize dibatalkan.'
            );
        }

        $probe = $app;
        $probe['server_id'] = ServerStore::LOCAL_ID;
        $domains = [app_subdomain_of($probe, $resolver)];
        $custom = trim((string) ($app['custom_domain'] ?? ''));
        if ($custom !== '') {
            $domains[] = $custom;
        }
        foreach ((array) ($app['custom_domains'] ?? []) as $alias) {
            if (is_array($alias) && trim((string) ($alias['domain'] ?? '')) !== '') {
                $domains[] = trim((string) $alias['domain']);
            }
        }

        foreach (array_values(array_unique($domains)) as $domain) {
            $owner = AppDomains::ownerOf($apps, $domain, $appId, ServerStore::LOCAL_ID);
            if ($owner !== null) {
                throw new InvalidArgumentException(
                    'Domain ' . $domain . ' sudah dipakai app "' . (string) ($owner['app_name'] ?? '?')
                    . '" di server lokal — localize dibatalkan.'
                );
            }
        }

        $prefix = ContainerNames::normalizePrefix($app['container_prefix'] ?? '');
        if ($prefix !== '') {
            foreach ($apps as $other) {
                if (!is_array($other)
                    || (string) ($other['id'] ?? '') === $appId
                    || AppStore::serverIdOf($other) !== ServerStore::LOCAL_ID) {
                    continue;
                }
                if (ContainerNames::normalizePrefix($other['container_prefix'] ?? '') === $prefix) {
                    throw new InvalidArgumentException(
                        'Prefix container "' . $prefix . '" sudah dipakai app "' . (string) ($other['name'] ?? '?')
                        . '" di server lokal — localize dibatalkan.'
                    );
                }
            }
        }
    }

    /**
     * Baris server agent yang sah (ada, `kind=agent`, aktif, `base_url` benar).
     *
     * @return array<string,mixed>
     * @throws InvalidArgumentException
     */
    public function agentServer(string $serverId): array
    {
        try {
            $server = $this->resolver()->resolve($serverId);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Server tidak dikenal: ' . RelocationSupport::errorText($e), 0, $e);
        }

        $kind = strtolower(trim((string) ($server['kind'] ?? '')));
        if ($kind !== 'agent') {
            throw new InvalidArgumentException(
                'Server "' . $serverId . '" bukan server agent (kind=' . ($kind !== '' ? $kind : '-') . ') — '
                . 'localize hanya untuk app di server agent.'
            );
        }
        if (!ServerResolver::isEnabled($server)) {
            throw new InvalidArgumentException('Server "' . $serverId . '" dinonaktifkan — aktifkan dulu.');
        }
        try {
            ServerResolver::baseUrl($server);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException('Konfigurasi server tidak valid: ' . RelocationSupport::errorText($e), 0, $e);
        }

        return $server;
    }

    /**
     * Baris server lokal (sumber rentang port).
     *
     * @return array<string,mixed>
     */
    public function localServer(ServerResolver $resolver): array
    {
        try {
            return $resolver->resolve(ServerStore::LOCAL_ID);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException(
                'Server lokal tidak terbaca dari registry: ' . RelocationSupport::errorText($e),
                0,
                $e
            );
        }
    }

    /**
     * Fail-closed dukungan op migrasi oleh agent (capabilities wajib dilaporkan).
     *
     * @param array<string,mixed> $server
     * @throws InvalidArgumentException|RuntimeException
     */
    public function assertCapable(array $server): void
    {
        foreach (['migration_push', 'migration_pull'] as $op) {
            if (!in_array($op, DeployWorkerLauncher::MODES, true)) {
                throw new RuntimeException(
                    'Op "' . $op . '" belum ada di worker deploy kode ini — localize dibatalkan (kesalahan implementasi).'
                );
            }
        }

        $report = AgentVersionGate::check($server, 'migration_push');
        if (!$report['ok']) {
            throw new InvalidArgumentException(implode(' ', $report['errors']));
        }
        if (!in_array('migration_push', $report['capabilities'], true)) {
            throw new InvalidArgumentException(
                'Server "' . trim((string) ($server['name'] ?? ($server['id'] ?? ''))) . '": agen belum melaporkan '
                . 'dukungan op `migration_push` — perbarui agen di server itu lalu jalankan Test connection sebelum '
                . 'localize (capabilities lama/kosong tidak ditebak).'
            );
        }
    }

    /**
     * @param array<string,mixed> $server
     */
    public function agentFor(array $server): AgentDeployer
    {
        $agent = AgentDeployer::forServer($server, $this->client);
        if ($agent === null) {
            throw new RuntimeException('Server bukan server agent — localize dibatalkan.');
        }

        return $agent;
    }

    private function resolver(): ServerResolver
    {
        return new ServerResolver($this->servers ?? new ServerStore());
    }

    private function apps(): AppStore
    {
        return $this->apps ?? new AppStore();
    }

    private function docker(): DockerClient
    {
        return $this->docker ?? new DockerClient((string) config('deploy.docker_socket', '/var/run/docker.sock'), 30);
    }
}
