<?php
declare(strict_types=1);

namespace Tests;

use app\controller\app\CreateController;
use app\library\Auth\AppAccessDenied;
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
 * Request dengan sesi uji (pola `AppControllerServerScopeTest`).
 *
 * Sesi Workerman dibuat dengan id unik & `session.save_path` di temp supaya
 * `pending_app` yang disimpan controller benar-benar bisa dibaca kembali tanpa
 * menyentuh sesi runtime.
 */
final class FolderCreateSessionRequest extends Request
{
    private ?\Workerman\Protocols\Http\Session $session = null;

    public function session(): \Workerman\Protocols\Http\Session
    {
        return $this->session ??= new \Workerman\Protocols\Http\Session('folder-uji-' . bin2hex(random_bytes(6)));
    }
}

/**
 * Alur wizard create mode **Folder project** (`POST /apps/create/folder`) &
 * endpoint browse `GET /api/local-projects`.
 *
 * Kontrak yang dikunci (kebijakan dashboard = control plane):
 *  (i)   admin + folder valid pun **ditolak** `folderPreview` SEBELUM analisis/
 *        IO: redirect `/apps/create` + flash kebijakan, tanpa `pending_app`,
 *        tanpa record app, tanpa `.rames/`, folder tidak berubah;
 *  (ii)  non-admin ⇒ `AppAccessDenied` (404), untuk browse maupun preview;
 *  (iii) `server_id` apa pun (termasuk server agent) tidak mengubah penolakan —
 *        tidak ada `pending_app`/record yang ditulis;
 *  (iv)  `GET /api/local-projects` memakai allowlist (path luar root ⇒ `code=1`)
 *        dan payload `path` non-skalar tidak merusak endpoint;
 *  (v)   `createForm()`: non-admin `?mode=folder` ⇒ 404; admin tanpa allowlist ⇒
 *        redirect `/apps/create` + flash error; admin dengan allowlist ⇒ wizard
 *        dirender tanpa tab/form folder (URL lama jatuh ke wizard Git).
 *
 * Semua data & konfigurasi temp (`sys_get_temp_dir()`); Docker, sesi runtime,
 * dan `database/` nyata tidak disentuh.
 */
final class FolderCreateFlowTest extends TestCase
{
    /** @var array<string,mixed> */
    private const ADMIN = ['id' => 'u1', 'username' => 'admin', 'role' => 'admin'];

    /** @var array<string,mixed> */
    private const MEMBER = ['id' => 'u2', 'username' => 'budi', 'role' => 'member'];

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
            if (!function_exists('csrf_token')) {
                function csrf_token(): string
                {
                    return 'uji-csrf-token';
                }
            }
            if (!function_exists('csrf_field')) {
                function csrf_field(): string
                {
                    return '<input type="hidden" name="_token" value="uji-csrf-token">';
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
            if (!function_exists('brand_name')) {
                function brand_name(): string
                {
                    return 'Rames';
                }
            }
            if (!function_exists('brand_logo_url')) {
                function brand_logo_url(): string
                {
                    return '/logo-small.png';
                }
            }
            if (!function_exists('update_badge')) {
                function update_badge(): array
                {
                    return ['available' => false];
                }
            }
            if (!function_exists('current_credit_balance')) {
                function current_credit_balance(): ?float
                {
                    return null;
                }
            }
            if (!function_exists('format_credits')) {
                function format_credits(float $value, int $decimals = 2): string
                {
                    return number_format($value, $decimals, ',', '.');
                }
            }
            if (!function_exists('error_badge_count')) {
                function error_badge_count(): int
                {
                    return 0;
                }
            }
            if (!function_exists('template_logo_map')) {
                function template_logo_map(?string $dir = null): array
                {
                    return [];
                }
            }
        }
        PHP;

    private string $tmp = '';

    /** @var array<string,mixed> */
    private array $configState = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames-folderflow-' . bin2hex(random_bytes(5));
        foreach (['config', 'apps', 'database/env', 'nginx/conf', 'sessions', 'projects'] as $dir) {
            mkdir($this->tmp . '/' . $dir, 0777, true);
        }

        $GLOBALS['RAMES_FLASH'] = [];
        $this->configState = $this->snapshotConfigState();
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();
        $this->restoreConfigState($this->configState);
        if ($this->tmp !== '') {
            $this->removeTree($this->tmp);
        }
        unset($GLOBALS['RAMES_FLASH'], $GLOBALS['RAMES_TEST_USER']);
    }

