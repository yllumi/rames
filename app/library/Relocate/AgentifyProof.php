<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentError;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\AppDirectory;
use app\library\Deploy\ComposeSource;
use app\library\Deploy\ContainerNames;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Deploy\PlacementPolicy;
use app\library\Deploy\ServerResolver;
use app\library\Docker\DockerClient;
use app\library\Domain\AppDomains;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Update\AgentVersionGate;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Preflight **bukti host/daemon sama** untuk agentify: app legacy scope local +
 * origin managed, nama container/volume project lokal sama dengan yang
 * dilaporkan server agent, bind dapat dipindah, target agent tersedia (nama,
 * domain, prefix tidak bentrok), dan op `migration_pull` didukung agen.
 *
 * Semua method **read-only** (aman untuk `--dry-run`): penolakan =
 * `InvalidArgumentException` tanpa efek samping; galat konektivitas Engine/agent
 * = `RuntimeException` dengan sumbernya (disanitasi), bukan disamarkan
 * mismatch. Tanpa state lintas-pemakaian; dependency (Engine, resolver server,
 * store, repo, factory deployer) lewat konstruktor.
 */
final class AgentifyProof
{
    /** @var Closure():DockerClient */
    private readonly Closure $docker;

    private readonly ServerResolver $resolver;

    private readonly AppStore $apps;

    private readonly MigrationRepo $repo;

    private readonly ?string $appsPath;

    /** @var Closure(array<string,mixed>):AgentDeployer */
    private readonly Closure $agentFor;

    /**
     * @param callable       $docker   `fn(): DockerClient` — Engine **host ini**
     * @param ServerResolver $resolver registry server
     * @param AppStore       $apps     store app control plane
     * @param MigrationRepo  $repo     repo restic migrasi
     * @param string|null    $appsPath akar direktori app
     * @param callable       $agentFor `fn(array $server): AgentDeployer`
     */
    public function __construct(
        callable $docker,
        ServerResolver $resolver,
        AppStore $apps,
        MigrationRepo $repo,
        ?string $appsPath,
        callable $agentFor,
    ) {
        $this->docker = Closure::fromCallable($docker);
        $this->resolver = $resolver;
        $this->apps = $apps;
        $this->repo = $repo;
        $this->appsPath = $appsPath;
        $this->agentFor = Closure::fromCallable($agentFor);
    }

    /**
     * Bukti host/daemon sama + pemilihan server agent target.
     *
     * @param array<string,mixed> $app
     * @return array{server:array<string,mixed>,proof:array{containers:array<int,string>,volumes:array<int,string>},warnings:array<int,string>}
     * @throws InvalidArgumentException tidak ada kandidat/bukti tidak cocok
     * @throws RuntimeException Engine/agent tidak bisa dibaca (galat konektivitas)
     */
    public function resolveTarget(array $app, string $requestedServer): array
    {
        $name = trim((string) ($app['name'] ?? ''));
        $proof = $this->localProof($app);

        if ($requestedServer !== '') {
            if ($requestedServer === ServerStore::LOCAL_ID) {
                throw new InvalidArgumentException(
                    'Server "local" tidak bisa menjadi target agentify — pilih server agent.'
                );
            }
            $server = $this->agentServer($requestedServer);
            $remote = $this->agentVolumes($server, $name);
            $this->assertVolumeProof($name, $proof['volumes'], $remote);

            return ['server' => $server, 'proof' => $proof, 'warnings' => []];
        }

        $agents = [];
        foreach ($this->resolver->all() as $server) {
            if (strtolower(trim((string) ($server['kind'] ?? ''))) !== 'agent') {
                continue;
            }
            if (!ServerResolver::isEnabled($server)) {
                continue;
            }
            $agents[] = $server;
        }
        if ($agents === []) {
            throw new InvalidArgumentException(
                'Tidak ada server agent aktif di registry — tambahkan/aktifkan server agent yang menunjuk '
                . 'daemon Docker host ini terlebih dahulu.'
            );
        }

        $matches = [];
        $mismatches = [];
        $errors = [];
        foreach ($agents as $server) {
            $serverId = (string) ($server['id'] ?? '');
            try {
                $remote = $this->agentVolumes($server, $name);
                if (self::sameNames($proof['volumes'], $remote)) {
                    $matches[] = $server;
                } else {
                    $mismatches[] = $serverId;
                }
            } catch (\Throwable $e) {
                $errors[] = ['server' => $serverId, 'message' => RelocationSupport::errorText($e)];
            }
        }

        if (count($matches) === 1) {
            return ['server' => $matches[0], 'proof' => $proof, 'warnings' => []];
        }
        if (count($matches) > 1) {
            $ids = array_map(
                static fn (array $server): string => (string) ($server['id'] ?? ''),
                $matches
            );
            throw new InvalidArgumentException(
                'Lebih dari satu server agent menunjuk daemon/host yang sama (' . implode(', ', $ids)
                . ') — pilih target eksplisit dengan `--server=<id>`.'
            );
        }

        if ($errors !== []) {
            $first = $errors[0];
            throw new RuntimeException(
                'Gagal menghubungi server agent untuk bukti host/daemon: server ' . $first['server']
                . ' — ' . $first['message']
            );
        }

        throw new InvalidArgumentException(
            'Tidak ada server agent yang menunjuk daemon/host yang sama untuk app "' . $name . '"'
            . ($mismatches !== [] ? ' (kandidat: ' . implode(', ', $mismatches) . ')' : '')
            . ' — bukan host/daemon yang sama atau volume/container tidak cocok dengan Docker host ini.'
        );
    }

