<?php
declare(strict_types=1);

namespace Tests;

use app\library\Server\ServerBackupResticConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Test {@see ServerBackupResticConfig}: konfigurasi restic backup volume per
 * server agent (`servers.backup_restic`), terpisah dari repo migrasi global.
 */
class ServerBackupResticConfigTest extends TestCase
{
    public function testFormFieldsAvoidLowercaseSecretAndMapToStoredKeys(): void
    {
        foreach (ServerBackupResticConfig::FORM_FIELDS as $field) {
            self::assertStringNotContainsString('secret', $field, 'nama field HTML tidak boleh memuat kata secret');
            self::assertStringStartsWith('backup_restic_', $field);
        }

        $post = [
            'backup_restic_repository' => ' s3:https://s3.example.test/rames/volume-backup ',
            'backup_restic_region' => 'sg-sgp-1',
            'backup_restic_access_key_id' => 'AKIA-1',
            'backup_restic_s3_access_key' => 'secret-1',
            'backup_restic_passphrase' => 'pass-1',
        ];
        self::assertTrue(ServerBackupResticConfig::submitted($post));
        self::assertFalse(ServerBackupResticConfig::submitted(['name' => 'a']));

        $input = ServerBackupResticConfig::fromForm($post);
        self::assertSame('s3:https://s3.example.test/rames/volume-backup', $input['repository']);
        self::assertSame('secret-1', $input['secret_access_key']);
        self::assertSame('pass-1', $input['passphrase']);
    }

    public function testBlankFieldsKeepStoredValuesAndNormalize(): void
    {
        $existing = [
            'repository' => 's3:https://s3.example.test/rames/volume-backup',
            'region' => 'sg-sgp-1',
            'access_key_id' => 'AKIA-OLD',
            'secret_access_key' => 'secret-old',
            'passphrase' => 'pass-old',
            'updated_at' => '2026-01-01T00:00:00+00:00',
            'synced_at' => '2026-01-01T00:00:00+00:00',
            'sync_error' => '',
        ];

        $merged = ServerBackupResticConfig::merge(
            ServerBackupResticConfig::fromForm([
                'backup_restic_repository' => '',
                'backup_restic_region' => '',
                'backup_restic_access_key_id' => '',
                'backup_restic_s3_access_key' => '',
                'backup_restic_passphrase' => '',
            ]),
            $existing
        );

        self::assertNotNull($merged);
        self::assertSame('AKIA-OLD', $merged['access_key_id']);
        self::assertSame('secret-old', $merged['secret_access_key']);
        self::assertSame('pass-old', $merged['passphrase']);
        self::assertSame('s3:https://s3.example.test/rames/volume-backup', $merged['repository']);
        self::assertSame('2026-01-01T00:00:00+00:00', $merged['synced_at']);
    }

    public function testMergeReturnsNullWhenNothingConfigured(): void
    {
        self::assertNull(ServerBackupResticConfig::merge(
            ServerBackupResticConfig::fromForm([]),
            null
        ));
    }

    public function testInvalidRepositoryRejected(): void
    {
        $this->expectException(RuntimeException::class);

        ServerBackupResticConfig::merge(
            ServerBackupResticConfig::fromForm([
                'backup_restic_repository' => 'http://s3.example.test/bucket',
                'backup_restic_passphrase' => 'pass-1',
            ]),
            null
        );
    }

    public function testPublicViewHidesSecrets(): void
    {
        $view = ServerBackupResticConfig::publicView([
            'repository' => 's3:https://s3.example.test/rames/volume-backup',
            'region' => 'sg-sgp-1',
            'access_key_id' => 'AKIA-1',
            'secret_access_key' => 'secret-1',
            'passphrase' => 'pass-1',
            'updated_at' => '2026-01-01T00:00:00+00:00',
        ]);

        self::assertSame('s3:https://s3.example.test/rames/volume-backup', $view['repository']);
        self::assertTrue($view['has_secret_key']);
        self::assertTrue($view['has_passphrase']);
        self::assertArrayNotHasKey('secret_access_key', $view);
        self::assertArrayNotHasKey('passphrase', $view);
        $encoded = (string) json_encode($view);
        self::assertStringNotContainsString('secret-1', $encoded);
        self::assertStringNotContainsString('pass-1', $encoded);
    }

    public function testCompleteRequiresRepositoryAndPassphrase(): void
    {
        self::assertFalse(ServerBackupResticConfig::isComplete(null));
        self::assertFalse(ServerBackupResticConfig::isComplete(['repository' => 's3:https://x.test/a']));
        self::assertTrue(ServerBackupResticConfig::isComplete([
            'repository' => 's3:https://x.test/a',
            'passphrase' => 'p',
        ]));
    }

    public function testSyncRejectsLocalServerAndIncompleteConfig(): void
    {
        $local = ServerBackupResticConfig::sync(
            ['id' => 'local', 'kind' => 'local'],
            ['repository' => 's3:https://x.test/a', 'passphrase' => 'p']
        );
        self::assertFalse($local['ok']);
        self::assertSame('init', $local['action']);
        self::assertStringContainsString('Server lokal', $local['error']);

        $incomplete = ServerBackupResticConfig::sync(
            ['id' => 'srv-a', 'kind' => 'agent', 'base_url' => 'https://a.test:8443', 'token' => 'agt_x'],
            ['repository' => 's3:https://x.test/a']
        );
        self::assertFalse($incomplete['ok']);
        self::assertStringContainsString('belum lengkap', $incomplete['error']);
    }
}
