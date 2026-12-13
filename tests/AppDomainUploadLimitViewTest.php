<?php
declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Smoke render UI "Batas Unggah Nginx" di tab Sumber Daya app
 * (`app/view/app/partials/detail-upload-limit-card.php`).
 *
 * Kontrak backend yang dipakai view (sudah ada, tidak diuji ulang di sini):
 *  - `apps.json.nginx_upload_limit_mb` (int 0..10240; 0/absen = tanpa direktif),
 *  - `app\library\Nginx\NginxUploadLimit::fromApp()` untuk membaca nilai,
 *  - `POST /apps/{id}/upload-limit` field `upload_limit_mb`, ability `domain`.
 *
 * View repo ini memanggil helper global yang butuh session/request Webman
 * (`csrf_field()`, `current_user()`, `is_admin()`, `app_subdomain()`), jadi tiap
 * test berjalan di **proses terpisah** dengan helper global di-stub lewat berkas
 * temp (pola `tests/NginxServerViewTest.php`) supaya stub tidak bocor ke tes
 * lain. Test hanya merender berkas view; tidak menyentuh store, Docker, HTTP,
 * atau jaringan.
 */
class AppDomainUploadLimitViewTest extends TestCase
{
    /** Akar view (`app/view`) tanpa bergantung pada helper framework. */
    private const VIEW_DIR = __DIR__ . '/../app/view';

    /** Partial yang dirender (kartu Batas Unggah Nginx di tab Sumber Daya). */
    private const PARTIAL = 'app/partials/detail-upload-limit-card.php';

    /** Id app contoh — dipakai pada `action` form. */
    private const APP_ID = 'app-uji';

