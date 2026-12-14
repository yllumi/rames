<?php
declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Smoke render tab **Restic & S3** (repo migrasi global) di halaman Config
 * (`app/view/nginx/index.php` + `partials/tab-restic.php`).
 *
 * Pola sama dengan `tests/BrandingTabViewTest.php`: tiap test berjalan di proses
 * terpisah dengan stub helper global lewat berkas temp (tidak bocor ke test lain).
 *
 * Kontrak yang dibuktikan:
 *  (i)   tab `data-tab="restic"` + pane `#pane-restic` dirender dan aktif saat
 *        `$tab === 'restic'` (hanya bila `$tabs` memuat `restic`);
 *  (ii)  form global memakai `POST /nginx/restic`, CSRF, hidden `tab=restic`,
 *        field `restic_repository`, `restic_region`, `restic_access_key_id`,
 *        `restic_s3_access_key`, `restic_passphrase`, checkbox `restic_clear`,
 *        dan tombol "Simpan & terapkan ke semua agent";
 *  (iii) ringkasan publik dirender ter-escape (repo, fingerprint, status, galat)
 *        tanpa nilai rahasia mentah; input password selalu kosong;
 *  (iv)  partial defensif saat `$resticGlobal` kosong/tidak ada;
 *  (v)   kompatibilitas: bila `$tabs` lama tidak memuat `restic`, tab/pane
 *        Restic tidak dirender dan halaman tetap utuh.
 */
class ResticTabViewTest extends TestCase
{
    /** Akar view (`app/view`) tanpa bergantung pada helper framework. */
    private const VIEW_DIR = __DIR__ . '/../app/view';

    /** Nilai rahasia contoh — tidak boleh muncul di HTML mana pun. */
    private const SAMPLE_ACCESS = 'AKIA_SMOKE_RAHASIA_ACCESS';
    private const SAMPLE_SECRET = 'KUNCI_SMOKE_RAHASIA_SEKRET';
    private const SAMPLE_PASS = 'PASSPHRASE_SMOKE_RAHASIA';

