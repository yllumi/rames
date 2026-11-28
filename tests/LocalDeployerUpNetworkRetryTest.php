<?php
declare(strict_types=1);

namespace Tests;

use app\library\Deploy\EnvManager;
use app\library\Deploy\LocalDeployer;
use app\library\Deploy\NetworkManager;
use app\library\Docker\DockerClient;
use app\library\Docker\DockerComposeRunner;
use app\library\Nginx\NginxConfigGenerator;
use app\library\Support\ProcessRunner;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * Jejak urutan operasi lintas fake (compose + Engine).
 */
final class UpRetryTrace
{
    /** @var array<int,string> */
    public array $ops = [];
}

/**
 * Fake DockerClient — Engine API minimal untuk `detachForeignContainers()`.
 */
class UpRetryFakeDockerClient extends DockerClient
{
    /** @var array<int,array> */
    public array $networks = [];
    /** @var array<int,array> */
    public array $containers = [];
    /** @var array<string,array> network Id => detail inspectNetwork */
    public array $networkDetails = [];
    /** @var array<string,array<string,string>> container Id => Labels */
    public array $containerLabels = [];
    /** @var array<int,array{network:string,container:string}> */
    public array $disconnected = [];

    public function __construct(public UpRetryTrace $trace)
    {
        // sengaja tidak memanggil parent (tanpa Guzzle/socket)
    }

    public function listNetworksForProject(string $project): array
    {
        return $this->networks;
    }

    public function listContainersForProject(string $project): array
    {
        return $this->containers;
    }

    public function inspectNetwork(string $id): array
    {
        return $this->networkDetails[$id] ?? ['Id' => $id, 'Name' => '', 'Containers' => []];
    }

    public function inspectContainer(string $id): array
    {
        return ['Config' => ['Labels' => $this->containerLabels[$id] ?? []]];
    }

    public function disconnectContainerFromNetwork(string $networkId, string $containerId, bool $force = false): void
    {
        $this->trace->ops[] = 'disconnect:' . $containerId;
        $this->disconnected[] = ['network' => $networkId, 'container' => $containerId];
        foreach ($this->networkDetails as $nid => $detail) {
            unset($this->networkDetails[$nid]['Containers'][$containerId]);
        }
    }
}

/**
 * Fake DockerComposeRunner — gagal pada percobaan pertama dengan pesan yang
 * bisa diatur, lalu berhasil (atau tetap gagal) sesuai `$failuresRemaining`.
 */
class UpRetryFakeComposeRunner extends DockerComposeRunner
{
    /** @var array<int,bool> argumen `$build` tiap pemanggilan up() */
    public array $ups = [];

    public int $failuresRemaining = 0;

    public string $failureMessage = '';

    public function __construct(public UpRetryTrace $trace)
    {
        parent::__construct(new ProcessRunner(), 'docker', 10);
    }

    public function up(
        string $project,
        string $dir,
        array $files,
        bool $build = true,
        ?string $envFile = null,
        ?callable $onOutput = null
    ): void {
        $this->ups[] = $build;
        $this->trace->ops[] = 'up:' . ($build ? 'build' : 'no-build');
        if ($this->failuresRemaining > 0) {
            $this->failuresRemaining--;

            throw new RuntimeException($this->failureMessage);
        }
    }
}

/**
 * Fake NginxConfigGenerator — no-op (hindari pemanggilan config() pada test).
 */
class UpRetryFakeNginxGenerator extends NginxConfigGenerator
{
    public function __construct()
    {
        parent::__construct('/tmp/rames-nginx', '/tmp/rames-nginx');
    }

    public function ensureWritable(): void
    {
    }
}

/**
 * Deployer dengan fake compose + fake Engine.
 */
class UpRetryTestDeployer extends LocalDeployer
{
    public function __construct(DockerComposeRunner $compose, UpRetryFakeDockerClient $docker)
    {
        parent::__construct(
            $compose,
            $docker,
            new UpRetryFakeNginxGenerator(),
            '/tmp/rames-apps',
            new EnvManager(sys_get_temp_dir() . '/rames-test-env'),
            new NetworkManager()
        );
    }
}

/**
 * `LocalDeployer::upCompose()` — network project yang masih dipakai container
 * di luar project (mis. helper `rames-adminer` hasil attach on-demand
 * `/database`) membuat `docker compose up` gagal saat menciptakan ulang
 * network ("has active endpoints"). Deploy tidak boleh gagal: attachment
 * container asing dilepas lalu `up` diulang SEKALI tanpa build.
 */
class LocalDeployerUpNetworkRetryTest extends TestCase
{
    private UpRetryTrace $trace;

    private UpRetryFakeDockerClient $docker;

    private UpRetryFakeComposeRunner $compose;

