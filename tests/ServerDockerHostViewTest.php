<?php
declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Smoke render panel **"Pemeliharaan Docker host"** di halaman edit server
 * (`app/view/server/form.php`) + kontrak `public/js/server.js` yang memakainya.
 *
 * Panel hanya placeholder: seluruh data & aksi dijalankan JS lewat
 * `/servers/{id}/docker-host*` (admin-only). Yang dikunci di sini:
 *  - panel hanya dirender pada mode **edit** dengan id server (bukan create,
 *    bukan form yang dirender ulang tanpa id);
 *  - atribut `data-*` yang dibaca JS (`data-server-id`, `data-confirm-word`)
 *    dan id elemen yang dipasangi listener benar-benar ada;
 *  - `server.js` memuat (cache-bust naik) — tanpa itu tombol tidak berfungsi;
 *  - JS baru tidak memakai `innerHTML` (nama network/pesan server tidak boleh
 *    menjadi markup) dan tidak memakai emoji.
 *
 * View repo ini tidak bisa dirender di test biasa (butuh helper session/request
 * Webman), jadi tiap test berjalan di proses terpisah dengan stub global.
 */
class ServerDockerHostViewTest extends TestCase
{
    /** Akar view (`app/view`) tanpa bergantung pada helper framework. */
    private const VIEW_DIR = __DIR__ . '/../app/view';

    /** Akar repo (untuk membaca `public/js/server.js`). */
    private const ROOT_DIR = __DIR__ . '/..';

