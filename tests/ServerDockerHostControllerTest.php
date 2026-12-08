<?php
declare(strict_types=1);

namespace Tests;

use app\controller\ServerController;
use app\library\Agent\AgentClient;
use app\library\Agent\TlsPinMaterializer;
use app\library\Docker\DockerClient;
use app\library\Docker\DockerHostRunner;
use app\library\Docker\DockerHostService;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use app\library\Support\ProcessRunner;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use support\Request;
use Webman\Config;
use Webman\Http\Response;

/**
 * Aksi dashboard pemeliharaan host Docker di {@see ServerController} — TANPA
 * HTTP, Docker, systemd, atau jaringan nyata.
 *
 * Yang dibuktikan:
 *  (a) non-admin ⇒ **404** untuk keempat aksi, **tanpa** membangun dispatcher /
 *      memanggil agent (tanpa efek samping);
 *  (b) `dockerHostPool` dengan `confirm` kosong/salah ⇒ 400 dan expand **tidak**
 *      dipanggil; konfirmasi benar ⇒ diteruskan sekali + respons sukses;
 *  (c) `dockerHostPrune` nama tidak sah ⇒ 400 (tanpa panggilan agent), nama sah
 *      ⇒ diteruskan sebagai `{names:[...]}`;
 *  (d) `dockerHostStatus` agent tak terjangkau ⇒ **200** `state=unreachable`
 *      (bukan 4xx — restart Docker memang memutus transport sesaat), sedangkan
 *      status sah `failed` (membawa `error`) diteruskan apa adanya + konfirmasi
 *      harus persis `RESTART` (tanpa `trim`);
 *  (e) `dockerHost` lokal memakai dispatcher dengan runner seam (tanpa socket)
 *      dan menyertakan `pool_default` dari config.
 */
class ServerDockerHostControllerTest extends TestCase
{
    private const ADMIN = ['id' => 'u1', 'username' => 'admin', 'role' => 'admin'];
    private const MEMBER = ['id' => 'u2', 'username' => 'budi', 'role' => 'member'];
    private const BASE_URL = 'https://10.9.9.9:8443';
    private const TOKEN = 'agt_uji_ctrl_docker_host_91ab';

    private static ?string $pem = null;

    private string $tmp;

    private string $db;

    private string $tlsDir;

    /** @var array<string,mixed> */
    private array $configState = [];

    protected function setUp(): void
    {
        SqliteDatabase::reset();

        $this->tmp = sys_get_temp_dir() . '/rames-srvdockerhost-' . getmypid() . '-' . bin2hex(random_bytes(5));
        $this->db = $this->tmp . '/rames.sqlite';
        $this->tlsDir = $this->tmp . '/agent-tls';
        mkdir($this->tmp . '/config', 0777, true);

        $this->configState = $this->snapshotConfigState();
        $this->useConfig();
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        $this->restoreConfigState($this->configState);
        self::removeTree($this->tmp);
    }

    // ------------------------------------------------------------------
    // (a) admin-only ⇒ 404 tanpa efek samping
    // ------------------------------------------------------------------

    public function testMemberGets404OnAllDockerHostActionsWithoutSideEffects(): void
    {
        $agent = $this->agentServer();
        $controller = $this->controller(self::MEMBER);
        $before = $this->store()->all();
        $id = (string) $agent['id'];

        $actions = [
            'dockerHost' => fn (): Response => $controller->dockerHost($this->get('/servers/' . $id . '/docker-host', true), $id),
            'dockerHostPrune' => fn (): Response => $controller->dockerHostPrune($this->post('/servers/' . $id . '/docker-host/prune', ['names' => ['x_default']]), $id),
            'dockerHostPool' => fn (): Response => $controller->dockerHostPool($this->post('/servers/' . $id . '/docker-host/pool', ['confirm' => 'RESTART']), $id),
            'dockerHostStatus' => fn (): Response => $controller->dockerHostStatus($this->get('/servers/' . $id . '/docker-host/status', true), $id),
        ];

        foreach ($actions as $name => $call) {
            self::assertSame(404, $call()->getStatusCode(), $name . ' harus menolak member dengan 404');
        }

        self::assertSame(0, $controller->handler()->count(), 'member tidak boleh memicu panggilan agent');
        self::assertSame($before, $this->store()->all(), 'member tidak boleh mengubah registry server');
        self::assertSame([], $controller->flashes, 'member tidak boleh memicu flash');
    }

    // ------------------------------------------------------------------
    // (b) pool: konfirmasi wajib, tanpa efek samping bila salah
    // ------------------------------------------------------------------

