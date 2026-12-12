<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Deploy\ComposeOverrides;
use app\library\Deploy\ComposeSource;
use app\library\Deploy\PortOverrides;
use app\library\Deploy\ServerResolver;
use app\library\Docker\AppPorts;
use app\library\Docker\PortManager;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use RuntimeException;

/**
 * Perencanaan + penulisan host port lokal untuk `localize`.
 *
 * Rencana (`planPorts`) bersifat **read-only** sehingga aman untuk `--dry-run`;
 * hanya `writeLocalPorts()` yang menulis override port + metadata
 * (`compose_files`, `host_ports`). Helper statik di sini murni (tanpa I/O) dan
 * dipakai bersama {@see LocalizeRollback::localState()}.
 *
 * Hasil ekstraksi dari {@see LocalizeService} (deprecated) tanpa perubahan
 * perilaku, urutan efek samping, maupun pesan.
 *
 * @internal
 */
final class LocalizePorts
{
    private readonly ?AppStore $apps;

    /** @param AppStore|null $apps store app control plane (seam uji) */
    public function __construct(?AppStore $apps = null)
    {
        $this->apps = $apps;
    }

    /**
     * Rencana host port lokal — **read-only** (aman untuk `--dry-run`).
     *
     * Port lama dipertahankan bila masih di dalam rentang server lokal dan bebas
     * dari app lokal lain; selain itu dialokasikan berikutnya dari rentang
     * ({@see PortManager}).
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $localServer
     * @return array{rows:array<int,array<string,mixed>>,ports:array<int,array<string,mixed>>,warnings:array<int,string>}
     */
    public function planPorts(array $app, array $localServer, string $dir): array
    {
        $name = trim((string) ($app['name'] ?? ''));
        $warnings = [];
        $hasDir = $dir !== '' && $dir !== '/' && is_dir($dir);

        $rows = [];
        if ($hasDir) {
            $probe = $app;
            // Rencana port dibaca dari override/base compose di disk — **bukan**
            // dari metadata `host_ports` agent (metadata itu milik scope agent
            // dan dihapus saat switch; sumber yang sama dipakai dry-run & apply).
            unset($probe['host_ports']);
            $rows = PortOverrides::rows(
                $probe,
                $dir,
                array_values(array_map('strval', (array) ($app['compose_files'] ?? [])))
            );
        }

        if ($rows === []) {
            // Direktori app belum ada di host dashboard (mis. dry-run sebelum
            // pull) ATAU compose tidak memuat port terbaca ⇒ susun rencana dari
            // port container/state agent (`containers[].ports` atau metadata
            // `host_ports`). Direktori hanya dibutuhkan saat apply (menulis
            // override port).
            $rows = self::rowsFromAppPorts($app);
            if ($rows !== []) {
                $warnings[] = $hasDir
                    ? $name . ': compose tidak memuat port — rencana port memakai metadata/state agent.'
                    : $name . ': direktori app belum ada di host dashboard — rencana port memakai state agent.';
            }
        }

        if ($rows === []) {
            return ['rows' => [], 'ports' => [], 'warnings' => $warnings];
        }

        $range = ServerResolver::portRange($localServer);
        $manager = new PortManager((int) $range['start'], (int) $range['end']);
        $taken = [];
        foreach (AppPorts::usedOn($this->apps()->all(), ServerStore::LOCAL_ID) as $port) {
            $taken[(int) $port] = true;
        }

        $own = [];
        $pairHost = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row) || ($row['host'] ?? null) === null) {
                continue;
            }
            $pair = trim((string) ($row['service'] ?? '')) . '|' . (int) ($row['container'] ?? 0);
            if (isset($pairHost[$pair])) {
                // Protokol berbeda (mis. `53/tcp` + `53/udp`) tetap satu host
                // port: satu pasangan service+container hanya didaftarkan sekali.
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

        return ['rows' => $rows, 'ports' => self::metadataFromRows($rows), 'warnings' => $warnings];
    }

    /**
     * Baris port dari dokumen app **tanpa filesystem**: metadata `host_ports`
     * (bila ada) atau `containers[].ports` state agent. Dipakai saat direktori
     * app belum ada di host dashboard (dry-run).
     *
     * @param array<string,mixed> $app
     * @return array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>
     */
    private static function rowsFromAppPorts(array $app): array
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
     * Tulis override port hasil alokasi + persist metadata (`compose_files`,
     * `host_ports`), lalu kembalikan dokumen deploy dengan `containers` sintetis
     * agar `LocalDeployer` menulis vhost dengan **host port baru**.
     *
     * @param array<int,array<string,mixed>> $rows
     * @param array<int,array<string,mixed>> $ports
     * @param array<string,mixed>            $record (by ref; dipakai jejak)
     * @return array<string,mixed>
     */
    public function writeLocalPorts(string $appId, string $dir, array $rows, array $ports, array &$record): array
    {
        if ($dir === '' || $dir === '/' || !is_dir($dir)) {
            throw new RuntimeException(
                'Direktori app lokal tidak ditemukan (' . $dir . ') — port/vhost tidak bisa disiapkan.'
            );
        }

        $app = $this->apps()->find($appId);
        if ($app === null) {
            throw new RuntimeException('App hilang dari store saat menyiapkan port lokal.');
        }

        $overrides = ComposeOverrides::forApp($app, $dir);
        $written = PortOverrides::write($dir, $rows, $overrides);

        $generated = $overrides->names(PortOverrides::OVERRIDE_FILES);
        $files = [];
        foreach ((array) ($app['compose_files'] ?? []) as $file) {
            $file = (string) $file;
            if ($file !== '' && !in_array($file, $generated, true)) {
                $files[] = $file;
            }
        }
        if ($written) {
            $files = array_merge($files, $generated);
        }
        $files = ComposeSource::orderFiles(array_values(array_unique($files)));

        $updated = $this->apps()->update($appId, static function (array &$row) use ($files, $ports): void {
            $row['compose_files'] = $files;
            if ($ports === []) {
                unset($row['host_ports']);
            } else {
                $row['host_ports'] = $ports;
            }
        });

        $record['steps'][] = [
            'at' => date('c'),
            'stage' => 'ports',
            'message' => 'Host port lokal: ' . ($ports === []
                ? '(tanpa port terpublish)'
                : implode(', ', array_map(
                    static fn (array $port): string => (string) $port['host'] . '→' . (string) $port['container'],
                    $ports
                ))),
        ];

        $deploy = $updated;
        $deploy['containers'] = self::containersFromPorts($ports);

        return $deploy;
    }

    /**
     * Bandingkan `host_ports` rencana dengan port yang **benar-benar**
     * dipublikasikan container (`containers[].ports`). Bila berbeda, metadata
     * diperbarui dari kenyataan dan warning dikembalikan (vhost memakai rencana
     * saat deploy, jadi mungkin perlu ditulis ulang/reload).
     *
     * Hanya dilakukan bila rencana awal tidak kosong — app tanpa metadata port
     * sudah diisi `localState()` dari container aktual.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $state hasil `localState()`
     * @return string|null warning (null = sama/tidak relevan)
     */
    public function syncHostPorts(string $appId, array $app, array $state): ?string
    {
        $planned = self::normalizePortList(is_array($app['host_ports'] ?? null) ? $app['host_ports'] : []);
        if ($planned === []) {
            return null;
        }

        $actual = self::normalizePortList(self::hostPortsFromContainers((array) ($state['containers'] ?? [])));

        // Perbandingan **toleran protokol**: `AppContainers::fromEngineRows()`
        // tidak membawa `Type`, sehingga port UDP aktual tampil tanpa `protocol`.
        // Selama pasangan service+container+host cocok, entri RENCANA (lengkap
        // dengan `protocol`) dipertahankan dan tidak ada warning.
        if (self::portHostPairs($planned) === self::portHostPairs($actual)) {
            return null;
        }

        // Host benar-benar berbeda: ikuti kenyataan, tetapi pertahankan SELURUH
        // protokol rencana untuk pasangan service+container yang sama — satu
        // pasangan sah punya dua entri (`53/tcp` + `53/udp`) pada nomor host
        // yang sama, sementara engine tidak membedakan protokolnya.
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

        $this->apps()->update($appId, static function (array &$row) use ($merged): void {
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
     * Himpunan identitas port `service|container|host` (urut, unik) —
     * pembanding toleran protokol. Duplikat dibuang karena satu pasangan bisa
     * tercatat dua kali (`tcp` + `udp`), sedangkan daftar port aktual selalu
     * di-dedupe per `service+container+host`.
     *
     * @param array<int,array<string,mixed>> $ports
     * @return array<int,string>
     */
    private static function portHostPairs(array $ports): array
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
     * Normalisasi daftar port metadata (buang entri rusak, urut stabil).
     *
     * @param array<int,mixed> $ports
     * @return array<int,array<string,mixed>>
     */
    private static function normalizePortList(array $ports): array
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
     * Ringkasan port untuk warning: `41100→80/tcp, …` (tanpa secret).
     *
     * @param array<int,array<string,mixed>> $ports
     */
    private static function describePorts(array $ports): string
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
     * Container sintetis dari metadata port — hanya dipakai sebagai dokumen
     * deploy agar `LocalDeployer` menulis vhost dengan host port baru. Hasil
     * deploy nyata tetap dibaca dari Engine setelah `up`.
     *
     * @param array<int,array<string,mixed>> $ports
     * @return array<int,array<string,mixed>>
     */
    private static function containersFromPorts(array $ports): array
    {
        $grouped = [];
        foreach ($ports as $port) {
            if (!is_array($port)) {
                continue;
            }
            $service = trim((string) ($port['service'] ?? ''));
            $host = (int) ($port['host'] ?? 0);
            $container = (int) ($port['container'] ?? 0);
            if ($service === '' || $host <= 0 || $container <= 0) {
                continue;
            }
            $grouped[$service][] = ['host' => $host, 'container' => $container];
        }

        $containers = [];
        foreach ($grouped as $service => $list) {
            $first = $list[0];
            $containers[] = [
                'service_name' => (string) $service,
                'container_name' => '',
                'internal_port' => $first['container'],
                'host_port' => $first['host'],
                'ports' => $list,
                'status' => 'unknown',
            ];
        }

        return $containers;
    }

    /**
     * `host_ports` dari `containers[].ports` (bentuk kanonik metadata app) —
     * hanya dipakai bila metadata port kosong.
     *
     * Publik karena dipakai juga {@see LocalizeRollback::localState()}.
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
     * Metadata `host_ports` dari baris port (`protocol` hanya bila bukan tcp —
     * `host` null tetap dicatat, sama dengan `PortOverrides::persistMetadata`).
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private static function metadataFromRows(array $rows): array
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

    private function apps(): AppStore
    {
        return $this->apps ?? new AppStore();
    }
}
