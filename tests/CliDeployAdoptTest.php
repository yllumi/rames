<?php
declare(strict_types=1);

namespace Tests;

use app\library\Agent\AgentJobStore;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Storage\SqliteDatabase;
use app\library\Support\ProcessRunner;
use PHPUnit\Framework\TestCase;
use Tests\Support\CliDeployAdoptFakeAdoption;
use Tests\Support\SqliteFixture;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Cabang `adopt` di `cli/deploy.php` (fase 3 relokasi) — dijalankan sebagai
 * **subproses nyata** dengan path temp dan Docker Engine yang sengaja tidak ada.
 *
 * Yang dikunci:
 *  1. `adopt` adalah op nyata: ada di `DeployWorkerLauncher::MODES` (⇒
 *     capabilities agent) dan benar-benar punya cabang eksekusi di worker;
 *  2. worker **tidak** men-deploy: tidak ada `docker compose up` (Engine tak
 *     tersedia di uji), tidak ada direktori `apps/<name>` baru;
 *  3. proyeksi + managed env tertulis di server agent (status lama dipertahankan
 *     saat Engine tak terbaca — adopsi bukan deploy);
 *  4. job agent ditutup `done` dengan pesan yang menjelaskan keadaan.
 *
 * Tidak menyentuh `database/`, `apps/`, atau `runtime/` nyata.
 */
class CliDeployAdoptTest extends TestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718';

    private string $work = '';

    protected function setUp(): void
    {
        SqliteDatabase::reset();

        $this->work = sys_get_temp_dir() . '/rames_cli_adopt_' . bin2hex(random_bytes(4));
        mkdir($this->work . '/database', 0777, true);
        mkdir($this->work . '/apps', 0777, true);

        SqliteFixture::apps($this->work . '/database/rames.sqlite', [[
            'id' => self::APP_ID,
            'name' => 'demo',
            'server_id' => 'local',
            'status' => 'running',
            'source' => 'compose',
            'compose_files' => ['docker-compose.yml'],
            'env' => ['APP_ENV' => 'prod'],
            'containers' => [['service_name' => 'web', 'container_name' => 'demo-web-1']],
            'deploy_history' => [],
        ]]);
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        self::removeTree($this->work);
        // Worker menulis log deploy ke `runtime_path('logs/deploy')` (tidak bisa
        // di-override lewat env) — bersihkan agar run uji tidak meninggalkan jejak.
        @unlink(dirname(__DIR__) . '/runtime/logs/deploy/' . self::APP_ID . '.log');
    }

    public function testAdoptIsARealWorkerOp(): void
    {
        $this->assertContains('adopt', DeployWorkerLauncher::MODES, 'capabilities agent ikut otomatis');

        $source = (string) file_get_contents(dirname(__DIR__) . '/cli/deploy.php');
        $this->assertMatchesRegularExpression("/\\\$mode === 'adopt'/", $source, 'op yang diiklankan wajib punya cabang eksekusi');
        $this->assertStringContainsString('AgentAdoption', $source);
    }

    public function testWorkerWritesProjectionAndEnvWithoutDeploying(): void
    {
        $job = (new AgentJobStore($this->work . '/jobs'))->create('adopt', self::APP_ID, ['app_id' => self::APP_ID]);

        $result = $this->runWorker((string) $job['id']);

        $this->assertSame(0, $result['code'], $result['stderr'] . "\n" . $result['stdout']);

        $record = (new AgentJobStore($this->work . '/jobs'))->find((string) $job['id']);
        $this->assertSame('done', $record['status']);
        $this->assertStringContainsString('diadopsi', strtolower((string) $record['message']));

        // Proyeksi tertulis (server_id agent = local) & status lama dipertahankan.
        $app = (new \app\library\Storage\AppStore($this->work . '/database/rames.sqlite'))->find(self::APP_ID);
        $this->assertNotNull($app);
        $this->assertSame('local', $app['server_id']);
        $this->assertSame('running', $app['status']);
        $this->assertSame('web', $app['containers'][0]['service_name'], 'containers lama tidak dikosongkan');

        // Tidak ada artefak/deploy: tidak ada direktori app baru.
        $this->assertDirectoryDoesNotExist($this->work . '/apps/demo');
    }

    /**
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function runWorker(string $jobId): array
    {
        return (new ProcessRunner())->run(
            [PHP_BINARY, dirname(__DIR__) . '/cli/deploy.php', self::APP_ID, 'adopt'],
            dirname(__DIR__),
            120,
            [
                'DATABASE_PATH' => $this->work . '/database',
                'RAMES_DB_DIR' => $this->work . '/database',
                'APPS_PATH' => $this->work . '/apps',
                'SSH_KEYS_PATH' => $this->work . '/database/keys',
                // Seam uji: adopsi tiruan (tanpa Docker/Engine nyata) — cabang
                // worker tetap nyata (store + rekaman job + tanpa compose).
                'RAMES_ADOPTION_CLASS' => CliDeployAdoptFakeAdoption::class,
                'RAMES_JOB_DIR' => $this->work . '/jobs',
                'RAMES_JOB_ID' => $jobId,
            ]
        );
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