    public static function badConfirmProvider(): array
    {
        return [
            'tanpa confirm' => [[]],
            'nilai salah' => [['confirm' => 'restart']],
            'nilai lain' => [['confirm' => 'YES']],
            'spasi di tepi' => [['confirm' => ' RESTART ']],
        ];
    }

    /**
     * @dataProvider badConfirmProvider
     * @param array<string,string> $fields
     */
    public function testPoolRejectsMissingOrWrongConfirmationWithoutExpanding(array $fields): void
    {
        $agent = $this->agentServer();
        $controller = $this->admin();
        $id = (string) $agent['id'];

        $response = $controller->dockerHostPool($this->post('/servers/' . $id . '/docker-host/pool', $fields), $id);

        self::assertSame(400, $response->getStatusCode());
        $payload = $this->json($response);
        self::assertSame(400, $payload['code'] ?? null);
        self::assertArrayHasKey('msg', $payload);
        self::assertSame(0, $controller->handler()->count(), 'expand tidak boleh dipanggil tanpa konfirmasi');
    }

    public function testPoolWithConfirmationForwardsAndExplainsRestart(): void
    {
        $agent = $this->agentServer();
        $controller = $this->admin();
        $id = (string) $agent['id'];
        $controller->handler()->reply(200, $this->envelope([
            'ok' => true,
            'queued' => true,
            'operation_id' => 'op-42',
            'message' => 'Restart Docker dijadwalkan',
            'error' => null,
        ]));

        $response = $controller->dockerHostPool(
            $this->post('/servers/' . $id . '/docker-host/pool', ['confirm' => 'RESTART']),
            $id
        );

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->json($response);
        self::assertSame(0, $payload['code'] ?? null);
        self::assertTrue($payload['data']['queued'] ?? null);
        self::assertSame('op-42', $payload['data']['operation_id'] ?? null);
        self::assertStringContainsString('restart', strtolower((string) ($payload['msg'] ?? '')));

        self::assertSame(['POST /system/docker-host/pool'], $controller->handler()->calls());
        self::assertSame(['confirm' => 'RESTART'], json_decode((string) $controller->handler()->bodies[0], true));
    }

    // ------------------------------------------------------------------
    // (c) prune: validasi nama sebelum memanggil service
    // ------------------------------------------------------------------

    public static function invalidNamesProvider(): array
    {
        return [
            'kosong' => [[]],
            'spasi' => [['names' => ['nama network']]],
            'simbol' => [['names' => ['-leading-dash']]],
            'path' => [['names' => ['../etc/passwd']]],
            'bukan skalar' => [['names' => [['nested']]]],
        ];
    }