    private UpRetryTestDeployer $deployer;

    private string $dir;

    /** @var array<int,array{stage:string,message:string}> */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->trace = new UpRetryTrace();
        $this->docker = new UpRetryFakeDockerClient($this->trace);
        $this->compose = new UpRetryFakeComposeRunner($this->trace);
        $this->deployer = new UpRetryTestDeployer($this->compose, $this->docker);
        $this->logs = [];

        $this->dir = sys_get_temp_dir() . '/rames-up-retry-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $entry) {
            @unlink((string) $entry);
        }
        @rmdir($this->dir);
    }

    private function logger(): callable
    {
        return function (string $stage, string $message): void {
            $this->logs[] = ['stage' => $stage, 'message' => $message];
        };
    }

    /** @return array<int,string> */
    private function logMessages(): array
    {
        return array_map(static fn (array $log): string => $log['message'], $this->logs);
    }

    private function invokeUp(bool $build): void
    {
        $method = new ReflectionMethod(LocalDeployer::class, 'upCompose');
        $method->invoke(
            $this->deployer,
            'myapp',
            ['name' => 'myapp', 'env' => []],
            $this->dir,
            [],
            $build,
            $this->logger()
        );
    }

    /** Siapkan network project dengan helper Adminer menempel. */
    private function attachAdminer(): void
    {
        $this->docker->networks = [['Id' => 'n1', 'Name' => 'myapp_default']];
        $this->docker->containers = [];
        $this->docker->networkDetails['n1'] = [
            'Id' => 'n1',
            'Name' => 'myapp_default',
            'Containers' => ['helper1' => ['Name' => '/rames-adminer']],
        ];
        $this->docker->containerLabels['helper1'] = ['rames.role' => 'adminer-helper'];
    }

    public function testNetworkInUseErrorDetachesForeignContainerAndRetriesWithoutBuild(): void
    {
        $this->attachAdminer();
        $this->compose->failuresRemaining = 1;
        $this->compose->failureMessage = 'docker compose up gagal: Error response from daemon: error while removing '
            . 'network: network myapp_default has active endpoints (name:"rames-adminer")';

        $this->invokeUp(true);

        $this->assertSame([true, false], $this->compose->ups, 'percobaan kedua TANPA build (image sudah siap)');
        $this->assertSame([['network' => 'n1', 'container' => 'helper1']], $this->docker->disconnected);

        $disconnectAt = array_search('disconnect:helper1', $this->trace->ops, true);
        $retryAt = array_search('up:no-build', $this->trace->ops, true);
        $this->assertIsInt($disconnectAt);
        $this->assertIsInt($retryAt);
        $this->assertTrue($disconnectAt < $retryAt, 'attachment harus dilepas sebelum up diulang');

        $messages = implode("\n", $this->logMessages());
        $this->assertStringContainsString('PERINGATAN', $messages);
        $this->assertStringContainsString('myapp_default', $messages);
    }

    public function testUnrelatedComposeErrorTidakMelepasApaPunDanTidakMengulang(): void
    {
        $this->attachAdminer();
        $this->compose->failuresRemaining = 1;
        $this->compose->failureMessage = 'docker compose up gagal: pull access denied for private/image';

        try {
            $this->invokeUp(true);
            $this->fail('error compose non-network harus dilempar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('pull access denied', $e->getMessage());
            $this->assertStringNotContainsString('/networks', $e->getMessage());
        }

        $this->assertSame([true], $this->compose->ups);
        $this->assertSame([], $this->docker->disconnected);
    }

    public function testRetryYangTetapGagalMemberiPetunjukHalamanNetworks(): void
    {
        $this->attachAdminer();
        $this->compose->failuresRemaining = 2;
        $this->compose->failureMessage = 'docker compose up gagal: network myapp_default has active endpoints';

        try {
            $this->invokeUp(false);
            $this->fail('kegagalan ulang harus dilempar ke pemanggil');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('has active endpoints', $e->getMessage());
            $this->assertStringContainsString('/networks', $e->getMessage());
        }

        $this->assertSame([false, false], $this->compose->ups);
        $this->assertSame([['network' => 'n1', 'container' => 'helper1']], $this->docker->disconnected);
    }

    public function testTanpaContainerAsingUpSekaliSaja(): void
    {
        $this->docker->networks = [['Id' => 'n1', 'Name' => 'myapp_default']];
        $this->docker->containers = [];
        $this->docker->networkDetails['n1'] = ['Id' => 'n1', 'Name' => 'myapp_default', 'Containers' => []];

        $this->invokeUp(true);

        $this->assertSame([true], $this->compose->ups);
        $this->assertSame([], $this->docker->disconnected);
        $this->assertSame([], $this->logs);
    }
}