    /**
     * Stub helper global (namespace global, guard `function_exists`).
     * Hanya di-`require` dari dalam test ber-`RunInSeparateProcess`.
     */
    private const STUB_SOURCE = <<<'PHP'
        <?php
        /**
         * Stub helper dashboard untuk smoke render view (tests/ResticTabViewTest.php).
         * Hanya hidup di proses anak proses-terpisah PHPUnit.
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
            if (!function_exists('flash_set')) {
                function flash_set(string $type, string $message): void
                {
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
            if (!function_exists('app_role')) {
                function app_role(array $app, ?array $user = null): ?string
                {
                    return 'owner';
                }
            }
            if (!function_exists('app_can')) {
                function app_can(string $ability, array $app, ?array $user = null): bool
                {
                    return true;
                }
            }
            if (!function_exists('app_role_label')) {
                function app_role_label(?string $role): string
                {
                    return ucfirst((string) $role);
                }
            }
            if (!function_exists('user_names')) {
                function user_names(): array
                {
                    return ['u1' => 'admin'];
                }
            }
            if (!function_exists('template_logo_map')) {
                function template_logo_map(?string $dir = null): array
                {
                    return [];
                }
            }
            if (!function_exists('app_subdomain')) {
                function app_subdomain(string|array|null $value = null, ?\app\library\Deploy\ServerResolver $resolver = null): string
                {
                    $label = is_array($value) ? (string) ($value['subdomain'] ?? '') : (string) $value;

                    return $label === '' ? '' : $label . '.contoh.id';
                }
            }
            if (!function_exists('app_subdomain_of')) {
                function app_subdomain_of(array $app, ?\app\library\Deploy\ServerResolver $resolver = null): string
                {
                    return app_subdomain($app, $resolver);
                }
            }
            if (!function_exists('app_subdomain_label')) {
                function app_subdomain_label(array $app, ?\app\library\Deploy\ServerResolver $resolver = null): string
                {
                    return (string) ($app['subdomain'] ?? '');
                }
            }
            if (!function_exists('app_subdomain_is_custom')) {
                function app_subdomain_is_custom(array $app, ?\app\library\Deploy\ServerResolver $resolver = null): bool
                {
                    return false;
                }
            }
            if (!function_exists('app_subdomain_valid')) {
                function app_subdomain_valid(string|array|null $value, ?\app\library\Deploy\ServerResolver $resolver = null): bool
                {
                    return true;
                }
            }
        }
        PHP;

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testResticTabRendersGlobalFormAndSafeSummary(): void
    {
        $html = $this->renderView('nginx/index.php', $this->nginxVars([
            'repository' => 's3:https://s3.example.test/rames/migration',
            'region' => 'sg-sgp-1',
            'has_access_key' => true,
            'has_secret_key' => true,
            'has_passphrase' => true,
            'access_key_fingerprint' => 'abcd1234',
            'passphrase_fingerprint' => 'efgh5678',
            'updated_at' => '2026-01-01T00:00:00+00:00',
            'synced_at' => '2026-01-01T00:05:00+00:00',
            'sync_error' => 'sebagian server gagal <x>',
            // Nilai mentah (seandainya ikut terkirim) tidak boleh dirender.
            'access_key_id' => self::SAMPLE_ACCESS,
            'secret_access_key' => self::SAMPLE_SECRET,
            'passphrase' => self::SAMPLE_PASS,
        ], ['update', 'nginx', 'template', 'restic', 'branding'], 'restic'));

        // Tab + pane aktif saat tab=restic.
        self::assertStringContainsString('data-tab="restic"', $html);
        self::assertStringContainsString('id="pane-restic"', $html);
        self::assertMatchesRegularExpression(
            '/<div class="tab-pane fade show active" id="pane-restic"/',
            $html,
            'pane Restic harus aktif saat tab=restic'
        );

        // Form global: target, CSRF, hidden tab, field, clear, tombol.
        self::assertStringContainsString('method="post" action="/nginx/restic"', $html);
        self::assertStringContainsString('name="_token" value="smoke-csrf-token"', $html);
        self::assertStringContainsString('<input type="hidden" name="tab" value="restic">', $html);
        foreach ([
            'restic_repository',
            'restic_region',
            'restic_access_key_id',
            'restic_s3_access_key',
            'restic_passphrase',
            'restic_clear',
        ] as $field) {
            self::assertStringContainsString('name="' . $field . '"', $html, 'Field form hilang: ' . $field);
        }
        self::assertStringContainsString('id="restic-clear"', $html);
        self::assertStringContainsString('Simpan &amp; terapkan ke semua agent', $html);

        // Ringkasan publik aman + galat ter-escape.
        self::assertStringContainsString('s3:https://s3.example.test/rames/migration', $html);
        self::assertStringContainsString('sg-sgp-1', $html);
        self::assertStringContainsString('abcd1234', $html);
        self::assertStringContainsString('efgh5678', $html);
        self::assertStringContainsString('2026-01-01T00:00:00+00:00', $html);
        self::assertStringContainsString('2026-01-01T00:05:00+00:00', $html);
        self::assertStringContainsString('sebagian server gagal &lt;x&gt;', $html);
        self::assertStringContainsString('tersimpan', $html);
        self::assertStringContainsString('Secret access key', $html);

        // Input password selalu kosong.
        self::assertMatchesRegularExpression('/name="restic_access_key_id"\s+value=""/', $html);
        self::assertMatchesRegularExpression('/name="restic_s3_access_key"\s+value=""/', $html);
        self::assertMatchesRegularExpression('/name="restic_passphrase"\s+value=""/', $html);

        // Tab lain tetap ada.
        self::assertStringContainsString('data-tab="update"', $html);
        self::assertStringContainsString('data-tab="branding"', $html);

        // Tidak ada nilai rahasia mentah dan tidak ada kata "secret" lowercase.
        self::assertStringNotContainsString(self::SAMPLE_ACCESS, $html);
        self::assertStringNotContainsString(self::SAMPLE_SECRET, $html);
        self::assertStringNotContainsString(self::SAMPLE_PASS, $html);
        self::assertStringNotContainsString('secret', $html);
        self::assertStringNotContainsString('name="restic_secret_access_key"', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testResticTabPartialRendersDefensivelyWithoutPayload(): void
    {
        $html = $this->renderView('nginx/partials/tab-restic.php', []);

        self::assertStringContainsString('method="post" action="/nginx/restic"', $html);
        self::assertStringContainsString('name="_token"', $html);
        self::assertStringContainsString('name="restic_repository"', $html);
        self::assertStringContainsString('name="restic_clear"', $html);
        self::assertStringContainsString('Belum ada konfigurasi repo migrasi global', $html);
        self::assertStringNotContainsString('secret', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testResticTabPartialEscapesPublicFields(): void
    {
        $html = $this->renderView('nginx/partials/tab-restic.php', [
            'resticGlobal' => [
                'repository' => 's3:https://evil"><script>alert(1)</script>',
                'region' => '<b>region</b>',
                'has_access_key' => true,
                'has_secret_key' => false,
                'has_passphrase' => true,
                'access_key_fingerprint' => '<i>fp</i>',
                'passphrase_fingerprint' => '',
                'updated_at' => '',
                'synced_at' => '',
                'sync_error' => '<em>galat</em>',
            ],
        ]);

        self::assertStringContainsString('s3:https://evil&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringNotContainsString('<b>region</b>', $html);
        self::assertStringContainsString('&lt;b&gt;region&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<i>fp</i>', $html);
        self::assertStringContainsString('&lt;i&gt;fp&lt;/i&gt;', $html);
        self::assertStringNotContainsString('<em>galat</em>', $html);
        self::assertStringContainsString('&lt;em&gt;galat&lt;/em&gt;', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNginxIndexOmitsResticTabWhenTabsListDoesNotIncludeIt(): void
    {
        $vars = $this->nginxVars([
            'repository' => 's3:https://s3.example.test/rames/migration',
            'region' => '',
            'has_access_key' => false,
            'has_secret_key' => false,
            'has_passphrase' => false,
            'access_key_fingerprint' => '',
            'passphrase_fingerprint' => '',
            'updated_at' => '',
            'synced_at' => '',
            'sync_error' => '',
        ], ['update', 'nginx', 'template', 'branding'], 'update');

        $html = $this->renderView('nginx/index.php', $vars);

        self::assertStringContainsString('data-tab="update"', $html);
        self::assertStringContainsString('data-tab="branding"', $html);
        self::assertStringNotContainsString('data-tab="restic"', $html);
        self::assertStringNotContainsString('id="pane-restic"', $html);
        self::assertStringNotContainsString('action="/nginx/restic"', $html);
    }

    /**
     * Payload kontrak `NginxController::index()` (subset yang dibutuhkan view).
     *
     * @param array<string,mixed> $resticGlobal
     * @param array<int,string>   $tabs
     * @return array<string,mixed>
     */
    private function nginxVars(array $resticGlobal, array $tabs, string $tab): array
    {
        return [
            'status' => null,
            'update' => [
                'running' => false,
                'branch' => 'main',
                'check' => ['update_available' => false, 'local_sha' => 'abcdef1234567890', 'remote_sha' => null],
                'preflight' => ['ok' => false, 'errors' => [], 'warnings' => []],
            ],
            'templates' => [],
            'pull' => null,
            'branding' => null,
            'servers' => [],
            'resticGlobal' => $resticGlobal,
            'tab' => $tab,
            'tabs' => $tabs,
            'php_version' => '8.4.99-smoke',
        ];
    }

    /**
     * Render view dengan variabel sesuai kontrak controller (tanpa HTTP/webman).
     *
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

    /**
     * Pasang stub helper global lewat berkas temp ber-namespace global, lalu
     * `require` (fungsi tetap hidup setelah berkasnya dihapus).
     */
    private function installStubs(): void
    {
        if (!function_exists('csrf_field')) {
            $file = sys_get_temp_dir() . '/rames-restic-tab-view-stubs-' . getmypid() . '.php';
            file_put_contents($file, self::STUB_SOURCE);
            require $file;
            unlink($file);
        }

        // Footer/partial merender sprite ikon ⇒ butuh `icon_paths()`/`svg_icon()` produksi.
        if (!function_exists('svg_icon')) {
            require_once dirname(__DIR__) . '/app/functions.php';
        }
    }
}
