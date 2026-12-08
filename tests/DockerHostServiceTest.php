<?php
declare(strict_types=1);

namespace Tests;

use app\library\Agent\AgentClient;
use app\library\Agent\TlsPinMaterializer;
use app\library\Docker\DockerClient;
use app\library\Docker\DockerHostRunner;
use app\library\Docker\DockerHostService;
use app\library\Support\ProcessRunner;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Webman\Config;

// Helper webman (`config()`, `runtime_path()`) membaca konstanta BASE_PATH.
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Dispatcher pemeliharaan host Docker ({@see DockerHostService}) — TANPA Docker,
 * systemd, atau jaringan nyata.
 *
 * Yang dibuktikan:
 *  (i)  jalur lokal mendelegasikan ke `DockerHostRunner` (seam proses/Engine) dan
 *       menormalkan `ok/removed/skipped/error` serta `queued/operation_id`;
 *  (ii) jalur agent membuka envelope `{code:0,data:…}` untuk report/status/prune/
 *       expand, mengirim path & body yang benar (`names`, `confirm=RESTART`);
 *  (iii) galat transport agent menjadi kunci `error` yang tersanitasi (tanpa
 *       host/token) dan **tidak pernah melempar**;
 *  (iv) hasil agent tanpa `ok` eksplisit gagal-aman (`ok=false`).
 */
class DockerHostServiceTest extends TestCase
{
    private const BASE_URL = 'https://10.9.9.9:8443';
    private const TOKEN = 'agt_uji_docker_host_7c1f';

    private static ?string $pem = null;

    private string $tmp;

    private string $tlsDir;

    /** @var array<string,mixed> */
    private array $configState = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames-docker-host-svc-' . bin2hex(random_bytes(5));
        $this->tlsDir = $this->tmp . '/agent-tls';
        mkdir($this->tmp . '/config', 0700, true);

