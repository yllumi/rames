<?php
declare(strict_types=1);

namespace Tests;

use app\controller\app\DeploymentController;
use app\library\Deploy\ServerResolver;
use app\library\Storage\AppStore;
use app\library\Storage\SqliteDatabase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use support\Request;
use Webman\Config;

/**
 * "Hapus" app **folder project** = **lepas record** (plan folder-project
 * §"Keputusan produk" default):
 *
 *  1. record app, managed env, config Nginx app, dan berkas override generated
 *     Rames (`<folder>/.rames/docker-compose.override*.yml`) dibuang;
 *  2. **folder project user, berkas compose-nya, dan container tidak disentuh**
 *     (tanpa teardown/cleanupDir/volume) — jalur delete app biasa tetap dipakai
 *     untuk app non-folder, jadi app folder wajib keluar lebih dulu;
 *  3. `.rames/` **tidak dibuat** bila folder belum memilikinya (jalur hapus
 *     memakai `existingOutDir()`, bukan `outDir()`);
 *  4. `.rames` berupa symlink **tidak diikuti** — target symlink tidak dihapus.
 *
 * Konfigurasi 100% temp (apps/env/nginx/sqlite); Docker tidak tersedia
 * (`docker_socket` menunjuk berkas yang tidak ada) sehingga teardown apa pun
 * akan gagal — fakta bahwa record tetap terhapus membuktikan tidak ada
 * teardown.
 */
final class FolderAppDeleteTest extends TestCase
{
    /** @var array<string,mixed> */
    private const ADMIN = ['id' => 'u1', 'username' => 'admin', 'role' => 'admin'];

    private const STUB_SOURCE = <<<'PHP'
        <?php
        namespace {
            if (!function_exists('current_user')) {
                function current_user(): ?array
                {
                    return $GLOBALS['RAMES_TEST_USER'] ?? null;
                }
            }
            if (!function_exists('flash_set')) {
                function flash_set(string $type, string $message): void
                {
                    $GLOBALS['RAMES_FLASH'][] = ['type' => $type, 'message' => $message];
                }
            }
            if (!function_exists('flash_pull')) {
                function flash_pull(): ?array
                {
                    return null;
                }
            }
            if (!function_exists('session')) {
                function session(): object
                {
                    return new class {
                        public function get(?string $key = null): mixed
                        {
                            return $key === 'user' ? ($GLOBALS['RAMES_TEST_USER'] ?? null) : null;
                        }

                        public function set(string $key, mixed $value): void
                        {
                        }

                        public function delete(string $key): void
                        {
                        }

                        public function pull(string $key): mixed
                        {
                            return null;
                        }
                    };
                }
            }
        }
        PHP;

    private string $tmp = '';

    /** @var array<string,mixed> */
    private array $configState = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames-folderdelete-' . bin2hex(random_bytes(5));
        foreach (['config', 'apps', 'database/env', 'nginx/conf', 'sessions', 'logs/deploy', 'projects'] as $dir) {
            mkdir($this->tmp . '/' . $dir, 0777, true);
        }

