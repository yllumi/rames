<?php
declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

// Helper webman (`app_path()`) membaca konstanta BASE_PATH — definisikan seperti
// test view lain agar bisa dipakai di luar runtime webman.
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Smoke render struktur tab detail app setelah konsolidasi:
 *  1. tab **Sumber Daya** adalah item navigasi paling kanan (setelah Akses) dan
 *     tab **Network** dan **Hapus App** tidak lagi punya item navigasi;
 *  2. tab Sumber Daya memuat kartu **Batas Sumber Daya**, **Batas Unggah Nginx**,
 *     **Server & Migrasi**, dan **Hapus App** (`#tab-limits` → `detail-tab-limits.php`);
 *  3. app impor: kartu batas resource tidak dirender (dikelola di terminal
 *     proyek), tetapi kartu migrasi + "Lepas dari dashboard" tetap ada;
 *  4. tanpa ability delete/migrate (viewer) hanya tabel limit read-only;
 *  5. kartu **External Networks** dirender di dalam `#tab-containers`
 *     (dipindah dari tab Network), dan tidak dirender untuk app impor.
 *
 * Pola sama dengan `DetailEnvTabViewTest`: partial dirender **penuh** di proses
 * terpisah dengan helper global di-stub, dan warning/notice PHP diubah menjadi
 * exception supaya undefined variable langsung menggagalkan tes.
 */
