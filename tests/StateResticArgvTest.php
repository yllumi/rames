<?php
declare(strict_types=1);

namespace Tests;

use app\library\Relocate\StateRestic;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Test {@see StateRestic} — argv array tanpa secret (passphrase hanya lewat
 * `--password-file`), fail-fast sebelum spawn, dan bentuk retensi.
 */
class StateResticArgvTest extends TestCase
{
    private string $tmp;

    private string $passwordFile;

    private string $repository;

    private int $runnerCalls = 0;

    /** @var array<int,array<int,string>> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/staterestic_' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0700, true);
        $this->passwordFile = $this->tmp . '/state-password';
        file_put_contents($this->passwordFile, 'super-secret-passphrase');
        chmod($this->passwordFile, 0600);
        $this->repository = 's3:https://s3.example.com/bucket/rames-state';
        $this->runnerCalls = 0;
        $this->calls = [];
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmp);
    }

    /**
     * @param callable(array<int,string>,int):array{exit:int,stdout:string,stderr:string} $runner
     */
    private function runner(callable $runner): StateRestic
    {
        return new StateRestic($this->repository, $this->passwordFile, 120, function (array $argv, int $timeout) use ($runner): array {
            $this->runnerCalls++;
            $this->calls[] = $argv;

            return $runner($argv, $timeout);
        });
    }

    public function testBackupArgvUsesPasswordFileAndNeverLeaksSecret(): void
    {
        $dir = $this->tmp . '/staging';
        mkdir($dir, 0700, true);
        $argv = StateRestic::backupArgv($this->repository, $this->passwordFile, $dir, ['host:rames-host']);

        $this->assertSame('restic', $argv[0]);
        $this->assertContains('--repo', $argv);
        $this->assertContains($this->repository, $argv);
        $this->assertContains('--password-file', $argv);
        $this->assertContains($this->passwordFile, $argv);
        $this->assertContains('backup', $argv);
        $this->assertContains($dir, $argv);
        $this->assertContains('--json', $argv);
        $this->assertContains(StateRestic::TAG, $argv);
        $this->assertContains('host:rames-host', $argv);

        $line = implode(' ', $argv);
        $this->assertStringNotContainsString('super-secret-passphrase', $line);
        $this->assertStringNotContainsString('AWS_SECRET_ACCESS_KEY', $line);
    }

    public function testRetentionArgvMapsKeepFlagsAndDropsZeros(): void
    {
        $argv = StateRestic::retentionArgv($this->repository, $this->passwordFile, 14, 8, 6);
        $line = implode(' ', $argv);

        $this->assertStringContainsString('forget --prune', $line);
        $this->assertStringContainsString('--keep-daily 14', $line);
        $this->assertStringContainsString('--keep-weekly 8', $line);
        $this->assertStringContainsString('--keep-monthly 6', $line);
        $this->assertStringContainsString('--tag ' . StateRestic::TAG, $line);
        $this->assertStringNotContainsString('super-secret-passphrase', $line);

        $zero = implode(' ', StateRestic::retentionArgv($this->repository, $this->passwordFile, 0, 0, 3));
        $this->assertStringNotContainsString('--keep-daily', $zero);
        $this->assertStringNotContainsString('--keep-weekly', $zero);
        $this->assertStringContainsString('--keep-monthly 3', $zero);
    }

