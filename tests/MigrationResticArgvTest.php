<?php
declare(strict_types=1);

namespace Tests;

use app\library\Backup\HelperImageResolver;
use app\library\Backup\VolumeStateGuard;
use app\library\Docker\DockerClient;
use app\library\Relocate\MigrationFiles;
use app\library\Relocate\MigrationRepo;
use app\library\Relocate\MigrationVolumes;
use app\library\Support\ProcessRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Engine tiruan: volume/container project diatur per nama project.
 */
final class MigrationFakeDockerClient extends DockerClient
{
    /** @var array<string,array<int,string>> */
    public array $volumesByProject = [];

    /** @var array<string,array<int,array<string,mixed>>> */
    public array $containersByProject = [];

    public function __construct()
    {
        // tanpa socket
    }

    public function listVolumesForProject(string $project): array
    {
        return array_map(static fn (string $name): array => ['Name' => $name], $this->volumesByProject[$project] ?? []);
    }

    public function listVolumes(array $filters = []): array
    {
        $rows = [];
        foreach ($this->volumesByProject as $names) {
            foreach ($names as $name) {
                $rows[] = ['Name' => $name];
            }
        }

        return $rows;
    }

    public function listContainersForProject(string $project): array
    {
        return $this->containersByProject[$project] ?? [];
    }

    public function listContainers(array $filters = [], ?int $timeoutSeconds = null): array
    {
        $rows = [];
        foreach ($this->containersByProject as $containers) {
            foreach ($containers as $container) {
                $rows[] = $container;
            }
        }

        return $rows;
    }

    public function inspectContainer(string $id): array
    {
        return ['Config' => ['Image' => 'rames:test'], 'HostConfig' => ['Dns' => []]];
    }
}

/**
 * Penjaga container tiruan: bisa menolak (mensimulasikan container berjalan).
 */
final class MigrationFakeGuard extends VolumeStateGuard
{
    /** @var array<int,string> */
    public array $projectChecks = [];

    /** @var array<int,string> */
    public array $volumeChecks = [];

    public function __construct(public bool $running = false)
    {
        // tanpa dependensi nyata
    }

    public function assertProjectStopped(string $project): void
    {
        $this->projectChecks[] = $project;
        if ($this->running) {
            throw new RuntimeException("Migrasi project \"{$project}\" ditolak: masih ada container berjalan (demo-web-1).");
        }
    }

    public function assertStopped(string $volume): void
    {
        $this->volumeChecks[] = $volume;
        if ($this->running) {
            throw new RuntimeException("Snapshot volume \"{$volume}\" ditolak: masih ada container berjalan (demo-web-1).");
        }
    }
}

/**
 * Runner helper tiruan: merekam argv, menjawab backup/snapshots/restore.
 */
final class MigrationRecordingRunner extends ProcessRunner
{
    /** @var array<int,array<int,string>> */
    public array $calls = [];

    public string $snapshotsJson = '[]';

    /**
     * Isi snapshot tiruan: id snapshot ⇒ [path di dalam helper => isi berkas].
     * Dipakai `restore` untuk **meniru semantik restic** (path absolut snapshot
     * direproduksi di bawah `--target`), bukan sekadar merekam argv.
     *
     * @var array<string,array<string,string>>
     */
    public array $snapshotFiles = [];

    /**
     * @param array<int,string>    $command
     * @param array<string,string> $env
     * @return array{code:int,stdout:string,stderr:string,timedOut:bool}
     */
    public function run(array $command, ?string $cwd = null, int $timeout = 300, array $env = [], ?string $stdin = null): array
    {
        $this->calls[] = $command;

        if (in_array('snapshots', $command, true)) {
            return ['code' => 0, 'stdout' => $this->snapshotsJson, 'stderr' => '', 'timedOut' => false];
        }
        if (in_array('backup', $command, true)) {
            return ['code' => 0, 'stdout' => "snapshot 1a2b3c4d5e6f7890 saved\n", 'stderr' => '', 'timedOut' => false];
        }

        if (in_array('restore', $command, true)) {
            $this->emulateRestore($command);
        }

        return ['code' => 0, 'stdout' => 'restored', 'stderr' => '', 'timedOut' => false];
    }

