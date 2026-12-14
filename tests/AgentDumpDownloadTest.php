<?php
declare(strict_types=1);

namespace Tests;

use app\controller\AgentJobController;
use app\library\Agent\AgentClient;
use app\library\Agent\AgentError;
use app\library\Agent\TlsPinMaterializer;
use app\library\Backup\BackupCatalog;
use app\library\Backup\BackupJobRunner;
use app\library\Backup\BackupReport;
use app\library\Backup\BackupRunLock;
use app\library\Backup\BackupSelection;
use app\library\Backup\DumpRunner;
use app\library\Backup\DumpStaging;
use app\library\Backup\VolumeBackupService;
use app\library\Backup\VolumeStateGuard;
use app\library\Db\DbContainerDetector;
use app\library\Db\DbDump;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\EnvManager;
use app\library\Docker\DockerClient;
use app\library\Storage\AppStore;
use app\library\Support\ProcessRunner;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as Psr7Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use support\Request;
use Tests\Support\SqliteFixture;
use Webman\Config;
use Webman\Http\Response;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/** Handler Guzzle tiruan yang melayani respons **mentah** (bukan JSON). */
final class AgentDumpDownloadFakeHandler
{
    /** @var array<int,array{method:string,path:string,query:string}> */
    public array $calls = [];

    /** @var list<Psr7Response|\Throwable> */
    private array $queue = [];

    /**
     * @param array<string,string> $headers
     */
    public function reply(int $status, string $body, array $headers = []): self
    {
        $this->queue[] = new Psr7Response($status, $headers, $body);

        return $this;
    }

    public function __invoke(object $request, array $options): mixed
    {
        if ($this->queue === []) {
            throw new RuntimeException('AgentDumpDownloadFakeHandler: antrean respons habis');
        }

        /** @var \Psr\Http\Message\RequestInterface $request */
        $this->calls[] = [
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
            'query' => $request->getUri()->getQuery(),
        ];

        $next = array_shift($this->queue);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return Create::promiseFor($next);
    }
}

/** `DumpRunner` tiruan: menulis berkas ke staging temp & melewati Engine. */
final class AgentDumpDownloadFakeDumper extends DumpRunner
{
    public function __construct(private readonly string $root)
    {
    }

    public function stagingRoot(): string
    {
        return $this->root;
    }

    public function cleanup(?string $dir = null): void
    {
    }

    public function dump(string $project, array $app, string $container, string $timestamp): array
    {
        $dir = rtrim($this->root, '/') . '/' . $project . '/' . $timestamp;
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException('gagal membuat staging tiruan');
        }
        $file = $dir . '/demo.sql';
        file_put_contents($file, 'DUMP-BARU');

        return [
            'dir' => $dir,
            'file' => $file,
            'files' => [$file],
            'database' => 'demo',
            'bytes' => 9,
            'container' => $container,
        ];
    }
}

/**
 * `DumpRunner` tiruan untuk jalur `VolumeBackupService::run()` strategi dump:
 * menulis berkas staging seperti `DumpRunner` asli, tetapi **mewarisi**
 * `cleanup()`/`stagingRoot()` asli sehingga regresi "staging dihapus di
 * `finally`" benar-benar tereproduksi.
 */
final class AgentDumpDownloadDumpStrategyDumper extends DumpRunner
{
    public function __construct(string $root)
    {
        parent::__construct(new AgentDumpDownloadFakeDocker(), null, null, null, $root, 5);
    }

    public function dump(string $project, array $app, string $container, string $timestamp): array
    {
        $dir = rtrim($this->stagingRoot(), '/') . '/' . $project . '/' . $timestamp;
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException('gagal membuat staging tiruan');
        }
        $file = $dir . '/demo.sql';
        file_put_contents($file, 'DUMP-BARU');

        return [
            'dir' => $dir,
            'file' => $file,
            'files' => [$file],
            'database' => 'demo',
            'bytes' => 9,
            'container' => $container,
        ];
    }
}

/** Detektor DB tiruan: semua container uji dianggap DB layak-dump. */
final class AgentDumpDownloadDumpStrategyDetector extends DbContainerDetector
{
    public function __construct()
    {
    }

