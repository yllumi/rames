<?php
declare(strict_types=1);

namespace Tests;

use app\controller\app\MigrationController;
use app\library\Relocate\MigrationLauncher;
use app\library\Relocate\MigrationLog;
use app\library\Relocate\MigrationRepo;
use app\library\Relocate\MigrationService;
use app\library\Relocate\MigrationBusyException;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use PHPUnit\Framework\TestCase;
use support\Request;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

final class MigrationControllerHarness extends MigrationController
{
    /** @var array<string,mixed> */
    public array $app = [];
    public string $foundAbility = '';
    public ?MigrationLauncher $launcher = null;

    protected function findApp(string $id, string $ability): array
    {
        $this->foundAbility = $ability;

        return $this->app;
    }

    protected function migrationLauncher(): MigrationLauncher
    {
        return $this->launcher ?? new MigrationLauncher();
    }

    /**
     * @param array<string,mixed> $app
     */
    protected function appErrorText(array $app, \Throwable|string $error): string
    {
        return $error instanceof \Throwable ? $error->getMessage() : $error;
    }

    protected function serverForApp(array $app): array
    {
        return ['id' => (string) ($app['server_id'] ?? ''), 'name' => 'agent'];
    }
}

class MigrationControllerTest extends TestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718';

    private string $tmp;
    private string $db;
    private AppStore $apps;
    private ServerStore $servers;
    private MigrationLog $log;
    private MigrationRepo $repo;

    protected function setUp(): void
    {
        SqliteDatabase::reset();
        $this->tmp = sys_get_temp_dir() . '/rames_migration_controller_' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        $this->db = $this->tmp . '/rames.sqlite';
        $this->apps = new AppStore($this->db);
        $this->servers = new ServerStore($this->db);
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
        $this->removeTree($this->tmp);
    }

    public function testStartUsesMigrateAbilityAndQueuesWorker(): void
    {
        $app = $this->app('srv-a');
        $controller = $this->controller($app, static fn (array $argv, ?int &$pid = null): bool => true);

        $response = $controller->start($this->post('/apps/' . self::APP_ID . '/migrate', [
            'target_server_id' => 'srv-b',
        ]), self::APP_ID);

        self::assertSame('migrate', $controller->foundAbility, 'ability migrasi = owner/admin');
        $body = json_decode($response->rawBody(), true);
        self::assertSame(0, $body['code'] ?? null);
        self::assertSame('queued', $body['status'] ?? null);
    }

    public function testStartMapsPreflightFailureTo422(): void
    {
        $app = $this->app('srv-a');
        $controller = $this->controller($app, static fn (array $argv, ?int &$pid = null): bool => true);

        $response = $controller->start($this->post('/apps/' . self::APP_ID . '/migrate', [
            'target_server_id' => 'srv-missing',
        ]), self::APP_ID);

        self::assertSame(422, $response->getStatusCode());
        $body = json_decode($response->rawBody(), true);
        self::assertSame(1, $body['code'] ?? null);
        self::assertStringContainsString('tidak dikenal', (string) ($body['error'] ?? ''));
    }

    public function testStartMapsBusyMigrationTo409(): void
    {
        $app = $this->app('srv-a');
        $this->log->create([
            'migration_id' => 'fedcba9876543210',
            'status' => 'running',
            'app_id' => self::APP_ID,
            'from' => 'srv-a',
            'to' => 'srv-b',
            'created_at' => date('c'),
        ]);
        $controller = $this->controller($app, static fn (array $argv, ?int &$pid = null): bool => true);

        $response = $controller->start($this->post('/apps/' . self::APP_ID . '/migrate', [
            'target_server_id' => 'srv-b',
        ]), self::APP_ID);

        self::assertSame(409, $response->getStatusCode());
        self::assertTrue((bool) (json_decode($response->rawBody(), true)['busy'] ?? false));
    }

    public function testStatusReturnsLatestRecordForViewers(): void
    {
        $app = $this->app('srv-a');
        $this->log->create([
            'migration_id' => '0123456789abcdef',
            'status' => 'done',
            'app_id' => self::APP_ID,
            'from' => 'srv-a',
            'to' => 'srv-b',
            'created_at' => date('c'),
        ]);
        $controller = $this->controller($app, static fn (array $argv, ?int &$pid = null): bool => true);

        $response = $controller->status($this->get('/api/apps/' . self::APP_ID . '/migration/status'), self::APP_ID);
        $json = json_decode($response->rawBody(), true);

        self::assertSame('view', $controller->foundAbility);
        self::assertSame('0123456789abcdef', $json['migration']['migration_id'] ?? null);
        self::assertSame('srv-b', $json['migration']['to'] ?? null);
    }

    /**
     * @param array<string,mixed> $app
     */
    private function controller(array $app, callable $spawn): MigrationControllerHarness
    {
        $service = new MigrationService($this->apps, $this->servers, $this->log, $this->repo);
        $controller = new MigrationControllerHarness();
        $controller->app = $app;
        $controller->launcher = new MigrationLauncher($this->apps, $this->servers, $this->log, $service, $spawn);

        return $controller;
    }

    /**
     * @return array<string,mixed>
     */
    private function app(string $serverId): array
    {
        foreach (['srv-a', 'srv-b'] as $id) {
            $this->servers->create([
                'id' => $id,
                'name' => $id,
                'kind' => 'agent',
                'enabled' => true,
                'base_url' => 'https://' . $id . '.test:8443',
                'token' => 'agt_uji_migration_123',
                'capabilities' => ['deploy', 'migration_push', 'migration_pull'],
                'agent_version' => '0.1.0',
                'min_control_plane_version' => '0.1.0',
            ]);
        }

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

    /** @param array<string,mixed> $fields */
    private function post(string $path, array $fields): Request
    {
        $body = http_build_query($fields);

        return new Request(
            "POST {$path} HTTP/1.1\r\nHost: dashboard.test\r\nAccept: application/json\r\n"
            . "Content-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($body) . "\r\n\r\n"
            . $body
        );
    }

    private function get(string $path): Request
    {
        return new Request(
            "GET {$path} HTTP/1.1\r\nHost: dashboard.test\r\nAccept: application/json\r\n\r\n"
        );
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->removeTree($path . '/' . $entry);
        }
        @rmdir($path);
    }
}
