<?php
declare(strict_types=1);

namespace Tests;

use app\library\Relocate\MigrationRepo;
use app\library\Relocate\MigrationResticConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Konfigurasi restic migrasi yang dikelola dashboard: normalisasi/validasi,
 * penulisan berkas 0600, dan presedensi berkas atas env di `MigrationRepo`.
 *
 * Semua berkas di `/tmp` (larangan #15: jangan menyentuh `secrets/`/`database/`
 * runtime nyata).
 */
class MigrationResticConfigTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/rames_restic_cfg_' . bin2hex(random_bytes(4));
        mkdir($this->base, 0777, true);
        putenv('RAMES_RESTIC_BASE_DIR=' . $this->base);
    }

    protected function tearDown(): void
    {
        putenv('RAMES_RESTIC_BASE_DIR');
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

    public function testNormalizeRejectsCredentialInRepositoryAndControlChars(): void
    {
        try {
            MigrationResticConfig::normalize(['repository' => 's3:https://user:pass@example.test/bucket/repo']);
            $this->fail('repository dengan userinfo harus ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tidak boleh memuat kredensial', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('karakter kontrol');
        MigrationResticConfig::normalize(['repository' => 's3:https://example.test/bucket', 'passphrase' => "a\nb"]);
    }

    public function testWriteLoadRoundTripKeepsSecretsOutOfPublicView(): void
    {
        $config = MigrationResticConfig::normalize([
            'repository' => 's3:https://sg-s3.example.test/rames/migration',
            'region' => 'sg-sgp-1',
            'access_key_id' => 'AKIAEXAMPLE123',
            'secret_access_key' => 'secret-value-123',
            'passphrase' => 'passphrase-rahasia',
        ]);

        $passwordFile = MigrationResticConfig::passwordFilePath();
        MigrationResticConfig::writeFile($passwordFile, $config['passphrase'] . "\n");
        MigrationResticConfig::writeFile(
            MigrationResticConfig::filePath(),
            MigrationResticConfig::renderEnv($config, $passwordFile)
        );

        $this->assertSame('0600', substr(sprintf('%o', fileperms(MigrationResticConfig::filePath())), -4));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($passwordFile)), -4));

        $loaded = MigrationResticConfig::load();
        $this->assertSame('s3:https://sg-s3.example.test/rames/migration', $loaded['repository']);
        $this->assertSame('sg-sgp-1', $loaded['region']);
        $this->assertSame('AKIAEXAMPLE123', $loaded['access_key_id']);
        $this->assertSame('secret-value-123', $loaded['secret_access_key']);
        $this->assertTrue(MigrationResticConfig::configured());

        $public = MigrationResticConfig::publicView([
            'repository' => $loaded['repository'],
            'region' => $loaded['region'],
            'access_key_id' => $loaded['access_key_id'],
            'secret_access_key' => $loaded['secret_access_key'],
            'passphrase' => 'passphrase-rahasia',
        ]);
        $this->assertStringNotContainsString('secret-value-123', (string) json_encode($public));
        $this->assertStringNotContainsString('passphrase-rahasia', (string) json_encode($public));
        $this->assertTrue($public['has_secret_key']);
        $this->assertSame(MigrationResticConfig::fingerprint('AKIAEXAMPLE123'), $public['access_key_fingerprint']);
    }

    public function testMigrationRepoPrefersFileConfigOverEnv(): void
    {
        $config = MigrationResticConfig::normalize([
            'repository' => 's3:https://file.example.test/rames/migration',
            'access_key_id' => 'AKIAFILE',
            'secret_access_key' => 'secret-file',
            'region' => 'sg-sgp-1',
        ]);
        $passwordFile = MigrationResticConfig::passwordFilePath();
        MigrationResticConfig::writeFile($passwordFile, "passphrase\n");
        MigrationResticConfig::writeFile(
            MigrationResticConfig::filePath(),
            MigrationResticConfig::renderEnv($config, $passwordFile)
        );

        $repo = new MigrationRepo();

        $this->assertSame('s3:https://file.example.test/rames/migration', $repo->repository());
        $this->assertSame($passwordFile, $repo->passwordFile());
    }

    public function testMigrationRepoExplicitArgumentsStillWin(): void
    {
        MigrationResticConfig::writeFile(
            MigrationResticConfig::filePath(),
            MigrationResticConfig::renderEnv(
                MigrationResticConfig::normalize([
                    'repository' => 's3:https://file.example.test/rames/migration',
                    'passphrase' => 'x',
                ]),
                MigrationResticConfig::passwordFilePath()
            )
        );

        $explicit = $this->base . '/explicit-password';
        file_put_contents($explicit, 'p');

        $repo = new MigrationRepo('s3:https://explicit.example.test/rames/migration', $explicit);

        $this->assertSame('s3:https://explicit.example.test/rames/migration', $repo->repository());
        $this->assertSame($explicit, $repo->passwordFile());
    }
}