    public function isDumpableForBackup(string $containerId, array $inspect): bool
    {
        return true;
    }
}

/** ProcessRunner tiruan untuk restic (tanpa Docker/restic nyata). */
final class AgentDumpDownloadFakeResticProcess extends ProcessRunner
{
    public function __construct(private readonly bool $failBackup = false)
    {
    }

    public function run(array $command, ?string $cwd = null, int $timeout = 300, array $env = [], ?string $stdin = null): array
    {
        if (in_array('snapshots', $command, true)) {
            return ['code' => 0, 'stdout' => '[]', 'stderr' => '', 'timedOut' => false];
        }
        if (in_array('backup', $command, true)) {
            if ($this->failBackup) {
                return ['code' => 1, 'stdout' => '', 'stderr' => 'restic gagal (uji)', 'timedOut' => false];
            }
            return ['code' => 0, 'stdout' => 'snapshot deadbeef saved', 'stderr' => '', 'timedOut' => false];
        }

        return ['code' => 0, 'stdout' => '{}', 'stderr' => '', 'timedOut' => false];
    }
}

/** `DbDump` tiruan: menulis berkas parsial lalu melempar (uji pembersihan). */
final class AgentDumpDownloadFailingDbDump extends DbDump
{
    public function __construct()
    {
    }

    public function export(string $container, array $profile, ?string $db, string $outFile): array
    {
        file_put_contents($outFile, 'PARTIAL');

        throw new RuntimeException('export gagal (uji)');
    }
}

/** `DockerClient` tiruan dengan inspect berisi env DB (untuk `DumpRunner`). */
final class AgentDumpDownloadInspectDockerClient extends DockerClient
{
    public function __construct()
    {
    }

    public function inspectContainer(string $id): array
    {
        return ['Config' => ['Image' => 'mysql:8', 'Env' => ['MYSQL_ROOT_PASSWORD=pw', 'MYSQL_DATABASE=demo']]];
    }
}

/** `DockerClient` tiruan: satu volume compose + satu container DB mysql. */
final class AgentDumpDownloadFakeDocker extends DockerClient
{
    public function __construct()
    {
    }

    public function listVolumes(array $filters = []): array
    {
        return [['Name' => 'demo_data', 'Labels' => ['com.docker.compose.project' => 'demo']]];
    }

    public function listContainers(array $filters = [], ?int $timeoutSeconds = null): array
    {
        return [[
            'Id' => 'c1',
            'Names' => ['/demo-db-1'],
            'State' => 'running',
            'Labels' => ['com.docker.compose.project' => 'demo'],
            'Mounts' => [['Type' => 'volume', 'Name' => 'demo_data']],
        ]];
    }

    public function inspectContainer(string $name): array
    {
        return ['Config' => ['Image' => 'mysql:8', 'Env' => []]];
    }
}

/**
 * Hasil `db_dump` di server agent (rencana multi-server F4 sisa #2) — kontrak:
 *  1. staging di server yang menjalankan dump **tidak menumpuk tanpa batas**:
 *     retensi dipanggil sesudah dump sukses dan selalu mempertahankan yang
 *     terbaru;
 *  2. hasil dump dapat **diunduh bertahap** dari server itu (`GET /backups/dump`)
 *     dengan offset + batas ukuran per panggilan, kontrol plane tidak pernah
 *     membaca staging server agent secara langsung;
 *  3. pembacaan berkas selalu di dalam staging & berekstensi `.sql` (path dari
 *     klien tidak dipercaya), dan satu unduhan dibatasi plafon ukuran;
 *  4. payload/jalur tidak pernah memuat kredensial.
 *
 * Semua uji: `/tmp`, Docker/HTTP tiruan, tanpa restic/jaringan nyata.
 */
class AgentDumpDownloadTest extends TestCase
{
    private string $tmp = '';

    /** @var array<string,mixed> */
    private array $configState = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames-dump-dl-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/config', 0777, true);
        mkdir($this->tmp . '/staging', 0777, true);

