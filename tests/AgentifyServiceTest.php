<?php
declare(strict_types=1);

namespace Tests;

use app\library\Agent\AgentClient;
use app\library\Agent\TlsPinMaterializer;
use app\library\Backup\BackupRegistry;
use app\library\Backup\BackupSelection;
use app\library\Deploy\ServerResolver;
use app\library\Docker\DockerClient;
use app\library\Relocate\AgentifyService;
use app\library\Relocate\MigrationLock;
use app\library\Relocate\MigrationRepo;
use app\library\Relocate\MigrationSide;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\TestCase;
use RuntimeException;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Handler Guzzle tiruan (tanpa jaringan) untuk endpoint `GET /volumes?project=`
 * yang dipakai bukti host/daemon sama.
 */
final class AgentifyAgentHandler
{
    /** @var array<int,array{method:string,path:string,query:string}> */
    public array $calls = [];

    /** @var list<GuzzleResponse> */
    private array $queue = [];

    /** Simulasi agent tak terjangkau (bukan mismatch). */
    public bool $fail = false;

    /**
     * @param array<int,string> $volumes
     */
    public function replyVolumes(array $volumes): self
    {
        $this->queue[] = new GuzzleResponse(
            200,
            ['Content-Type' => 'application/json'],
            (string) json_encode(['code' => 0, 'data' => ['volumes' => $volumes]])
        );

        return $this;
    }

    public function __invoke(object $request, array $options): mixed
    {
        /** @var \Psr\Http\Message\RequestInterface $request */
        $this->calls[] = [
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
            'query' => $request->getUri()->getQuery(),
        ];

        if ($this->fail) {
            throw new RuntimeException('Gagal terhubung ke agent: dial tcp 10.0.0.2:8443: connect: connection refused');
        }

        if ($this->queue === []) {
            throw new RuntimeException('AgentifyAgentHandler: antrean respons habis');
        }

        return Create::promiseFor(array_shift($this->queue));
    }
}

/**
 * Engine API tiruan host lokal: container/volume per project + jejak operasi
 * destruktif. Metode yang tidak boleh dipanggil agentify melempar.
 */
final class AgentifyFakeDocker extends DockerClient
{
    /** @var array<string,array<int,array<string,mixed>>> */
    public array $rowsByProject = [];

    /** @var array<string,array<int,string>> */
    public array $volumesByProject = [];

    /** @var array<int,string> */
    public array $ops = [];

    /** @var callable|null pelacak urutan global: fn(string $event): void */
    public $note = null;

    /** Engine tidak terjangkau (uji pesan konektivitas). */
    public bool $fail = false;

    public function __construct()
    {
        // tanpa socket/Guzzle
    }

    private function track(string $event): void
    {
        $this->ops[] = $event;
        if (is_callable($this->note)) {
            ($this->note)('docker:' . $event);
        }
    }

    public function listContainersForProject(string $project): array
    {
        $this->track('list:' . $project);
        if ($this->fail) {
            throw new RuntimeException('Gagal terhubung ke Docker Engine: dial unix /var/run/docker.sock: connect: no such file');
        }

        return $this->rowsByProject[$project] ?? [];
    }

    public function listVolumesForProject(string $project): array
    {
        $this->track('volumes:' . $project);
        if ($this->fail) {
            throw new RuntimeException('Gagal terhubung ke Docker Engine: dial unix /var/run/docker.sock: connect: no such file');
        }

        return array_map(static fn (string $name): array => ['Name' => $name], $this->volumesByProject[$project] ?? []);
    }

    public function listContainers(array $filters = [], ?int $timeoutSeconds = null): array
    {
        throw new RuntimeException('agentify tidak boleh memindai seluruh container (harus per project)');
    }

    public function stopContainer(string $id): void
    {
        $this->track('stop:' . $id);
    }

    public function removeContainer(string $id, bool $force = true, bool $removeVolumes = true): void
    {
        $this->track('remove:' . $id . ':' . ($removeVolumes ? 'volumes' : 'no-volumes'));
    }
}

/**
 * Sisi migrasi tiruan: merekam method + cakupan data, bisa gagal saat deploy.
 */
final class AgentifyRecordingSide implements MigrationSide
{
    /** @var array<int,array{0:string,1?:mixed}> */
    public array $calls = [];

    public ?RuntimeException $deployError = null;

    public ?RuntimeException $pushError = null;

    /** @var array<string,mixed>|null hasil `MigrationFiles::push()` pengganti */
    public ?array $pushFiles = null;

    /** @var array<string,mixed>|null hasil `MigrationFiles::pull()` pengganti */
    public ?array $pullFiles = null;

    /** @var array<string,mixed> */
    public array $patch = [
        'status' => 'running',
        'stage' => '',
        'message' => 'deployed',
        'error' => null,
        'containers' => [['service_name' => 'web', 'container_name' => 'demo-web-1']],
        'deploy_history' => [['status' => 'success', 'action' => 'deploy']],
    ];

    /** @var array<string,mixed> */
    public array $stateDoc = [
        'status' => 'running',
        'stage' => '',
        'message' => '',
        'error' => null,
        'containers' => [[
            'service_name' => 'web',
            'container_name' => 'demo-web-1',
            'ports' => [['host' => 51000, 'container' => 80]],
            'status' => 'running',
        ]],
    ];

    /**
     * @param callable|null $note pelacak urutan global: fn(string $event): void
     */
    public function __construct(private $note = null)
    {
    }

    private function track(string $event): void
    {
        if (is_callable($this->note)) {
            ($this->note)($event);
        }
    }

    public function stop(array $app): void
    {
        $this->calls[] = ['stop'];
        $this->track('side:stop');
    }

    public function start(array $app): void
    {
        $this->calls[] = ['start'];
        $this->track('side:start');
    }

