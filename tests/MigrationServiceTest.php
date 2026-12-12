<?php
declare(strict_types=1);

namespace Tests;

use app\library\Backup\BackupRegistry;
use app\library\Backup\BackupSelection;
use app\library\Deploy\ServerResolver;
use app\library\Relocate\MigrationBusyException;
use app\library\Relocate\MigrationLock;
use app\library\Relocate\MigrationLog;
use app\library\Relocate\MigrationRepo;
use app\library\Relocate\MigrationService;
use app\library\Relocate\MigrationSide;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}
if (!function_exists('app_subdomain_of')) {
    require_once dirname(__DIR__) . '/app/functions.php';
}

/**
 * Sisi migrasi tiruan: merekam panggilan + bisa gagal pada deploy.
 */
final class RecordingMigrationSide implements MigrationSide
{
    /** @var array<int,array{0:string,1?:mixed}> */
    public array $calls = [];

    public ?RuntimeException $deployError = null;

    /** @var array<int,array{volume:string,snapshot:string}> */
    public array $volumes = [];

    /** @var array<string,mixed> */
    public array $files = ['status' => 'ok', 'paths' => ['data'], 'snapshot' => '1a2b3c4d5e6f7890'];

    /** @var array<string,mixed> */
    public array $stateDoc = [];

    public function stop(array $app): void
    {
        $this->calls[] = ['stop'];
    }

    public function start(array $app): void
    {
        $this->calls[] = ['start'];
    }

    public function deploy(array $app, callable $logger): array
    {
        $this->calls[] = ['deploy'];
        if ($this->deployError !== null) {
            throw $this->deployError;
        }

        return ['status' => 'running', 'stage' => null, 'message' => 'ok', 'containers' => [['name' => 'demo-web-1']]];
    }

    public function teardown(array $app): void
    {
        $this->calls[] = ['teardown'];
    }

    public function removeVhost(array $app): void
    {
        // No-op tercatat: verifikasi bahwa handover domain lama memanggil sisi
        // sumber sebelum redirect parkir dibuat.
        $this->calls[] = ['removeVhost', $app];
    }

    public function pushData(array $app, string $migrationId, bool $includeFiles, callable $logger, bool $includeVolumes = true, bool $includeAppDir = false): array
    {
        $this->calls[] = ['push', $migrationId, $includeVolumes, $includeFiles, $includeAppDir];

        return [
            'volumes' => $includeVolumes ? $this->volumes : [],
            'files' => $this->files,
        ];
    }

    public function pullData(array $app, string $migrationId, bool $includeFiles, callable $logger, bool $includeVolumes = true, bool $includeAppDir = false): array
    {
        $this->calls[] = ['pull', $migrationId, $includeVolumes, $includeFiles, $includeAppDir];

        return [
            'volumes' => $includeVolumes ? $this->volumes : [],
            'files' => $this->files,
        ];
    }

    public function state(array $app): array
    {
        $this->calls[] = ['state'];

        return $this->stateDoc;
    }

    /**
     * @return array<int,string>
     */
    public function stages(): array
    {
        return array_map(static fn (array $call): string => (string) $call[0], $this->calls);
    }
}

/**
 * Orkestrasi migrasi app (fase 4a): urutan langkah, tidak ada push/pull saat
 * `--no-data`, rollback memulihkan `server_id` + start sumber + teardown target,
 * dan id migrasi unik per run.
 *
 * Seluruh state di `/tmp`; sisi lokal/agent = fake (tanpa Docker/HTTP/log nyata).
 */
