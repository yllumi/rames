<?php
declare(strict_types=1);

namespace Tests;

use app\library\Deploy\ComposeOverrides;
use app\library\Deploy\ComposeSource;
use app\library\Deploy\PortOverrides;
use app\library\Deploy\ResourceLimits;
use app\library\Storage\AppStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\StoreDbFiles;

/**
 * Regresi app **folder project** pada pembaca/penulis compose bersama.
 *
 * App folder ikut memuat `docker-compose.override.yml` **milik user** di root
 * folder sebagai base (read-only) dan override generated Rames hidup di
 * `<folder>/.rames/`. Kontrak yang dikunci:
 *  1. `ComposeSource::orderFiles()`/`filterMissingGenerated()`/`mainFileFrom()`
 *     mengenali entri berprefiks `.rames/` lewat **basename** tetapi tidak
 *     membuang/menimpa entri user;
 *  2. `PortOverrides::persist()` dan `ResourceLimits::persist()` menulis **hanya**
 *     di `.rames/`, tidak menghapus entri `docker-compose.override.yml` milik
 *     user dari `compose_files`, dan tidak menambah berkas di root folder;
 *  3. `ComposeSource::assertDeployable()` tetap menolak `build:` untuk app
 *     non-folder (perilaku lama) dan mengizinkannya untuk app folder.
 *
 * Semua direktori & basis data temp; tidak menjalankan docker.
 */
final class FolderAppOverridesTest extends TestCase
{
    private string $tmp;
    private string $dir;
    private string $db;

    private const BASE_COMPOSE = <<<'YAML'
        services:
          web:
            image: nginx:alpine
            ports:
              - "8000:80"
        YAML;

