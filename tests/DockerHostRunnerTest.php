<?php
declare(strict_types=1);

namespace Tests;

use app\controller\AgentDockerController;
use app\library\Docker\DockerClient;
use app\library\Docker\DockerHostRunner;
use app\library\Support\ProcessRunner;
use Closure;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use support\Request;
use Webman\Config;
use Webman\Http\Response;

// Helper webman (`json()`, `runtime_path()`) membaca konstanta BASE_PATH.
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * `ProcessRunner` palsu: merekam argv PERSIS (bukan baris gabungan) dan
 * menjawab lewat handler yang diatur tiap tes. Tidak pernah menjalankan
 * `docker`/`systemctl` nyata.
 */
final class DockerHostFakeProcess extends ProcessRunner
{
    /** @var array<int,array<int,string>> */
    public array $commands = [];

    /** @var Closure(array<int,string>):array|null */
    public ?Closure $handler = null;

    /** @param array<int,string> $command */
    public function run(array $command, ?string $cwd = null, int $timeout = 300, array $env = [], ?string $stdin = null): array
    {
        $argv = array_values(array_map('strval', $command));
        $this->commands[] = $argv;

        if ($this->handler !== null) {
            $result = ($this->handler)($argv);
            if (is_array($result)) {
                return $result + ['code' => 0, 'stdout' => '', 'stderr' => '', 'timedOut' => false];
            }
        }

        return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timedOut' => false];
    }

    /** @return array<int,array<int,string>> */
    public function commandsContaining(string $needle): array
    {
        return array_values(array_filter(
            $this->commands,
            static fn (array $argv): bool => str_contains(implode("\n", $argv), $needle)
        ));
    }
}

/**
 * `ProcessRunner` palsu yang melempar saat helper penulis (`/:/host:rw`)
 * dipanggil — meniru `proc_open()` gagal. Payload yang sudah ditulis wajib
 * dibersihkan pada jalur exception.
 */
final class DockerHostThrowingProcess extends ProcessRunner
{
    /** @var array<int,array<int,string>> */
    public array $commands = [];

    /** @return array<int,array<int,string>> */
    public function commandsContaining(string $needle): array
    {
        return array_values(array_filter(
            $this->commands,
            static fn (array $argv): bool => str_contains(implode("\n", $argv), $needle)
        ));
    }

    /** @param array<int,string> $command */
    public function run(array $command, ?string $cwd = null, int $timeout = 300, array $env = [], ?string $stdin = null): array
    {
        $argv = array_values(array_map('strval', $command));
        $this->commands[] = $argv;

        if (in_array('/:/host:rw', $argv, true)) {
            throw new RuntimeException('Gagal menjalankan proses: docker run');
        }

        return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timedOut' => false];
    }
}

/** `DockerClient` tiruan: network dari array, tanpa Guzzle/socket. */
final class DockerHostFakeDocker extends DockerClient
{
    /** @var array<int,array> */
    public array $networks = [];

    public bool $fail = false;

    public bool $reachable = true;

    public ?string $removeError = null;

    /** @var list<string> id yang dihapus */
    public array $removed = [];

    public int $listCalls = 0;

    /** Sengaja tidak memanggil konstruktor induk (tanpa Guzzle/socket). */
    public function __construct()
    {
    }

    public function listNetworks(array $filters = []): array
    {
        $this->listCalls++;
        if ($this->fail) {
            throw new RuntimeException('daemon tidak terjangkau');
        }

        return $this->networks;
    }

    public function ping(): bool
    {
        return $this->reachable;
    }

    public function removeNetwork(string $id): void
    {
        if ($this->removeError !== null) {
            throw new RuntimeException($this->removeError);
        }
        $this->removed[] = $id;
    }
}

/** Controller dengan seam runner (Engine & proses palsu). */
final class DockerHostTestController extends AgentDockerController
{
    public function __construct(private DockerHostRunner $runner)
    {
        parent::__construct(null, null);
    }

    protected function hostRunner(): DockerHostRunner
    {
        return $this->runner;
    }
}

/**
 * I/O pemeliharaan host Docker (`DockerHostRunner`) — TANPA Docker/systemd nyata.
 *
 * Kontrak yang dikunci:
 *  1. `prune()` hanya menghapus network yang ada di irisan `prunable`;
 *  2. `expand()` berhenti SEBELUM menulis payload bila host tidak punya
 *     `systemd-run`, dan BILA `dockerd --validate` gagal unit tidak dijadwalkan;
 *  3. argv helper selalu array dan nilai dinamis (path/unit) hanya lewat
 *     argumen posisional — tidak ada JSON `daemon.json` mentah di argv;
 *  4. status file rusak ⇒ `idle`; `daemon.json` absen ⇒ `daemon.present=false`.
 *
 * Semua path I/O diarahkan ke `sys_get_temp_dir()` lewat `Config::load` (state
 * `Webman\Config` disnapshot & dipulihkan) — `runtime/` repo tidak tersentuh.
 */
