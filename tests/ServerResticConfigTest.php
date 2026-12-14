<?php
declare(strict_types=1);

namespace Tests;

use app\library\Relocate\ServerResticConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Gabungan input form restic migrasi **global** (control plane): field rahasia
 * kosong = pertahankan, `restic_clear` = hapus, dan server lokal tidak pernah
 * didorong ke agent.
 */
class ServerResticConfigTest extends TestCase
{
    public function testBlankSecretsKeepStoredValues(): void
    {
        $existing = [
            'repository' => 's3:https://s3.example.test/rames/migration',
            'region' => 'sg-sgp-1',
            'access_key_id' => 'AKIA-OLD',
            'secret_access_key' => 'secret-old',
            'passphrase' => 'pass-old',
            'updated_at' => '2026-01-01T00:00:00+00:00',
        ];

        $merged = ServerResticConfig::merge(
            ServerResticConfig::fromForm([
                'restic_repository' => '',
                'restic_region' => 'sg-sgp-1',
                'restic_access_key_id' => '',
                'restic_secret_access_key' => '',
                'restic_passphrase' => '',
            ]),
            $existing
        );

        $this->assertNotNull($merged);
        $this->assertSame('AKIA-OLD', $merged['access_key_id']);
        $this->assertSame('secret-old', $merged['secret_access_key']);
        $this->assertSame('pass-old', $merged['passphrase']);
        $this->assertSame('s3:https://s3.example.test/rames/migration', $merged['repository']);
    }

    public function testClearRemovesWholeConfig(): void
    {
        $merged = ServerResticConfig::merge(
            ServerResticConfig::fromForm(['restic_clear' => '1']),
            ['repository' => 's3:https://s3.example.test/rames/migration', 'passphrase' => 'x']
        );

        $this->assertNull($merged);
    }

    public function testSubmittedDetectsAnyResticField(): void
    {
        $this->assertFalse(ServerResticConfig::submitted(['name' => 'a']));
        $this->assertTrue(ServerResticConfig::submitted(['restic_repository' => '']));
        $this->assertTrue(ServerResticConfig::submitted(['restic_clear' => '1']));
    }

    public function testCompleteRequiresRepositoryAndPassphrase(): void
    {
        $this->assertFalse(ServerResticConfig::isComplete(null));
        $this->assertFalse(ServerResticConfig::isComplete(['repository' => 's3:https://x.test/a']));
        $this->assertTrue(ServerResticConfig::isComplete([
            'repository' => 's3:https://x.test/a',
            'passphrase' => 'p',
        ]));
    }

    public function testInvalidRepositoryIsRejectedWithActionableMessage(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tidak boleh memuat kredensial');

        ServerResticConfig::merge(
            ServerResticConfig::fromForm([
                'restic_repository' => 's3:https://user:pass@x.test/a',
                'restic_passphrase' => 'p',
            ]),
            null
        );
    }

    public function testSyncRejectsLocalServerWithoutNetworkCall(): void
    {
        $result = ServerResticConfig::sync(
            ['id' => 'local', 'kind' => 'local'],
            ['repository' => 's3:https://x.test/a', 'passphrase' => 'p'],
            'status'
        );

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Server lokal', $result['error']);
    }

    public function testSyncDefaultsToInitAction(): void
    {
        $result = ServerResticConfig::sync(
            ['id' => 'local', 'kind' => 'local'],
            ['repository' => 's3:https://x.test/a', 'passphrase' => 'p']
        );

        $this->assertSame('init', $result['action'], 'default aksi repo migrasi = init (idempoten + probe)');
    }

    public function testSyncRequiresCompleteConfig(): void
    {
        $result = ServerResticConfig::sync(
            ['id' => 'srv-a', 'kind' => 'agent', 'base_url' => 'https://a.test:8443', 'token' => 'agt_x'],
            ['repository' => 's3:https://x.test/a'],
            'status'
        );

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('belum lengkap', $result['error']);
    }
}
