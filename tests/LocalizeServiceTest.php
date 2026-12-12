<?php
declare(strict_types=1);

namespace Tests;

use app\library\Agent\AgentClient;
use app\library\Agent\TlsPinMaterializer;
use app\library\Backup\BackupRegistry;
use app\library\Backup\BackupSelection;
use app\library\Docker\DockerClient;
use app\library\Deploy\ServerResolver;
use app\library\Relocate\LocalizeService;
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
 * Handler Guzzle tiruan (tanpa jaringan) untuk endpoint GET agent yang dipakai
 * bukti host/daemon sama (`/apps/{id}`, `/volumes`).
 */
final class LocalizeAgentHandler
{
    /** @var array<int,array{method:string,path:string,query:string}> */
    public array $calls = [];

    /** @var list<GuzzleResponse> */
    private array $queue = [];

    /**
     * @param array<string,mixed> $body
     */
    public function reply(int $status, array $body): self
    {
        $this->queue[] = new GuzzleResponse(
            $status,
            ['Content-Type' => 'application/json'],
            (string) json_encode($body)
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

        if ($this->queue === []) {
            throw new RuntimeException('LocalizeAgentHandler: antrean respons habis');
        }

        return Create::promiseFor(array_shift($this->queue));
    }
}

/**
 * Engine API tiruan: container/volume per project + jejak operasi destruktif.
 * Metode yang tidak boleh dipanggil localize melempar.
 */
final class LocalizeFakeDocker extends DockerClient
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
        throw new RuntimeException('localize tidak boleh memindai seluruh container (harus per project)');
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
final class LocalizeRecordingSide implements MigrationSide
{
    /** @var array<int,array{0:string,1?:mixed}> */
    public array $calls = [];

    public ?RuntimeException $deployError = null;

    public ?RuntimeException $pushError = null;

    /** @var callable|null */
    public $deployHook = null;

    /** @var callable|null peniru restore snapshot (dipanggil setelah pull) */
    public $pullHook = null;

    /** @var array<string,mixed>|null hasil `MigrationFiles::push()` pengganti (simulasi agent lama) */
    public ?array $pushFiles = null;

    /** @var array<string,mixed>|null hasil `MigrationFiles::pull()` pengganti (simulasi agent lama) */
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
            'ports' => [['host' => 8080, 'container' => 80]],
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
        if (is_callable($this->deployHook)) {
            ($this->deployHook)($app);
        }
        if ($this->deployError !== null) {
            throw $this->deployError;
        }

        return $this->patch;
    }

    public function teardown(array $app): void
    {
        $this->calls[] = ['teardown'];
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
        if (is_callable($this->pullHook)) {
            ($this->pullHook)($app, $includeAppDir);
        }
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
 * Fitur `localize`: konsolidasi app server agent → scope `local` pada host yang
 * sama.
 *
 * Kontrak yang dikunci:
 *  1. bukti host/daemon sama wajib (container & volume) — gagal ⇒ app ditolak
 *     tanpa efek samping;
 *  2. alur sukses: stop → push **files-only** → switch `server_id=local` →
 *     hapus container (tanpa volume) → pull berkas → deploy → state lokal →
 *     remap backup; metadata (SSL/domain/primary/prefix/env) dipertahankan;
 *  3. rollback setelah switch: `server_id` kembali, container lokal dibersihkan
 *     tanpa volume, agent di-deploy+start, state agent ditarik;
 *  4. dry-run nol tulis/hapus; busy guard & lock per app.
 *
 * Seluruh state di `/tmp`; agent = handler Guzzle tiruan, Docker = Engine tiruan,
 * sisi migrasi = fake, store backup = SQLite temp.
 */
class LocalizeServiceTest extends TestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718';
    private const SERVER_ID = 'srv-a';
    private const PROJECT = 'demo';

    private string $tmp = '';
    private string $db = '';
    private AppStore $apps;
    private ServerStore $servers;
    private LocalizeAgentHandler $handler;
    private LocalizeFakeDocker $docker;
    private LocalizeRecordingSide $agentSide;
    private LocalizeRecordingSide $localSide;
    private MigrationRepo $repo;
    private BackupSelection $selection;
    private BackupRegistry $registry;

    /** @var array<int,string> */
    private array $events = [];

    private static ?string $pem = null;

    protected function setUp(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();

        $this->tmp = sys_get_temp_dir() . '/rames_localize_' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/database', 0777, true);
        mkdir($this->tmp . '/apps/' . self::PROJECT, 0777, true);
        mkdir($this->tmp . '/agent-tls', 0777, true);

        // Compose base app (sumber rencana port lokal).
        file_put_contents(
            $this->tmp . '/apps/' . self::PROJECT . '/docker-compose.yml',
            "services:\n  web:\n    image: nginx:alpine\n    ports:\n      - \"8080:80\"\n"
        );

        $this->db = $this->tmp . '/database/rames.sqlite';
        $this->apps = new AppStore($this->db);
        $this->servers = new ServerStore($this->db);
        $this->servers->update(ServerStore::LOCAL_ID, static function (array &$row): void {
            $row['port_range'] = ['start' => 41100, 'end' => 41150];
        });
        $this->servers->create([
            'id' => self::SERVER_ID,
            'name' => self::SERVER_ID,
            'kind' => 'agent',
            'enabled' => true,
            'base_url' => 'https://srv-a.test:8443',
            'token' => 'agt_uji_localize_123',
            'tls_cert_pem' => self::pem(),
            'capabilities' => ['deploy', 'migration_push', 'migration_pull'],
            'agent_version' => '0.1.0',
            'min_control_plane_version' => '0.1.0',
        ]);

        $this->handler = new LocalizeAgentHandler();
        $this->docker = new LocalizeFakeDocker();
        $this->events = [];
        $note = function (string $event): void {
            $this->events[] = $event;
        };

        $this->docker->rowsByProject[self::PROJECT] = [self::engineRow('src1', true)];
        $this->docker->volumesByProject[self::PROJECT] = ['demo_data'];
        $this->docker->note = $note;

        $this->agentSide = new LocalizeRecordingSide($note);
        $this->localSide = new LocalizeRecordingSide($note);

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

    public function testSameHostProofRejectsDifferentContainerNamesWithoutSideEffects(): void
    {
        $this->agentApp();
        $this->queueProof(['demo-web-2'], ['demo_data']);

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['localized']);
        $this->assertCount(1, $summary['failed']);
        $this->assertStringContainsString('tidak cocok', (string) $summary['failed'][0]['error']);
        $this->assertStringContainsString('host/daemon', (string) $summary['failed'][0]['error']);
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame([], $this->localSide->calls);
        $this->assertSame('srv-a', $this->apps->find(self::APP_ID)['server_id']);
        $this->assertSame([], $this->recordFiles(), 'preflight gagal tidak boleh menulis rekaman');
    }

    public function testSameHostProofRejectsDifferentVolumesWithoutSideEffects(): void
    {
        $this->agentApp();
        $this->queueProof(['demo-web-1'], ['demo_other']);

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['localized']);
        $this->assertCount(1, $summary['failed']);
        $this->assertStringContainsString('volume', strtolower((string) $summary['failed'][0]['error']));
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame('srv-a', $this->apps->find(self::APP_ID)['server_id']);
    }

