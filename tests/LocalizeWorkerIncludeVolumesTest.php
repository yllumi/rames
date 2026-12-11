<?php
declare(strict_types=1);

namespace Tests;

use app\library\Agent\AgentJobStore;
use app\library\Storage\SqliteDatabase;
use app\library\Support\ProcessRunner;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalizeFilesProbe;
use Tests\Support\LocalizeVolumeProbe;
use Tests\Support\SqliteFixture;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * `include_volumes` pada job migrasi data (fitur `localize`).
 *
 * Worker `cli/deploy.php` dijalankan sebagai **subproses nyata** dengan kelas
 * probe (tanpa Docker/restic). Yang dikunci:
 *  - `include_volumes=false` ⇒ `MigrationVolumes` **tidak dipanggil sama sekali**
 *    (snapshot berkas saja);
 *  - `include_volumes` absen ⇒ default **true** (payload lama tetap kompatibel);
 *  - `include_files=false` tetap melewati berkas.
 *
 * Tidak menyentuh `database/`, `apps/`, atau `runtime/` nyata.
 */
class LocalizeWorkerIncludeVolumesTest extends TestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718';
    private const MIGRATION_ID = '0123456789abcdef';

    private string $work = '';

    protected function setUp(): void
    {
        SqliteDatabase::reset();

        $this->work = sys_get_temp_dir() . '/rames_localize_worker_' . bin2hex(random_bytes(4));
        mkdir($this->work . '/database', 0777, true);
        mkdir($this->work . '/apps', 0777, true);
        mkdir($this->work . '/runtime', 0777, true);
        file_put_contents($this->work . '/migration-password', 'passphrase-uji');

        SqliteFixture::apps($this->work . '/database/rames.sqlite', [[
            'id' => self::APP_ID,
            'name' => 'demo',
            'server_id' => 'local',
            'source' => 'compose',
            'compose_files' => ['docker-compose.yml'],
            'env' => [],
            'status' => 'running',
            'containers' => [],
            'deploy_history' => [],
        ]]);
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        self::removeTree($this->work);
    }

    public function testIncludeVolumesFalseDoesNotCallMigrationVolumes(): void
    {
        $result = $this->runMigration('migration_push', [
            'include_files' => true,
            'include_volumes' => false,
        ]);

        $this->assertSame(0, $result['code'], $result['stderr'] . "\n" . $result['stdout']);
        $this->assertSame(['files:push:' . self::MIGRATION_ID . ':appdir=0'], $this->probeLines());

        $record = (new AgentJobStore($this->work . '/jobs'))->find((string) $result['job_id']);
        $this->assertNotNull($record);
        $this->assertSame('done', $record['status']);
        $this->assertSame([], $record['result']['volumes']);
        $this->assertSame('ok', $record['result']['files']['status']);
    }

    public function testIncludeVolumesDefaultsToTrueWhenAbsent(): void
    {
        $result = $this->runMigration('migration_push', [
            'include_files' => true,
        ]);

        $this->assertSame(0, $result['code'], $result['stderr'] . "\n" . $result['stdout']);
        $this->assertContains('volumes:push:' . self::MIGRATION_ID, $this->probeLines());
        $this->assertContains('files:push:' . self::MIGRATION_ID . ':appdir=0', $this->probeLines());
    }

    public function testIncludeAppDirTrueIsForwardedToMigrationFiles(): void
    {
        $result = $this->runMigration('migration_push', [
            'include_files' => true,
            'include_volumes' => false,
            'include_app_dir' => true,
        ]);

        $this->assertSame(0, $result['code'], $result['stderr'] . "\n" . $result['stdout']);
        $this->assertSame(['files:push:' . self::MIGRATION_ID . ':appdir=1'], $this->probeLines());

        $record = (new AgentJobStore($this->work . '/jobs'))->find((string) $result['job_id']);
        $this->assertNotNull($record);
        $this->assertSame('ok', $record['result']['files']['status']);
        $this->assertSame([], $record['result']['volumes']);
    }

    public function testFilesOnlyPullSkipsBothWhenBothFlagsFalse(): void
    {
        $result = $this->runMigration('migration_pull', [
            'include_files' => false,
            'include_volumes' => false,
        ]);

        $this->assertSame(0, $result['code'], $result['stderr'] . "\n" . $result['stdout']);
        $this->assertSame([], $this->probeLines());

        $record = (new AgentJobStore($this->work . '/jobs'))->find((string) $result['job_id']);
        $this->assertNotNull($record);
        $this->assertSame('skipped', $record['result']['files']['status']);
        $this->assertSame([], $record['result']['volumes']);
    }

    public function testRuntimePathEnvOverrideKeepsDeployLogOutsideRepositoryRuntime(): void
    {
        $result = $this->runMigration('migration_push', [
            'include_files' => true,
            'include_volumes' => false,
        ]);

        $this->assertSame(0, $result['code'], $result['stderr'] . "\n" . $result['stdout']);

        $log = $this->work . '/runtime/logs/deploy/' . self::APP_ID . '.log';
        $this->assertFileExists($log, 'RAMES_RUNTIME_PATH wajib mengarahkan runtime_path() ke temp');
        $this->assertStringContainsString('start mode=migration_push', (string) file_get_contents($log));
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{code:int,stdout:string,stderr:string,job_id:string}
     */
    private function runMigration(string $op, array $payload): array
    {
        $job = (new AgentJobStore($this->work . '/jobs'))->create($op, self::APP_ID, array_merge([
            'app_id' => self::APP_ID,
            'migration_id' => self::MIGRATION_ID,
        ], $payload));

        $result = (new ProcessRunner())->run(
            [PHP_BINARY, dirname(__DIR__) . '/cli/deploy.php', self::APP_ID, $op],
            dirname(__DIR__),
            120,
            [
                'DATABASE_PATH' => $this->work . '/database',
                'RAMES_DB_DIR' => $this->work . '/database',
                'APPS_PATH' => $this->work . '/apps',
                'SSH_KEYS_PATH' => $this->work . '/database/keys',
                'RAMES_JOB_DIR' => $this->work . '/jobs',
                'RAMES_JOB_ID' => (string) $job['id'],
                // Runtime dipisah ke temp: worker menulis `runtime/logs/deploy`.
                'RAMES_RUNTIME_PATH' => $this->work . '/runtime',
                'RESTIC_MIGRATION_REPOSITORY' => 's3:https://s3.example.test/bucket/rames-migration',
                'RESTIC_MIGRATION_PASSWORD_FILE' => $this->work . '/migration-password',
                'MIGRATION_IMAGE' => 'restic:test',
                'RAMES_MIGRATION_VOLUMES_CLASS' => LocalizeVolumeProbe::class,
                'RAMES_MIGRATION_FILES_CLASS' => LocalizeFilesProbe::class,
                'RAMES_MIGRATION_PROBE_FILE' => $this->work . '/probe.log',
            ]
        );

        return array_merge($result, ['job_id' => (string) $job['id']]);
    }

    /** @return array<int,string> */
    private function probeLines(): array
    {
        $path = $this->work . '/probe.log';
        if (!is_file($path)) {
            return [];
        }

        return array_values(array_filter(explode("\n", (string) file_get_contents($path))));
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
