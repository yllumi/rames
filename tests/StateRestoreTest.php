<?php
declare(strict_types=1);

namespace Tests;

use app\library\Relocate\StateBundle;
use app\library\Relocate\StateRestore;
use app\library\Relocate\StateRestic;
use app\library\Storage\AppStore;
use app\library\Storage\DbBackup;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Exception as PhpUnitException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Test {@see StateRestore} — preflight fail-fast, dry-run tanpa efek samping,
 * safety snapshot, ganti DB atomik, symlink certbot, merge `.env`, re-identitas
 * server lokal, dan reset state turunan app. Semua path di direktori temp:
 * `database/`, `apps/`, `runtime/`, dan `/etc/letsencrypt` nyata tidak disentuh.
 */
class StateRestoreTest extends TestCase
{
    private string $tmp;

    private string $bundle;

    private string $passwordFile;

    /** @var array<int,array<int,string>> */
    private array $calls = [];

    private string $targetBase;

    private string $targetSqlite;

    private string $targetDatabasePath;

    private string $targetBranding;

    private string $targetParked;

    private string $targetApps;

    private string $targetLetsencrypt;

    private string $targetRuntime;

    private string $targetDotenv;

    private string $targetStateDir;

    private string $targetDbBackup;

    private string $targetNginx;

    /** @var array<string,string> berkas tambahan di staging (decoy/ambigu) */
    private array $extraStagingFiles = [];

    /** Subdirektori staging tempat bundle diletakkan ('' = root target). */
    private string $stagingSubdir = '';

    /** Override `state_dir` (mis. `STATE_BACKUP_DIR` kustom). */
    private ?string $stateDirOverride = null;

    protected function setUp(): void
    {
        SqliteDatabase::reset();

        $this->tmp = sys_get_temp_dir() . '/staterestore_' . bin2hex(random_bytes(4));
        $this->bundle = $this->tmp . '/bundle-src';
        $this->passwordFile = $this->tmp . '/restic/state-password';

        $this->targetBase = $this->tmp . '/newbase';
        $this->targetSqlite = $this->tmp . '/newdb/rames.sqlite';
        $this->targetDatabasePath = $this->tmp . '/newdb/data';
        $this->targetBranding = $this->tmp . '/newdb/branding';
        $this->targetParked = $this->tmp . '/newdb/parked';
        $this->targetApps = $this->tmp . '/newbase/apps';
        $this->targetLetsencrypt = $this->tmp . '/etc/letsencrypt';
        $this->targetRuntime = $this->tmp . '/newbase/runtime';
        $this->targetDotenv = $this->targetBase . '/.env';
        $this->targetStateDir = $this->targetRuntime . '/state-backup';
        $this->targetDbBackup = $this->tmp . '/newdb/backup';
        $this->targetNginx = $this->tmp . '/nginx';

        foreach ([
            dirname($this->passwordFile),
            $this->tmp . '/newdb',
            $this->targetBase,
            $this->targetApps,
            $this->targetLetsencrypt,
            $this->targetRuntime,
            $this->targetDbBackup,
            $this->targetNginx . '/sites-available',
            $this->targetNginx . '/sites-enabled',
        ] as $dir) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($this->passwordFile, 'state-passphrase');
        chmod($this->passwordFile, 0600);

        // DbBackup menulis state ke `runtime/db-backup/state.json` global —
        // arahkan ke temp agar `runtime/` repo tidak tersentuh.
        putenv('RAMES_DB_BACKUP_STATE=' . $this->targetRuntime . '/db-backup/state.json');

        $this->buildBundle();
    }

    protected function tearDown(): void
    {
        putenv('RAMES_DB_BACKUP_STATE');
        SqliteDatabase::reset();
        self::removeTree($this->tmp);
    }

    // ==================================================================
    // Dry-run
    // ==================================================================

    public function testDryRunBuildsPlanWithoutWritingAnything(): void
    {
        $this->seedTargetDatabase();
        $beforeDb = (string) hash_file('sha256', $this->targetSqlite);
        $beforeEnv = 'APP_DOMAIN=new.example' . "\n";
        file_put_contents($this->targetDotenv, $beforeEnv);

        $summary = $this->restore()->restore([
            'snapshot' => 'latest',
            'force' => true,
            'letsencrypt' => true,
            'dotenv' => 'merge',
            'dry_run' => true,
        ]);

        $this->assertTrue($summary['dry_run']);
        $this->assertSame('a1b2c3d4e5f6', $summary['snapshot']);
        $this->assertGreaterThan(0, $summary['files']);
        $this->assertContains('data/env/demo.env', $summary['paths']);
        $this->assertContains('etc/letsencrypt/live/example.test/fullchain.pem', $summary['paths']);
        $this->assertContains('AWS_ACCESS_KEY_ID', $summary['dotenv_added']);
        $this->assertNotNull($summary['safety_snapshot_dir'], 'rencana safety snapshot dilaporkan');

        // Nol berkas tujuan berubah.
        $this->assertSame($beforeDb, (string) hash_file('sha256', $this->targetSqlite));
        $this->assertSame($beforeEnv, (string) file_get_contents($this->targetDotenv));
        $this->assertSame([], glob($this->targetLetsencrypt . '/*') ?: []);
        $this->assertFileDoesNotExist($this->targetBase . '/.env.restored');
        $this->assertFileDoesNotExist($this->targetStateDir . '/restore-status.json');
        $this->assertSame([], glob($this->targetDbBackup . '/pre-restore-*') ?: [], 'safety snapshot tidak dibuat saat dry-run');
    }

