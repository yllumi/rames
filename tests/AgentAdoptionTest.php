<?php
declare(strict_types=1);

namespace Tests;

use app\library\Agent\AgentAdoption;
use app\library\Agent\AgentArtifactMaterializer;
use app\library\Docker\DockerClient;
use app\library\Deploy\EnvManager;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use app\library\Template\TemplateCatalog;
use PHPUnit\Framework\TestCase;
use RuntimeException;

// Helper webman `base_path()`/`config()` dipakai kelas yang diuji; konstanta
// BASE_PATH didefinisikan seperti test lain agar bisa dijalankan di luar runtime.
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Engine API tiruan: hanya `listContainersForProject()` yang boleh dipanggil
 * adopsi. Metode Engine lain sengaja melempar supaya "adopt tidak menyentuh
 * container/volume" terkunci oleh test (bukan sekadar klaim).
 */
final class AgentAdoptionFakeDocker extends DockerClient
{
    /** @var array<int,string> */
    public array $projects = [];

    /** @var array<int,array> */
    public array $rows = [];

    public bool $fail = false;

    /** Sengaja tidak memanggil konstruktor induk: tidak ada socket/Guzzle. */
    public function __construct()
    {
    }

    public function listContainersForProject(string $project): array
    {
        $this->projects[] = $project;
        if ($this->fail) {
            throw new RuntimeException('Gagal terhubung ke Docker Engine: dial unix /var/run/docker.sock: connect: no such file');
        }

        return $this->rows;
    }

    public function listContainers(array $filters = [], ?int $timeoutSeconds = null): array
    {
        throw new RuntimeException('adopsi tidak boleh memindai seluruh container (harus per project)');
    }

    public function stopContainer(string $id): void
    {
        throw new RuntimeException('adopsi tidak boleh menghentikan container');
    }

    public function removeContainer(string $id, bool $force = true, bool $removeVolumes = true): void
    {
        throw new RuntimeException('adopsi tidak boleh menghapus container');
    }
}

/**
 * Adopsi app lama di server agent (fase 3 relokasi) — `AgentAdoption`.
 *
 * Kontrak yang dikunci:
 *  1. proyeksi app ditulis ke `AppStore` agent (`server_id` → `local`) & managed
 *     env ditulis dari metadata `env` payload;
 *  2. **tidak** ada artefak/compose/container yang disentuh (tanpa clone, tanpa
 *     `docker compose up`, tanpa `apps/<name>/`) — app lama sudah berjalan;
 *  3. Engine dibaca per project (`com.docker.compose.project` = `apps.name`) untuk
 *     `containers[]` + `host_ports` (port yang benar-benar di-publish);
 *  4. project tidak ditemukan ⇒ `status='stopped'` + pesan jelas, tetap sukses;
 *     Engine tidak terbaca ⇒ state **tidak** dikosongkan (`null`) + pesan tanpa
 *     detail host;
 *  5. idempoten: adopsi ulang tidak menggandakan app.
 *
 * Seluruh state di `/tmp` (tidak menyentuh `database/`, `apps/`, `runtime/`).
 */
