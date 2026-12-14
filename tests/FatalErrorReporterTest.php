<?php
declare(strict_types=1);

namespace Tests;

use app\bootstrap\FatalErrorReporter;
use app\library\Errors\ErrorReporter;
use app\library\Storage\SqliteDatabase;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Webman\Config;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Test {@see FatalErrorReporter}: fatal shutdown (E_ERROR/OOM) masuk "Rekam
 * Error" sebagai kind `server`, sedangkan non-fatal/mode agent diabaikan dan
 * kegagalan store tidak pernah melempar.
 *
 * Semua memakai DB SQLite temp (tidak menyentuh `database/rames.sqlite`).
 */
class FatalErrorReporterTest extends TestCase
{
    private string $tmp;

    private string $file;

    /** @var array<string,mixed> */
    private array $configState = [];

    protected function setUp(): void
    {
        $this->configState = $this->snapshotConfigState();
        SqliteDatabase::reset();

        $this->tmp = sys_get_temp_dir() . '/fatalerr_' . bin2hex(random_bytes(5));
        mkdir($this->tmp . '/config', 0777, true);
        $this->file = $this->tmp . '/rames.sqlite';

        $this->useConfig($this->file);
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        $this->restoreConfigState($this->configState);
        self::removeTree($this->tmp);
    }

    public function testFatalErrorIsRecordedAsServerError(): void
    {
        $recorded = FatalErrorReporter::recordFatalError([
            'type' => E_ERROR,
            'message' => 'Allowed memory size of 134217728 bytes exhausted',
            'file' => '/srv/rames/app/controller/Example.php',
            'line' => 42,
        ], new ErrorReporter());

        self::assertTrue($recorded);
        self::assertSame(1, $this->eventCount());

        $pdo = (new SqliteDatabase($this->file))->pdo();
        $message = (string) $pdo->query('SELECT "message" FROM "error_groups" LIMIT 1')->fetchColumn();
        $kind = (string) $pdo->query('SELECT "kind" FROM "error_groups" LIMIT 1')->fetchColumn();

        self::assertSame('server', $kind);
        self::assertStringContainsString('ErrorException: Fatal error: Allowed memory size', $message);

        $eventKind = (string) $pdo->query('SELECT "kind" FROM "error_events" LIMIT 1')->fetchColumn();
        self::assertSame('server', $eventKind);
    }

    public function testNonFatalErrorsAreIgnored(): void
    {
        foreach ([E_WARNING, E_NOTICE, E_DEPRECATED, E_USER_WARNING, E_USER_NOTICE] as $type) {
            $recorded = FatalErrorReporter::recordFatalError([
                'type' => $type,
                'message' => 'bukan fatal',
                'file' => '/srv/rames/app/x.php',
                'line' => 1,
            ], new ErrorReporter());

            self::assertFalse($recorded);
        }

        self::assertSame(0, $this->eventCount(), 'tidak ada fatal yang boleh ditulis');
    }

    public function testAgentModeIsIgnored(): void
    {
        $this->useConfig($this->file, 'agent');

        $recorded = FatalErrorReporter::recordFatalError([
            'type' => E_ERROR,
            'message' => 'fatal di agent',
            'file' => '/srv/rames/app/x.php',
            'line' => 1,
        ], new ErrorReporter());

        self::assertFalse($recorded);
        self::assertSame(0, $this->eventCount());
    }

    public function testBrokenStoreNeverThrows(): void
    {
        mkdir($this->tmp . '/rusak', 0777, true);
        $this->useConfig($this->tmp . '/rusak');

        $recorded = FatalErrorReporter::recordFatalError([
            'type' => E_ERROR,
            'message' => 'fatal dengan store rusak',
            'file' => '/srv/rames/app/x.php',
            'line' => 1,
        ], new ErrorReporter());

        self::assertIsBool($recorded, 'recordFatalError tidak boleh melempar');
    }

    public function testBootstrapConfigRegistersFatalErrorReporterAfterSession(): void
    {
        $config = require dirname(__DIR__) . '/config/bootstrap.php';

        self::assertIsArray($config);
        self::assertContains(FatalErrorReporter::class, $config);

        $sessionIndex = array_search(\support\bootstrap\Session::class, $config, true);
        $fatalIndex = array_search(FatalErrorReporter::class, $config, true);
        self::assertIsInt($sessionIndex);
        self::assertIsInt($fatalIndex);
        self::assertGreaterThan($sessionIndex, $fatalIndex);
    }

    // ------------------------------------------------------------------
    // Helper
    // ------------------------------------------------------------------

    private function eventCount(): int
    {
        return (int) (new SqliteDatabase($this->file))->pdo()
            ->query('SELECT COUNT(*) FROM "error_events"')
            ->fetchColumn();
    }

    private function useConfig(string $sqliteFile, string $mode = 'dashboard'): void
    {
        $configDir = $this->tmp . '/config';
        if (!is_dir($configDir)) {
            mkdir($configDir, 0777, true);
        }

        file_put_contents($configDir . '/app.php', "<?php return [];\n");
        file_put_contents(
            $configDir . '/deploy.php',
            '<?php return ' . var_export([
                'mode' => $mode,
                'sqlite_file' => $sqliteFile,
                'sqlite_dir' => $this->tmp,
                'apps_path' => $this->tmp . '/apps',
                'app_domain' => 'example.org',
            ], true) . ';' . PHP_EOL
        );
        file_put_contents(
            $configDir . '/errors.php',
            '<?php return ' . var_export([
                'retention_days' => 30,
                'max_events' => 5000,
                'max_samples_per_group' => 20,
                'max_payload_bytes' => 16384,
                'rate_per_minute' => 20,
                'max_message_chars' => 2000,
                'max_stack_bytes' => 8192,
                'per_page' => 50,
            ], true) . ';' . PHP_EOL
        );

        Config::clear();
        Config::load($configDir);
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
}