    /**
     * @dataProvider invalidNamesProvider
     * @param array<string,mixed> $fields
     */
    public function testPruneRejectsInvalidNamesWithoutCallingAgent(array $fields): void
    {
        $agent = $this->agentServer();
        $controller = $this->admin();
        $id = (string) $agent['id'];

        $response = $controller->dockerHostPrune(
            $this->post('/servers/' . $id . '/docker-host/prune', $fields),
            $id
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(400, $this->json($response)['code'] ?? null);
        self::assertSame(0, $controller->handler()->count(), 'nama tidak sah tidak boleh diteruskan ke agent');
    }

    public function testPruneForwardsValidNamesAndReturnsRunnerResult(): void
    {
        $agent = $this->agentServer();
        $controller = $this->admin();
        $id = (string) $agent['id'];
        $controller->handler()->reply(200, $this->envelope([
            'ok' => true,
            'removed' => ['x_default'],
            'skipped' => ['y_default'],
            'error' => null,
        ]));

        $response = $controller->dockerHostPrune(
            $this->post('/servers/' . $id . '/docker-host/prune', ['names' => ['x_default', 'y_default']]),
            $id
        );

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->json($response);
        self::assertSame(0, $payload['code'] ?? null);
        self::assertSame(
            ['ok' => true, 'removed' => ['x_default'], 'skipped' => ['y_default'], 'error' => null],
            $payload['data'] ?? null
        );

        self::assertSame(['POST /system/docker-host/prune'], $controller->handler()->calls());
        self::assertSame(
            ['names' => ['x_default', 'y_default']],
            json_decode((string) $controller->handler()->bodies[0], true)
        );
    }

    public function testPruneAcceptsCommaSeparatedString(): void
    {
        $agent = $this->agentServer();
        $controller = $this->admin();
        $id = (string) $agent['id'];
        $controller->handler()->reply(200, $this->envelope([
            'ok' => true,
            'removed' => [],
            'skipped' => ['a_default', 'b_default'],
            'error' => null,
        ]));

        $response = $controller->dockerHostPrune(
            $this->post('/servers/' . $id . '/docker-host/prune', ['names' => 'a_default, b_default']),
            $id
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['names' => ['a_default', 'b_default']],
            json_decode((string) $controller->handler()->bodies[0], true)
        );
    }

    public function testPruneFailureIs400WithRemovedDetails(): void
    {
        $agent = $this->agentServer();
        $controller = $this->admin();
        $id = (string) $agent['id'];
        $controller->handler()->reply(200, $this->envelope([
            'ok' => false,
            'removed' => [],
            'skipped' => ['x_default'],
            'error' => 'engine menolak penghapusan',
        ]));

        $response = $controller->dockerHostPrune(
            $this->post('/servers/' . $id . '/docker-host/prune', ['names' => ['x_default']]),
            $id
        );

        self::assertSame(400, $response->getStatusCode());
        $payload = $this->json($response);
        self::assertSame(400, $payload['code'] ?? null);
        self::assertSame('engine menolak penghapusan', $payload['msg'] ?? null);
        self::assertSame(['x_default'], $payload['data']['skipped'] ?? null);
    }

    // ------------------------------------------------------------------
    // (d) status agent tak terjangkau ⇒ 200 unreachable
    // ------------------------------------------------------------------

    public function testStatusReturnsUnreachableEnvelopeForAgentTransportFailure(): void
    {
        $agent = $this->agentServer();
        $controller = $this->admin();
        $id = (string) $agent['id'];
        $controller->handler()->fail(new ConnectException(
            'cURL error 7: Failed to connect to 10.9.9.9 port 8443',
            new GuzzleRequest('GET', self::BASE_URL . '/system/docker-host/status')
        ));

        $response = $controller->dockerHostStatus(
            $this->get('/servers/' . $id . '/docker-host/status', true),
            $id
        );

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->json($response);
        self::assertSame(0, $payload['code'] ?? null);
        self::assertSame('unreachable', $payload['data']['state'] ?? null);
        self::assertFalse($payload['data']['docker_reachable'] ?? true);
        self::assertStringNotContainsString('10.9.9.9', (string) ($payload['data']['message'] ?? ''));
    }

    public function testStatusForwardsFailedStateAndErrorInsteadOfUnreachable(): void
    {
        $agent = $this->agentServer();
        $controller = $this->admin();
        $id = (string) $agent['id'];
        $controller->handler()->reply(200, $this->envelope([
            'state' => 'failed',
            'step' => 'restore',
            'message' => 'Restart Docker gagal; konfigurasi semula dipulihkan.',
            'error' => 'systemctl restart docker keluar dengan kode 1',
            'restored' => true,
        ]));

        $response = $controller->dockerHostStatus(
            $this->get('/servers/' . $id . '/docker-host/status', true),
            $id
        );

        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'] ?? [];
        self::assertSame('failed', $data['state'] ?? null, 'status failed tidak boleh jadi unreachable');
        self::assertSame(
            'systemctl restart docker keluar dengan kode 1',
            $data['error'] ?? null,
            'kegagalan asli + info rollback wajib diteruskan'
        );
        self::assertTrue($data['restored'] ?? false);
        self::assertSame(['GET /system/docker-host/status'], $controller->handler()->calls());
    }

    // ------------------------------------------------------------------
    // (e) laporan lokal via seam runner (tanpa socket) + pool_default
    // ------------------------------------------------------------------

    public function testDockerHostLocalUsesRunnerSeamAndReportsPoolDefault(): void
    {
        $controller = $this->admin();
        $docker = new ServerDockerHostFakeDocker();
        $docker->networks = [[
            'Id' => 'id-demo',
            'Name' => 'demo_default',
            'Containers' => [],
            'Labels' => ['com.docker.compose.network' => 'demo_default'],
            'IPAM' => ['Config' => [['Subnet' => '10.64.1.0/24']]],
        ]];
        $controller->localRunner = new DockerHostRunner(
            new ServerDockerHostFakeProcess(),
            $docker,
            $this->tmp
        );

        $response = $controller->dockerHost(
            $this->get('/servers/' . ServerStore::LOCAL_ID . '/docker-host', true),
            ServerStore::LOCAL_ID
        );

        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'] ?? [];
        self::assertSame(ServerStore::LOCAL_ID, $data['server_id'] ?? null);
        self::assertFalse($data['is_agent'] ?? true);
        self::assertSame(['demo_default'], $data['report']['prunable'] ?? null);
        self::assertSame('idle', $data['status']['state'] ?? null);
        self::assertSame('10.64.0.0/10', $data['pool_default']['base'] ?? null);
        self::assertSame(24, $data['pool_default']['size'] ?? null);
    }

    public function testDockerHostAgentUnwrapsReportAndStatusFromOneCall(): void
    {
        $agent = $this->agentServer();
        $controller = $this->admin();
        $id = (string) $agent['id'];
        $controller->handler()->reply(200, $this->envelope([
            'report' => ['networks' => 3, 'prunable' => ['x_default']],
            'status' => ['state' => 'running'],
        ]));

        $response = $controller->dockerHost($this->get('/servers/' . $id . '/docker-host', true), $id);

        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'] ?? [];
        self::assertTrue($data['is_agent'] ?? false);
        self::assertSame(['networks' => 3, 'prunable' => ['x_default']], $data['report'] ?? null);
        self::assertSame(['state' => 'running'], $data['status'] ?? null);
        self::assertSame(['GET /system/docker-host'], $controller->handler()->calls(), 'cukup satu panggilan agent');
    }

    public function testUnknownServerIs404Json(): void
    {
        $controller = $this->admin();

        $response = $controller->dockerHostStatus($this->get('/servers/ghost/docker-host/status', true), 'ghost');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(1, $this->json($response)['code'] ?? null);
    }

    // ------------------------------------------------------------------
    // Helper
    // ------------------------------------------------------------------

    private function admin(): ServerDockerHostFakeServerController
    {
        return $this->controller(self::ADMIN);
    }

    private function controller(?array $user): ServerDockerHostFakeServerController
    {
        $controller = new ServerDockerHostFakeServerController($this->store(), $this->tlsDir);
        $controller->user = $user;

        return $controller;
    }

    /** @return array<string,mixed> */
    private function agentServer(): array
    {
        return $this->store()->create([
            'id' => 'srv-agent',
            'name' => 'vps-agent',
            'kind' => 'agent',
            'base_url' => self::BASE_URL,
            'token' => self::TOKEN,
            'tls_cert_pem' => self::pem(),
            'enabled' => true,
        ]);
    }

    private function store(): ServerStore
    {
        return new ServerStore($this->db);
    }

    /** @param array<string,mixed> $data */
    private function envelope(array $data): string
    {
        return (string) json_encode(['code' => 0, 'data' => $data]);
    }

    /** @return array<string,mixed> */
    private function json(Response $response): array
    {
        $decoded = json_decode($response->rawBody(), true);
        self::assertIsArray($decoded, 'Respons harus JSON: ' . $response->rawBody());

        return $decoded;
    }

    /** @param array<string,mixed> $fields */
    private function post(string $path, array $fields): Request
    {
        $body = http_build_query($fields);
        $headers = "Host: localhost\r\nAccept: application/json\r\n"
            . "Content-Type: application/x-www-form-urlencoded\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n";

        return new Request("POST {$path} HTTP/1.1\r\n{$headers}\r\n{$body}");
    }

    private function get(string $path, bool $json = false): Request
    {
        $headers = "Host: localhost\r\n" . ($json ? "Accept: application/json\r\n" : '');

        return new Request("GET {$path} HTTP/1.1\r\n{$headers}\r\n");
    }

    private static function pem(): string
    {
        if (self::$pem !== null) {
            return self::$pem;
        }

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => 'agent.test'], $key, ['digest_alg' => 'sha256']);
        self::assertNotFalse($csr);
        $cert = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256']);
        self::assertNotFalse($cert);
        self::assertTrue(openssl_x509_export($cert, $pem));