    public function testSuccessfulLocalizeKeepsVolumesAndMetadataAndAllocatesLocalPort(): void
    {
        $this->agentApp();
        $this->seedBackupEntries();
        $this->queueProof(['demo-web-1'], ['demo_data']);

        // Deploy lokal "berhasil": Engine melaporkan container berjalan dengan
        // host port hasil alokasi.
        $this->localSide->deployHook = function (array $app): void {
            $hostPort = 0;
            foreach ((array) ($app['containers'] ?? []) as $container) {
                foreach ((array) ($container['ports'] ?? []) as $port) {
                    $hostPort = (int) ($port['host'] ?? 0);
                }
            }
            $this->docker->rowsByProject[self::PROJECT] = [self::engineRow('local1', true, $hostPort)];
            $this->events[] = 'docker:deploy-rows';
        };

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['failed'], (string) json_encode($summary['failed']));
        $this->assertCount(1, $summary['localized']);
        $row = $summary['localized'][0];
        $this->assertSame(LocalizeService::STATUS_DONE, $row['run_status']);
        $this->assertSame('running', $row['status']);

        // Urutan: agent stop → push files-only → (switch) → hapus container →
        // pull → deploy → state lokal.
        $this->assertSame(['stop', 'push'], $this->agentSide->stages());
        $this->assertSame(false, $this->agentSide->calls[1][3], 'push wajib files-only (include_volumes=false)');
        $this->assertTrue($this->agentSide->calls[1][4], 'push wajib seluruh direktori app (include_app_dir=true)');
        $this->assertSame(['pull', 'deploy'], $this->localSide->stages());
        $this->assertSame(false, $this->localSide->calls[0][3], 'pull wajib files-only (include_volumes=false)');
        $this->assertTrue($this->localSide->calls[0][4], 'pull wajib seluruh direktori app (include_app_dir=true)');

        $removeIndex = $this->indexOfEvent('docker:remove:src1:no-volumes');
        $pullIndex = $this->indexOfEvent('side:pull');
        $deployIndex = $this->indexOfEvent('side:deploy');
        $stateListIndex = $this->lastIndexOfEvent('docker:list:' . self::PROJECT);
        $stopIndex = $this->indexOfEvent('side:stop');
        $pushIndex = $this->indexOfEvent('side:push');
        $this->assertGreaterThanOrEqual(0, $removeIndex, 'container sumber harus dihapus');
        $this->assertGreaterThan($stopIndex, $pushIndex, 'push setelah stop agent');
        $this->assertGreaterThan($pushIndex, $removeIndex, 'container dihapus setelah snapshot berkas');
        $this->assertGreaterThan($removeIndex, $pullIndex, 'pull berkas setelah container dihapus');
        $this->assertGreaterThan($pullIndex, $deployIndex, 'deploy setelah pull');
        $this->assertGreaterThan($deployIndex, $stateListIndex, 'state lokal ditarik setelah deploy');

        // Tidak ada penghapusan volume: setiap removeContainer memakai v=0.
        foreach ($this->docker->ops as $op) {
            if (str_starts_with($op, 'remove:')) {
                $this->assertStringEndsWith(':no-volumes', $op, 'volume tidak boleh dihapus: ' . $op);
            }
        }

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame(ServerStore::LOCAL_ID, $stored['server_id']);
        $this->assertSame('running', $stored['status']);
        $this->assertSame('', $stored['stage']);
        $this->assertStringContainsString('berjalan', strtolower((string) $stored['message']));

        // Metadata dipertahankan; port lokal baru dialokasikan dari rentang local.
        $this->assertSame('demo', $stored['subdomain']);
        $this->assertSame('demo.example.test', $stored['custom_domain']);
        $this->assertSame([['domain' => 'alt.example.test']], $stored['custom_domains']);
        $this->assertSame('web', $stored['primary_service']);
        $this->assertSame(80, $stored['primary_port']);
        $this->assertSame('demo', $stored['container_prefix']);
        $this->assertSame('active', $stored['ssl_status']);
        $this->assertSame('issued', $stored['custom_ssl_status']);
        $this->assertSame(['web' => ['cpus' => 1]], $stored['limits']);
        $this->assertSame(['APP_ENV' => 'prod'], $stored['env']);
        $this->assertSame('git@example.test:demo.git', $stored['repo_url']);