        $this->configState = $this->snapshotConfigState();
        file_put_contents($this->tmp . '/config/app.php', "<?php\n\nreturn [];\n");
        file_put_contents(
            $this->tmp . '/config/deploy.php',
            "<?php\n\nreturn " . var_export([
                'sqlite_file' => $this->tmp . '/apps.sqlite',
                'docker_host_status_dir' => $this->tmp . '/status',
                'docker_host_helper_image' => 'alpine-test:1.0',
                'docker_pool_base' => '10.64.0.0/10',
                'docker_pool_size' => 24,
            ], true) . ";\n"
        );
        Config::load($this->tmp . '/config');
    }

    protected function tearDown(): void
    {
        $this->restoreConfigState($this->configState);
        self::removeTree($this->tmp);
    }

    // ==================================================================
    // Jalur lokal
    // ==================================================================

    public function testLocalReportAndStatusUseRunnerSeams(): void
    {
        $docker = new DockerHostServiceFakeDocker();
        $docker->networks = [
            self::network('id-demo', 'demo_default', 0),
            self::network('id-busy', 'busy_default', 1),
        ];
        $service = $this->local($docker, new DockerHostServiceFakeProcess());

        $report = $service->report();
        self::assertFalse($service->isAgent());
        self::assertSame(['demo_default'], $report['prunable']);
        self::assertTrue($report['docker_reachable']);

        $status = $service->status();
        self::assertSame('idle', $status['state']);
        self::assertTrue($status['docker_reachable']);
    }

    public function testLocalPruneDelegatesAndNormalizes(): void
    {
        $docker = new DockerHostServiceFakeDocker();
        $docker->networks = [self::network('id-demo', 'demo_default', 0)];
        $service = $this->local($docker, new DockerHostServiceFakeProcess());

        $result = $service->prune(['demo_default', 'ghost_default']);

        self::assertSame(
            ['ok' => true, 'removed' => ['demo_default'], 'skipped' => ['ghost_default'], 'error' => null],
            $result
        );
        self::assertSame(['id-demo'], $docker->removed);
    }

    public function testLocalExpandQueuesRestartViaHelper(): void
    {
        $process = new DockerHostServiceFakeProcess();
        $service = $this->local(new DockerHostServiceFakeDocker(), $process);

        $result = $service->expand();

        self::assertTrue($result['ok']);
        self::assertTrue($result['queued']);
        self::assertIsString($result['operation_id']);
        self::assertNull($result['error']);
        self::assertNotSame([], $process->commands, 'helper harus dijalankan lewat ProcessRunner (argv array)');
    }

    // ==================================================================
    // Jalur agent — envelope dibuka
    // ==================================================================

    public function testAgentReportUnwrapsDataEnvelope(): void
    {
        $handler = new DockerHostServiceFakeHandler();
        $handler->reply(200, self::envelope([
            'report' => ['networks' => 2, 'prunable' => ['x_default']],
            'status' => ['state' => 'running'],
        ]));

        $service = $this->agent($handler);
        $report = $service->report();

        self::assertTrue($service->isAgent());
        self::assertSame(['networks' => 2, 'prunable' => ['x_default']], $report['report']);
        self::assertSame(['state' => 'running'], $report['status']);
        self::assertSame(['GET /system/docker-host'], $handler->calls());
    }

    public function testAgentStatusUnwrapsDataEnvelope(): void
    {
        $handler = new DockerHostServiceFakeHandler();
        $handler->reply(200, self::envelope(['state' => 'idle', 'docker_reachable' => true]));

        $status = $this->agent($handler)->status();

        self::assertSame(['state' => 'idle', 'docker_reachable' => true], $status);
        self::assertSame(['GET /system/docker-host/status'], $handler->calls());
    }

    public function testAgentTransportFailureReturnsSanitizedErrorWithoutThrowing(): void
    {
        $handler = new DockerHostServiceFakeHandler();
        $handler->fail(new ConnectException(
            'cURL error 7: Failed to connect to 10.9.9.9 port 8443 token ' . self::TOKEN,
            new GuzzleRequest('GET', self::BASE_URL . '/system/docker-host')
        ));

        $report = $this->agent($handler)->report();

        self::assertArrayHasKey('error', $report);
        $message = (string) $report['error'];
        self::assertNotSame('', $message);
        self::assertStringNotContainsString('10.9.9.9', $message, 'alamat agent tidak boleh bocor');
        self::assertStringNotContainsString(self::TOKEN, $message, 'token tidak boleh bocor');
    }

    public function testAgentPruneSendsNamesAndNormalizes(): void
    {
        $handler = new DockerHostServiceFakeHandler();
        $handler->reply(200, self::envelope([
            'ok' => true,
            'removed' => ['a_default'],
            'skipped' => [],
            'error' => null,
        ]));

        $result = $this->agent($handler)->prune(['a_default', 'b_default']);

        self::assertSame(
            ['ok' => true, 'removed' => ['a_default'], 'skipped' => [], 'error' => null],
            $result
        );
        self::assertSame(['POST /system/docker-host/prune'], $handler->calls());
        $body = json_decode((string) $handler->bodies[0], true);
        self::assertSame(['names' => ['a_default', 'b_default']], $body);
    }

    public function testAgentExpandSendsRestartConfirmation(): void
    {
        $handler = new DockerHostServiceFakeHandler();
        $handler->reply(200, self::envelope([
            'ok' => true,
            'queued' => true,
            'operation_id' => 'op123',
            'message' => 'Restart Docker dijadwalkan',
            'error' => null,
        ]));

        $result = $this->agent($handler)->expand();

        self::assertSame(
            [
                'ok' => true,
                'queued' => true,
                'operation_id' => 'op123',
                'message' => 'Restart Docker dijadwalkan',
                'error' => null,
            ],
            $result
        );
        self::assertSame(['POST /system/docker-host/pool'], $handler->calls());
        self::assertSame(['confirm' => 'RESTART'], json_decode((string) $handler->bodies[0], true));
    }

    public function testAgentEnvelopeWithoutOkFailsSafe(): void
    {
        $handler = new DockerHostServiceFakeHandler();
        $handler->reply(200, self::envelope(['removed' => ['a_default']]));

        $result = $this->agent($handler)->prune(['a_default']);

        self::assertFalse($result['ok'], 'hasil tanpa `ok` eksplisit tidak boleh dianggap sukses');
        self::assertSame(['a_default'], $result['removed']);
    }

    // ------------------------------------------------------------------
    // Teks bebas dari agent disanitasi di control plane
    // ------------------------------------------------------------------

    public function testAgentReportSanitizesWarningsAndNestedStatusText(): void
    {
        $handler = new DockerHostServiceFakeHandler();
        $handler->reply(200, self::envelope([
            'report' => [
                'networks' => 1,
                'warnings' => [
                    'koneksi ke ' . self::BASE_URL . ' gagal dengan token ' . self::TOKEN,
                ],
            ],
            'status' => [
                'state' => 'failed',
                'step' => 'restore',
                'message' => 'helper di ' . self::BASE_URL . ' kehabisan waktu',
                'error' => 'curl ' . self::BASE_URL . ' token ' . self::TOKEN,
            ],
        ]));

        $data = $this->agent($handler)->report();
        $joined = (string) json_encode($data);

        self::assertStringNotContainsString(self::TOKEN, $joined, 'token agent tidak boleh tampil');
        self::assertStringNotContainsString('10.9.9.9', $joined, 'alamat agent tidak boleh tampil');
        self::assertSame('failed', $data['status']['state'] ?? null, 'bentuk status utuh');
        self::assertSame('restore', $data['status']['step'] ?? null);
    }

    public function testAgentStatusSanitizesMessageAndError(): void
    {
        $handler = new DockerHostServiceFakeHandler();
        $handler->reply(200, self::envelope([
            'state' => 'failed',
            'message' => 'status dari ' . self::BASE_URL . ' dengan token ' . self::TOKEN,
            'error' => 'systemctl gagal menghubungi ' . self::BASE_URL,
        ]));

        $status = $this->agent($handler)->status();
        $joined = (string) json_encode($status);

        self::assertSame('failed', $status['state'] ?? null);
        self::assertStringNotContainsString(self::TOKEN, $joined);
        self::assertStringNotContainsString('10.9.9.9', $joined);
    }

    public function testAgentExpandSanitizesMessageText(): void
    {
        $handler = new DockerHostServiceFakeHandler();
        $handler->reply(200, self::envelope([
            'ok' => true,
            'queued' => true,
            'operation_id' => 'op123',
            'message' => 'restart dijadwalkan lewat ' . self::BASE_URL . ' token ' . self::TOKEN,
            'error' => null,
        ]));

        $result = $this->agent($handler)->expand();
        $joined = (string) json_encode($result);

        self::assertTrue($result['ok']);
        self::assertStringNotContainsString(self::TOKEN, $joined);
        self::assertStringNotContainsString('10.9.9.9', $joined);
    }

    // ------------------------------------------------------------------
    // Helper
    // ------------------------------------------------------------------

    private function local(DockerClient $docker, ProcessRunner $process): DockerHostService
    {
        $runner = new DockerHostRunner($process, $docker, $this->tmp);

        return new DockerHostService(['id' => 'local', 'kind' => 'local'], $runner, null);
    }

    private function agent(DockerHostServiceFakeHandler $handler): DockerHostService
    {
        $server = [
            'id' => 'srv-agent',
            'kind' => 'agent',
            'base_url' => self::BASE_URL,
            'token' => self::TOKEN,
            'tls_cert_pem' => self::pem(),
        ];
        $client = new AgentClient($server, $handler, 5, new TlsPinMaterializer($this->tlsDir));

        return new DockerHostService($server, null, $client);
    }

    /** @param array<string,mixed> $data */
    private static function envelope(array $data): string
    {
        return (string) json_encode(['code' => 0, 'data' => $data]);
    }

    /** @return array<string,mixed> */
    private static function network(string $id, string $name, int $containers): array
    {
        return [
            'Id' => $id,
            'Name' => $name,
            'Containers' => $containers === 0 ? [] : array_fill(0, $containers, ['Name' => 'c' . $containers]),
            'Labels' => ['com.docker.compose.network' => $name],
            'IPAM' => ['Config' => [['Subnet' => '10.64.1.0/24']]],
        ];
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

/** `ProcessRunner` palsu: merekam argv, tidak pernah menjalankan docker/systemd. */
final class DockerHostServiceFakeProcess extends ProcessRunner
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
final class DockerHostServiceFakeDocker extends DockerClient
{
    /** @var array<int,array<string,mixed>> */
    public array $networks = [];

    /** @var list<string> */
    public array $removed = [];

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

    public function removeNetwork(string $id): void
    {
        $this->removed[] = $id;
    }
}

/** Handler Guzzle tiruan: mengantrikan respons/galat dan merekam path + body. */
final class DockerHostServiceFakeHandler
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
            throw new RuntimeException('DockerHostServiceFakeHandler: tidak ada respons tersisa');
        }

        $next = array_shift($this->queue);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return Create::promiseFor($next);
    }
}
