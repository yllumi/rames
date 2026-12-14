<?php
declare(strict_types=1);

namespace Tests;

use app\library\Backup\BackupCatalog;
use app\library\Backup\BackupRegistry;
use app\library\Backup\BackupReport;
use app\library\Backup\BackupRunLock;
use app\library\Backup\BackupSelection;
use app\library\Backup\CredentialEnvFile;
use app\library\Backup\DumpRunner;
use app\library\Backup\VolumeBackupRepo;
use app\library\Backup\VolumeBackupResticConfig;
use app\library\Backup\VolumeBackupService;
use app\library\Backup\VolumeRestoreService;
use app\library\Backup\VolumeStateGuard;
use app\library\Deploy\EnvManager;
use app\library\Docker\DockerClient;
use app\library\Storage\AppStore;
use app\library\Support\ProcessRunner;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Webman\Config;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Fake DockerClient — tanpa koneksi socket.
 */
class VolumeConfigFakeDockerClient extends DockerClient
{
    public function __construct()
    {
        // tanpa socket
    }

    public function listVolumes(array $filters = []): array
    {
        return [];
    }

    public function listContainers(array $filters = [], ?int $timeoutSeconds = null): array
    {
        return [];
    }

    public function inspectContainer(string $id): array
    {
        return [
            'Config' => ['Image' => 'rames:dashboard'],
            'HostConfig' => ['Dns' => ['8.8.4.4']],
        ];
    }
}

/**
 * ProcessRunner palsu: merekam argv + cuplikan env-file saat helper dijalankan.
 */
class VolumeConfigRecordingRunner extends ProcessRunner
{
    /** @var array<int,array<int,string>> */
    public array $argvCalls = [];

    /** @var array<int,array{path:string,exists:bool,mode:int,content:string}> */
    public array $envFileSnapshots = [];

    public string $snapshotsJson = '[]';
    public bool $failInit = false;

    public function run(
        array $command,
        ?string $cwd = null,
        int $timeout = 300,
        array $env = [],
        ?string $stdin = null,
    ): array {
        $this->argvCalls[] = $command;

        foreach ($command as $index => $arg) {
            if ($arg === '--env-file' && isset($command[$index + 1])) {
                $path = (string) $command[$index + 1];
                $exists = is_file($path);
                $this->envFileSnapshots[] = [
                    'path' => $path,
                    'exists' => $exists,
                    'mode' => $exists ? (fileperms($path) & 0777) : 0,
                    'content' => $exists ? (string) file_get_contents($path) : '',
                ];
            }
        }

        if (in_array('init', $command, true) && $this->failInit) {
            return ['code' => 1, 'stdout' => '', 'stderr' => 'init gagal', 'timedOut' => false];
        }

        if (in_array('snapshots', $command, true)) {
            return ['code' => 0, 'stdout' => $this->snapshotsJson, 'stderr' => '', 'timedOut' => false];
        }

        return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timedOut' => false];
    }
}

/**
 * Konfigurasi repo restic backup volume per server agent: presedensi berkas
 * (menang atas env/config), fallback env, higiene 0600/no-secret, helper
 * container tanp Docker nyata, dan integrasi service backup/restore.
 *
 * Seluruh berkas di direktori temp (larangan #15).
 */
