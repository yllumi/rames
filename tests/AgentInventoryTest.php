<?php
declare(strict_types=1);

namespace Tests;

use app\controller\AgentInventoryController;
use app\library\Agent\AgentClient;
use app\library\Agent\AgentError;
use app\library\Agent\AgentInventory;
use app\library\Agent\TlsPinMaterializer;
use app\library\Deploy\AgentDeployer;
use app\library\Docker\DockerClient;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use support\Request;

// Helper webman (`json()`, `config()`) dipakai kelas yang diuji.
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Engine API tiruan untuk inventaris: merekam filter `GET /containers/json`
 * dan melayani baris dari properti `$rows` (tanpa socket/Docker nyata).
 */
final class AgentInventoryFakeDocker extends DockerClient
{
    /** @var array<int,array<int,mixed>> */
    public array $filters = [];

    /** @var array<int,array> */
    public array $rows = [];

    public bool $fail = false;

    /** Sengaja tidak memanggil konstruktor induk: tidak ada socket/Guzzle. */
    public function __construct()
    {
    }

    public function listContainers(array $filters = [], ?int $timeoutSeconds = null): array
    {
        $this->filters[] = $filters;
        if ($this->fail) {
            throw new RuntimeException('Gagal terhubung ke Docker Engine: dial unix /var/run/docker.sock: no such file');
        }

        return $this->rows;
    }
}

/**
 * Handler Guzzle tiruan untuk sisi **control plane** (`AgentDeployer::appInventory`):
 * merekam panggilan dan melayani satu respons dari antrean.
 */
final class AgentInventoryHandler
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
        return $this->calls[$index];
    }

    public function __invoke(object $request, array $options): mixed
    {
        /** @var \Psr\Http\Message\RequestInterface $request */
        $this->calls[] = ['method' => $request->getMethod(), 'path' => $request->getUri()->getPath()];

        if ($this->queue === []) {
            throw new RuntimeException('AgentInventoryHandler: antrean respons habis');
        }

        return Create::promiseFor(array_shift($this->queue));
    }
}

/**
 * `GET /inventory/apps` (fase 3 relokasi) — inventaris project compose server
 * agent. Kontrak yang dikunci:
 *  1. project Rames sendiri (`rames`, `rames-agent`) / container tanpa label
 *     compose tidak pernah muncul (`ComposeDiscovery::EXCLUDED_PROJECTS`);
 *  2. respons hanya metadata project (whitelist field) — nilai env/secret tidak
 *     pernah ikut walau baris Engine memuatnya;
 *  3. batas jumlah project + `truncated` bekerja;
 *  4. kegagalan Engine ⇒ envelope **502** `{code:1,reason:'engine_failed'}`,
 *     tanpa menggemakan detail socket/path ke respons.
 */
class AgentInventoryTest extends TestCase
{
    private AgentInventoryFakeDocker $docker;