class MigrationServiceTest extends TestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718';

    private string $tmp;
    private string $db;
    private AppStore $apps;
    private ServerStore $servers;
    private MigrationLog $log;
    private MigrationRepo $repo;

    /** @var array<string,RecordingMigrationSide> */
    private array $sides = [];

    protected function setUp(): void
    {
        SqliteDatabase::reset();
        $this->tmp = sys_get_temp_dir() . '/rames_migration_service_' . bin2hex(random_bytes(4));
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

        $this->sides = [
            'srv-a' => new RecordingMigrationSide(),
            'srv-b' => new RecordingMigrationSide(),
            'srv-c' => new RecordingMigrationSide(),
        ];
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        self::removeTree($this->tmp);
    }

    public function testMigrateMovesServerStopsSourcePushesAndPullsData(): void
    {
        $this->servers_();
        $this->app('srv-a');
        $this->sides['srv-a']->volumes = [['volume' => 'demo_data', 'snapshot' => '1a2b3c4d5e6f7890']];
        $this->sides['srv-b']->volumes = [['volume' => 'demo_data', 'snapshot' => '1a2b3c4d5e6f7890']];

        $summary = $this->service()->migrate(['app_id' => self::APP_ID, 'to' => 'srv-b']);

        $this->assertSame(MigrationService::STATUS_DONE, $summary['status'], (string) ($summary['error'] ?? ''));
        $this->assertSame('srv-a', $summary['from']);
        $this->assertSame('srv-b', $summary['to']);
        $this->assertSame([['volume' => 'demo_data', 'snapshot' => '1a2b3c4d5e6f7890']], $summary['snapshots']['volumes']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $summary['migration_id']);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame('srv-b', $stored['server_id']);
        $this->assertSame('running', $stored['status']);
        $this->assertNull($stored['stage']);
        $this->assertSame([['name' => 'demo-web-1']], $stored['containers']);
        $this->assertArrayNotHasKey('host_ports', $stored);

        $this->assertSame(['stop', 'push'], $this->sides['srv-a']->stages());
        $this->assertSame(['deploy', 'stop', 'pull', 'start', 'state'], $this->sides['srv-b']->stages());

        $this->assertFalse($this->sides['srv-a']->calls[1][4], 'migrate tetap memakai cakupan bind (include_app_dir=false)');
        $this->assertFalse($this->sides['srv-b']->calls[2][4], 'pull migrate tetap include_app_dir=false');

        $record = $this->log->read($summary['migration_id']);
        $this->assertSame('done', $record['status']);
        $this->assertFileExists($this->log->logPath($summary['migration_id']));
    }

    public function testNoDataSkipsPushAndPullButStopsSource(): void
    {
        $this->servers_();
        $this->app('srv-a');

        $summary = $this->service()->migrate([
            'app_id' => self::APP_ID,
            'to' => 'srv-b',
            'include_data' => false,
        ]);

        $this->assertSame(MigrationService::STATUS_DONE, $summary['status']);
        $this->assertSame(['stop'], $this->sides['srv-a']->stages());
        $this->assertSame(['deploy', 'state'], $this->sides['srv-b']->stages(), 'tanpa data: tidak stop/pull/start target');
    }

    public function testDeployFailureRollsBackServerIdStartsSourceAndTearsDownTarget(): void
    {
        $this->servers_();
        $this->app('srv-a');
        $this->sides['srv-b']->deployError = new RuntimeException('deploy target gagal (uji)');
        $this->sides['srv-a']->stateDoc = ['status' => 'running', 'containers' => [['name' => 'lama']]];

        $summary = $this->service()->migrate(['app_id' => self::APP_ID, 'to' => 'srv-b']);

        $this->assertSame(MigrationService::STATUS_ERROR, $summary['status']);
        $this->assertTrue($summary['rolled_back']);
        $this->assertStringContainsString('deploy target gagal', (string) $summary['error']);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame('srv-a', $stored['server_id'], 'rollback mengembalikan server_id');
        $this->assertSame('running', $stored['status'], 'state sumber dipulihkan (pull)');
        $this->assertSame([['name' => 'lama']], $stored['containers']);

        $this->assertContains('start', $this->sides['srv-a']->stages());
        $this->assertContains('teardown', $this->sides['srv-b']->stages(), 'target gagal dibersihkan');

        $record = $this->log->read($summary['migration_id']);
        $this->assertSame('error', $record['status']);
        $this->assertTrue($record['rolled_back']);
    }

    public function testKeepTargetOnFailureLeavesTargetAlone(): void
    {
        $this->servers_();
        $this->app('srv-a');
        $this->sides['srv-b']->deployError = new RuntimeException('deploy gagal (uji)');

        $summary = $this->service()->migrate([
            'app_id' => self::APP_ID,
            'to' => 'srv-b',
            'keep_target_on_failure' => true,
        ]);

        $this->assertSame(MigrationService::STATUS_ERROR, $summary['status']);
        $this->assertNotContains('teardown', $this->sides['srv-b']->stages());
        $this->assertNotEmpty($summary['warnings']);
        $this->assertSame('srv-a', $this->apps->find(self::APP_ID)['server_id']);
    }

    public function testOriginFolderAndImportedAreRejectedWithoutSideEffects(): void
    {
        $this->servers_();
        $this->apps->create([
            'id' => 'folder-1',
            'name' => 'folder-app',
            'server_id' => 'srv-a',
            'origin' => 'folder',
            'compose_dir' => $this->tmp . '/folder',
        ]);

        try {
            $this->service()->migrate(['app_id' => 'folder-1', 'to' => 'srv-b']);
            $this->fail('app folder harus ditolak');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('folder', strtolower($e->getMessage()));
        }

        $this->assertSame([], $this->sides['srv-a']->calls);
        $this->assertSame([], $this->sides['srv-b']->calls);
    }

    public function testSameServerIsRejected(): void
    {
        $this->servers_();
        $this->app('srv-a');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/sama/');

        $this->service()->migrate(['app_id' => self::APP_ID, 'to' => 'srv-a']);
    }

    public function testTargetLocalIsRejectedBeforeAnySideEffect(): void
    {
        $this->servers_();
        $this->app('srv-a');

        try {
            $this->service()->migrate(['app_id' => self::APP_ID, 'to' => 'local']);
            $this->fail('target local harus ditolak (dashboard bukan target deploy)');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Target migrasi "local" tidak didukung', $e->getMessage());
            $this->assertStringContainsString('server agent', $e->getMessage());
        }

        self::assertSame([], $this->sides['srv-a']->calls);
        self::assertSame('srv-a', AppStore::serverIdOf($this->apps->find(self::APP_ID) ?? []));
    }

    public function testMissingMigrationRepositoryFailsFastForLocalSource(): void
    {
        $this->servers_();
        // Sumber lokal: control plane sendiri yang menjalankan restic untuk push,
        // jadi repo di dashboard wajib terkonfigurasi.
        $this->app(ServerStore::LOCAL_ID);
        $emptyRepo = new MigrationRepo('', $this->tmp . '/x', 120, 'restic:test', null, null, [], $this->tmp . '/env');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/RESTIC_MIGRATION_REPOSITORY/');

        $this->service($emptyRepo)->migrate(['app_id' => self::APP_ID, 'to' => 'srv-b']);
    }

    /**
     * Agent → agent: repo dibaca dari konfigurasi **server sumber/tujuan**,
     * sehingga `.env` dashboard yang kosong tidak boleh memblokir migrasi.
     */
    public function testAgentToAgentMigrationDoesNotRequireControlPlaneRepository(): void
    {
        $this->servers_();
        $this->app('srv-a');
        $emptyRepo = new MigrationRepo('', $this->tmp . '/x', 120, 'restic:test', null, null, [], $this->tmp . '/env');

        $summary = $this->service($emptyRepo)->migrate(['app_id' => self::APP_ID, 'to' => 'srv-b']);

        $this->assertSame(MigrationService::STATUS_DONE, $summary['status'], (string) ($summary['error'] ?? ''));
    }

    public function testTargetWithoutPullCapabilityIsRejected(): void
    {
        $this->servers_();
        $this->app('srv-a');
        $this->servers->update('srv-b', static function (array &$row): void {
            $row['capabilities'] = ['deploy'];
        });

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/migration_pull/');

        $this->service()->migrate(['app_id' => self::APP_ID, 'to' => 'srv-b']);
    }

    public function testDeployingAppIsRejectedAsBusy(): void
    {
        $this->servers_();
        $this->app('srv-a', ['status' => 'deploying']);

        $this->expectException(MigrationBusyException::class);
        $this->expectExceptionMessageMatches('/sedang deploying/');

        try {
            $this->service()->migrate(['app_id' => self::APP_ID, 'to' => 'srv-b']);
        } finally {
            $this->assertSame([], $this->sides['srv-a']->calls);
            $this->assertSame([], $this->sides['srv-b']->calls);
        }
    }

    public function testAppInMigrationStageIsRejectedAsBusy(): void
    {
        $this->servers_();
        $this->app('srv-a', ['status' => 'unknown', 'stage' => 'migration']);

        $this->expectException(MigrationBusyException::class);
        $this->expectExceptionMessageMatches('/stage=migration/');

        $this->service()->migrate(['app_id' => self::APP_ID, 'to' => 'srv-b']);
    }

    public function testConcurrentMigrationIsRejectedByPerAppLock(): void
    {
        $this->servers_();
        $this->app('srv-a');

        $lock = $this->lock();
        $handle = $lock->acquire(self::APP_ID);
        try {
            $this->expectException(MigrationBusyException::class);
            $this->expectExceptionMessageMatches('/sedang berjalan di proses lain/');
            $this->service()->migrate(['app_id' => self::APP_ID, 'to' => 'srv-b']);
        } finally {
            $lock->release($handle);
            $this->assertSame([], $this->sides['srv-a']->calls, 'lock busy: tidak ada efek samping');
            $this->assertSame([], $this->sides['srv-b']->calls);
        }

        // Lock sudah bebas ⇒ migrasi berikutnya boleh berjalan.
        $summary = $this->service()->migrate(['app_id' => self::APP_ID, 'to' => 'srv-b']);
        $this->assertSame(MigrationService::STATUS_DONE, $summary['status']);
    }

    public function testLockSetupFailureIsConfigurationErrorNotBusy(): void
    {
        $blocked = $this->tmp . '/bukan-direktori';
        file_put_contents($blocked, 'x');
        $lock = new MigrationLock($blocked);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Tidak bisa menyiapkan direktori lock/');

        $lock->acquire(self::APP_ID);
    }

    public function testLockOpenFailureIsConfigurationErrorNotBusy(): void
    {
        $lock = $this->lock();
        $path = $lock->lockPath(self::APP_ID);
        mkdir($path, 0777, true); // berkas lock berupa direktori ⇒ fopen('c') gagal

        try {
            $lock->acquire(self::APP_ID);
            $this->fail('lock yang tidak bisa dibuka harus melempar InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Tidak bisa membuka berkas lock', $e->getMessage());
        } finally {
            @rmdir($path);
        }
    }

    public function testLockIsReleasedAfterSuccessAndFailure(): void
    {
        $this->servers_();
        $this->app('srv-a');

        $this->service()->migrate(['app_id' => self::APP_ID, 'to' => 'srv-b']);
        $lock = $this->lock();
        $handle = $lock->acquire(self::APP_ID);
        $lock->release($handle);

        // Kegagalan setelah switch (rollback) juga wajib melepas lock.
        $this->sides['srv-c']->deployError = new RuntimeException('deploy gagal (uji lock)');
        $failed = $this->service()->migrate(['app_id' => self::APP_ID, 'to' => 'srv-c']);
        $this->assertSame(MigrationService::STATUS_ERROR, $failed['status']);
        $this->assertTrue($failed['rolled_back']);

        $handle = $lock->acquire(self::APP_ID);
        $lock->release($handle);
        $this->assertTrue(true, 'lock terlepas setelah migrasi sukses maupun gagal');
    }

    public function testDryRunDoesNotTouchStoreOrSides(): void
    {
        $this->servers_();
        $this->app('srv-a');

        $summary = $this->service()->migrate([
            'app_id' => self::APP_ID,
            'to' => 'srv-b',
            'dry_run' => true,
        ]);

        $this->assertSame(MigrationService::STATUS_PLANNED, $summary['status']);
        $this->assertSame('srv-a', $this->apps->find(self::APP_ID)['server_id']);
        $this->assertSame([], $this->sides['srv-a']->calls);
        $this->assertSame([], $this->sides['srv-b']->calls);
    }

    public function testMigrationIdsAreUniquePerRun(): void
    {
        $this->servers_();
        $this->app('srv-a');

        $first = $this->service()->migrate(['app_id' => self::APP_ID, 'to' => 'srv-b']);
        $second = $this->service()->migrate(['app_id' => self::APP_ID, 'to' => 'srv-c']);

        $this->assertSame(MigrationService::STATUS_DONE, $first['status']);
        $this->assertSame(MigrationService::STATUS_DONE, $second['status']);
        $this->assertNotSame($first['migration_id'], $second['migration_id']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $first['migration_id']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $second['migration_id']);
        $this->assertNotSame(
            $this->pullMigrationId($this->sides['srv-b']),
            $this->pullMigrationId($this->sides['srv-c'])
        );
    }

    public function testProvidedMigrationIdIsUsedAndQueuedRecordKeepsHistory(): void
    {
        $this->servers_();
        $this->app('srv-a');
        $migrationId = '0123456789abcdef';
        $this->log->create([
            'migration_id' => $migrationId,
            'status' => 'queued',
            'app_id' => self::APP_ID,
            'name' => 'demo',
            'from' => 'srv-a',
            'to' => 'srv-b',
            'include_data' => true,
            'created_at' => '2026-01-01T00:00:00+00:00',
            'steps' => [[
                'at' => '2026-01-01T00:00:00+00:00',
                'stage' => 'queued',
                'message' => 'Menunggu worker migrasi ...',
            ]],
            'snapshots' => ['volumes' => [], 'files' => []],
            'warnings' => [],
        ]);

        $summary = $this->service()->migrate([
            'app_id' => self::APP_ID,
            'to' => 'srv-b',
            'migration_id' => $migrationId,
        ]);

        $this->assertSame(MigrationService::STATUS_DONE, $summary['status'], (string) ($summary['error'] ?? ''));
        $this->assertSame($migrationId, $summary['migration_id']);

        $record = $this->log->read($migrationId);
        $this->assertSame('2026-01-01T00:00:00+00:00', $record['created_at'], 'created_at launcher dipertahankan');
        $stages = array_map(static fn (array $step): string => (string) $step['stage'], (array) $record['steps']);
        $this->assertSame('queued', $stages[0]);
        $this->assertContains('running', $stages, 'langkah queued tidak dihapus');
        $this->assertSame('done', $record['status']);
    }

    public function testSuccessfulMigrationRemapsBackupScopesToTarget(): void
    {
        $this->servers_();
        $this->app('srv-a');
        $this->sides['srv-a']->volumes = [['volume' => 'demo_data', 'snapshot' => '1a2b3c4d5e6f7890']];

        $path = $this->tmp . '/backup.sqlite';
        $selection = new BackupSelection($path);
        $selection->setScheduled('demo_data', true, 'u1', 'srv-a');
        $registry = new BackupRegistry($path);
        $registry->upsertMany([
            'demo_data' => [
                'project' => 'demo',
                'app_id' => self::APP_ID,
                'app_name' => 'demo',
                'strategy' => 'snapshot',
                'last_snapshot' => 'aaa',
            ],
        ], 'srv-a');

        $summary = $this->service(null, $selection, $registry)->migrate([
            'app_id' => self::APP_ID,
            'to' => 'srv-b',
        ]);

        $this->assertSame(MigrationService::STATUS_DONE, $summary['status'], (string) ($summary['error'] ?? ''));

        $freshSelection = new BackupSelection($path);
        $this->assertTrue($freshSelection->isScheduled('demo_data', 'srv-b'), 'seleksi pindah ke target');
        $this->assertFalse($freshSelection->isScheduled('demo_data', 'srv-a'), 'seleksi sumber dihapus');

        $read = (new BackupRegistry($path))->read();
        $this->assertArrayHasKey('srv-b::demo_data', $read);
        $this->assertSame('srv-b', $read['srv-b::demo_data']['server_id']);
        $this->assertArrayNotHasKey('srv-a::demo_data', $read);
    }

    public function testNoDataLeavesBackupScopesAtSourceAndWarns(): void
    {
        $this->servers_();
        $this->app('srv-a');

        $path = $this->tmp . '/backup.sqlite';
        $selection = new BackupSelection($path);
        $selection->setScheduled('demo_data', true, 'u1', 'srv-a');

        $summary = $this->service(null, $selection, new BackupRegistry($path))->migrate([
            'app_id' => self::APP_ID,
            'to' => 'srv-b',
            'include_data' => false,
        ]);

        $this->assertSame(MigrationService::STATUS_DONE, $summary['status'], (string) ($summary['error'] ?? ''));
        $this->assertContains(
            'Migrasi tanpa data: riwayat backup volume tetap di server sumber.',
            $summary['warnings']
        );

        $freshSelection = new BackupSelection($path);
        $this->assertTrue($freshSelection->isScheduled('demo_data', 'srv-a'));
        $this->assertFalse($freshSelection->isScheduled('demo_data', 'srv-b'));
    }

    public function testSuccessfulMigrationRebasesSubdomainFqdnToLabel(): void
    {
        $this->servers_(['srv-a' => 'web.appdata.id', 'srv-b' => 'tc.appdata.id']);
        $this->app('srv-a', [
            'subdomain' => 'wasender.web.appdata.id',
            'ssl_status' => 'active',
            'ssl_stage' => null,
            'ssl_message' => null,
            'ssl_error' => null,
            'ssl_expires_at' => '2027-01-01T00:00:00+00:00',
            'needs_ssl' => true,
            // Sertifikat bersifat host-local: slot custom domain utama & alias
            // ikut direset saat pindah server.
            'custom_domain' => 'wasender.cloudapp.web.id',
            'custom_ssl_status' => 'active',
            'custom_ssl_stage' => 'issued',
            'custom_ssl_expires_at' => '2027-01-01T00:00:00+00:00',
            'custom_needs_ssl' => true,
            'custom_domains' => [
                [
                    'domain' => 'wasender-alias.cloudapp.web.id',
                    'ssl_status' => 'active',
                    'ssl_stage' => 'issued',
                    'ssl_expires_at' => '2027-01-01T00:00:00+00:00',
                ],
            ],
        ]);
        $redirects = [];
        $redirector = static function (
            string $old,
            string $new,
            string $source,
            string $actor,
            bool $issueSsl,
            bool $secure = false
        ) use (&$redirects): array {
            $redirects[] = compact('old', 'new', 'source', 'actor', 'issueSsl', 'secure');

            return ['ok' => true, 'error' => '', 'id' => 'pd_0123456789ab'];
        };

        $summary = $this->service(null, null, null, $redirector)->migrate([
            'app_id' => self::APP_ID,
            'to' => 'srv-b',
        ]);

        $this->assertSame(MigrationService::STATUS_DONE, $summary['status'], (string) ($summary['error'] ?? ''));

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame('wasender', $stored['subdomain'], 'FQDN lama dinormalkan menjadi label');
        $this->assertSame('wasender.tc.appdata.id', app_subdomain_of($stored, new ServerResolver($this->servers)));
        $this->assertSame('disabled', $stored['ssl_status'], 'slot SSL subdomain di-reset');
        $this->assertNull($stored['ssl_stage']);
        $this->assertNull($stored['ssl_message']);
        $this->assertNull($stored['ssl_error']);
        $this->assertNull($stored['ssl_expires_at']);
        $this->assertFalse($stored['needs_ssl']);

        // Sertifikat tidak ikut pindah host ⇒ slot domain utama & alias juga
        // direset; domainnya sendiri TIDAK berubah.
        $this->assertSame('disabled', $stored['custom_ssl_status'], 'slot SSL domain utama di-reset');
        $this->assertNull($stored['custom_ssl_stage']);
        $this->assertNull($stored['custom_ssl_expires_at']);
        $this->assertFalse($stored['custom_needs_ssl']);
        $this->assertSame('wasender.cloudapp.web.id', $stored['custom_domain'], 'domain utama tidak diubah');

        $aliases = $stored['custom_domains'] ?? [];
        $this->assertCount(1, $aliases);
        $this->assertSame('wasender-alias.cloudapp.web.id', $aliases[0]['domain'] ?? null, 'domain alias tidak diubah');
        $this->assertSame('disabled', $aliases[0]['ssl_status'] ?? null, 'slot SSL alias di-reset');
        $this->assertNull($aliases[0]['ssl_stage'] ?? null);
        $this->assertNull($aliases[0]['ssl_expires_at'] ?? null);

        $this->assertCount(1, $redirects, 'redirect domain lama dibuat sekali');
    }

    public function testRedirectorReceivesOldAndNewEffectiveDomainsAfterRemovingSourceVhost(): void
    {
        $this->servers_(['srv-a' => 'web.appdata.id', 'srv-b' => 'tc.appdata.id']);
        $this->app('srv-a', [
            'subdomain' => 'wasender.web.appdata.id',
            'ssl_status' => 'active',
        ]);
        $redirects = [];
        $redirector = static function (
            string $old,
            string $new,
            string $source,
            string $actor,
            bool $issueSsl,
            bool $secure = false
        ) use (&$redirects): array {
            $redirects[] = compact('old', 'new', 'source', 'actor', 'issueSsl', 'secure');

            return ['ok' => true, 'error' => '', 'id' => 'pd_0123456789ab'];
        };

        $summary = $this->service(null, null, null, $redirector)->migrate([
            'app_id' => self::APP_ID,
            'to' => 'srv-b',
        ]);

        $this->assertSame(MigrationService::STATUS_DONE, $summary['status'], (string) ($summary['error'] ?? ''));
        $this->assertCount(1, $redirects);
        $this->assertSame('wasender.web.appdata.id', $redirects[0]['old']);
        $this->assertSame('wasender.tc.appdata.id', $redirects[0]['new']);
        $this->assertSame('srv-a', $redirects[0]['source']);
        $this->assertSame('migration:' . $summary['migration_id'], $redirects[0]['actor']);
        $this->assertTrue($redirects[0]['issueSsl'], 'SSL subdomain lama aktif ⇒ terbitkan SSL entri parkir');
        $this->assertTrue($redirects[0]['secure'], 'domain lama ber-SSL ⇒ redirect https');

        $stages = $this->sides['srv-a']->stages();
        $this->assertContains('removeVhost', $stages, 'vhost app lama di server sumber dihapus');

        // Dokumen yang dikirim ke sisi sumber masih dokumen PRA-switch.
        foreach ($this->sides['srv-a']->calls as $call) {
            if ($call[0] !== 'removeVhost') {
                continue;
            }
            $doc = is_array($call[1] ?? null) ? $call[1] : [];
            $this->assertSame('srv-a', $doc['server_id'] ?? null);
            $this->assertSame('wasender.web.appdata.id', $doc['subdomain'] ?? null);
        }
    }

    public function testFailedMigrationRollsBackSubdomainAndSkipsRedirect(): void
    {
        $this->servers_(['srv-a' => 'web.appdata.id', 'srv-b' => 'tc.appdata.id']);
        $this->app('srv-a', [
            'subdomain' => 'wasender.web.appdata.id',
            'ssl_status' => 'active',
            'needs_ssl' => true,
            'custom_domain' => 'wasender.cloudapp.web.id',
            'custom_ssl_status' => 'active',
            'custom_needs_ssl' => true,
            'custom_domains' => [
                ['domain' => 'wasender-alias.cloudapp.web.id', 'ssl_status' => 'active'],
            ],
        ]);
        $this->sides['srv-b']->deployError = new RuntimeException('deploy target gagal (uji domain)');
        $redirects = 0;
        $redirector = static function (
            string $old,
            string $new,
            string $source,
            string $actor,
            bool $issueSsl,
            bool $secure = false
        ) use (&$redirects): array {
            $redirects++;

            return ['ok' => true, 'error' => '', 'id' => 'pd_0123456789ab'];
        };

        $summary = $this->service(null, null, null, $redirector)->migrate([
            'app_id' => self::APP_ID,
            'to' => 'srv-b',
        ]);

        $this->assertSame(MigrationService::STATUS_ERROR, $summary['status']);
        $this->assertTrue($summary['rolled_back']);
        $this->assertSame(0, $redirects, 'migrasi gagal/rollback tidak membuat redirect');
        $this->assertNotContains('removeVhost', $this->sides['srv-a']->stages());

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame('wasender.web.appdata.id', $stored['subdomain'], 'rollback memulihkan FQDN lama');
        $this->assertSame('active', $stored['ssl_status']);
        $this->assertTrue($stored['needs_ssl']);
        $this->assertSame('active', $stored['custom_ssl_status'], 'rollback memulihkan status SSL domain utama');
        $this->assertTrue($stored['custom_needs_ssl']);
        $this->assertSame(
            'active',
            $stored['custom_domains'][0]['ssl_status'] ?? null,
            'rollback memulihkan status SSL alias'
        );
    }

    private function pullMigrationId(RecordingMigrationSide $side): string
    {
        foreach ($side->calls as $call) {
            if ($call[0] === 'pull') {
                return (string) $call[1];
            }
        }

        return '';
    }

    private function service(
        ?MigrationRepo $repo = null,
        ?BackupSelection $selection = null,
        ?BackupRegistry $registry = null,
        ?callable $redirector = null
    ): MigrationService {
        return new MigrationService(
            $this->apps,
            $this->servers,
            $this->log,
            $repo ?? $this->repo,
            null,
            static fn (array $app): MigrationSide => new RecordingMigrationSide(),
            function (array $server, array $app): MigrationSide {
                return $this->sides[(string) $server['id']] ?? new RecordingMigrationSide();
            },
            null,
            null,
            $selection,
            $registry,
            $redirector
        );
    }

    /**
     * @param array<string,string> $domains domain server per id (kosong = fallback APP_DOMAIN)
     */
    private function servers_(array $domains = []): void
    {
        foreach (['srv-a', 'srv-b', 'srv-c'] as $id) {
            $this->servers->create([
                'id' => $id,
                'name' => $id,
                'kind' => 'agent',
                'enabled' => true,
                'domain' => $domains[$id] ?? '',
                'base_url' => 'https://' . $id . '.test:8443',
                'token' => 'agt_uji_migration_123',
                'capabilities' => ['deploy', 'migration_push', 'migration_pull'],
                'agent_version' => '0.1.0',
                'min_control_plane_version' => '0.1.0',
            ]);
        }
    }

    private function app(string $serverId, array $overrides = []): array
    {
        return $this->apps->create(array_merge([
            'id' => self::APP_ID,
            'name' => 'demo',
            'server_id' => $serverId,
            'source' => 'compose',
            'compose_files' => ['docker-compose.yml'],
            'env' => ['APP_ENV' => 'prod'],
            'status' => 'running',
            'stage' => null,
            'containers' => [['name' => 'demo-web-1']],
            'deploy_history' => [],
            'host_ports' => [['service' => 'web', 'container' => 80, 'host' => 8080]],
        ], $overrides));
    }

    private function lock(): MigrationLock
    {
        return new MigrationLock($this->log->dir());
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