        $this->configState = $this->snapshotConfigState();
        Config::clear();
        file_put_contents($this->tmp . '/config/app.php', "<?php return [];\n");
        file_put_contents(
            $this->tmp . '/config/deploy.php',
            '<?php return ' . var_export(['sqlite_file' => $this->tmp . '/rames.sqlite'], true) . ';' . PHP_EOL
        );
        Config::load($this->tmp . '/config');
    }

    protected function tearDown(): void
    {
        $this->restoreConfigState($this->configState);
        self::removeTree($this->tmp);
    }

    // ==================================================================
    // (1) retensi staging
    // ==================================================================

    public function testRetentionKeepsNewestDumpsAndRemovesOldOnes(): void
    {
        $staging = new DumpStaging($this->tmp . '/staging');
        foreach (['20260101-000000', '20260102-000000', '20260103-000000'] as $ts) {
            $dir = $this->tmp . '/staging/demo/' . $ts;
            mkdir($dir, 0777, true);
            file_put_contents($dir . '/demo.sql', str_repeat('x', 10));
        }

        $result = $staging->prune(1, 0);

        $this->assertSame(2, $result['removed'], 'semua dump lama di luar `keep` wajib dibersihkan');
        $this->assertSame(1, $result['kept']);
        $this->assertGreaterThan(0, $result['bytes']);
        $this->assertDirectoryDoesNotExist($this->tmp . '/staging/demo/20260101-000000');
        $this->assertDirectoryDoesNotExist($this->tmp . '/staging/demo/20260102-000000');
        $this->assertDirectoryExists($this->tmp . '/staging/demo/20260103-000000', 'dump terbaru selalu dipertahankan');
    }

    public function testLatestAndReadAreBoundedAndStayInsideStaging(): void
    {
        $dir = $this->tmp . '/staging/demo/20260101-000000';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/demo.sql', 'ABCDEFGHIJ');
        // Direktori lebih lama dengan berkas lain: `latest()` wajib memilih terbaru.
        $older = $this->tmp . '/staging/demo/20251231-235959';
        mkdir($older, 0777, true);
        file_put_contents($older . '/demo.sql', 'LAMA');

        $staging = new DumpStaging($this->tmp . '/staging');
        $latest = $staging->latest('demo');

        $this->assertNotNull($latest);
        $this->assertSame('demo.sql', $latest['name']);
        $this->assertSame(10, $latest['bytes']);
        $this->assertStringContainsString('20260101-000000', $latest['file']);

        $this->assertSame('ABCDE', $staging->read($latest['file'], 0, 5));
        $this->assertSame('FGHIJ', $staging->read($latest['file'], 5, 5));
        $this->assertSame('', $staging->read($latest['file'], 50, 5), 'offset di luar berkas ⇒ kosong');
        $this->assertSame('ABCDEFGHIJ', $staging->read($latest['file'], 0, DumpStaging::MAX_READ_BYTES * 4), 'limit dibatasi plafon');

        // Path di luar staging ditolak keras (path klien tidak pernah dipercaya).
        $outside = $this->tmp . '/luar.sql';
        file_put_contents($outside, 'RAHASIA');
        $this->expectException(RuntimeException::class);
        $staging->read($outside, 0, 5);
    }

    public function testDbDumpPrunesOldStagingDirectories(): void
    {
        Config::clear();
        file_put_contents(
            $this->tmp . '/config/deploy.php',
            '<?php return ' . var_export([
                'sqlite_file' => $this->tmp . '/rames.sqlite',
                'volume_backup_dump_keep' => 1,
                'volume_backup_dump_max_age_days' => 0,
            ], true) . ';' . PHP_EOL
        );
        Config::load($this->tmp . '/config');

        SqliteFixture::apps($this->tmp . '/rames.sqlite', [[
            'id' => 'a1b2c3d4e5f60718',
            'name' => 'demo',
            'status' => 'running',
            'compose_files' => ['docker-compose.yml'],
            'containers' => [],
            'deploy_history' => [],
        ]]);

        $oldDir = $this->tmp . '/staging/demo/20250101-000000';
        mkdir($oldDir, 0777, true);
        file_put_contents($oldDir . '/demo.sql', 'LAMA');

        $docker = new AgentDumpDownloadFakeDocker();
        $runner = new BackupJobRunner(
            null,
            null,
            new AgentDumpDownloadFakeDumper($this->tmp . '/staging'),
            new AppStore($this->tmp . '/rames.sqlite'),
            $docker
        );

        $result = $runner->dbDump('demo_data', 'a1b2c3d4e5f60718');

        $this->assertSame(1, $result['pruned'], 'dump lama wajib dibersihkan setelah dump sukses');
        $this->assertDirectoryDoesNotExist($oldDir);
        $this->assertNotFalse(strpos((string) $result['message'], 'Retensi staging'));
    }

    // ==================================================================
    // (2) endpoint agent: unduhan bertahap
    // ==================================================================

    public function testAgentDumpEndpointServesChunksWithOffsetHeaders(): void
    {
        $dir = $this->tmp . '/staging/demo/20260101-000000';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/demo.sql', 'ABCDEFGHIJ');

        $controller = $this->controller();

        [$status, $headers, $raw] = $this->response($controller->backupDump(
            $this->request('GET', '/backups/dump?volume=demo_data&offset=0&limit=4')
        ));
        $this->assertSame(200, $status);
        $this->assertSame('ABCD', $raw);
        $this->assertSame('demo.sql', $headers['X-Rames-File']);
        $this->assertSame('4', $headers['X-Rames-Offset']);
        $this->assertSame('10', $headers['X-Rames-Size']);
        $this->assertSame('false', $headers['X-Rames-Eof']);

        [$status2, $headers2, $raw2] = $this->response($controller->backupDump(
            $this->request('GET', '/backups/dump?volume=demo_data&offset=8&limit=100')
        ));
        $this->assertSame(200, $status2);
        $this->assertSame('IJ', $raw2, 'potongan terakhir berhenti di akhir berkas');
        $this->assertSame('10', $headers2['X-Rames-Offset']);
        $this->assertSame('true', $headers2['X-Rames-Eof']);
    }

    public function testAgentDumpEndpointRejectsBadVolumeAndMissingDump(): void
    {
        $controller = $this->controller();

        $bad = $controller->backupDump($this->request('GET', '/backups/dump?volume=../etc'));
        $this->assertSame(400, $bad->getStatusCode());
        $this->assertSame('invalid_request', json_decode($bad->rawBody(), true)['reason']);

        $missing = $controller->backupDump($this->request('GET', '/backups/dump?volume=demo_data'));
        $this->assertSame(404, $missing->getStatusCode(), 'belum ada dump ⇒ 404 (bukan 500/sukses palsu)');
        $this->assertSame('backup_dump_failed', json_decode($missing->rawBody(), true)['reason']);

        $missingStream = $controller->backupDump($this->request('GET', '/backups/dump?volume=demo_data&stream=1'));
        $this->assertSame(404, $missingStream->getStatusCode());
        $this->assertSame('backup_dump_failed', json_decode($missingStream->rawBody(), true)['reason']);
    }

    public function testAgentDumpStreamEndpointReturnsFileResponseWithStreamHeaders(): void
    {
        $dir = $this->tmp . '/staging/demo/20260101-000000';
        mkdir($dir, 0777, true);
        $path = $dir . '/demo.sql';
        file_put_contents($path, 'ABCDEFGHIJ');

        $controller = $this->controller();

        foreach (['1', 'true'] as $flag) {
            $response = $controller->backupDump(
                $this->request('GET', '/backups/dump?volume=demo_data&stream=' . $flag)
            );

            $this->assertSame(200, $response->getStatusCode());
            $this->assertNotNull($response->file, 'mode stream=1 wajib memakai Response::withFile() (streaming disk)');
            $this->assertSame(realpath($path), $response->file['file']);
            $this->assertSame('', $response->rawBody(), 'isi dump tidak boleh diagregasi ke body string');
            $this->assertSame('demo.sql', $response->getHeader('X-Rames-File'));
            $this->assertSame('10', $response->getHeader('X-Rames-Size'));
            $this->assertSame('file', $response->getHeader('X-Rames-Stream'));
            $this->assertSame('true', $response->getHeader('X-Rames-Eof'));
            $this->assertSame('application/sql; charset=utf-8', $response->getHeader('Content-Type'));
            $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
            $this->assertStringContainsString('attachment', (string) $response->getHeader('Content-Disposition'));
        }
    }

    // ==================================================================
    // (3) control plane: unduh dari server agent (potongan, batas ukuran)
    // ==================================================================

    public function testDeployerDownloadsTheWholeDumpInBoundedChunks(): void
    {
        $handler = new AgentDumpDownloadFakeHandler();
        $handler
            ->reply(200, 'ABCD', ['X-Rames-File' => 'demo.sql', 'X-Rames-Offset' => '4', 'X-Rames-Size' => '10', 'X-Rames-Eof' => 'false'])
            ->reply(200, 'EFGHIJ', ['X-Rames-File' => 'demo.sql', 'X-Rames-Offset' => '10', 'X-Rames-Size' => '10', 'X-Rames-Eof' => 'true']);

        $dump = $this->deployer($handler)->downloadDump('demo_data');

        $this->assertSame('ABCDEFGHIJ', $dump['content']);
        $this->assertSame(10, $dump['bytes']);
        $this->assertSame('demo.sql', $dump['name']);
        $this->assertCount(2, $handler->calls, 'isi berkas dibaca bertahap, bukan satu respons raksasa');
        $this->assertSame('GET', $handler->calls[0]['method']);
        $this->assertSame('/backups/dump', $handler->calls[0]['path']);
        $this->assertStringContainsString('volume=demo_data', $handler->calls[0]['query']);
        $this->assertStringContainsString('offset=4', $handler->calls[1]['query'], 'offset lanjutan dari header agent');
    }

    public function testDeployerRefusesDumpsLargerThanTheDownloadLimit(): void
    {
        // Plafon dari konfigurasi server (`volume_backup_dump_download_max_bytes`)
        // — satu knob dengan jalur lokal; di sini dibuat kecil supaya batasnya
        // benar-benar teruji tanpa data raksasa.
        Config::clear();
        file_put_contents(
            $this->tmp . '/config/deploy.php',
            '<?php return ' . var_export([
                'sqlite_file' => $this->tmp . '/rames.sqlite',
                'volume_backup_dump_download_max_bytes' => 8,
            ], true) . ';' . PHP_EOL
        );
        Config::load($this->tmp . '/config');

        $handler = new AgentDumpDownloadFakeHandler();
        $handler->reply(200, 'ABCDEF', ['X-Rames-File' => 'demo.sql', 'X-Rames-Offset' => '6', 'X-Rames-Size' => '99', 'X-Rames-Eof' => 'false']);
        $handler->reply(200, 'GHI', ['X-Rames-File' => 'demo.sql', 'X-Rames-Offset' => '9', 'X-Rames-Size' => '99', 'X-Rames-Eof' => 'false']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('melebihi batas unduh');
        $this->deployer($handler)->downloadDump('demo_data');
    }

    public function testDeployerSurfacesAgentNotFoundForMissingDump(): void
    {
        $handler = new AgentDumpDownloadFakeHandler();
        $handler->reply(404, json_encode(['code' => 1, 'error' => 'Belum ada berkas dump.', 'reason' => 'backup_dump_failed']));

        try {
            $this->deployer($handler)->downloadDump('demo_data');
            $this->fail('404 dari agent harus melempar AgentError');
        } catch (AgentError $e) {
            $this->assertSame(AgentError::NOT_FOUND, $e->reason);
        }
    }

    public function testDeployerStreamsDumpFromAgentAndReadsMetadataHeaders(): void
    {
        $handler = new AgentDumpDownloadFakeHandler();
        $handler->reply(200, 'ABCD', [
            'X-Rames-File' => 'demo.sql',
            'X-Rames-Size' => '4',
            'X-Rames-Stream' => 'file',
            'X-Rames-Eof' => 'true',
        ]);

        $stream = $this->deployer($handler)->downloadDumpStream('demo_data');

        $this->assertNull($stream['error']);
        $this->assertSame('demo.sql', $stream['name']);
        $this->assertSame(4, $stream['size']);
        $this->assertSame(['GET'], array_map(
            static fn (array $c): string => $c['method'],
            $handler->calls
        ));
        $this->assertStringContainsString('volume=demo_data', $handler->calls[0]['query']);
        $this->assertStringContainsString('stream=1', $handler->calls[0]['query']);

        $out = '';
        for ($i = 0; $i < 10; $i++) {
            $chunk = ($stream['read'])();
            if ($chunk === null) {
                break;
            }
            $out .= $chunk;
        }
        ($stream['close'])();
        $this->assertSame('ABCD', $out);
    }

    public function testDeployerStreamRejectsLegacyAgentResponsesWithoutStreamHeaders(): void
    {
        $cases = [
            ['X-Rames-File' => 'demo.sql', 'X-Rames-Size' => '4', 'X-Rames-Eof' => 'true'],
            ['X-Rames-File' => 'demo.sql', 'X-Rames-Size' => '4', 'X-Rames-Stream' => 'file'],
        ];

        foreach ($cases as $headers) {
            $handler = new AgentDumpDownloadFakeHandler();
            $handler->reply(200, 'ABCD', $headers);

            try {
                $this->deployer($handler)->downloadDumpStream('demo_data');
                $this->fail('agen lama tanpa header stream wajib ditolak (bukan berkas terpotong)');
            } catch (AgentError $e) {
                $this->assertSame(AgentError::UNSUPPORTED, $e->reason);
                $this->assertStringContainsString('perbarui', $e->getMessage());
            }
        }
    }

    public function testDeployerStreamReturnsDomainErrorEnvelopeWithoutThrowing(): void
    {
        $handler = new AgentDumpDownloadFakeHandler();
        $handler->reply(404, (string) json_encode([
            'code' => 1,
            'error' => 'Belum ada berkas dump.',
            'reason' => 'backup_dump_failed',
        ]));

        $stream = $this->deployer($handler)->downloadDumpStream('demo_data');

        $this->assertSame(404, $stream['status']);
        $this->assertSame('', $stream['name']);
        $this->assertSame(-1, $stream['size']);
        $this->assertIsArray($stream['error']);
        $this->assertStringContainsString('Belum ada berkas dump.', (string) ($stream['error']['msg'] ?? ''));
    }

    // ==================================================================
    // (4) regresi: run backup strategi dump mempertahankan staging
    // ==================================================================

    /**
     * Regresi bug unduh `.sql` 404 setelah `backup_run` strategi `dump`:
     * `VolumeBackupService::run()` tidak boleh menghapus seluruh staging di
     * `finally` — dump terbaru wajib bertahan agar `GET /backups/dump` bisa
     * membaca via `DumpStaging::latest()`.
     */
    public function testVolumeDumpBackupKeepsLatestStagingForAgentDownload(): void
    {
        $this->configureDumpRetention(['volume_backup_dump_keep' => 5, 'volume_backup_dump_max_age_days' => 7]);
        $apps = $this->appsFixture();
        $docker = new AgentDumpDownloadFakeDocker();
        $dumper = new AgentDumpDownloadDumpStrategyDumper($this->tmp . '/staging');
        $service = $this->volumeBackupService($docker, $apps, $dumper, new AgentDumpDownloadFakeResticProcess());

        $run = $service->run(['trigger' => 'manual', 'volumes' => ['demo_data']]);

        $this->assertSame('ok', $run['volumes'][0]['status'], 'backup strategi dump harus sukses');
        $latest = (new DumpStaging($this->tmp . '/staging'))->latest('demo');
        $this->assertNotNull($latest, 'dump terbaru wajib tetap ada di staging setelah run sukses');
        $this->assertSame('DUMP-BARU', (string) file_get_contents($latest['file']));

        $runner = new BackupJobRunner($service, null, $dumper, $apps, $docker);
        $chunk = $runner->dumpChunk('demo_data', 0, 1024);
        $this->assertSame('DUMP-BARU', $chunk['data']);
        $this->assertTrue($chunk['eof']);
    }

    public function testVolumeDumpBackupPrunesOldStagingAndKeepsNewest(): void
    {
        $this->configureDumpRetention(['volume_backup_dump_keep' => 1, 'volume_backup_dump_max_age_days' => 0]);
        $apps = $this->appsFixture();
        $oldDir = $this->tmp . '/staging/demo/20250101-000000';
        mkdir($oldDir, 0777, true);
        file_put_contents($oldDir . '/demo.sql', 'DUMP-LAMA');

        $docker = new AgentDumpDownloadFakeDocker();
        $dumper = new AgentDumpDownloadDumpStrategyDumper($this->tmp . '/staging');
        $service = $this->volumeBackupService($docker, $apps, $dumper, new AgentDumpDownloadFakeResticProcess());

        $run = $service->run(['trigger' => 'manual', 'volumes' => ['demo_data']]);

        $this->assertSame('ok', $run['volumes'][0]['status']);
        $this->assertDirectoryDoesNotExist($oldDir, 'dump lama di luar retensi wajib dipangkas');
        $latest = (new DumpStaging($this->tmp . '/staging'))->latest('demo');
        $this->assertNotNull($latest, 'dump terbaru wajib dipertahankan retensi');
        $this->assertSame('DUMP-BARU', (string) file_get_contents($latest['file']));
    }

    public function testResticFailureAfterDumpRemovesOnlyFailedRunDirectory(): void
    {
        $this->configureDumpRetention(['volume_backup_dump_keep' => 5, 'volume_backup_dump_max_age_days' => 7]);
        $apps = $this->appsFixture();
        $oldDir = $this->tmp . '/staging/demo/20250101-000000';
        mkdir($oldDir, 0777, true);
        file_put_contents($oldDir . '/demo.sql', 'DUMP-LAMA');

        $docker = new AgentDumpDownloadFakeDocker();
        $dumper = new AgentDumpDownloadDumpStrategyDumper($this->tmp . '/staging');
        $service = $this->volumeBackupService(
            $docker,
            $apps,
            $dumper,
            new AgentDumpDownloadFakeResticProcess(true)
        );

        $run = $service->run(['trigger' => 'manual', 'volumes' => ['demo_data']]);

        $this->assertSame('failed', $run['volumes'][0]['status'], 'restic gagal ⇒ volume dicatat failed');
        $entries = array_values(array_diff(scandir($this->tmp . '/staging/demo') ?: [], ['.', '..']));
        $this->assertSame(['20250101-000000'], $entries, 'hanya direktorit dump run gagal yang dihapus');
        $this->assertSame('DUMP-LAMA', (string) file_get_contents($oldDir . '/demo.sql'), 'dump sukses sebelumnya tetap utuh');
    }

    public function testDumpRunnerRemovesPartialDirectoryWhenExportFails(): void
    {
        $dumper = new DumpRunner(
            new AgentDumpDownloadInspectDockerClient(),
            new AgentDumpDownloadFailingDbDump(),
            null,
            null,
            $this->tmp . '/staging',
            5
        );

        try {
            $dumper->dump('demo', [], 'demo-db-1', '20260101-000000');
            $this->fail('export gagal harus melempar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('export gagal', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist(
            $this->tmp . '/staging/demo/20260101-000000',
            'direktori dump parsial run gagal wajib dibersihkan'
        );
    }

    // ==================================================================
    // Helper
    // ==================================================================

    /**
     * @param array<string,mixed> $extra
     */
    private function configureDumpRetention(array $extra): void
    {
        Config::clear();
        file_put_contents(
            $this->tmp . '/config/deploy.php',
            '<?php return ' . var_export(array_merge([
                'sqlite_file' => $this->tmp . '/rames.sqlite',
            ], $extra), true) . ';' . PHP_EOL
        );
        Config::load($this->tmp . '/config');
    }

    private function appsFixture(): AppStore
    {
        SqliteFixture::apps($this->tmp . '/rames.sqlite', [[
            'id' => 'a1b2c3d4e5f60718',
            'name' => 'demo',
            'status' => 'running',
            'compose_files' => ['docker-compose.yml'],
            'containers' => [],
            'deploy_history' => [],
        ]]);

        return new AppStore($this->tmp . '/rames.sqlite');
    }

    private function volumeBackupService(
        DockerClient $docker,
        AppStore $apps,
        DumpRunner $dumper,
        ProcessRunner $process,
    ): VolumeBackupService {
        if (!is_file($this->tmp . '/password')) {
            file_put_contents($this->tmp . '/password', "passphrase\n");
        }

        $guard = new VolumeStateGuard(
            $docker,
            null,
            $apps,
            $this->tmp . '/apps',
            new EnvManager($this->tmp . '/env'),
            new AgentDumpDownloadDumpStrategyDetector()
        );

        return new VolumeBackupService(
            $docker,
            $apps,
            $guard,
            $dumper,
            $process,
            new BackupRunLock($this->tmp . '/run.lock'),
            new BackupReport($this->tmp . '/report'),
            [
                'docker' => 'docker',
                'image' => 'rames:test',
                'repository' => 's3:https://s3.example.com/bucket/rames',
                'password_file' => $this->tmp . '/password',
            ],
            null,
            null,
            'skip',
            $this->tmp . '/env-creds',
            3600,
            [],
            new BackupSelection($this->tmp . '/backup.sqlite'),
            new BackupCatalog($this->tmp . '/catalog.json'),
            null,
            false
        );
    }

    private function controller(): AgentJobController
    {
        $runner = new BackupJobRunner(
            null,
            null,
            new AgentDumpDownloadFakeDumper($this->tmp . '/staging'),
            new AppStore($this->tmp . '/rames.sqlite'),
            new AgentDumpDownloadFakeDocker()
        );

        return new AgentJobController(null, null, null, null, $runner);
    }

    private function deployer(AgentDumpDownloadFakeHandler $handler): AgentDeployer
    {
        $server = [
            'id' => 'srv-dump',
            'name' => 'agent-dump',
            'kind' => 'agent',
            'base_url' => 'https://agent-dump.test',
            'token' => 'tok-uji-dump-1234',
            'tls_cert_pem' => AgentDumpDownloadPem::selfSigned(),
        ];

        return new AgentDeployer(
            $server,
            new AgentClient($server, $handler, 25, new TlsPinMaterializer($this->tmp . '/tls'))
        );
    }

    private function request(string $method, string $path): Request
    {
        return new Request("{$method} {$path} HTTP/1.1\r\nHost: agent.test\r\n\r\n");
    }

    /**
     * @return array{0:int,1:array<string,string>,2:string}
     */
    private function response(Response $response): array
    {
        $raw = $response->rawBody();
        $decoded = json_decode($raw, true);

        return [$response->getStatusCode(), $response->getHeaders(), $raw];
    }

    /** @return array<string,mixed> */
    private function snapshotConfigState(): array
    {
        $state = [];
        foreach (['config', 'configPath', 'loaded', 'flatCache'] as $name) {
            $prop = new \ReflectionProperty(Config::class, $name);
            $prop->setAccessible(true);
            $state[$name] = $prop->getValue(null);
        }

        return $state;
    }

    /** @param array<string,mixed> $state */
    private function restoreConfigState(array $state): void
    {
        foreach ($state as $name => $value) {
            $prop = new \ReflectionProperty(Config::class, $name);
            $prop->setAccessible(true);
            $prop->setValue(null, $value);
        }
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            @unlink($dir);

            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeTree($dir . '/' . $entry);
        }
        @rmdir($dir);
    }
}

/** Sertifikat self-signed kecil untuk pinning `AgentClient` di uji. */
final class AgentDumpDownloadPem
{
    public static function selfSigned(): string
    {
        static $pem = null;
        if ($pem !== null) {
            return $pem;
        }

        $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($resource === false) {
            throw new RuntimeException('gagal membuat kunci uji');
        }
        $csr = openssl_csr_new(['commonName' => 'agent-dump.test'], $resource, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $resource, 1, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $out);

        return $pem = (string) $out;
    }
}
