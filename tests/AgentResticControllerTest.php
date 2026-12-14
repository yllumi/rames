<?php
declare(strict_types=1);

namespace Tests;

use app\controller\AgentResticController;
use app\library\Agent\AgentRuntimeSettings;
use app\library\Backup\VolumeBackupRepo;
use app\library\Backup\VolumeBackupResticConfig;
use app\library\Relocate\MigrationResticConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use support\Request;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Endpoint agent `/system/restic-config` & `/system/restic-repo` — menulis
 * berkas 0600 di root server dan tidak pernah mengembalikan nilai rahasia.
 *
 * `RAMES_RESTIC_BASE_DIR` = seam uji (direktori temp), sehingga tidak ada
 * `secrets/`/`database/` runtime nyata yang tersentuh.
 */
class AgentResticControllerTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/rames_agent_restic_' . bin2hex(random_bytes(4));
        mkdir($this->base, 0777, true);
        putenv('RAMES_RESTIC_BASE_DIR=' . $this->base);
        putenv('RAMES_AGENT_SETTINGS_BASE_DIR=' . $this->base);
    }

    protected function tearDown(): void
    {
        putenv('RAMES_RESTIC_BASE_DIR');
        putenv('RAMES_AGENT_SETTINGS_BASE_DIR');
        $this->removeTree($this->base);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->removeTree($path . '/' . $entry);
        }
        @rmdir($path);
    }

    /** @param array<string,mixed> $payload */
    private function jsonRequest(string $path, array $payload): Request
    {
        $body = (string) json_encode($payload);

        return new Request(
            "POST {$path} HTTP/1.1\r\nHost: agent.test\r\nAccept: application/json\r\n"
            . "Content-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n\r\n"
            . $body
        );
    }

    public function testStoreWritesEnvAndPassphraseWithoutLeakingValues(): void
    {
        $controller = new AgentResticController();

        $response = $controller->store($this->jsonRequest('/system/restic-config', [
            'repository' => 's3:https://s3.example.test/rames/migration',
            'region' => 'sg-sgp-1',
            'access_key_id' => 'AKIA-EXAMPLE',
            'secret_access_key' => 'secret-value',
            'passphrase' => 'pass-value',
        ]));

        self::assertSame(200, $response->getStatusCode());
        $body = $response->rawBody();
        self::assertStringNotContainsString('secret-value', $body);
        self::assertStringNotContainsString('pass-value', $body);

        $json = json_decode($body, true);
        self::assertSame(0, $json['code'] ?? null);
        self::assertTrue($json['config']['has_passphrase'] ?? false);

        $envFile = MigrationResticConfig::filePath();
        self::assertFileExists($envFile);
        self::assertSame('0600', substr(sprintf('%o', fileperms($envFile)), -4));
        self::assertStringContainsString('RESTIC_MIGRATION_REPOSITORY=s3:https://s3.example.test/rames/migration', (string) file_get_contents($envFile));

        $passwordFile = MigrationResticConfig::passwordFilePath();
        self::assertFileExists($passwordFile);
        self::assertSame('0600', substr(sprintf('%o', fileperms($passwordFile)), -4));
        self::assertSame("pass-value\n", (string) file_get_contents($passwordFile));

        $loaded = MigrationResticConfig::load();
        self::assertSame('AKIA-EXAMPLE', $loaded['access_key_id']);
        self::assertTrue(MigrationResticConfig::configured());
    }

    public function testStoreRequiresPassphraseOnFirstWrite(): void
    {
        $controller = new AgentResticController();

        $response = $controller->store($this->jsonRequest('/system/restic-config', [
            'repository' => 's3:https://s3.example.test/rames/migration',
            'secret_access_key' => 'x',
        ]));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('passphrase', strtolower($response->rawBody()));
        self::assertFileDoesNotExist(MigrationResticConfig::filePath());
    }

    public function testStoreRejectsInvalidRepository(): void
    {
        $controller = new AgentResticController();

        $response = $controller->store($this->jsonRequest('/system/restic-config', [
            'repository' => 'http://example.test/no-scheme',
            'passphrase' => 'p',
        ]));

        self::assertSame(422, $response->getStatusCode());
        self::assertFileDoesNotExist(MigrationResticConfig::filePath());
    }

    public function testSettingsWritesUpdateAllowRootWithoutSecrets(): void
    {
        $controller = new AgentResticController();

        $response = $controller->settings($this->jsonRequest('/system/agent-settings', [
            'update_allow_root' => true,
        ]));

        self::assertSame(200, $response->getStatusCode());
        $json = json_decode($response->rawBody(), true);
        self::assertSame(0, $json['code'] ?? null);
        self::assertTrue($json['settings']['update_allow_root'] ?? false);

        $path = AgentRuntimeSettings::filePath();
        self::assertFileExists($path);
        self::assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        self::assertTrue(AgentRuntimeSettings::updateAllowRoot());

        // Bisa dimatikan lagi (nilai eksplisit false, bukan hapus).
        $controller->settings($this->jsonRequest('/system/agent-settings', ['update_allow_root' => false]));
        self::assertFalse(AgentRuntimeSettings::updateAllowRoot());
    }

    public function testSettingsRequiresBooleanField(): void
    {
        $controller = new AgentResticController();

        $response = $controller->settings($this->jsonRequest('/system/agent-settings', []));

        self::assertSame(422, $response->getStatusCode());
        self::assertFileDoesNotExist(AgentRuntimeSettings::filePath());
    }

    public function testRepoActionRejectsUnknownAction(): void
    {
        $controller = new AgentResticController();

        $response = $controller->repo($this->jsonRequest('/system/restic-repo', ['action' => 'delete']));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('status', $response->rawBody());
    }

    public function testRepoActionWithoutConfigReportsMissingRepository(): void
    {
        $controller = new AgentResticController();

        $response = $controller->repo($this->jsonRequest('/system/restic-repo', ['action' => 'status']));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('RESTIC_MIGRATION_REPOSITORY', $response->rawBody());
    }

    public function testStoreExplicitKindMigrationKeepsOldBehavior(): void
    {
        $controller = new AgentResticController();

        $response = $controller->store($this->jsonRequest('/system/restic-config', [
            'kind' => 'migration',
            'repository' => 's3:https://s3.example.test/rames/migration',
            'region' => 'sg-sgp-1',
            'access_key_id' => 'AKIA-EXAMPLE',
            'secret_access_key' => 'secret-value',
            'passphrase' => 'pass-value',
        ]));

        self::assertSame(200, $response->getStatusCode());
        $json = json_decode($response->rawBody(), true);
        self::assertSame(0, $json['code'] ?? null);
        self::assertFileExists(MigrationResticConfig::filePath());
        self::assertFileDoesNotExist(VolumeBackupResticConfig::filePath());
        self::assertFileDoesNotExist(VolumeBackupResticConfig::passwordFilePath());
    }

    public function testStoreRejectsUnknownKind(): void
    {
        $controller = new AgentResticController();

        $response = $controller->store($this->jsonRequest('/system/restic-config', [
            'kind' => 'bogus',
            'repository' => 's3:https://s3.example.test/rames/volume',
            'passphrase' => 'p',
        ]));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('kind', $response->rawBody());
        self::assertFileDoesNotExist(VolumeBackupResticConfig::filePath());
    }

    public function testVolumeStoreWritesFilesAndInitializesProbeWithoutSecrets(): void
    {
        $repo = new FakeVolumeBackupRepo('s3:https://s3.example.test/rames/volume', 4);
        $controller = new AgentResticController($repo);

        $response = $controller->store($this->jsonRequest('/system/restic-config', [
            'kind' => 'volume',
            'repository' => 's3:https://s3.example.test/rames/volume',
            'region' => 'sg-sgp-1',
            'access_key_id' => 'AKIA-VOLUME',
            'secret_access_key' => 'secret-volume',
            'passphrase' => 'pass-volume',
        ]));

        self::assertSame(200, $response->getStatusCode());
        $body = $response->rawBody();
        self::assertStringNotContainsString('secret-volume', $body);
        self::assertStringNotContainsString('pass-volume', $body);
        self::assertStringNotContainsString('AKIA-VOLUME', $body);

        $json = json_decode($body, true);
        self::assertSame(0, $json['code'] ?? null);
        self::assertSame('init', $json['action'] ?? null);
        self::assertSame('s3:https://s3.example.test/rames/volume', $json['repository'] ?? null);
        self::assertSame(4, $json['snapshots'] ?? null);
        self::assertTrue($json['config']['has_passphrase'] ?? false);

        $envFile = VolumeBackupResticConfig::filePath();
        self::assertFileExists($envFile);
        self::assertSame('0600', substr(sprintf('%o', fileperms($envFile)), -4));
        $envContent = (string) file_get_contents($envFile);
        self::assertStringContainsString('RESTIC_REPOSITORY=s3:https://s3.example.test/rames/volume', $envContent);
        self::assertStringContainsString('RESTIC_PASSWORD_FILE=' . VolumeBackupResticConfig::passwordFilePath(), $envContent);
        self::assertStringContainsString('AWS_ACCESS_KEY_ID=AKIA-VOLUME', $envContent);

        $passwordFile = VolumeBackupResticConfig::passwordFilePath();
        self::assertFileExists($passwordFile);
        self::assertSame('0600', substr(sprintf('%o', fileperms($passwordFile)), -4));
        self::assertSame("pass-volume\n", (string) file_get_contents($passwordFile));

        self::assertSame(1, $repo->initializeCalls);
        self::assertSame(1, $repo->probeCalls);
    }

    public function testVolumeStoreRequiresPassphraseOnFirstWrite(): void
    {
        $controller = new AgentResticController(new FakeVolumeBackupRepo('s3:https://s3.example.test/rames/volume', 0));

        $response = $controller->store($this->jsonRequest('/system/restic-config', [
            'kind' => 'volume',
            'repository' => 's3:https://s3.example.test/rames/volume',
        ]));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('passphrase', strtolower($response->rawBody()));
        self::assertFileDoesNotExist(VolumeBackupResticConfig::filePath());
        self::assertFileDoesNotExist(VolumeBackupResticConfig::passwordFilePath());
    }

    public function testVolumeStoreEmptyPassphraseKeepsExistingPasswordFile(): void
    {
        VolumeBackupResticConfig::writeFile(
            VolumeBackupResticConfig::passwordFilePath(),
            "old-passphrase\n"
        );

        $controller = new AgentResticController(new FakeVolumeBackupRepo('s3:https://s3.example.test/rames/volume', 1));

        $response = $controller->store($this->jsonRequest('/system/restic-config', [
            'kind' => 'volume',
            'repository' => 's3:https://s3.example.test/rames/volume',
            'passphrase' => '',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame("old-passphrase\n", (string) file_get_contents(VolumeBackupResticConfig::passwordFilePath()));
        $json = json_decode($response->rawBody(), true);
        self::assertTrue($json['config']['has_passphrase'] ?? false);
    }

    public function testVolumeStoreInitAlreadyExistsIsIdempotent(): void
    {
        $repo = new FakeVolumeBackupRepo('s3:https://s3.example.test/rames/volume', 2);
        $repo->initError = new RuntimeException('config file already exists');
        $controller = new AgentResticController($repo);

        $response = $controller->store($this->jsonRequest('/system/restic-config', [
            'kind' => 'volume',
            'repository' => 's3:https://s3.example.test/rames/volume',
            'passphrase' => 'p',
        ]));

        self::assertSame(200, $response->getStatusCode());
        $json = json_decode($response->rawBody(), true);
        self::assertSame(0, $json['code'] ?? null);
        self::assertSame(2, $json['snapshots'] ?? null);
        self::assertSame(1, $repo->probeCalls);
    }

    public function testVolumeStoreFailureRestoresPreviousFiles(): void
    {
        $oldEnv = "RESTIC_REPOSITORY=s3:https://old.example.test/bucket\nRESTIC_PASSWORD_FILE=/old/pass\n";
        $oldPass = "old-secret-pass\n";
        VolumeBackupResticConfig::writeFile(VolumeBackupResticConfig::filePath(), $oldEnv);
        VolumeBackupResticConfig::writeFile(VolumeBackupResticConfig::passwordFilePath(), $oldPass);

        $repo = new FakeVolumeBackupRepo('s3:https://new.example.test/rames/volume', 0);
        $repo->initError = new RuntimeException('restic gagal: Access Denied secret-volume pass-volume');
        $controller = new AgentResticController($repo);

        $response = $controller->store($this->jsonRequest('/system/restic-config', [
            'kind' => 'volume',
            'repository' => 's3:https://new.example.test/rames/volume',
            'access_key_id' => 'AKIA-VOLUME',
            'secret_access_key' => 'secret-volume',
            'passphrase' => 'pass-volume',
        ]));

        self::assertSame(422, $response->getStatusCode());
        $body = $response->rawBody();
        self::assertStringContainsString('"code":1', $body);
        self::assertStringNotContainsString('secret-volume', $body);
        self::assertStringNotContainsString('pass-volume', $body);

        self::assertSame($oldEnv, (string) file_get_contents(VolumeBackupResticConfig::filePath()));
        self::assertSame($oldPass, (string) file_get_contents(VolumeBackupResticConfig::passwordFilePath()));
        self::assertSame([], glob(VolumeBackupResticConfig::filePath() . '.tmp-*') ?: []);
        self::assertSame([], glob(VolumeBackupResticConfig::passwordFilePath() . '.tmp-*') ?: []);
    }

    public function testVolumeStoreProbeFailureLeavesNoNewFiles(): void
    {
        $repo = new FakeVolumeBackupRepo('s3:https://s3.example.test/rames/volume', 0);
        $repo->probeError = new RuntimeException('restic gagal: repository does not exist');
        $controller = new AgentResticController($repo);

        $response = $controller->store($this->jsonRequest('/system/restic-config', [
            'kind' => 'volume',
            'repository' => 's3:https://s3.example.test/rames/volume',
            'passphrase' => 'pass-volume',
        ]));

        self::assertSame(422, $response->getStatusCode());
        self::assertFileDoesNotExist(VolumeBackupResticConfig::filePath());
        self::assertFileDoesNotExist(VolumeBackupResticConfig::passwordFilePath());
    }

    public function testVolumeRepoStatusAndInit(): void
    {
        $repo = new FakeVolumeBackupRepo('s3:https://s3.example.test/rames/volume', 5);
        $controller = new AgentResticController($repo);

        $status = $controller->repo($this->jsonRequest('/system/restic-repo', [
            'kind' => 'volume',
            'action' => 'status',
        ]));
        self::assertSame(200, $status->getStatusCode());
        $statusJson = json_decode($status->rawBody(), true);
        self::assertSame(0, $statusJson['code'] ?? null);
        self::assertSame('status', $statusJson['action'] ?? null);
        self::assertSame('s3:https://s3.example.test/rames/volume', $statusJson['repository'] ?? null);
        self::assertSame(5, $statusJson['snapshots'] ?? null);
        self::assertSame(0, $repo->initializeCalls);

        $init = $controller->repo($this->jsonRequest('/system/restic-repo', [
            'kind' => 'volume',
            'action' => 'init',
        ]));
        self::assertSame(200, $init->getStatusCode());
        $initJson = json_decode($init->rawBody(), true);
        self::assertSame('init', $initJson['action'] ?? null);
        self::assertSame(5, $initJson['snapshots'] ?? null);
        self::assertSame(1, $repo->initializeCalls);
    }

    public function testVolumeRepoWithoutConfigMentionsVolumeEnvironment(): void
    {
        $controller = new AgentResticController();

        $response = $controller->repo($this->jsonRequest('/system/restic-repo', [
            'kind' => 'volume',
            'action' => 'status',
        ]));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('RESTIC_REPOSITORY', $response->rawBody());
        self::assertStringContainsString('volume', strtolower($response->rawBody()));
    }

    public function testRepoRejectsUnknownKind(): void
    {
        $controller = new AgentResticController();

        $response = $controller->repo($this->jsonRequest('/system/restic-repo', [
            'kind' => 'bogus',
            'action' => 'status',
        ]));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('kind', $response->rawBody());
    }

    // ------------------------------------------------------------------
    // Endpoint khusus volume (`/system/volume-restic-config` &
    // `/system/volume-restic-repo`) — agen lama menjawab 404 tanpa efek samping.
    // ------------------------------------------------------------------

    public function testVolumeConfigEndpointWritesVolumeFilesNotMigration(): void
    {
        $repo = new FakeVolumeBackupRepo('s3:https://s3.example.test/rames/volume', 3);
        $controller = new AgentResticController($repo);

        $response = $controller->storeVolume($this->jsonRequest('/system/volume-restic-config', [
            'repository' => 's3:https://s3.example.test/rames/volume',
            'region' => 'sg-sgp-1',
            'access_key_id' => 'AKIA-VOLUME',
            'secret_access_key' => 'secret-volume',
            'passphrase' => 'pass-volume',
        ]));

        self::assertSame(200, $response->getStatusCode());
        $body = $response->rawBody();
        self::assertStringNotContainsString('secret-volume', $body);
        self::assertStringNotContainsString('pass-volume', $body);
        self::assertStringNotContainsString('AKIA-VOLUME', $body);

        $json = json_decode($body, true);
        self::assertSame(0, $json['code'] ?? null);
        self::assertSame('init', $json['action'] ?? null);
        self::assertSame('s3:https://s3.example.test/rames/volume', $json['repository'] ?? null);
        self::assertSame(3, $json['snapshots'] ?? null);
        self::assertTrue($json['config']['has_passphrase'] ?? false);

        self::assertFileExists(VolumeBackupResticConfig::filePath());
        self::assertFileExists(VolumeBackupResticConfig::passwordFilePath());
        self::assertSame('0600', substr(sprintf('%o', fileperms(VolumeBackupResticConfig::filePath())), -4));
        self::assertSame('0600', substr(sprintf('%o', fileperms(VolumeBackupResticConfig::passwordFilePath())), -4));
        self::assertFileDoesNotExist(MigrationResticConfig::filePath());
        self::assertFileDoesNotExist(MigrationResticConfig::passwordFilePath());
        self::assertSame(1, $repo->initializeCalls);
        self::assertSame(1, $repo->probeCalls);
    }

    public function testVolumeConfigEndpointPayloadErrorsHaveNoSideEffects(): void
    {
        $controller = new AgentResticController(new FakeVolumeBackupRepo('s3:https://s3.example.test/rames/volume', 0));

        $invalid = $controller->storeVolume(new Request(
            "POST /system/volume-restic-config HTTP/1.1\r\nHost: agent.test\r\n"
            . "Content-Type: application/json\r\nContent-Length: 3\r\n\r\nnot"
        ));
        self::assertSame(400, $invalid->getStatusCode());
        self::assertFileDoesNotExist(VolumeBackupResticConfig::filePath());
        self::assertFileDoesNotExist(VolumeBackupResticConfig::passwordFilePath());
        self::assertFileDoesNotExist(MigrationResticConfig::filePath());

        $missingPassphrase = $controller->storeVolume($this->jsonRequest('/system/volume-restic-config', [
            'repository' => 's3:https://s3.example.test/rames/volume',
        ]));
        self::assertSame(422, $missingPassphrase->getStatusCode());
        self::assertStringContainsString('passphrase', strtolower($missingPassphrase->rawBody()));
        self::assertFileDoesNotExist(VolumeBackupResticConfig::filePath());
        self::assertFileDoesNotExist(VolumeBackupResticConfig::passwordFilePath());
        self::assertFileDoesNotExist(MigrationResticConfig::filePath());
    }

    public function testVolumeConfigEndpointRollsBackOnFailure(): void
    {
        $oldEnv = "RESTIC_REPOSITORY=s3:https://old.example.test/bucket\n";
        $oldPass = "old-secret-pass\n";
        VolumeBackupResticConfig::writeFile(VolumeBackupResticConfig::filePath(), $oldEnv);
        VolumeBackupResticConfig::writeFile(VolumeBackupResticConfig::passwordFilePath(), $oldPass);

        $repo = new FakeVolumeBackupRepo('s3:https://new.example.test/rames/volume', 0);
        $repo->probeError = new RuntimeException('restic gagal: secret-volume');
        $controller = new AgentResticController($repo);

        $response = $controller->storeVolume($this->jsonRequest('/system/volume-restic-config', [
            'repository' => 's3:https://new.example.test/rames/volume',
            'secret_access_key' => 'secret-volume',
            'passphrase' => 'pass-volume',
        ]));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('"code":1', $response->rawBody());
        self::assertStringNotContainsString('secret-volume', $response->rawBody());
        self::assertStringNotContainsString('pass-volume', $response->rawBody());
        self::assertSame($oldEnv, (string) file_get_contents(VolumeBackupResticConfig::filePath()));
        self::assertSame($oldPass, (string) file_get_contents(VolumeBackupResticConfig::passwordFilePath()));
        self::assertFileDoesNotExist(MigrationResticConfig::filePath());
        self::assertFileDoesNotExist(MigrationResticConfig::passwordFilePath());
    }

    public function testVolumeRepoEndpointStatusAndInit(): void
    {
        $repo = new FakeVolumeBackupRepo('s3:https://s3.example.test/rames/volume', 5);
        $controller = new AgentResticController($repo);

        $status = $controller->repoVolume($this->jsonRequest('/system/volume-restic-repo', [
            'action' => 'status',
        ]));
        self::assertSame(200, $status->getStatusCode());
        $statusJson = json_decode($status->rawBody(), true);
        self::assertSame(0, $statusJson['code'] ?? null);
        self::assertSame('status', $statusJson['action'] ?? null);
        self::assertSame('s3:https://s3.example.test/rames/volume', $statusJson['repository'] ?? null);
        self::assertSame(5, $statusJson['snapshots'] ?? null);
        self::assertSame(0, $repo->initializeCalls);

        $init = $controller->repoVolume($this->jsonRequest('/system/volume-restic-repo', [
            'action' => 'init',
        ]));
        self::assertSame(200, $init->getStatusCode());
        $initJson = json_decode($init->rawBody(), true);
        self::assertSame('init', $initJson['action'] ?? null);
        self::assertSame(5, $initJson['snapshots'] ?? null);
        self::assertSame(1, $repo->initializeCalls);
    }

    public function testVolumeRepoEndpointRejectsUnknownOrMissingAction(): void
    {
        $controller = new AgentResticController(new FakeVolumeBackupRepo('s3:https://s3.example.test/rames/volume', 0));

        foreach ([['action' => 'delete'], [], ['action' => ['status']]] as $payload) {
            $response = $controller->repoVolume($this->jsonRequest('/system/volume-restic-repo', $payload));
            self::assertSame(422, $response->getStatusCode());
            self::assertSame(1, json_decode($response->rawBody(), true)['code'] ?? null);
            self::assertStringContainsString('status', $response->rawBody());
        }
    }

    public function testVolumeRepoEndpointWithoutConfigMentionsVolumeEnvironment(): void
    {
        $controller = new AgentResticController();

        $response = $controller->repoVolume($this->jsonRequest('/system/volume-restic-repo', [
            'action' => 'status',
        ]));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('RESTIC_REPOSITORY', $response->rawBody());
        self::assertStringContainsString('volume', strtolower($response->rawBody()));
    }
}

/**
 * Seam uji `VolumeBackupRepo` — tanpa Docker/restic nyata.
 */
class FakeVolumeBackupRepo extends VolumeBackupRepo
{
    public int $initializeCalls = 0;
    public int $probeCalls = 0;
    public ?RuntimeException $initError = null;
    public ?RuntimeException $probeError = null;

    public function __construct(private string $repo, private int $snapshots = 0)
    {
    }

    public function repository(): string
    {
        return $this->repo;
    }

    public function configured(): bool
    {
        return true;
    }

    public function assertConfigured(): void
    {
    }

    public function probe(): array
    {
        $this->probeCalls++;
        if ($this->probeError !== null) {
            throw $this->probeError;
        }

        return ['repository' => $this->repo, 'snapshots' => $this->snapshots];
    }

    public function initialize(): array
    {
        $this->initializeCalls++;
        if ($this->initError !== null) {
            throw $this->initError;
        }

        return ['repository' => $this->repo, 'initialized' => true];
    }
}
