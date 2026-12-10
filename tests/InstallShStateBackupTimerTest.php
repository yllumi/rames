<?php
declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;

/**
 * Regression untuk wiring timer backup STATE dashboard (Fase 1 relokasi):
 *  - `host/relocate-backup.sh` (pembungkus `php cli/relocate.php backup`);
 *  - `host/systemd/state-backup.{service,timer}`;
 *  - pemanggilan `install_state_backup_timer()` di `host/install.sh`.
 *
 * Hanya membaca berkas — tidak menjalankan installer, systemd, atau Docker
 * (tidak menyentuh `/etc`, `.env`, maupun data runtime).
 */
class InstallShStateBackupTimerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('wiring host hanya untuk POSIX (bash/systemd)');
        }
        if (self::which('bash') === null) {
            $this->markTestSkipped('butuh bash untuk memeriksa skrip');
        }

        $this->root = dirname(__DIR__);
    }

    public function testSkripDanUnitBackupStateKonsisten(): void
    {
        foreach ([
            $this->root . '/host/relocate-backup.sh',
            $this->root . '/host/systemd/state-backup.service',
            $this->root . '/host/systemd/state-backup.timer',
        ] as $file) {
            $this->assertFileExists($file);
        }

        foreach ([$this->root . '/host/relocate-backup.sh', $this->root . '/host/install.sh'] as $script) {
            $result = $this->runBash(['-n', $script]);
            $this->assertSame(0, $result['code'], 'bash -n ' . basename($script) . ': ' . $result['stderr']);
            $this->assertSame('', trim($result['stderr']), 'bash -n harus senyap: ' . $script);
        }

        $script = (string) file_get_contents($this->root . '/host/relocate-backup.sh');
        $this->assertStringContainsString('timeout --signal=TERM "$STATE_BACKUP_TIMEOUT"', $script);
        $this->assertStringContainsString('php cli/relocate.php backup', $script);
        $this->assertStringContainsString("{{.State.Running}}", $script);
        $this->assertStringContainsString('runtime/state-backup/status.json', $script, 'pesan gagal wajib menunjuk status.json');

        $service = (string) file_get_contents($this->root . '/host/systemd/state-backup.service');
        $this->assertMatchesRegularExpression('/^Type=oneshot$/m', $service);
        $this->assertMatchesRegularExpression('/^EnvironmentFile=-\/etc\/rames\/state-backup\.env$/m', $service);
        $this->assertMatchesRegularExpression('/^ExecStart=\/usr\/local\/bin\/rames-state-backup\.sh$/m', $service);
        $this->assertMatchesRegularExpression('/^After=network-online\.target$/m', $service);

        $timer = (string) file_get_contents($this->root . '/host/systemd/state-backup.timer');
        $this->assertMatchesRegularExpression('/^OnCalendar=\*-\*-\* 03:15:00$/m', $timer, 'timer harian 03:15 (hindari 02:30 volume-backup)');
        $this->assertMatchesRegularExpression('/^RandomizedDelaySec=300$/m', $timer);
        $this->assertMatchesRegularExpression('/^Persistent=true$/m', $timer);
        $this->assertMatchesRegularExpression('/^WantedBy=timers\.target$/m', $timer);
    }

    public function testInstallShMemanggilPemasangTimerStateBackup(): void
    {
        $installer = (string) file_get_contents($this->root . '/host/install.sh');

        $this->assertStringContainsString('install_state_backup_timer() {', $installer, 'fungsi pemasang wajib ada');
        $this->assertStringContainsString('install -m 0755 "$script_src" "$script_dst"', $installer);
        $this->assertStringContainsString('/usr/local/bin/rames-state-backup.sh', $installer);
        $this->assertStringContainsString('systemctl enable --now state-backup.timer', $installer);

        // Env host hanya ditulis bila belum ada — rerun installer (upgrade) tidak
        // boleh mengembalikan STATE_BACKUP_TIMEOUT yang sudah dinaikkan operator
        // (kalau kembali ke 2100, `timeout` memutus CLI sebelum ia melapor).
        $guard = 'if [ ! -f "$env_dst" ]; then';
        $this->assertStringContainsString($guard, $installer, 'env host wajib ditulis hanya bila belum ada');
        $this->assertStringContainsString('sudah ada — dipertahankan', $installer);
        $this->assertGreaterThan(
            (int) strpos($installer, $guard),
            (int) strpos($installer, 'cat > "$env_dst"', (int) strpos($installer, $guard)),
            'penulisan env host wajib berada di dalam guard'
        );

        $calls = preg_match_all('/^\s*install_state_backup_timer\s*$/m', $installer);
        $this->assertSame(1, $calls, 'pemasang timer state-backup wajib dipanggil TEPAT sekali di main()');

        $callPos = (int) strpos($installer, "    install_state_backup_timer\n");
        $this->assertGreaterThan(
            (int) strpos($installer, 'install_volume_backup_timer'),
            $callPos,
            'dipanggil setelah timer volume-backup'
        );
        $this->assertLessThan(
            (int) strpos($installer, 'print_summary', $callPos),
            $callPos,
            'dipanggil sebelum ringkasan'
        );

        $mainPos = (int) strpos($installer, "main() {");
        $this->assertGreaterThan(0, $mainPos);

        foreach (['DEPS_ONLY" -eq 1', 'ENV_ONLY" -eq 1'] as $guard) {
            $guardPos = (int) strpos($installer, $guard, $mainPos);
            $this->assertGreaterThan($mainPos, $guardPos);
            $this->assertLessThan($callPos, $guardPos, $guard . ' wajib keluar sebelum pemasangan timer');
        }
    }

    /**
     * @param array<int,string> $args
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function runBash(array $args): array
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['bash', ...$args], $descriptors, $pipes, $this->root);
        if (!is_resource($proc)) {
            $this->fail('proc_open gagal: bash ' . implode(' ', $args));
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => (int) proc_close($proc), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private static function which(string $bin): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_file($dir . DIRECTORY_SEPARATOR . $bin) && is_executable($dir . DIRECTORY_SEPARATOR . $bin)) {
                return $dir . DIRECTORY_SEPARATOR . $bin;
            }
        }

        return null;
    }
}