    /**
     * Stub helper global (namespace global, guard `function_exists`).
     * Hanya di-`require` dari test ber-`RunInSeparateProcess`.
     */
    private const STUB_SOURCE = <<<'PHP'
        <?php
        /**
         * Stub helper dashboard untuk smoke render partial batas unggah
         * (tests/AppDomainUploadLimitViewTest.php).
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
        }
        PHP;

    // ==================================================================
    // Form: pemilik/operator (ability `domain`) melihat form
    // ==================================================================

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDomainEditorSeesUploadLimitFormWithCurrentValue(): void
    {
        $html = $this->renderPartial($this->vars([
            'app' => $this->app(['nginx_upload_limit_mb' => 512]),
        ]));

        // Kartu + form sesuai kontrak POST /apps/{id}/upload-limit.
        self::assertStringContainsString('Batas Unggah Nginx', $html);
        self::assertStringContainsString('action="/apps/' . self::APP_ID . '/upload-limit"', $html);
        self::assertStringContainsString('name="upload_limit_mb"', $html);
        self::assertStringContainsString('id="upload-limit-mb"', $html);
        self::assertStringContainsString('name="_token"', $html, 'Form mutasi wajib membawa token CSRF');
        self::assertStringContainsString('min="0"', $html);
        self::assertStringContainsString('max="10240"', $html);
        self::assertStringContainsString('step="1"', $html);

        // Nilai saat ini dirender pada input.
        self::assertStringContainsString('value="512"', $html);
        self::assertStringContainsString('Simpan &amp; Terapkan', $html);

        // Penjelasan inti: default host 1 MB ⇒ 413 sebelum mencapai container.
        self::assertStringContainsString('413', $html);
        self::assertStringContainsString('10240 MB', $html);
        self::assertStringContainsString('mengujinya dengan', $html);
        self::assertStringContainsString('nginx -t', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUploadLimitCardNoLongerRendersInDomainTab(): void
    {
        $html = $this->renderFile('app/partials/detail-tab-domain.php', $this->vars([
            'app' => $this->app(['nginx_upload_limit_mb' => 512]),
        ]));

        self::assertStringContainsString('id="tab-domain"', $html);
        self::assertStringNotContainsString('id="upload-limit-card"', $html, 'Kartu dipindah ke tab Sumber Daya');
    }

    // ==================================================================
    // Nilai 0 / absen: tanpa direktif, ikut default host
    // ==================================================================

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAbsentOrZeroLimitRendersEmptyInputAndDefaultHostStatus(): void
    {
        $absent = $this->renderPartial($this->vars(['app' => $this->app()]));
        self::assertStringNotContainsString('value="0"', $absent, 'Input harus kosong (bukan 0) saat batas belum disetel');
        self::assertStringContainsString('Belum disetel', $absent);
        self::assertStringContainsString('mengikuti default host', $absent);

        $explicitZero = $this->renderPartial($this->vars([
            'app' => $this->app(['nginx_upload_limit_mb' => 0]),
        ]));
        self::assertStringNotContainsString('value="0"', $explicitZero);
        self::assertStringContainsString('mengikuti default host', $explicitZero);
        self::assertStringContainsString('action="/apps/' . self::APP_ID . '/upload-limit"', $explicitZero);
    }

    // ==================================================================
    // Tanpa ability `domain`: form tidak dirender
    // ==================================================================

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUserWithoutDomainAbilityDoesNotGetTheForm(): void
    {
        $html = $this->renderPartial($this->vars([
            'app' => $this->app(['nginx_upload_limit_mb' => 512]),
            'canDomain' => false,
        ]));

        self::assertStringNotContainsString('/upload-limit', $html, 'Tanpa ability `domain` endpoint tidak boleh dirender');
        self::assertStringNotContainsString('name="upload_limit_mb"', $html);
        self::assertStringNotContainsString('upload-limit-mb', $html);
        self::assertStringContainsString('Anda tidak punya hak mengubah batas unggah app ini.', $html);
    }

    // ==================================================================
    // Tanpa host port: tidak ada vhost ⇒ batas unggah tidak berlaku
    // ==================================================================

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAppWithoutHostPortShowsNotApplicableNoteInsteadOfForm(): void
    {
        $html = $this->renderPartial($this->vars([
            'app' => $this->app(['nginx_upload_limit_mb' => 512]),
            'hasHostPort' => false,
        ]));

        self::assertStringNotContainsString('action="/apps/' . self::APP_ID . '/upload-limit"', $html);
        self::assertStringNotContainsString('upload-limit-mb', $html);
        self::assertStringNotContainsString('name="upload_limit_mb"', $html);
        self::assertStringContainsString('batas unggah Nginx tidak berlaku', $html);
        self::assertStringContainsString('Deploy Ulang', $html);
    }

    // ==================================================================
    // Helper
    // ==================================================================

    /**
     * Data app contoh (field minimal yang dibaca partial).
     *
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function app(array $overrides = []): array
    {
        return array_merge([
            'id' => self::APP_ID,
            'name' => 'uji',
            'subdomain' => 'uji.contoh.id',
            'subdomain_label' => '',
            'subdomain_custom' => false,
            'custom_domain' => '',
            'custom_domains' => [],
        ], $overrides);
    }

    /**
     * Variabel partial selain `$app` (nilai default: host port ada, hak ada).
     *
     * `$domainServerAddress/$domainRecordType/$domainServerLabel` bukan input
     * partial — partial menurunkannya sendiri dari `$serverAddress`/`$serverName`
     * (lihat detail-setup.php).
     *
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function vars(array $overrides = []): array
    {
        return array_merge([
            'app' => $this->app(),
            'hasHostPort' => true,
            'canDomain' => true,
            'canRoutes' => true,
            'canSsl' => true,
            'sslSupported' => true,
            'customDomain' => '',
            'customDomains' => [],
            'customSslStatus' => 'disabled',
            'customSslActive' => false,
            'customSslPending' => false,
            'customSslFailed' => false,
            'customSslExpiresAt' => null,
            'customSslError' => null,
            'appRoutes' => [],
            'appPorts' => [],
            'portContext' => [],
            'appServerName' => 'lokal',
            'serverAddress' => '',
            'serverName' => 'lokal',
        ], $overrides);
    }

    /**
     * Render partial dengan variabel sesuai kontrak view (tanpa HTTP/webman).
     *
     * @param array<string,mixed> $vars
     */
    private function renderPartial(array $vars): string
    {
        return $this->renderFile(self::PARTIAL, $vars);
    }

    /**
     * Render partial apa pun di bawah `app/view` dengan stub yang sama.
     *
     * @param array<string,mixed> $vars
     */
    private function renderFile(string $partial, array $vars): string
    {
        $this->installStubs();

        $file = self::VIEW_DIR . '/' . $partial;
        self::assertFileExists($file, 'Partial tidak ditemukan: ' . $partial);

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
            $file = sys_get_temp_dir() . '/rames-upload-limit-view-stubs-' . getmypid() . '.php';
            file_put_contents($file, self::STUB_SOURCE);
            require $file;
            unlink($file);
        }

        // Partial memakai `svg_icon()` produksi (bila kartu lain ditambahkan).
        if (!function_exists('svg_icon')) {
            require_once dirname(__DIR__) . '/app/functions.php';
        }
    }
}