    /**
     * Tiru `restic restore <id> --target <t> --include <path…>`: untuk setiap
     * berkas snapshot yang cocok filter, tulis ke bind host `<dir>:/data`
     * memakai reproduksi path absolut (target `/` ⇒ `<dir>/data/...`).
     *
     * @param array<int,string> $command
     */
    private function emulateRestore(array $command): void
    {
        $id = '';
        $target = '';
        $includes = [];
        $binds = [];
        foreach ($command as $index => $arg) {
            if ($arg === 'restore') {
                $id = (string) ($command[$index + 1] ?? '');
            } elseif ($arg === '--target') {
                $target = (string) ($command[$index + 1] ?? '');
            } elseif ($arg === '--include') {
                $includes[] = (string) ($command[$index + 1] ?? '');
            } elseif (preg_match('/^(.+):\/data:(rw|ro)$/', (string) $arg, $m) === 1) {
                $binds[] = $m[1];
            }
        }

        $files = $this->snapshotFiles[$id] ?? [];
        if ($files === [] || $binds === []) {
            return;
        }

        $host = rtrim($binds[0], '/');
        foreach ($files as $snapshotPath => $content) {
            $matches = false;
            foreach ($includes as $include) {
                if ($snapshotPath === $include || str_starts_with($snapshotPath, rtrim($include, '/') . '/')) {
                    $matches = true;
                    break;
                }
            }
            if (!$matches) {
                continue;
            }

            $dest = $target === '/'
                ? $snapshotPath
                : rtrim($target, '/') . '/' . ltrim($snapshotPath, '/');
            if (!str_starts_with($dest, '/data/') && $dest !== '/data') {
                continue; // di luar mount data — tidak ditulis
            }

            $hostFile = $host . substr($dest, strlen('/data'));
            $dir = dirname($hostFile);
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            file_put_contents($hostFile, $content);
        }
    }

    /**
     * @return array<int,string>
     */
    public function callContaining(string $token): array
    {
        foreach ($this->calls as $argv) {
            if (in_array($token, $argv, true)) {
                return $argv;
            }
        }

        return [];
    }
}

/**
 * Migrasi data (fase 4a): tag snapshot, bind mode, tanpa secret di argv,
 * penolakan container berjalan, dan fail-fast bind di luar direktori app.
 *
 * Tanpa Docker/restic nyata; seluruh state di direktori temp.
 */
class MigrationResticArgvTest extends TestCase
{
    private const ID = '0123456789abcdef';
    private const ID2 = 'fedcba9876543210';
    private const PASSPHRASE = 'super-secret-passphrase';

    private string $tmp;
    private string $passwordFile;
    private MigrationFakeDockerClient $docker;
    private MigrationFakeGuard $guard;
    private MigrationRecordingRunner $runner;
    private MigrationRepo $repo;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames_migration_' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        $this->passwordFile = $this->tmp . '/migration-password';
        file_put_contents($this->passwordFile, self::PASSPHRASE);
        chmod($this->passwordFile, 0600);