    // ==================================================================
    // Konflik DB tujuan & safety snapshot
    // ==================================================================

    public function testRefusesToOverwriteNonEmptyDatabaseWithoutForce(): void
    {
        $this->seedTargetDatabase();
        $before = (string) hash_file('sha256', $this->targetSqlite);

        try {
            $this->restore()->restore(['snapshot' => 'latest']);
            $this->fail('Restore harus menolak DB tujuan yang sudah berisi tanpa --force.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('--force', $e->getMessage());
        }

        $this->assertSame($before, (string) hash_file('sha256', $this->targetSqlite));
        $this->assertSame([], glob($this->targetDbBackup . '/pre-restore-*') ?: []);
    }

    public function testForceCreatesSafetySnapshotBeforeReplacingDatabase(): void
    {
        $this->seedTargetDatabase();

        $summary = $this->restore()->restore(['snapshot' => 'latest', 'force' => true]);

        $safety = $summary['safety_snapshot'];
        $this->assertIsString($safety);
        $this->assertFileExists($safety);
        $state = (new DbBackup($this->targetSqlite, $this->targetDbBackup))->state();
        $this->assertSame('pre-relocate-restore', $state['last_reason']);

        $apps = new AppStore($this->targetSqlite);
        $this->assertNull($apps->findByName('old-server-app'), 'DB lama diganti hasil restore');
        $this->assertNotNull($apps->findByName('demo-bundle'), 'app bundle ada di DB baru');
        $this->assertSame(2, $summary['apps_reset']);
    }

    // ==================================================================
    // Verifikasi bundle
    // ==================================================================

    public function testSha256MismatchAbortsBeforeOverwritingDatabase(): void
    {
        $this->seedTargetDatabase();
        $before = (string) hash_file('sha256', $this->targetSqlite);

        $manifest = $this->bundleManifest();
        $manifest['files'][0]['sha256'] = str_repeat('0', 64);
        $this->writeBundleManifest($manifest);

        try {
            $this->restore()->restore(['snapshot' => 'latest', 'force' => true]);
            $this->fail('Checksum yang tidak cocok harus membatalkan restore.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Checksum', $e->getMessage());
        }

        $this->assertSame($before, (string) hash_file('sha256', $this->targetSqlite));
        $this->assertFileDoesNotExist($this->targetDotenv);
    }

    public function testCorruptedDatabaseAbortsBeforeOverwriting(): void
    {
        $this->seedTargetDatabase();
        $before = (string) hash_file('sha256', $this->targetSqlite);

        $dbPath = $this->bundle . '/db/rames.sqlite';
        file_put_contents($dbPath, 'bukan sqlite yang sah');
        $manifest = $this->bundleManifest();
        foreach ($manifest['files'] as &$file) {
            if (($file['path'] ?? '') === 'db/rames.sqlite') {
                $file['sha256'] = hash_file('sha256', $dbPath);
                $file['bytes'] = (int) filesize($dbPath);
            }
        }
        unset($file);
        $this->writeBundleManifest($manifest);

        try {
            $this->restore()->restore(['snapshot' => 'latest', 'force' => true]);
            $this->fail('DB bundle rusak harus membatalkan restore.');
        } catch (InvalidArgumentException $e) {
            $this->assertMatchesRegularExpression('/integrity_check|basis data bundle/i', $e->getMessage());
        }

        $this->assertSame($before, (string) hash_file('sha256', $this->targetSqlite));
    }

    public function testWorkerAliveRefusesRestore(): void
    {
        $this->seedTargetDatabase();

        $proc = proc_open(['sleep', '60'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertIsResource($proc);
        $status = proc_get_status($proc);
        $pid = (int) $status['pid'];
        file_put_contents($this->targetRuntime . '/webman.pid', (string) $pid);

        try {
            $this->restore()->restore(['snapshot' => 'latest', 'force' => true]);
            $this->fail('Worker hidup harus menolak restore.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('docker compose stop webman', $e->getMessage());
        } finally {
            if (function_exists('posix_kill')) {
                @posix_kill($pid, SIGKILL);
            }
            @proc_terminate($proc);
            @proc_close($proc);
        }
    }

    public function testSymlinkEscapeInManifestIsRejected(): void
    {
        $manifest = $this->bundleManifest();
        foreach ($manifest['files'] as &$file) {
            if (($file['type'] ?? '') === 'symlink') {
                $file['target'] = '../../../../../../etc/passwd';
            }
        }
        unset($file);
        $this->writeBundleManifest($manifest);

        $this->expectException(InvalidArgumentException::class);
        $this->restore()->restore(['snapshot' => 'latest', 'force' => true]);
    }

    public function testPathTraversalInManifestIsRejected(): void
    {
        $manifest = $this->bundleManifest();
        $manifest['files'][] = ['path' => '../../evil', 'bytes' => 1, 'sha256' => str_repeat('a', 64)];
        $this->writeBundleManifest($manifest);

        $this->expectException(InvalidArgumentException::class);
        $this->restore()->restore(['snapshot' => 'latest', 'force' => true]);
    }

    // ==================================================================
    // Terapkan
    // ==================================================================

    public function testSymlinkIsRecreatedWithIdenticalRelativeTarget(): void
    {
        $summary = $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => true]);

        $this->assertTrue($summary['letsencrypt']);
        $link = $this->targetLetsencrypt . '/live/example.test/fullchain.pem';
        $this->assertTrue(is_link($link));
        $this->assertSame('../../archive/example.test/fullchain1.pem', readlink($link));
        $this->assertFileExists($this->targetLetsencrypt . '/archive/example.test/fullchain1.pem');
        $this->assertFileExists($this->targetLetsencrypt . '/renewal/example.test.conf');
    }

    public function testRepeatedRestoreReplacesExistingSymlinkIdentically(): void
    {
        $first = $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => true]);
        $this->assertSame('a1b2c3d4e5f6', $first['snapshot']);

        // Restore kedua: DB tujuan sudah berisi ⇒ wajib --force; symlink lama
        // (symlink→symlink) diganti tanpa error.
        $second = $this->restore()->restore(['snapshot' => 'latest', 'force' => true, 'letsencrypt' => true]);
        $this->assertSame('a1b2c3d4e5f6', $second['snapshot']);
        $link = $this->targetLetsencrypt . '/live/example.test/fullchain.pem';
        $this->assertTrue(is_link($link));
        $this->assertSame('../../archive/example.test/fullchain1.pem', readlink($link));
    }