    private const STUB_SOURCE = <<<'PHP'
        <?php
        /**
         * Stub helper dashboard untuk smoke render panel Docker host
         * (tests/ServerDockerHostViewTest.php). Hanya hidup di proses anak.
         */
        namespace {
            if (!function_exists('e')) {
                function e(mixed $value): string
                {
                    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                }
            }
            if (!function_exists('csrf_token')) {
                function csrf_token(): string
                {
                    return 'smoke-csrf-token';
                }
            }
            if (!function_exists('csrf_field')) {
                function csrf_field(): string
                {
                    return '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">';
                }
            }
            if (!function_exists('current_user')) {
                function current_user(): ?array
                {
                    return ['id' => 'u1', 'username' => 'admin', 'role' => 'admin'];
                }
            }
            if (!function_exists('is_admin')) {
                function is_admin(?array $user = null): bool
                {
                    return true;
                }
            }
            if (!function_exists('flash_pull')) {
                function flash_pull(): ?array
                {
                    return null;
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
            if (!function_exists('flash_set')) {
                function flash_set(string $type, string $message): void
                {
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
        }
        PHP;

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEditFormRendersDockerHostPanelForAgentServer(): void
    {
        $html = $this->renderView('server/form.php', [
            'server' => $this->agentRow('vps-jakarta'),
            'errors' => [],
            'isEdit' => true,
            'active' => 'servers',
        ]);

        self::assertStringContainsString('id="docker-host-panel"', $html);
        self::assertStringContainsString('data-server-id="vps-jakarta"', $html);
        self::assertStringContainsString('data-confirm-word="RESTART"', $html);
        self::assertStringContainsString('Pemeliharaan Docker host', $html);

        // Elemen yang dipasangi listener/isi oleh `initDockerHostPanel()`.
        foreach ([
            'id="docker-host-status"',
            'id="docker-host-summary"',
            'id="docker-host-warnings"',
            'id="docker-host-prunable-table"',
            'id="docker-host-prunable"',
            'id="docker-host-prunable-all"',
            'id="docker-host-prune"',
            'id="docker-host-pool"',
        ] as $needle) {
            self::assertStringContainsString($needle, $html, 'Panel kehilangan elemen: ' . $needle);
        }

        // Tanpa `server.js` versi terbaru, panel tidak pernah memuat data.
        self::assertStringContainsString('<script src="/js/server.js?v=7"></script>', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEditFormRendersDockerHostPanelForLocalServer(): void
    {
        $row = $this->agentRow('local');
        $row['kind'] = 'local';
        $row['base_url'] = '';

        $html = $this->renderView('server/form.php', [
            'server' => $row,
            'errors' => [],
            'isEdit' => true,
            'active' => 'servers',
        ]);

        self::assertStringContainsString('id="docker-host-panel"', $html);
        self::assertStringContainsString('data-server-id="local"', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCreateFormHasNoDockerHostPanel(): void
    {
        $html = $this->renderView('server/form.php', [
            'server' => null,
            'errors' => [],
            'isEdit' => false,
            'active' => 'servers',
        ]);

        self::assertStringNotContainsString('docker-host-panel', $html);
        self::assertStringNotContainsString('Pemeliharaan Docker host', $html);
        self::assertStringNotContainsString('/js/server.js', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEditFormWithoutServerIdHasNoDockerHostPanel(): void
    {
        $html = $this->renderView('server/form.php', [
            'server' => [
                'name' => 'tanpa-id',
                'kind' => 'agent',
                'base_url' => '',
                'token' => '',
                'tls_cert_pem' => '',
                'enabled' => '1',
            ],
            'errors' => ['URL agent wajib https://.'],
            'isEdit' => true,
            'active' => 'servers',
        ]);

        self::assertStringNotContainsString('docker-host-panel', $html);
    }

    public function testServerJsDockerHostBlockUsesTextNodesAndExpectedEndpoints(): void
    {
        $js = (string) file_get_contents(self::ROOT_DIR . '/public/js/server.js');

        $start = strpos($js, 'Pemeliharaan Docker host (`/servers/{id}`');
        self::assertNotFalse($start, 'Blok Docker host tidak ditemukan di public/js/server.js');
        $block = substr($js, (int) $start);

        // Data server (nama network, pesan galat) wajib lewat textContent/node —
        // bukan innerHTML.
        self::assertStringNotContainsString('.innerHTML', $block);
        self::assertStringContainsString('textContent', $block);
        self::assertStringContainsString('ramesIconNode', $block);

        // Kontrak endpoint dashboard (jangan bergeser tanpa update backend).
        foreach (["'/docker-host'", "'/prune'", "'/pool'", "'/status'"] as $suffix) {
            self::assertStringContainsString($suffix, $js, 'Kontrak endpoint Docker host berubah: ' . $suffix);
        }

        // Tidak ada emoji/glif sebagai ikon.
        self::assertDoesNotMatchRegularExpression(
            '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u',
            $block,
            'Blok Docker host memakai emoji/glif — ikon wajib lewat icon_paths()/ramesIcon().'
        );
    }

    /**
     * @param array<string,mixed> $vars
     */
    private function renderView(string $relative, array $vars): string
    {
        $this->installStubs();

        $file = self::VIEW_DIR . '/' . $relative;
        self::assertFileExists($file, 'View tidak ditemukan: ' . $relative);

        extract($vars, EXTR_SKIP);

        ob_start();
        try {
            include $file;
        } catch (\Throwable $error) {
            ob_end_clean();
            throw $error;
        }

        return (string) ob_get_clean();
    }

    private function installStubs(): void
    {
        if (!function_exists('csrf_field')) {
            $file = sys_get_temp_dir() . '/rames-docker-host-view-stubs-' . getmypid() . '.php';
            file_put_contents($file, self::STUB_SOURCE);
            require $file;
            unlink($file);
        }

        // Header/footer merender sprite ikon ⇒ butuh helper produksi.
        if (!function_exists('svg_icon')) {
            require_once dirname(__DIR__) . '/app/functions.php';
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function agentRow(string $id): array
    {
        return [
            'id' => $id,
            'name' => $id === 'local' ? 'lokal-utama' : $id,
            'kind' => 'agent',
            'enabled' => true,
            'base_url' => 'https://10.0.0.12:8443',
            'token' => '',
            'has_token' => true,
            'tls_cert_pem' => '-----BEGIN CERTIFICATE-----',
            'tls_fingerprint' => 'AB:CD:EF',
            'domain' => 'contoh.id',
            'notes' => 'server uji',
            'port_range' => ['start' => 31000, 'end' => 31999],
        ];
    }
}