    public function deploy(array $app, callable $logger): array
    {
        $this->calls[] = ['deploy', $app];
        $this->track('side:deploy');
        if ($this->deployError !== null) {
            throw $this->deployError;
        }

        return $this->patch;
    }

    public function teardown(array $app): void
    {
        $this->calls[] = ['teardown'];
        $this->track('side:teardown');
    }

    public function removeVhost(array $app): void
    {
        // No-op tercatat (kontrak MigrationSide baru).
        $this->calls[] = ['removeVhost', $app];
        $this->track('side:removeVhost');
    }

    public function pushData(array $app, string $migrationId, bool $includeFiles, callable $logger, bool $includeVolumes = true, bool $includeAppDir = false): array
    {
        $this->calls[] = ['push', $migrationId, $includeFiles, $includeVolumes, $includeAppDir];
        $this->track('side:push');
        if ($this->pushError !== null) {
            throw $this->pushError;
        }

        return [
            'volumes' => [],
            'files' => $this->pushFiles
                ?? ['status' => 'ok', 'paths' => [''], 'snapshot' => '1a2b3c4d5e6f7890'],
        ];
    }

    public function pullData(array $app, string $migrationId, bool $includeFiles, callable $logger, bool $includeVolumes = true, bool $includeAppDir = false): array
    {
        $this->calls[] = ['pull', $migrationId, $includeFiles, $includeVolumes, $includeAppDir];
        $this->track('side:pull');

        return [
            'volumes' => [],
            'files' => $this->pullFiles
                ?? ['status' => 'ok', 'paths' => [''], 'snapshot' => '1a2b3c4d5e6f7890'],
        ];
    }

    public function state(array $app): array
    {
        $this->calls[] = ['state'];
        $this->track('side:state');

        return $this->stateDoc;
    }

    /** @return array<int,string> */
    public function stages(): array
    {
        return array_map(static fn (array $call): string => (string) $call[0], $this->calls);
    }

    /** @return array<string,mixed>|null */
    public function deployApp(): ?array
    {
        foreach ($this->calls as $call) {
            if ($call[0] === 'deploy') {
                return is_array($call[1] ?? null) ? $call[1] : null;
            }
        }

        return null;
    }
}

/**
 * Fitur `agentify`: pindahkan app legacy scope `local` ke server agent pada
 * host/daemon yang sama.
 *
 * Kontrak yang dikunci:
 *  1. bukti host/daemon sama wajib (container Engine == state app, volume lokal
 *     == volume agent) — gagal ⇒ ditolak tanpa efek samping;
 *  2. alur sukses: stop lokal → push **direktori penuh tanpa volume** → switch
 *     `server_id` → hapus container lokal (tanpa volume) → pull agent → deploy
 *     agent → verifikasi + sync host port → remap backup;
 *  3. rollback setelah switch: server_id kembali local, container agent
 *     dibersihkan tanpa volume, deploy+start lokal, state lokal ditarik;
 *  4. dry-run nol tulis/hapus; busy guard & lock per app.
 *
 * Seluruh state di `/tmp`; agent = handler Guzzle tiruan, Docker = Engine
 * tiruan, sisi migrasi = fake, store backup = SQLite temp.
 */
