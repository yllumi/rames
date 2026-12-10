<?php
declare(strict_types=1);

namespace Tests;

use app\library\Relocate\StateBackup;
use app\library\Relocate\StateRestic;
use app\library\Storage\SqliteDatabase;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Test {@see StateBackup} — orkestrasi run (staging, manifest, restic tiruan,
 * status), skip lock/konfigurasi, dan `--dry-run`. Semua path di direktori temp.
 */
class StateBackupTest extends TestCase
{
    private string $tmp;

    private string $base;

    private string $databasePath;

    private string $sqliteFile;

    private string $brandingDir;

    private string $appsPath;

    private string $letsencryptPath;

    private string $stateDir;

    private string $passwordFile;

    protected function setUp(): void
    {
        SqliteDatabase::reset();

        $this->tmp = sys_get_temp_dir() . '/statebackup_' . bin2hex(random_bytes(4));
        $this->base = $this->tmp . '/base';
        $this->databasePath = $this->tmp . '/database';
        $this->brandingDir = $this->tmp . '/var/branding';
        $this->appsPath = $this->tmp . '/apps';
        $this->letsencryptPath = $this->tmp . '/etc/letsencrypt';
        $this->stateDir = $this->tmp . '/runtime/state-backup';
        $this->sqliteFile = $this->tmp . '/var/rames.sqlite';
        $this->passwordFile = $this->tmp . '/restic/state-password';

        foreach ([
            $this->base,
            $this->databasePath . '/env',
            $this->databasePath . '/keys',
            $this->databasePath . '/parked/pd_abc',
            $this->databasePath . '/restic',
            $this->brandingDir,
            $this->appsPath . '/myapp/.git',
            $this->appsPath . '/myapp/runtime',
            $this->letsencryptPath . '/live/example.test',
            $this->letsencryptPath . '/archive/example.test',
            $this->letsencryptPath . '/renewal',
            dirname($this->passwordFile),
        ] as $dir) {
            mkdir($dir, 0777, true);
        }

        file_put_contents($this->base . '/.env', 'DASHBOARD_SECRET=top-secret-dashboard');
        file_put_contents($this->databasePath . '/env/app1.env', 'APP_SECRET=top-secret-app');
        chmod($this->databasePath . '/env/app1.env', 0600);
        file_put_contents($this->databasePath . '/keys/id_ed25519', 'PRIVATE-KEY-MATERIAL');
        chmod($this->databasePath . '/keys/id_ed25519', 0600);
        file_put_contents($this->databasePath . '/parked/pd_abc/index.html', '<h1>parked</h1>');
        file_put_contents($this->brandingDir . '/logo.png', 'PNG');
        file_put_contents($this->databasePath . '/restic/password', 'volume-restic-passphrase');
        chmod($this->databasePath . '/restic/password', 0600);
        file_put_contents($this->passwordFile, 'state-passphrase');
        chmod($this->passwordFile, 0600);
        file_put_contents($this->appsPath . '/myapp/docker-compose.yml', "services: {}\n");
        file_put_contents($this->appsPath . '/myapp/.git/config', '[core]');
        file_put_contents($this->appsPath . '/myapp/runtime/junk.log', 'junk');
        mkdir($this->appsPath . '/database', 0777, true);
        file_put_contents($this->appsPath . '/database/notes.json', '{"keep":true}');
        // Layout certbot asli: `live/<dom>/*.pem` = symlink relatif ke archive/.
        file_put_contents($this->letsencryptPath . '/archive/example.test/fullchain1.pem', 'CERT-CHAIN');
        file_put_contents($this->letsencryptPath . '/archive/example.test/privkey1.pem', 'PRIVATE-CERT-KEY');
        file_put_contents($this->letsencryptPath . '/renewal/example.test.conf', 'renewal config');
        symlink('../../archive/example.test/fullchain1.pem', $this->letsencryptPath . '/live/example.test/fullchain.pem');
        symlink('../../archive/example.test/privkey1.pem', $this->letsencryptPath . '/live/example.test/privkey.pem');
        // Symlink yang keluar root / absolut harus dilewati + warning.
        symlink('../../../../../../etc/passwd', $this->letsencryptPath . '/live/example.test/escape-rel.pem');
        symlink('/etc/passwd', $this->letsencryptPath . '/live/example.test/escape-abs.pem');

        $pdo = (new SqliteDatabase($this->sqliteFile))->pdo();
        $stmt = $pdo->prepare('INSERT INTO "apps_apps" ("id","data","updated_at") VALUES (?,?,?)');
        $stmt->execute(['app-1', json_encode(['id' => 'app-1', 'name' => 'demo', 'server_id' => 'local']), date('c')]);
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        self::removeTree($this->tmp);
    }

