<?php
declare(strict_types=1);

namespace Tests;

use app\library\Deploy\DeploySpawner;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Storage\AppStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\StoreDbFiles;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Gate kebijakan di satu-satunya jalur spawn worker ({@see DeploySpawner}):
 * app legacy scope `local` hanya boleh stop/start/teardown; app tidak ditemukan
 * ⇒ lempar (tidak diam-diam lanjut). PID tidak boleh tercatat saat ditolak.
 */
class DeploySpawnerTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/rames-spawner-' . bin2hex(random_bytes(4));
        if (!mkdir($this->root, 0777, true) && !is_dir($this->root)) {
            throw new RuntimeException('gagal membuat direktori temp: ' . $this->root);
        }
    }

    protected function tearDown(): void
    {
        StoreDbFiles::remove($this->root . '/rames.sqlite');
        @rmdir($this->root);
    }

    public function testLegacyAppRejectsDeployWithoutLaunchOrPid(): void
    {
        $store = new AppStore($this->root . '/rames.sqlite');
        $app = $store->create([
            'name' => 'demo',
            'owner_id' => 'u1',
            'status' => 'running',
            'compose_files' => ['docker-compose.yml'],
        ]);
        $launched = [];
        $spawner = $this->spawner($store, $launched);

        try {
            $spawner->spawn((string) $app['id'], 'deploy');
            self::fail('deploy untuk app legacy lokal harus ditolak');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('server lokal (legacy)', $e->getMessage());
            self::assertStringContainsString('deploy dilarang', $e->getMessage());
            self::assertStringContainsString('stop, start, teardown', $e->getMessage());
        }

        self::assertSame([], $launched, 'launcher tidak boleh dipanggil');
        $fresh = $store->find((string) $app['id']);
        self::assertArrayNotHasKey('worker_pid', $fresh);
        self::assertArrayNotHasKey('worker_mode', $fresh);
    }

    public function testLegacyAppAllowsStopAndRecordsPid(): void
    {
        $store = new AppStore($this->root . '/rames.sqlite');
        $app = $store->create([
            'name' => 'demo',
            'owner_id' => 'u1',
            'status' => 'running',
            'compose_files' => ['docker-compose.yml'],
        ]);
        $launched = [];
        $spawner = $this->spawner($store, $launched);

        self::assertTrue($spawner->spawn((string) $app['id'], 'stop'));
        self::assertCount(1, $launched);
        self::assertSame('stop', $launched[0][3]);

        $fresh = $store->find((string) $app['id']);
        self::assertSame(4321, $fresh['worker_pid']);
        self::assertSame('stop', $fresh['worker_mode']);
    }

    public function testAgentAppAllowsDeploy(): void
    {
        $store = new AppStore($this->root . '/rames.sqlite');
        $app = $store->create([
            'name' => 'demo',
            'owner_id' => 'u1',
            'server_id' => 'agent-1',
            'status' => 'running',
            'compose_files' => ['docker-compose.yml'],
        ]);
        $launched = [];
        $spawner = $this->spawner($store, $launched);

        self::assertTrue($spawner->spawn((string) $app['id'], 'deploy'));
        self::assertCount(1, $launched);
        self::assertSame('deploy', $launched[0][3]);
        self::assertSame(4321, $store->find((string) $app['id'])['worker_pid']);
    }

    public function testMissingAppThrowsBeforeLaunch(): void
    {
        $store = new AppStore($this->root . '/rames.sqlite');
        $launched = [];
        $spawner = $this->spawner($store, $launched);

        try {
            $spawner->spawn('tidak-ada', 'stop');
            self::fail('app tidak ditemukan harus melempar');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('tidak ditemukan', $e->getMessage());
            self::assertStringContainsString('tidak-ada', $e->getMessage());
        }

        self::assertSame([], $launched);
    }

    /**
     * @param array<int,array<int,string>> $launched
     */
    private function spawner(AppStore $store, array &$launched): DeploySpawner
    {
        $launcher = new DeployWorkerLauncher(
            static function (array $argv, ?int &$pid = null, array $env = []) use (&$launched): bool {
                $launched[] = $argv;
                $pid = 4321;

                return true;
            },
            $this->root . '/cli/deploy.php',
            $this->root . '/logs'
        );

        return new DeploySpawner($launcher, $store);
    }
}