class AgentifyServiceTest extends TestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718';
    private const SERVER_ID = 'srv-a';
    private const SECOND_SERVER_ID = 'srv-b';
    private const PROJECT = 'demo';

    private string $tmp = '';
    private AppStore $apps;
    private ServerStore $servers;
    private AgentifyAgentHandler $handler;
    private AgentifyFakeDocker $docker;
    private AgentifyRecordingSide $localSide;
    private AgentifyRecordingSide $agentSide;
    private MigrationRepo $repo;
    private BackupSelection $selection;
    private BackupRegistry $registry;

    /** @var array<int,string> */
    private array $events = [];

    /** @var array<int,array{server:string,app:string,volumes:array<int,string>}> */
    private array $teardownCalls = [];

    private static ?string $pem = null;

    protected function setUp(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();

        $this->tmp = sys_get_temp_dir() . '/rames_agentify_' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/database', 0777, true);
        mkdir($this->tmp . '/apps/' . self::PROJECT, 0777, true);
        mkdir($this->tmp . '/agent-tls', 0777, true);

        file_put_contents(
            $this->tmp . '/apps/' . self::PROJECT . '/docker-compose.yml',
            "services:\n  web:\n    image: nginx:alpine\n    ports:\n      - \"8080:80\"\n"
        );

        $db = $this->tmp . '/database/rames.sqlite';
        $this->apps = new AppStore($db);
        $this->servers = new ServerStore($db);
        $this->servers->update(ServerStore::LOCAL_ID, static function (array &$row): void {
            $row['port_range'] = ['start' => 41100, 'end' => 41150];
        });
        $this->servers->create([
            'id' => self::SERVER_ID,
            'name' => self::SERVER_ID,
            'kind' => 'agent',
            'enabled' => true,
            'base_url' => 'https://srv-a.test:8443',
            'token' => 'agt_uji_agentify_123',
            'tls_cert_pem' => self::pem(),
            'capabilities' => ['deploy', 'migration_push', 'migration_pull'],
            'agent_version' => '0.1.0',
            'min_control_plane_version' => '0.1.0',
            'port_range' => ['start' => 51000, 'end' => 51050],
        ]);

        $this->handler = new AgentifyAgentHandler();
        $this->docker = new AgentifyFakeDocker();
        $this->events = [];
        $this->teardownCalls = [];
        $note = function (string $event): void {
            $this->events[] = $event;
        };

        $this->docker->rowsByProject[self::PROJECT] = [self::engineRow('src1', true)];
        $this->docker->volumesByProject[self::PROJECT] = ['demo_data'];
        $this->docker->note = $note;

        $this->localSide = new AgentifyRecordingSide($note);
        $this->agentSide = new AgentifyRecordingSide($note);

        $password = $this->tmp . '/migration-password';
        file_put_contents($password, 'passphrase-uji');
        $this->repo = new MigrationRepo(
            's3:https://s3.example.test/bucket/rames-migration',
            $password,
            120,
            'restic:test',
            null,
            null,
            [],
            $this->tmp . '/env'
        );

        $this->selection = new BackupSelection($this->tmp . '/backup.sqlite');
        $this->registry = new BackupRegistry($this->tmp . '/backup.sqlite');
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();
        self::removeTree($this->tmp);
    }

    public function testSuccessfulAgentifyMovesFullDirectoryWithoutVolumesAndAllocatesAgentPort(): void
    {
        $this->localApp();
        $this->seedBackupEntries();
        $this->handler->replyVolumes(['demo_data']);
        // Port rencana 51000; state agent melaporkan container dengan port itu.
        $this->agentSide->stateDoc = self::agentState(51000);

        $summary = $this->service()->agentify(['app_id' => self::APP_ID]);

        $this->assertSame([], $summary['failed'], (string) json_encode($summary['failed']));
        $this->assertSame([], $summary['skipped'], (string) json_encode($summary['skipped']));
        $this->assertCount(1, $summary['agentified']);
        $row = $summary['agentified'][0];
        $this->assertSame(AgentifyService::STATUS_DONE, $row['run_status']);
        $this->assertSame(self::SERVER_ID, $row['server_id']);
        $this->assertSame('running', $row['status']);

        // Urutan sisi: lokal stop → push; agent pull → deploy → state.
        $this->assertSame(['stop', 'push'], $this->localSide->stages());
        $this->assertSame(['pull', 'deploy', 'state'], $this->agentSide->stages());

        // Cakupan data: seluruh direktori app, tanpa named volume.
        $this->assertTrue($this->localSide->calls[1][2], 'push wajib include_files=true');
        $this->assertFalse($this->localSide->calls[1][3], 'push wajib include_volumes=false (daemon sama)');
        $this->assertTrue($this->localSide->calls[1][4], 'push wajib include_app_dir=true (bawa .git app repo)');
        $this->assertTrue($this->agentSide->calls[0][2], 'pull wajib include_files=true');
        $this->assertFalse($this->agentSide->calls[0][3], 'pull wajib include_volumes=false');
        $this->assertTrue($this->agentSide->calls[0][4], 'pull wajib include_app_dir=true');

        // Container lokal dihapus setelah snapshot, sebelum pull di agent.
        $removeIndex = $this->indexOfEvent('docker:remove:src1:no-volumes');
        $pullIndex = $this->indexOfEvent('side:pull');
        $stopIndex = $this->indexOfEvent('side:stop');
        $pushIndex = $this->indexOfEvent('side:push');
        $deployIndex = $this->indexOfEvent('side:deploy');
        $stateIndex = $this->indexOfEvent('side:state');
        $this->assertGreaterThanOrEqual(0, $removeIndex, 'container lokal harus dihapus');
        $this->assertGreaterThan($stopIndex, $pushIndex, 'push setelah stop lokal');
        $this->assertGreaterThan($pushIndex, $removeIndex, 'container dihapus setelah snapshot');
        $this->assertGreaterThan($removeIndex, $pullIndex, 'pull agent setelah container lokal dihapus');
        $this->assertGreaterThan($pullIndex, $deployIndex, 'deploy setelah pull');
        $this->assertGreaterThan($deployIndex, $stateIndex, 'state agent ditarik setelah deploy');

        // Tidak ada penghapusan volume/network.
        foreach ($this->docker->ops as $op) {
            if (str_starts_with($op, 'remove:')) {
                $this->assertStringEndsWith(':no-volumes', $op, 'volume tidak boleh dihapus: ' . $op);
            }
            $this->assertDoesNotMatchRegularExpression('/network|volume-rm/i', $op);
        }
        $this->assertSame([], $this->teardownCalls, 'sukses tidak boleh men-teardown agent');

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame(self::SERVER_ID, $stored['server_id']);
        $this->assertSame('running', $stored['status']);
        $this->assertSame('', $stored['stage']);

        // Metadata dipertahankan; container_prefix & primary tetap.
        $this->assertSame('demo', $stored['subdomain']);
        $this->assertSame('demo.example.test', $stored['custom_domain']);
        $this->assertSame([['domain' => 'alt.example.test']], $stored['custom_domains']);
        $this->assertSame('web', $stored['primary_service']);
        $this->assertSame(80, $stored['primary_port']);
        $this->assertSame('demo', $stored['container_prefix']);
        $this->assertSame('active', $stored['ssl_status']);
        $this->assertSame(['web' => ['cpus' => 1]], $stored['limits']);
        $this->assertSame(['APP_ENV' => 'prod'], $stored['env']);
        $this->assertSame('git@example.test:demo.git', $stored['repo_url']);

        // Port agent baru (bukan 8080 milik scope local).
        $this->assertSame([['service' => 'web', 'container' => 80, 'host' => 51000]], $stored['host_ports']);
        $this->assertContains('docker-compose.override.yml', (array) $stored['compose_files']);
        $this->assertContains('docker-compose.override.ports.yml', (array) $stored['compose_files']);
        $this->assertFileDoesNotExist(
            $this->tmp . '/apps/' . self::PROJECT . '/docker-compose.override.ports.yml',
            'agentify tidak menulis override port lokal untuk app agent'
        );

        // Remap backup local → scope agent.
        $this->assertFalse($this->selection->isScheduled('demo_data'));
        $this->assertTrue($this->selection->isScheduled('demo_data', self::SERVER_ID));
        $registry = $this->registry->read();
        $this->assertArrayHasKey(self::SERVER_ID . '::demo_data', $registry);
        $this->assertArrayNotHasKey('demo_data', $registry);
        $this->assertSame(self::SERVER_ID, $registry[self::SERVER_ID . '::demo_data']['server_id']);

        // Rekaman run.
        $records = $this->recordFiles();
        $this->assertCount(1, $records);
        $record = json_decode((string) file_get_contents($records[0]), true);
        $this->assertIsArray($record);
        $this->assertSame('done', $record['status']);
        $this->assertSame(ServerStore::LOCAL_ID, $record['from']);
        $this->assertSame(self::SERVER_ID, $record['to']);
        $this->assertArrayNotHasKey('env', $record, 'rekaman tidak boleh memuat env app');

        $this->assertLockFree(self::APP_ID);
    }

    public function testBindOutsideAppDirectoryIsRejectedBeforeStoppingAnything(): void
    {
        $this->localApp();
        file_put_contents(
            $this->tmp . '/apps/' . self::PROJECT . '/docker-compose.yml',
            "services:\n  web:\n    image: nginx:alpine\n    volumes:\n      - /var/lib/demo:/data\n"
        );
        $this->handler->replyVolumes(['demo_data']);

        try {
            $this->service()->agentify(['app_id' => self::APP_ID]);
            $this->fail('bind di luar direktori app harus ditolak (InvalidArgumentException)');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('di luar direktori app', $e->getMessage());
        }

        $this->assertSame([], $this->localSide->calls, 'preflight gagal: tidak boleh stop/push');
        $this->assertSame([], $this->agentSide->calls);
        foreach ($this->docker->ops as $op) {
            $this->assertDoesNotMatchRegularExpression('/^(remove|stop):/', $op);
        }
        $this->assertSame(ServerStore::LOCAL_ID, $this->apps->find(self::APP_ID)['server_id']);
        $this->assertSame([], $this->recordFiles());
    }

    public function testNonLegacyAppIsRejectedWithoutAnyIo(): void
    {
        $this->localApp(['server_id' => self::SERVER_ID]);

        try {
            $this->service()->agentify(['app_id' => self::APP_ID]);
            $this->fail('app bukan legacy local harus ditolak');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('bukan app legacy', $e->getMessage());
        }

        $this->assertSame([], $this->handler->calls);
        $this->assertSame([], $this->docker->ops);
        $this->assertSame([], $this->localSide->calls);
        $this->assertSame([], $this->agentSide->calls);
    }

    public function testDifferentVolumeSetIsRejectedAsHostDaemonMismatch(): void
    {
        $this->localApp();
        $this->handler->replyVolumes(['demo_other']);

        try {
            $this->service()->agentify(['app_id' => self::APP_ID]);
            $this->fail('volume agent berbeda harus ditolak sebagai mismatch');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('tidak cocok', $e->getMessage());
            $this->assertStringContainsString('host/daemon', $e->getMessage());
            $this->assertStringNotContainsString('Docker Engine', $e->getMessage());
        }

        $this->assertSame([], $this->localSide->calls);
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame(ServerStore::LOCAL_ID, $this->apps->find(self::APP_ID)['server_id']);
    }

    public function testAgentConnectivityErrorIsReportedAsConnectivityNotMismatch(): void
    {
        $this->localApp();
        $this->handler->fail = true;

        try {
            $this->service()->agentify(['app_id' => self::APP_ID]);
            $this->fail('agent tak terjangkau harus melempar galat konektivitas');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('server agent', $e->getMessage());
            $this->assertStringNotContainsString('tidak cocok', $e->getMessage());
        }

        $this->assertSame([], $this->localSide->calls);
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame(ServerStore::LOCAL_ID, $this->apps->find(self::APP_ID)['server_id']);
    }

    public function testEngineConnectivityErrorIsReportedSeparately(): void
    {
        $this->localApp();
        $this->docker->fail = true;

        try {
            $this->service()->agentify(['app_id' => self::APP_ID]);
            $this->fail('Engine lokal tak terjangkau harus melempar galat konektivitas');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Docker Engine', $e->getMessage());
            $this->assertStringNotContainsString('tidak cocok', $e->getMessage());
        }

        $this->assertSame([], $this->handler->calls);
        $this->assertSame([], $this->localSide->calls);
    }

    public function testAgentDeployFailureRollsBackToLocalAndCleansAgentWithoutVolume(): void
    {
        $this->localApp();
        $this->handler->replyVolumes(['demo_data']);
        $this->agentSide->deployError = new RuntimeException('deploy agent gagal (uji)');
        $this->localSide->stateDoc = self::localState(8080);

        $summary = $this->service()->agentify(['app_id' => self::APP_ID]);

        $this->assertSame([], $summary['agentified']);
        $this->assertCount(1, $summary['failed']);
        $failed = $summary['failed'][0];
        $this->assertTrue((bool) $failed['rolled_back']);
        $this->assertStringContainsString('deploy agent gagal', (string) $failed['error']);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame(ServerStore::LOCAL_ID, $stored['server_id'], 'rollback mengembalikan server_id');
        $this->assertSame('running', $stored['status']);
        $this->assertSame('demo.example.test', $stored['custom_domain']);
        $this->assertSame([['service' => 'web', 'container' => 80, 'host' => 8080]], $stored['host_ports']);
        $this->assertSame(['docker-compose.yml'], $stored['compose_files'], 'compose_files lama dipulihkan');

        // Agent: pull lalu deploy (gagal); state tidak ditarik.
        $this->assertSame(['pull', 'deploy'], $this->agentSide->stages());
        // Lokal: stop → push → (switch) → rollback deploy → start → state.
        $this->assertSame(['stop', 'push', 'deploy', 'start', 'state'], $this->localSide->stages());

        // Container agent dibersihkan tanpa volume (closure menerima daftar volume bukti).
        $this->assertCount(1, $this->teardownCalls);
        $this->assertSame(self::PROJECT, $this->teardownCalls[0]['app']);
        $this->assertSame(['demo_data'], $this->teardownCalls[0]['volumes']);

        // Container lokal hanya dihapus sekali, tanpa volume.
        $removes = array_values(array_filter(
            $this->docker->ops,
            static fn (string $op): bool => str_starts_with($op, 'remove:')
        ));
        $this->assertCount(1, $removes);
        $this->assertStringEndsWith(':no-volumes', $removes[0]);

        $records = $this->recordFiles();
        $this->assertCount(1, $records);
        $record = json_decode((string) file_get_contents($records[0]), true);
        $this->assertIsArray($record);
        $this->assertSame('error', $record['status']);
        $this->assertTrue((bool) $record['rolled_back']);

        $this->assertLockFree(self::APP_ID);
    }

    public function testPullSkippedByOldAgentFailsFastAndRollsBack(): void
    {
        $this->localApp();
        $this->handler->replyVolumes(['demo_data']);
        $this->agentSide->pullFiles = ['status' => 'skipped', 'paths' => [], 'snapshot' => null];
        $this->localSide->stateDoc = self::localState(8080);

        $summary = $this->service()->agentify(['app_id' => self::APP_ID]);

        $this->assertSame([], $summary['agentified']);
        $this->assertCount(1, $summary['failed']);
        $this->assertTrue((bool) $summary['failed'][0]['rolled_back']);
        $error = (string) $summary['failed'][0]['error'];
        $this->assertStringContainsString('include_app_dir', $error);
        $this->assertStringContainsString('versi lama', $error);
        $this->assertStringContainsString(self::SERVER_ID, $error);
        $this->assertStringContainsString('status: skipped', $error);

        // Berhenti setelah pull: deploy agent tidak dijalankan.
        $this->assertSame(['pull'], $this->agentSide->stages());
        $this->assertSame(ServerStore::LOCAL_ID, $this->apps->find(self::APP_ID)['server_id']);
    }

    public function testHostPortsAreReconciledFromActualAgentContainersWithWarning(): void
    {
        $this->localApp();
        $this->handler->replyVolumes(['demo_data']);
        // Deploy berhasil, tetapi container publish 51001 (bukan 51000 rencana).
        $this->agentSide->stateDoc = self::agentState(51001);

        $summary = $this->service()->agentify(['app_id' => self::APP_ID]);

        $this->assertSame([], $summary['failed'], (string) json_encode($summary['failed']));
        $this->assertCount(1, $summary['agentified']);
        $warning = (string) $summary['agentified'][0]['warning'];
        $this->assertStringContainsString('host_ports disesuaikan', $warning);
        $this->assertStringContainsString('vhost', $warning);
        $this->assertStringContainsString('51001', $warning);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame([['service' => 'web', 'container' => 80, 'host' => 51001]], $stored['host_ports']);
    }

    public function testDryRunDoesNotWriteOrDeleteAnything(): void
    {
        $this->localApp();
        $before = $this->apps->find(self::APP_ID);
        $this->handler->replyVolumes(['demo_data']);

        $summary = $this->service()->agentify(['app_id' => self::APP_ID, 'dry_run' => true]);

        $this->assertTrue($summary['dry_run']);
        $this->assertCount(1, $summary['agentified']);
        $planned = $summary['agentified'][0];
        $this->assertSame(AgentifyService::STATUS_PLANNED, $planned['status']);
        $this->assertSame([self::PROJECT . '-web-1'], $planned['containers']);
        $this->assertSame(['demo_data'], $planned['volumes']);
        $this->assertSame([['service' => 'web', 'container' => 80, 'host' => 51000]], $planned['ports']);

        $this->assertSame($before, $this->apps->find(self::APP_ID), 'dry-run tidak boleh menulis store');
        $this->assertSame([], $this->localSide->calls);
        $this->assertSame([], $this->agentSide->calls);
        foreach ($this->docker->ops as $op) {
            $this->assertMatchesRegularExpression('/^(list|volumes):/', $op, 'dry-run hanya boleh membaca Engine');
        }
        $this->assertSame([], $this->recordFiles(), 'dry-run tidak boleh menulis rekaman');
        $this->assertFileDoesNotExist($this->tmp . '/apps/' . self::PROJECT . '/docker-compose.override.ports.yml');
    }

    public function testBusyAppIsSkippedWithoutIo(): void
    {
        $this->localApp(['status' => 'deploying']);

        $summary = $this->service()->agentify(['app_id' => self::APP_ID]);

        $this->assertSame([], $summary['agentified']);
        $this->assertCount(1, $summary['skipped']);
        $this->assertStringContainsString('deploying', (string) $summary['skipped'][0]['reason']);
        $this->assertSame([], $this->handler->calls, 'guard sibuk sebelum preflight HTTP');
        $this->assertSame([], $this->docker->ops);
        $this->assertSame([], $this->localSide->calls);
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame(ServerStore::LOCAL_ID, $this->apps->find(self::APP_ID)['server_id']);
    }

    public function testLockSetupFailureIsConfigurationError(): void
    {
        $this->localApp();
        $this->handler->replyVolumes(['demo_data']);

        $blocked = $this->tmp . '/bukan-direktori';
        file_put_contents($blocked, 'x');

        try {
            $this->service(new MigrationLock($blocked))->agentify(['app_id' => self::APP_ID]);
            $this->fail('setup lock gagal harus melempar InvalidArgumentException (exit 2 di CLI)');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Tidak bisa menyiapkan direktori lock', $e->getMessage());
        }

        $this->assertSame([], $this->localSide->calls, 'setup lock gagal: tidak ada efek samping');
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame(ServerStore::LOCAL_ID, $this->apps->find(self::APP_ID)['server_id']);
        $this->assertSame([], $this->recordFiles());
    }

    public function testPerAppLockRejectsConcurrentAgentifyAsSkipped(): void
    {
        $this->localApp();
        $this->handler->replyVolumes(['demo_data']);

        $lock = new MigrationLock($this->tmp . '/locks');
        $handle = $lock->acquire(self::APP_ID);
        try {
            $summary = $this->service()->agentify(['app_id' => self::APP_ID]);
        } finally {
            $lock->release($handle);
        }

        $this->assertSame([], $summary['agentified']);
        $this->assertCount(1, $summary['skipped']);
        $this->assertStringContainsString('proses lain', (string) $summary['skipped'][0]['reason']);
        $this->assertSame([], $this->localSide->calls, 'lock busy: tidak ada efek samping');
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame(ServerStore::LOCAL_ID, $this->apps->find(self::APP_ID)['server_id']);
    }

    public function testBackupRemapDoesNotOverwriteAgentTargets(): void
    {
        $this->localApp();
        $this->handler->replyVolumes(['demo_data']);
        $this->agentSide->stateDoc = self::agentState(51000);

        // Target scope agent sudah ada: tidak boleh ditimpa.
        $this->selection->setScheduled('demo_data', true, 'local-user');
        $this->selection->setScheduled('demo_data', false, 'agent-user', self::SERVER_ID);
        $this->registry->upsertMany([
            'demo_data' => ['project' => 'local-old', 'app_id' => self::APP_ID, 'app_name' => self::PROJECT],
        ]);
        $this->registry->upsertMany([
            'demo_data' => ['project' => 'agent-old'],
        ], self::SERVER_ID);

        $summary = $this->service()->agentify(['app_id' => self::APP_ID]);

        $this->assertSame([], $summary['failed'], (string) json_encode($summary['failed']));
        $warnings = implode(' ', (array) $summary['warnings']);
        $this->assertStringContainsString('target_exists', $warnings);

        $this->assertTrue($this->selection->isScheduled('demo_data'));
        $this->assertFalse($this->selection->isScheduled('demo_data', self::SERVER_ID));

        $registry = $this->registry->read();
        $this->assertSame('local-old', $registry['demo_data']['project']);
        $this->assertSame('agent-old', $registry[self::SERVER_ID . '::demo_data']['project']);
    }

    /**
     * `origin=folder` memakai folder milik host ini (tidak dipindahkan sebagai
     * project compose terkelola) ⇒ ditolak di preflight, tanpa I/O apa pun.
     */
    public function testFolderOriginIsRejectedBeforeAnyIo(): void
    {
        $this->localApp(['origin' => 'folder', 'compose_dir' => $this->tmp . '/apps/' . self::PROJECT]);
        $before = $this->apps->find(self::APP_ID);

        try {
            $this->service()->agentify(['app_id' => self::APP_ID]);
            $this->fail('app origin=folder harus ditolak (InvalidArgumentException)');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('origin=folder', $e->getMessage());
        }

        $this->assertSame([], $this->handler->calls, 'penolakan origin sebelum HTTP agent');
        $this->assertSame([], $this->docker->ops, 'penolakan origin sebelum membaca Engine');
        $this->assertSame([], $this->localSide->calls);
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame([], $this->recordFiles(), 'penolakan origin tidak boleh menulis rekaman');
        $this->assertSame($before, $this->apps->find(self::APP_ID), 'penolakan origin tidak boleh menulis store');
    }

    /**
     * `origin=imported` adalah project compose eksternal yang tidak dikelola
     * Rames ⇒ ditolak di preflight, tanpa efek samping.
     */
    public function testImportedOriginIsRejectedBeforeAnyIo(): void
    {
        $this->localApp(['origin' => 'imported']);
        $before = $this->apps->find(self::APP_ID);

        try {
            $this->service()->agentify(['app_id' => self::APP_ID]);
            $this->fail('app origin=imported harus ditolak (InvalidArgumentException)');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('origin=imported', $e->getMessage());
        }

        $this->assertSame([], $this->handler->calls, 'penolakan origin sebelum HTTP agent');
        $this->assertSame([], $this->docker->ops, 'penolakan origin sebelum membaca Engine');
        $this->assertSame([], $this->localSide->calls);
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame([], $this->recordFiles(), 'penolakan origin tidak boleh menulis rekaman');
        $this->assertSame($before, $this->apps->find(self::APP_ID), 'penolakan origin tidak boleh menulis store');
    }

    /**
     * Dua server agent menunjuk daemon/host yang sama ⇒ target ambigu wajib
     * dipilih eksplisit `--server`; tanpa itu ditolak sebelum efek samping.
     */
    public function testMultipleMatchingAgentsRequireExplicitServer(): void
    {
        $this->localApp();
        $this->secondAgent();
        $this->handler->replyVolumes(['demo_data'])->replyVolumes(['demo_data']);
        $before = $this->apps->find(self::APP_ID);

        try {
            $this->service()->agentify(['app_id' => self::APP_ID]);
            $this->fail('lebih dari satu kandidat agent tanpa --server harus ditolak');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('--server', $e->getMessage());
            $this->assertStringContainsString(self::SERVER_ID, $e->getMessage());
            $this->assertStringContainsString(self::SECOND_SERVER_ID, $e->getMessage());
        }

        $this->assertCount(2, $this->handler->calls, 'kedua kandidat diperiksa untuk bukti daemon');
        $this->assertSame([], $this->localSide->calls);
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame($before, $this->apps->find(self::APP_ID), 'target ambigu tidak boleh menulis store');
        foreach ($this->docker->ops as $op) {
            $this->assertMatchesRegularExpression('/^(list|volumes):/', $op, 'hanya baca Engine: ' . $op);
        }
        $this->assertSame([], $this->recordFiles());
        $this->assertLockFree(self::APP_ID);
    }

    /**
     * `--server=<id>` menyelesaikan ambiguitas: preflight lolos dan hanya server
     * terpilih yang dibuktikan (satu panggilan HTTP).
     */
    public function testExplicitServerResolvesAmbiguousAgents(): void
    {
        $this->localApp();
        $this->secondAgent();
        $this->handler->replyVolumes(['demo_data']);
        $this->agentSide->stateDoc = self::agentState(51000);

        $summary = $this->service()->agentify([
            'app_id' => self::APP_ID,
            'server_id' => self::SERVER_ID,
        ]);

        $this->assertSame([], $summary['failed'], (string) json_encode($summary['failed']));
        $this->assertCount(1, $summary['agentified']);
        $this->assertSame(self::SERVER_ID, $summary['agentified'][0]['server_id']);
        $this->assertSame(AgentifyService::STATUS_DONE, $summary['agentified'][0]['run_status']);
        $this->assertCount(1, $this->handler->calls, 'hanya server terpilih yang dibuktikan');
        $this->assertSame(self::SERVER_ID, $this->apps->find(self::APP_ID)['server_id']);
    }

    /**
     * `--dry-run` pun tidak boleh menulis/menghapus apa pun saat target ambigu:
     * penolakan terjadi sebelum rencana/side effect, bukan setelah sebagian aksi.
     */
    public function testAmbiguousAgentTargetWithDryRunWritesNothing(): void
    {
        $this->localApp();
        $this->secondAgent();
        $this->handler->replyVolumes(['demo_data'])->replyVolumes(['demo_data']);
        $before = $this->apps->find(self::APP_ID);

        try {
            $this->service()->agentify(['app_id' => self::APP_ID, 'dry_run' => true]);
            $this->fail('dry-run dengan target ambigu harus tetap ditolak');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('--server', $e->getMessage());
        }

        $this->assertSame($before, $this->apps->find(self::APP_ID), 'dry-run ambigu tidak boleh menulis store');
        $this->assertSame([], $this->localSide->calls);
        $this->assertSame([], $this->agentSide->calls);
        foreach ($this->docker->ops as $op) {
            $this->assertMatchesRegularExpression('/^(list|volumes):/', $op, 'dry-run hanya boleh membaca Engine: ' . $op);
        }
        $this->assertSame([], $this->recordFiles(), 'dry-run tidak boleh menulis rekaman');
        $this->assertFileDoesNotExist(
            $this->tmp . '/apps/' . self::PROJECT . '/docker-compose.override.ports.yml',
            'dry-run ambigu tidak boleh menulis override port'
        );
    }

    /**
     * Rencana port `udp` (jalur agentify/`RelocationSupport::syncHostPorts`):
     * state agent tidak membawa `Type` — host sama ⇒ protokol rencana
     * dipertahankan dan **tidak** ada warning palsu.
     */
    public function testUdpPlanKeepsProtocolWhenAgentStateDropsType(): void
    {
        file_put_contents(
            $this->tmp . '/apps/' . self::PROJECT . '/docker-compose.yml',
            "services:\n  dns:\n    image: coredns/coredns:1.11\n    ports:\n      - \"5353:53/udp\"\n"
        );
        $this->localApp([
            'host_ports' => [['service' => 'dns', 'container' => 53, 'host' => 5353, 'protocol' => 'udp']],
            'primary_service' => 'dns',
            'primary_port' => 53,
            'containers' => [[
                'service_name' => 'dns',
                'container_name' => 'demo-web-1',
                'ports' => [['host' => 5353, 'container' => 53, 'protocol' => 'udp']],
                'status' => 'running',
            ]],
        ]);
        $this->handler->replyVolumes(['demo_data']);
        // Deploy agent mempublikasikan port rencana (51000); state tanpa `Type`.
        $this->agentSide->stateDoc = self::agentState(51000, 'dns', 53);

        $summary = $this->service()->agentify(['app_id' => self::APP_ID]);

        $this->assertSame([], $summary['failed'], (string) json_encode($summary['failed']));
        $this->assertSame([], $summary['warnings'], 'host sama (protokol hilang di state) tidak boleh memicu warning');
        $this->assertSame('', (string) $summary['agentified'][0]['warning']);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame(
            [['service' => 'dns', 'container' => 53, 'host' => 51000, 'protocol' => 'udp']],
            $stored['host_ports'],
            'entri rencana ber-protokol udp dipertahankan saat host cocok'
        );
    }

    /**
     * Host aktual berbeda dari rencana: host mengikuti aktual, protokol `udp`
     * rencana dipertahankan, dan warning vhost muncul.
     */
    public function testChangedAgentHostPortKeepsPlannedUdpProtocolAndWarns(): void
    {
        file_put_contents(
            $this->tmp . '/apps/' . self::PROJECT . '/docker-compose.yml',
            "services:\n  dns:\n    image: coredns/coredns:1.11\n    ports:\n      - \"5353:53/udp\"\n"
        );
        $this->localApp([
            'host_ports' => [['service' => 'dns', 'container' => 53, 'host' => 5353, 'protocol' => 'udp']],
            'primary_service' => 'dns',
            'primary_port' => 53,
            'containers' => [[
                'service_name' => 'dns',
                'container_name' => 'demo-web-1',
                'ports' => [['host' => 5353, 'container' => 53, 'protocol' => 'udp']],
                'status' => 'running',
            ]],
        ]);
        $this->handler->replyVolumes(['demo_data']);
        // Container agent mempublikasikan 51001, bukan rencana 51000.
        $this->agentSide->stateDoc = self::agentState(51001, 'dns', 53);

        $summary = $this->service()->agentify(['app_id' => self::APP_ID]);

        $this->assertSame([], $summary['failed'], (string) json_encode($summary['failed']));
        $warning = (string) $summary['agentified'][0]['warning'];
        $this->assertStringContainsString('host_ports disesuaikan', $warning);
        $this->assertStringContainsString('51001', $warning);
        $this->assertStringContainsString('udp', $warning);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame(
            [['service' => 'dns', 'container' => 53, 'host' => 51001, 'protocol' => 'udp']],
            $stored['host_ports'],
            'host mengikuti aktual, protokol rencana (udp) dipertahankan'
        );
    }

    // ==================================================================
    // Helper
    // ==================================================================

    private function service(?MigrationLock $lock = null): AgentifyService
    {
        $server = $this->servers->find(self::SERVER_ID);
        $this->assertNotNull($server);

        return new AgentifyService(
            apps: $this->apps,
            servers: $this->servers,
            repo: $this->repo,
            client: new AgentClient(
                $server,
                $this->handler,
                10,
                new TlsPinMaterializer($this->tmp . '/agent-tls')
            ),
            docker: $this->docker,
            lock: $lock ?? new MigrationLock($this->tmp . '/locks'),
            localSide: fn (array $app): MigrationSide => $this->localSide,
            agentSide: fn (array $server, array $app): MigrationSide => $this->agentSide,
            logger: function (string $stage, string $message): void {
                $this->events[] = 'log:' . $stage;
            },
            recordDir: $this->tmp . '/agentify',
            selection: $this->selection,
            registry: $this->registry,
            appsPath: $this->tmp . '/apps',
            agentTeardown: function (array $server, array $app, array $volumes): void {
                $this->teardownCalls[] = [
                    'server' => (string) ($server['id'] ?? ''),
                    'app' => (string) ($app['name'] ?? ''),
                    'volumes' => array_values(array_map('strval', $volumes)),
                ];
            },
        );
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function localApp(array $overrides = []): array
    {
        return $this->apps->create(array_merge([
            'id' => self::APP_ID,
            'name' => self::PROJECT,
            'server_id' => ServerStore::LOCAL_ID,
            'source' => 'git',
            'repo_url' => 'git@example.test:demo.git',
            'branch' => 'main',
            'compose_files' => ['docker-compose.yml'],
            'subdomain' => 'demo',
            'custom_domain' => 'demo.example.test',
            'custom_domains' => [['domain' => 'alt.example.test']],
            'primary_service' => 'web',
            'primary_port' => 80,
            'container_prefix' => 'demo',
            'ssl_status' => 'active',
            'limits' => ['web' => ['cpus' => 1]],
            'env' => ['APP_ENV' => 'prod'],
            'status' => 'running',
            'stage' => null,
            'message' => '',
            'containers' => [[
                'service_name' => 'web',
                'container_name' => 'demo-web-1',
                'ports' => [['host' => 8080, 'container' => 80]],
                'status' => 'running',
            ]],
            'deploy_history' => [],
            'host_ports' => [['service' => 'web', 'container' => 80, 'host' => 8080]],
        ], $overrides));
    }

    /**
     * @return array<string,mixed>
     */
    private static function agentState(int $hostPort, string $service = 'web', int $container = 80): array
    {
        return [
            'status' => 'running',
            'stage' => '',
            'message' => 'deployed di agent',
            'error' => null,
            'ssl_status' => 'active',
            'containers' => [[
                'service_name' => $service,
                'container_name' => 'demo-web-1',
                'ports' => [['host' => $hostPort, 'container' => $container]],
                'status' => 'running',
            ]],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function localState(int $hostPort): array
    {
        return [
            'status' => 'running',
            'stage' => '',
            'message' => 'dipulihkan di local',
            'error' => null,
            'containers' => [[
                'service_name' => 'web',
                'container_name' => 'demo-web-1',
                'ports' => [['host' => $hostPort, 'container' => 80]],
                'status' => 'running',
            ]],
        ];
    }

    private function seedBackupEntries(): void
    {
        $this->selection->setScheduled('demo_data', true, 'u1');
        $this->registry->upsertMany([
            'demo_data' => [
                'project' => self::PROJECT,
                'app_id' => self::APP_ID,
                'app_name' => self::PROJECT,
                'strategy' => 'snapshot',
            ],
        ]);
    }

    /**
     * Server agent kedua yang (pada handler tiruan) melaporkan volume project
     * sama ⇒ kandidat ambigu "host/daemon sama" untuk preflight `--server`.
     */
    private function secondAgent(): void
    {
        $this->servers->create([
            'id' => self::SECOND_SERVER_ID,
            'name' => self::SECOND_SERVER_ID,
            'kind' => 'agent',
            'enabled' => true,
            'base_url' => 'https://srv-b.test:8443',
            'token' => 'agt_uji_agentify_456',
            'tls_cert_pem' => self::pem(),
            'capabilities' => ['deploy', 'migration_push', 'migration_pull'],
            'agent_version' => '0.1.0',
            'min_control_plane_version' => '0.1.0',
            'port_range' => ['start' => 52000, 'end' => 52050],
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    private static function engineRow(string $id, bool $running): array
    {
        return [
            'Id' => $id,
            'Names' => ['/' . self::PROJECT . '-web-1'],
            'State' => $running ? 'running' : 'exited',
            'Status' => $running ? 'Up 1 minute' : 'Exited (0)',
            'Labels' => [
                'com.docker.compose.project' => self::PROJECT,
                'com.docker.compose.service' => 'web',
            ],
            'Ports' => [['PublicPort' => 8080, 'PrivatePort' => 80, 'Type' => 'tcp']],
        ];
    }

    /** @return array<int,string> */
    private function recordFiles(): array
    {
        return glob($this->tmp . '/agentify/*.json') ?: [];
    }

    /**
     * Lock per app benar-benar bebas: acquire di path yang sama harus sukses lalu
     * dilepas (assertion nyata).
     */
    private function assertLockFree(string $appId): void
    {
        $lock = new MigrationLock($this->tmp . '/locks');
        $handle = $lock->acquire($appId);
        try {
            $this->assertIsResource($handle, 'lock per app wajib bebas setelah agentify selesai/gagal');
        } finally {
            $lock->release($handle);
        }
    }

    private function indexOfEvent(string $event): int
    {
        $index = array_search($event, $this->events, true);

        return $index === false ? -1 : (int) $index;
    }

    private static function pem(): string
    {
        if (self::$pem !== null) {
            return self::$pem;
        }

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'agent.test'], $key, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $exported);

        return self::$pem = (string) $exported;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