        $GLOBALS['RAMES_FLASH'] = [];
        $this->configState = $this->snapshotConfigState();
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '') {
            SqliteDatabase::reset();
            ServerResolver::forgetMemo();
            $this->restoreConfigState($this->configState);
            $this->removeTree($this->tmp);
        }
        unset($GLOBALS['RAMES_FLASH'], $GLOBALS['RAMES_TEST_USER']);
    }

    // ==================================================================
    // Lifecycle
    // ==================================================================

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDeleteRemovesOnlyDashboardArtifacts(): void
    {
        $this->installStubs();
        $dir = $this->makeProject('demo-app');
        file_put_contents($dir . '/data-user.txt', "data milik user\n");
        mkdir($dir . '/.rames', 0700, true);
        file_put_contents($dir . '/.rames/docker-compose.override.limits.yml', "services: {}\n");
        file_put_contents($dir . '/.rames/docker-compose.override.env.yml', "services: {}\n");
        $nginxConf = $this->tmp . '/nginx/conf/demo.conf';
        file_put_contents($nginxConf, "# vhost\n");
        file_put_contents($this->tmp . '/database/env/demo.env', "FOO=bar\n");

        $app = $this->createFolderApp('demo', $dir);

        $response = (new DeploymentController())->delete($this->deleteRequest($app['id'], 'demo'), (string) $app['id']);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/apps', $response->getHeader('Location'));
        self::assertNull((new AppStore())->find((string) $app['id']), 'record app dilepas');

        self::assertFileExists($dir . '/docker-compose.yml', 'berkas compose user utuh');
        self::assertFileExists($dir . '/docker-compose.override.yml', 'override user utuh');
        self::assertFileExists($dir . '/data-user.txt', 'isi folder user utuh');
        self::assertDirectoryDoesNotExist($dir . '/.rames', 'override generated Rames dibuang');
        self::assertFileDoesNotExist($nginxConf, 'config Nginx app dibuang');
        self::assertFileDoesNotExist($this->tmp . '/database/env/demo.env', 'managed env dibuang');

        $flash = $GLOBALS['RAMES_FLASH'];
        self::assertCount(1, $flash);
        self::assertSame('success', $flash[0]['type']);
        self::assertStringContainsString('TIDAK dihentikan/dihapus', $flash[0]['message']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDeleteDoesNotCreateRamesDirectoryWhenAbsent(): void
    {
        $this->installStubs();
        $dir = $this->makeProject('tanpa-rames');
        $app = $this->createFolderApp('tanpa-rames', $dir);

        $response = (new DeploymentController())->delete($this->deleteRequest($app['id'], 'tanpa-rames'), (string) $app['id']);

        self::assertSame('/apps', $response->getHeader('Location'));
        self::assertDirectoryDoesNotExist($dir . '/.rames', 'jalur hapus DILARANG membuat .rames baru');
        self::assertNull((new AppStore())->find((string) $app['id']));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDeleteKeepsUserFilesInsideRamesDirectory(): void
    {
        $this->installStubs();
        $dir = $this->makeProject('rames-campur');
        mkdir($dir . '/.rames', 0700, true);
        file_put_contents($dir . '/.rames/docker-compose.override.limits.yml', "services: {}\n");
        file_put_contents($dir . '/.rames/catatan-user.txt', "milik user\n");
        $app = $this->createFolderApp('rames-campur', $dir);

        (new DeploymentController())->delete($this->deleteRequest($app['id'], 'rames-campur'), (string) $app['id']);

        self::assertFileDoesNotExist($dir . '/.rames/docker-compose.override.limits.yml');
        self::assertFileExists($dir . '/.rames/catatan-user.txt', 'berkas user di .rames/ tidak boleh dihapus');
        self::assertNull((new AppStore())->find((string) $app['id']));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDeleteDoesNotFollowSymlinkedRamesDirectory(): void
    {
        $this->installStubs();
        $dir = $this->makeProject('rames-symlink');
        $target = $this->tmp . '/target-luar';
        mkdir($target, 0777, true);
        file_put_contents($target . '/docker-compose.override.limits.yml', "services: {}\n");
        symlink($target, $dir . '/.rames');
        $app = $this->createFolderApp('rames-symlink', $dir);

        (new DeploymentController())->delete($this->deleteRequest($app['id'], 'rames-symlink'), (string) $app['id']);

        self::assertFileExists($target . '/docker-compose.override.limits.yml', 'target symlink tidak boleh disentuh');
        self::assertTrue(is_link($dir . '/.rames'), 'symlink .rames tidak dihapus');
        self::assertNull((new AppStore())->find((string) $app['id']));
    }

    // ==================================================================
    // Helper
    // ==================================================================

    private function makeProject(string $name): string
    {
        $dir = $this->tmp . '/projects/' . $name;
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/docker-compose.yml', "services:\n  web:\n    image: nginx:alpine\n");
        file_put_contents($dir . '/docker-compose.override.yml', "services:\n  web:\n    environment:\n      A: b\n");

        return (string) realpath($dir);
    }

    /** @return array<string,mixed> */
    private function createFolderApp(string $name, string $dir): array
    {
        return (new AppStore())->create([
            'name' => $name,
            'source' => 'compose',
            'origin' => 'folder',
            'local_path' => $dir,
            'compose_dir' => $dir,
            'compose_file' => 'docker-compose.yml',
            'compose_files' => ['docker-compose.yml', 'docker-compose.override.yml'],
            'primary_service' => 'web',
            'status' => 'running',
        ]);
    }

    private function deleteRequest(string $id, string $name): Request
    {
        $body = http_build_query(['confirm_name' => $name]);

        return new Request(
            "POST /apps/{$id}/delete HTTP/1.1\r\nHost: localhost\r\n"
            . "Content-Type: application/x-www-form-urlencoded\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body
        );
    }

    private function installStubs(): void
    {
        $GLOBALS['RAMES_TEST_USER'] = self::ADMIN;
        $GLOBALS['RAMES_FLASH'] = [];

        if (!function_exists('flash_set')) {
            $file = $this->tmp . '/stubs.php';
            file_put_contents($file, self::STUB_SOURCE);
            require $file;
        }

        if (!defined('BASE_PATH')) {
            define('BASE_PATH', dirname(__DIR__));
        }
        if (!function_exists('app_subdomain_of')) {
            require_once dirname(__DIR__) . '/app/functions.php';
        }

        ini_set('session.save_path', $this->tmp . '/sessions');

        Config::clear();
        file_put_contents($this->tmp . '/config/app.php', "<?php return [];\n");
        file_put_contents($this->tmp . '/config/deploy.php', '<?php return ' . var_export([
            'sqlite_file' => $this->tmp . '/rames.sqlite',
            'sqlite_dir' => $this->tmp,
            'apps_path' => $this->tmp . '/apps',
            'database_path' => $this->tmp . '/database',
            'nginx_conf_path' => $this->tmp . '/nginx/conf',
            'nginx_enabled_path' => '',
            'app_domain' => 'example.test',
            'port_range' => ['start' => 30000, 'end' => 30999],
            // Tidak ada daemon Docker: teardown apa pun akan gagal keras.
            'docker_socket' => $this->tmp . '/tidak-ada.sock',
        ], true) . ';' . PHP_EOL);
        Config::load($this->tmp . '/config');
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

    private function removeTree(string $path): void
    {
        if (is_link($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            if (is_file($path)) {
                @unlink($path);
            }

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
}