        return self::$pem = (string) $pem;
    }

    /** @return array<string,mixed> */
    private function snapshotConfigState(): array
    {
        $state = [];
        foreach (['config', 'configPath', 'loaded', 'flatCache'] as $name) {
            $prop = new ReflectionProperty(Config::class, $name);
            $prop->setAccessible(true);
            $state[$name] = $prop->getValue(null);
        }

        return $state;
    }

    /** @param array<string,mixed> $state */
    private function restoreConfigState(array $state): void
    {
        foreach ($state as $name => $value) {
            $prop = new ReflectionProperty(Config::class, $name);
            $prop->setAccessible(true);
            $prop->setValue(null, $value);
        }
    }

    private function useConfig(): void
    {
        Config::clear();
        file_put_contents($this->tmp . '/config/app.php', "<?php return [];\n");
        file_put_contents(
            $this->tmp . '/config/deploy.php',
            '<?php return ' . var_export([
                'sqlite_file' => $this->db,
                'database_path' => $this->tmp,
                'port_range' => ['start' => 30000, 'end' => 30999],
                'app_domain' => 'localhost',
                'docker_host_status_dir' => $this->tmp . '/docker-host',
                'docker_host_helper_image' => 'alpine-test:1.0',
                'docker_pool_base' => '10.64.0.0/10',
                'docker_pool_size' => 24,
            ], true) . ';' . PHP_EOL
        );
        Config::load($this->tmp . '/config');
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeTree($path . '/' . $entry);
        }
        @rmdir($path);
    }
}

