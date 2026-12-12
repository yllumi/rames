<?php
declare(strict_types=1);

namespace Tests;

use app\library\Relocate\MigrationBusyException;
use app\library\Relocate\MigrationLauncher;
use app\library\Relocate\MigrationLog;
use app\library\Relocate\MigrationRepo;
use app\library\Relocate\MigrationService;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Launcher migrasi app antar-server agent: daftar target, preflight sinkron,
 * spawn worker detached, dan rekaman status untuk UI. Seluruh state di `/tmp`
 * (tanpa Docker/HTTP/CLI nyata).
 */
class MigrationLauncherTest extends TestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718';

    private string $tmp;
    private AppStore $apps;
    private ServerStore $servers;
    private MigrationLog $log;
    private MigrationRepo $repo;

    protected function setUp(): void
    {
        SqliteDatabase::reset();
        $this->tmp = sys_get_temp_dir() . '/rames_migration_launcher_' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);

        $db = $this->tmp . '/rames.sqlite';
        $this->apps = new AppStore($db);
        $this->servers = new ServerStore($db);
        $this->log = new MigrationLog($this->tmp . '/migrations');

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
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        self::removeTree($this->tmp);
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

    public function testTargetsExcludeCurrentLocalDisabledAndReportCapability(): void
    {
        $this->servers_();
        $this->servers->create(['id' => 'srv-disabled', 'name' => 'disabled', 'kind' => 'agent', 'enabled' => false, 'base_url' => 'https://d.test:8443', 'token' => 'agt_x']);
        $this->servers->create(['id' => 'srv-old', 'name' => 'old', 'kind' => 'agent', 'enabled' => true, 'base_url' => 'https://o.test:8443', 'token' => 'agt_x', 'capabilities' => ['deploy']]);
        $app = $this->app('srv-a');

        $targets = $this->launcher()->targets($app);
        $ids = array_column($targets, 'id');

        $this->assertContains('srv-b', $ids);
        $this->assertNotContains('srv-a', $ids, 'server sumber tidak ditawarkan');
        $this->assertNotContains('local', $ids);
        $this->assertNotContains('srv-disabled', $ids);

        $byId = [];
        foreach ($targets as $target) {
            $byId[$target['id']] = $target;
        }
        $this->assertTrue($byId['srv-b']['capable']);
        $this->assertSame('203.0.113.10', $byId['srv-b']['address']);
        $this->assertFalse($byId['srv-old']['capable']);
        $this->assertStringContainsString('migration_pull', $byId['srv-old']['error']);
    }

    public function testStatusDerivesLastStepAndSanitizesBothServers(): void
    {
        $this->servers_();
        $this->app('srv-a');
        $id = '0123456789abcdef';
        $this->log->create([
            'migration_id' => $id,
            'status' => 'error',
            'app_id' => self::APP_ID,
            'from' => 'srv-a',
            'to' => 'srv-b',
            'error' => 'gagal menghubungi https://srv-a.test:8443 dan https://srv-b.test:8443',
            'steps' => [[
                'at' => '2026-01-01T00:00:00+00:00',
                'stage' => 'push',
                'message' => 'kontak https://srv-a.test:8443 gagal',
            ]],
            'warnings' => ['token agt_uji_migration_123 terlihat'],
            'created_at' => '2026-01-01T00:00:00+00:00',
        ]);

        $status = $this->launcher()->status(self::APP_ID);

        $this->assertNotNull($status);
        $this->assertSame($id, $status['migration_id']);
        $this->assertSame('push', $status['stage']);
        $this->assertStringNotContainsString('srv-a.test', $status['message']);
        $this->assertStringNotContainsString('srv-b.test', $status['error']);
        $this->assertStringNotContainsString('agt_uji_migration_123', $status['warnings'][0]);
        $this->assertSame('srv-b', $status['to_name']);
        $this->assertSame('203.0.113.10', $status['to_address']);
    }

    public function testStartRejectsLegacyLocalSource(): void
    {
        $this->servers_();
        $app = $this->app(ServerStore::LOCAL_ID);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('agentify');
        $this->launcher()->start($app, 'srv-b');
    }

    public function testStartRejectsWhenAnotherMigrationIsQueued(): void
    {
        $this->servers_();
        $app = $this->app('srv-a');
        $this->log->create([
            'migration_id' => 'fedcba9876543210',
            'status' => 'queued',
            'app_id' => self::APP_ID,
            'from' => 'srv-a',
            'to' => 'srv-b',
            'created_at' => date('c'),
        ]);

        $this->expectException(MigrationBusyException::class);
        $this->launcher()->start($app, 'srv-b');
    }

    public function testPreflightFailureDoesNotWriteRecordOrSpawn(): void
    {
        $this->servers_();
        $app = $this->app('srv-a');
        $spawned = [];
        $launcher = $this->launcher(static function (array $argv, ?int &$pid = null) use (&$spawned): bool {
            $spawned[] = $argv;

            return true;
        });

        try {
            $launcher->start($app, 'srv-unknown');
            $this->fail('target tidak dikenal harus ditolak preflight');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('tidak dikenal', $e->getMessage());
        }

        $this->assertSame([], $spawned);
        $this->assertSame([], $this->log->latestForApp(self::APP_ID));
    }

    public function testStartSpawnsWorkerWithExpectedArgvAndQueuesRecord(): void
    {
        $this->servers_();
        $app = $this->app('srv-a');
        $spawned = [];
        $launcher = $this->launcher(static function (array $argv, ?int &$pid = null) use (&$spawned): bool {
            $spawned[] = $argv;
            $pid = 4242;

            return true;
        });

        $record = $launcher->start($app, 'srv-b', true);

        $this->assertCount(1, $spawned);
        $argv = $spawned[0];
        $this->assertSame(PHP_BINARY, $argv[0]);
        $this->assertStringEndsWith('cli/relocate.php', $argv[1]);
        $this->assertSame('migrate', $argv[2]);
        $this->assertContains('--app=' . self::APP_ID, $argv);
        $this->assertContains('--to=srv-b', $argv);
        $this->assertNotContains('--no-data', $argv);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', (string) $record['migration_id']);
        $this->assertSame('queued', $record['status']);

        $status = $launcher->status(self::APP_ID);
        $this->assertNotNull($status);
        $this->assertSame('queued', $status['status']);
        $this->assertSame('queued', $status['stage']);
    }

    public function testStartWithoutDataAddsNoDataFlag(): void
    {
        $this->servers_();
        $app = $this->app('srv-a');
        $spawned = [];
        $launcher = $this->launcher(static function (array $argv, ?int &$pid = null) use (&$spawned): bool {
            $spawned[] = $argv;

            return true;
        });

        $launcher->start($app, 'srv-b', false);

        $this->assertContains('--no-data', $spawned[0]);
        $this->assertSame(false, $launcher->status(self::APP_ID)['include_data']);
    }

    public function testSpawnFailureMarksRecordError(): void
    {
        $this->servers_();
        $app = $this->app('srv-a');
        $launcher = $this->launcher(static fn (array $argv, ?int &$pid = null): bool => false);

        try {
            $launcher->start($app, 'srv-b');
            $this->fail('spawn gagal harus melempar RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Worker migrasi gagal', $e->getMessage());
        }

        $status = $launcher->status(self::APP_ID);
        $this->assertNotNull($status);
        $this->assertSame('error', $status['status']);
        $this->assertStringContainsString('spawn', (string) $status['error']);
    }

    private function launcher(?callable $spawn = null): MigrationLauncher
    {
        $service = new MigrationService($this->apps, $this->servers, $this->log, $this->repo);

        return new MigrationLauncher($this->apps, $this->servers, $this->log, $service, $spawn);
    }

    private function servers_(): void
    {
        $this->servers->create([
            'id' => 'local',
            'name' => 'Dashboard',
            'kind' => 'local',
            'enabled' => true,
        ]);
        foreach ([
            'srv-a' => 'https://srv-a.test:8443',
            'srv-b' => 'https://srv-b.test:8443',
        ] as $id => $baseUrl) {
            $this->servers->create([
                'id' => $id,
                'name' => $id,
                'kind' => 'agent',
                'enabled' => true,
                'base_url' => $baseUrl,
                'token' => 'agt_uji_migration_123',
                'capabilities' => ['deploy', 'migration_push', 'migration_pull'],
                'agent_version' => '0.1.0',
                'min_control_plane_version' => '0.1.0',
                'address' => $id === 'srv-b' ? '203.0.113.10' : '203.0.113.11',
            ]);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function app(string $serverId): array
    {
        return $this->apps->create([
            'id' => self::APP_ID,
            'name' => 'demo',
            'server_id' => $serverId,
            'source' => 'compose',
            'compose_files' => ['docker-compose.yml'],
            'status' => 'running',
            'stage' => null,
            'containers' => [],
            'deploy_history' => [],
        ]);
    }
}