    private const USER_OVERRIDE = <<<'YAML'
        services:
          web:
            environment:
              APP_ENV: production
        YAML;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames-folder-overrides-' . bin2hex(random_bytes(5));
        $this->dir = $this->tmp . '/project';
        mkdir($this->dir, 0777, true);
        file_put_contents($this->dir . '/docker-compose.yml', self::BASE_COMPOSE . "\n");
        file_put_contents($this->dir . '/docker-compose.override.yml', self::USER_OVERRIDE . "\n");
        $this->db = $this->tmp . '/apps.sqlite';
    }

    protected function tearDown(): void
    {
        StoreDbFiles::remove($this->db);
        $this->removeTree($this->tmp);
    }

    // ==================================================================
    // Pembaca compose bersama
    // ==================================================================

    public function testOrderFilesKeepsUserOverrideAndOrdersGeneratedEntries(): void
    {
        $files = [
            '.rames/docker-compose.override.env.yml',
            'docker-compose.override.yml',
            'docker-compose.yml',
            '.rames/docker-compose.override.ports.yml',
        ];

        self::assertSame(
            [
                'docker-compose.yml',
                'docker-compose.override.yml',
                '.rames/docker-compose.override.ports.yml',
                '.rames/docker-compose.override.env.yml',
            ],
            ComposeSource::orderFiles($files),
            'base → override user → override port Rames → override env (paling akhir)'
        );
        self::assertSame('docker-compose.yml', ComposeSource::mainFileFrom($files));
    }

    public function testFilterMissingGeneratedKeepsUserOverrideButDropsMissingRamesFiles(): void
    {
        $files = [
            'docker-compose.yml',
            'docker-compose.override.yml',                       // milik user, ada di disk
            '.rames/docker-compose.override.limits.yml',         // generated, TIDAK ada di disk
            '.rames/docker-compose.override.ports.yml',          // generated, ada di disk
        ];
        mkdir($this->dir . '/.rames', 0700, true);
        file_put_contents($this->dir . '/.rames/docker-compose.override.ports.yml', "services: {}\n");

        self::assertSame(
            ['docker-compose.yml', 'docker-compose.override.yml', '.rames/docker-compose.override.ports.yml'],
            ComposeSource::filterMissingGenerated($this->dir, $files)
        );
    }

    // ==================================================================
    // Penulis override: hanya `.rames/`
    // ==================================================================

    public function testPortPersistWritesOnlyInsideRamesDirectory(): void
    {
        $app = $this->folderApp();
        $store = new AppStore($this->db);
        $stored = $store->create($app);

        $result = PortOverrides::persist($store, $stored, $this->dir, ['web' => ['8000' => '8080']], []);

        $files = (array) $result['app']['compose_files'];
        self::assertContains('docker-compose.override.yml', $files, 'override milik user TIDAK boleh dibuang');
        self::assertContains('.rames/docker-compose.override.yml', $files);
        self::assertContains('.rames/docker-compose.override.ports.yml', $files);
        self::assertSame('docker-compose.yml', ComposeSource::mainFileFrom($files));

        self::assertSame(
            ['docker-compose.override.yml', 'docker-compose.yml'],
            $this->rootEntries(),
            'root folder user tidak mendapat berkas baru'
        );
        self::assertSame(
            self::USER_OVERRIDE . "\n",
            (string) file_get_contents($this->dir . '/docker-compose.override.yml'),
            'override user tidak ditimpa'
        );
        self::assertFileExists($this->dir . '/.rames/docker-compose.override.ports.yml');
        self::assertStringContainsString('8080', (string) file_get_contents($this->dir . '/.rames/docker-compose.override.ports.yml'));
    }

    public function testResourceLimitsPersistWritesOnlyInsideRamesDirectory(): void
    {
        $store = new AppStore($this->db);
        $stored = $store->create($this->folderApp());

        $result = ResourceLimits::persist($store, $stored, $this->dir, [
            'web' => ['cpus' => '1.5', 'memory_mb' => '256'],
        ]);

        $files = (array) $result['app']['compose_files'];
        self::assertContains('docker-compose.override.yml', $files, 'override milik user TIDAK boleh dibuang');
        self::assertContains('.rames/docker-compose.override.limits.yml', $files);
        self::assertNotContains('docker-compose.override.limits.yml', $files, 'berkas limits Rames tidak boleh ditulis di root user');
        self::assertSame(['web'], array_keys((array) $result['app']['limits']));

        self::assertSame(['docker-compose.override.yml', 'docker-compose.yml'], $this->rootEntries());
        self::assertFileExists($this->dir . '/.rames/docker-compose.override.limits.yml');
    }

    public function testManagedAppStillWritesOverridesAtAppRoot(): void
    {
        // Regresi: app non-folder tidak berubah — override tetap di direktori app.
        $store = new AppStore($this->db);
        $stored = $store->create([
            'name' => 'managed-app',
            'source' => ComposeSource::SOURCE_COMPOSE,
            'compose_files' => ['docker-compose.yml'],
            'primary_service' => 'web',
        ]);

        $result = ResourceLimits::persist($store, $stored, $this->dir, [
            'web' => ['cpus' => '0.5', 'memory_mb' => '128'],
        ]);

        self::assertContains('docker-compose.override.limits.yml', (array) $result['app']['compose_files']);
        self::assertFileExists($this->dir . '/docker-compose.override.limits.yml');
        self::assertDirectoryDoesNotExist($this->dir . '/.rames', 'app managed tidak pernah memakai .rames/');
    }

    // ==================================================================
    // Validasi compose `build:`
    // ==================================================================

    public function testBuildIsAllowedOnlyWhenFlagged(): void
    {
        $content = "services:\n  web:\n    build: .\n";
        // Tanpa izin build: perilaku lama tetap fail-fast.
        try {
            ComposeSource::assertDeployable($content);
            self::fail('build: wajib ditolak untuk app non-folder');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('build:', $e->getMessage());
        }

        // App folder: `build:` didukung (parameter opsional, default perilaku lama).
        ComposeSource::assertDeployable($content, true);
    }

    // ==================================================================
    // Helper
    // ==================================================================

    /** @return array<string,mixed> */
    private function folderApp(): array
    {
        return [
            'name' => 'folder-app',
            'source' => ComposeSource::SOURCE_COMPOSE,
            'origin' => 'folder',
            'local_path' => $this->dir,
            'compose_dir' => $this->dir,
            'compose_files' => ['docker-compose.yml', 'docker-compose.override.yml'],
            'primary_service' => 'web',
        ];
    }

    /** @return array<int,string> */
    private function rootEntries(): array
    {
        $entries = array_values(array_diff((array) scandir($this->dir), ['.', '..', '.rames']));
        sort($entries);

        return $entries;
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