final class ResourceTabViewTest extends TestCase
{
    private const STUB_SOURCE = <<<'PHP'
        <?php
        namespace {
            if (!function_exists('e')) {
                function e(mixed $value): string
                {
                    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                }
            }
            if (!function_exists('csrf_field')) {
                function csrf_field(): string
                {
                    return '<input type="hidden" name="_token" value="test">';
                }
            }
            if (!function_exists('svg_icon')) {
                function svg_icon(string $name): string
                {
                    return '<svg class="icon" aria-hidden="true"><use href="#ico-' . e($name) . '"></use></svg>';
                }
            }
        }
        PHP;

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSumberDayaIsRightmostAndLegacyTabsAreGone(): void
    {
        $html = $this->render('detail-tabs-nav.php', [
            'isCompose' => false,
            'canCompose' => false,
            'isImported' => false,
            'dbContainers' => [],
            'canShare' => true,
            'access' => ['members' => []],
            'canDelete' => true,
            'migration' => null,
        ]);

        $limits = strpos($html, 'id="tab-limits-btn"');
        $access = strpos($html, 'id="tab-access-btn"');
        self::assertNotFalse($limits, 'tab Sumber Daya tidak dirender');
        self::assertNotFalse($access, 'tab Akses tidak dirender');
        self::assertGreaterThan($access, $limits, 'tab Sumber Daya harus di kanan tab Akses');
        self::assertStringNotContainsString('id="tab-network-btn"', $html);
        self::assertStringNotContainsString('id="tab-delete-btn"', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSumberDayaStillReachableForImportedAppWithHostPort(): void
    {
        $html = $this->render('detail-tabs-nav.php', [
            'isCompose' => false,
            'canCompose' => false,
            'isImported' => true,
            'dbContainers' => [],
            'canShare' => false,
            'access' => ['members' => []],
            'canDelete' => false,
            'canDomain' => true,
            'hasHostPort' => true,
            'migration' => null,
        ]);

        self::assertStringContainsString('id="tab-limits-btn"', $html, 'Kartu Batas Unggah Nginx harus tetap terjangkau operator app impor');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSumberDayaContainsLimitsMigrationAndDelete(): void
    {
        $html = $this->renderLimitsTab();

        self::assertStringContainsString('id="tab-limits"', $html);
        self::assertStringContainsString('Batas Sumber Daya', $html);
        self::assertStringContainsString('Batas Unggah Nginx', $html);
        self::assertStringContainsString('action="/apps/app-1/upload-limit"', $html);
        self::assertStringContainsString('id="app-migration"', $html);
        self::assertStringContainsString('Server &amp; Migrasi', $html);
        self::assertStringContainsString('Danger Zone', $html);
        self::assertStringContainsString('data-bs-target="#deleteModal"', $html);
        self::assertStringNotContainsString('id="tab-delete"', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testImportedAppHidesLimitsButKeepsMigrationAndUnlink(): void
    {
        $html = $this->renderLimitsTab([
            'isImported' => true,
            'migrationBlockedReason' => 'App hasil impor project compose eksternal tidak dapat dimigrasikan.',
        ]);

        self::assertStringNotContainsString('Batas Sumber Daya', $html);
        self::assertStringContainsString('id="app-migration"', $html);
        self::assertStringContainsString('tidak dapat dimigrasikan', $html);
        self::assertStringContainsString('Lepas dari dashboard', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testViewerWithoutDeleteOrMigrateGetsReadOnlyLimitsOnly(): void
    {
        $html = $this->renderLimitsTab([
            'canDelete' => false,
            'canMigrate' => false,
            'resourceLimits' => [
                'canManage' => false,
                'services' => ['web'],
                'saved' => ['web' => ['cpus' => 1, 'memory_mb' => 512]],
                'repo' => [],
                'error' => null,
            ],
        ]);

        self::assertStringContainsString('Batas Sumber Daya', $html);
        self::assertStringContainsString('Hanya admin yang dapat mengubah batas resource.', $html);
        self::assertStringNotContainsString('id="app-migration"', $html);
        self::assertStringNotContainsString('data-bs-target="#deleteModal"', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testExternalNetworksCardLivesInContainerTab(): void
    {
        $html = $this->render('detail-tab-containers.php', [
            'app' => [
                'id' => 'app-1',
                'name' => 'myapp',
                'external_networks' => ['shared'],
            ],
            'containers' => [],
            'canCompose' => false,
            'canLogs' => false,
            'canTerminal' => false,
            'canFiles' => false,
            'canNetwork' => true,
            'availableNetworks' => ['shared', 'other'],
            'isBusy' => false,
            'isImported' => false,
            'isLegacyLocal' => false,
            'isRemoteServer' => false,
            'appServerName' => '',
            'proxiedPort' => 0,
            'portMappings' => ['canManage' => false, 'rows' => [], 'error' => null],
        ]);

        self::assertStringContainsString('id="tab-containers"', $html);
        self::assertStringContainsString('External Networks', $html);
        self::assertStringContainsString('action="/apps/app-1/network"', $html);
        self::assertStringNotContainsString('id="tab-network"', $html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testImportedAppDoesNotRenderExternalNetworksCard(): void
    {
        $html = $this->render('detail-tab-containers.php', [
            'app' => ['id' => 'app-1', 'name' => 'myapp', 'external_networks' => []],
            'containers' => [],
            'canCompose' => false,
            'canLogs' => false,
            'canTerminal' => false,
            'canFiles' => false,
            'canNetwork' => true,
            'availableNetworks' => [],
            'isBusy' => false,
            'isImported' => true,
            'isLegacyLocal' => false,
            'isRemoteServer' => false,
            'appServerName' => '',
            'proxiedPort' => 0,
            'portMappings' => ['canManage' => false, 'rows' => [], 'error' => null],
        ]);

        self::assertStringContainsString('id="tab-containers"', $html);
        self::assertStringNotContainsString('action="/apps/app-1/network"', $html);
    }

    // ==================================================================
    // Harness render
    // ==================================================================

    /**
     * @param array<string,mixed> $overrides
     */
    private function renderLimitsTab(array $overrides = []): string
    {
        return $this->render('detail-tab-limits.php', array_replace([
            'app' => ['id' => 'app-1', 'name' => 'myapp'],
            'resourceLimits' => [
                'canManage' => true,
                'services' => ['web'],
                'saved' => [],
                'repo' => [],
                'error' => null,
            ],
            'billingEstimate' => [],
            'isBusy' => false,
            'isLegacyLocal' => false,
            'isImported' => false,
            'canDelete' => true,
            'canMigrate' => true,
            'migrationTargets' => [],
            'migration' => null,
            'migrationDomains' => [],
            'migrationBlockedReason' => '',
            'isRemoteServer' => true,
            'appServerName' => 'agent-b',
            'hasHostPort' => true,
            'canDomain' => true,
        ], $overrides));
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function render(string $partial, array $overrides): string
    {
        $this->installStubs();

        $file = dirname(__DIR__) . '/app/view/app/partials/' . $partial;
        self::assertFileExists($file);

        extract($overrides, EXTR_SKIP);

        set_error_handler(static function (int $no, string $message, string $source, int $line): bool {
            throw new \ErrorException($message, 0, $no, $source, $line);
        });

        ob_start();
        try {
            include $file;
        } catch (\Throwable $error) {
            ob_end_clean();
            throw $error;
        } finally {
            restore_error_handler();
        }

        return (string) ob_get_clean();
    }

    private function installStubs(): void
    {
        if (function_exists('e')) {
            return;
        }

        $file = sys_get_temp_dir() . '/rames-resource-tab-view-stubs-' . getmypid() . '.php';
        file_put_contents($file, self::STUB_SOURCE);
        require $file;
        unlink($file);
    }
}