class VolumeBackupResticConfigTest extends TestCase
{
    private string $base;
    private ?array $configState = null;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/rames_volume_restic_' . bin2hex(random_bytes(4));
        mkdir($this->base, 0777, true);
        putenv('RAMES_RESTIC_BASE_DIR=' . $this->base);
    }

    protected function tearDown(): void
    {
        putenv('RAMES_RESTIC_BASE_DIR');
        if ($this->configState !== null) {
            $this->restoreConfigState($this->configState);
            $this->configState = null;
        }
        self::removeTree($this->base);
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);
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

    private function writeConfigFile(array $config, string $passwordFile): void
    {
        VolumeBackupResticConfig::writeFile(
            VolumeBackupResticConfig::filePath(),
            VolumeBackupResticConfig::renderEnv($config, $passwordFile)
        );
    }

    /** @return array<string,mixed> */
    private function snapshotConfigState(): array
    {
        $state = [];
        foreach (['config', 'configPath', 'loaded', 'flatCache'] as $name) {
            $prop = new ReflectionProperty(Config::class, $name);
            $prop->setAccessible(true);
            $state[$name] = $prop->getValue();
        }

        return $state;
    }

    /** @param array<string,mixed> $state */
    private function restoreConfigState(array $state): void
    {
        foreach ($state as $name => $value) {
            $prop = new ReflectionProperty(Config::class, $name);
            $prop->setAccessible(true);
            $prop->setValue(null, $value);
        }
    }

    public function testRenderEnvLoadRoundTripAndPublicViewHideSecrets(): void
    {
        $config = VolumeBackupResticConfig::normalize([
            'repository' => 's3:https://sg-s3.example.test/rames/volume',
            'region' => 'sg-sgp-1',
            'access_key_id' => 'AKIAVOLUME123',
            'secret_access_key' => 'secret-volume-123',
            'passphrase' => 'passphrase-volume',
        ]);

        $passwordFile = VolumeBackupResticConfig::passwordFilePath();
        VolumeBackupResticConfig::writeFile($passwordFile, $config['passphrase'] . "\n");
        $this->writeConfigFile($config, $passwordFile);

        $this->assertSame('0600', substr(sprintf('%o', fileperms(VolumeBackupResticConfig::filePath())), -4));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($passwordFile)), -4));
        $raw = (string) file_get_contents(VolumeBackupResticConfig::filePath());
        $this->assertStringContainsString('RESTIC_REPOSITORY=s3:https://sg-s3.example.test/rames/volume' . "\n", $raw);
        $this->assertStringContainsString('RESTIC_PASSWORD_FILE=' . $passwordFile . "\n", $raw);
        $this->assertStringContainsString('AWS_ACCESS_KEY_ID=AKIAVOLUME123' . "\n", $raw);
        $this->assertStringEndsWith("\n", $raw);

        $loaded = VolumeBackupResticConfig::load();
        $this->assertSame('s3:https://sg-s3.example.test/rames/volume', $loaded['repository']);
        $this->assertSame($passwordFile, $loaded['password_file']);
        $this->assertSame('AKIAVOLUME123', $loaded['access_key_id']);
        $this->assertSame('secret-volume-123', $loaded['secret_access_key']);
        $this->assertSame('sg-sgp-1', $loaded['region']);

        $public = VolumeBackupResticConfig::publicView([
            'repository' => $loaded['repository'],
            'region' => $loaded['region'],
            'access_key_id' => $loaded['access_key_id'],
            'secret_access_key' => $loaded['secret_access_key'],
            'passphrase' => 'passphrase-volume',
        ]);
        $encoded = (string) json_encode($public);
        $this->assertStringNotContainsString('secret-volume-123', $encoded);
        $this->assertStringNotContainsString('passphrase-volume', $encoded);
        $this->assertTrue($public['has_secret_key']);
    }

    public function testRenderEnvOmitsEmptyCredentials(): void
    {
        $raw = VolumeBackupResticConfig::renderEnv([
            'repository' => 's3:https://x.test/bucket/repo',
            'access_key_id' => '',
            'secret_access_key' => '',
            'region' => '',
        ], '/tmp/pass');

        $this->assertSame(
            "RESTIC_REPOSITORY=s3:https://x.test/bucket/repo\nRESTIC_PASSWORD_FILE=/tmp/pass\n",
            $raw
        );
    }

    public function testEffectivePrefersFileOverConfigThenFallsBack(): void
    {
        $this->configState = $this->snapshotConfigState();

        $configDir = $this->base . '/config';
        mkdir($configDir, 0777, true);
        file_put_contents($configDir . '/app.php', "<?php return [];\n");
        file_put_contents($configDir . '/deploy.php', '<?php return ' . var_export([
            'restic_repository' => 's3:https://config.example.test/rames/volume',
            'restic_password_file' => '/config/password',
            'aws_access_key_id' => 'CONFIG-ACCESS',
            'aws_secret_access_key' => 'config-secret',
            'aws_default_region' => 'ap-southeast-1',
        ], true) . ';' . PHP_EOL);

        Config::clear();
        Config::load($configDir);

        // Tanpa berkas → fallback ke config/env.
        $effective = VolumeBackupResticConfig::effective();
        $this->assertSame('s3:https://config.example.test/rames/volume', $effective['repository']);
        $this->assertSame('/config/password', $effective['password_file']);
        $this->assertSame('CONFIG-ACCESS', $effective['credentials']['AWS_ACCESS_KEY_ID'] ?? null);
        $this->assertSame('config-secret', $effective['credentials']['AWS_SECRET_ACCESS_KEY'] ?? null);
        $this->assertSame('ap-southeast-1', $effective['credentials']['AWS_DEFAULT_REGION'] ?? null);

        // Berkas menang atas config untuk repo/passphrase/kredensial.
        $filePassword = $this->base . '/volume-password';
        VolumeBackupResticConfig::writeFile(
            VolumeBackupResticConfig::filePath(),
            VolumeBackupResticConfig::renderEnv([
                'repository' => 's3:https://file.example.test/rames/volume',
                'access_key_id' => 'FILE-ACCESS',
                'secret_access_key' => 'file-secret',
                'region' => 'sg-sgp-1',
            ], $filePassword)
        );

        $effective = VolumeBackupResticConfig::effective();
        $this->assertSame('s3:https://file.example.test/rames/volume', $effective['repository']);
        $this->assertSame($filePassword, $effective['password_file']);
        $this->assertSame('FILE-ACCESS', $effective['credentials']['AWS_ACCESS_KEY_ID'] ?? null);
        $this->assertSame('file-secret', $effective['credentials']['AWS_SECRET_ACCESS_KEY'] ?? null);
        $this->assertSame('sg-sgp-1', $effective['credentials']['AWS_DEFAULT_REGION'] ?? null);

        // Pasangan kredensial setengah jadi di berkas → fallback kredensial config.
        VolumeBackupResticConfig::writeFile(
            VolumeBackupResticConfig::filePath(),
            "RESTIC_REPOSITORY=s3:https://file.example.test/rames/volume\n"
            . "RESTIC_PASSWORD_FILE={$filePassword}\n"
            . "AWS_ACCESS_KEY_ID=FILE-PARTIAL\n"
        );
        $effective = VolumeBackupResticConfig::effective();
        $this->assertSame('s3:https://file.example.test/rames/volume', $effective['repository']);
        $this->assertSame('CONFIG-ACCESS', $effective['credentials']['AWS_ACCESS_KEY_ID'] ?? null);
        $this->assertSame('config-secret', $effective['credentials']['AWS_SECRET_ACCESS_KEY'] ?? null);
    }

    public function testRepoProbeAndInitUseHelperWithEnvFileDnsAndNoBind(): void
    {
        $passwordFile = VolumeBackupResticConfig::passwordFilePath();
        VolumeBackupResticConfig::writeFile($passwordFile, "pass\n");
        $this->writeConfigFile(VolumeBackupResticConfig::normalize([
            'repository' => 's3:https://file.example.test/rames/volume',
            'access_key_id' => 'FILE-ACCESS',
            'secret_access_key' => 'file-secret',
            'region' => 'sg-sgp-1',
        ]), $passwordFile);

        $runner = new VolumeConfigRecordingRunner();
        $runner->snapshotsJson = json_encode([['id' => 'a'], ['id' => 'b']]);
        $envDir = $this->base . '/env';

        $repo = new VolumeBackupRepo(
            image: '',
            docker: new VolumeConfigFakeDockerClient(),
            envDir: $envDir,
            process: $runner,
        );

        $probe = $repo->probe();
        $this->assertSame('s3:https://file.example.test/rames/volume', $probe['repository']);
        $this->assertSame(2, $probe['snapshots']);

        $argv = $runner->argvCalls[0] ?? [];
        $this->assertContains('snapshots', $argv);
        $this->assertContains('--repo', $argv);
        $this->assertContains('s3:https://file.example.test/rames/volume', $argv);
        $this->assertContains('rames:dashboard', $argv);
        $this->assertContains('--dns', $argv);
        $this->assertContains('8.8.4.4', $argv);
        $this->assertContains($passwordFile . ':/restic-password:ro', $argv);

        $snapshot = $runner->envFileSnapshots[0] ?? null;
        $this->assertNotNull($snapshot);
        $this->assertTrue($snapshot['exists']);
        $this->assertSame(0600, $snapshot['mode']);
        $this->assertStringContainsString('AWS_ACCESS_KEY_ID=FILE-ACCESS', $snapshot['content']);
        $this->assertStringContainsString('AWS_SECRET_ACCESS_KEY=file-secret', $snapshot['content']);
        foreach ($runner->argvCalls as $call) {
            $this->assertNotContains('file-secret', $call);
            $this->assertNotContains('FILE-ACCESS', $call);
        }
        $this->assertSame([], glob($envDir . '/restic.env.*') ?: []);

        $init = $repo->initialize();
        $this->assertTrue($init['initialized']);
        $initArgv = $runner->argvCalls[1] ?? [];
        $this->assertContains('init', $initArgv);
        $this->assertSame([], glob($envDir . '/restic.env.*') ?: []);

        // Tidak ada bind mount volume/data untuk init/probe.
        foreach ($argv as $arg) {
            $this->assertStringNotContainsString(':/data:', $arg);
        }
    }

    public function testRepoFailureRemovesEnvFileAndAssertConfiguredMentionsVolumeEnv(): void
    {
        $passwordFile = VolumeBackupResticConfig::passwordFilePath();
        VolumeBackupResticConfig::writeFile($passwordFile, "pass\n");
        $this->writeConfigFile(VolumeBackupResticConfig::normalize([
            'repository' => 's3:https://file.example.test/rames/volume',
            'access_key_id' => 'FILE-ACCESS',
            'secret_access_key' => 'file-secret',
        ]), $passwordFile);

        $runner = new VolumeConfigRecordingRunner();
        $runner->failInit = true;
        $envDir = $this->base . '/env';
        $repo = new VolumeBackupRepo(
            image: 'rames:test',
            envDir: $envDir,
            process: $runner,
        );

        try {
            $repo->initialize();
            $this->fail('init gagal harus melempar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('init gagal', $e->getMessage());
        }
        $this->assertSame([], glob($envDir . '/restic.env.*') ?: []);

        $missing = new VolumeBackupRepo(repository: '', passwordFile: '', image: 'rames:test');
        try {
            $missing->assertConfigured();
            $this->fail('assertConfigured harus gagal tanpa repository');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('RESTIC_REPOSITORY', $e->getMessage());
            $this->assertStringContainsString('volume', strtolower($e->getMessage()));
        }
    }

    public function testBackupAndRestoreServicesUseFileConfigWhenOverridesMissing(): void
    {
        $passwordFile = $this->base . '/config-password';
        VolumeBackupResticConfig::writeFile($passwordFile, "pass-service\n");
        $this->writeConfigFile(VolumeBackupResticConfig::normalize([
            'repository' => 's3:https://service.example.test/rames/volume',
            'access_key_id' => 'SERVICE-ACCESS',
            'secret_access_key' => 'service-secret',
            'region' => 'sg-sgp-1',
        ]), $passwordFile);

        $docker = new VolumeConfigFakeDockerClient();
        $apps = new AppStore($this->base . '/apps.sqlite');
        $guard = new VolumeStateGuard(
            $docker,
            null,
            $apps,
            $this->base . '/apps',
            new EnvManager($this->base . '/env-app')
        );

        $backup = new VolumeBackupService(
            $docker,
            $apps,
            $guard,
            new DumpRunner($docker, null, null, null, $this->base . '/staging', 5),
            new ProcessRunner(),
            new BackupRunLock($this->base . '/run.lock'),
            new BackupReport($this->base . '/report'),
            ['image' => 'rames:test'],
            null,
            null,
            null,
            $this->base . '/env',
            3600,
            null,
            new BackupSelection($this->base . '/backup.sqlite'),
            new BackupCatalog($this->base . '/catalog.json'),
            new BackupRegistry($this->base . '/backup.sqlite'),
        );

        $restore = new VolumeRestoreService(
            $docker,
            $guard,
            null,
            new ProcessRunner(),
            $this->base . '/restore-work',
            ['image' => 'rames:test'],
            null,
            null,
            $this->base . '/env-restore',
            3600,
            null,
        );

        foreach ([$backup, $restore] as $service) {
            $overrides = $this->privateValue($service, 'resticOverrides');
            $this->assertSame('s3:https://service.example.test/rames/volume', $overrides['repository'] ?? null);
            $this->assertSame($passwordFile, $overrides['password_file'] ?? null);

            $envFiles = $this->privateValue($service, 'envFiles');
            $credentials = $this->privateValue($envFiles, 'credentials');
            $this->assertSame('SERVICE-ACCESS', $credentials['AWS_ACCESS_KEY_ID'] ?? null);
            $this->assertSame('service-secret', $credentials['AWS_SECRET_ACCESS_KEY'] ?? null);
            $this->assertSame('sg-sgp-1', $credentials['AWS_DEFAULT_REGION'] ?? null);
        }

        // Override eksplisit tetap menang, termasuk string kosong.
        $explicit = new VolumeRestoreService(
            $docker,
            $guard,
            null,
            new ProcessRunner(),
            $this->base . '/restore-work2',
            ['image' => 'rames:test', 'repository' => '', 'password_file' => ''],
            null,
            null,
            $this->base . '/env-restore2',
            3600,
            ['AWS_ACCESS_KEY_ID' => 'EXPLICIT'],
        );
        $overrides = $this->privateValue($explicit, 'resticOverrides');
        $this->assertSame('', $overrides['repository']);
        $this->assertSame('', $overrides['password_file']);
        $credentials = $this->privateValue($this->privateValue($explicit, 'envFiles'), 'credentials');
        $this->assertSame(['AWS_ACCESS_KEY_ID' => 'EXPLICIT'], $credentials);
    }

    private function privateValue(object $object, string $property): mixed
    {
        $class = new ReflectionClass($object);
        while (!$class->hasProperty($property) && $class->getParentClass() !== false) {
            $class = $class->getParentClass();
        }
        $prop = $class->getProperty($property);
        $prop->setAccessible(true);

        return $prop->getValue($object);
    }
}
