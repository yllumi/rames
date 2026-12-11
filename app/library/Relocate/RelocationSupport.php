<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Deploy\ComposeSource;
use app\library\Deploy\ContainerNames;
use app\library\Deploy\EnvManager;
use app\library\Deploy\PortOverrides;
use app\library\Deploy\ResourceLimits;
use app\library\Deploy\ServerResolver;
use app\library\Docker\AppContainers;
use app\library\Docker\DockerClient;
use app\library\Docker\PortManager;
use app\library\Storage\AppStore;
use RuntimeException;

/**
 * Helper bersama untuk alur relokasi app **pada host/daemon yang sama**
 * (`agentify`; `localize` yang lama tetap dinonaktifkan dan tidak diubah).
 *
 * Semua method statik murni kecuali yang memang menerima store/Engine sebagai
 * parameter. Tidak ada state di properti — aman untuk worker Webman persistent.
 *
 * Yang dikumpulkan di sini adalah bagian yang **tidak bergantung arah**:
 * snapshot/apply field state eksekusi, guard sibuk, pembacaan state dari
 * Engine, normalisasi/pembandingan `host_ports` (toleran protokol), alokasi
 * host port dari rentang server, dan perakitan daftar `compose_files` gaya
 * server agent.
 */
final class RelocationSupport
{
    /**
     * Field state yang ikut disalin/dipulihkan. Termasuk field SSL rinci
     * (mengikuti {@see ClaimService::SSL_FIELDS}) agar reconcile setelah
     * deploy tidak meninggalkan nilai lama.
     *
     * @var array<int,string>
     */
    public const STATE_FIELDS = [
        'status',
        'stage',
        'message',
        'error',
        'containers',
        'deploy_history',
        'ssl_status',
        'ssl_stage',
        'ssl_message',
        'ssl_error',
        'ssl_expires_at',
        'custom_ssl_status',
        'custom_ssl_stage',
        'custom_ssl_message',
        'custom_ssl_error',
        'custom_ssl_expires_at',
    ];

    /**
     * Stage yang menandakan app sedang diproses proses lain — app **tidak
     * boleh** disentuh relokasi.
     *
     * @var array<int,string>
     */
    public const BUSY_STAGES = ['migration', 'localizing', 'agentifying'];

    /** Plafon panjang pesan galat (tanpa newline). */
    private const MAX_ERROR_LENGTH = 500;

    /**
     * Snapshot field state (untuk rollback). `host_ports` ikut karena metadata
     * itu milik control plane dan harus kembali seperti semula.
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     */
    public static function stateSnapshot(array $app): array
    {
        $snapshot = [];
        foreach (self::STATE_FIELDS as $field) {
            if (array_key_exists($field, $app)) {
                $snapshot[$field] = $app[$field];
            }
        }
        if (array_key_exists('host_ports', $app)) {
            $snapshot['host_ports'] = $app['host_ports'];
        }

        return $snapshot;
    }

    /**
     * Terapkan sebagian dokumen state ke store (hanya field eksekusi +
     * `host_ports`). Metadata control plane (env/subdomain/SSL/…) tidak pernah
     * ditimpa dari dokumen sisi lain.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    public static function applyState(AppStore $apps, string $appId, array $app, array $patch): array
    {
        $changes = [];
        foreach (array_merge(self::STATE_FIELDS, ['host_ports']) as $field) {
            if (array_key_exists($field, $patch)) {
                $changes[$field] = $patch[$field];
            }
        }
        if ($changes === []) {
            return $app;
        }

        return $apps->update($appId, static function (array &$row) use ($changes): void {
            foreach ($changes as $field => $value) {
                $row[$field] = $value;
            }
        });
    }

    /**
     * Alasan app tidak boleh disentuh saat ini (`null` = boleh). Murni.
     *
     * @param array<string,mixed> $app
     */
    public static function busyReason(array $app): ?string
    {
        $status = strtolower(trim((string) (is_scalar($app['status'] ?? null) ? $app['status'] : '')));
        $stage = strtolower(trim((string) (is_scalar($app['stage'] ?? null) ? $app['stage'] : '')));

        if ($status === 'deploying') {
            return 'App sedang deploying — tunggu sampai deploy selesai sebelum relokasi.';
        }
        if (in_array($stage, self::BUSY_STAGES, true)) {
            return 'App sedang diproses (stage=' . $stage . ') — relokasi lain tidak boleh berjalan bersamaan.';
        }

        return null;
    }

