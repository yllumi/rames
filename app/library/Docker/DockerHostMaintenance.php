<?php
declare(strict_types=1);

namespace app\library\Docker;

use InvalidArgumentException;
use RuntimeException;

/**
 * Logika murni perawatan host Docker: hitung pemakaian pool alamat
 * (`default-address-pools`), pilih network yang aman dihapus, dan merge
 * `/etc/docker/daemon.json`.
 *
 * Latar: `docker compose up` gagal dengan
 * `all predefined address pools have been fully subnetted` ketika pool alamat
 * Docker habis. Dashboard memakai kelas ini untuk memeriksa kondisi host tanpa
 * I/O; pembacaan Engine API / filesystem dilakukan pemanggil.
 *
 * Stateless (murni statik, tanpa I/O) — aman untuk worker Webman persistent.
 *
 * Pengukuran pemakaian memakai pool **efektif** (isi `default-address-pools`
 * `daemon.json`, atau `engineDefaultPools()` bila daemon tidak menyetelnya) —
 * bukan pool target Rames yang baru berlaku setelah `expand()`.
 */
final class DockerHostMaintenance
{
    /** Base pool **TARGET** Rames (dipasang saat memperbesar), bukan pool efektif Engine. */
    public const DEFAULT_POOL_BASE = '10.64.0.0/10';

    /** Ukuran subnet per network pada pool TARGET Rames. */
    public const DEFAULT_POOL_SIZE = 24;

    /**
     * Pool alamat bawaan Docker Engine bila `daemon.json` **tidak** menyetel
     * `default-address-pools` (perilaku legacy dockerd).
     *
     * `172.16.0.0/12` size 16 ⇒ 16 network dan `192.168.0.0/16` size 20 ⇒ 16
     * network, total **32** network. `172.17.0.0/16` berada di dalam blok
     * pertama tetapi dipakai bridge default sehingga tidak tersedia untuk
     * network baru.
     */
    public const ENGINE_DEFAULT_POOLS = [
        ['base' => '172.16.0.0/12', 'size' => 16],
        ['base' => '192.168.0.0/16', 'size' => 20],
    ];

    /** Network bawaan Docker yang tidak dibuat compose dan tidak boleh dihapus. */
    public const RESERVED_NETWORKS = ['bridge', 'host', 'none'];

    /** IPv4 CIDR ketat: oktet 0-255 tanpa leading zero, prefix 1-32. */
    private const CIDR_PATTERN = '/^(?:(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9][0-9]|[0-9])\.){3}'
        . '(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9][0-9]|[0-9])'
        . '\/(3[0-2]|[12][0-9]|[1-9])$/';

    /** Batas eksponen aman agar tidak overflow (2^30 masih jauh di bawah PHP_INT_MAX). */
    private const MAX_POOL_EXPONENT = 30;

    /**
     * Pool **TARGET** Rames yang dipasang saat memperbesar pool
     * (`expand()`/`mergeDaemon()`). **BUKAN** pool yang berlaku saat
     * pengukuran: `report()` memakai pool dari `daemon.json`, dan bila daemon
     * tidak menyetelnya memakai `engineDefaultPools()`.
     *
     * @return array<int,array{base:string,size:int}>
     */
    public static function defaultPools(): array
    {
        return [
            ['base' => self::DEFAULT_POOL_BASE, 'size' => self::DEFAULT_POOL_SIZE],
        ];
    }

    /**
     * Pool yang **benar-benar berlaku** bila `daemon.json` tidak menyetel
     * `default-address-pools` — dasar pengukuran `poolUsage()` di `report()`.
     *
     * @return array<int,array{base:string,size:int}>
     */
    public static function engineDefaultPools(): array
    {
        return self::ENGINE_DEFAULT_POOLS;
    }

