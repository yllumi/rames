<?php
declare(strict_types=1);

namespace Tests;

use app\library\Agent\AgentClient;
use app\library\Agent\TlsPinMaterializer;
use app\library\Deploy\DeployerFactory;
use app\library\Deploy\DeployerInterface;
use app\library\Deploy\EnvManager;
use app\library\Deploy\LocalDeployer;
use app\library\Deploy\NetworkManager;
use app\library\Deploy\ServerResolver;
use app\library\Docker\AppPorts;
use app\library\Docker\DockerClient;
use app\library\Docker\DockerComposeRunner;
use app\library\Nginx\NginxConfigGenerator;
use app\library\Relocate\ReconcileService;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use app\library\Support\ProcessRunner;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Handler Guzzle tiruan (tanpa jaringan) — merekam method/path dan menjawab dari
 * antrean respons. Deklarasi di berkas uji ini agar tetap ter-autoload saat
 * dijalankan dengan `--filter`.
 */
final class ReconcileAgentHandler
{
    /** @var array<int,array{method:string,path:string}> */
    public array $calls = [];

    /** @var list<GuzzleResponse> */
    private array $queue = [];

    public function reply(int $status, string $body = ''): self
    {
        $this->queue[] = new GuzzleResponse($status, ['Content-Type' => 'application/json'], $body);

        return $this;
    }

    public function count(): int
    {
        return count($this->calls);
    }

    /** @return array{method:string,path:string} */
    public function call(int $index): array
    {
        if (!isset($this->calls[$index])) {
            throw new RuntimeException("panggilan HTTP #{$index} tidak ada (total {$this->count()})");
        }

        return $this->calls[$index];
    }

    public function __invoke(object $request, array $options): mixed
    {
        /** @var \Psr\Http\Message\RequestInterface $request */
        $this->calls[] = [
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
        ];

        if ($this->queue === []) {
            throw new RuntimeException('ReconcileAgentHandler: antrean respons habis');
        }

        return Create::promiseFor(array_shift($this->queue));
    }
}

/**
 * Engine API tiruan: hanya `listContainersForProject()` yang boleh dipanggil.
 * Metode Engine lain sengaja melempar supaya "reconcile tidak menyentuh
 * container" terkunci oleh test, bukan sekadar klaim.
 */
final class ReconcileFakeDocker extends DockerClient
{
    /** @var array<int,string> */
    public array $projects = [];

    /** @var array<int,array> */
    public array $rows = [];

    /** @var array<string,array<int,array>> baris per project (menimpa `$rows`) */
    public array $rowsByProject = [];

    public bool $fail = false;

    public function __construct()
    {
        // sengaja tidak memanggil konstruktor induk (tanpa socket/curl)
    }

    public function listContainersForProject(string $project): array
    {
        $this->projects[] = $project;
        if ($this->fail) {
            throw new RuntimeException('Gagal terhubung ke Docker Engine: dial unix /var/run/docker.sock: connect: no such file');
        }

        return $this->rowsByProject[$project] ?? $this->rows;
    }

    public function listContainers(array $filters = [], ?int $timeoutSeconds = null): array
    {
        throw new RuntimeException('reconcile tidak boleh memindai seluruh container (harus per project)');
    }

    public function stopContainer(string $id): void
    {
        throw new RuntimeException('reconcile tidak boleh menghentikan container');
    }

    public function startContainer(string $id): void
    {
        throw new RuntimeException('reconcile tidak boleh menyalakan container');
    }

    public function removeContainer(string $id, bool $force = true, bool $removeVolumes = true): void
    {
        throw new RuntimeException('reconcile tidak boleh menghapus container');
    }
}

/**
 * `ReconcileService` (fase 3 relokasi, pasca `restore`) — menyegarkan **state
 * turunan** app tanpa job deploy/stop/start.
 *
 * Kontrak yang dikunci:
 *  1. **agent**: hanya field state ({@see \app\library\Agent\AgentAppProjection::EXECUTION}
 *     + SSL) yang disalin; metadata (`env`, `ssh_key`, `name`, `server_id`,
 *     `subdomain`, `custom_domain`, `custom_domains`) tidak berubah;
 *  2. proyeksi tidak ada (404) ⇒ `unknown`/`unreconciled` + `warning`, bukan `failed`;
 *  3. agen galat ⇒ app **tidak berubah**, `failed` dengan pesan tersanitasi,
 *     app lain tetap diproses;
 *  4. **lokal**: `containers` dari Engine, `status` running/stopped, `stage`/`message`
 *     dikosongkan, SSL tidak disentuh;
 *  5. `host_ports` diisi dari `containers[].ports` **hanya bila kosong**
 *     (rencana port yang ada tidak ditimpa), dedupe dual-stack, sehingga
 *     `AppPorts::hasHostPort()` kembali benar (kolom Domain di `/apps`);
 *  6. `dry_run` tidak menulis store; run ulang idempoten (`unchanged`);
 *  7. filter `--server`/`--app`/`--all` & validasi sasaran.
 *
 * Seluruh state di `/tmp`; HTTP = handler tiruan, Docker = Engine tiruan.
 */