    public function testRunStagesStateBacksUpAndWritesStatusWithoutSecrets(): void
    {
        $captured = [
            'manifest' => null,
            'env_mode' => null,
            'envfile_mode' => null,
            'symlink_target' => null,
            'symlink_abs_target' => null,
        ];
        $calls = [];
        $restic = $this->restic($calls, $captured);

        $summary = $this->backup($restic)->run();

        $this->assertFalse($summary['skipped']);
        $this->assertSame('deadbeefcafe', $summary['snapshot']);
        $this->assertGreaterThan(0, $summary['bytes']);
        $this->assertNull($summary['error']);

        // Manifest direkam saat restic dipanggil (sebelum staging dihapus).
        $manifest = $captured['manifest'];
        $this->assertIsArray($manifest);
        $this->assertContains('db/rames.sqlite', $manifest['includes']);
        $this->assertContains('data/env', $manifest['includes']);
        $this->assertContains('etc/dashboard.env', $manifest['includes']);
        $this->assertContains('etc/letsencrypt', $manifest['includes']);
        $this->assertNotContains('data/apps', $manifest['includes']);
        $this->assertSame(1, $manifest['counts']['apps']);
        $this->assertSame(1, $manifest['counts']['servers']);
        $this->assertSame('local', $manifest['servers'][0]['id']);
        $this->assertSame('app-1', $manifest['apps'][0]['id']);

        $paths = array_column($manifest['files'], 'path');
        $this->assertContains('data/env/app1.env', $paths);
        $this->assertContains('data/keys/id_ed25519', $paths);
        $this->assertContains('etc/dashboard.env', $paths);
        $this->assertSame(0600, $captured['env_mode']);
        $this->assertSame(0600, $captured['envfile_mode']);

        // Layout certbot: symlink relatif dibuat ulang identik & tercatat di manifest.
        $this->assertSame('../../archive/example.test/fullchain1.pem', $captured['symlink_target']);
        $this->assertContains('etc/letsencrypt/archive/example.test/fullchain1.pem', $paths);
        $this->assertContains('etc/letsencrypt/renewal/example.test.conf', $paths);
        $symlinks = array_values(array_filter(
            $manifest['files'],
            static fn (array $file): bool => ($file['type'] ?? '') === 'symlink'
        ));
        $symlinkPaths = array_column($symlinks, 'path');
        $this->assertContains('etc/letsencrypt/live/example.test/fullchain.pem', $symlinkPaths);
        $fullchain = array_values(array_filter(
            $symlinks,
            static fn (array $file): bool => $file['path'] === 'etc/letsencrypt/live/example.test/fullchain.pem'
        ))[0];
        $this->assertSame('../../archive/example.test/fullchain1.pem', $fullchain['target']);
        $this->assertArrayNotHasKey('sha256', $fullchain);

        // Symlink keluar root / absolut dilewati + warning relatif (tanpa path host).
        $this->assertNotContains('etc/letsencrypt/live/example.test/escape-rel.pem', $symlinkPaths);
        $this->assertNotContains('etc/letsencrypt/live/example.test/escape-abs.pem', $symlinkPaths);
        $warnings = implode("\n", $manifest['warnings']);
        $this->assertStringContainsString('etc/letsencrypt/live/example.test/escape-rel.pem', $warnings);
        $this->assertStringContainsString('etc/letsencrypt/live/example.test/escape-abs.pem', $warnings);
        $this->assertStringNotContainsString($this->tmp, $warnings);

        // Staging dibersihkan; status ditulis tanpa rahasia.
        $this->assertSame([], glob($this->stateDir . '/staging/*') ?: []);
        $this->assertFileExists($this->stateDir . '/status.json');
        $state = $this->backup($restic)->status();
        $this->assertSame('ok', $state['last_status']);
        $this->assertSame('deadbeefcafe', $state['last_snapshot']);

        $raw = (string) file_get_contents($this->stateDir . '/status.json');
        foreach (['top-secret-app', 'top-secret-dashboard', 'state-passphrase', 'volume-restic-passphrase', 'PRIVATE-KEY-MATERIAL'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }

        $this->assertNotEmpty($calls);
        $this->assertStringContainsString('backup', implode(' ', $calls[0]));
        $this->assertStringContainsString('forget --prune', implode(' ', $calls[1]));
    }

    public function testStagingIsRemovedWhenResticBackupFails(): void
    {
        $calls = [];
        $restic = new StateRestic(
            's3:https://s3.example.com/bucket/state',
            $this->passwordFile,
            120,
            static function (array $argv): array {
                $line = implode(' ', $argv);
                if (str_contains($line, 'cat config')) {
                    return ['exit' => 0, 'stdout' => '', 'stderr' => ''];
                }

                return ['exit' => 1, 'stdout' => '', 'stderr' => 'Fatal: unable to save snapshot'];
            }
        );

        try {
            $this->backup($restic)->run();
            $this->fail('run() harus melempar saat restic gagal.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('restic backup gagal', $e->getMessage());
        }

        $this->assertSame([], glob($this->stateDir . '/staging/*') ?: [], 'staging selalu dibersihkan');
        $state = $this->backup($restic)->status();
        $this->assertSame('error', $state['last_status']);
        $this->assertStringContainsString('restic backup gagal', (string) $state['last_error']);
    }

    public function testRunIsSkippedWhenLockIsBusy(): void
    {
        mkdir($this->stateDir, 0777, true);
        $lock = fopen($this->stateDir . '/run.lock', 'c');
        $this->assertIsResource($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));

        $calls = [];
        try {
            $captured = [];
            $summary = $this->backup($this->restic($calls, $captured))->run();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->assertTrue($summary['skipped']);
        $this->assertSame('busy', $summary['reason']);
        $this->assertNull($summary['snapshot']);
        $this->assertSame([], $calls, 'tidak ada spawn restic saat lock busy');
    }

    public function testRunIsSkippedWhenNotConfigured(): void
    {
        $calls = [];
        $restic = new StateRestic('', $this->passwordFile, 120, static function (): array {
            return ['exit' => 0, 'stdout' => '', 'stderr' => ''];
        });

        $summary = $this->backup($restic)->run();

        $this->assertTrue($summary['skipped']);
        $this->assertSame('not_configured', $summary['reason']);
        $this->assertSame([], $calls);
    }

    public function testDryRunBuildsManifestWithoutCallingResticOrWritingStatus(): void
    {
        $calls = [];
        $restic = new StateRestic(
            's3:https://s3.example.com/bucket/state',
            $this->passwordFile,
            120,
            static function (array $argv): array {
                throw new RuntimeException('dry-run tidak boleh memanggil restic: ' . implode(' ', $argv));
            }
        );

        $summary = $this->backup($restic)->run(['dry_run' => true]);

        $this->assertFalse($summary['skipped']);
        $this->assertSame('dry_run', $summary['reason']);
        $this->assertNull($summary['snapshot']);
        $this->assertGreaterThan(0, $summary['files']);
        $this->assertIsArray($summary['manifest']);
        $this->assertDirectoryDoesNotExist($this->stateDir, 'dry-run tidak boleh membuat stateDir/lock');
    }

    public function testWithAppsIncludesProjectsButSkipsGitAndRuntime(): void
    {
        $calls = [];
        $captured = [];
        $summary = $this->backup($this->restic($calls, $captured))->run([
            'dry_run' => true,
            'with_apps' => true,
        ]);

        $manifest = $summary['manifest'];
        $this->assertContains('data/apps', $manifest['includes']);
        $paths = array_column($manifest['files'], 'path');
        $this->assertContains('data/apps/myapp/docker-compose.yml', $paths);
        $this->assertContains('data/apps/database/notes.json', $paths, 'app bernama database tidak boleh dibuang');
        $this->assertNotContains('data/apps/myapp/.git/config', $paths);
        $this->assertNotContains('data/apps/myapp/runtime/junk.log', $paths);
    }

    public function testNoDotenvFlagSkipsDashboardEnvButKeepsAppEnv(): void
    {
        $calls = [];
        $captured = [];
        $summary = $this->backup($this->restic($calls, $captured))->run([
            'dry_run' => true,
            'no_dotenv' => true,
            'no_letsencrypt' => true,
        ]);

        $manifest = $summary['manifest'];
        $this->assertNotContains('etc/dashboard.env', $manifest['includes']);
        $this->assertNotContains('etc/letsencrypt', $manifest['includes']);
        $paths = array_column($manifest['files'], 'path');
        $this->assertContains('data/env/app1.env', $paths, 'env app selalu ikut');
    }

    public function testIncludeDotenvOptionFalseStillCopiesAppEnv(): void
    {
        $calls = [];
        $captured = [];
        $summary = $this->backup($this->restic($calls, $captured), ['include_dotenv' => false])
            ->run(['dry_run' => true, 'no_letsencrypt' => true]);

        $manifest = $summary['manifest'];
        $this->assertNotContains('etc/dashboard.env', $manifest['includes']);
        $this->assertContains('data/env', $manifest['includes']);
        $this->assertContains('data/env/app1.env', array_column($manifest['files'], 'path'));
    }

    public function testAllRetentionZeroFailsFastBeforeSnapshot(): void
    {
        $calls = [];
        $captured = [];
        $backup = $this->backup($this->restic($calls, $captured), [
            'keep_daily' => 0,
            'keep_weekly' => 0,
            'keep_monthly' => 0,
        ]);

        try {
            $backup->run();
            $this->fail('Semua keep=0 harus ditolak.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('STATE_BACKUP_KEEP_', $e->getMessage());
        }

        $this->assertSame([], $calls, 'tidak ada spawn restic/snapshot');
        $this->assertDirectoryDoesNotExist($this->stateDir, 'fail-fast sebelum efek samping');
    }

    public function testMissingDatabaseReportsNullCountsWithoutCreatingFile(): void
    {
        $missing = $this->tmp . '/var/tidak-ada.sqlite';
        $calls = [];
        $captured = [];
        $summary = $this->backup($this->restic($calls, $captured), ['sqlite_file' => $missing])
            ->run(['dry_run' => true, 'no_letsencrypt' => true]);

        $this->assertNull($summary['manifest']['counts']);
        $this->assertFileDoesNotExist($missing, 'DB tidak boleh dibuat saat counts tidak tersedia');
        $this->assertStringContainsString('counts tidak tersedia', implode("\n", $summary['manifest']['warnings']));
    }

    // ==================================================================
    // Helper
    // ==================================================================

    /**
     * @param array<int,array<int,string>> $calls
     * @param array<string,mixed>          $captured
     */
    private function restic(array &$calls, array &$captured): StateRestic
    {
        return new StateRestic(
            's3:https://s3.example.com/bucket/state',
            $this->passwordFile,
            120,
            static function (array $argv) use (&$calls, &$captured): array {
                $calls[] = $argv;
                $line = implode(' ', $argv);
                if (str_contains($line, 'cat config')) {
                    return ['exit' => 0, 'stdout' => '{"version":2}', 'stderr' => ''];
                }
                if (in_array('backup', $argv, true)) {
                    $dir = $argv[(int) array_search('backup', $argv, true) + 1];
                    $captured['manifest'] = json_decode((string) file_get_contents($dir . '/manifest.json'), true);
                    $captured['env_mode'] = @fileperms($dir . '/data/env/app1.env') & 0777;
                    $captured['envfile_mode'] = @fileperms($dir . '/etc/dashboard.env') & 0777;
                    $link = $dir . '/etc/letsencrypt/live/example.test/fullchain.pem';
                    $captured['symlink_target'] = is_link($link) ? readlink($link) : null;

                    return [
                        'exit' => 0,
                        'stdout' => '{"message_type":"summary","snapshot_id":"deadbeefcafe"}',
                        'stderr' => '',
                    ];
                }
                if (in_array('forget', $argv, true)) {
                    return ['exit' => 0, 'stdout' => '[{"removed":0}]', 'stderr' => ''];
                }

                return ['exit' => 0, 'stdout' => '', 'stderr' => ''];
            }
        );
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function backup(StateRestic $restic, array $overrides = []): StateBackup
    {
        return new StateBackup($restic, array_replace([
            'state_dir' => $this->stateDir,
            'base_path' => $this->base,
            'database_path' => $this->databasePath,
            'sqlite_file' => $this->sqliteFile,
            'branding_dir' => $this->brandingDir,
            'apps_path' => $this->appsPath,
            'letsencrypt_path' => $this->letsencryptPath,
            'enabled' => true,
            'include_dotenv' => true,
            'include_letsencrypt' => true,
            'include_apps' => false,
            'keep_daily' => 7,
            'keep_weekly' => 4,
            'keep_monthly' => 3,
        ], $overrides));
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
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeTree($path . '/' . $entry);
        }
        @rmdir($path);
    }
}