        $this->docker = new MigrationFakeDockerClient();
        $this->guard = new MigrationFakeGuard();
        $this->runner = new MigrationRecordingRunner();
        $this->repo = new MigrationRepo(
            's3:https://s3.example.test/bucket/rames-migration',
            $this->passwordFile,
            120,
            'restic:test',
            $this->docker,
            new HelperImageResolver($this->docker, 'restic:test', 'rames-test'),
            [],
            $this->tmp . '/env'
        );
    }

    protected function tearDown(): void
    {
        self::removeTree($this->tmp);
    }

    public function testPushBacksUpProjectVolumesWithMigrationTagsAndNoSecretArgv(): void
    {
        $this->docker->volumesByProject['demo'] = ['demo_data', 'demo_db'];

        $service = new MigrationVolumes($this->docker, $this->repo, $this->guard, $this->runner);
        $rows = $service->push(['id' => 'a1', 'name' => 'demo'], self::ID);

        $this->assertSame([
            ['volume' => 'demo_data', 'snapshot' => '1a2b3c4d5e6f7890'],
            ['volume' => 'demo_db', 'snapshot' => '1a2b3c4d5e6f7890'],
        ], $rows);
        $this->assertSame(['demo'], $this->guard->projectChecks);
        $this->assertSame(['demo_data', 'demo_db'], $this->guard->volumeChecks);

        $argv = $this->runner->callContaining('backup');
        $this->assertNotSame([], $argv);
        $this->assertContains('demo_data:/data:ro', $argv);
        $this->assertContains('--password-file', $argv);
        $this->assertContains('/restic-password', $argv);
        $this->assertContains('migration:' . self::ID, $argv);
        $this->assertContains('kind:volume', $argv);
        $this->assertContains('volume:demo_data', $argv);
        $this->assertContains('rames-migration', $argv);
        $this->assertSame('s3:https://s3.example.test/bucket/rames-migration', $argv[array_search('--repo', $argv, true) + 1]);

        $flat = implode(' ', array_map(static fn (array $call): string => implode(' ', $call), $this->runner->calls));
        $this->assertStringNotContainsString(self::PASSPHRASE, $flat, 'passphrase tidak boleh masuk argv');
    }

    public function testPushRefusesRunningProjectBeforeRestic(): void
    {
        $this->guard->running = true;
        $this->docker->volumesByProject['demo'] = ['demo_data'];

        $service = new MigrationVolumes($this->docker, $this->repo, $this->guard, $this->runner);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/container berjalan/');

        try {
            $service->push(['id' => 'a1', 'name' => 'demo'], self::ID);
        } finally {
            $this->assertSame([], $this->runner->calls, 'container berjalan ⇒ restic tidak dipanggil');
        }
    }

    public function testPullRestoresExistingVolumesWithDeleteInclude(): void
    {
        $this->docker->volumesByProject['demo'] = ['demo_data'];
        $this->runner->snapshotsJson = json_encode([
            ['id' => '1a2b3c4d5e6f7890', 'tags' => ['rames-migration', 'migration:' . self::ID, 'kind:volume', 'volume:demo_data']],
            ['id' => 'aaaaaaaaaaaaaaaa', 'tags' => ['rames-migration', 'migration:' . self::ID, 'kind:files']],
        ]);

        $service = new MigrationVolumes($this->docker, $this->repo, $this->guard, $this->runner);
        $rows = $service->pull(['id' => 'a1', 'name' => 'demo'], self::ID);

        $this->assertSame([['volume' => 'demo_data', 'snapshot' => '1a2b3c4d5e6f7890']], $rows);
        $argv = $this->runner->callContaining('restore');
        $this->assertContains('--delete', $argv);
        $this->assertContains('--include', $argv);
        $this->assertContains('/data', $argv);
        $this->assertContains('demo_data:/data:rw', $argv);
        $targetIndex = array_search('--target', $argv, true);
        $this->assertIsInt($targetIndex, 'argv restore volume wajib memuat --target');
        $this->assertSame('/', $argv[$targetIndex + 1], 'restic mereproduksi /data di bawah target / (isi kembali ke akar volume)');
    }

    public function testPullFailsWhenTargetVolumeDoesNotExist(): void
    {
        $this->docker->volumesByProject['demo'] = [];
        $this->runner->snapshotsJson = json_encode([
            ['id' => '1a2b3c4d5e6f7890', 'tags' => ['migration:' . self::ID, 'kind:volume', 'volume:demo_data']],
        ]);

        $service = new MigrationVolumes($this->docker, $this->repo, $this->guard, $this->runner);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/belum ada.*Deploy app/s');

        $service->pull(['id' => 'a1', 'name' => 'demo'], self::ID);
    }

    public function testFilesPlanRejectsOutsideAndUnresolvedBinds(): void
    {
        $dir = $this->appDir();
        file_put_contents($dir . '/docker-compose.yml', implode("\n", [
            'services:',
            '  web:',
            '    image: nginx:alpine',
            '    volumes:',
            '      - ./data:/data',
            '      - /srv/shared:/shared:ro',
            '      - ${UNKNOWN_DIR}/x:/x',
            '',
        ]));

        $files = new MigrationFiles($this->tmp . '/apps', $this->repo, $this->guard, $this->runner);
        $plan = $files->plan(['id' => 'a1', 'name' => 'demo', 'compose_files' => ['docker-compose.yml']]);

        $this->assertSame(['data'], $plan['paths']);
        $this->assertContains('/srv/shared', $plan['outside']);
        $this->assertContains('${UNKNOWN_DIR}/x', $plan['outside']);

        try {
            $files->assertMovable(['id' => 'a1', 'name' => 'demo', 'compose_files' => ['docker-compose.yml']]);
            $this->fail('bind di luar direktori app harus ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('/srv/shared', $e->getMessage());
            $this->assertStringContainsString('--no-data', $e->getMessage());
        }
        $this->assertSame([], $this->runner->calls, 'plan/assertMovable tidak boleh memanggil restic');
    }

    public function testFilesPushBacksOnlyInsidePathsWithFilesTagAndGitExclude(): void
    {
        $dir = $this->appDir();
        mkdir($dir . '/data', 0777, true);
        mkdir($dir . '/storage', 0777, true);
        file_put_contents($dir . '/docker-compose.yml', implode("\n", [
            'services:',
            '  web:',
            '    image: nginx:alpine',
            '    volumes:',
            '      - ./data:/data',
            '      - ./storage:/storage',
            '',
        ]));

        $files = new MigrationFiles($this->tmp . '/apps', $this->repo, $this->guard, $this->runner);
        $result = $files->push(['id' => 'a1', 'name' => 'demo', 'source' => 'git', 'compose_files' => ['docker-compose.yml']], self::ID);

        $this->assertSame('ok', $result['status']);
        $this->assertSame('1a2b3c4d5e6f7890', $result['snapshot']);
        $this->assertContains('data', $result['paths']);
        $this->assertContains('storage', $result['paths']);

        $argv = $this->runner->callContaining('backup');
        $this->assertContains($dir . ':/data:ro', $argv);
        $this->assertContains('/data/data', $argv);
        $this->assertContains('/data/storage', $argv);
        $this->assertContains('kind:files', $argv);
        $this->assertContains('migration:' . self::ID, $argv);
        $this->assertContains('.git', $argv);
        $flat = implode(' ', array_map(static fn (array $call): string => implode(' ', $call), $this->runner->calls));
        $this->assertStringNotContainsString(self::PASSPHRASE, $flat);
    }

    public function testFilesPullRestoresOnlyIncludedPathsWithoutDelete(): void
    {
        $dir = $this->appDir();
        mkdir($dir . '/data', 0777, true);
        file_put_contents($dir . '/docker-compose.yml', implode("\n", [
            'services:',
            '  web:',
            '    image: nginx:alpine',
            '    volumes:',
            '      - ./data:/data',
            '',
        ]));
        $this->runner->snapshotsJson = json_encode([
            ['id' => '1a2b3c4d5e6f7890', 'tags' => ['migration:' . self::ID, 'kind:files']],
        ]);

        $files = new MigrationFiles($this->tmp . '/apps', $this->repo, $this->guard, $this->runner);
        $result = $files->pull(['id' => 'a1', 'name' => 'demo', 'compose_files' => ['docker-compose.yml']], self::ID);

        $this->assertSame('ok', $result['status']);
        $argv = $this->runner->callContaining('restore');
        $this->assertNotContains('--delete', $argv);
        $this->assertContains('--include', $argv);
        $this->assertContains('/data/data', $argv);
        $this->assertContains($dir . ':/data:rw', $argv);
        $targetIndex = array_search('--target', $argv, true);
        $this->assertIsInt($targetIndex, 'argv restore berkas wajib memuat --target');
        $this->assertSame('/', $argv[$targetIndex + 1], 'target / wajib: /data adalah mount appDir, bukan target restore');
    }

    /**
     * Perilaku nyata (bukan hanya bentuk argv): stub meniru semantik restic
     * (path absolut snapshot direproduksi di bawah `--target`). Dengan target
     * `/`, snapshot `/data/data/x.txt` harus mendarat di `<appDir>/data/x.txt`,
     * **bukan** `<appDir>/data/data/x.txt`.
     */
    public function testFilesPullMaterializesSnapshotAtAppRelativePath(): void
    {
        $dir = $this->appDir();
        mkdir($dir . '/data', 0777, true);
        file_put_contents($dir . '/other.txt', 'lama');
        file_put_contents($dir . '/docker-compose.yml', implode("\n", [
            'services:',
            '  web:',
            '    image: nginx:alpine',
            '    volumes:',
            '      - ./data:/data',
            '',
        ]));
        $this->runner->snapshotsJson = json_encode([
            ['id' => '1a2b3c4d5e6f7890', 'tags' => ['migration:' . self::ID, 'kind:files']],
        ]);
        $this->runner->snapshotFiles = [
            '1a2b3c4d5e6f7890' => [
                '/data/data/x.txt' => 'baru',
                '/data/other.txt' => 'dari-snapshot',
            ],
        ];

        $files = new MigrationFiles($this->tmp . '/apps', $this->repo, $this->guard, $this->runner);
        $files->pull(['id' => 'a1', 'name' => 'demo', 'compose_files' => ['docker-compose.yml']], self::ID);

        $this->assertFileExists($dir . '/data/x.txt');
        $this->assertSame('baru', file_get_contents($dir . '/data/x.txt'));
        $this->assertFileDoesNotExist($dir . '/data/data/x.txt', 'target /data menghasilkan path dobel (regresi)');
        $this->assertSame('lama', file_get_contents($dir . '/other.txt'), 'path di luar include tidak boleh tersentuh');
    }

    /**
     * App dengan compose `build: .` (tanpa `volumes:`) tetap **skipped** pada
     * mode default (`migrate`) — perilaku lama tidak berubah.
     */
    public function testFilesPushWithoutBindsIsSkippedByDefault(): void
    {
        $dir = $this->appDir();
        file_put_contents($dir . '/docker-compose.yml', "services:\n  web:\n    build: .\n    image: demo:local\n");

        $files = new MigrationFiles($this->tmp . '/apps', $this->repo, $this->guard, $this->runner);
        $result = $files->push(['id' => 'a1', 'name' => 'demo', 'compose_files' => ['docker-compose.yml']], self::ID);

        $this->assertSame('skipped', $result['status']);
        $this->assertSame([], $result['paths']);
        $this->assertNull($result['snapshot']);
        $this->assertSame([], $this->runner->calls, 'mode default tanpa bind tidak boleh memanggil restic');
    }

    /**
     * `localize`: mode seluruh direktori app mem-backup `/data` (satu target),
     * bukan daftar bind — untuk app **mode compose** `.git` tetap dikecualikan.
     * Pull tetap `--target /` dengan `--include /data` dan tanpa `--delete`.
     */
    public function testFilesPushAndPullWholeAppDirectoryMode(): void
    {
        $dir = $this->appDir();
        file_put_contents($dir . '/docker-compose.yml', "services:\n  web:\n    build: .\n    image: demo:local\n");
        $this->runner->snapshotsJson = json_encode([
            ['id' => '1a2b3c4d5e6f7890', 'tags' => ['migration:' . self::ID, 'kind:files']],
        ]);
        $this->runner->snapshotFiles = [
            '1a2b3c4d5e6f7890' => ['/data/docker-compose.yml' => 'services: {}'],
        ];

        $files = new MigrationFiles($this->tmp . '/apps', $this->repo, $this->guard, $this->runner);
        $app = ['id' => 'a1', 'name' => 'demo', 'source' => 'compose', 'compose_files' => ['docker-compose.yml']];

        $pushed = $files->push($app, self::ID, true);
        $this->assertSame('ok', $pushed['status']);
        $this->assertSame([''], $pushed['paths'], 'mode direktori penuh = satu target /data');

        $backup = $this->runner->callContaining('backup');
        $this->assertContains($dir . ':/data:ro', $backup);
        $this->assertContains('/data', $backup);
        $this->assertNotContains('/data/data', $backup, 'bukan daftar bind');
        $this->assertContains('.git', $backup, 'app compose: .git tetap dikecualikan');
        $this->assertContains('--exclude', $backup);

        // Berkas lokal hilang (target belum punya compose) — pull mode penuh
        // tetap memulihkan seluruh isi snapshot ke `<appDir>/...`.
        file_put_contents($dir . '/docker-compose.yml', 'lama');
        $pulled = $files->pull($app, self::ID, true);
        $this->assertSame('ok', $pulled['status']);
        $this->assertSame([''], $pulled['paths']);
        $this->assertSame('services: {}', (string) file_get_contents($dir . '/docker-compose.yml'));

        $restore = $this->runner->callContaining('restore');
        $this->assertNotContains('--delete', $restore);
        $this->assertContains('--include', $restore);
        $this->assertContains('/data', $restore);
        $this->assertContains($dir . ':/data:rw', $restore);
        $targetIndex = array_search('--target', $restore, true);
        $this->assertIsInt($targetIndex, 'argv restore wajib memuat --target');
        $this->assertSame('/', $restore[$targetIndex + 1], 'target tetap / (jangan diubah)');
    }

    /**
     * App berbasis repo Git + mode direktori penuh: `.git` **wajib ikut** agar
     * direktori tujuan tetap clone sah dengan remote — `AgentArtifactMaterializer`
     * menolak artefak tanpa remote `.git` dan `LocalDeployer::rebuild()` butuh
     * `git pull`. Pull tetap `--target /`, `--include /data`, tanpa `--delete`.
     */
    public function testFilesWholeAppDirectoryModeKeepsGitForRepoApp(): void
    {
        $dir = $this->appDir();
        mkdir($dir . '/.git', 0777, true);
        file_put_contents($dir . '/.git/config', "[remote \"origin\"]\n\turl = git@example.test:demo.git\n");
        file_put_contents($dir . '/docker-compose.yml', "services:\n  web:\n    build: .\n    image: demo:local\n");
        $this->runner->snapshotsJson = json_encode([
            ['id' => '1a2b3c4d5e6f7890', 'tags' => ['migration:' . self::ID, 'kind:files']],
        ]);

        $files = new MigrationFiles($this->tmp . '/apps', $this->repo, $this->guard, $this->runner);
        $app = [
            'id' => 'a1',
            'name' => 'demo',
            'source' => 'git',
            'repo_url' => 'git@example.test:demo.git',
            'compose_files' => ['docker-compose.yml'],
        ];

        $pushed = $files->push($app, self::ID, true);
        $this->assertSame('ok', $pushed['status']);
        $this->assertSame([''], $pushed['paths']);

        $backup = $this->runner->callContaining('backup');
        $this->assertContains($dir . ':/data:ro', $backup);
        $this->assertContains('/data', $backup);
        $this->assertNotContains('--exclude', $backup, 'app repo: .git tidak boleh dikecualikan');
        $this->assertNotContains('.git', $backup, 'app repo: tujuan butuh remote .git untuk git pull/revParse');

        $pulled = $files->pull($app, self::ID, true);
        $this->assertSame('ok', $pulled['status']);
        $this->assertSame([''], $pulled['paths']);

        $restore = $this->runner->callContaining('restore');
        $this->assertNotContains('--delete', $restore);
        $this->assertContains('--include', $restore);
        $this->assertContains('/data', $restore);
        $this->assertContains($dir . ':/data:rw', $restore);
        $targetIndex = array_search('--target', $restore, true);
        $this->assertIsInt($targetIndex, 'argv restore wajib memuat --target');
        $this->assertSame('/', $restore[$targetIndex + 1], 'target tetap / (jangan diubah)');
    }

    public function testFilesWholeAppDirectoryModeFailsWhenDirectoryMissing(): void
    {
        $files = new MigrationFiles($this->tmp . '/apps', $this->repo, $this->guard, $this->runner);
        $app = ['id' => 'a1', 'name' => 'demo', 'compose_files' => ['docker-compose.yml']];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Direktori app tidak ditemukan/');

        try {
            $files->push($app, self::ID, true);
        } finally {
            $this->assertSame([], $this->runner->calls, 'direktori hilang ⇒ galat, bukan skipped/restic');
        }
    }

    public function testMigrationTagsAreUniquePerIdAndIdShapeIsValidated(): void
    {
        $first = MigrationRepo::tags(self::ID, MigrationRepo::KIND_VOLUME, 'demo', 'demo_data');
        $second = MigrationRepo::tags(self::ID2, MigrationRepo::KIND_VOLUME, 'demo', 'demo_data');

        $this->assertContains('migration:' . self::ID, $first);
        $this->assertContains('migration:' . self::ID2, $second);
        $this->assertNotSame($first, $second);

        $this->expectException(\InvalidArgumentException::class);
        MigrationRepo::assertMigrationId('XYZ');
    }

    private function appDir(): string
    {
        $dir = $this->tmp . '/apps/demo';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        return $dir;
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
