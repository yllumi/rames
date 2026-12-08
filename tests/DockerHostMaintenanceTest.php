<?php
declare(strict_types=1);

namespace Tests;

use app\library\Docker\DockerHostMaintenance;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit test DockerHostMaintenance — logika murni perawatan host Docker:
 * validasi pool, kapasitas/pemakaian subnet, pemilihan network yang aman
 * dihapus, serta merge/validasi `daemon.json`.
 *
 * Tanpa I/O: daemon.json diuji sebagai string, network sebagai array hasil
 * Engine API (atau hasil normalisasi).
 */
class DockerHostMaintenanceTest extends TestCase
{
    // ==================================================================
    // assertPool
    // ==================================================================

    public function testAssertPoolAcceptsValidDefaultPool(): void
    {
        DockerHostMaintenance::assertPool('10.64.0.0/10', 24);
        DockerHostMaintenance::assertPool('10.64.0.0/16', 16);
        DockerHostMaintenance::assertPool('172.20.0.0/24', 28);

        $this->addToAssertionCount(3);
    }

    public function testAssertPoolRejectsNonCidr(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DockerHostMaintenance::assertPool('10.64.0.0', 24);
    }

    public function testAssertPoolRejectsNonNumericCidr(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DockerHostMaintenance::assertPool('pool-utama', 24);
    }

    public function testAssertPoolRejectsOctetAbove255(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DockerHostMaintenance::assertPool('10.64.0.256/10', 24);
    }

    public function testAssertPoolRejectsLeadingZero(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DockerHostMaintenance::assertPool('010.0.0.0/8', 16);
    }

    public function testAssertPoolRejectsHostBits(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('host bit harus nol');
        DockerHostMaintenance::assertPool('10.64.0.1/10', 24);
    }