    public function testApplyRetentionRejectsAllZeroBeforeSpawn(): void
    {
        $restic = $this->runner(function (): array {
            $this->fail('Retensi 0/0/0 tidak boleh memanggil restic.');
        });

        try {
            $restic->applyRetention(0, 0, 0);
            $this->fail('applyRetention(0,0,0) harus melempar.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('STATE_BACKUP_KEEP_', $e->getMessage());
        }

        $this->assertSame(0, $this->runnerCalls);
    }

    public function testAssertConfiguredFailsBeforeSpawning(): void
    {
        $runner = new StateRestic('', $this->passwordFile, 120, function (): array {
            $this->runnerCalls++;
            $this->fail('Runner tidak boleh dipanggil saat konfigurasi kosong.');
        });

        try {
            $runner->assertConfigured();
            $this->fail('assertConfigured harus melempar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('RESTIC_STATE_REPOSITORY', $e->getMessage());
        }
        $this->assertSame(0, $this->runnerCalls);
        $this->assertFalse($runner->configured());
    }

    public function testMissingPasswordFileIsActionable(): void
    {
        $runner = new StateRestic($this->repository, $this->tmp . '/tidak-ada', 120, function (): array {
            $this->fail('Runner tidak boleh dipanggil saat password file hilang.');
        });

        try {
            $runner->assertConfigured();
            $this->fail('assertConfigured harus melempar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('passphrase', $e->getMessage());
        }
    }

    public function testRepositoryWithEmbeddedCredentialsIsRejected(): void
    {
        $this->assertRuntimeException(
            fn () => StateRestic::assertRepository('s3:https://user:secret@bucket.example.com/rames-state'),
            'kredensial'
        );
        $this->assertRuntimeException(
            fn () => StateRestic::backupArgv('s3:https://user:secret@bucket/b', $this->passwordFile, '/tmp/x'),
            'kredensial'
        );
    }

    public function testBackupParsesSnapshotIdAndUsesConfiguredTimeout(): void
    {
        $dir = $this->tmp . '/staging';
        mkdir($dir, 0700, true);
        $timeouts = [];
        $restic = new StateRestic($this->repository, $this->passwordFile, 120, function (array $argv, int $timeout) use (&$timeouts): array {
            $this->runnerCalls++;
            $this->calls[] = $argv;
            $timeouts[] = $timeout;

            return ['exit' => 0, 'stdout' => '{"message_type":"summary","snapshot_id":"deadbeefcafe"}', 'stderr' => ''];
        });

        $this->assertSame('deadbeefcafe', $restic->backup($dir, ['host:h']));
        $this->assertSame([120], $timeouts);
        $this->assertSame(1, $this->runnerCalls);
    }

    public function testInitIsIdempotentWhenRepositoryExists(): void
    {
        $restic = $this->runner(static fn (array $argv): array => str_contains(implode(' ', $argv), 'cat config')
            ? ['exit' => 0, 'stdout' => '{"version":2}', 'stderr' => '']
            : ['exit' => 0, 'stdout' => '', 'stderr' => '']);

        $restic->init();

        $this->assertSame(1, $this->runnerCalls, 'hanya `cat config`, tanpa init');
        $this->assertStringContainsString('cat config', implode(' ', $this->calls[0]));
    }

    public function testInitRunsWhenRepositoryMissing(): void
    {
        $restic = $this->runner(static function (array $argv): array {
            $line = implode(' ', $argv);
            if (str_contains($line, 'cat config')) {
                return ['exit' => 1, 'stdout' => '', 'stderr' => 'Fatal: unable to open config file'];
            }

            return ['exit' => 0, 'stdout' => 'created restic repository', 'stderr' => ''];
        });

        $restic->init();

        $this->assertSame(2, $this->runnerCalls);
        $this->assertStringContainsString('init', implode(' ', $this->calls[1]));
    }

    public function testInitFailureRaisesActionableMessage(): void
    {
        $restic = $this->runner(static fn (array $argv): array => str_contains(implode(' ', $argv), 'cat config')
            ? ['exit' => 1, 'stdout' => '', 'stderr' => 'unable to open']
            : ['exit' => 2, 'stdout' => '', 'stderr' => 'Fatal: repository does not exist']);

        $this->assertRuntimeException(fn () => $restic->init(), 'restic init gagal');
    }

    public function testSnapshotRefValidationAndManifestValidation(): void
    {
        $this->assertRuntimeException(
            fn () => StateRestic::dumpArgv($this->repository, $this->passwordFile, '../../etc/passwd')
        );

        $restic = $this->runner(static fn (array $argv): array => str_contains(implode(' ', $argv), 'dump')
            ? ['exit' => 0, 'stdout' => '{"bundle_version":42}', 'stderr' => '']
            : ['exit' => 0, 'stdout' => '[]', 'stderr' => '']);

        $this->assertRuntimeException(fn () => $restic->dumpManifest('latest'), 'Versi bundle');
    }

    public function testRestoreArgvTargetsStagingWithoutLeakingSecret(): void
    {
        $argv = StateRestic::restoreArgv($this->repository, $this->passwordFile, 'a1b2c3d4', '/tmp/rames-restore-abc');

        $this->assertContains('restore', $argv);
        $this->assertContains('a1b2c3d4', $argv);
        $this->assertContains('--target', $argv);
        $this->assertContains('/tmp/rames-restore-abc', $argv);
        $line = implode(' ', $argv);
        $this->assertStringNotContainsString('super-secret-passphrase', $line);
        $this->assertStringContainsString('--password-file', $line);
    }

    public function testRestoreArgvRejectsUnsafeRefAndRelativeTarget(): void
    {
        $this->assertRuntimeException(fn () => StateRestic::restoreArgv($this->repository, $this->passwordFile, '../../etc/passwd', '/tmp/x'));
        $this->assertRuntimeException(fn () => StateRestic::restoreArgv($this->repository, $this->passwordFile, 'a1b2c3d4', 'relative/dir'));
    }

    public function testRestoreFailureRaisesActionableMessage(): void
    {
        $restic = $this->runner(static fn (array $argv): array => ['exit' => 1, 'stdout' => '', 'stderr' => 'Fatal: wrong password']);

        $this->assertRuntimeException(fn () => $restic->restore('a1b2c3d4', '/tmp/rames-restore-abc'), 'restic restore gagal');
    }

    private function assertRuntimeException(callable $fn, string $needle = ''): void
    {
        try {
            $fn();
        } catch (RuntimeException $e) {
            if ($needle !== '') {
                $this->assertStringContainsString($needle, $e->getMessage());
            } else {
                $this->addToAssertionCount(1);
            }

            return;
        }

        $this->fail('Seharusnya melempar RuntimeException.');
    }
}