    /**
     * Bukti sisi lokal: nama container Engine == `containers[].container_name`
     * state app, dan daftar volume project lokal.
     *
     * @param array<string,mixed> $app
     * @return array{containers:array<int,string>,volumes:array<int,string>}
     */
    public function localProof(array $app): array
    {
        $name = trim((string) ($app['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('App tanpa nama — bukti host/daemon tidak bisa dijalankan.');
        }

        try {
            $rows = ($this->docker)()->listContainersForProject($name);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Gagal membaca container project "' . $name . '" dari Docker Engine host ini: '
                . RelocationSupport::errorText($e),
                0,
                $e
            );
        }

        $localNames = [];
        foreach ($rows as $row) {
            $container = RelocationSupport::containerNameOf($row);
            if ($container !== '') {
                $localNames[$container] = $container;
            }
        }
        $localNames = array_values($localNames);
        sort($localNames, SORT_STRING);
        if ($localNames === []) {
            throw new InvalidArgumentException(
                'Tidak ada container project "' . $name . '" di Docker Engine host ini — app tidak sedang berjalan '
                . 'sebagai app lokal yang bisa dipindahkan.'
            );
        }

        $stateNames = [];
        foreach ((array) ($app['containers'] ?? []) as $container) {
            if (!is_array($container)) {
                continue;
            }
            $containerName = is_scalar($container['container_name'] ?? null)
                ? trim((string) $container['container_name'])
                : '';
            if ($containerName !== '') {
                $stateNames[$containerName] = $containerName;
            }
        }
        $stateNames = array_values($stateNames);
        sort($stateNames, SORT_STRING);
        if ($stateNames === []) {
            throw new InvalidArgumentException(
                'State app "' . $name . '" tidak memuat nama container — bukti host/daemon tidak bisa diambil.'
            );
        }
        if ($localNames !== $stateNames) {
            throw new InvalidArgumentException(
                'Nama container project "' . $name . '" tidak cocok antara Docker Engine host ini ('
                . implode(', ', $localNames) . ') dan state app (' . implode(', ', $stateNames)
                . ') — bukan app lokal yang state-nya sinkron; jalankan reconcile lebih dulu.'
            );
        }

        try {
            $volumeRows = ($this->docker)()->listVolumesForProject($name);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Gagal membaca volume project "' . $name . '" dari Docker Engine host ini: '
                . RelocationSupport::errorText($e),
                0,
                $e
            );
        }
        $volumes = [];
        foreach ($volumeRows as $row) {
            $volume = is_array($row) ? trim((string) ($row['Name'] ?? '')) : '';
            if ($volume !== '') {
                $volumes[$volume] = $volume;
            }
        }
        $volumes = array_values($volumes);
        sort($volumes, SORT_STRING);

        return ['containers' => $localNames, 'volumes' => $volumes];
    }

    /**
     * Daftar volume project yang dilaporkan server agent (galat konektivitas
     * dilempar apa adanya dengan sumbernya, bukan disamarkan mismatch).
     *
     * @param array<string,mixed> $server
     * @return array<int,string>
     */
    public function agentVolumes(array $server, string $project): array
    {
        try {
            return ($this->agentFor)($server)->getProjectVolumes($project);
        } catch (\Throwable $e) {
            $serverId = (string) ($server['id'] ?? '');
            throw new RuntimeException(
                'Gagal membaca volume project "' . $project . '" dari server agent ' . $serverId . ': '
                . AgentError::sanitizeForServer(RelocationSupport::errorText($e), $server),
                0,
                $e
            );
        }
    }

    /**
     * @param array<int,string> $local
     * @param array<int,string> $remote
     * @throws InvalidArgumentException daftar volume tidak cocok
     */
    public function assertVolumeProof(string $name, array $local, array $remote): void
    {
        if (self::sameNames($local, $remote)) {
            return;
        }

        throw new InvalidArgumentException(
            'Daftar volume project "' . $name . '" tidak cocok antara Docker host ini ('
            . ($local === [] ? 'kosong' : implode(', ', $local)) . ') dan server agent ('
            . ($remote === [] ? 'kosong' : implode(', ', $remote)) . ') — bukan host/daemon yang sama atau '
            . 'volume/container tidak cocok.'
        );
    }

    /**
     * @param array<int,string> $left
     * @param array<int,string> $right
     */
    private static function sameNames(array $left, array $right): bool
    {
        $left = array_values(array_unique(array_map('strval', $left)));
        $right = array_values(array_unique(array_map('strval', $right)));
        sort($left, SORT_STRING);
        sort($right, SORT_STRING);

        return $left === $right;
    }