        $this->assertSame(
            [['service' => 'web', 'container' => 80, 'host' => 41100]],
            $stored['host_ports']
        );
        $this->assertSame(41100, \app\library\Docker\AppPorts::primaryHostPort($stored));

        // Override port lokal ditulis (dipakai compose saat deploy berikutnya).
        $portsOverride = $this->tmp . '/apps/' . self::PROJECT . '/docker-compose.override.ports.yml';
        $this->assertFileExists($portsOverride);
        $this->assertStringContainsString('41100:80', (string) file_get_contents($portsOverride));
        $this->assertContains('docker-compose.override.yml', (array) $stored['compose_files']);
        $this->assertContains('docker-compose.override.ports.yml', (array) $stored['compose_files']);

        // Remap backup scope agent → local.
        $this->assertTrue($this->selection->isScheduled('demo_data'));
        $this->assertFalse($this->selection->isScheduled('demo_data', self::SERVER_ID));
        $registry = $this->registry->read();
        $this->assertArrayHasKey('demo_data', $registry);
        $this->assertArrayNotHasKey(self::SERVER_ID . '::demo_data', $registry);
        $this->assertSame(ServerStore::LOCAL_ID, $registry['demo_data']['server_id']);

        $records = $this->recordFiles();
        $this->assertCount(1, $records);
        $record = json_decode((string) file_get_contents($records[0]), true);
        $this->assertIsArray($record);
        $this->assertSame('done', $record['status']);
        $this->assertSame(self::SERVER_ID, $record['from']);
        $this->assertSame(ServerStore::LOCAL_ID, $record['to']);
        $this->assertArrayNotHasKey('env', $record, 'rekaman tidak boleh memuat env app');

        // Lock per app dilepas setelah sukses.
        $this->assertLockFree(self::APP_ID);