class AgentAdoptionTest extends TestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718';

    private string $tmp = '';

    private string $db = '';

    private AgentAdoptionFakeDocker $docker;

    private EnvManager $env;

    private AgentArtifactMaterializer $materializer;

    private AgentAdoption $adoption;

    protected function setUp(): void
    {
        SqliteDatabase::reset();

        $this->tmp = sys_get_temp_dir() . '/rames_adoption_' . bin2hex(random_bytes(4));
        if (!mkdir($this->tmp . '/database/env', 0777, true) && !is_dir($this->tmp . '/database/env')) {
            throw new RuntimeException("gagal membuat direktori temp: {$this->tmp}");
        }
        $this->db = $this->tmp . '/rames.sqlite';

        $this->docker = new AgentAdoptionFakeDocker();
        $this->env = new EnvManager($this->tmp . '/database/env');
        $this->materializer = new AgentArtifactMaterializer(
            $this->tmp . '/apps',
            $this->tmp . '/database',
            $this->tmp . '/database/keys',
            new TemplateCatalog($this->tmp . '/templates')
        );
        $this->adoption = new AgentAdoption($this->db, $this->docker, $this->env, $this->materializer);
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        self::removeTree($this->tmp);
    }

    public function testAdoptWritesProjectionAndManagedEnvWithoutTouchingArtifacts(): void
    {
        $this->docker->rows = [$this->containerRow('web', 'running')];

        $result = $this->adoption->adopt($this->appPayload());

        $this->assertTrue($result['observed']);
        $this->assertSame(['demo'], $this->docker->projects, 'Engine dibaca per project app (label compose)');

        $projected = (new AppStore($this->db))->find(self::APP_ID);
        $this->assertNotNull($projected);
        $this->assertSame(ServerStore::LOCAL_ID, $projected['server_id'], 'agent selalu mengeksekusi di dirinya sendiri');
        $this->assertSame('demo', $projected['name']);
        $this->assertSame(['APP_ENV' => 'prod', 'DB_PASSWORD' => 's3cret'], $projected['env']);

        $envFile = $this->tmp . '/database/env/demo.env';
        $this->assertFileExists($envFile);
        $this->assertSame(0600, fileperms($envFile) & 0777, 'env app memuat secret ⇒ mode 0600');
        $raw = (string) file_get_contents($envFile);
        $this->assertStringContainsString('APP_ENV=prod', $raw);
        $this->assertStringContainsString('DB_PASSWORD=s3cret', $raw);

        // Tidak ada artefak yang ditulis/disentuh: app lama sudah berjalan.
        $this->assertDirectoryDoesNotExist($this->tmp . '/apps/demo', 'adopsi tidak materialisasi direktori app');
    }

    public function testAdoptMapsEngineContainersAndPublishedHostPorts(): void
    {
        $this->docker->rows = [
            array_merge($this->containerRow('web', 'running'), [
                'Ports' => [
                    ['IP' => '0.0.0.0', 'PrivatePort' => 80, 'PublicPort' => 8080, 'Type' => 'tcp'],
                    // Entri dual-stack: duplikat logis, harus dibuang.
                    ['IP' => '::', 'PrivatePort' => 80, 'PublicPort' => 8080, 'Type' => 'tcp'],
                    ['IP' => '0.0.0.0', 'PrivatePort' => 53, 'PublicPort' => 5353, 'Type' => 'udp'],
                ],
            ]),
            array_merge($this->containerRow('db', 'exited'), ['Ports' => []]),
        ];

        $result = $this->adoption->adopt($this->appPayload());

        $this->assertSame('running', $result['status']);
        $this->assertStringContainsString('1 dari 2', $result['message']);

        $this->assertCount(2, $result['containers']);
        $this->assertSame('web', $result['containers'][0]['service_name']);
        $this->assertSame('demo-web-1', $result['containers'][0]['container_name']);
        $this->assertSame('running', $result['containers'][0]['status']);
        $this->assertSame('exited', $result['containers'][1]['status']);

        $this->assertSame([
            ['service' => 'web', 'container' => 53, 'host' => 5353, 'protocol' => 'udp'],
            ['service' => 'web', 'container' => 80, 'host' => 8080],
        ], $result['host_ports']);
    }

    public function testMissingProjectIsReportedAsStoppedAndClearsHostPorts(): void
    {
        $this->docker->rows = [];

        $result = $this->adoption->adopt($this->appPayload());

        $this->assertTrue($result['observed']);
        $this->assertSame('stopped', $result['status']);
        $this->assertSame([], $result['containers']);
        $this->assertSame([], $result['host_ports'], 'rencana port lama dibuang (project tidak ada)');
        $this->assertStringContainsString('tidak ditemukan', $result['message']);
        $this->assertNotNull((new AppStore($this->db))->find(self::APP_ID), 'tetap sukses: proyeksi tertulis');
    }

    public function testReAdoptIsIdempotent(): void
    {
        $this->docker->rows = [$this->containerRow('web', 'running')];

        $this->adoption->adopt($this->appPayload());
        $this->adoption->adopt($this->appPayload(['owner_id' => 'u2']));

        $apps = (new AppStore($this->db))->all();
        $this->assertCount(1, $apps, 'adopsi ulang tidak menggandakan app');
        $this->assertSame('u2', $apps[0]['owner_id'], 'metadata control plane menang');
        $this->assertSame(['demo', 'demo'], $this->docker->projects);
    }

    public function testEngineFailureKeepsKnownStateAndDoesNotLeakEngineDetails(): void
    {
        $this->docker->rows = [$this->containerRow('web', 'running')];
        $this->adoption->adopt($this->appPayload());

        $this->docker->fail = true;
        $result = $this->adoption->adopt($this->appPayload());

        $this->assertFalse($result['observed']);
        $this->assertNull($result['containers'], 'containers lama tidak dikosongkan saat Engine tak terbaca');
        $this->assertNull($result['host_ports'], 'host_ports lama tidak dikosongkan');
        $this->assertSame('running', $result['status'], 'status yang sudah diketahui dipertahankan');
        $this->assertStringContainsString('Docker Engine', $result['message']);
        $this->assertStringNotContainsString('/var/run/docker.sock', $result['message'], 'path host tidak bocor');
    }

    public function testDeployKeyArtifactIsWrittenWithPrivateMode(): void
    {
        $this->docker->rows = [];
        $pem = "-----BEGIN OPENSSH PRIVATE KEY-----\ncmFoYXNpYS1hZG9wc2kta2V5\n-----END OPENSSH PRIVATE KEY-----\n";

        $this->adoption->adopt(
            $this->appPayload(['auth_method' => 'ssh', 'ssh_key' => 'keys/demo']),
            ['ssh_key' => $pem]
        );

        $keyPath = $this->tmp . '/database/keys/demo';
        $this->assertFileExists($keyPath);
        $this->assertSame($pem, file_get_contents($keyPath));
        $this->assertSame(0600, fileperms($keyPath) & 0777);
    }

    /**
     * Nama app dipakai sebagai segmen nama berkas (`env/<name>.env`) — nilai
     * tak aman ditolak `InvalidArgumentException` **sebelum** menyentuh disk,
     * sehingga tidak ada env yang tertulis di luar `database/env/`.
     */
    public function testUnsafeAppNamesAreRejectedBeforeWritingAnything(): void
    {
        $this->docker->rows = [];

        $badNames = [
            '../../escape2',
            '..',
            '.',
            'a/b',
            'a\\b',
            "a\0b",
            "a\x01b",
            ' nama spasi ',
            str_repeat('a', 129),
            '',
        ];

        foreach ($badNames as $bad) {
            try {
                $this->adoption->adopt($this->appPayload(['name' => $bad]));
                $this->fail('nama tidak aman harus ditolak: ' . var_export($bad, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $this->assertSame([], $this->docker->projects, 'nama tidak sah ditolak sebelum membaca Engine');
        $this->assertSame([], (new AppStore($this->db))->all(), 'tidak ada proyeksi yang tertulis');
        $this->assertFileDoesNotExist($this->tmp . '/escape2.env', 'env tidak boleh ditulis di luar env/');
        $this->assertFileDoesNotExist($this->tmp . '/database/escape2.env');
        $this->assertSame([], array_values(array_diff(scandir($this->tmp . '/database/env') ?: [], ['.', '..'])));
    }

    /** Nama non-skalar (payload JSON rusak) juga ditolak sebagai 400, bukan fatal. */
    public function testNonScalarNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->adoption->adopt($this->appPayload(['name' => ['demo']]));
    }

    /**
     * Pertahanan berlapis: proyeksi **juga** menolak nama tak aman, sehingga
     * nilai seperti itu tidak pernah masuk store agent (meski `AgentAdoption`
     * dilewati oleh pemanggil lain).
     */
    public function testProjectionRejectsUnsafeNamesToo(): void
    {
        $projection = new \app\library\Agent\AgentAppProjection($this->db);

        $this->expectException(\InvalidArgumentException::class);
        $projection->upsert(['id' => self::APP_ID, 'name' => '../../escape2']);
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function appPayload(array $overrides = []): array
    {
        return array_merge([
            'id' => self::APP_ID,
            'name' => 'demo',
            'server_id' => 'srv-c',
            'owner_id' => 'u1',
            'source' => 'compose',
            'compose_files' => ['docker-compose.yml'],
            'env' => ['APP_ENV' => 'prod', 'DB_PASSWORD' => 's3cret'],
            'status' => 'running',
            'deploy_history' => [['status' => 'success']],
        ], $overrides);
    }

    /**
     * @return array<string,mixed>
     */
    private function containerRow(string $service, string $state): array
    {
        return [
            'Id' => 'c-' . $service,
            'Names' => ['/demo-' . $service . '-1'],
            'Image' => 'image-' . $service . ':latest',
            'State' => $state,
            'Labels' => [
                'com.docker.compose.project' => 'demo',
                'com.docker.compose.service' => $service,
            ],
            'Ports' => [],
        ];
    }

    /** Hapus direktori rekursif (tanpa shell). */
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
