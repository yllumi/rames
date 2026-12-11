<?php
declare(strict_types=1);

namespace Tests;

use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use app\library\Support\ProcessRunner;
use PHPUnit\Framework\TestCase;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Kode keluar `cli/relocate.php claim|inventory` (fase 3 relokasi).
 *
 * Semantik yang dikunci (R-5 — jangan diubah per subcommand):
 *  - **1** = opsi/argumen tidak dikenal (penggunaan salah) atau kegagalan nyata
 *    (claim dengan app `failed`);
 *  - **2** = konfigurasi kurang/tidak sah (`--server` wajib, server tak ada /
 *    bukan agent / tidak terjangkau);
 *  - **0** = sukses.
 *
 * Semua uji memakai basis data **temp** (`RAMES_DB_DIR`/`DATABASE_PATH`) dan
 * tidak pernah menghubungi agen nyata: `claim --app` yang tak ada gagal
 * **sebelum** HTTP, dan `inventory` memakai server id yang tak dikenal.
 */
class CliRelocateClaimTest extends TestCase
{
    private string $work = '';

    private string $serverId = '';

    protected function setUp(): void
    {
        SqliteDatabase::reset();

        $this->work = sys_get_temp_dir() . '/rames_cli_relocate_' . bin2hex(random_bytes(4));
        mkdir($this->work . '/database', 0777, true);
        file_put_contents($this->work . '/migration-password', 'passphrase-uji');

        $servers = new ServerStore($this->work . '/database/rames.sqlite');
        $server = $servers->create([
            'id' => 'srv-cli',
            'name' => 'srv-cli',
            'kind' => 'agent',
            'enabled' => true,
            'base_url' => 'https://srv-cli.test:8443',
            'token' => 'agt_cli_uji',
            'capabilities' => ['deploy', 'adopt', 'migration_push', 'migration_pull'],
            'agent_version' => '0.1.0',
            'min_control_plane_version' => '0.1.0',
        ]);
        $this->serverId = (string) $server['id'];
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        self::removeTree($this->work);
    }

    public function testUnknownOptionExitsWithUsageCodeOne(): void
    {
        $result = $this->runCli(['claim', '--server=' . $this->serverId, '--bogus']);

        $this->assertSame(1, $result['code'], $result['stderr']);
        $this->assertStringContainsString('Opsi tidak dikenal', $result['stderr']);
        $this->assertStringContainsString('claim', $result['stderr'], 'usage ikut dicetak');
    }

    public function testClaimWithoutServerExitsWithConfigurationCodeTwo(): void
    {
        $result = $this->runCli(['claim']);

        $this->assertSame(2, $result['code'], $result['stderr']);
        $this->assertStringContainsString('--server', $result['stderr']);
    }

    public function testClaimWithFailedAppExitsOne(): void
    {
        $result = $this->runCli(['claim', '--server=' . $this->serverId, '--app=tidak-ada']);

        $this->assertSame(1, $result['code'], $result['stdout'] . $result['stderr']);
        $this->assertStringContainsString('failed', $result['stderr']);
        $this->assertStringContainsString('tidak ditemukan', $result['stderr']);
    }

    /** Tidak ada app lokal ⇒ sukses tanpa HTTP (tidak ada satu app pun disentuh). */
    public function testClaimWithNoLocalAppsExitsZero(): void
    {
        $result = $this->runCli(['claim', '--server=' . $this->serverId]);

        $this->assertSame(0, $result['code'], $result['stderr']);
        $this->assertStringContainsString('server', $result['stdout']);
    }

    public function testInventoryWithoutServerExitsTwo(): void
    {
        $result = $this->runCli(['inventory']);

        $this->assertSame(2, $result['code'], $result['stderr']);
        $this->assertStringContainsString('--server', $result['stderr']);
    }

    public function testAgentifyWithoutAppExitsWithConfigurationCodeTwo(): void
    {
        $result = $this->runCli(['agentify']);

        $this->assertSame(2, $result['code'], $result['stderr']);
        $this->assertStringContainsString('--app', $result['stderr']);
    }

    /** App tak dikenal = preflight gagal (konfigurasi) ⇒ exit 2, tanpa efek samping. */
    public function testAgentifyWithUnknownAppExitsTwo(): void
    {
        $result = $this->runCli(['agentify', '--app=tidak-ada', '--dry-run']);

        $this->assertSame(2, $result['code'], $result['stdout'] . $result['stderr']);
        $this->assertStringContainsString('App tidak ditemukan', $result['stderr']);
        $this->assertSame('', trim($result['stdout']), 'preflight gagal tidak boleh mencetak rencana');
    }