    // ==================================================================
    // (i) Endpoint folder legacy — ditolak sebelum analisis/IO
    // ==================================================================

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFolderPreviewIsRejectedBeforeAnyAnalysis(): void
    {
        $this->installStubs(self::ADMIN);
        $this->useConfig(['local_project_roots' => [$this->projectsRoot()]]);
        $dir = $this->makeProject('demo-app');
        $before = $this->folderSnapshot($dir);

        $request = $this->postForm('/apps/create/folder', [
            'name' => 'demo',
            'subdomain' => 'demo',
            'folder' => $dir,
        ]);
        $response = (new CreateController())->folderPreview($request);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/apps/create', $response->getHeader('Location'), 'kembali ke wizard, bukan konfirmasi');
        self::assertNull($request->session()->get('pending_app'), 'penolakan awal: pending_app tidak ditulis');

        self::assertSame($before, $this->folderSnapshot($dir), 'tidak ada analisis/IO: folder tidak berubah');
        self::assertDirectoryDoesNotExist($dir . '/.rames', 'endpoint ditolak sebelum menyentuh folder');
        self::assertSame([], (new AppStore())->all(), 'tidak ada record app yang ditulis');

        $flash = $GLOBALS['RAMES_FLASH'];
        self::assertCount(1, $flash);
        self::assertSame('error', $flash[0]['type']);
        self::assertStringContainsString('tidak lagi didukung', $flash[0]['message']);
        self::assertStringContainsString('server agent', $flash[0]['message']);
        self::assertStringContainsString('control plane', $flash[0]['message']);
    }

    // ==================================================================
    // (ii) Non-admin ⇒ 404
    // ==================================================================

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNonAdminIsRejectedWith404(): void
    {
        $this->installStubs(self::MEMBER);
        $this->useConfig(['local_project_roots' => [$this->projectsRoot()]]);
        $dir = $this->makeProject('milik-member');

        $this->expectException(AppAccessDenied::class);
        (new CreateController())->folderPreview($this->postForm('/apps/create/folder', [
            'name' => 'demo',
            'folder' => $dir,
        ]));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNonAdminCannotBrowse(): void
    {
        $this->installStubs(self::MEMBER);
        $this->useConfig(['local_project_roots' => [$this->projectsRoot()]]);

        $this->expectException(AppAccessDenied::class);
        (new CreateController())->browseLocalProjects($this->getRequest('GET /api/local-projects HTTP/1.1'));
    }

    // ==================================================================
    // (iii) server_id apa pun tidak mengubah penolakan kebijakan
    // ==================================================================

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFolderPreviewRejectsWithAgentServerIdAndWritesNothing(): void
    {
        $this->installStubs(self::ADMIN);
        $this->useConfig(['local_project_roots' => [$this->projectsRoot()]]);
        $dir = $this->makeProject('demo-agent');

        $request = $this->postForm('/apps/create/folder', [
            'name' => 'demo',
            'folder' => $dir,
            'server_id' => 'vps-jakarta',
        ]);
        $response = (new CreateController())->folderPreview($request);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/apps/create', $response->getHeader('Location'));
        self::assertNull($request->session()->get('pending_app'), 'pending wajib tidak disimpan saat ditolak');
        self::assertSame([], (new AppStore())->all());
        self::assertSame('error', $GLOBALS['RAMES_FLASH'][0]['type'] ?? '');
        self::assertStringContainsString('tidak lagi didukung', $GLOBALS['RAMES_FLASH'][0]['message'] ?? '');
    }

    // ==================================================================
    // (iv) Browse & containment
    // ==================================================================

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBrowseListsRootsAndRejectsPathsOutsideTheAllowlist(): void
    {
        $this->installStubs(self::ADMIN);
        $this->useConfig(['local_project_roots' => [$this->projectsRoot()]]);
        $this->makeProject('proyek-a');
        mkdir($this->projectsRoot() . '/proyek-b', 0777, true);

        $controller = new CreateController();

        $root = $this->json((new CreateController())->browseLocalProjects($this->getRequest('GET /api/local-projects HTTP/1.1')));
        self::assertSame(0, $root['code']);
        self::assertSame('', $root['path']);
        self::assertSame([$this->projectsRoot()], $root['roots']);

        $listing = $this->json($controller->browseLocalProjects($this->getRequest(
            'GET /api/local-projects HTTP/1.1',
            ['path' => $this->projectsRoot()]
        )));
        self::assertSame(0, $listing['code']);
        self::assertSame(['proyek-a', 'proyek-b'], array_column($listing['entries'], 'name'));

        $outside = $this->json($controller->browseLocalProjects($this->getRequest(
            'GET /api/local-projects HTTP/1.1',
            ['path' => '/etc']
        )));
        self::assertSame(1, $outside['code']);
        self::assertStringContainsString('di luar direktori proyek yang diizinkan', (string) $outside['error']);

        // Payload non-skalar (path[]) tidak boleh merusak endpoint (dianggap '').
        $arrayPayload = $this->json($controller->browseLocalProjects($this->getRequest(
            'GET /api/local-projects HTTP/1.1',
            ['path' => ['/etc']]
        )));
        self::assertSame(0, $arrayPayload['code']);
        self::assertSame('', $arrayPayload['path']);
    }

    // ==================================================================
    // (v) createForm gating
    // ==================================================================

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCreateFormFolderModeIsAdminOnly(): void
    {
        $this->installStubs(self::MEMBER);
        $this->useConfig(['local_project_roots' => [$this->projectsRoot()]]);

        $this->expectException(AppAccessDenied::class);
        (new CreateController())->createForm($this->getRequest('GET /apps/create HTTP/1.1', ['mode' => 'folder']));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCreateFormFolderModeWithoutAllowlistRedirects(): void
    {
        $this->installStubs(self::ADMIN);
        $this->useConfig(['local_project_roots' => []]);

        $response = (new CreateController())->createForm($this->getRequest('GET /apps/create HTTP/1.1', ['mode' => 'folder']));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/apps/create', $response->getHeader('Location'));
        self::assertCount(1, $GLOBALS['RAMES_FLASH']);
        self::assertSame('error', $GLOBALS['RAMES_FLASH'][0]['type']);
        self::assertStringContainsString('LOCAL_PROJECTS_ROOT', $GLOBALS['RAMES_FLASH'][0]['message']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCreateFormDoesNotOfferFolderMode(): void
    {
        // Kebijakan baru (dashboard = control plane): mode "Folder project"
        // mendaftarkan project di server LOKAL, sedangkan app baru wajib di
        // server agent — tab & form folder tidak boleh ditawarkan lagi. URL
        // `?mode=folder` lama jatuh ke wizard Git (server tetap penolak utama).
        $this->installStubs(self::ADMIN);
        $this->useConfig(['local_project_roots' => [$this->projectsRoot()]]);
        $this->useViewConfig();

        $response = (new CreateController())->createForm($this->getRequest('GET /apps/create HTTP/1.1', ['mode' => 'folder']));
        $html = (string) $response->rawBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('href="/apps/create?mode=folder"', $html, 'tab Folder project tidak boleh dirender');
        self::assertStringNotContainsString('action="/apps/create/folder"', $html, 'form folder tidak boleh dirender');
        self::assertStringNotContainsString('name="folder"', $html);
        self::assertStringContainsString('action="/apps/create"', $html, 'URL lama jatuh ke wizard Git');
        self::assertStringContainsString('name="_token"', $html, 'wizard Git tetap memakai CSRF');
    }

    // ==================================================================
    // Helper
    // ==================================================================

    private function projectsRoot(): string
    {
        return $this->tmp . '/projects';
    }

    private function makeProject(string $name): string
    {
        $dir = $this->projectsRoot() . '/' . $name;
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/docker-compose.yml', implode("\n", [
            'services:',
            '  web:',
            '    build: .',
            '    ports:',
            '      - "8000:80"',
            '',
        ]));
        file_put_contents($dir . '/docker-compose.override.yml', "services:\n  web:\n    environment:\n      A: b\n");
        $real = realpath($dir);
        self::assertNotFalse($real);

        return $real;
    }

    /**
     * @return array<string,string>
     */
    private function folderSnapshot(string $dir): array
    {
        $result = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $result[$entry] = is_file($dir . '/' . $entry) ? (string) file_get_contents($dir . '/' . $entry) : '<dir>';
        }
        ksort($result);

        return $result;
    }