class DockerHostRunnerTest extends TestCase
{
    private const HELPER_IMAGE = 'alpine-test:9.9';

    private string $tmp;

    private string $statusDir;

    /**
     * Snapshot state statis Webman\Config agar config temp tidak bocor ke test
     * lain pada proses PHPUnit yang sama.
     *
     * @var array<string,mixed>
     */
    private array $configState = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames-docker-host-' . bin2hex(random_bytes(4));
        $this->statusDir = $this->tmp . '/status';
        mkdir($this->statusDir, 0700, true);

        $this->configState = $this->snapshotConfigState();

        file_put_contents($this->tmp . '/app.php', "<?php\n\nreturn [];\n");
        $deploy = [
            'docker_host_status_dir' => $this->statusDir,
            'docker_host_helper_image' => self::HELPER_IMAGE,
            'docker_host_restart_timeout' => 4,
            'docker_pool_base' => '10.64.0.0/10',
            'docker_pool_size' => 24,
            // AppStore (external_networks) menunjuk DB temp, bukan DB nyata.
            'sqlite_file' => $this->tmp . '/apps.sqlite',
        ];
        file_put_contents(
            $this->tmp . '/deploy.php',
            "<?php\n\nreturn " . var_export($deploy, true) . ";\n"
        );

        Config::load($this->tmp);
    }

    protected function tearDown(): void
    {
        $this->restoreConfigState($this->configState);
        $this->removeDir($this->tmp);
    }

    // ==================================================================
    // 1. prune hanya menghapus irisan prunable
    // ==================================================================

    public function testPruneOnlyRemovesThePrunableIntersection(): void
    {
        $docker = new DockerHostFakeDocker();
        $docker->networks = [
            $this->network('id-demo', 'demo_default', 0, true),
            $this->network('id-busy', 'busy_default', 2, true),
            $this->network('id-bridge', 'bridge', 0, false),
        ];

        $runner = $this->runner(new DockerHostFakeProcess(), $docker);
        $result = $runner->prune(['demo_default', 'busy_default', 'bridge']);

        $this->assertTrue($result['ok']);
        $this->assertSame(['demo_default'], $result['removed']);
        $this->assertSame(['busy_default', 'bridge'], $result['skipped']);
        $this->assertNull($result['error']);
        $this->assertSame(['id-demo'], $docker->removed, 'hanya network prunable yang dihapus');
    }

    public function testPruneReportsEngineFailureWithoutThrowing(): void
    {
        $docker = new DockerHostFakeDocker();
        $docker->networks = [$this->network('id-demo', 'demo_default', 0, true)];
        $docker->removeError = 'network punya endpoint aktif di /var/run/docker.sock';

        $runner = $this->runner(new DockerHostFakeProcess(), $docker);
        $result = $runner->prune(['demo_default', 'ghost_default']);

        $this->assertFalse($result['ok']);
        $this->assertSame([], $result['removed']);
        $this->assertSame(['demo_default', 'ghost_default'], $result['skipped']);
        $this->assertNotNull($result['error']);
        $this->assertStringNotContainsString('/var/run', (string) $result['error'], 'pesan disanitasi');
    }

    // ==================================================================
    // 2. preflight systemd-run gagal ⇒ tanpa helper penulis/payload
    // ==================================================================

    public function testExpandStopsBeforeWritingWhenSystemdRunIsMissing(): void
    {
        $process = new DockerHostFakeProcess();
        $process->handler = static function (array $argv): array {
            $script = implode("\n", $argv);
            if (str_contains($script, 'test -x /host/usr/bin/systemd-run')) {
                return ['code' => 1, 'stdout' => '', 'stderr' => '', 'timedOut' => false];
            }

            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timedOut' => false];
        };

        $docker = new DockerHostFakeDocker();
        $runner = $this->runner($process, $docker);

        $result = $runner->expand();

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['queued']);
        $this->assertNull($result['operation_id']);
        $this->assertStringContainsString('systemd-run', (string) $result['error']);

        // Tidak ada helper rw (mount /:/host:rw) dan tidak ada payload sama sekali.
        $rw = array_filter(
            $process->commands,
            static fn (array $argv): bool => in_array('/:/host:rw', $argv, true)
        );
        $this->assertSame([], array_values($rw), 'helper penulis tidak boleh dipanggil');
        $this->assertSame([], glob($this->statusDir . '/payload-*') ?: [], 'payload tidak boleh dibuat');
        $this->assertSame([], $process->commandsContaining('rames-docker-pool-'));
    }

    // ==================================================================
    // 3. hygene argv: array, tanpa JSON daemon mentah, nilai via posisional
    // ==================================================================

    public function testExpandPassesValuesAsPositionalArgvWithoutRawDaemonJson(): void
    {
        $existingJson = "{\n  \"log-driver\": \"json-file\"\n}\n";
        $process = new DockerHostFakeProcess();
        $process->handler = static function (array $argv) use ($existingJson): array {
            $script = implode("\n", $argv);
            if (str_contains($script, 'cat /host/etc/docker/daemon.json')) {
                return ['code' => 0, 'stdout' => $existingJson, 'stderr' => '', 'timedOut' => false];
            }

            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timedOut' => false];
        };

        $runner = $this->runner($process, new DockerHostFakeDocker());
        $result = $runner->expand();

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['queued']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) $result['operation_id']);
        $this->assertNull($result['error']);

        // Setiap argv adalah array datar tanpa JSON daemon mentah / nilai dinamis
        // yang diinterpolasi ke skrip.
        $scripts = [];
        foreach ($process->commands as $argv) {
            $this->assertSame(array_values($argv), $argv);
            $this->assertNotEmpty($argv);
            $joined = implode("\n", $argv);
            $this->assertStringNotContainsString('default-address-pools', $joined, 'JSON baru tidak boleh masuk argv');
            $this->assertStringNotContainsString('"log-driver"', $joined, 'daemon.json mentah tidak boleh masuk argv');
            if (in_array('-c', $argv, true)) {
                $index = (int) array_search('-c', $argv, true);
                $scripts[] = (string) ($argv[$index + 1] ?? '');
            }
        }
        $this->assertNotEmpty($scripts);
        foreach ($scripts as $script) {
            $this->assertStringNotContainsString($this->tmp, $script, 'path dinamis tidak diinterpolasi ke skrip');
        }

        // Helper penulis: nilai dinamis ada sebagai argumen posisional terpisah.
        $write = $process->commandsContaining('dockerd --validate');
        $this->assertCount(1, $write);
        $argv = $write[0];
        $this->assertSame(
            ['docker', 'run', '--rm', '--network', 'host', '--pid', 'host', '--privileged', '-v', '/:/host:rw', self::HELPER_IMAGE, 'sh', '-c'],
            array_slice($argv, 0, 13)
        );
        $this->assertStringContainsString('dockerd --validate', $argv[13], 'skrip statis diteruskan apa adanya');
        $this->assertSame('sh', $argv[14], 'argumen posisional dimulai setelah `sh`');
        $payload = $argv[15];
        $this->assertStringStartsWith($this->statusDir . '/payload-', $payload);
        $this->assertSame($this->statusDir . '/local.json', $argv[16]);
        $this->assertSame('/etc/docker/daemon.json.backup', $argv[17]);
        $this->assertSame('4', $argv[18], 'timeout restart dari config');
        $this->assertSame('/etc/docker/daemon.json', $argv[19]);
        $this->assertSame('rames-docker-pool-' . $result['operation_id'], $argv[20]);

        // Payload benar-benar ditulis ke temp: daemon.json hanya di file, bukan argv.
        $this->assertFileExists($payload . '/daemon.json');
        $this->assertFileExists($payload . '/restart.sh');
        $this->assertFileExists($payload . '/meta.json');
        $this->assertSame(0600, fileperms($payload . '/daemon.json') & 0777);
        $this->assertSame(0700, fileperms($payload . '/restart.sh') & 0777);
        $merged = json_decode((string) file_get_contents($payload . '/daemon.json'), true);
        $this->assertIsArray($merged);
        $this->assertSame('json-file', $merged['log-driver'], 'kunci lain dipertahankan');
        $this->assertSame(
            [['base' => '10.64.0.0/10', 'size' => 24]],
            $merged['default-address-pools']
        );

        // restart.sh statis: tidak memuat nilai dari host/klien, tapi menerima
        // argumen posisional.
        $restart = (string) file_get_contents($payload . '/restart.sh');
        $this->assertStringContainsString('systemctl restart docker', $restart);
        $this->assertStringContainsString('$1', $restart);
        $this->assertStringNotContainsString($this->tmp, $restart);
        $this->assertStringNotContainsString('default-address-pools', $restart);
    }

    public function testRestartScriptEscapeStripsControlCharactersIntoValidJson(): void
    {
        $this->requireShell();

        $constant = (new ReflectionClass(DockerHostRunner::class))->getReflectionConstant('RESTART_SCRIPT');
        $this->assertNotFalse($constant, 'konstanta RESTART_SCRIPT harus ada');
        $script = (string) $constant->getValue();

        // 1. Skrip utuh tetap skrip POSIX `sh` yang valid.
        $copy = $this->tmp . '/restart.sh';
        file_put_contents($copy, $script . "\n");
        $lint = (new ProcessRunner())->run(['/bin/sh', '-n', $copy], null, 30);
        $this->assertSame(0, $lint['code'], 'sh -n gagal: ' . $lint['stderr']);

        // 2. Ekstrak fungsi `escape()` DARI konstanta (bukan salinan literal di
        //    test) lalu jalankan dengan string berisi semua karakter kontrol.
        $start = strpos($script, 'escape() {');
        $this->assertNotFalse($start, 'fungsi escape() harus ada di skrip restart');
        $end = strpos($script, "\n}\n", (int) $start);
        $this->assertNotFalse($end, 'fungsi escape() harus ditutup');
        $function = substr($script, (int) $start, ((int) $end - (int) $start) + 2);

        $probe = $this->tmp . '/escape-probe.sh';
        file_put_contents(
            $probe,
            "#!/bin/sh\nset -eu\n"
            . $function
            . "\nprintf '{\"message\":\"%s\"}' \"\$(escape \"\$1\")\" > \"\$2\"\n"
        );

        // TAB/CR/SOH/DEL wajib dibuang; LF jadi spasi; kutip & backslash escaping.
        $input = "a\tb\rc\x01d\x7fe\"q\"f\\g\nh";
        $out = $this->tmp . '/escape-out.json';
        $run = (new ProcessRunner())->run(['/bin/sh', $probe, $input, $out], null, 30);
        $this->assertSame(0, $run['code'], 'probe escape gagal: ' . $run['stderr']);

        $raw = (string) file_get_contents($out);
        $decoded = json_decode($raw, true);
        $this->assertIsArray($decoded, 'status JSON harus valid, dapat: ' . $raw);
        $message = (string) ($decoded['message'] ?? '');
        $this->assertSame('abcde"q"f\\g h', $message);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $message, 'tidak ada karakter kontrol tersisa');
        $this->assertStringNotContainsString("\t", $raw, 'TAB dibuang, bukan diloloskan');
    }

    // ==================================================================
    // 3b. skrip penulis: restore daemon.json tidak meninggalkan backup yatim
    // ==================================================================

    public function testWriteScriptRemovesBackupArtifactsAfterValidateFailure(): void
    {
        $this->requireShell();

        // `chroot ... --validate` gagal ⇒ cabang restore + pembersihan backup.
        $run = $this->runWriteScriptInSandbox("echo 'dockerd: invalid config' >&2\nexit 1");

        $this->assertSame(3, $run['code'], 'validasi gagal ⇒ exit 3: ' . $run['stderr']);
        $dockerDir = $run['root'] . '/etc/docker';
        $this->assertSame(
            "{\"log-driver\":\"json-file\"}\n",
            (string) file_get_contents($dockerDir . '/daemon.json'),
            'daemon.json semula dipulihkan'
        );
        $this->assertFileDoesNotExist($dockerDir . '/daemon.json.backup');
        $this->assertFileDoesNotExist($dockerDir . '/daemon.json.backup.absent');
        $this->assertDirectoryDoesNotExist($run['payload'], 'payload dibersihkan');
    }

    public function testWriteScriptRemovesBackupArtifactsAfterScheduleFailure(): void
    {
        $this->requireShell();

        // Validasi lolos, penjadwalan `systemd-run` gagal ⇒ exit 4.
        $run = $this->runWriteScriptInSandbox(
            "case \"\$*\" in\n  *--validate*) exit 0 ;;\nesac\necho 'systemd-run: gagal' >&2\nexit 1"
        );

        $this->assertSame(4, $run['code'], 'penjadwalan gagal ⇒ exit 4: ' . $run['stderr']);
        $dockerDir = $run['root'] . '/etc/docker';
        $this->assertSame(
            "{\"log-driver\":\"json-file\"}\n",
            (string) file_get_contents($dockerDir . '/daemon.json'),
            'daemon.json semula dipulihkan'
        );
        $this->assertFileDoesNotExist($dockerDir . '/daemon.json.backup');
        $this->assertFileDoesNotExist($dockerDir . '/daemon.json.backup.absent');
        $this->assertDirectoryDoesNotExist($run['payload'], 'payload dibersihkan');
    }

    // ==================================================================
    // 4. validasi dockerd gagal ⇒ ok=false, unit tidak dijadwalkan
    // ==================================================================
    public function testExpandReportsValidateFailureAndDoesNotQueueTheUnit(): void
    {
        $process = new DockerHostFakeProcess();
        $process->handler = static function (array $argv): array {
            $script = implode("\n", $argv);
            if (str_contains($script, 'dockerd --validate')) {
                return [
                    'code' => 3,
                    'stdout' => '',
                    'stderr' => "validasi konfigurasi daemon.json host gagal\n",
                    'timedOut' => false,
                ];
            }

            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timedOut' => false];
        };

        $runner = $this->runner($process, new DockerHostFakeDocker());
        $result = $runner->expand();

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['queued']);
        $this->assertNotNull($result['operation_id']);
        $this->assertStringContainsString('validasi', (string) $result['error']);

        // Payload dibersihkan; TIDAK ada panggilan penjadwalan terpisah. Alur:
        // (1) baca daemon.json, (2) preflight systemd-run, (3) satu helper rw
        // yang berhenti di `dockerd --validate` — tidak ada argv ke-4.
        $this->assertSame([], glob($this->statusDir . '/payload-*') ?: []);
        $this->assertCount(3, $process->commands, 'tidak ada panggilan setelah helper gagal');
        foreach ($process->commands as $argv) {
            $this->assertNotContains($argv[0], ['systemd-run', 'chroot', 'systemctl'], 'tidak ada argv penjadwalan terpisah');
            $this->assertNotContains('--no-block', $argv, 'flag scheduling tidak dipakai sebagai argv terpisah');
        }
    }

    // ==================================================================
    // 4a. daemon.json rusak ⇒ berhenti sebelum helper penulis/payload
    // ==================================================================

    public function testExpandAbortsOnCorruptDaemonJsonBeforeWriting(): void
    {
        $process = new DockerHostFakeProcess();
        $process->handler = static function (array $argv): array {
            if (str_contains(implode("\n", $argv), 'cat /host/etc/docker/daemon.json')) {
                return [
                    'code' => 0,
                    'stdout' => "{\n  \"log-driver\": \n",
                    'stderr' => '',
                    'timedOut' => false,
                ];
            }

            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timedOut' => false];
        };

        $runner = $this->runner($process, new DockerHostFakeDocker());
        $result = $runner->expand();

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['queued']);
        $this->assertNull($result['operation_id']);
        $this->assertStringContainsString('tidak valid', (string) $result['error']);

        // Hanya satu panggilan (baca daemon.json): preflight systemd-run/payload
        // tidak boleh berjalan bila config host rusak.
        $this->assertCount(1, $process->commands);
        $this->assertStringContainsString('cat /host/etc/docker/daemon.json', implode("\n", $process->commands[0]));
        $rw = array_filter(
            $process->commands,
            static fn (array $argv): bool => in_array('/:/host:rw', $argv, true)
        );
        $this->assertSame([], array_values($rw), 'helper penulis tidak boleh dipanggil');
        $this->assertSame([], glob($this->statusDir . '/payload-*') ?: [], 'payload tidak boleh dibuat');
    }

    // ==================================================================
    // 4b. ProcessRunner melempar (proc_open gagal) ⇒ payload tetap dibersihkan
    // ==================================================================

    public function testExpandCleansPayloadWhenTheRunnerThrows(): void
    {
        $process = new DockerHostThrowingProcess();
        $runner = $this->runner($process, new DockerHostFakeDocker());

        $result = $runner->expand();

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['queued']);
        $this->assertNotNull($result['operation_id']);
        $this->assertStringContainsString('Gagal menjalankan proses', (string) $result['error']);
        $this->assertStringNotContainsString('default-address-pools', (string) $result['error'], 'payload tidak bocor ke pesan');

        $this->assertNotSame([], $process->commandsContaining('/:/host:rw'), 'helper penulis memang dipanggil');
        $this->assertSame([], glob($this->statusDir . '/payload-*') ?: [], 'payload harus dibersihkan saat exception');

        // Lock dilepas di `finally` ⇒ bisa diambil lagi.
        $handle = fopen($this->statusDir . '/pool.lock', 'c');
        $this->assertNotFalse($handle);
        $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB), 'lock harus sudah dilepas');
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    // ==================================================================
    // 4c. race: operasi `running` lain ⇒ berhenti tanpa menyentuh host
    // ==================================================================

    public function testExpandRefusesWhileAnotherPoolOperationIsRunning(): void
    {
        $path = $this->statusDir . '/local.json';
        file_put_contents($path, json_encode([
            'state' => 'running',
            'step' => 'restart',
            'started_at' => 1700000000,
        ], JSON_THROW_ON_ERROR));
        // mtime baru ⇒ belum stale.

        $process = new DockerHostFakeProcess();
        $runner = $this->runner($process, new DockerHostFakeDocker());

        $result = $runner->expand();

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['queued']);
        $this->assertNull($result['operation_id']);
        $this->assertStringContainsString('Operasi pool lain sedang berjalan', (string) $result['error']);
        $this->assertStringContainsString('1700000000', (string) $result['message'], 'started_at disebut');
        $this->assertSame([], $process->commands, 'status running ⇒ host tidak boleh disentuh');
        $this->assertSame([], glob($this->statusDir . '/payload-*') ?: [], 'payload tidak boleh dibuat');
    }

    public function testExpandProceedsWhenRunningStatusIsStale(): void
    {
        $path = $this->statusDir . '/local.json';
        file_put_contents($path, json_encode([
            'state' => 'running',
            'step' => 'restart',
            'started_at' => 1700000000,
        ], JSON_THROW_ON_ERROR));
        // Lebih tua dari 1 jam ⇒ helper dianggap mati, operasi baru boleh mulai.
        touch($path, time() - 7200);

        $process = new DockerHostFakeProcess();
        $process->handler = static function (array $argv): array {
            if (str_contains(implode("\n", $argv), 'cat /host/etc/docker/daemon.json')) {
                return [
                    'code' => 0,
                    'stdout' => "{\n  \"log-driver\": \"json-file\"\n}\n",
                    'stderr' => '',
                    'timedOut' => false,
                ];
            }

            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timedOut' => false];
        };

        $runner = $this->runner($process, new DockerHostFakeDocker());
        $result = $runner->expand();

        $this->assertTrue($result['ok'], 'status running yang basi tidak boleh memblokir');
        $this->assertTrue($result['queued']);
        $this->assertNotSame([], $process->commands);
    }

    public function testExpandFailsClosedWhenThePoolLockIsHeldElsewhere(): void
    {
        $process = new DockerHostFakeProcess();
        $runner = $this->runner($process, new DockerHostFakeDocker());

        // Simulasikan proses lain yang memegang lock (status `running` belum
        // sempat ditulis, jadi cek status di atas tidak menangkapnya).
        $handle = fopen($this->statusDir . '/pool.lock', 'c');
        $this->assertNotFalse($handle);
        $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));

        try {
            $result = $runner->expand();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['queued']);
        $this->assertSame('Operasi pool lain sedang berjalan.', $result['error']);

        $rw = array_filter(
            $process->commands,
            static fn (array $argv): bool => in_array('/:/host:rw', $argv, true)
        );
        $this->assertSame([], array_values($rw), 'helper penulis tidak boleh berjalan');
        $this->assertSame([], glob($this->statusDir . '/payload-*') ?: [], 'payload tidak boleh dibuat');
    }

    // ==================================================================
    // 4d. daemon.json gagal dibaca ≠ absen ⇒ batal sebelum menulis
    // ==================================================================
    public function testExpandAbortsWhenDaemonJsonIsUnreadable(): void
    {
        $process = new DockerHostFakeProcess();
        $process->handler = static function (array $argv): array {
            if (str_contains(implode("\n", $argv), 'cat /host/etc/docker/daemon.json')) {
                return [
                    'code' => 1,
                    'stdout' => '',
                    'stderr' => "cat: /host/etc/docker/daemon.json: Permission denied\n",
                    'timedOut' => false,
                ];
            }

            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timedOut' => false];
        };

        $runner = $this->runner($process, new DockerHostFakeDocker());
        $result = $runner->expand();

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['queued']);
        $this->assertStringContainsString('tidak dapat dibaca', (string) $result['error']);

        $rw = array_filter(
            $process->commands,
            static fn (array $argv): bool => in_array('/:/host:rw', $argv, true)
        );
        $this->assertSame([], array_values($rw), 'tidak ada helper tulis');
        $this->assertSame([], glob($this->statusDir . '/payload-*') ?: []);
    }

    // ==================================================================
    // 5. status file rusak ⇒ idle, running tua ⇒ stale
    // ==================================================================

    public function testStatusFallsBackToIdleForCorruptFileAndFlagsStaleRunning(): void
    {
        $path = $this->statusDir . '/local.json';
        file_put_contents($path, '{ bukan json');

        $runner = $this->runner(new DockerHostFakeProcess(), new DockerHostFakeDocker());
        $status = $runner->status();

        $this->assertSame('idle', $status['state']);
        $this->assertFalse($status['stale']);
        $this->assertTrue($status['docker_reachable']);

        file_put_contents($path, json_encode([
            'state' => 'running',
            'step' => 'restart',
            'message' => 'Memulai ulang Docker.',
            'operation_id' => 'abc',
            'started_at' => 1,
        ], JSON_THROW_ON_ERROR));
        touch($path, time() - 7200);

        $status = $runner->status();
        $this->assertSame('running', $status['state']);
        $this->assertTrue($status['stale']);
        $this->assertSame('restart', $status['step']);
        $this->assertNotNull($status['updated_at']);
    }

    // ==================================================================
    // 6. daemon.json absen ⇒ present=false; daemon mati ⇒ warning
    // ==================================================================

    public function testReportTreatsAbsentDaemonJsonAsNotPresent(): void
    {
        $process = new DockerHostFakeProcess();
        $process->handler = static function (array $argv): array {
            if (str_contains(implode("\n", $argv), 'cat /host/etc/docker/daemon.json')) {
                return ['code' => 0, 'stdout' => "__ABSENT__\n", 'stderr' => '', 'timedOut' => false];
            }

            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timedOut' => false];
        };

        $docker = new DockerHostFakeDocker();
        $docker->networks = [$this->network('id-demo', 'demo_default', 0, true)];

        $runner = $this->runner($process, $docker);
        $report = $runner->report();

        $this->assertFalse($report['daemon']['present']);
        $this->assertFalse($report['daemon']['valid']);
        $this->assertTrue($report['docker_reachable']);
        $this->assertSame(['demo_default'], $report['prunable']);
        $this->assertSame('idle', $report['status']['state']);
    }

    public function testReportKeepsWorkingWhenTheEngineIsDown(): void
    {
        $docker = new DockerHostFakeDocker();
        $docker->fail = true;
        $docker->reachable = false;

        $runner = $this->runner(new DockerHostFakeProcess(), $docker);
        $report = $runner->report();

        $this->assertFalse($report['docker_reachable']);
        $this->assertContains('Daemon Docker tidak dapat dihubungi.', $report['warnings']);
        $this->assertSame([], $report['prunable']);
        $this->assertFalse($report['status']['docker_reachable']);

        $prune = $runner->prune(['demo_default']);
        $this->assertFalse($prune['ok']);
        $this->assertSame(['demo_default'], $prune['skipped']);
        $this->assertSame('Daemon Docker tidak dapat dihubungi.', $prune['error']);
        $this->assertSame([], $docker->removed, 'Engine mati ⇒ tidak ada network yang dihapus');
    }

    // ==================================================================
    // Endpoint agent (controller hanya mediator)
    // ==================================================================

    public function testDockerHostEndpointReturnsReportAndStatus(): void
    {
        $runner = $this->runner(new DockerHostFakeProcess(), new DockerHostFakeDocker());
        $controller = new DockerHostTestController($runner);

        $response = $controller->dockerHost($this->get('/system/docker-host'));
        $body = $this->payload($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $body['code']);
        $this->assertArrayHasKey('report', $body['data']);
        $this->assertArrayHasKey('status', $body['data']);
        $this->assertSame('idle', $body['data']['status']['state']);
    }

    public function testPruneEndpointRejectsInvalidNamesWithoutCallingDocker(): void
    {
        $docker = new DockerHostFakeDocker();
        $runner = $this->runner(new DockerHostFakeProcess(), $docker);
        $controller = new DockerHostTestController($runner);

        $response = $controller->dockerHostPrune($this->post('/system/docker-host/prune', [
            'names' => ['ok_default', 'bad name; rm -rf /'],
        ]));
        $body = $this->payload($response);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(400, $body['code']);
        $this->assertArrayHasKey('msg', $body);
        $this->assertSame(0, $docker->listCalls, 'validasi bentuk sebelum I/O');
    }

    public function testPruneEndpointRejectsMoreThanTwoHundredNames(): void
    {
        $controller = new DockerHostTestController(
            $this->runner(new DockerHostFakeProcess(), new DockerHostFakeDocker())
        );

        $names = [];
        for ($i = 0; $i <= 200; $i++) {
            $names[] = 'net_' . $i;
        }

        $response = $controller->dockerHostPrune($this->post('/system/docker-host/prune', ['names' => $names]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(400, $this->payload($response)['code']);
    }

    public function testPoolEndpointRequiresExactConfirmation(): void
    {
        $process = new DockerHostFakeProcess();
        $controller = new DockerHostTestController(
            $this->runner($process, new DockerHostFakeDocker())
        );

        $response = $controller->dockerHostPool($this->post('/system/docker-host/pool', ['confirm' => 'restart']));
        $body = $this->payload($response);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(400, $body['code']);
        $this->assertSame([], $process->commands, 'konfirmasi salah tidak boleh menyentuh host');
    }

    public function testPoolEndpointQueuesUsingServerConfigNotClientValues(): void
    {
        $process = new DockerHostFakeProcess();
        $controller = new DockerHostTestController(
            $this->runner($process, new DockerHostFakeDocker())
        );

        $response = $controller->dockerHostPool($this->post('/system/docker-host/pool', [
            'confirm' => 'RESTART',
            // Nilai klien tidak boleh dipakai: runner selalu memakai config server.
            'base' => '172.16.0.0/12',
            'size' => 16,
        ]));
        $body = $this->payload($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($body['data']['ok']);
        $this->assertTrue($body['data']['queued']);
        $write = $process->commandsContaining('dockerd --validate');
        $this->assertCount(1, $write);
        $payloadDir = $write[0][15];
        $merged = json_decode((string) file_get_contents($payloadDir . '/daemon.json'), true);
        $this->assertSame([['base' => '10.64.0.0/10', 'size' => 24]], $merged['default-address-pools']);
    }

    // ==================================================================
    // Helper
    // ==================================================================

    private function runner(ProcessRunner $process, DockerClient $docker): DockerHostRunner
    {
        return new DockerHostRunner($process, $docker);
    }

    /** Lewati tes yang butuh shell nyata bila `/bin/sh` tidak tersedia. */
    private function requireShell(): void
    {
        if (!is_executable('/bin/sh')) {
            $this->markTestSkipped('/bin/sh tidak tersedia pada host uji.');
        }
    }

    /**
     * Jalankan `WRITE_SCRIPT` di sandbox temp: prefix `/host` diganti akar temp
     * dan `chroot` diganti stub di direktori temp ⇒ tanpa docker/systemd nyata.
     *
     * @param string $chrootBody isi stub `chroot` (dipanggil dgn `--validate` /
     *                           `systemd-run`)
     * @return array{code:int, root:string, payload:string, stderr:string}
     */
    private function runWriteScriptInSandbox(string $chrootBody): array
    {
        $constant = (new ReflectionClass(DockerHostRunner::class))->getReflectionConstant('WRITE_SCRIPT');
        $this->assertNotFalse($constant, 'konstanta WRITE_SCRIPT harus ada');

        $root = $this->tmp . '/sandbox-host';
        $dockerDir = $root . '/etc/docker';
        if (!is_dir($dockerDir)) {
            mkdir($dockerDir, 0700, true);
        }
        file_put_contents($dockerDir . '/daemon.json', "{\"log-driver\":\"json-file\"}\n");

        $payload = $root . '/payload-sandbox';
        if (!is_dir($payload)) {
            mkdir($payload, 0700, true);
        }
        file_put_contents($payload . '/daemon.json', "{\"default-address-pools\":[]}\n");

        $bin = $this->tmp . '/sandbox-bin';
        if (!is_dir($bin)) {
            mkdir($bin, 0700, true);
        }
        file_put_contents($bin . '/chroot', "#!/bin/sh\n" . $chrootBody . "\n");
        chmod($bin . '/chroot', 0755);

        $script = str_replace('/host', $root, (string) $constant->getValue());

        $result = (new ProcessRunner())->run(
            [
                '/bin/sh', '-c', $script, 'sh',
                '/payload-sandbox',
                '/status.json',
                '/etc/docker/daemon.json.backup',
                '5',
                '/etc/docker/daemon.json',
                'rames-docker-pool-test',
            ],
            null,
            30,
            ['PATH' => $bin . ':' . (string) getenv('PATH')]
        );

        return [
            'code' => (int) $result['code'],
            'root' => $root,
            'payload' => $payload,
            'stderr' => (string) $result['stderr'],
        ];
    }

    /** @return array<string,mixed> satu baris Engine API `GET /networks` */
    private function network(string $id, string $name, int $containers, bool $compose): array
    {
        $map = [];
        for ($i = 0; $i < $containers; $i++) {
            $map['container-' . $i] = ['Name' => 'c' . $i];
        }

        return [
            'Id' => $id,
            'Name' => $name,
            'Containers' => $map,
            'Labels' => $compose ? ['com.docker.compose.network' => $name] : [],
            'IPAM' => ['Config' => [['Subnet' => '10.64.' . (ord($name[0]) % 200) . '.0/24']]],
        ];
    }

    private function get(string $path): Request
    {
        return new Request("GET {$path} HTTP/1.1\r\nHost: agent.test\r\nAccept: application/json\r\n\r\n");
    }

    /** @param array<string,mixed> $fields */
    private function post(string $path, array $fields): Request
    {
        $body = json_encode($fields, JSON_THROW_ON_ERROR);

        return new Request(
            "POST {$path} HTTP/1.1\r\nHost: agent.test\r\n"
            . "Content-Type: application/json\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body
        );
    }

    /** @return array<string,mixed> */
    private function payload(Response $response): array
    {
        return json_decode((string) $response->rawBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed> */
    private function snapshotConfigState(): array
    {
        $state = [];
        foreach (['config', 'configPath', 'loaded', 'flatCache'] as $name) {
            $prop = new ReflectionProperty(Config::class, $name);
            $prop->setAccessible(true);
            $state[$name] = $prop->getValue(null);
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

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
