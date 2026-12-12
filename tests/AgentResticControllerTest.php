<?php
declare(strict_types=1);

namespace Tests;

use app\controller\AgentResticController;
use app\library\Agent\AgentRuntimeSettings;
use app\library\Relocate\MigrationResticConfig;
use PHPUnit\Framework\TestCase;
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
}