    public function testRegularFileAtSymlinkDestinationIsRefusedBeforeWriting(): void
    {
        $link = $this->targetLetsencrypt . '/live/example.test/fullchain.pem';
        mkdir(dirname($link), 0777, true);
        file_put_contents($link, 'bukan symlink');

        try {
            $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => true]);
            $this->fail('Berkas biasa di posisi symlink harus menolak restore sebelum menulis.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('symlink', $e->getMessage());
        }

        $this->assertSame('bukan symlink', (string) file_get_contents($link));
        $this->assertFileDoesNotExist($this->targetSqlite, 'DB tidak boleh ditulis saat preflight gagal');
    }

    public function testNoLetsencryptLeavesCertificatePathUntouched(): void
    {
        $summary = $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $this->assertFalse($summary['letsencrypt']);
        $this->assertSame([], glob($this->targetLetsencrypt . '/*') ?: []);
        $this->assertDirectoryDoesNotExist($this->targetLetsencrypt . '/live');
    }

    public function testSecretFileModesArePreserved(): void
    {
        $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $this->assertSame(0600, fileperms($this->targetDatabasePath . '/env/demo.env') & 0777);
        $this->assertSame(0600, fileperms($this->targetDatabasePath . '/keys/deploy_key') & 0777);
        $this->assertSame(0600, fileperms($this->targetDatabasePath . '/restic/password') & 0777);
        $this->assertSame('APP_SECRET=from-bundle', file_get_contents($this->targetDatabasePath . '/env/demo.env'));
    }

    public function testDotenvMergeOnlyAddsMissingSecretKeys(): void
    {
        file_put_contents(
            $this->targetDotenv,
            "APP_DOMAIN=new.example\nSESSION_SECRET=existing-secret\n"
        );
        chmod($this->targetDotenv, 0644);

        $summary = $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $env = (string) file_get_contents($this->targetDotenv);
        $this->assertStringContainsString('APP_DOMAIN=new.example', $env, 'APP_DOMAIN tidak boleh ditimpa');
        $this->assertStringContainsString('SESSION_SECRET=existing-secret', $env, 'kunci yang sudah ada tidak ditimpa');
        $this->assertStringContainsString('AWS_ACCESS_KEY_ID=AKIAEXAMPLE', $env);
        $this->assertStringContainsString('SMTP_HOST=smtp.example', $env);
        $this->assertStringNotContainsString('RANDOM_KEY', $env, 'kunci di luar allowlist tidak masuk');
        $this->assertStringNotContainsString('evil.example', $env);
        $this->assertSame(0600, fileperms($this->targetDotenv) & 0777);

        $this->assertContains('AWS_ACCESS_KEY_ID', $summary['dotenv_added']);
        $review = $this->targetBase . '/.env.restored';
        $this->assertFileExists($review);
        $this->assertSame(0600, fileperms($review) & 0777);
        $this->assertSame($env, (string) file_get_contents($review));
    }

    public function testDotenvNoneSkipsMerge(): void
    {
        file_put_contents($this->targetDotenv, "APP_DOMAIN=new.example\n");
        $summary = $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false, 'dotenv' => 'none']);

        $this->assertSame('none', $summary['dotenv']);
        $this->assertSame("APP_DOMAIN=new.example\n", (string) file_get_contents($this->targetDotenv));
        $this->assertFileDoesNotExist($this->targetBase . '/.env.restored');
        $this->assertContains('etc/dashboard.env di bundle dilewati (--dotenv=none).', $summary['warnings']);
    }

    public function testLocalServerIsReidentifiedFromNewConfig(): void
    {
        $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $server = (new ServerStore($this->targetSqlite))->find('local');
        $this->assertIsArray($server);
        $this->assertSame('local', $server['id']);
        $this->assertSame('local', $server['kind']);
        $this->assertSame('new-host', $server['name']);
        $this->assertSame('new.example', $server['domain']);
        $this->assertSame(['start' => 31000, 'end' => 31999], $server['port_range']);
    }

    public function testAppStateIsResetButHistoryServerAndDomainsAreKept(): void
    {
        $summary = $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $apps = new AppStore($this->targetSqlite);
        $local = $apps->findByName('demo-bundle');
        $agent = $apps->findByName('agent-app');
        $this->assertIsArray($local);
        $this->assertIsArray($agent);
        $this->assertSame(2, $summary['apps_reset']);

        foreach ([$local, $agent] as $app) {
            $this->assertSame('unknown', $app['status']);
            $this->assertSame('restored', $app['stage']);
            $this->assertSame([], $app['containers']);
            $this->assertArrayNotHasKey('host_ports', $app);
            $this->assertSame('unknown', $app['ssl_status']);
            $this->assertArrayNotHasKey('ssl_error', $app);
            $this->assertCount(2, $app['deploy_history'], 'history lama dipertahankan + entri restore');
            $this->assertSame('restore', $app['deploy_history'][1]['action']);
            $this->assertSame('info', $app['deploy_history'][1]['status']);
        }
        $this->assertSame('local', $local['server_id']);
        $this->assertSame('srv-agent-1', $agent['server_id'], 'server_id tidak boleh berubah');
        $this->assertSame('demo', $local['subdomain'], 'metadata domain tidak berubah');
    }

    public function testRestoreStatusFileIsWrittenWithoutSecrets(): void
    {
        $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $path = $this->targetStateDir . '/restore-status.json';
        $this->assertFileExists($path);
        $raw = (string) file_get_contents($path);
        $data = json_decode($raw, true);
        $this->assertIsArray($data);
        $this->assertSame('ok', $data['status']);
        $this->assertSame('a1b2c3d4e5f6', $data['snapshot']);

        foreach (['from-bundle', 'AKIAEXAMPLE', 'PRIVATE-KEY-MATERIAL', 'existing-secret', 'state-passphrase'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
    }

    public function testRuntimeCachesAreClearedButBackupsAreKept(): void
    {
        foreach (['agent-tls', 'agent-jobs', 'terminal', 'adminer-helper', 'adminer-proxy', 'files-transfer', 'sessions', 'backup', 'db-backup'] as $dir) {
            mkdir($this->targetRuntime . '/' . $dir, 0777, true);
            file_put_contents($this->targetRuntime . '/' . $dir . '/stale.txt', 'stale');
        }

        $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        foreach (['agent-tls', 'agent-jobs', 'terminal', 'adminer-helper', 'adminer-proxy', 'files-transfer', 'sessions'] as $dir) {
            $this->assertFileDoesNotExist($this->targetRuntime . '/' . $dir . '/stale.txt', $dir . ' harus dibersihkan');
        }
        foreach (['backup', 'db-backup'] as $dir) {
            $this->assertFileExists($this->targetRuntime . '/' . $dir . '/stale.txt', $dir . ' tidak boleh dihapus');
        }
    }

    public function testUnknownSnapshotRefIsRejectedBeforeSpawnRestore(): void
    {
        $this->calls = [];

        try {
            $this->restore()->restore(['snapshot' => 'ffffffff', 'force' => true]);
            $this->fail('Snapshot tak dikenal harus ditolak.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('tidak ditemukan', $e->getMessage());
        }

        $commands = array_map(static fn (array $argv): string => implode(' ', $argv), $this->calls);
        foreach ($commands as $command) {
            $this->assertStringNotContainsString('restore ', $command, 'tidak ada spawn restic restore');
        }
    }

    public function testInvalidSnapshotRefIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->restore()->restore(['snapshot' => '../../etc/passwd']);
    }

    public function testInvalidDotenvModeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->restore()->restore(['dotenv' => 'overwrite']);
    }

    // ==================================================================
    // Kolisi berkas rahasia (passphrase repo volume, env, keys)
    // ==================================================================

    public function testVolumePassphraseOfTargetIsKeptAndBundleVersionWrittenAsRestored(): void
    {
        mkdir($this->targetDatabasePath . '/restic', 0777, true);
        $passphrase = $this->targetDatabasePath . '/restic/password';
        file_put_contents($passphrase, 'VOLUME-PASSPHRASE-MILIK-C');
        chmod($passphrase, 0600);

        $summary = $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $this->assertSame('VOLUME-PASSPHRASE-MILIK-C', (string) file_get_contents($passphrase), 'passphrase C tidak boleh ditimpa');
        $review = $passphrase . '.restored';
        $this->assertFileExists($review);
        $this->assertSame('volume-restic-passphrase', (string) file_get_contents($review));
        $this->assertSame(0600, fileperms($review) & 0777);
        $this->assertStringContainsString('password.restored', implode("\n", (array) $summary['warnings']));
    }

    public function testVolumePassphraseIsBackedUpAndReplacedWithForce(): void
    {
        mkdir($this->targetDatabasePath . '/restic', 0777, true);
        $passphrase = $this->targetDatabasePath . '/restic/password';
        file_put_contents($passphrase, 'VOLUME-PASSPHRASE-MILIK-C');
        chmod($passphrase, 0600);

        $summary = $this->restore()->restore(['snapshot' => 'latest', 'force' => true, 'letsencrypt' => false]);

        $this->assertSame('volume-restic-passphrase', (string) file_get_contents($passphrase));
        $backup = $passphrase . '.bak';
        $this->assertFileExists($backup);
        $this->assertSame('VOLUME-PASSPHRASE-MILIK-C', (string) file_get_contents($backup));
        $this->assertSame(0600, fileperms($backup) & 0777);
        $this->assertSame([], glob($passphrase . '.bak.*') ?: [], 'nama backup tetap (tanpa hex)');
        $this->assertStringContainsString('ditimpa (--force)', implode("\n", (array) $summary['warnings']));
        $this->assertFileDoesNotExist($passphrase . '.restored');
    }

    public function testEnvAndKeyCollisionsAreNotOverwrittenWithoutForce(): void
    {
        mkdir($this->targetDatabasePath . '/env', 0777, true);
        mkdir($this->targetDatabasePath . '/keys', 0777, true);
        file_put_contents($this->targetDatabasePath . '/env/demo.env', 'APP_SECRET=existing-c');
        chmod($this->targetDatabasePath . '/env/demo.env', 0600);
        file_put_contents($this->targetDatabasePath . '/keys/deploy_key', 'KEY-MILIK-C');
        chmod($this->targetDatabasePath . '/keys/deploy_key', 0600);

        $summary = $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $this->assertSame('APP_SECRET=existing-c', (string) file_get_contents($this->targetDatabasePath . '/env/demo.env'));
        $this->assertSame('KEY-MILIK-C', (string) file_get_contents($this->targetDatabasePath . '/keys/deploy_key'));
        $this->assertSame('APP_SECRET=from-bundle', (string) file_get_contents($this->targetDatabasePath . '/env/demo.env.restored'));
        $this->assertSame('PRIVATE-KEY-MATERIAL', (string) file_get_contents($this->targetDatabasePath . '/keys/deploy_key.restored'));
        $warnings = implode("\n", (array) $summary['warnings']);
        $this->assertStringContainsString('demo.env.restored', $warnings);
        $this->assertStringContainsString('deploy_key.restored', $warnings);
    }

    public function testIdenticalSecretFilesAreLeftUntouched(): void
    {
        mkdir($this->targetDatabasePath . '/env', 0777, true);
        file_put_contents($this->targetDatabasePath . '/env/demo.env', 'APP_SECRET=from-bundle');
        chmod($this->targetDatabasePath . '/env/demo.env', 0600);

        $summary = $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $this->assertFileDoesNotExist($this->targetDatabasePath . '/env/demo.env.restored');
        $this->assertStringNotContainsString('demo.env target dipertahankan', implode("\n", (array) $summary['warnings']));
    }

    // ==================================================================
    // Gate Let's Encrypt
    // ==================================================================

    public function testNonEmptyLetsencryptDirectoryIsRefusedWithoutForce(): void
    {
        file_put_contents($this->targetLetsencrypt . '/keep.pem', 'CERT-LAMA');

        try {
            $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => true]);
            $this->fail('Direktori Let\'s Encrypt berisi harus menolak restore tanpa --force.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('--force', $e->getMessage());
        }

        $this->assertSame('CERT-LAMA', (string) file_get_contents($this->targetLetsencrypt . '/keep.pem'));
        $this->assertFileDoesNotExist($this->targetSqlite, 'tidak ada efek samping sebelum penolakan');
    }

    public function testNonEmptyLetsencryptDirectoryIsReplacedWithForceAndWarning(): void
    {
        file_put_contents($this->targetLetsencrypt . '/keep.pem', 'CERT-LAMA');

        $summary = $this->restore()->restore(['snapshot' => 'latest', 'force' => true, 'letsencrypt' => true]);

        $this->assertTrue($summary['letsencrypt']);
        $this->assertTrue(is_link($this->targetLetsencrypt . '/live/example.test/fullchain.pem'));
        $this->assertStringContainsString('ditimpa (--force)', implode("\n", (array) $summary['warnings']));
    }

    // ==================================================================
    // Urutan apply & status kegagalan
    // ==================================================================

    public function testCopyFailureLeavesOldDatabaseAndWritesErrorStatus(): void
    {
        $this->seedTargetDatabase();
        $before = (string) hash_file('sha256', $this->targetSqlite);
        // `database/env` sebagai berkas biasa ⇒ pembuatan direktori gagal
        // setelah safety snapshot, sebelum DB diganti.
        mkdir($this->targetDatabasePath, 0777, true);
        file_put_contents($this->targetDatabasePath . '/env', 'bukan direktori');

        $this->assertThrowsRuntime(
            fn () => $this->restore()->restore(['snapshot' => 'latest', 'force' => true, 'letsencrypt' => false])
        );

        $this->assertSame($before, (string) hash_file('sha256', $this->targetSqlite), 'DB lama harus utuh');

        $statusFile = $this->targetStateDir . '/restore-status.json';
        $this->assertFileExists($statusFile);
        $status = json_decode((string) file_get_contents($statusFile), true);
        $this->assertIsArray($status);
        $this->assertSame('error', $status['status']);
        $this->assertSame('a1b2c3d4e5f6', $status['snapshot']);
        $this->assertNotSame('', (string) $status['error']);
        $this->assertNotEmpty(glob($this->targetDbBackup . '/rames-*.sqlite') ?: [], 'safety snapshot tetap dibuat');
    }

    // ==================================================================
    // Heuristik bundle root
    // ==================================================================

    public function testDecoyManifestOutsideStagingLayoutDoesNotWin(): void
    {
        $this->extraStagingFiles = [
            'decoy/manifest.json' => '{"bundle_version":1}',
        ];

        $summary = $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $this->assertSame('a1b2c3d4e5f6', $summary['snapshot']);
        $this->assertSame('demo-bundle', (string) (new AppStore($this->targetSqlite))->findByName('demo-bundle')['name']);
    }

    public function testRootManifestWinsOverStagingCandidate(): void
    {
        // Bundle asli di root target; decoy di path staging berpola tidak menang.
        $this->extraStagingFiles = [
            'decoy/staging/20260102030405-abcd/manifest.json' => '{"bundle_version":1}',
        ];

        $summary = $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $this->assertSame('a1b2c3d4e5f6', $summary['snapshot']);
        $this->assertNotNull((new AppStore($this->targetSqlite))->findByName('demo-bundle'));
    }

    public function testDerivedStateDirBundleWinsOverDecoyInGenericStaging(): void
    {
        $this->stateDirOverride = $this->tmp . '/custom-state';
        $base = ltrim($this->stateDirOverride, '/');
        $this->stagingSubdir = $base . '/staging/20261210073000-abcdef';
        $this->extraStagingFiles = [
            'decoy/staging/20260102030405-abcd/manifest.json' => '{"bundle_version":1}',
        ];

        $summary = $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $this->assertSame('a1b2c3d4e5f6', $summary['snapshot']);
        $this->assertNotNull((new AppStore($this->targetSqlite))->findByName('demo-bundle'), 'bundle asli dipilih');
    }

    public function testTwoCandidatesInStateBackupDirAreRejectedAsAmbiguous(): void
    {
        $this->stateDirOverride = $this->tmp . '/custom-state';
        $base = ltrim($this->stateDirOverride, '/');
        $this->stagingSubdir = $base . '/staging/20261210073000-abcdef';
        $this->extraStagingFiles = [
            $base . '/staging/20261210073001-bbbbbb/manifest.json' => '{"bundle_version":1}',
        ];

        $this->assertThrowsRuntime(
            fn () => $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]),
            ['ambigu', 'custom-state/staging']
        );
    }

    public function testTwoCandidatesInGenericStagingAreRejectedAsAmbiguous(): void
    {
        // Tanpa kandidat turunan: dua path umum staging = ambigu.
        $this->stagingSubdir = 'home/rames/other/staging/20260102030405-abcdef';
        $this->extraStagingFiles = [
            'home/rames/another/staging/20260102030406-bbbbbb/manifest.json' => '{"bundle_version":1}',
        ];

        $this->assertThrowsRuntime(
            fn () => $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]),
            ['ambigu']
        );
    }

    // ==================================================================
    // deploy_history & versi aktif
    // ==================================================================

    public function testRestoreEntryIsNotTreatedAsActiveDeploy(): void
    {
        $manifest = $this->bundleManifest();
        $manifest['git_commit'] = 'deadbeefcafe1234';
        $this->writeBundleManifest($manifest);

        $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $app = (new AppStore($this->targetSqlite))->findByName('demo-bundle');
        $this->assertIsArray($app);
        $entry = $app['deploy_history'][count($app['deploy_history']) - 1];
        $this->assertSame('restore', $entry['action']);
        $this->assertSame('info', $entry['status'], 'restore bukan status deploy aktif');
        $this->assertSame('deadbeefcafe1234', $entry['sha']);
        $this->assertSame('deadbee', $entry['short']);

        // Tiru AppControllerBase::resolveActiveSha(): status success/restored saja.
        $active = '';
        foreach (array_reverse($app['deploy_history']) as $h) {
            if (in_array(($h['status'] ?? ''), ['success', 'restored'], true)) {
                $active = (string) ($h['sha'] ?? '');
                break;
            }
        }
        $this->assertSame('abc1234', $active, 'versi aktif tetap deploy sukses terakhir, bukan entri restore');
    }

    // ==================================================================
    // STATE_BACKUP_DIR kustom & jejak status preflight
    // ==================================================================

    public function testCustomStateBackupDirBundleIsAccepted(): void
    {
        $this->stateDirOverride = $this->tmp . '/custom-state';
        $this->stagingSubdir = ltrim($this->stateDirOverride, '/')
            . '/staging/20261210073000-abcdef';

        $summary = $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);

        $this->assertSame('a1b2c3d4e5f6', $summary['snapshot']);
        $this->assertNotNull((new AppStore($this->targetSqlite))->findByName('demo-bundle'));
    }

    public function testPreflightRejectionWritesErrorStatus(): void
    {
        $this->seedTargetDatabase();
        $before = (string) hash_file('sha256', $this->targetSqlite);

        try {
            $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false]);
            $this->fail('DB tujuan berisi harus ditolak tanpa --force.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('--force', $e->getMessage());
        }

        $this->assertSame($before, (string) hash_file('sha256', $this->targetSqlite));

        $statusFile = $this->targetStateDir . '/restore-status.json';
        $this->assertFileExists($statusFile);
        $status = json_decode((string) file_get_contents($statusFile), true);
        $this->assertIsArray($status);
        $this->assertSame('error', $status['status']);
        $this->assertSame('a1b2c3d4e5f6', $status['snapshot']);
        $this->assertStringContainsString('--force', (string) $status['error']);
    }

    public function testDryRunPreflightRejectionWritesNoStatus(): void
    {
        $this->seedTargetDatabase();

        try {
            $this->restore()->restore(['snapshot' => 'latest', 'letsencrypt' => false, 'dry_run' => true]);
            $this->fail('DB tujuan berisi harus ditolak tanpa --force (dry-run pun fail-fast).');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('--force', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->targetStateDir, 'dry-run tidak menulis status');
    }

    public function testRepositoryConfigFailureDoesNotCreateStatusDir(): void
    {
        $restic = new StateRestic('', $this->passwordFile, 120, static function (): array {
            return ['exit' => 0, 'stdout' => '', 'stderr' => ''];
        });

        try {
            $this->restoreWith($restic)->restore(['snapshot' => 'latest', 'force' => true]);
            $this->fail('Repo belum dikonfigurasi harus ditolak.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('RESTIC_STATE_REPOSITORY', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->targetStateDir, 'kegagalan konfigurasi repo tidak membuat direktori status');
    }

    // ==================================================================
    // Fixture & helper
    // ==================================================================

    private function buildBundle(): void
    {
        $dirs = [
            $this->bundle . '/db',
            $this->bundle . '/data/env',
            $this->bundle . '/data/keys',
            $this->bundle . '/data/parked/pd_1',
            $this->bundle . '/data/branding',
            $this->bundle . '/data/restic',
            $this->bundle . '/etc/letsencrypt/live/example.test',
            $this->bundle . '/etc/letsencrypt/archive/example.test',
            $this->bundle . '/etc/letsencrypt/renewal',
        ];
        foreach ($dirs as $dir) {
            mkdir($dir, 0777, true);
        }

        // DB sumber (server lama) dibangun lewat store asli lalu di-snapshot.
        $sourceDb = $this->tmp . '/source/rames.sqlite';
        mkdir(dirname($sourceDb), 0777, true);
        $apps = new AppStore($sourceDb);
        $apps->create([
            'id' => 'app-local-1',
            'name' => 'demo-bundle',
            'server_id' => 'local',
            'subdomain' => 'demo',
            'primary_service' => 'web',
            'primary_port' => 8080,
            'status' => 'running',
            'stage' => 'deployed',
            'message' => 'live di server lama',
            'containers' => [['service_name' => 'web', 'host_port' => 30500, 'internal_port' => 8080]],
            'host_ports' => [['service' => 'web', 'container' => 8080, 'host' => 30500]],
            'ssl_status' => 'active',
            'ssl_stage' => 'done',
            'ssl_message' => 'cert aktif',
            'ssl_error' => null,
            'ssl_expires_at' => '2027-01-01T00:00:00+00:00',
            'deploy_history' => [[
                'sha' => 'abc1234',
                'short' => 'abc1234',
                'action' => 'deploy',
                'status' => 'success',
                'message' => 'deploy lama',
                'created_at' => '2026-01-01T00:00:00+00:00',
            ]],
        ]);
        $apps->create([
            'id' => 'app-agent-1',
            'name' => 'agent-app',
            'server_id' => 'srv-agent-1',
            'status' => 'running',
            'containers' => [['service_name' => 'web', 'host_port' => 30600, 'internal_port' => 3000]],
            'host_ports' => [['service' => 'web', 'container' => 3000, 'host' => 30600]],
            'deploy_history' => [[
                'sha' => '',
                'short' => '',
                'action' => 'deploy',
                'status' => 'success',
                'message' => 'deploy lama',
                'created_at' => '2026-01-01T00:00:00+00:00',
            ]],
        ]);
        (new ServerStore($sourceDb))->update('local', static function (array &$server): void {
            $server['name'] = 'old-host';
            $server['domain'] = 'old.example';
            $server['port_range'] = ['start' => 30000, 'end' => 30999];
        });
        (new SqliteDatabase($sourceDb))->snapshot($this->bundle . '/db/rames.sqlite');
        chmod($this->bundle . '/db/rames.sqlite', 0640);

        file_put_contents($this->bundle . '/data/env/demo.env', 'APP_SECRET=from-bundle');
        chmod($this->bundle . '/data/env/demo.env', 0600);
        file_put_contents($this->bundle . '/data/keys/deploy_key', 'PRIVATE-KEY-MATERIAL');
        chmod($this->bundle . '/data/keys/deploy_key', 0600);
        file_put_contents($this->bundle . '/data/parked/pd_1/index.html', '<h1>parked</h1>');
        file_put_contents($this->bundle . '/data/branding/logo.png', 'PNG');
        file_put_contents($this->bundle . '/data/restic/password', 'volume-restic-passphrase');
        chmod($this->bundle . '/data/restic/password', 0600);
        file_put_contents(
            $this->bundle . '/etc/dashboard.env',
            "APP_DOMAIN=evil.example\nPORT_RANGE_START=1\nSESSION_SECRET=from-bundle-secret\n"
            . "AWS_ACCESS_KEY_ID=AKIAEXAMPLE\nSMTP_HOST=smtp.example\nRANDOM_KEY=ignored\n"
        );
        chmod($this->bundle . '/etc/dashboard.env', 0600);

        file_put_contents($this->bundle . '/etc/letsencrypt/archive/example.test/fullchain1.pem', 'CERT-CHAIN');
        file_put_contents($this->bundle . '/etc/letsencrypt/archive/example.test/privkey1.pem', 'CERT-PRIVATE');
        file_put_contents($this->bundle . '/etc/letsencrypt/renewal/example.test.conf', 'renewal config');
        symlink('../../archive/example.test/fullchain1.pem', $this->bundle . '/etc/letsencrypt/live/example.test/fullchain.pem');
        symlink('../../archive/example.test/privkey1.pem', $this->bundle . '/etc/letsencrypt/live/example.test/privkey.pem');

        $manifest = StateBundle::buildManifest([
            'root' => $this->bundle,
            'base_path' => $this->bundle,
            'git_root' => $this->bundle,
            'created_at' => '2026-01-02T03:04:05+00:00',
            'hostname' => 'old-host',
            'app_domain' => 'old.example',
            'includes' => [
                'db/rames.sqlite',
                'data/env',
                'data/keys',
                'data/parked',
                'data/branding',
                'data/restic/password',
                'etc/dashboard.env',
                'etc/letsencrypt',
            ],
            'counts' => ['apps' => 2, 'users' => 1, 'servers' => 1, 'parked' => 1],
        ]);
        $this->writeBundleManifest($manifest);
    }

    /**
     * @return array<string,mixed>
     */
    private function bundleManifest(): array
    {
        $data = json_decode((string) file_get_contents($this->bundle . '/' . StateBundle::MANIFEST_NAME), true);
        $this->assertIsArray($data);

        return $data;
    }

    /**
     * @param array<string,mixed> $manifest
     */
    private function writeBundleManifest(array $manifest): void
    {
        file_put_contents(
            $this->bundle . '/' . StateBundle::MANIFEST_NAME,
            (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
        );
    }

    /**
     * Tambah app ke DB tujuan (menandakan "server lama masih berisi data").
     */
    private function seedTargetDatabase(): void
    {
        $apps = new AppStore($this->targetSqlite);
        $apps->create(['id' => 'old-app-1', 'name' => 'old-server-app', 'server_id' => 'local']);
        $this->assertFileExists($this->targetSqlite);
    }

    private function restore(): StateRestore
    {
        return $this->restoreWith($this->fakeRestic());
    }

    private function fakeRestic(): StateRestic
    {
        return new StateRestic(
            's3:https://s3.example.com/bucket/state',
            $this->passwordFile,
            120,
            function (array $argv): array {
                $this->calls[] = $argv;
                $line = implode(' ', $argv);
                if (str_contains($line, 'snapshots')) {
                    return [
                        'exit' => 0,
                        'stdout' => (string) json_encode([[
                            'id' => 'a1b2c3d4e5f6',
                            'short_id' => 'a1b2c3d4',
                            'time' => '2026-01-02T03:04:05Z',
                            'hostname' => 'old-host',
                            'tags' => [StateRestic::TAG],
                        ]]),
                        'stderr' => '',
                    ];
                }
                if (in_array('restore', $argv, true)) {
                    $index = (int) array_search('--target', $argv, true);
                    $target = $argv[$index + 1] ?? '';
                    $bundleRoot = $this->stagingSubdir === '' ? $target : $target . '/' . $this->stagingSubdir;
                    if ($bundleRoot !== $target && !is_dir($bundleRoot)) {
                        mkdir($bundleRoot, 0700, true);
                    }
                    self::copyTree($this->bundle, $bundleRoot);
                    foreach ($this->extraStagingFiles as $relative => $content) {
                        $path = $target . '/' . $relative;
                        if (!is_dir(dirname($path))) {
                            mkdir(dirname($path), 0700, true);
                        }
                        file_put_contents($path, $content);
                    }

                    return ['exit' => 0, 'stdout' => '', 'stderr' => ''];
                }

                return ['exit' => 0, 'stdout' => '', 'stderr' => ''];
            }
        );
    }

    private function restoreWith(StateRestic $restic): StateRestore
    {
        return new StateRestore(
            $restic,
            [
                'base_path' => $this->targetBase,
                'sqlite_file' => $this->targetSqlite,
                'database_path' => $this->targetDatabasePath,
                'branding_dir' => $this->targetBranding,
                'parked_root' => $this->targetParked,
                'apps_path' => $this->targetApps,
                'letsencrypt_path' => $this->targetLetsencrypt,
                'state_dir' => $this->stateDirOverride ?? $this->targetStateDir,
                'runtime_dir' => $this->targetRuntime,
                'dotenv_path' => $this->targetDotenv,
                'worker_pid_file' => $this->targetRuntime . '/webman.pid',
                'app_domain' => 'new.example',
                'port_range' => ['start' => 31000, 'end' => 31999],
                'hostname' => 'new-host',
                'mode' => 'dashboard',
                'db_backup_dir' => $this->targetDbBackup,
            ],
            null,
            null
        );
    }

    /**
     * Pastikan callable melempar RuntimeException (assertion failure PHPUnit
     * juga turunan RuntimeException — jangan tertelan oleh catch).
     *
     * @param array<int,string> $needles
     */
    private function assertThrowsRuntime(callable $fn, array $needles = []): void
    {
        try {
            $fn();
        } catch (PhpUnitException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            foreach ($needles as $needle) {
                $this->assertStringContainsString($needle, $e->getMessage());
            }

            return;
        }

        $this->fail('Seharusnya melempar RuntimeException.');
    }

    private static function copyTree(string $source, string $dest, string $relative = ''): void
    {
        if ($relative === '') {
            if (!is_dir($dest)) {
                mkdir($dest, 0700, true);
            }
        }
        $entries = scandir($source);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $src = $source . '/' . $entry;
            $dst = $dest . '/' . $entry;
            if (is_link($src)) {
                symlink((string) readlink($src), $dst);
                continue;
            }
            if (is_dir($src)) {
                if (!is_dir($dst)) {
                    mkdir($dst, 0750, true);
                }
                self::copyTree($src, $dst, $entry);
                continue;
            }
            copy($src, $dst);
            chmod($dst, fileperms($src) & 0777);
        }
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $entries = scandir($path);
        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                self::removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