    /**
     * Nama container dari baris Engine (`Names[0]`, tanpa `/`).
     */
    public static function containerNameOf(mixed $row): string
    {
        if (!is_array($row)) {
            return '';
        }
        $names = $row['Names'] ?? [];
        $first = is_array($names) ? ($names[0] ?? '') : (is_string($names) ? $names : '');
        $first = is_scalar($first) ? trim((string) $first) : '';

        return ltrim($first, '/');
    }

    /**
     * State app dari Engine lokal (jalur yang sama dengan `ReconcileService`
     * lokal): `containers`, `status` running/stopped, dan `host_ports` dari
     * port terpublish bila metadata kosong.
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     */
    public static function engineState(DockerClient $docker, string $project, array $app): array
    {
        $containers = AppContainers::fromEngineRows($docker->listContainersForProject($project));

        $running = false;
        foreach ($containers as $container) {
            if (strtolower(trim((string) ($container['status'] ?? ''))) === 'running') {
                $running = true;
                break;
            }
        }

        $state = [
            'status' => $running ? 'running' : 'stopped',
            'stage' => '',
            'message' => $running ? 'Container app berjalan di server lokal.' : 'Container app tidak berjalan.',
            'error' => null,
            'containers' => $containers,
        ];

        if (!is_array($app['host_ports'] ?? null) || $app['host_ports'] === []) {
            $derived = self::hostPortsFromContainers($containers);
            if ($derived !== []) {
                $state['host_ports'] = $derived;
            }
        }

        return $state;
    }

