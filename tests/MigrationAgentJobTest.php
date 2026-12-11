<?php
declare(strict_types=1);

namespace Tests;

use app\controller\AgentJobController;
use app\library\Agent\AgentAppProjection;
use app\library\Agent\AgentArtifactMaterializer;
use app\library\Agent\AgentJobStore;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Template\TemplateCatalog;
use PHPUnit\Framework\TestCase;
use support\Request;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Validasi payload op migrasi fase 4a di `AgentJobController`: op app-scoped,
 * `migration_id` 16 hex, `include_files` boolean, tanpa materialisasi artefak
 * (direktori/compose app di server ini tidak boleh tersentuh).
 */
class MigrationAgentJobTest extends TestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718';
    private const MIGRATION_ID = '0123456789abcdef';

    private string $tmp;
    private AgentJobStore $jobs;
    private AgentArtifactMaterializer $materializer;
    private AgentJobController $controller;

    /** @var array<int,array<int,string>> */
    private array $spawned = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames_migration_job_' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        $this->jobs = new AgentJobStore($this->tmp . '/jobs');
        $this->materializer = new AgentArtifactMaterializer(
            $this->tmp . '/apps',
            $this->tmp . '/database',
            $this->tmp . '/database/keys',
            new TemplateCatalog($this->tmp . '/templates')
        );
        $this->spawned = [];

        $launcher = new DeployWorkerLauncher(
            function (array $argv, ?int &$pid = null, array $env = []): bool {
                $this->spawned[] = $argv;
                $pid = 4242;

                return true;
            },
            $this->tmp . '/cli/deploy.php',
            $this->tmp . '/logs/deploy'
        );

        $this->controller = new AgentJobController(
            $this->jobs,
            $launcher,
            new AgentAppProjection($this->tmp . '/rames.sqlite'),
            $this->materializer
        );
    }

    protected function tearDown(): void
    {
        self::removeTree($this->tmp);
    }

    public function testPushJobIsAcceptedWithoutMaterializingArtifacts(): void
    {
        [$status, $body] = $this->create([
            'op' => 'migration_push',
            'app' => $this->appPayload(),
            'migration_id' => self::MIGRATION_ID,
            'include_files' => false,
        ]);

        $this->assertSame(200, $status);
        $this->assertSame(0, $body['code']);
        $this->assertSame('migration_push', $body['op']);

        $record = $this->jobs->find((string) $body['job_id']);
        $this->assertNotNull($record);
        $this->assertSame('migration_push', $record['op']);
        $this->assertSame(self::MIGRATION_ID, $record['payload']['migration_id']);
        $this->assertFalse($record['payload']['include_files']);

        $this->assertSame([PHP_BINARY, $this->tmp . '/cli/deploy.php', self::APP_ID, 'migration_push'], $this->spawned[0]);
        $this->assertDirectoryDoesNotExist($this->tmp . '/apps/demo', 'migration tidak boleh membuat direktori/artefak app');
    }

    public function testPullJobIsAccepted(): void
    {
        [$status, $body] = $this->create([
            'op' => 'migration_pull',
            'app' => $this->appPayload(),
            'migration_id' => self::MIGRATION_ID,
            'include_files' => true,
        ]);

        $this->assertSame(200, $status);
        $record = $this->jobs->find((string) $body['job_id']);
        $this->assertSame('migration_pull', $record['op']);
        $this->assertTrue($record['payload']['include_files']);
    }

    public function testInvalidMigrationIdIsRejectedWithoutJobOrSpawn(): void
    {
        [$status, $body] = $this->create([
            'op' => 'migration_push',
            'app' => $this->appPayload(),
            'migration_id' => 'XYZ',
        ]);

        $this->assertSame(400, $status);
        $this->assertSame('invalid_request', $body['reason']);
        $this->assertSame([], $this->spawned);
        $this->assertSame([], $this->jobs->all());
    }

    public function testMissingMigrationIdIsRejected(): void
    {
        [$status, $body] = $this->create([
            'op' => 'migration_pull',
            'app' => $this->appPayload(),
        ]);

        $this->assertSame(400, $status);
        $this->assertSame('invalid_request', $body['reason']);
    }

    public function testIncludeFilesMustBeBoolean(): void
    {
        [$status, $body] = $this->create([
            'op' => 'migration_push',
            'app' => $this->appPayload(),
            'migration_id' => self::MIGRATION_ID,
            'include_files' => 'yes',
        ]);

        $this->assertSame(400, $status);
        $this->assertSame('invalid_request', $body['reason']);
    }

    public function testIncludeVolumesDefaultsToTrueAndIsRecorded(): void
    {
        [$status, $body] = $this->create([
            'op' => 'migration_push',
            'app' => $this->appPayload(),
            'migration_id' => self::MIGRATION_ID,
            'include_files' => true,
        ]);

        $this->assertSame(200, $status);
        $record = $this->jobs->find((string) $body['job_id']);
        $this->assertNotNull($record);
        $this->assertTrue($record['payload']['include_volumes'], 'payload lama tanpa include_volumes = volumes ikut');
    }

    public function testIncludeVolumesFalseIsRecordedForFilesOnlyMigration(): void
    {
        [$status, $body] = $this->create([
            'op' => 'migration_push',
            'app' => $this->appPayload(),
            'migration_id' => self::MIGRATION_ID,
            'include_files' => true,
            'include_volumes' => false,
        ]);

        $this->assertSame(200, $status);
        $record = $this->jobs->find((string) $body['job_id']);
        $this->assertNotNull($record);
        $this->assertFalse($record['payload']['include_volumes']);
        $this->assertTrue($record['payload']['include_files']);
    }

    public function testIncludeVolumesMustBeBoolean(): void
    {
        [$status, $body] = $this->create([
            'op' => 'migration_pull',
            'app' => $this->appPayload(),
            'migration_id' => self::MIGRATION_ID,
            'include_volumes' => 'no',
        ]);

        $this->assertSame(400, $status);
        $this->assertSame('invalid_request', $body['reason']);
        $this->assertSame([], $this->spawned);
        $this->assertSame([], $this->jobs->all());
    }

    public function testIncludeAppDirDefaultsToFalseAndIsRecorded(): void
    {
        [$status, $body] = $this->create([
            'op' => 'migration_push',
            'app' => $this->appPayload(),
            'migration_id' => self::MIGRATION_ID,
            'include_files' => true,
        ]);

        $this->assertSame(200, $status);
        $record = $this->jobs->find((string) $body['job_id']);
        $this->assertNotNull($record);
        $this->assertFalse($record['payload']['include_app_dir'], 'payload lama tanpa include_app_dir = bind saja');
    }

    public function testIncludeAppDirTrueIsRecordedForLocalize(): void
    {
        [$status, $body] = $this->create([
            'op' => 'migration_pull',
            'app' => $this->appPayload(),
            'migration_id' => self::MIGRATION_ID,
            'include_files' => true,
            'include_volumes' => false,
            'include_app_dir' => true,
        ]);

        $this->assertSame(200, $status);
        $record = $this->jobs->find((string) $body['job_id']);
        $this->assertNotNull($record);
        $this->assertTrue($record['payload']['include_app_dir']);
        $this->assertFalse($record['payload']['include_volumes']);
    }

    public function testIncludeAppDirMustBeBoolean(): void
    {
        [$status, $body] = $this->create([
            'op' => 'migration_push',
            'app' => $this->appPayload(),
            'migration_id' => self::MIGRATION_ID,
            'include_app_dir' => 'yes',
        ]);

        $this->assertSame(400, $status);
        $this->assertSame('invalid_request', $body['reason']);
        $this->assertSame([], $this->spawned);
        $this->assertSame([], $this->jobs->all());
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{0:int,1:array<string,mixed>}
     */
    private function create(array $payload): array
    {
        $response = $this->controller->create($this->request(json_encode($payload)));
        $raw = $response->rawBody();
        $decoded = $raw === '' ? [] : json_decode($raw, true);

        return [$response->getStatusCode(), is_array($decoded) ? $decoded : []];
    }

    private function request(string $body): Request
    {
        $lines = [
            'POST /jobs HTTP/1.1',
            'Host: agent.example.test',
            'Content-Type: application/json',
            'Content-Length: ' . strlen($body),
        ];

        return new Request(implode("\r\n", $lines) . "\r\n\r\n" . $body);
    }

    /**
     * @return array<string,mixed>
     */
    private function appPayload(): array
    {
        return [
            'id' => self::APP_ID,
            'name' => 'demo',
            'server_id' => 'srv-b',
            'source' => 'compose',
            'compose_files' => ['docker-compose.yml'],
            'env' => ['APP_ENV' => 'prod'],
            'status' => 'unknown',
        ];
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