        // Kasus port cocok (41100) tidak boleh menghasilkan warning apa pun.
        $this->assertSame([], $summary['warnings']);
    }

    /**
     * Reproduksi produksi: compose app **tanpa `volumes:`** (build context
     * `build: .`, mis. Next.js). Dulu `push` files-only melewati berkas
     * (`skipped`) sehingga direktori lokal kosong dan deploy gagal
     * ("Base compose tidak ditemukan"). `localize` wajib memakai mode seluruh
     * direktori app pada push **dan** pull.
     */
    public function testAppWithBuildOnlyComposeIsLocalizedWithWholeDirectoryMode(): void
    {
        // Compose sumber (root app agent berbeda dengan root app lokal).
        $compose = "services:\n  web:\n    build: .\n    image: demo:local\n";
        $localDir = $this->tmp . '/apps/' . self::PROJECT;
        @unlink($localDir . '/docker-compose.yml');
        @rmdir($localDir);
        $this->assertDirectoryDoesNotExist($localDir, 'target lokal belum punya direktori app');

        $agentDir = $this->tmp . '/agent-apps/' . self::PROJECT;
        mkdir($agentDir, 0777, true);
        file_put_contents($agentDir . '/docker-compose.yml', $compose);

        $this->agentApp();
        $this->queueProof(['demo-web-1'], ['demo_data']);

        // Tiru restore snapshot: berkas dari root app agent mendarat di root app
        // lokal (jalur restic sungguhan diuji di MigrationResticArgvTest).
        $this->localSide->pullHook = function (array $app, bool $includeAppDir) use ($agentDir, $localDir): void {
            $this->assertTrue($includeAppDir, 'pull localize wajib mode seluruh direktori app');
            @mkdir($localDir, 0777, true);
            copy($agentDir . '/docker-compose.yml', $localDir . '/docker-compose.yml');
        };
        $this->localSide->deployHook = function (): void {
            $this->docker->rowsByProject[self::PROJECT] = [self::engineRow('local1', true, 41100)];
        };

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['failed'], (string) json_encode($summary['failed']));
        $this->assertCount(1, $summary['localized']);
        $this->assertSame(LocalizeService::STATUS_DONE, $summary['localized'][0]['run_status']);

        $this->assertSame('push', $this->agentSide->calls[1][0]);
        $this->assertTrue($this->agentSide->calls[1][4], 'push wajib include_app_dir=true agar berkas tidak di-skip');
        $this->assertFalse($this->agentSide->calls[1][3], 'named volume tetap tidak disalin');
        $this->assertSame('pull', $this->localSide->calls[0][0]);
        $this->assertTrue($this->localSide->calls[0][4], 'pull wajib include_app_dir=true');

        $this->assertFileExists($localDir . '/docker-compose.yml', 'compose harus ada setelah pull (deploy lokal butuh base compose)');
        $this->assertSame($compose, (string) file_get_contents($localDir . '/docker-compose.yml'));
    }

    public function testEngineUnreachableIsReportedAsConnectivityErrorNotMismatch(): void
    {
        $this->agentApp();
        $this->docker->fail = true;

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['localized']);
        $this->assertCount(1, $summary['failed']);
        $error = (string) $summary['failed'][0]['error'];
        $this->assertStringContainsString('Docker Engine', $error);
        $this->assertStringNotContainsString('bukan host/daemon', $error);
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame('srv-a', $this->apps->find(self::APP_ID)['server_id']);
    }

    public function testPushFailureBeforeSwitchStartsAgentAndLeavesRecordIntact(): void
    {
        $this->agentApp();
        $this->queueProof(['demo-web-1'], ['demo_data']);
        $this->agentSide->pushError = new RuntimeException('push gagal (uji)');

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['localized']);
        $this->assertCount(1, $summary['failed']);
        $this->assertFalse((bool) $summary['failed'][0]['rolled_back'], 'belum switch ⇒ bukan rollback');
        $this->assertStringContainsString('push gagal', (string) $summary['failed'][0]['error']);

        // Stop → push (gagal) → start; tidak ada container yang dihapus.
        $this->assertSame(['stop', 'push', 'start'], $this->agentSide->stages());
        $this->assertSame([], $this->localSide->calls);
        foreach ($this->docker->ops as $op) {
            $this->assertDoesNotMatchRegularExpression('/^(remove|stop):/', $op, 'tidak boleh menghapus container');
        }

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame('srv-a', $stored['server_id']);
        $this->assertSame('running', $stored['status']);

        $records = $this->recordFiles();
        $this->assertCount(1, $records);
        $record = json_decode((string) file_get_contents($records[0]), true);
        $this->assertIsArray($record);
        $this->assertSame('error', $record['status']);
        $this->assertFalse((bool) $record['rolled_back']);
        $this->assertSame('srv-a', $record['server_id']);
    }

    public function testPushSkippedByOldAgentFailsFastAndRestartsAgentWithoutRollback(): void
    {
        $this->agentApp();
        $this->queueProof(['demo-web-1'], ['demo_data']);
        // Agent lama mengabaikan `include_app_dir` ⇒ MigrationFiles::push skipped.
        $this->agentSide->pushFiles = ['status' => 'skipped', 'paths' => [], 'snapshot' => null];

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['localized']);
        $this->assertCount(1, $summary['failed']);
        $this->assertFalse((bool) $summary['failed'][0]['rolled_back'], 'belum switch ⇒ bukan rollback');
        $error = (string) $summary['failed'][0]['error'];
        $this->assertStringContainsString('include_app_dir', $error);
        $this->assertStringContainsString('versi lama', $error);
        $this->assertStringContainsString('agent', $error);
        $this->assertStringContainsString(self::SERVER_ID, $error);
        $this->assertStringContainsString('status: skipped', $error);

        // Fail-fast: berhenti setelah push; app agent di-start kembali.
        $this->assertSame(['stop', 'push', 'start'], $this->agentSide->stages());
        $this->assertSame([], $this->localSide->calls, 'tidak lanjut ke switch/pull/deploy');

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame(self::SERVER_ID, $stored['server_id']);
        $this->assertSame('running', $stored['status']);
    }

    public function testPushWithEmptySnapshotFailsFastInsteadOfDeployingEmptyDirectory(): void
    {
        $this->agentApp();
        $this->queueProof(['demo-web-1'], ['demo_data']);
        $this->agentSide->pushFiles = ['status' => 'ok', 'paths' => [], 'snapshot' => null];

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['localized']);
        $this->assertCount(1, $summary['failed']);
        $error = (string) $summary['failed'][0]['error'];
        $this->assertStringContainsString('snapshot kosong', $error);
        $this->assertStringContainsString('include_app_dir', $error);
        $this->assertSame(['stop', 'push', 'start'], $this->agentSide->stages());
        $this->assertSame([], $this->localSide->calls);
    }

    /**
     * Regresi produksi: respons `GET /jobs/{id}` agent lama tidak memuat
     * `result` (worker tetap sukses & membuat snapshot), sehingga `files`
     * kosong. Pesan tidak boleh menyalahkan "snapshot kosong" — yang hilang
     * adalah laporan hasil dari agent. Tetap fail-fast (jangan deploy direktori
     * kosong).
     */
    public function testPushWithoutReportedResultFailsWithAgentVersionMessage(): void
    {
        $this->agentApp();
        $this->queueProof(['demo-web-1'], ['demo_data']);
        $this->agentSide->pushFiles = [];

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['localized']);
        $this->assertCount(1, $summary['failed']);
        $this->assertFalse((bool) $summary['failed'][0]['rolled_back'], 'belum switch ⇒ bukan rollback');
        $error = (string) $summary['failed'][0]['error'];
        $this->assertStringContainsString('agent tidak melaporkan hasil migrasi', $error);
        $this->assertStringContainsString('versi lama', $error);
        $this->assertStringContainsString(self::SERVER_ID, $error);
        $this->assertStringNotContainsString('snapshot kosong', $error);

        $this->assertSame(['stop', 'push', 'start'], $this->agentSide->stages());
        $this->assertSame([], $this->localSide->calls, 'tidak lanjut ke switch/pull/deploy');
    }

    public function testPullWithoutReportedResultRollsBackBeforePortAllocation(): void
    {
        $this->agentApp();
        $this->queueProof(['demo-web-1'], ['demo_data']);
        $this->localSide->pullFiles = [];

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['localized']);
        $this->assertCount(1, $summary['failed']);
        $this->assertTrue((bool) $summary['failed'][0]['rolled_back']);
        $error = (string) $summary['failed'][0]['error'];
        $this->assertStringContainsString('memulihkan berkas app di server lokal', $error);
        $this->assertStringContainsString('agent tidak melaporkan hasil migrasi', $error);
        $this->assertStringContainsString(self::SERVER_ID, $error);

        // Berhenti tepat setelah pull: port & deploy lokal tidak dijalankan.
        $this->assertSame(['pull'], $this->localSide->stages());
    }

    public function testPullSkippedByOldAgentFailsAndRollsBackBeforePortAllocation(): void
    {
        $this->agentApp();
        $this->queueProof(['demo-web-1'], ['demo_data']);
        // Push sukses, tetapi pull berkas di sisi lokal ter-skip (agent lama).
        $this->localSide->pullFiles = ['status' => 'skipped', 'paths' => [], 'snapshot' => null];

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['localized']);
        $this->assertCount(1, $summary['failed']);
        $this->assertTrue((bool) $summary['failed'][0]['rolled_back']);
        $error = (string) $summary['failed'][0]['error'];
        $this->assertStringContainsString('include_app_dir', $error);
        $this->assertStringContainsString('versi lama', $error);
        $this->assertStringContainsString('memulihkan berkas app di server lokal', $error);
        $this->assertStringContainsString(self::SERVER_ID, $error);

        // Berhenti tepat setelah pull: alokasi port & deploy lokal tidak jalan.
        $this->assertSame(['pull'], $this->localSide->stages());
        $this->assertSame(['stop', 'push', 'deploy', 'start', 'state'], $this->agentSide->stages());

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame(self::SERVER_ID, $stored['server_id'], 'rollback mengembalikan server_id');
        $this->assertSame('running', $stored['status'], 'state agent ditarik setelah rollback');
    }

    public function testHostPortsAreReconciledFromActualContainersWithWarning(): void
    {
        $this->agentApp();
        $this->queueProof(['demo-web-1'], ['demo_data']);
        $this->localSide->deployHook = function (array $app): void {
            // Container benar-benar publish 41101 (bukan 41100 yang direncanakan).
            $this->docker->rowsByProject[self::PROJECT] = [self::engineRow('local1', true, 41101)];
        };

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['failed'], (string) json_encode($summary['failed']));
        $this->assertCount(1, $summary['localized']);

        $warning = (string) $summary['localized'][0]['warning'];
        $this->assertStringContainsString('host_ports disesuaikan', $warning);
        $this->assertStringContainsString('vhost', $warning);
        $this->assertStringContainsString('41101', $warning);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame(
            [['service' => 'web', 'container' => 80, 'host' => 41101]],
            $stored['host_ports'],
            'metadata mengikuti port yang benar-benar dipublikasikan'
        );
        $this->assertSame(41101, \app\library\Docker\AppPorts::primaryHostPort($stored));
    }

    public function testUdpPlanKeepsProtocolWhenActualEngineDropsIt(): void
    {
        $this->writeCompose("services:\n  dns:\n    image: coredns/coredns:1.11\n    ports:\n      - \"5353:53/udp\"\n");
        $this->agentApp([
            'host_ports' => [['service' => 'dns', 'container' => 53, 'host' => 5353, 'protocol' => 'udp']],
            'primary_service' => 'dns',
            'primary_port' => 53,
        ]);
        $this->queueProof(['demo-web-1'], ['demo_data']);
        $this->localSide->deployHook = function (): void {
            // Engine/AppContainers tidak membawa `Type` ⇒ aktual tanpa protocol.
            $this->docker->rowsByProject[self::PROJECT] = [self::engineRow('local1', true, 41100, 'dns', 53)];
        };

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['failed'], (string) json_encode($summary['failed']));
        $this->assertSame([], $summary['warnings'], 'port sama (host cocok) tidak boleh memicu warning');
        $this->assertSame('', (string) $summary['localized'][0]['warning']);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame(
            [['service' => 'dns', 'container' => 53, 'host' => 41100, 'protocol' => 'udp']],
            $stored['host_ports'],
            'entri rencana (ber-protocol udp) dipertahankan saat host cocok'
        );
    }

    public function testDifferentHostKeepsPlannedProtocolAndWarns(): void
    {
        $this->writeCompose("services:\n  dns:\n    image: coredns/coredns:1.11\n    ports:\n      - \"5353:53/udp\"\n");
        $this->agentApp([
            'host_ports' => [['service' => 'dns', 'container' => 53, 'host' => 5353, 'protocol' => 'udp']],
            'primary_service' => 'dns',
            'primary_port' => 53,
        ]);
        $this->queueProof(['demo-web-1'], ['demo_data']);
        $this->localSide->deployHook = function (): void {
            $this->docker->rowsByProject[self::PROJECT] = [self::engineRow('local1', true, 41101, 'dns', 53)];
        };

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['failed'], (string) json_encode($summary['failed']));
        $warning = (string) $summary['localized'][0]['warning'];
        $this->assertStringContainsString('host_ports disesuaikan', $warning);
        $this->assertStringContainsString('41101', $warning);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame(
            [['service' => 'dns', 'container' => 53, 'host' => 41101, 'protocol' => 'udp']],
            $stored['host_ports'],
            'host mengikuti aktual, protocol rencana dipertahankan'
        );
    }

    public function testTcpAndUdpOnSameHostPortDoNotTriggerWarning(): void
    {
        $this->writeCompose("services:\n  dns:\n    image: coredns/coredns:1.11\n    ports:\n      - \"41100:53\"\n      - \"41100:53/udp\"\n");
        $this->agentApp([
            'host_ports' => [
                ['service' => 'dns', 'container' => 53, 'host' => 41100],
                ['service' => 'dns', 'container' => 53, 'host' => 41100, 'protocol' => 'udp'],
            ],
            'primary_service' => 'dns',
            'primary_port' => 53,
        ]);
        $this->queueProof(['demo-web-1'], ['demo_data']);
        $this->localSide->deployHook = function (): void {
            $row = self::engineRow('local1', true, 41100, 'dns', 53);
            $row['Ports'][] = ['PublicPort' => 41100, 'PrivatePort' => 53, 'Type' => 'udp'];
            $this->docker->rowsByProject[self::PROJECT] = [$row];
        };

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['failed'], (string) json_encode($summary['failed']));
        $this->assertSame([], $summary['warnings'], 'pasangan service+container+host sama tidak boleh memicu warning');
        $this->assertSame('', (string) $summary['localized'][0]['warning']);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame(
            [
                ['service' => 'dns', 'container' => 53, 'host' => 41100],
                ['service' => 'dns', 'container' => 53, 'host' => 41100, 'protocol' => 'udp'],
            ],
            $stored['host_ports'],
            'dua protokol pada host yang sama tetap tercatat pada host yang cocok'
        );
    }

    public function testAppWithoutAnyPortDoesNotWarn(): void
    {
        $this->writeCompose("services:\n  web:\n    image: nginx:alpine\n");
        $this->agentApp([
            'host_ports' => [],
            'containers' => [[
                'service_name' => 'web',
                'container_name' => 'demo-web-1',
                'ports' => [],
                'status' => 'running',
            ]],
        ]);
        $this->queueProof(['demo-web-1'], ['demo_data']);

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID, 'dry_run' => true]);

        $this->assertTrue($summary['dry_run']);
        $this->assertSame([], $summary['warnings'], 'app tanpa port sama sekali tidak perlu warning');
        $this->assertSame([], $summary['localized'][0]['ports']);
    }

    public function testTcpAndUdpRowsOnOutOfRangeHostShareOneAllocatedPort(): void
    {
        $this->writeCompose("services:\n  dns:\n    image: coredns/coredns:1.11\n    ports:\n      - \"5353:53\"\n      - \"5353:53/udp\"\n");
        $this->agentApp([
            'host_ports' => [
                ['service' => 'dns', 'container' => 53, 'host' => 5353],
                ['service' => 'dns', 'container' => 53, 'host' => 5353, 'protocol' => 'udp'],
            ],
            'primary_service' => 'dns',
            'primary_port' => 53,
        ]);
        $this->queueProof(['demo-web-1'], ['demo_data']);

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID, 'dry_run' => true]);

        $ports = $summary['localized'][0]['ports'];
        $this->assertCount(2, $ports, (string) json_encode($ports));
        $this->assertSame($ports[0]['host'], $ports[1]['host'], 'satu pasangan service+container berbagi satu host port');
        $this->assertSame(53, $ports[0]['container']);
        $this->assertSame(53, $ports[1]['container']);
        $this->assertSame('udp', $ports[1]['protocol'] ?? 'tcp');
        $this->assertNotSame(5353, $ports[0]['host'], 'host di luar rentang server lokal dialokasikan ulang');
    }

    public function testFallbackPortsUseWarningWhenComposeHasNoPorts(): void
    {
        $this->writeCompose("services:\n  web:\n    image: nginx:alpine\n");
        $this->agentApp();
        $this->queueProof(['demo-web-1'], ['demo_data']);

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID, 'dry_run' => true]);

        $this->assertTrue($summary['dry_run']);
        $this->assertSame(
            [['service' => 'web', 'container' => 80, 'host' => 41100]],
            $summary['localized'][0]['ports'],
            'fallback metadata/agent dipakai saat compose tidak memuat port'
        );
        $this->assertStringContainsString('compose tidak memuat port', implode(' ', $summary['warnings']));
        $this->assertSame([], $this->recordFiles());
    }

    public function testDryRunWithoutAppDirectoryStillPlansPortsFromAgentState(): void
    {
        $this->agentApp();
        // Direktori app belum ada di host dashboard (mis. sebelum pull).
        @unlink($this->tmp . '/apps/' . self::PROJECT . '/docker-compose.yml');
        @rmdir($this->tmp . '/apps/' . self::PROJECT);
        $this->assertDirectoryDoesNotExist($this->tmp . '/apps/' . self::PROJECT);

        $this->queueProof(['demo-web-1'], ['demo_data']);

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID, 'dry_run' => true]);

        $this->assertTrue($summary['dry_run']);
        $this->assertCount(1, $summary['localized']);
        $this->assertSame(
            [['service' => 'web', 'container' => 80, 'host' => 41100]],
            $summary['localized'][0]['ports'],
            'rencana port dari state agent (host_ports/containers) walau direktori belum ada'
        );
        $this->assertStringContainsString('state agent', implode(' ', $summary['warnings']));
        $this->assertSame([], $this->recordFiles());
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame([], $this->localSide->calls);
    }

    public function testLockSetupFailureIsConfigurationError(): void
    {
        $this->agentApp();
        $this->queueProof(['demo-web-1'], ['demo_data']);

        $blocked = $this->tmp . '/bukan-direktori';
        file_put_contents($blocked, 'x');

        try {
            $this->service(new MigrationLock($blocked))->localize(['server_id' => self::SERVER_ID]);
            $this->fail('setup lock gagal harus melempar InvalidArgumentException (exit 2 di CLI)');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Tidak bisa menyiapkan direktori lock', $e->getMessage());
        }

        $this->assertSame([], $this->agentSide->calls, 'setup lock gagal: tidak ada efek samping');
        $this->assertSame([], $this->localSide->calls);
        $this->assertSame('srv-a', $this->apps->find(self::APP_ID)['server_id']);
        $this->assertSame([], $this->recordFiles());
    }

    public function testBusyStagesAndUnsupportedOriginsAreSkipped(): void
    {
        $this->agentApp();
        $this->apps->create([
            'id' => 'busy-migration',
            'name' => 'busy-migration',
            'server_id' => self::SERVER_ID,
            'status' => 'unknown',
            'stage' => 'migration',
        ]);
        $this->apps->create([
            'id' => 'busy-localizing',
            'name' => 'busy-localizing',
            'server_id' => self::SERVER_ID,
            'status' => 'unknown',
            'stage' => LocalizeService::STAGE,
        ]);
        $this->apps->create([
            'id' => 'folder-app',
            'name' => 'folder-app',
            'server_id' => self::SERVER_ID,
            'origin' => 'folder',
            'compose_dir' => $this->tmp . '/folder',
        ]);
        $this->apps->create([
            'id' => 'imported-app',
            'name' => 'imported-app',
            'server_id' => self::SERVER_ID,
            'origin' => 'imported',
        ]);

        foreach (['busy-migration', 'busy-localizing', 'folder-app', 'imported-app'] as $appId) {
            $summary = $this->service()->localize(['server_id' => self::SERVER_ID, 'app_id' => $appId]);
            $this->assertSame([], $summary['localized'], $appId);
            $this->assertCount(1, $summary['skipped'], $appId);
            $this->assertNotEmpty((string) $summary['skipped'][0]['reason'], $appId);
        }

        $this->assertSame([], $this->handler->calls, 'app ditolak sebelum preflight HTTP');
        $this->assertSame([], $this->docker->ops);
        $this->assertSame([], $this->agentSide->calls);
    }

    public function testBackupRemapDoesNotOverwriteTargetsOrTouchOtherApps(): void
    {
        $this->agentApp();
        // Tiga volume project: target local sudah ada (demo_data), app mismatch
        // (demo_logs), dan volume milik entri server lain (other_data).
        $this->docker->volumesByProject[self::PROJECT] = ['demo_data', 'demo_logs'];
        $this->queueProof(['demo-web-1'], ['demo_data', 'demo_logs']);
        $this->localSide->deployHook = function (array $app): void {
            $this->docker->rowsByProject[self::PROJECT] = [self::engineRow('local1', true, 41100)];
        };

        $this->selection->setScheduled('demo_data', true, 'agent-user', self::SERVER_ID);
        $this->selection->setScheduled('demo_data', false, 'local-user');
        $this->registry->upsertMany([
            'demo_data' => ['project' => self::PROJECT, 'app_id' => self::APP_ID, 'app_name' => self::PROJECT],
            'demo_logs' => ['project' => self::PROJECT, 'app_id' => 'app-lain', 'app_name' => 'app-lain'],
            'other_data' => ['project' => 'other', 'app_id' => 'app-lain', 'app_name' => 'app-lain'],
        ], self::SERVER_ID);
        $this->registry->upsertMany(['demo_data' => ['project' => 'local-old']]);

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['failed'], (string) json_encode($summary['failed']));
        $warnings = implode(' ', (array) $summary['warnings']);
        $this->assertStringContainsString('target_exists', $warnings);
        $this->assertStringContainsString('app_mismatch', $warnings);

        // Target local tidak ditimpa; sumber yang di-skip tidak dihapus.
        $this->assertFalse($this->selection->isScheduled('demo_data'));
        $this->assertTrue($this->selection->isScheduled('demo_data', self::SERVER_ID));

        $registry = $this->registry->read();
        $this->assertSame('local-old', $registry['demo_data']['project']);
        $this->assertArrayHasKey(self::SERVER_ID . '::demo_data', $registry);
        $this->assertArrayHasKey(self::SERVER_ID . '::demo_logs', $registry);
        $this->assertArrayHasKey(self::SERVER_ID . '::other_data', $registry, 'volume app lain tidak disentuh');
    }

    public function testDeployFailureAfterSwitchRollsBackServerAndRedeploysAgent(): void
    {
        $this->agentApp();
        $this->queueProof(['demo-web-1'], ['demo_data']);
        $this->localSide->deployError = new RuntimeException('deploy lokal gagal (uji)');

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['localized']);
        $this->assertCount(1, $summary['failed']);
        $this->assertTrue((bool) $summary['failed'][0]['rolled_back']);
        $this->assertStringContainsString('deploy lokal gagal', (string) $summary['failed'][0]['error']);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame(self::SERVER_ID, $stored['server_id'], 'rollback mengembalikan server_id');
        $this->assertSame('running', $stored['status'], 'state agent ditarik setelah rollback');
        $this->assertSame('demo.example.test', $stored['custom_domain']);

        $this->assertSame(['stop', 'push', 'deploy', 'start', 'state'], $this->agentSide->stages());
        $this->assertSame(['pull', 'deploy'], $this->localSide->stages());

        // Container lokal dibersihkan dua kali (sebelum pull & saat rollback),
        // keduanya tanpa volume.
        $removes = array_values(array_filter(
            $this->docker->ops,
            static fn (string $op): bool => str_starts_with($op, 'remove:')
        ));
        $this->assertCount(2, $removes);
        foreach ($removes as $op) {
            $this->assertStringEndsWith(':no-volumes', $op);
        }

        $records = $this->recordFiles();
        $this->assertCount(1, $records);
        $record = json_decode((string) file_get_contents($records[0]), true);
        $this->assertIsArray($record);
        $this->assertSame('error', $record['status']);
        $this->assertTrue((bool) $record['rolled_back']);

        // Lock per app juga dilepas setelah kegagalan (rollback).
        $this->assertLockFree(self::APP_ID);
    }

    public function testDryRunDoesNotWriteOrDeleteAnything(): void
    {
        $this->agentApp();
        $before = $this->apps->find(self::APP_ID);
        $this->queueProof(['demo-web-1'], ['demo_data']);

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID, 'dry_run' => true]);

        $this->assertTrue($summary['dry_run']);
        $this->assertCount(1, $summary['localized']);
        $this->assertSame(LocalizeService::STATUS_PLANNED, $summary['localized'][0]['status']);
        $this->assertSame(['demo-web-1'], $summary['localized'][0]['containers']);
        $this->assertSame(['demo_data'], $summary['localized'][0]['volumes']);
        $this->assertSame(
            [['service' => 'web', 'container' => 80, 'host' => 41100]],
            $summary['localized'][0]['ports']
        );

        $this->assertSame($before, $this->apps->find(self::APP_ID), 'dry-run tidak boleh menulis store');
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame([], $this->localSide->calls);
        foreach ($this->docker->ops as $op) {
            $this->assertMatchesRegularExpression('/^(list|volumes):/', $op, 'dry-run hanya boleh membaca Engine');
        }
        $this->assertSame([], $this->recordFiles(), 'dry-run tidak boleh menulis rekaman');
        $this->assertFileDoesNotExist($this->tmp . '/apps/' . self::PROJECT . '/docker-compose.override.ports.yml');
    }

    public function testBusyAppIsSkippedWithoutAnyIoSideEffect(): void
    {
        $this->agentApp(['status' => 'deploying']);

        $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);

        $this->assertSame([], $summary['localized']);
        $this->assertCount(1, $summary['skipped']);
        $this->assertStringContainsString('deploying', (string) $summary['skipped'][0]['reason']);
        $this->assertSame([], $this->handler->calls, 'guard sibuk berjalan sebelum preflight HTTP');
        $this->assertSame([], $this->docker->ops);
        $this->assertSame([], $this->agentSide->calls);
        $this->assertSame('srv-a', $this->apps->find(self::APP_ID)['server_id']);
    }

    public function testPerAppLockRejectsConcurrentLocalize(): void
    {
        $this->agentApp();
        $this->queueProof(['demo-web-1'], ['demo_data']);

        $lock = new MigrationLock($this->tmp . '/locks');
        $handle = $lock->acquire(self::APP_ID);
        try {
            $summary = $this->service()->localize(['server_id' => self::SERVER_ID]);
        } finally {
            $lock->release($handle);
        }

        $this->assertSame([], $summary['localized']);
        $this->assertCount(1, $summary['skipped']);
        $this->assertStringContainsString('proses lain', (string) $summary['skipped'][0]['reason']);
        $this->assertSame([], $this->agentSide->calls, 'lock busy: tidak ada efek samping');
        $this->assertSame('srv-a', $this->apps->find(self::APP_ID)['server_id']);
    }

    // ==================================================================
    // Helper
    // ==================================================================

    private function service(?MigrationLock $lock = null): LocalizeService
    {
        $server = $this->servers->find(self::SERVER_ID);
        $this->assertNotNull($server);

        return new LocalizeService(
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
            recordDir: $this->tmp . '/localize',
            selection: $this->selection,
            registry: $this->registry,
            appsPath: $this->tmp . '/apps',
        );
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function agentApp(array $overrides = []): array
    {
        return $this->apps->create(array_merge([
            'id' => self::APP_ID,
            'name' => self::PROJECT,
            'server_id' => self::SERVER_ID,
            'source' => 'compose',
            'compose_files' => ['docker-compose.yml'],
            'subdomain' => 'demo',
            'custom_domain' => 'demo.example.test',
            'custom_domains' => [['domain' => 'alt.example.test']],
            'primary_service' => 'web',
            'primary_port' => 80,
            'container_prefix' => 'demo',
            'ssl_status' => 'active',
            'custom_ssl_status' => 'issued',
            'limits' => ['web' => ['cpus' => 1]],
            'env' => ['APP_ENV' => 'prod'],
            'repo_url' => 'git@example.test:demo.git',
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
     * @param array<int,string> $containers
     * @param array<int,string> $volumes
     */
    private function queueProof(array $containers, array $volumes): void
    {
        $doc = ['containers' => []];
        foreach ($containers as $name) {
            $doc['containers'][] = ['service_name' => 'web', 'container_name' => $name, 'status' => 'running'];
        }
        $this->handler->reply(200, ['code' => 0, 'app' => $doc]);
        $this->handler->reply(200, ['code' => 0, 'data' => ['volumes' => $volumes]]);
    }

    private function seedBackupEntries(): void
    {
        $this->selection->setScheduled('demo_data', true, 'u1', self::SERVER_ID);
        $this->registry->upsertMany([
            'demo_data' => [
                'project' => self::PROJECT,
                'app_id' => self::APP_ID,
                'app_name' => self::PROJECT,
                'strategy' => 'snapshot',
            ],
        ], self::SERVER_ID);
    }

    /**
     * @return array<string,mixed>
     */
    private static function engineRow(
        string $id,
        bool $running,
        int $hostPort = 8080,
        string $service = 'web',
        int $containerPort = 80,
    ): array {
        return [
            'Id' => $id,
            'Names' => ['/' . self::PROJECT . '-' . $service . '-1'],
            'State' => $running ? 'running' : 'exited',
            'Status' => $running ? 'Up 1 minute' : 'Exited (0)',
            'Labels' => [
                'com.docker.compose.project' => self::PROJECT,
                'com.docker.compose.service' => $service,
            ],
            // Engine API menyertakan `Type`, tetapi `AppContainers::fromEngineRows()`
            // sengaja tidak membawanya ⇒ port UDP tampak tanpa protocol.
            'Ports' => [['PublicPort' => $hostPort, 'PrivatePort' => $containerPort, 'Type' => 'tcp']],
        ];
    }

    /** @return array<int,string> */
    private function recordFiles(): array
    {
        return glob($this->tmp . '/localize/*.json') ?: [];
    }

    private function writeCompose(string $yaml): void
    {
        file_put_contents($this->tmp . '/apps/' . self::PROJECT . '/docker-compose.yml', $yaml);
    }

    /**
     * Lock per app benar-benar bebas: acquire di path yang sama harus sukses lalu
     * dilepas (assertion nyata, bukan `assertTrue(true)`).
     */
    private function assertLockFree(string $appId): void
    {
        $lock = new MigrationLock($this->tmp . '/locks');
        $handle = $lock->acquire($appId);
        try {
            $this->assertIsResource($handle, 'lock per app wajib bebas setelah localize selesai/gagal');
        } finally {
            $lock->release($handle);
        }
    }

    private function indexOfOp(string $op): int
    {
        $index = array_search($op, $this->docker->ops, true);

        return $index === false ? -1 : (int) $index;
    }

    private function lastIndexOfOp(string $op): int
    {
        $index = -1;
        foreach ($this->docker->ops as $position => $value) {
            if ($value === $op) {
                $index = $position;
            }
        }

        return $index;
    }

    private function indexOfEvent(string $event): int
    {
        $index = array_search($event, $this->events, true);

        return $index === false ? -1 : (int) $index;
    }

    private function lastIndexOfEvent(string $event): int
    {
        $index = -1;
        foreach ($this->events as $position => $value) {
            if ($value === $event) {
                $index = $position;
            }
        }

        return $index;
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