/**
 * Subclass seam: user login, flash, dan klien agent (handler tiruan) tanpa
 * session/jaringan. Jalur lokal memakai runner yang disuntikkan tes — tidak
 * pernah menyentuh `/var/run/docker.sock`.
 */
class ServerDockerHostFakeServerController extends ServerController
{
    public ?array $user = null;

    /** @var array<int,array{type:string,message:string}> */
    public array $flashes = [];

    public ?DockerHostRunner $localRunner = null;

    private ServerDockerHostFakeHandler $handler;

    public function __construct(ServerStore $servers, private readonly string $tlsDir)
    {
        parent::__construct($servers);
        $this->handler = new ServerDockerHostFakeHandler();
    }

    public function handler(): ServerDockerHostFakeHandler
    {
        return $this->handler;
    }

    protected function currentUser(): ?array
    {
        return $this->user;
    }

    protected function flash(string $type, string $message): void
    {
        $this->flashes[] = ['type' => $type, 'message' => $message];
    }

    protected function agentClient(array $server): AgentClient
    {
        return new AgentClient($server, $this->handler, 5, $this->pinMaterializer());
    }

    protected function pinMaterializer(): TlsPinMaterializer
    {
        return new TlsPinMaterializer($this->tlsDir);
    }

    protected function dockerHostService(array $server): DockerHostService
    {
        if ($this->localRunner !== null && ($server['kind'] ?? '') === 'local') {
            return new DockerHostService($server, $this->localRunner, null);
        }

        return parent::dockerHostService($server);
    }
}

/** `ProcessRunner` palsu: merekam argv, tidak pernah menjalankan docker/systemd. */
final class ServerDockerHostFakeProcess extends ProcessRunner
{
    /** @var array<int,array<int,string>> */
    public array $commands = [];

    /** @param array<int,string> $command */
    public function run(array $command, ?string $cwd = null, int $timeout = 300, array $env = [], ?string $stdin = null): array
    {
        $this->commands[] = array_values(array_map('strval', $command));

        return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timedOut' => false];
    }
}

/** `DockerClient` palsu: network dari array, tanpa socket/Guzzle. */
final class ServerDockerHostFakeDocker extends DockerClient
{
    /** @var array<int,array<string,mixed>> */
    public array $networks = [];

    public function __construct()
    {
    }

    public function listNetworks(array $filters = []): array
    {
        return $this->networks;
    }

    public function ping(): bool
    {
        return true;
    }
}

/** Handler Guzzle tiruan: merekam path + body, menjawab dari antrean. */
final class ServerDockerHostFakeHandler
{
    /** @var list<array{method:string,path:string}> */
    public array $recorded = [];

    /** @var list<string> */
    public array $bodies = [];

    /** @var list<GuzzleResponse|\Throwable> */
    private array $queue = [];

    public function reply(int $status, string $body = ''): self
    {
        $this->queue[] = new GuzzleResponse($status, ['Content-Type' => 'application/json'], $body);

        return $this;
    }

    public function fail(\Throwable $error): self
    {
        $this->queue[] = $error;

        return $this;
    }

    public function count(): int
    {
        return count($this->recorded);
    }

    /** @return list<string> */
    public function calls(): array
    {
        return array_map(
            static fn (array $call): string => $call['method'] . ' ' . $call['path'],
            $this->recorded
        );
    }

    public function __invoke(object $request, array $options): mixed
    {
        /** @var \Psr\Http\Message\RequestInterface $request */
        $this->recorded[] = ['method' => $request->getMethod(), 'path' => $request->getUri()->getPath()];
        $this->bodies[] = (string) $request->getBody();

        if ($this->queue === []) {
            throw new RuntimeException('ServerDockerHostFakeHandler: tidak ada respons tersisa');
        }

        $next = array_shift($this->queue);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return Create::promiseFor($next);
    }
}