    /**
     * Prasyarat app: legacy local + origin managed (penolakan sama dengan
     * `migrate`).
     *
     * @param array<string,mixed> $app
     * @throws InvalidArgumentException
     */
    public function assertLegacyManaged(array $app): void
    {
        if (!PlacementPolicy::isLegacyLocal($app)) {
            throw new InvalidArgumentException(
                'App "' . trim((string) ($app['name'] ?? ($app['id'] ?? '?'))) . '" bukan app legacy scope local '
                . '(server_id=' . AppStore::serverIdOf($app) . ') — `agentify` hanya untuk app di server lokal.'
            );
        }
        if (AppDirectory::isFolder($app)) {
            throw new InvalidArgumentException(
                'App mode folder project (origin=folder) memakai folder milik host ini — tidak bisa di-agentify.'
            );
        }
        if (ComposeSource::isImported($app)) {
            throw new InvalidArgumentException(
                'App hasil impor project compose eksternal (origin=imported) tidak dikelola Rames — tidak bisa di-agentify.'
            );
        }
    }

    /**
     * Bind di luar direktori app / source tak dikenal ⇒ tolak sebelum app
     * dihentikan (jalur yang sama dengan `migrate`).
     *
     * @param array<string,mixed> $app
     * @throws InvalidArgumentException
     */
    public function assertBindsMovable(array $app): void
    {
        try {
            (new MigrationFiles($this->appsPath, $this->repo))->assertMovable($app);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Konflik nama/domain/prefix di scope server target (port dialokasikan
     * ulang dari rentang server itu, jadi tidak diperiksa di sini).
     *
     * @param array<string,mixed> $app
     * @throws InvalidArgumentException bentrok
     */
    public function assertServerAvailable(array $app, string $serverId): void
    {
        $appId = (string) ($app['id'] ?? '');
        $name = trim((string) ($app['name'] ?? ''));
        $apps = $this->apps->all();

        if ($name !== '' && $this->apps->nameExistsOnServer($name, $serverId)) {
            $owner = $this->apps->findByNameOnServer($name, $serverId);
            if ((string) ($owner['id'] ?? '') !== $appId) {
                throw new InvalidArgumentException(
                    'Nama app "' . $name . '" sudah dipakai app lain di server agent ' . $serverId
                    . ' — agentify dibatalkan.'
                );
            }
        }

        $resolver = $this->resolver;
        $probe = $app;
        $probe['server_id'] = $serverId;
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
            $owner = AppDomains::ownerOf($apps, $domain, $appId, $serverId);
            if ($owner !== null) {
                throw new InvalidArgumentException(
                    'Domain ' . $domain . ' sudah dipakai app "' . (string) ($owner['app_name'] ?? '?')
                    . '" di server agent ' . $serverId . ' — agentify dibatalkan.'
                );
            }
        }

        $prefix = ContainerNames::normalizePrefix($app['container_prefix'] ?? '');
        if ($prefix !== '') {
            foreach ($apps as $other) {
                if (!is_array($other)
                    || (string) ($other['id'] ?? '') === $appId
                    || AppStore::serverIdOf($other) !== $serverId) {
                    continue;
                }
                if (ContainerNames::normalizePrefix($other['container_prefix'] ?? '') === $prefix) {
                    throw new InvalidArgumentException(
                        'Prefix container "' . $prefix . '" sudah dipakai app "' . (string) ($other['name'] ?? '?')
                        . '" di server agent ' . $serverId . ' — agentify dibatalkan.'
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
    private function agentServer(string $serverId): array
    {
        try {
            $server = $this->resolver->resolve($serverId);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Server tidak dikenal: ' . RelocationSupport::errorText($e), 0, $e);
        }

        $kind = strtolower(trim((string) ($server['kind'] ?? '')));
        if ($kind !== 'agent') {
            throw new InvalidArgumentException(
                'Server "' . $serverId . '" bukan server agent (kind=' . ($kind !== '' ? $kind : '-') . ') — '
                . 'agentify hanya menargetkan server agent.'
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
     * Fail-closed dukungan op migrasi pull oleh agent.
     *
     * @param array<string,mixed> $server
     * @throws InvalidArgumentException|RuntimeException
     */
    public function assertCapable(array $server): void
    {
        foreach (['migration_push', 'migration_pull'] as $op) {
            if (!in_array($op, DeployWorkerLauncher::MODES, true)) {
                throw new RuntimeException(
                    'Op "' . $op . '" belum ada di worker deploy kode ini — agentify dibatalkan (kesalahan implementasi).'
                );
            }
        }

        $report = AgentVersionGate::check($server, 'migration_pull');
        if (!$report['ok']) {
            throw new InvalidArgumentException(implode(' ', $report['errors']));
        }
        if (!in_array('migration_pull', $report['capabilities'], true)) {
            throw new InvalidArgumentException(
                'Server "' . trim((string) ($server['name'] ?? ($server['id'] ?? ''))) . '": agen belum melaporkan '
                . 'dukungan op `migration_pull` — perbarui agen di server itu lalu jalankan Test connection sebelum '
                . 'agentify (capabilities lama/kosong tidak ditebak).'
            );
        }
    }
}