    public function testAssertPoolRejectsSizeTooSmall(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Pool "10.64.0.0/10" dengan size 15 tidak valid: size harus 16..28 dan tidak lebih kecil dari prefix.'
        );
        DockerHostMaintenance::assertPool('10.64.0.0/10', 15);
    }

    public function testAssertPoolRejectsSizeTooLarge(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DockerHostMaintenance::assertPool('10.64.0.0/10', 29);
    }

    public function testAssertPoolRejectsSizeBelowPrefix(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DockerHostMaintenance::assertPool('10.64.0.0/24', 16);
    }

    public function testAssertPoolRejectsPrefixZero(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DockerHostMaintenance::assertPool('10.64.0.0/0', 24);
    }

    // ==================================================================
    // defaultPools / poolCapacity
    // ==================================================================

    public function testDefaultPoolsIsTargetPoolNotEffectiveEnginePool(): void
    {
        $this->assertSame(
            [['base' => '10.64.0.0/10', 'size' => 24]],
            DockerHostMaintenance::defaultPools()
        );
        $this->assertSame('10.64.0.0/10', DockerHostMaintenance::DEFAULT_POOL_BASE);
        $this->assertSame(24, DockerHostMaintenance::DEFAULT_POOL_SIZE);
        $this->assertSame(['bridge', 'host', 'none'], DockerHostMaintenance::RESERVED_NETWORKS);
    }

    public function testEngineDefaultPoolsHasTwoEntriesAndCapacity32(): void
    {
        $pools = DockerHostMaintenance::engineDefaultPools();

        $this->assertSame([
            ['base' => '172.16.0.0/12', 'size' => 16],
            ['base' => '192.168.0.0/16', 'size' => 20],
        ], $pools);
        $this->assertSame(DockerHostMaintenance::ENGINE_DEFAULT_POOLS, $pools);
        // 2^(16-12) = 16 network + 2^(20-16) = 16 network.
        $this->assertSame(32, DockerHostMaintenance::poolCapacity($pools));
    }

    public function testPoolCapacityOfDefaultPool(): void
    {
        $this->assertSame(16384, DockerHostMaintenance::poolCapacity(
            [['base' => '10.64.0.0/10', 'size' => 24]]
        ));
    }

    public function testPoolCapacitySumsAllPools(): void
    {
        $pools = [
            ['base' => '10.64.0.0/10', 'size' => 24],
            ['base' => '10.128.0.0/16', 'size' => 16],
        ];

        $this->assertSame(16385, DockerHostMaintenance::poolCapacity($pools));
    }

    public function testPoolCapacitySkipsInvalidEntry(): void
    {
        $pools = [
            ['base' => 'bukan-cidr', 'size' => 24],
            ['base' => '10.64.0.0/16', 'size' => 16],
        ];

        $this->assertSame(1, DockerHostMaintenance::poolCapacity($pools));
    }

    // ==================================================================
    // poolUsage
    // ==================================================================

    public function testPoolUsageIgnoresSubnetsOutsidePool(): void
    {
        $networks = [
            ['Id' => 'a', 'Name' => 'a', 'IPAM' => ['Config' => [['Subnet' => '172.20.0.0/16']]]],
            ['Id' => 'b', 'Name' => 'b', 'IPAM' => ['Config' => [['Subnet' => '192.168.96.0/20']]]],
        ];

        $usage = DockerHostMaintenance::poolUsage($networks, DockerHostMaintenance::defaultPools());

        $this->assertSame(16384, $usage['capacity']);
        $this->assertSame(0, $usage['used']);
        $this->assertSame(16384, $usage['free']);
        $this->assertFalse($usage['exhausted']);
        $this->assertSame([['base' => '10.64.0.0/10', 'size' => 24, 'capacity' => 16384, 'used' => 0]], $usage['by_pool']);
    }

    public function testPoolUsageCountsSubnetsInsidePool(): void
    {
        $networks = [
            ['Id' => 'a', 'Name' => 'a', 'IPAM' => ['Config' => [['Subnet' => '10.64.0.0/24']]]],
            ['Id' => 'b', 'Name' => 'b', 'IPAM' => ['Config' => [['Subnet' => '10.70.5.0/24']]]],
            ['Id' => 'c', 'Name' => 'c', 'IPAM' => ['Config' => [['Subnet' => '172.20.0.0/16']]]],
            ['Id' => 'd', 'Name' => 'd', 'IPAM' => ['Config' => []]],
        ];

        $usage = DockerHostMaintenance::poolUsage($networks, DockerHostMaintenance::defaultPools());

        $this->assertSame(2, $usage['used']);
        $this->assertSame(16382, $usage['free']);
        $this->assertFalse($usage['exhausted']);
        $this->assertSame(2, $usage['by_pool'][0]['used']);
        $this->assertSame(16384, $usage['by_pool'][0]['capacity']);
    }

    public function testPoolUsageIsExhaustedWhenFull(): void
    {
        $pools = [['base' => '10.64.0.0/16', 'size' => 16]];
        $networks = [
            ['id' => 'a', 'name' => 'a', 'containers' => 1, 'compose' => true, 'subnet' => '10.64.0.0/24'],
        ];

        $usage = DockerHostMaintenance::poolUsage($networks, $pools);

        $this->assertSame(1, $usage['capacity']);
        $this->assertSame(1, $usage['used']);
        $this->assertSame(0, $usage['free']);
        $this->assertTrue($usage['exhausted']);
    }

    // ==================================================================
    // normalizeNetworkRow
    // ==================================================================

    public function testNormalizeNetworkRowFromEngineApi(): void
    {
        $row = [
            'Id' => 'abc123',
            'Name' => 'myapp_default',
            'Containers' => ['c1' => [], 'c2' => []],
            'Labels' => [
                'com.docker.compose.project' => 'myapp',
                'com.docker.compose.network' => 'default',
            ],
            'IPAM' => [
                'Config' => [
                    ['Subnet' => ''],
                    ['Subnet' => '10.64.0.0/24'],
                ],
            ],
        ];

        $this->assertSame(
            [
                'id' => 'abc123',
                'name' => 'myapp_default',
                'containers' => 2,
                'compose' => true,
                'subnet' => '10.64.0.0/24',
            ],
            DockerHostMaintenance::normalizeNetworkRow($row)
        );
    }

    public function testNormalizeNetworkRowWithoutContainersAndIpam(): void
    {
        $row = [
            'Id' => 'def456',
            'Name' => 'manual_net',
            'Containers' => [],
            'Labels' => [],
        ];

        $this->assertSame(
            [
                'id' => 'def456',
                'name' => 'manual_net',
                'containers' => 0,
                'compose' => false,
                'subnet' => null,
            ],
            DockerHostMaintenance::normalizeNetworkRow($row)
        );
    }

    public function testNormalizeNetworkRowKeepsAlreadyNormalizedRow(): void
    {
        $row = [
            'id' => 'ghi789',
            'name' => 'myapp_default',
            'containers' => 0,
            'compose' => true,
            'subnet' => '10.64.0.0/24',
        ];

        $this->assertSame($row, DockerHostMaintenance::normalizeNetworkRow($row));
    }

    // ==================================================================
    // report
    // ==================================================================

    public function testReportClassifiesPrunableReservedAndExternals(): void
    {
        $networks = [
            [
                'Id' => 'n1',
                'Name' => 'myapp_default',
                'Containers' => [],
                'Labels' => ['com.docker.compose.network' => 'default'],
            ],
            [
                'Id' => 'n2',
                'Name' => 'busy_net',
                'Containers' => ['c1' => []],
                'Labels' => ['com.docker.compose.network' => 'backend'],
            ],
            [
                'Id' => 'n3',
                'Name' => 'bridge',
                'Containers' => [],
                'Labels' => [],
            ],
            [
                'Id' => 'n4',
                'Name' => 'shared_net',
                'Containers' => [],
                'Labels' => ['com.docker.compose.network' => 'shared'],
            ],
        ];

        $report = DockerHostMaintenance::report($networks, null, ['shared_net']);

        $this->assertSame(4, $report['networks']);
        $this->assertSame(['myapp_default'], $report['prunable']);
        $this->assertSame(['bridge', 'shared_net'], $report['reserved']);
        $this->assertFalse($report['daemon']['present']);
        $this->assertFalse($report['daemon']['valid']);
        $this->assertSame([], $report['daemon']['pools']);
    }

    public function testReportAcceptsNormalizedRows(): void
    {
        $networks = [
            [
                'id' => 'n1',
                'name' => 'myapp_default',
                'containers' => 0,
                'compose' => true,
                'subnet' => '172.18.0.0/24',
            ],
        ];

        $report = DockerHostMaintenance::report($networks, '{}');

        $this->assertSame(['myapp_default'], $report['prunable']);
        // `{}` = tanpa default-address-pools → diukur terhadap pool bawaan Engine.
        $this->assertSame('engine', $report['pool']['source']);
        $this->assertSame(32, $report['pool']['capacity']);
        $this->assertSame(1, $report['pool']['used']);
        $this->assertTrue($report['daemon']['present']);
        $this->assertTrue($report['daemon']['valid']);
        $this->assertSame([], $report['daemon']['pools']);
    }

    public function testReportWarnsWhenDaemonMissing(): void
    {
        $report = DockerHostMaintenance::report([], null);

        $this->assertFalse($report['daemon']['present']);
        $this->assertSame('engine', $report['pool']['source']);
        $this->assertSame(32, $report['pool']['capacity']);
        $warnings = implode("\n", $report['warnings']);
        $this->assertStringContainsString('daemon.json tidak ditemukan', $warnings);
        $this->assertStringContainsString('belum menyetel default-address-pools', $warnings);
        $this->assertStringContainsString('pool bawaan (32 network)', $warnings);
    }

    public function testReportWarnsWhenDaemonInvalid(): void
    {
        $report = DockerHostMaintenance::report([], '{"default-address-pools":');

        $this->assertTrue($report['daemon']['present']);
        $this->assertFalse($report['daemon']['valid']);
        $this->assertSame([], $report['daemon']['pools']);
        $this->assertStringContainsString('daemon.json tidak valid', implode("\n", $report['warnings']));
    }

    public function testReportReadsDaemonPoolsWhenValid(): void
    {
        $json = '{"default-address-pools":[{"base":"10.64.0.0/10","size":24}]}';

        $report = DockerHostMaintenance::report([], $json);

        $this->assertTrue($report['daemon']['valid']);
        $this->assertSame([['base' => '10.64.0.0/10', 'size' => 24]], $report['daemon']['pools']);
        $this->assertSame('daemon', $report['pool']['source']);
        $this->assertSame(16384, $report['pool']['capacity']);
        $this->assertStringNotContainsString('tidak valid', implode("\n", $report['warnings']));
        $this->assertStringNotContainsString(
            'belum menyetel default-address-pools',
            implode("\n", $report['warnings']),
            'pool dari daemon.json tidak boleh diberi warning "belum menyetel"'
        );
    }

    public function testReportMeasuresUsageAgainstDaemonPools(): void
    {
        $json = '{"default-address-pools":[{"base":"10.64.0.0/16","size":16}]}';
        $networks = [
            ['id' => 'n1', 'name' => 'myapp_default', 'containers' => 0, 'compose' => true, 'subnet' => '10.64.0.0/24'],
            // Network di luar pool daemon tidak boleh ikut dihitung.
            ['id' => 'n2', 'name' => 'legacy_net', 'containers' => 0, 'compose' => false, 'subnet' => '172.20.0.0/16'],
        ];

        $report = DockerHostMaintenance::report($networks, $json);

        $this->assertSame('daemon', $report['pool']['source']);
        $this->assertSame(1, $report['pool']['capacity']);
        $this->assertSame(1, $report['pool']['used']);
        $this->assertTrue($report['pool']['exhausted']);
        $this->assertSame('10.64.0.0/16', $report['pool']['by_pool'][0]['base']);
    }

    public function testReportUsesEngineDefaultPoolWhenDaemonHasNoPools(): void
    {
        $networks = self::engineDefaultPoolNetworks();

        $report = DockerHostMaintenance::report($networks, '{}');

        $this->assertSame('engine', $report['pool']['source']);
        $this->assertSame(32, $report['pool']['capacity']);
        $this->assertSame(32, $report['pool']['used']);
        $this->assertSame(0, $report['pool']['free']);
        $this->assertTrue($report['pool']['exhausted']);
        $warnings = implode("\n", $report['warnings']);
        $this->assertStringContainsString('Pool alamat Docker habis', $warnings);
        $this->assertStringContainsString('32 dari 32 subnet terpakai', $warnings);
        $this->assertStringContainsString('belum menyetel default-address-pools', $warnings);
    }

    public function testReportCountsEngineDefaultPoolSubnetsOnlyWhenDaemonHasNoPools(): void
    {
        // Host bermasalah: daemon.json belum disetel, network menumpuk di
        // 172.x/192.168.x (pool bawaan Engine), bukan di pool target 10.64/10.
        $networks = self::engineDefaultPoolNetworks();

        $report = DockerHostMaintenance::report($networks, '{}');
        $this->assertTrue($report['pool']['exhausted']);

        $daemonJson = '{"default-address-pools":[{"base":"10.64.0.0/10","size":24}]}';
        $withTarget = DockerHostMaintenance::report($networks, $daemonJson);
        $this->assertSame('daemon', $withTarget['pool']['source']);
        $this->assertSame(16384, $withTarget['pool']['capacity']);
        $this->assertSame(0, $withTarget['pool']['used'], 'network 172.x/192.168.x di luar pool daemon');
        $this->assertFalse($withTarget['pool']['exhausted']);

        // Network di dalam pool daemon tetap dihitung.
        $networks[] = [
            'id' => 'inside',
            'name' => 'inside_net',
            'containers' => 1,
            'compose' => false,
            'subnet' => '10.64.0.0/24',
        ];
        $withInside = DockerHostMaintenance::report($networks, $daemonJson);
        $this->assertSame(1, $withInside['pool']['used']);
        $this->assertSame(1, $withInside['pool']['by_pool'][0]['used']);
    }

    public function testReportWarnsWhenPoolExhausted(): void
    {
        // 64 x 256 subnet /24 memenuhi seluruh pool daemon 10.64.0.0/10 (16384 subnet).
        $networks = [];
        for ($second = 64; $second < 128; $second++) {
            for ($third = 0; $third < 256; $third++) {
                $networks[] = [
                    'id' => $second . '.' . $third,
                    'name' => 'net_' . $second . '_' . $third,
                    'containers' => 0,
                    'compose' => false,
                    'subnet' => '10.' . $second . '.' . $third . '.0/24',
                ];
            }
        }
        $this->assertCount(16384, $networks);

        $report = DockerHostMaintenance::report(
            $networks,
            '{"default-address-pools":[{"base":"10.64.0.0/10","size":24}]}'
        );

        $this->assertSame('daemon', $report['pool']['source']);
        $this->assertTrue($report['pool']['exhausted']);
        $this->assertSame(0, $report['pool']['free']);
        $warnings = implode("\n", $report['warnings']);
        $this->assertStringContainsString('Pool alamat Docker habis', $warnings);
        $this->assertStringContainsString('tidak ada network compose tanpa container', $warnings);
    }

    public function testReportWarnsOnOverlapWithTargetPoolOnly(): void
    {
        // Network di pool bawaan Engine (172.20.0.0/16) TIDAK boleh memicu
        // peringatan tumpang tindih: peringatan hanya untuk pool TARGET, karena
        // itulah range yang akan dipasang `expand()`.
        $engineRange = [
            [
                'id' => 'n1',
                'name' => 'legacy_default',
                'containers' => 1,
                'compose' => true,
                'subnet' => '172.20.0.0/16',
            ],
        ];

        $report = DockerHostMaintenance::report($engineRange, '{}');
        $this->assertSame('engine', $report['pool']['source']);
        $this->assertSame(1, $report['pool']['used']);
        $this->assertStringNotContainsString('tumpang tindih', implode("\n", $report['warnings']));

        // Subnet di dalam pool TARGET (10.64.0.0/10) ⇒ peringatan muncul.
        $targetRange = [
            [
                'id' => 'n2',
                'name' => 'sisa_lama',
                'containers' => 0,
                'compose' => true,
                'subnet' => '10.70.1.0/24',
            ],
        ];

        $report = DockerHostMaintenance::report($targetRange, '{}');
        $this->assertStringContainsString('tumpang tindih', implode("\n", $report['warnings']));
    }

    // ==================================================================
    // mergeDaemon
    // ==================================================================

    public function testMergeDaemonKeepsOtherKeys(): void
    {
        $current = json_encode([
            'dns' => ['1.1.1.1', '8.8.8.8'],
            'log-driver' => 'json-file',
            'custom-flag' => ['nested' => true],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $pools = [['base' => '10.64.0.0/10', 'size' => 24]];
        $merged = DockerHostMaintenance::mergeDaemon((string) $current, $pools);

        $decoded = json_decode($merged, true);
        $this->assertIsArray($decoded);
        $this->assertSame(['1.1.1.1', '8.8.8.8'], $decoded['dns']);
        $this->assertSame('json-file', $decoded['log-driver']);
        $this->assertSame(['nested' => true], $decoded['custom-flag']);
        $this->assertSame($pools, $decoded['default-address-pools']);
        $this->assertStringEndsWith("\n", $merged);
    }

    public function testMergeDaemonReplacesExistingPools(): void
    {
        $current = '{"default-address-pools":[{"base":"172.30.0.0/16","size":24}]}';
        $pools = [['base' => '10.64.0.0/10', 'size' => 24]];

        $decoded = json_decode(DockerHostMaintenance::mergeDaemon($current, $pools), true);

        $this->assertSame($pools, $decoded['default-address-pools']);
    }

    public function testMergeDaemonRejectsBrokenJson(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Isi daemon.json tidak valid: harus objek JSON.');

        DockerHostMaintenance::mergeDaemon('{rusak', [['base' => '10.64.0.0/10', 'size' => 24]]);
    }

    public function testMergeDaemonRejectsJsonArrayRoot(): void
    {
        $this->expectException(RuntimeException::class);

        DockerHostMaintenance::mergeDaemon('[1,2,3]', [['base' => '10.64.0.0/10', 'size' => 24]]);
    }

    public function testMergeDaemonTreatsEmptyStringAsEmptyObject(): void
    {
        $pools = [['base' => '10.64.0.0/10', 'size' => 24]];

        $merged = DockerHostMaintenance::mergeDaemon('', $pools);
        $decoded = json_decode($merged, true);

        $this->assertSame(['default-address-pools' => $pools], $decoded);
    }

    public function testMergeDaemonValidatesPools(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DockerHostMaintenance::mergeDaemon('{}', [['base' => '10.64.0.1/10', 'size' => 24]]);
    }

    // ==================================================================
    // validateDaemon
    // ==================================================================

    public function testValidateDaemonAcceptsValidContent(): void
    {
        $json = '{"dns":["1.1.1.1"],"default-address-pools":[{"base":"10.64.0.0/10","size":24}]}';

        $this->assertSame(['ok' => true, 'error' => null], DockerHostMaintenance::validateDaemon($json));
    }

    public function testValidateDaemonAcceptsContentWithoutPools(): void
    {
        $this->assertSame(['ok' => true, 'error' => null], DockerHostMaintenance::validateDaemon('{"dns":["1.1.1.1"]}'));
        $this->assertSame(['ok' => true, 'error' => null], DockerHostMaintenance::validateDaemon('{}'));
    }

    public function testValidateDaemonRejectsInvalidJson(): void
    {
        $result = DockerHostMaintenance::validateDaemon('{rusak');

        $this->assertFalse($result['ok']);
        $this->assertNotNull($result['error']);
    }

    public function testValidateDaemonRejectsInvalidPoolEntry(): void
    {
        $json = '{"default-address-pools":[{"base":"10.64.0.1/10","size":24}]}';
        $result = DockerHostMaintenance::validateDaemon($json);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('default-address-pools[0]', (string) $result['error']);
        $this->assertStringContainsString('host bit harus nol', (string) $result['error']);
    }

    public function testValidateDaemonRejectsNonArrayPools(): void
    {
        $result = DockerHostMaintenance::validateDaemon('{"default-address-pools":"10.64.0.0/10"}');

        $this->assertFalse($result['ok']);
        $this->assertSame('default-address-pools harus array.', $result['error']);
    }

    // ==================================================================
    // statusPath
    // ==================================================================

    public function testStatusPathUsesServerIdAndDir(): void
    {
        $this->assertSame(
            '/tmp/host-status/prod-1.json',
            DockerHostMaintenance::statusPath('prod-1', '/tmp/host-status')
        );
        $this->assertSame(
            '/tmp/host-status/prod-1.json',
            DockerHostMaintenance::statusPath('prod-1', '/tmp/host-status/')
        );
    }

    public function testStatusPathSanitizesUnsafeId(): void
    {
        $this->assertSame(
            '/tmp/host-status/local.json',
            DockerHostMaintenance::statusPath('../../etc/passwd', '/tmp/host-status')
        );
        $this->assertSame(
            '/tmp/host-status/local.json',
            DockerHostMaintenance::statusPath('', '/tmp/host-status')
        );
    }

    public function testStatusPathDefaultsToRuntimeDirectory(): void
    {
        $path = DockerHostMaintenance::statusPath('prod-1');

        $this->assertStringEndsWith('/prod-1.json', $path);
        $this->assertStringContainsString('docker-host', $path);
    }

    // ==================================================================
    // helper
    // ==================================================================

    /**
     * 32 network yang mengisi seluruh pool bawaan Engine: 16 x /16 di
     * 172.16.0.0/12 + 16 x /16 di 192.168.0.0/16.
     *
     * @return list<array{id:string,name:string,containers:int,compose:bool,subnet:string}>
     */
    private static function engineDefaultPoolNetworks(): array
    {
        $networks = [];
        for ($i = 0; $i < 16; $i++) {
            $networks[] = [
                'id' => 'n172-' . $i,
                'name' => 'net_172_' . $i,
                'containers' => 0,
                'compose' => false,
                'subnet' => sprintf('172.%d.0.0/16', 16 + $i),
            ];
            $networks[] = [
                'id' => 'n192-' . $i,
                'name' => 'net_192_' . $i,
                'containers' => 0,
                'compose' => false,
                'subnet' => sprintf('192.168.%d.0/16', $i * 16),
            ];
        }

        return $networks;
    }
}