    public function testUsageMentionsAgentifyCommand(): void
    {
        $result = $this->runCli([]);

        $this->assertSame(1, $result['code'], $result['stderr']);
        $this->assertStringContainsString('agentify --app=<id>', $result['stderr']);
    }

    public function testUsageMentionsLocalizeCommand(): void
    {
        $result = $this->runCli([]);

        $this->assertSame(1, $result['code'], $result['stderr']);
        $this->assertStringContainsString('localize --server=', $result['stderr']);
    }

    /**
     * Usage `migrate` hanya mengiklankan `--to=<server_id>`; target `local`
     * ditolak (exit 2) sehingga tidak boleh muncul sebagai pilihan
     * (`--to=<server_id|local>`).
     */
    public function testUsageDocumentsMigrateTargetAsServerOnly(): void
    {
        $result = $this->runCli([]);

        $this->assertSame(1, $result['code'], $result['stderr']);
        $this->assertStringContainsString('migrate --app=<id> --to=<server_id>', $result['stderr']);
        $this->assertStringContainsString('--to=local` ditolak', $result['stderr']);
        $this->assertStringNotContainsString('--to=<server_id|local>', $result['stderr']);
    }

    public const LOCALIZE_DISABLED = 'localize dinonaktifkan: dashboard tidak lagi menjadi target deploy; '
        . 'gunakan php cli/relocate.php agentify --app=<id> (host/daemon sama) atau migrate ke server agent lain';

    public function testLocalizeIsDisabledEvenWithoutServer(): void
    {
        $result = $this->runCli(['localize']);

        $this->assertSame(2, $result['code'], $result['stderr']);
        $this->assertSame(self::LOCALIZE_DISABLED, trim($result['stderr']));
    }

    public function testLocalizeWithUnknownServerIsDisabledWithExitTwo(): void
    {
        $result = $this->runCli(['localize', '--server=tidak-ada']);

        $this->assertSame(2, $result['code'], $result['stdout'] . $result['stderr']);
        $this->assertStringContainsString('localize dinonaktifkan', $result['stderr']);
    }

    public function testLocalizeLocalServerIsDisabledWithExitTwo(): void
    {
        $result = $this->runCli(['localize', '--server=local']);

        $this->assertSame(2, $result['code'], $result['stdout'] . $result['stderr']);
        $this->assertStringContainsString('agentify', $result['stderr']);
    }

    public function testLocalizeWithFailedAppIsDisabledWithExitTwo(): void
    {
        $result = $this->runCli(['localize', '--server=' . $this->serverId, '--app=tidak-ada']);

        $this->assertSame(2, $result['code'], $result['stdout'] . $result['stderr']);
        $this->assertStringContainsString('relocate.php agentify', $result['stderr']);
    }

    public function testLocalizeDryRunIsDisabledWithExitTwo(): void
    {
        $result = $this->runCli(['localize', '--server=' . $this->serverId, '--dry-run']);

        $this->assertSame(2, $result['code'], $result['stdout'] . $result['stderr']);
        $this->assertStringContainsString('localize dinonaktifkan', $result['stderr']);
        $this->assertSame('', trim($result['stdout']), 'tidak ada output perencanaan');
    }

    public function testInventoryWithUnknownServerExitsTwo(): void
    {
        $result = $this->runCli(['inventory', '--server=tidak-ada']);

        $this->assertSame(2, $result['code'], $result['stdout'] . $result['stderr']);
        $this->assertStringContainsString('Gagal membaca inventaris', $result['stderr']);
    }

    /**
     * @param array<int,string> $args argumen setelah `cli/relocate.php`
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function runCli(array $args): array
    {
        return (new ProcessRunner())->run(
            array_merge([PHP_BINARY, dirname(__DIR__) . '/cli/relocate.php'], $args),
            dirname(__DIR__),
            120,
            [
                'RAMES_DB_DIR' => $this->work . '/database',
                'DATABASE_PATH' => $this->work . '/database',
                'APPS_PATH' => $this->work . '/apps',
                'RAMES_RUNTIME_PATH' => $this->work . '/runtime',
                'RESTIC_MIGRATION_REPOSITORY' => 's3:https://s3.example.test/bucket/rames-migration',
                'RESTIC_MIGRATION_PASSWORD_FILE' => $this->work . '/migration-password',
            ]
        );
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