    /**
     * Validasi ketat satu entri pool (CIDR IPv4 + ukuran subnet).
     *
     * @throws InvalidArgumentException Base bukan CIDR, host bit terpasang, atau size di luar 16..28.
     */
    public static function assertPool(string $base, int $size): void
    {
        if (preg_match(self::CIDR_PATTERN, $base, $matches) !== 1) {
            throw new InvalidArgumentException(
                sprintf(
                    'Pool "%s" tidak valid: base harus IPv4 CIDR (contoh 10.64.0.0/10) tanpa leading zero.',
                    $base
                )
            );
        }

        $prefix = (int) $matches[1];
        $long = ip2long(self::addressOf($base));
        if ($long === false) {
            throw new InvalidArgumentException(
                sprintf('Pool "%s" tidak valid: base harus IPv4 CIDR (contoh 10.64.0.0/10).', $base)
            );
        }

        $mask = (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;
        if (($long & $mask) !== $long) {
            throw new InvalidArgumentException(
                sprintf(
                    'Pool "%s" tidak valid: host bit harus nol (gunakan alamat network, bukan alamat host).',
                    $base
                )
            );
        }

        if ($size < 16 || $size > 28 || $size < $prefix) {
            throw new InvalidArgumentException(
                sprintf(
                    'Pool "%s" dengan size %d tidak valid: size harus 16..28 dan tidak lebih kecil dari prefix.',
                    $base,
                    $size
                )
            );
        }
    }

    /**
     * Total kapasitas subnet dari daftar pool (Σ 2^(size-prefix)).
     *
     * Entri dengan base tidak valid dilewati. Eksponen dibatasi
     * `MAX_POOL_EXPONENT` agar tidak pernah overflow.
     *
     * @param array<int,array{base?:string,size?:int}> $pools
     */
    public static function poolCapacity(array $pools): int
    {
        $capacity = 0;
        foreach ($pools as $pool) {
            $diff = self::poolExponent($pool);
            if ($diff === null) {
                continue;
            }
            $capacity += (int) (2 ** $diff);
        }

        return $capacity;
    }

    /**
     * Pemakaian pool: jumlah network yang subnet-nya berada di dalam tiap pool.
     *
     * @param array<int,array<string,mixed>> $networks Baris mentah Engine API atau hasil `normalizeNetworkRow()`.
     * @param array<int,array{base?:string,size?:int}> $pools
     * @return array{capacity:int,used:int,free:int,exhausted:bool,by_pool:array<int,array{base:string,size:int,capacity:int,used:int}>}
     */
    public static function poolUsage(array $networks, array $pools): array
    {
        $subnets = [];
        foreach ($networks as $network) {
            if (!is_array($network)) {
                continue;
            }
            $subnet = self::subnetOf($network);
            if ($subnet === null) {
                continue;
            }
            $parsed = self::parseCidr($subnet);
            if ($parsed !== null) {
                $subnets[] = $parsed;
            }
        }

        $byPool = [];
        $capacity = 0;
        $used = 0;
        foreach ($pools as $pool) {
            if (!is_array($pool)) {
                continue;
            }
            $base = (string) ($pool['base'] ?? '');
            $size = (int) ($pool['size'] ?? 0);
            $poolCidr = self::parseCidr($base);
            $diff = self::poolExponent($pool);
            if ($poolCidr === null || $diff === null) {
                continue;
            }

            $poolCapacity = (int) (2 ** $diff);
            $poolUsed = 0;
            foreach ($subnets as $subnet) {
                if (self::containsAddress($poolCidr, $subnet['network'])) {
                    $poolUsed++;
                }
            }

            $capacity += $poolCapacity;
            $used += $poolUsed;
            $byPool[] = [
                'base' => $base,
                'size' => $size,
                'capacity' => $poolCapacity,
                'used' => $poolUsed,
            ];
        }

        return [
            'capacity' => $capacity,
            'used' => $used,
            'free' => max(0, $capacity - $used),
            'exhausted' => $capacity > 0 && $used >= $capacity,
            'by_pool' => $byPool,
        ];
    }

    /**
     * Normalisasi baris Engine API `GET /networks` menjadi bentuk ringkas.
     *
     * Juga menerima baris yang sudah dinormalisasi (kunci `id`/`compose`/`subnet`).
     *
     * @param array<string,mixed> $raw
     * @return array{id:string,name:string,containers:int,compose:bool,subnet:?string}
     */
    public static function normalizeNetworkRow(array $raw): array
    {
        $id = (string) ($raw['Id'] ?? $raw['id'] ?? '');
        $name = (string) ($raw['Name'] ?? $raw['name'] ?? '');

        if (array_key_exists('compose', $raw)) {
            $compose = (bool) $raw['compose'];
        } else {
            $labels = $raw['Labels'] ?? null;
            $compose = is_array($labels) && array_key_exists('com.docker.compose.network', $labels);
        }

        $containers = 0;
        if (array_key_exists('Containers', $raw)) {
            $rawContainers = $raw['Containers'];
            if (is_array($rawContainers)) {
                $containers = count($rawContainers);
            } elseif (is_numeric($rawContainers)) {
                $containers = (int) $rawContainers;
            }
        } elseif (isset($raw['containers']) && is_numeric($raw['containers'])) {
            $containers = (int) $raw['containers'];
        }

        if (array_key_exists('subnet', $raw)) {
            $value = $raw['subnet'];
            $subnet = is_string($value) && trim($value) !== '' ? trim($value) : null;
        } else {
            $subnet = self::firstSubnet($raw);
        }

        return [
            'id' => $id,
            'name' => $name,
            'containers' => $containers,
            'compose' => $compose,
            'subnet' => $subnet,
        ];
    }

    /**
     * Laporan kondisi host: network yang aman dihapus, kapasitas pool, dan
     * validitas `daemon.json`.
     *
     * Network prunable = tanpa container + dibuat compose + bukan network
     * reserved + tidak dirujuk sebagai external. Menghapusnya aman karena
     * network buatan compose dibuat ulang saat `docker compose up`.
     *
     * @param array<int,array<string,mixed>> $networks
     * @param array<int,string> $referencedExternals Nama network external yang dirujuk app.
     * @return array{
     *     networks:int,
     *     prunable:list<string>,
     *     reserved:list<string>,
     *     pool:array{capacity:int,used:int,free:int,exhausted:bool,by_pool:list<array{base:string,size:int,capacity:int,used:int}>,source:'daemon'|'engine'},
     *     daemon:array{present:bool,valid:bool,pools:list<array{base:string,size:int}>},
     *     warnings:list<string>
     * }
     */
    public static function report(array $networks, ?string $daemonJson, array $referencedExternals = []): array
    {
        $normalized = [];
        foreach ($networks as $network) {
            if (is_array($network)) {
                $normalized[] = self::normalizeNetworkRow($network);
            }
        }

        $present = $daemonJson !== null;
        $validation = $present ? self::validateDaemon((string) $daemonJson) : ['ok' => false, 'error' => null];
        $daemonPools = [];
        if ($present && $validation['ok']) {
            $daemonPools = self::daemonPools((string) $daemonJson);
        }

        // Pool EFEKTIF = pool yang benar-benar dipakai Docker saat ini: isi
        // `default-address-pools` bila ada, selain itu pool bawaan Engine.
        // Pool target Rames (defaultPools()) baru berlaku SETELAH expand,
        // sehingga TIDAK boleh dipakai mengukur host yang sedang bermasalah.
        $poolSource = $daemonPools !== [] ? 'daemon' : 'engine';
        $pools = $poolSource === 'daemon' ? $daemonPools : self::engineDefaultPools();
        $pool = self::poolUsage($normalized, $pools);
        $pool['source'] = $poolSource;

        $externals = [];
        foreach ($referencedExternals as $external) {
            if (is_string($external) && $external !== '') {
                $externals[$external] = true;
            }
        }

        $prunable = [];
        $reserved = [];
        foreach ($normalized as $network) {
            if ($network['name'] === '' || $network['containers'] !== 0) {
                continue;
            }
            $name = $network['name'];
            $removable = $network['compose']
                && !in_array($name, self::RESERVED_NETWORKS, true)
                && !isset($externals[$name]);
            if ($removable) {
                $prunable[] = $name;
            } else {
                $reserved[] = $name;
            }
        }
        $prunable = array_values(array_unique($prunable));
        $reserved = array_values(array_unique($reserved));
        sort($prunable, SORT_STRING);
        sort($reserved, SORT_STRING);

        $warnings = [];
        if ($pool['exhausted']) {
            $warnings[] = sprintf(
                'Pool alamat Docker habis: %d dari %d subnet terpakai; `docker compose up` akan gagal membuat network baru.',
                $pool['used'],
                $pool['capacity']
            );
        }
        if (!$present) {
            $warnings[] = 'daemon.json tidak ditemukan; atur default-address-pools agar pool alamat Docker dapat diperbesar.';
        } elseif (!$validation['ok']) {
            $warnings[] = 'daemon.json tidak valid: ' . (string) ($validation['error'] ?? 'tidak diketahui');
        }
        if ($poolSource === 'engine' && (!$present || $validation['ok'])) {
            $warnings[] = sprintf(
                'daemon.json belum menyetel default-address-pools; Docker memakai pool bawaan (%d network).',
                self::poolCapacity($pools)
            );
        }
        if ($pool['exhausted'] && $prunable === []) {
            $warnings[] = 'Pool alamat habis tetapi tidak ada network compose tanpa container yang bisa dihapus.';
        }

        // Peringatan tumpang tindih merujuk pool TARGET (yang akan dipasang
        // `expand()`): bila subnet network yang ada sudah memakai range itu,
        // memasang pool tersebut akan membuat Docker menolak/mengacak alokasi.
        // Pool efektif sengaja TIDAK dipakai di sini — pada host tanpa
        // `daemon.json`, network 172.x/192.168.x memang berada di pool bawaan
        // Engine, jadi memakainya akan memunculkan peringatan palsu.
        $overlapping = [];
        $overlapBases = [];
        foreach (self::defaultPools() as $poolEntry) {
            if (!is_array($poolEntry)) {
                continue;
            }
            $base = (string) ($poolEntry['base'] ?? '');
            $poolCidr = self::parseCidr($base);
            if ($poolCidr === null) {
                continue;
            }
            $overlapBases[] = $base;
            foreach ($normalized as $network) {
                if ($network['subnet'] === null) {
                    continue;
                }
                $parsed = self::parseCidr($network['subnet']);
                if ($parsed !== null && self::overlaps($poolCidr, $parsed)) {
                    $overlapping[$network['subnet']] = true;
                }
            }
        }
        if ($overlapBases !== [] && $overlapping !== []) {
            $warnings[] = sprintf(
                'Pool alamat %s tumpang tindih dengan subnet network yang ada (%s).',
                implode(', ', $overlapBases),
                implode(', ', array_keys($overlapping))
            );
        }

        return [
            'networks' => count($networks),
            'prunable' => $prunable,
            'reserved' => $reserved,
            'pool' => $pool,
            'daemon' => [
                'present' => $present,
                'valid' => $present && $validation['ok'],
                'pools' => $daemonPools,
            ],
            'warnings' => $warnings,
        ];
    }

    /**
     * Merge `default-address-pools` ke isi `daemon.json` tanpa membuang kunci lain.
     *
     * @param array<int,array{base?:string,size?:int}> $pools
     * @throws RuntimeException Isi bukan objek JSON.
     * @throws InvalidArgumentException Entri pool tidak valid.
     */
    public static function mergeDaemon(string $currentJson, array $pools): string
    {
        $trimmed = trim($currentJson);
        $data = [];
        if ($trimmed !== '' && $trimmed !== 'null') {
            $decoded = json_decode($trimmed, true);
            if (!self::isJsonObject($decoded)) {
                throw new RuntimeException('Isi daemon.json tidak valid: harus objek JSON.');
            }
            $data = $decoded;
        }

        $normalized = [];
        foreach ($pools as $pool) {
            if (!is_array($pool)) {
                throw new InvalidArgumentException('Entri pool harus objek {base, size}.');
            }
            $base = (string) ($pool['base'] ?? '');
            $size = (int) ($pool['size'] ?? 0);
            self::assertPool($base, $size);
            $normalized[] = ['base' => $base, 'size' => $size];
        }

        $data['default-address-pools'] = $normalized;

        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * Validasi `daemon.json` sebatas bentuk objek dan `default-address-pools`.
     *
     * @return array{ok:bool,error:?string}
     */
    public static function validateDaemon(string $json): array
    {
        $trimmed = trim($json);
        $data = [];
        if ($trimmed !== '' && $trimmed !== 'null') {
            $decoded = json_decode($trimmed, true);
            if (!self::isJsonObject($decoded)) {
                return ['ok' => false, 'error' => 'Isi daemon.json harus objek JSON.'];
            }
            $data = $decoded;
        }

        if (!array_key_exists('default-address-pools', $data)) {
            return ['ok' => true, 'error' => null];
        }

        $pools = $data['default-address-pools'];
        if (!is_array($pools)) {
            return ['ok' => false, 'error' => 'default-address-pools harus array.'];
        }

        foreach (array_values($pools) as $index => $pool) {
            if (!is_array($pool)) {
                return [
                    'ok' => false,
                    'error' => sprintf('default-address-pools[%d] harus objek {base, size}.', $index),
                ];
            }
            $base = (string) ($pool['base'] ?? '');
            $size = (int) ($pool['size'] ?? 0);
            try {
                self::assertPool($base, $size);
            } catch (InvalidArgumentException $exception) {
                return [
                    'ok' => false,
                    'error' => sprintf('default-address-pools[%d]: %s', $index, $exception->getMessage()),
                ];
            }
        }

        return ['ok' => true, 'error' => null];
    }

    /**
     * Path status host: `runtime/docker-host/<server-id>.json`.
     *
     * Server id disanitasi; id tidak aman jatuh ke `local`.
     */
    public static function statusPath(string $serverId, ?string $dir = null): string
    {
        $id = preg_match('/^[a-z0-9_-]{1,64}$/i', $serverId) === 1 ? $serverId : 'local';

        if ($dir === null) {
            $dir = function_exists('runtime_path')
                ? (string) runtime_path('docker-host')
                : sys_get_temp_dir() . '/rames-runtime/docker-host';
        }

        return rtrim($dir, '/') . '/' . $id . '.json';
    }

    /** Eksponen kapasitas pool (size - prefix), dibatasi agar aman; null bila tidak valid. */
    private static function poolExponent(array $pool): ?int
    {
        $base = (string) ($pool['base'] ?? '');
        $size = (int) ($pool['size'] ?? 0);
        $parsed = self::parseCidr($base);
        if ($parsed === null) {
            return null;
        }

        $diff = $size - $parsed['prefix'];
        if ($diff < 0) {
            return null;
        }

        return min($diff, self::MAX_POOL_EXPONENT);
    }

    /** @return array{network:int,prefix:int}|null */
    private static function parseCidr(string $cidr): ?array
    {
        if (preg_match(self::CIDR_PATTERN, $cidr, $matches) !== 1) {
            return null;
        }

        $long = ip2long(self::addressOf($cidr));
        if ($long === false) {
            return null;
        }

        return ['network' => $long, 'prefix' => (int) $matches[1]];
    }

    /** Bagian alamat dari CIDR (tanpa `/prefix`) untuk `ip2long()`. */
    private static function addressOf(string $cidr): string
    {
        $pos = strpos($cidr, '/');

        return $pos === false ? $cidr : substr($cidr, 0, $pos);
    }

    /** @param array{network:int,prefix:int} $cidr */
    private static function containsAddress(array $cidr, int $address): bool
    {
        $mask = (0xFFFFFFFF << (32 - $cidr['prefix'])) & 0xFFFFFFFF;

        return ($address & $mask) === $cidr['network'];
    }

    /** @param array{network:int,prefix:int} $a @param array{network:int,prefix:int} $b */
    private static function overlaps(array $a, array $b): bool
    {
        $aEnd = $a['network'] + ((int) (2 ** (32 - $a['prefix'])) - 1);
        $bEnd = $b['network'] + ((int) (2 ** (32 - $b['prefix'])) - 1);

        return $a['network'] <= $bEnd && $b['network'] <= $aEnd;
    }

    /** Subnet dari baris mentah (IPAM) atau baris hasil normalisasi. */
    private static function subnetOf(array $row): ?string
    {
        if (array_key_exists('subnet', $row)) {
            $value = $row['subnet'];

            return is_string($value) && trim($value) !== '' ? trim($value) : null;
        }

        return self::firstSubnet($row);
    }

    /** Subnet pertama yang terisi dari `IPAM.Config[].Subnet`. */
    private static function firstSubnet(array $raw): ?string
    {
        $ipam = $raw['IPAM'] ?? null;
        if (!is_array($ipam)) {
            return null;
        }
        $configs = $ipam['Config'] ?? null;
        if (!is_array($configs)) {
            return null;
        }

        foreach ($configs as $config) {
            if (!is_array($config)) {
                continue;
            }
            $subnet = $config['Subnet'] ?? null;
            if (is_string($subnet) && trim($subnet) !== '') {
                return trim($subnet);
            }
        }

        return null;
    }

    /** Objek JSON = array asosiatif, atau array kosong (mewakili `{}`). */
    private static function isJsonObject(mixed $data): bool
    {
        if (!is_array($data)) {
            return false;
        }

        return $data === [] || !array_is_list($data);
    }

    /**
     * Pool dari `daemon.json` yang sudah lolos validasi.
     *
     * @return list<array{base:string,size:int}>
     */
    private static function daemonPools(string $json): array
    {
        $data = json_decode(trim($json), true);
        if (!is_array($data)) {
            return [];
        }
        $pools = $data['default-address-pools'] ?? null;
        if (!is_array($pools)) {
            return [];
        }

        $result = [];
        foreach ($pools as $pool) {
            if (!is_array($pool)) {
                continue;
            }
            $result[] = [
                'base' => (string) ($pool['base'] ?? ''),
                'size' => (int) ($pool['size'] ?? 0),
            ];
        }

        return $result;
    }
}