class ReconcileServiceTest extends TestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718';

    private string $tmp = '';

    private string $db = '';

    private AppStore $apps;

    private ServerStore $servers;

    private ReconcileAgentHandler $handler;

    private ReconcileFakeDocker $docker;

    private LocalDeployer $localDeployer;

    private static ?string $pem = null;

    protected function setUp(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();

        $this->tmp = sys_get_temp_dir() . '/rames_reconcile_' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/database', 0777, true);
        mkdir($this->tmp . '/apps', 0777, true);
        mkdir($this->tmp . '/agent-tls', 0777, true);

        $this->db = $this->tmp . '/database/rames.sqlite';
        $this->apps = new AppStore($this->db);
        $this->servers = new ServerStore($this->db);
        $this->handler = new ReconcileAgentHandler();
        $this->docker = new ReconcileFakeDocker();
        $this->localDeployer = new LocalDeployer(
            new DockerComposeRunner(new ProcessRunner(), 'docker', 10),
            $this->docker,
            new NginxConfigGenerator($this->tmp . '/nginx/conf', $this->tmp . '/nginx/enabled'),
            $this->tmp . '/apps',
            new EnvManager($this->tmp . '/database/env'),
            new NetworkManager()
        );
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();
        self::removeTree($this->tmp);
    }

    // ==================================================================
    // Server agent
    // ==================================================================

    public function testAgentCopiesOnlyExecutionAndSslStateAndFillsHostPorts(): void
    {
        $this->agent();
        $this->agentApp([
            'env' => ['APP_ENV' => 'prod'],
            'ssh_key' => 'keys/demo',
            'subdomain' => 'demo',
            'custom_domain' => 'demo.example.test',
            'custom_domains' => ['alt.example.test'],
            'status' => 'unknown',
            'stage' => 'restored',
            'message' => 'State belum disegarkan.',
            'containers' => [],
            'deploy_history' => [['status' => 'info', 'action' => 'restore']],
            'ssl_status' => 'unknown',
        ]);

        $this->queueAgentDoc([
            'id' => self::APP_ID,
            'name' => 'demo-diubah-dari-agen',
            'server_id' => 'local',
            'status' => 'running',
            'stage' => null,
            'message' => '1 container berjalan.',
            'error' => null,
            'containers' => [[
                'service_name' => 'web',
                'container_name' => 'demo-web-1',
                'internal_port' => 80,
                'host_port' => 8080,
                'ports' => [
                    ['host' => 8080, 'container' => 80],
                    ['host' => 8080, 'container' => 80],
                ],
                'status' => 'running',
            ]],
            'deploy_history' => [['status' => 'success', 'action' => 'deploy']],
            'ssl_status' => 'active',
            'ssl_expires_at' => '2027-01-01T00:00:00+00:00',
            'custom_ssl_status' => 'issued',
        ]);

        $summary = $this->service()->reconcile(['server_id' => 'srv-a']);

        $this->assertSame([], $summary['failed'], json_encode($summary['failed']));
        $this->assertSame(1, $summary['reconciled']);
        $this->assertSame(0, $summary['unchanged']);
        $this->assertFalse($summary['dry_run']);
        $this->assertCount(1, $summary['results']);
        $this->assertSame('running', $summary['results'][0]['status']);
        $this->assertTrue($summary['results'][0]['changed']);
        $this->assertSame('srv-a', $summary['results'][0]['server_id']);

        $this->assertSame(1, $this->handler->count());
        $this->assertSame('/apps/' . self::APP_ID, $this->handler->call(0)['path']);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame('running', $stored['status']);
        $this->assertNull($stored['stage']);
        $this->assertSame('1 container berjalan.', $stored['message']);
        $this->assertNull($stored['error']);
        $this->assertCount(1, $stored['containers']);
        $this->assertSame([['status' => 'success', 'action' => 'deploy']], $stored['deploy_history']);
        $this->assertSame('active', $stored['ssl_status']);
        $this->assertSame('2027-01-01T00:00:00+00:00', $stored['ssl_expires_at']);
        $this->assertSame('issued', $stored['custom_ssl_status']);

        // host_ports diisi dari port publish (dedupe duplikat) — kolom Domain
        // `/apps` memakai `AppPorts::hasHostPort()` yang membaca containers.
        $this->assertSame(
            [['service' => 'web', 'container' => 80, 'host' => 8080]],
            $stored['host_ports']
        );
        $this->assertTrue(AppPorts::hasHostPort($stored));

        // Metadata control plane TIDAK ditimpa proyeksi agen.
        $this->assertSame('demo', $stored['name']);
        $this->assertSame('srv-a', $stored['server_id']);
        $this->assertSame(['APP_ENV' => 'prod'], $stored['env']);
        $this->assertSame('keys/demo', $stored['ssh_key']);
        $this->assertSame('demo', $stored['subdomain']);
        $this->assertSame('demo.example.test', $stored['custom_domain']);
        $this->assertSame(['alt.example.test'], $stored['custom_domains']);

        // Idempoten: run kedua dengan dokumen sama tidak menulis apa pun.
        $this->queueAgentDoc([
            'status' => 'running',
            'stage' => null,
            'message' => '1 container berjalan.',
            'error' => null,
            'containers' => [[
                'service_name' => 'web',
                'container_name' => 'demo-web-1',
                'internal_port' => 80,
                'host_port' => 8080,
                'ports' => [
                    ['host' => 8080, 'container' => 80],
                    ['host' => 8080, 'container' => 80],
                ],
                'status' => 'running',
            ]],
            'deploy_history' => [['status' => 'success', 'action' => 'deploy']],
            'ssl_status' => 'active',
            'ssl_expires_at' => '2027-01-01T00:00:00+00:00',
            'custom_ssl_status' => 'issued',
        ]);

        $second = $this->service()->reconcile(['server_id' => 'srv-a']);
        $this->assertSame(0, $second['reconciled']);
        $this->assertSame(1, $second['unchanged']);
        $this->assertFalse($second['results'][0]['changed']);
    }

    public function testAgentMissingProjectionMarksUnknownAndWarns(): void
    {
        $this->agent();
        $this->agentApp([
            'status' => 'running',
            'stage' => null,
            'message' => 'state lama',
            'containers' => [['service_name' => 'web', 'ports' => [['host' => 8080, 'container' => 80]]]],
            'host_ports' => [['service' => 'web', 'container' => 80, 'host' => 8080]],
            'deploy_history' => [['status' => 'success']],
            'ssl_status' => 'active',
        ]);

        $this->handler->reply(404, json_encode(['code' => 1, 'reason' => 'not_found', 'error' => 'App tidak ditemukan.']));

        $summary = $this->service()->reconcile(['server_id' => 'srv-a']);

        $this->assertSame([], $summary['failed'], 'proyeksi kosong bukan kegagalan');
        $this->assertSame(1, $summary['reconciled']);
        $this->assertSame('unknown', $summary['results'][0]['status']);
        $this->assertCount(1, $summary['warnings']);
        $this->assertStringContainsString('claim/adopt', $summary['warnings'][0]);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertSame('unknown', $stored['status']);
        $this->assertSame(ReconcileService::STAGE_UNRECONCILED, $stored['stage']);
        $this->assertSame(ReconcileService::MESSAGE_NOT_PROJECTED, $stored['message']);
        $this->assertNull($stored['error']);
        $this->assertSame([], $stored['containers']);
        // State lain dibiarkan: bukan wewenang reconcile untuk mengosongkannya.
        $this->assertSame([['status' => 'success']], $stored['deploy_history']);
        $this->assertSame('active', $stored['ssl_status']);
    }

    public function testAgentErrorLeavesAppUnchangedAndContinuesWithNextApp(): void
    {
        $this->agent();
        $this->agentApp(['id' => 'app-gagal', 'name' => 'app-gagal', 'status' => 'unknown', 'stage' => 'restored']);
        $this->agentApp(['id' => 'app-ok', 'name' => 'app-ok', 'status' => 'unknown', 'stage' => 'restored']);

        // App pertama: agen 5xx.
        $this->handler->reply(500, json_encode(['code' => 1, 'reason' => 'server_error', 'error' => 'agen sibuk']));
        // App kedua: proyeksi normal.
        $this->queueAgentDoc(['status' => 'running', 'stage' => null, 'message' => 'berjalan', 'containers' => []]);

        $summary = $this->service()->reconcile(['server_id' => 'srv-a']);

        $this->assertCount(1, $summary['failed']);
        $this->assertSame('app-gagal', $summary['failed'][0]['app']);
        $this->assertStringContainsString('Gagal menarik proyeksi', $summary['failed'][0]['error']);
        $this->assertStringNotContainsString('srv-a.test', $summary['failed'][0]['error'], 'identitas server disanitasi');

        $failedApp = $this->apps->find('app-gagal');
        $this->assertSame('unknown', $failedApp['status'], 'app gagal tidak boleh diubah');
        $this->assertSame('restored', $failedApp['stage']);

        $this->assertSame('running', $this->apps->find('app-ok')['status']);
        $this->assertSame(1, $summary['reconciled']);
        $this->assertCount(1, $summary['results']);
    }

    public function testAgentDoesNotOverwriteExistingHostPorts(): void
    {
        $this->agent();
        $legacy = [['service' => 'legacy', 'container' => 3000, 'host' => 19000]];
        $this->agentApp(['host_ports' => $legacy]);

        $this->queueAgentDoc([
            'status' => 'running',
            'containers' => [[
                'service_name' => 'web',
                'ports' => [['host' => 8080, 'container' => 80]],
                'status' => 'running',
            ]],
        ]);

        $summary = $this->service()->reconcile(['server_id' => 'srv-a']);

        $this->assertSame([], $summary['failed'], json_encode($summary['failed']));
        $this->assertSame($legacy, $this->apps->find(self::APP_ID)['host_ports'], 'rencana port yang ada tidak ditimpa');
    }

    public function testAgentContainerWithoutPublishedPortLeavesDomainHidden(): void
    {
        $this->agent();
        $this->agentApp(['subdomain' => 'demo', 'custom_domain' => '', 'status' => 'unknown']);

        $this->queueAgentDoc([
            'status' => 'stopped',
            'containers' => [[
                'service_name' => 'db',
                'container_name' => 'demo-db-1',
                'internal_port' => null,
                'host_port' => null,
                'ports' => [],
                'status' => 'exited',
            ]],
        ]);

        $summary = $this->service()->reconcile(['server_id' => 'srv-a']);
        $this->assertSame([], $summary['failed'], json_encode($summary['failed']));

        $stored = $this->apps->find(self::APP_ID);
        $this->assertSame('stopped', $stored['status']);
        $this->assertFalse(AppPorts::hasHostPort($stored), 'tanpa port publish app tetap tanpa domain');
        $this->assertArrayNotHasKey('host_ports', $stored);
        $this->assertSame('demo', $stored['subdomain'], 'subdomain tidak disentuh');
        $this->assertSame('', $stored['custom_domain']);
    }

    // ==================================================================
    // Server lokal
    // ==================================================================

    public function testLocalRunningContainerSetsRunningAndFillsHostPorts(): void
    {
        $this->localApp();

        $this->docker->rows = [$this->engineRow('running', [
            ['IP' => '0.0.0.0', 'PrivatePort' => 80, 'PublicPort' => 8080, 'Type' => 'tcp'],
            ['IP' => '::', 'PrivatePort' => 80, 'PublicPort' => 8080, 'Type' => 'tcp'],
        ])];

        $summary = $this->service()->reconcile(['server_id' => 'local']);

        $this->assertSame([], $summary['failed'], json_encode($summary['failed']));
        $this->assertSame(1, $summary['reconciled']);
        $this->assertSame('running', $summary['results'][0]['status']);
        $this->assertSame(['demo'], $this->docker->projects, 'container dibaca per project app (read-only)');

        $stored = $this->apps->find(self::APP_ID);
        $this->assertSame('running', $stored['status']);
        $this->assertSame('', $stored['stage']);
        $this->assertSame('', $stored['message']);
        $this->assertNull($stored['error']);
        $this->assertCount(1, $stored['containers']);
        $this->assertSame('web', $stored['containers'][0]['service_name']);
        $this->assertSame([['host' => 8080, 'container' => 80]], $stored['containers'][0]['ports'], 'dedupe dual-stack');
        $this->assertSame(
            [['service' => 'web', 'container' => 80, 'host' => 8080]],
            $stored['host_ports']
        );
        $this->assertTrue(AppPorts::hasHostPort($stored));
    }

    public function testLocalStoppedContainerAndEmptyProjectAreStopped(): void
    {
        $this->localApp(['id' => 'app-exited', 'name' => 'exited-app']);
        $this->localApp(['id' => 'app-kosong', 'name' => 'kosong-app']);

        // App pertama: container ada tetapi tidak berjalan. App kedua: project
        // belum punya container sama sekali.
        $this->docker->rowsByProject = [
            'exited-app' => [$this->engineRow('exited', [])],
            'kosong-app' => [],
        ];

        $summary = $this->service()->reconcile(['server_id' => 'local']);

        $this->assertSame([], $summary['failed'], json_encode($summary['failed']));
        $this->assertSame('stopped', $this->apps->find('app-exited')['status']);
        $this->assertSame('stopped', $this->apps->find('app-kosong')['status']);
        $this->assertSame([], $this->apps->find('app-kosong')['containers']);
        $this->assertFalse(AppPorts::hasHostPort($this->apps->find('app-kosong')));
        $this->assertSame(2, $summary['reconciled']);
    }

    public function testLocalEngineFailureMarksFailedAndLeavesAppUnchanged(): void
    {
        $this->localApp(['status' => 'unknown', 'stage' => 'restored', 'message' => 'belum disegarkan']);
        $this->docker->fail = true;

        $summary = $this->service()->reconcile(['server_id' => 'local']);

        $this->assertCount(1, $summary['failed']);
        $this->assertStringContainsString('Gagal terhubung', $summary['failed'][0]['error']);
        $this->assertSame(0, $summary['reconciled']);
        $this->assertSame([], $summary['results']);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertSame('unknown', $stored['status']);
        $this->assertSame('restored', $stored['stage']);
        $this->assertSame('belum disegarkan', $stored['message']);
        $this->assertSame([], $stored['containers']);
    }

    public function testLocalKeepsSubdomainAndCustomDomainsAndExistingHostPorts(): void
    {
        $this->localApp([
            'subdomain' => 'demo',
            'custom_domain' => 'demo.example.test',
            'custom_domains' => ['alt.example.test'],
            'host_ports' => [['service' => 'legacy', 'container' => 3000, 'host' => 19000]],
        ]);

        $this->docker->rows = [$this->engineRow('running', [
            ['IP' => '0.0.0.0', 'PrivatePort' => 80, 'PublicPort' => 8080, 'Type' => 'tcp'],
        ])];

        $summary = $this->service()->reconcile(['server_id' => 'local']);
        $this->assertSame([], $summary['failed'], json_encode($summary['failed']));

        $stored = $this->apps->find(self::APP_ID);
        $this->assertSame('demo', $stored['subdomain']);
        $this->assertSame('demo.example.test', $stored['custom_domain']);
        $this->assertSame(['alt.example.test'], $stored['custom_domains']);
        $this->assertSame(
            [['service' => 'legacy', 'container' => 3000, 'host' => 19000]],
            $stored['host_ports'],
            'host_ports yang sudah ada tidak ditimpa'
        );
    }

    // ==================================================================
    // dry-run, filter, dan validasi sasaran
    // ==================================================================

    public function testDryRunComputesPlanWithoutWriting(): void
    {
        $this->localApp();
        $this->docker->rows = [$this->engineRow('running', [
            ['IP' => '0.0.0.0', 'PrivatePort' => 80, 'PublicPort' => 8080, 'Type' => 'tcp'],
        ])];

        $summary = $this->service()->reconcile(['server_id' => 'local', 'dry_run' => true]);

        $this->assertTrue($summary['dry_run']);
        $this->assertSame(1, $summary['reconciled'], 'rencana dihitung sebagai perubahan');
        $this->assertTrue($summary['results'][0]['changed']);
        $this->assertSame('running', $summary['results'][0]['status']);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertSame('unknown', $stored['status'], 'dry-run tidak menulis store');
        $this->assertSame('restored', $stored['stage']);
        $this->assertSame([], $stored['containers']);
        $this->assertArrayNotHasKey('host_ports', $stored);
    }

    public function testFiltersByServerAndApp(): void
    {
        $this->agent();
        $this->localApp();
        $this->agentApp(['id' => 'app-agent', 'name' => 'agent-app', 'status' => 'unknown']);

        $this->docker->rows = [$this->engineRow('running', [])];
        $this->queueAgentDoc(['status' => 'running', 'containers' => []]);

        // `--all`: kedua server diproses.
        $all = $this->service()->reconcile(['all' => true]);
        $this->assertSame([], $all['failed'], json_encode($all['failed']));
        $this->assertCount(2, $all['results']);
        $this->assertSame(1, $this->handler->count());

        // `--server=local`: app agent tidak disentuh (tanpa HTTP).
        $this->docker->rows = [$this->engineRow('running', [])];
        $localOnly = $this->service()->reconcile(['server_id' => 'local']);
        $this->assertSame([], $localOnly['failed'], json_encode($localOnly['failed']));
        $this->assertCount(1, $localOnly['results']);
        $this->assertSame(self::APP_ID, $localOnly['results'][0]['app']);
        $this->assertSame(1, $this->handler->count(), 'filter server lokal tidak boleh menghubungi agen');

        // `--app=<id>`: hanya app itu.
        $this->queueAgentDoc(['status' => 'stopped', 'containers' => []]);
        $appOnly = $this->service()->reconcile(['app_id' => 'app-agent']);
        $this->assertSame([], $appOnly['failed'], json_encode($appOnly['failed']));
        $this->assertCount(1, $appOnly['results']);
        $this->assertSame('app-agent', $appOnly['results'][0]['app']);
        $this->assertSame('stopped', $this->apps->find('app-agent')['status']);

        // `--app` + `--server` yang tidak cocok ⇒ failed tanpa menyentuh apa pun.
        $mismatch = $this->service()->reconcile(['app_id' => 'app-agent', 'server_id' => 'local']);
        $this->assertCount(1, $mismatch['failed']);
        $this->assertStringContainsString('bukan di "local"', (string) $mismatch['failed'][0]['error']);
        $this->assertSame(2, $this->handler->count(), 'sasaran tidak cocok dibatalkan sebelum HTTP');
    }

    public function testUnknownAppIsReportedAsFailedWithoutHttp(): void
    {
        $this->agent();

        $summary = $this->service()->reconcile(['app_id' => 'tidak-ada']);

        $this->assertSame(0, $summary['reconciled']);
        $this->assertCount(1, $summary['failed']);
        $this->assertSame('tidak-ada', $summary['failed'][0]['app']);
        $this->assertStringContainsString('tidak ditemukan', (string) $summary['failed'][0]['error']);
        $this->assertSame(0, $this->handler->count());
    }

    public function testUnknownServerIsRejectedBeforeAnyChange(): void
    {
        $this->localApp();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('tidak dikenal');

        try {
            $this->service()->reconcile(['server_id' => 'tidak-ada']);
        } finally {
            $this->assertSame('unknown', $this->apps->find(self::APP_ID)['status'], 'tanpa efek samping');
        }
    }

    public function testMissingTargetIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/--server|--app|--all/');

        $this->service()->reconcile([]);
    }

    public function testAppWithUnknownServerFailsButOthersContinue(): void
    {
        $this->apps->create([
            'id' => 'app-yatim',
            'name' => 'app-yatim',
            'server_id' => 'srv-hilang',
            'status' => 'unknown',
        ]);
        $this->localApp();
        $this->docker->rows = [$this->engineRow('running', [])];

        $summary = $this->service()->reconcile(['all' => true]);

        $this->assertCount(1, $summary['failed']);
        $this->assertSame('app-yatim', $summary['failed'][0]['app']);
        $this->assertSame('unknown', $this->apps->find('app-yatim')['status'], 'app yatim tidak diubah');
        $this->assertSame('running', $this->apps->find(self::APP_ID)['status']);
    }

    // ==================================================================
    // CLI (`cli/relocate.php reconcile`)
    // ==================================================================

    public function testCliUsageMentionsReconcile(): void
    {
        $result = $this->runCli([]);

        $this->assertSame(1, $result['code'], $result['stderr']);
        $this->assertStringContainsString('reconcile', $result['stderr']);
    }

    public function testCliReconcileWithoutTargetExitsTwo(): void
    {
        $result = $this->runCli(['reconcile']);

        $this->assertSame(2, $result['code'], $result['stdout'] . $result['stderr']);
        $this->assertStringContainsString('--server', $result['stderr']);
        $this->assertStringContainsString('--all', $result['stderr']);
    }

    public function testCliReconcileWithUnknownServerExitsTwo(): void
    {
        $result = $this->runCli(['reconcile', '--server=tidak-ada']);

        $this->assertSame(2, $result['code'], $result['stdout'] . $result['stderr']);
        $this->assertStringContainsString('tidak dikenal', $result['stderr']);
    }

    public function testCliReconcileAllWithoutAppsExitsZero(): void
    {
        $result = $this->runCli(['reconcile', '--all']);

        $this->assertSame(0, $result['code'], $result['stdout'] . $result['stderr']);
        $this->assertStringContainsString('reconciled', $result['stdout']);
        $this->assertStringContainsString('skipped', $result['stdout']);
    }

    public function testCliReconcileUnknownAppExitsOne(): void
    {
        $result = $this->runCli(['reconcile', '--app=tidak-ada']);

        $this->assertSame(1, $result['code'], $result['stdout'] . $result['stderr']);
        $this->assertStringContainsString('failed', $result['stderr']);
        $this->assertStringContainsString('tidak ditemukan', $result['stderr']);
    }

    // ==================================================================
    // Guard app sibuk (`deploying` / `stage=migration`)
    // ==================================================================

    public function testBusyAppsAreSkippedAndOthersContinue(): void
    {
        $this->localApp(['id' => 'app-deploy', 'name' => 'app-deploy', 'status' => 'deploying', 'stage' => 'build']);
        $this->localApp(['id' => 'app-ok', 'name' => 'app-ok', 'status' => 'unknown', 'stage' => 'restored']);

        $this->docker->rowsByProject = [
            'app-deploy' => [$this->engineRow('running', [])],
            'app-ok' => [$this->engineRow('running', [])],
        ];

        $summary = $this->service()->reconcile(['server_id' => 'local']);

        $this->assertSame([], $summary['failed'], 'app sibuk bukan kegagalan');
        $this->assertCount(1, $summary['skipped']);
        $this->assertSame('app-deploy', $summary['skipped'][0]['app']);
        $this->assertSame(ReconcileService::SKIP_BUSY, $summary['skipped'][0]['reason']);
        $this->assertCount(1, $summary['warnings']);
        $this->assertStringContainsString('deploying', $summary['warnings'][0]);

        $busy = $this->apps->find('app-deploy');
        $this->assertSame('deploying', $busy['status'], 'penanda sibuk tidak boleh dihapus');
        $this->assertSame('build', $busy['stage']);
        $this->assertSame([], $busy['containers']);

        $skippedRow = null;
        foreach ($summary['results'] as $row) {
            if ($row['app'] === 'app-deploy') {
                $skippedRow = $row;
            }
        }
        $this->assertNotNull($skippedRow);
        $this->assertTrue($skippedRow['skipped']);
        $this->assertFalse($skippedRow['changed']);

        // App lain tetap diproses.
        $this->assertSame('running', $this->apps->find('app-ok')['status']);
        $this->assertSame(1, $summary['reconciled']);
    }

    public function testMigrationStageIsSkippedWithoutTouchingAgent(): void
    {
        $this->agent();
        $this->agentApp(['status' => 'unknown', 'stage' => 'migration', 'message' => 'Migrasi berjalan.']);

        $summary = $this->service()->reconcile(['server_id' => 'srv-a']);

        $this->assertSame([], $summary['failed']);
        $this->assertCount(1, $summary['skipped']);
        $this->assertSame(ReconcileService::SKIP_BUSY, $summary['skipped'][0]['reason']);
        $this->assertSame(0, $this->handler->count(), 'app sibuk tidak boleh memanggil agen');

        $stored = $this->apps->find(self::APP_ID);
        $this->assertSame('migration', $stored['stage'], 'stage=migration dipertahankan');
        $this->assertSame('Migrasi berjalan.', $stored['message']);
        $this->assertSame(0, $summary['reconciled']);
        $this->assertSame(0, $summary['unchanged']);
    }

    public function testDryRunAlsoReportsSkipped(): void
    {
        $this->localApp(['id' => 'app-deploy', 'name' => 'app-deploy', 'status' => 'deploying']);
        $this->localApp(['id' => 'app-ok', 'name' => 'app-ok', 'status' => 'unknown']);
        $this->docker->rowsByProject = [
            'app-deploy' => [$this->engineRow('running', [])],
            'app-ok' => [$this->engineRow('running', [])],
        ];

        $summary = $this->service()->reconcile(['server_id' => 'local', 'dry_run' => true]);

        $this->assertTrue($summary['dry_run']);
        $this->assertCount(1, $summary['skipped']);
        $this->assertSame('app-deploy', $summary['skipped'][0]['app']);
        $this->assertSame(1, $summary['reconciled']);

        $this->assertSame('deploying', $this->apps->find('app-deploy')['status']);
        $this->assertSame('unknown', $this->apps->find('app-ok')['status'], 'dry-run tidak menulis');
    }

    public function testBusyAppIsReconciledAfterStateIsClean(): void
    {
        $this->localApp(['status' => 'deploying', 'stage' => 'build']);
        $this->docker->rows = [$this->engineRow('running', [])];

        $first = $this->service()->reconcile(['server_id' => 'local']);
        $this->assertCount(1, $first['skipped']);
        $this->assertSame(0, $first['reconciled']);

        // Pekerja deploy selesai: status kembali bersih.
        $this->apps->update(self::APP_ID, static function (array &$row): void {
            $row['status'] = 'unknown';
            $row['stage'] = 'restored';
        });

        $second = $this->service()->reconcile(['server_id' => 'local']);
        $this->assertSame([], $second['skipped']);
        $this->assertSame(1, $second['reconciled']);
        $this->assertSame('running', $this->apps->find(self::APP_ID)['status']);
    }

    // ==================================================================
    // Helper
    // ==================================================================

    private function service(): ReconcileService
    {
        return new ReconcileService($this->apps, $this->servers, function (array $server): DeployerInterface {
            if (ServerResolver::isLocal($server)) {
                return $this->localDeployer;
            }

            return DeployerFactory::createFor(
                $server,
                new AgentClient($server, $this->handler, 25, new TlsPinMaterializer($this->tmp . '/agent-tls'))
            );
        });
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function agent(array $overrides = []): array
    {
        return $this->servers->create(array_merge([
            'id' => 'srv-a',
            'name' => 'srv-a',
            'kind' => 'agent',
            'enabled' => true,
            'base_url' => 'https://srv-a.test:8443',
            'token' => 'agt_uji_reconcile_123',
            'tls_cert_pem' => self::pem(),
            'capabilities' => ['deploy', 'adopt'],
            'agent_version' => '0.1.0',
            'min_control_plane_version' => '0.1.0',
        ], $overrides));
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function agentApp(array $overrides = []): array
    {
        return $this->apps->create(array_merge([
            'id' => self::APP_ID,
            'name' => 'demo',
            'server_id' => 'srv-a',
            'source' => 'compose',
            'compose_files' => ['docker-compose.yml'],
            'env' => [],
            'status' => 'unknown',
            'stage' => 'restored',
            'message' => 'State belum disegarkan.',
            'containers' => [],
            'deploy_history' => [],
        ], $overrides));
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function localApp(array $overrides = []): array
    {
        return $this->apps->create(array_merge([
            'id' => self::APP_ID,
            'name' => 'demo',
            'server_id' => 'local',
            'source' => 'compose',
            'compose_files' => ['docker-compose.yml'],
            'subdomain' => 'demo',
            'status' => 'unknown',
            'stage' => 'restored',
            'message' => 'State belum disegarkan.',
            'containers' => [],
            'deploy_history' => [],
        ], $overrides));
    }

    /**
     * Baris `GET /containers/json` (Engine) untuk satu container project app.
     *
     * @param array<int,array<string,mixed>> $ports
     * @return array<string,mixed>
     */
    private function engineRow(string $state, array $ports): array
    {
        return [
            'Id' => 'c0ffee',
            'Names' => ['/demo-web-1'],
            'Image' => 'nginx:alpine',
            'State' => $state,
            'Labels' => ['com.docker.compose.project' => 'demo', 'com.docker.compose.service' => 'web'],
            'Ports' => $ports,
        ];
    }

    /**
     * Antre satu respons `GET /apps/{id}` (dokumen proyeksi agen).
     *
     * @param array<string,mixed> $doc
     */
    private function queueAgentDoc(array $doc): void
    {
        $this->handler->reply(200, json_encode(['code' => 0, 'app' => $doc]));
    }

    /**
     * @param array<int,string> $args
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function runCli(array $args): array
    {
        return (new ProcessRunner())->run(
            array_merge([PHP_BINARY, dirname(__DIR__) . '/cli/relocate.php'], $args),
            dirname(__DIR__),
            120,
            [
                'RAMES_DB_DIR' => $this->tmp . '/database',
                'DATABASE_PATH' => $this->tmp . '/database',
                'APPS_PATH' => $this->tmp . '/apps',
            ]
        );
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