    protected function setUp(): void
    {
        $this->docker = new AgentInventoryFakeDocker();
        $this->cleanupDirs = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanupDirs as $dir) {
            self::removeTree($dir);
        }
    }

    public function testExcludesRamesProjectsAndOnlyReturnsMetadataWhitelist(): void
    {
        $this->docker->rows = [
            $this->row('rames', 'rames-webman', 'running', ['SUPER_SECRET_TOKEN' => 'jangan-bocor']),
            $this->row('rames-agent', 'rames-agent', 'running'),
            $this->row('demo-b', 'demo-b-web-1', 'exited'),
            $this->row('demo-a', 'demo-a-web-1', 'running'),
            $this->row('demo-a', 'demo-a-web-1', 'running', ['DB_PASSWORD' => 'jangan-bocor']),
            ['Id' => 'x1', 'Names' => ['/manual'], 'State' => 'running', 'Labels' => []],
        ];

        $inventory = (new AgentInventory($this->docker))->projects();

        $this->assertSame(
            ['demo-a', 'demo-b'],
            array_column($inventory['projects'], 'project'),
            'project dashboard sendiri & container tanpa label compose tidak pernah muncul'
        );
        $this->assertFalse($inventory['truncated']);

        foreach ($inventory['projects'] as $project) {
            $this->assertSame(AgentInventory::PROJECT_FIELDS, array_keys($project));
        }

        $this->assertSame(2, $inventory['projects'][0]['containers']);
        $this->assertSame('running', $inventory['projects'][0]['state']);
        $this->assertSame(1, $inventory['projects'][1]['containers']);
        $this->assertSame('stopped', $inventory['projects'][1]['state']);

        $encoded = (string) json_encode($inventory);
        $this->assertStringNotContainsString('jangan-bocor', $encoded, 'nilai env/secret tidak boleh ikut');
        $this->assertStringNotContainsString('SUPER_SECRET_TOKEN', $encoded);

        // Satu pemindaian Engine dengan filter label compose (sumber tunggal discovery).
        $this->assertSame([['label' => ['com.docker.compose.project']]], $this->docker->filters);
    }

    public function testProjectLimitAndTruncatedFlag(): void
    {
        $this->docker->rows = [
            $this->row('demo-a', 'a-1', 'running'),
            $this->row('demo-b', 'b-1', 'running'),
            $this->row('demo-c', 'c-1', 'running'),
        ];

        $limited = (new AgentInventory($this->docker))->projects(2);
        $this->assertSame(['demo-a', 'demo-b'], array_column($limited['projects'], 'project'));
        $this->assertTrue($limited['truncated'], 'pemotongan wajib dilaporkan');

        $all = (new AgentInventory($this->docker))->projects(10);
        $this->assertCount(3, $all['projects']);
        $this->assertFalse($all['truncated']);

        // Batas absurd ditahan: 0/negatif ⇒ minimal 1 project.
        $this->assertCount(1, (new AgentInventory($this->docker))->projects(0)['projects']);
    }

    public function testEngineFailureIsReportedAs502Envelope(): void
    {
        $this->docker->fail = true;

        $response = (new AgentInventoryController($this->docker))->apps($this->request('GET', '/inventory/apps'));
        $body = json_decode($response->rawBody(), true);

        $this->assertSame(502, $response->getStatusCode());
        $this->assertIsArray($body);
        $this->assertSame(1, $body['code']);
        $this->assertSame('engine_failed', $body['reason']);
        $this->assertStringNotContainsString('docker.sock', (string) $body['error'], 'path host tidak bocor');
    }

    public function testSuccessEnvelopeShape(): void
    {
        $this->docker->rows = [$this->row('demo-a', 'a-1', 'running')];

        $response = (new AgentInventoryController($this->docker))->apps($this->request('GET', '/inventory/apps'));
        $body = json_decode($response->rawBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $body['code']);
        $this->assertSame('demo-a', $body['data']['projects'][0]['project']);
        $this->assertFalse($body['data']['truncated']);
    }

    /** Batas `MAX_PROJECTS` ditegakkan & pelaporannya lewat `truncated`. */
    public function testProjectCapIsEnforcedAndReportedAsTruncated(): void
    {
        $rows = [];
        for ($i = 0; $i < AgentInventory::MAX_PROJECTS + 5; $i++) {
            $rows[] = $this->row(sprintf('proj-%03d', $i), 'c-' . $i, 'running');
        }
        $this->docker->rows = $rows;

        $inventory = (new AgentInventory($this->docker))->projects();

        $this->assertCount(AgentInventory::MAX_PROJECTS, $inventory['projects']);
        $this->assertTrue($inventory['truncated']);
        $this->assertSame('proj-000', $inventory['projects'][0]['project']);
        $this->assertSame(
            sprintf('proj-%03d', AgentInventory::MAX_PROJECTS - 1),
            $inventory['projects'][AgentInventory::MAX_PROJECTS - 1]['project']
        );
    }

    /**
     * Sisi control plane: `AgentDeployer::appInventory()` menormalkan bentuk
     * respons agen (field asing dibuang, angka/boolean di-cast) dan meneruskan
     * 404 sebagai `AgentError` `not_found` (agen lama ⇒ "perbarui agen").
     */
    public function testAgentDeployerNormalizesInventoryResponse(): void
    {
        $handler = new AgentInventoryHandler();
        $handler->reply(200, json_encode([
            'code' => 0,
            'data' => [
                'projects' => [[
                    'project' => 'demo',
                    'working_dir' => '/srv/demo',
                    'config_files' => ['/srv/demo/docker-compose.yml', 42],
                    'containers' => '2',
                    'state' => 'running',
                    'images' => ['nginx:alpine'],
                    'token' => 'jangan-bocor',
                ]],
                'truncated' => 1,
            ],
        ]));

        $inventory = $this->controlPlaneAgent($handler)->appInventory();

        $this->assertSame('/inventory/apps', $handler->call(0)['path']);
        $this->assertTrue($inventory['truncated']);
        $this->assertSame([
            'project' => 'demo',
            'working_dir' => '/srv/demo',
            'config_files' => ['/srv/demo/docker-compose.yml', '42'],
            'containers' => 2,
            'state' => 'running',
        ], $inventory['projects'][0]);
        $this->assertStringNotContainsString('jangan-bocor', (string) json_encode($inventory));
    }

    public function testAgentDeployerMapsMissingInventoryEndpointToNotFound(): void
    {
        $handler = new AgentInventoryHandler();
        $handler->reply(404, json_encode(['code' => 1, 'error' => 'tidak ada', 'reason' => 'not_found']));

        $agent = $this->controlPlaneAgent($handler);

        try {
            $agent->appInventory();
            $this->fail('404 agen lama harus menjadi AgentError not_found');
        } catch (AgentError $e) {
            $this->assertSame(AgentError::NOT_FOUND, $e->reason);
            $this->assertStringContainsString('inventaris', strtolower($e->getMessage()));
        }
    }

    /** Deployer agent dengan handler tiruan & PEM di direktori temp. */
    private function controlPlaneAgent(AgentInventoryHandler $handler): AgentDeployer
    {
        $tlsDir = sys_get_temp_dir() . '/rames-inv-tls-' . bin2hex(random_bytes(4));

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'agent.test'], $key, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $pem);

        $server = [
            'id' => 'srv-inv',
            'name' => 'srv-inv',
            'kind' => 'agent',
            'base_url' => 'https://srv-inv.test:8443',
            'token' => 'agt_inv_uji',
            'tls_cert_pem' => (string) $pem,
        ];

        $agent = AgentDeployer::forServer(
            $server,
            new AgentClient($server, $handler, 25, new TlsPinMaterializer($tlsDir))
        );
        $this->assertNotNull($agent);
        $this->cleanupDirs[] = $tlsDir;

        return $agent;
    }

    /** @var array<int,string> */
    private array $cleanupDirs = [];

    /**
     * @param array<string,string> $envLabel hanya untuk membuktikan nilai tidak bocor
     * @return array<string,mixed>
     */
    private function row(string $project, string $container, string $state, array $envLabel = []): array
    {
        return [
            'Id' => 'id-' . $container,
            'Names' => ['/' . $container],
            'Image' => 'nginx:alpine',
            'State' => $state,
            'Labels' => [
                'com.docker.compose.project' => $project,
                'com.docker.compose.service' => 'web',
                'com.docker.compose.project.working_dir' => '/srv/' . $project,
                'com.docker.compose.project.config_files' => '/srv/' . $project . '/docker-compose.yml',
            ],
            // Docker API tidak mengirim `Env` di list endpoint; field ini hanya
            // memastikan shaping inventaris tidak menyalin apa pun di luar whitelist.
            'Env' => array_map(static fn (string $k, string $v): string => $k . '=' . $v, array_keys($envLabel), $envLabel),
        ];
    }

    private function request(string $method, string $path): Request
    {
        return new Request("{$method} {$path} HTTP/1.1\r\nHost: agent.example.test\r\n\r\n");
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