    /** @param array<string,mixed> $query */
    private function getRequest(string $uri, array $query = []): Request
    {
        $path = explode(' ', $uri)[1] ?? '/';
        if ($query !== []) {
            $path .= '?' . http_build_query($query);
        }
        $method = explode(' ', $uri)[0] ?? 'GET';

        return new FolderCreateSessionRequest("{$method} {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n");
    }

    /** @param array<string,mixed> $fields */
    private function postForm(string $uri, array $fields): FolderCreateSessionRequest
    {
        $body = http_build_query($fields);

        return new FolderCreateSessionRequest(
            "POST {$uri} HTTP/1.1\r\nHost: localhost\r\n"
            . "Content-Type: application/x-www-form-urlencoded\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body
        );
    }

    /** @return array<string,mixed> */
    private function json(object $response): array
    {
        $decoded = json_decode((string) $response->rawBody(), true);
        self::assertIsArray($decoded, 'respons JSON wajib valid');

        return $decoded;
    }

    private function installStubs(?array $user): void
    {
        $GLOBALS['RAMES_TEST_USER'] = $user;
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
    }

    /**
     * @param array<string,mixed> $deployOverrides
     */
    private function useConfig(array $deployOverrides): void
    {
        $deploy = $deployOverrides + [
            'sqlite_file' => $this->tmp . '/rames.sqlite',
            'sqlite_dir' => $this->tmp,
            'apps_path' => $this->tmp . '/apps',
            'database_path' => $this->tmp . '/database',
            'nginx_conf_path' => $this->tmp . '/nginx/conf',
            'nginx_enabled_path' => '',
            'app_domain' => 'example.test',
            'port_range' => ['start' => 30000, 'end' => 30999],
            'templates_path' => $this->tmp . '/templates',
            'ssh_keys_path' => $this->tmp . '/keys',
            'docker_socket' => $this->tmp . '/tidak-ada.sock',
            'local_project_max_entries' => 300,
        ];
        Config::clear();
        file_put_contents($this->tmp . '/config/app.php', "<?php return [];\n");
        file_put_contents($this->tmp . '/config/deploy.php', '<?php return ' . var_export($deploy, true) . ';' . PHP_EOL);
        Config::load($this->tmp . '/config');
    }

    private function useViewConfig(): void
    {
        file_put_contents($this->tmp . '/config/view.php', '<?php return ' . var_export([
            'handler' => \support\view\Raw::class,
            'options' => ['view_suffix' => 'php'],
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
