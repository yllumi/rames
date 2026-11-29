<?php
declare(strict_types=1);

namespace Tests;

use app\library\Deploy\AppDirectory;
use app\library\Deploy\ComposeSource;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Webman\Config;

/**
 * Unit test `AppDirectory` — satu-satunya sumber kebenaran direktori kerja app.
 *
 * Kontrak yang dikunci (plan folder-project §"Kelas baru"):
 *  1. `origin === 'folder'` + `compose_dir` sah ⇒ direktori = folder user
 *     (tanpa trailing slash; backslash dinormalkan);
 *  2. `compose_dir` kosong atau `/` **tidak** boleh menjadikan root filesystem
 *     direktori kerja app — fallback ke perilaku lama `{apps_path}/{name}`;
 *  3. `origin` absen/`managed`/`imported` ⇒ perilaku lama persis (app non-folder
 *     tidak berubah satu bit pun);
 *  4. `of()`/`ofPending()` tidak menyentuh disk.
 *
 * Semua nilai `apps_path` di-inject eksplisit agar test tidak bergantung pada
 * config runtime; tidak ada I/O sama sekali.
 */
final class AppDirectoryTest extends TestCase
{
    private const APPS = '/var/lib/rames/apps';

    /** @var array<string,mixed> */
    private array $configState = [];

    protected function setUp(): void
    {
        $this->configState = $this->snapshotConfigState();
        $dir = sys_get_temp_dir() . '/rames-appdir-config-' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/app.php', "<?php return [];\n");
        file_put_contents($dir . '/deploy.php', '<?php return ' . var_export([
            'apps_path' => self::APPS,
            'local_project_roots' => [],
        ], true) . ';' . PHP_EOL);
        Config::clear();
        Config::load($dir);
        $this->configDir = $dir;
    }

    protected function tearDown(): void
    {
        $this->restoreConfigState($this->configState);
        if ($this->configDir !== '') {
            @unlink($this->configDir . '/app.php');
            @unlink($this->configDir . '/deploy.php');
            @rmdir($this->configDir);
        }
    }

    private string $configDir = '';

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

    /**
     * @return array<string,array{0:array<string,mixed>,1:?string,2:string}>
     */
    public static function directoryProvider(): array
    {
        return [
            'folder memakai compose_dir' => [
                ['name' => 'demo', 'origin' => 'folder', 'compose_dir' => '/srv/projects/demo'],
                null,
                '/srv/projects/demo',
            ],
            'folder dengan trailing slash' => [
                ['name' => 'demo', 'origin' => 'folder', 'compose_dir' => '/srv/projects/demo///'],
                null,
                '/srv/projects/demo',
            ],
            'folder dengan backslash dinormalkan' => [
                ['name' => 'demo', 'origin' => 'folder', 'compose_dir' => '\\srv\\projects\\demo'],
                null,
                '/srv/projects/demo',
            ],
            'folder compose_dir kosong ⇒ managed' => [
                ['name' => 'demo', 'origin' => 'folder', 'compose_dir' => ''],
                null,
                self::APPS . '/demo',
            ],
            'folder compose_dir "/" ⇒ managed' => [
                ['name' => 'demo', 'origin' => 'folder', 'compose_dir' => ' / '],
                null,
                self::APPS . '/demo',
            ],
            'folder tanpa compose_dir ⇒ managed' => [
                ['name' => 'demo', 'origin' => 'folder'],
                null,
                self::APPS . '/demo',
            ],
            'origin absen ⇒ managed' => [
                ['name' => 'demo'],
                null,
                self::APPS . '/demo',
            ],
            'origin managed ⇒ managed walau compose_dir ada' => [
                ['name' => 'demo', 'origin' => ComposeSource::ORIGIN_MANAGED, 'compose_dir' => '/srv/projects/demo'],
                null,
                self::APPS . '/demo',
            ],
            'origin imported ⇒ managed' => [
                ['name' => 'demo', 'origin' => ComposeSource::ORIGIN_IMPORTED, 'compose_dir' => '/srv/projects/demo'],
                null,
                self::APPS . '/demo',
            ],
            'managed dengan apps_path eksplisit' => [
                ['name' => 'demo'],
                '/opt/apps/',
                '/opt/apps/demo',
            ],
        ];
    }

    /**
     * @param array<string,mixed> $app
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('directoryProvider')]
    public function testOfResolvesDirectory(array $app, ?string $appsPath, string $expected): void
    {
        self::assertSame($expected, AppDirectory::of($app, $appsPath));
    }

    public function testOfPendingUsesTheSameRules(): void
    {
        self::assertSame(
            '/srv/projects/demo',
            AppDirectory::ofPending(['name' => 'demo', 'origin' => 'folder', 'compose_dir' => '/srv/projects/demo/'], self::APPS)
        );
        self::assertSame(
            self::APPS . '/demo',
            AppDirectory::ofPending(['name' => 'demo', 'source' => ComposeSource::SOURCE_COMPOSE], self::APPS)
        );
    }

    public function testIsFolderOnlyForFolderOrigin(): void
    {
        self::assertTrue(AppDirectory::isFolder(['origin' => AppDirectory::ORIGIN_FOLDER]));
        self::assertFalse(AppDirectory::isFolder(['origin' => ComposeSource::ORIGIN_MANAGED]));
        self::assertFalse(AppDirectory::isFolder(['origin' => ComposeSource::ORIGIN_IMPORTED]));
        self::assertFalse(AppDirectory::isFolder([]));
        self::assertFalse(AppDirectory::isFolder(['origin' => null]));
        self::assertFalse(AppDirectory::isFolder(['origin' => 'Folder']), 'perbandingan case-sensitive (data store, bukan input user)');
    }

    public function testManagedBuilderIsTheLegacyShape(): void
    {
        self::assertSame('/opt/apps/demo', AppDirectory::managed(['name' => 'demo'], '/opt/apps'));
        self::assertSame('/opt/apps/demo', AppDirectory::managed(['name' => 'demo', 'origin' => 'folder', 'compose_dir' => '/srv/x'], '/opt/apps'));
    }

    public function testFolderMarkerConstantIsStable(): void
    {
        // Nilai ini tersimpan di basis data app — perubahan nama = migrasi data.
        self::assertSame('folder', AppDirectory::ORIGIN_FOLDER);
    }
}