    /**
     * Hentikan + hapus seluruh container project via Engine — **tanpa** volume
     * dan **tanpa** network. Dipakai untuk membersihkan container sumber lokal
     * setelah snapshot (named volume tetap dipakai project baru).
     *
     * @throws RuntimeException Engine gagal dibaca/ditulis
     */
    public static function removeProjectContainers(DockerClient $docker, string $project): void
    {
        foreach ($docker->listContainersForProject($project) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['Id'] ?? ''));
            if ($id === '') {
                continue;
            }
            if (strtolower(trim((string) ($row['State'] ?? ''))) === 'running') {
                $docker->stopContainer($id);
            }
            $docker->removeContainer($id, true, false);
        }
    }

    /**
     * Pastikan direktori app ada (tidak menghapus apa pun bila sudah ada).
     *
     * @throws RuntimeException direktori tidak bisa dibuat
     */
    public static function ensureDir(string $dir): void
    {
        if ($dir === '' || $dir === '/') {
            throw new RuntimeException('Direktori app tidak sah.');
        }
        if (is_dir($dir)) {
            return;
        }
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Tidak bisa membuat direktori app: ' . $dir . '.');
        }
    }

    /**
     * Fail-fast bila push/pull berkas app tidak benar-benar terjadi.
     *
     * @param array<string,mixed> $files hasil `MigrationFiles::push()/pull()`
     * @param string              $direction `push`/`pull`
     * @param string              $hint      kalimat actionable (tanpa secret)
     */
    public static function assertFilesTransferred(array $files, string $direction, string $hint): void
    {
        $verb = $direction === 'push'
            ? 'mengirim snapshot berkas app'
            : 'memulihkan berkas app';

        if ($files === []) {
            throw new RuntimeException(
                'Gagal ' . $verb . ' (tidak ada laporan hasil migrasi; job tidak mengembalikan `result`). ' . $hint
            );
        }

        $status = is_string($files['status'] ?? null) ? strtolower($files['status']) : '';
        $snapshot = $files['snapshot'] ?? null;
        $hasSnapshot = is_string($snapshot) && $snapshot !== '';

        if ($status !== 'skipped' && $hasSnapshot) {
            return;
        }

        $statusSafe = (string) preg_replace('/[^a-z0-9_-]/', '', $status);
        $statusSafe = substr($statusSafe, 0, 32);
        $detail = $statusSafe !== '' && $statusSafe !== 'ok'
            ? 'status: ' . $statusSafe
            : 'snapshot kosong';

        throw new RuntimeException('Gagal ' . $verb . ' (' . $detail . '). ' . $hint);
    }

    /**
     * Alokasikan host port dari rentang server target. Port lama dipertahankan
     * bila masih di dalam rentang dan bebas; selain itu dialokasikan berikutnya.
     * Satu pasangan `service+container` (tcp+udp) berbagi satu host port.
     *
     * @param array<int,array<string,mixed>> $rows
     * @param array<string,mixed>            $server
     * @param array<int,int|string>          $usedPorts
     * @return array<int,array<string,mixed>>
     */
    public static function allocatePorts(array $rows, array $server, array $usedPorts): array
    {
        $range = ServerResolver::portRange($server);
        $manager = new PortManager((int) $range['start'], (int) $range['end']);

        $taken = [];
        foreach ($usedPorts as $port) {
            $port = (int) $port;
            if ($port > 0) {
                $taken[$port] = true;
            }
        }

        $own = [];
        $pairHost = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row) || ($row['host'] ?? null) === null) {
                continue;
            }
            $pair = trim((string) ($row['service'] ?? '')) . '|' . (int) ($row['container'] ?? 0);
            if (isset($pairHost[$pair])) {
                $rows[$index]['host'] = $pairHost[$pair];
                continue;
            }
            $host = (int) $row['host'];
            if ($host < (int) $range['start'] || $host > (int) $range['end'] || isset($taken[$host]) || isset($own[$host])) {
                $host = $manager->suggestPort(array_merge(array_keys($taken), array_keys($own)));
            }
            $own[$host] = true;
            $pairHost[$pair] = $host;
            $rows[$index]['host'] = $host;
        }

        return $rows;
    }

    /**
     * Daftar `compose_files` gaya server agent: base → reset/ports (bila ada
     * rencana port) → names/limits → override generated lain → env paling akhir.
     *
     * @param array<string,mixed>                       $app
     * @param array<int,array<string,mixed>>            $portPlan
     * @return array<int,string>
     */
    public static function agentComposeFiles(array $app, array $portPlan): array
    {
        $main = ComposeSource::mainFileFrom((array) ($app['compose_files'] ?? []));
        if ($main === '') {
            $main = ComposeSource::MAIN_FILES[0];
        }

        $managed = [
            ComposeSource::RESET_OVERRIDE_FILE,
            ComposeSource::PORTS_OVERRIDE_FILE,
            ContainerNames::OVERRIDE_FILE,
            ResourceLimits::OVERRIDE_FILE,
            EnvManager::OVERRIDE_FILE,
        ];

        $files = [$main];
        if ($portPlan !== []) {
            $files[] = ComposeSource::RESET_OVERRIDE_FILE;
            $files[] = ComposeSource::PORTS_OVERRIDE_FILE;
        }
        if (ContainerNames::normalizePrefix((string) ($app['container_prefix'] ?? '')) !== '') {
            $files[] = ContainerNames::OVERRIDE_FILE;
        }
        if (self::limitsOf($app) !== []) {
            $files[] = ResourceLimits::OVERRIDE_FILE;
        }
        foreach ((array) ($app['compose_files'] ?? []) as $existing) {
            $existing = (string) $existing;
            $base = self::baseName($existing);
            if ($existing === '' || !str_starts_with($base, ComposeSource::GENERATED_PREFIX)) {
                continue;
            }
            if (in_array($base, $managed, true)) {
                continue;
            }
            $files[] = $existing;   // mis. override jaringan
        }
        if (is_array($app['env'] ?? null) && $app['env'] !== []) {
            $files[] = EnvManager::OVERRIDE_FILE;   // selalu paling akhir
        }

        return ComposeSource::orderFiles(array_values(array_unique($files)));
    }

    /**
     * Baris port dari dokumen app **tanpa filesystem**: metadata `host_ports`
     * atau `containers[].ports` (fallback saat compose tak terbaca).
     *
     * @param array<string,mixed> $app
     * @return array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>
     */
    public static function rowsFromAppPorts(array $app): array
    {
        $rows = [];
        $seen = [];

        $add = static function (string $service, int $container, ?int $host, string $protocol) use (&$rows, &$seen): void {
            $service = trim($service);
            if ($service === '' || $container < 1 || $container > 65535) {
                return;
            }
            if ($host !== null && ($host < 1 || $host > 65535)) {
                return;
            }
            $protocol = strtolower(trim($protocol));
            if (!in_array($protocol, PortOverrides::PROTOCOLS, true)) {
                $protocol = PortOverrides::DEFAULT_PROTOCOL;
            }
            $key = $service . ':' . $container . ':' . ($host === null ? '-' : (string) $host) . ':' . $protocol;
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $rows[] = [
                'service' => $service,
                'container' => $container,
                'host' => $host,
                'protocol' => $protocol,
                'raw' => null,
                'editable' => true,
            ];
        };

        foreach ((array) ($app['host_ports'] ?? []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $service = is_scalar($entry['service'] ?? null) ? (string) $entry['service'] : '';
            $container = is_scalar($entry['container'] ?? null) ? (int) $entry['container'] : 0;
            $rawHost = $entry['host'] ?? null;
            $host = $rawHost === null ? null : (is_scalar($rawHost) ? (int) $rawHost : null);
            $protocol = is_scalar($entry['protocol'] ?? null)
                ? (string) $entry['protocol']
                : PortOverrides::DEFAULT_PROTOCOL;
            $add($service, $container, $host, $protocol);
        }

        if ($rows === []) {
            foreach ((array) ($app['containers'] ?? []) as $container) {
                if (!is_array($container)) {
                    continue;
                }
                $service = is_scalar($container['service_name'] ?? null) ? (string) $container['service_name'] : '';
                foreach ((array) ($container['ports'] ?? []) as $port) {
                    if (!is_array($port)) {
                        continue;
                    }
                    $containerPort = (int) ($port['container'] ?? 0);
                    $host = (int) ($port['host'] ?? 0);
                    $protocol = is_scalar($port['protocol'] ?? null)
                        ? (string) $port['protocol']
                        : PortOverrides::DEFAULT_PROTOCOL;
                    $add($service, $containerPort, $host > 0 ? $host : null, $protocol);
                }
            }
        }

        return $rows;
    }

    /**
     * Metadata `host_ports` dari baris port (`protocol` hanya bila bukan tcp;
     * `host` null tetap dicatat).
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    public static function metadataFromRows(array $rows): array
    {
        $metadata = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $service = trim((string) ($row['service'] ?? ''));
            $container = (int) ($row['container'] ?? 0);
            if ($service === '' || $container <= 0) {
                continue;
            }
            $host = ($row['host'] ?? null) === null ? null : (int) $row['host'];
            $entry = ['service' => $service, 'container' => $container, 'host' => $host];
            $protocol = strtolower(trim((string) ($row['protocol'] ?? 'tcp')));
            if ($protocol !== '' && $protocol !== 'tcp') {
                $entry['protocol'] = $protocol;
            }
            $metadata[] = $entry;
        }

        return $metadata;
    }

    /**
     * Sesuaikan metadata `host_ports` dengan port yang **benar-benar**
     * dipublikasikan container. Perbandingan toleran protokol (state agent
     * tidak membawa `Type`): bila pasangan `service+container+host` sama, entri
     * rencana (lengkap dengan protokol) dipertahankan.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $state
     * @return string|null warning bila host berubah (null = sama/tidak relevan)
     */
    public static function syncHostPorts(AppStore $apps, string $appId, array $app, array $state): ?string
    {
        $planned = self::normalizePortList(is_array($app['host_ports'] ?? null) ? $app['host_ports'] : []);
        $actual = self::normalizePortList(self::hostPortsFromContainers((array) ($state['containers'] ?? [])));

        if ($planned === []) {
            if ($actual !== []) {
                $apps->update($appId, static function (array &$row) use ($actual): void {
                    $row['host_ports'] = $actual;
                });
            }

            return null;
        }

        if (self::portHostPairs($planned) === self::portHostPairs($actual)) {
            return null;
        }

        $protocolsByPair = [];
        foreach ($planned as $port) {
            $pair = (string) $port['service'] . '|' . (int) $port['container'];
            $protocolsByPair[$pair][] = isset($port['protocol']) ? (string) $port['protocol'] : '';
        }
        $merged = [];
        foreach ($actual as $port) {
            $pair = (string) $port['service'] . '|' . (int) $port['container'];
            $actualProtocol = isset($port['protocol']) ? (string) $port['protocol'] : '';
            $protocols = $protocolsByPair[$pair] ?? [$actualProtocol];
            if ($actualProtocol !== '' && !in_array($actualProtocol, $protocols, true)) {
                $protocols[] = $actualProtocol;
            }
            foreach (array_unique($protocols) as $protocol) {
                $entry = [
                    'service' => (string) $port['service'],
                    'container' => (int) $port['container'],
                    'host' => (int) $port['host'],
                ];
                if ($protocol !== '') {
                    $entry['protocol'] = $protocol;
                }
                $merged[] = $entry;
            }
        }
        $merged = self::normalizePortList($merged);

        $apps->update($appId, static function (array &$row) use ($merged): void {
            if ($merged === []) {
                unset($row['host_ports']);
            } else {
                $row['host_ports'] = $merged;
            }
        });

        return 'host_ports disesuaikan dengan port yang benar-benar dipublikasikan container (rencana: '
            . self::describePorts($planned) . '; aktual: ' . self::describePorts($actual)
            . ') — vhost Nginx mungkin perlu ditulis ulang/reload.';
    }

    /**
     * `host_ports` dari `containers[].ports` (bentuk kanonik metadata app).
     *
     * @param array<int,array<string,mixed>> $containers
     * @return array<int,array<string,mixed>>
     */
    public static function hostPortsFromContainers(array $containers): array
    {
        $ports = [];
        $seen = [];
        foreach ($containers as $container) {
            if (!is_array($container)) {
                continue;
            }
            $service = trim((string) ($container['service_name'] ?? ''));
            if ($service === '') {
                continue;
            }
            foreach ((array) ($container['ports'] ?? []) as $port) {
                if (!is_array($port)) {
                    continue;
                }
                $host = (int) ($port['host'] ?? 0);
                $containerPort = (int) ($port['container'] ?? 0);
                if ($host <= 0 || $containerPort <= 0) {
                    continue;
                }
                $key = $service . ':' . $containerPort . ':' . $host;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $ports[] = ['service' => $service, 'container' => $containerPort, 'host' => $host];
            }
        }

        return $ports;
    }

    /**
     * Normalisasi daftar port metadata (buang entri rusak, urut stabil).
     *
     * @param array<int,mixed> $ports
     * @return array<int,array<string,mixed>>
     */
    public static function normalizePortList(array $ports): array
    {
        $out = [];
        foreach ($ports as $port) {
            if (!is_array($port)) {
                continue;
            }
            $service = is_scalar($port['service'] ?? null) ? trim((string) $port['service']) : '';
            $container = is_scalar($port['container'] ?? null) ? (int) $port['container'] : 0;
            $host = is_scalar($port['host'] ?? null) ? (int) $port['host'] : 0;
            if ($service === '' || $container <= 0 || $host <= 0) {
                continue;
            }
            $entry = ['service' => $service, 'container' => $container, 'host' => $host];
            $protocol = strtolower(trim((string) (is_scalar($port['protocol'] ?? null) ? $port['protocol'] : '')));
            if ($protocol !== '' && $protocol !== 'tcp') {
                $entry['protocol'] = $protocol;
            }
            $out[] = $entry;
        }

        usort($out, static function (array $a, array $b): int {
            return $a['host'] <=> $b['host']
                ?: $a['container'] <=> $b['container']
                ?: strcmp($a['service'], $b['service']);
        });

        return $out;
    }

    /**
     * Himpunan identitas port `service|container|host` (urut, unik) — pembanding
     * toleran protokol.
     *
     * @param array<int,array<string,mixed>> $ports
     * @return array<int,string>
     */
    public static function portHostPairs(array $ports): array
    {
        $keys = [];
        foreach ($ports as $port) {
            $keys[] = (string) $port['service'] . '|' . (int) $port['container'] . '|' . (int) $port['host'];
        }
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * Ringkasan port untuk warning: `41100→80/tcp, …` (tanpa secret).
     *
     * @param array<int,array<string,mixed>> $ports
     */
    public static function describePorts(array $ports): string
    {
        if ($ports === []) {
            return '(tidak ada)';
        }

        return implode(', ', array_map(
            static fn (array $port): string => (string) $port['host'] . '→' . (string) $port['container']
                . (isset($port['protocol']) ? '/' . (string) $port['protocol'] : ''),
            $ports
        ));
    }

    /**
     * Pesan galat ringkas satu baris (tanpa newline, dibatasi).
     */
    public static function errorText(\Throwable $e): string
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));
        if ($message === '') {
            $message = 'galat tanpa pesan';
        }

        return strlen($message) > self::MAX_ERROR_LENGTH
            ? substr($message, 0, self::MAX_ERROR_LENGTH) . '…'
            : $message;
    }

    /**
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     */
    private static function limitsOf(array $app): array
    {
        return is_array($app['limits'] ?? null) ? $app['limits'] : [];
    }

    private static function baseName(string $file): string
    {
        $position = strrpos(str_replace('\\', '/', $file), '/');

        return $position === false ? $file : substr($file, $position + 1);
    }
}
