<?php
declare(strict_types=1);

namespace Tests;

use app\library\Deploy\ComposeOverrides;
use app\library\Deploy\LocalProjectFolder;
use app\library\Storage\AppStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit test `LocalProjectFolder` — gerbang keamanan mode "Folder project".
 *
 * Kontrak yang dikunci (plan folder-project §"Keamanan wajib"):
 *  1. allowlist kosong ⇒ `enabled()=false` (fitur nonaktif; tab tidak dirender);
 *  2. `browse()` **hanya** mengembalikan nama direktori, melewati nama berawalan
 *     titik, berkas biasa, dan symlink yang `realpath()`-nya keluar allowlist;
 *  3. containment: path relatif, `..`, `\0`, path di luar root, symlink keluar
 *     root, dan path bukan direktori ditolak dengan pesan generik/tanpa bocoran;
 *  4. `inspect()` read-only: folder wajib bisa ditulis & punya compose di
 *     **root**-nya; `build:` didukung (`has_build`); `.rames` symlink/bukan
 *     direktori ditolak sebelum record app dibuat;
 *  5. `assertNotRegistered()` menolak folder yang sudah dipakai app folder lain
 *     (realpath), kecuali `$excludeId`; app managed tidak memblokir.
 *
 * Semua uji memakai direktori & basis data temp — tidak menyentuh `apps/`,
 * `database/`, atau folder project nyata.
 */
final class LocalProjectFolderTest extends TestCase
{
    private string $tmp;
    private string $root;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames-localproj-' . bin2hex(random_bytes(5));
        $this->root = $this->tmp . '/projects';
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmp);
    }

    // ==================================================================
    // Allowlist
    // ==================================================================

    public function testEmptyAllowlistDisablesTheFeature(): void
    {
        $folder = new LocalProjectFolder([], 10);

        self::assertFalse($folder->enabled());
        self::assertSame([], $folder->roots());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tidak aktif');
        $folder->browse('');
    }

    public function testRootsAreNormalizedAndMustExist(): void
    {
        $missing = $this->tmp . '/tidak-ada';
        $folder = new LocalProjectFolder(['', '/', 'relatif', $this->root . '/', $this->root, $missing], 10);

        self::assertSame([$this->root], $folder->roots(), 'hanya root absolut yang ada, unik, tanpa trailing slash');
        self::assertTrue($folder->enabled());
    }

    // ==================================================================
    // Browse
    // ==================================================================

    public function testBrowseEmptyPathListsRoots(): void
    {
        $folder = new LocalProjectFolder([$this->root], 10);
        $result = $folder->browse('');

        self::assertSame('', $result['path']);
        self::assertNull($result['parent']);
        self::assertSame([$this->root], $result['roots']);
        self::assertSame([['name' => 'projects', 'path' => $this->root, 'has_compose' => false]], $result['entries']);
        self::assertFalse($result['truncated']);
    }

    public function testBrowseListsOnlyVisibleDirectoriesInsideTheRoot(): void
    {
        $this->makeProject($this->root . '/alpha', true);
        mkdir($this->root . '/beta', 0777, true);
        mkdir($this->root . '/.git', 0777, true);
        file_put_contents($this->root . '/catatan.txt', "bukan direktori\n");
        mkdir($this->tmp . '/di-luar/proyek-luar', 0777, true);
        symlink($this->tmp . '/di-luar', $this->root . '/escape');

        $result = (new LocalProjectFolder([$this->root], 10))->browse($this->root);

        $names = array_column($result['entries'], 'name');
        self::assertSame(['alpha', 'beta'], $names, 'tersembunyi/berkas/symlink keluar allowlist tidak ditampilkan');
        self::assertSame($this->root, $result['path']);
        self::assertNull($result['parent'], 'di root allowlist tidak ada parent');

        $alpha = $result['entries'][0];
        self::assertTrue($alpha['has_compose']);
        self::assertSame($this->root . '/alpha', $alpha['path']);
        self::assertFalse($result['entries'][1]['has_compose']);
    }

    public function testBrowseReportsTruncation(): void
    {
        foreach (['a', 'b', 'c', 'd'] as $name) {
            mkdir($this->root . '/' . $name, 0777, true);
        }

        $result = (new LocalProjectFolder([$this->root], 2))->browse($this->root);

        self::assertTrue($result['truncated']);
        self::assertSame(['a', 'b'], array_column($result['entries'], 'name'));
    }

    // ==================================================================
    // Containment
    // ==================================================================

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function unsafePathProvider(): array
    {
        return [
            'relatif' => ['projects/alpha', 'tidak dapat diakses'],
            'traversal' => ['/tmp/../etc', 'tidak dapat diakses'],
            'null byte' => ["/tmp/x\0y", 'tidak dapat diakses'],
            'tidak ada' => ['/tidak-ada-untuk-uji-rames', 'tidak dapat diakses'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsafePathProvider')]
    public function testUnsafePathsAreRejected(string $path, string $message): void
    {
        $folder = new LocalProjectFolder([$this->root], 10);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        $folder->browse($path);
    }

    public function testPathOutsideAllowlistIsRejectedWithoutLeaking(): void
    {
        $folder = new LocalProjectFolder([$this->root], 10);

        try {
            $folder->browse('/etc');
            self::fail('path di luar allowlist harus ditolak');
        } catch (RuntimeException $e) {
            self::assertSame(
                'Folder tidak dapat diakses: di luar direktori proyek yang diizinkan.',
                $e->getMessage(),
                'pesan generik — tidak membocorkan isi filesystem'
            );
        }
    }

    public function testSymlinkEscapeIsRejected(): void
    {
        mkdir($this->tmp . '/di-luar/proyek', 0777, true);
        symlink($this->tmp . '/di-luar', $this->root . '/escape');

        $folder = new LocalProjectFolder([$this->root], 10);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('di luar direktori proyek yang diizinkan');
        $folder->browse($this->root . '/escape/proyek');
    }

    public function testFileIsNotABrowsableFolder(): void
    {
        file_put_contents($this->root . '/berkas.txt', "x\n");
        $folder = new LocalProjectFolder([$this->root], 10);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tidak dapat diakses');
        $folder->browse($this->root . '/berkas.txt');
    }

    // ==================================================================
    // Inspect
    // ==================================================================

    public function testInspectReadsComposeAtTheFolderRootWithoutWriting(): void
    {
        $dir = $this->root . '/demo-app';
        mkdir($dir, 0777, true);
        mkdir($dir . '/.git', 0777, true);
        file_put_contents($dir . '/docker-compose.yml', implode("\n", [
            'services:',
            '  web:',
            '    build: .',
            '    ports:',
            '      - "8080:80"',
            '',
        ]));
        file_put_contents($dir . '/docker-compose.override.yml', "services:\n  web:\n    environment:\n      A: b\n");
        $before = $this->snapshot($dir);

        $result = (new LocalProjectFolder([$this->root], 10))->inspect($dir);

        self::assertSame($dir, $result['path']);
        self::assertSame('docker-compose.yml', $result['compose_file']);
        self::assertSame(
            ['docker-compose.yml', 'docker-compose.override.yml'],
            $result['compose_files'],
            'override milik user ikut didaftarkan (read-only)'
        );
        self::assertSame(['web'], array_keys($result['services']));
        self::assertTrue($result['has_build']);
        self::assertTrue($result['is_git']);
        self::assertSame('demo-app', $result['suggested_name']);
        self::assertSame($before, $this->snapshot($dir), 'inspect() read-only — folder tidak berubah');
    }

    public function testInspectRequiresComposeAtTheRoot(): void
    {
        $dir = $this->root . '/tanpa-compose';
        mkdir($dir . '/app', 0777, true);
        file_put_contents($dir . '/app/docker-compose.yml', "services:\n  web:\n    image: nginx:alpine\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tidak berisi file compose di root-nya');
        (new LocalProjectFolder([$this->root], 10))->inspect($dir);
    }

    public function testInspectRejectsSymlinkedRamesDirectory(): void
    {
        $dir = $this->makeProject($this->root . '/symlink-rames', true);
        mkdir($this->tmp . '/target-rames', 0777, true);
        symlink($this->tmp . '/target-rames', $dir . '/' . ComposeOverrides::DIR);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('berupa symlink');
        (new LocalProjectFolder([$this->root], 10))->inspect($dir);
    }

    public function testInspectRejectsRamesPathThatIsNotADirectory(): void
    {
        $dir = $this->makeProject($this->root . '/rames-berkas', true);
        file_put_contents($dir . '/' . ComposeOverrides::DIR, "bukan direktori\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('bukan direktori');
        (new LocalProjectFolder([$this->root], 10))->inspect($dir);
    }

    public function testInspectRequiresWritableFolder(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            self::markTestSkipped('berjalan sebagai root — is_writable() selalu true');
        }

        $dir = $this->makeProject($this->root . '/readonly', false);
        chmod($dir, 0555);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('tidak dapat ditulis dashboard');
            (new LocalProjectFolder([$this->root], 10))->inspect($dir);
        } finally {
            chmod($dir, 0777);
        }
    }

    // ==================================================================
    // Duplikat
    // ==================================================================

    public function testAssertNotRegisteredRejectsFolderAlreadyUsedByAnotherApp(): void
    {
        $dir = $this->makeProject($this->root . '/dipakai', false);
        $db = $this->tmp . '/apps.sqlite';
        $store = new AppStore($db);
        $store->create([
            'name' => 'dipakai',
            'origin' => 'folder',
            'source' => 'compose',
            'compose_dir' => $dir,
            'local_path' => $dir,
        ]);
        $folder = new LocalProjectFolder([$this->root], 10);

        try {
            $folder->assertNotRegistered($dir, $store);
            self::fail('folder yang sudah terdaftar harus ditolak');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('sudah terdaftar sebagai app', $e->getMessage());
        }
    }

    public function testAssertNotRegisteredAllowsTheSameAppWhenExcluded(): void
    {
        $dir = $this->makeProject($this->root . '/dipakai', false);
        $store = new AppStore($this->tmp . '/apps.sqlite');
        $app = $store->create([
            'name' => 'dipakai',
            'origin' => 'folder',
            'source' => 'compose',
            'compose_dir' => $dir,
            'local_path' => $dir,
        ]);

        $folder = new LocalProjectFolder([$this->root], 10);
        $folder->assertNotRegistered($dir, $store, (string) $app['id']);

        self::assertSame(1, count($store->all()));
    }

    public function testAssertNotRegisteredIgnoresManagedApps(): void
    {
        $dir = $this->makeProject($this->root . '/dipakai', false);
        $store = new AppStore($this->tmp . '/apps.sqlite');
        $store->create([
            'name' => 'managed-saja',
            'source' => 'compose',
            'compose_dir' => $dir,
        ]);

        $folder = new LocalProjectFolder([$this->root], 10);
        $folder->assertNotRegistered($dir, $store);

        self::assertSame(1, count($store->all()));
    }

    // ==================================================================
    // Helper
    // ==================================================================

    private function makeProject(string $dir, bool $withCompose): string
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        if ($withCompose) {
            file_put_contents($dir . '/docker-compose.yml', "services:\n  web:\n    image: nginx:alpine\n");
        }

        return $dir;
    }

    /**
     * Snapshot isi direktori (nama berkas + isi) untuk membuktikan read-only.
     *
     * @return array<string,string>
     */
    private function snapshot(string $dir): array
    {
        $result = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            $result[$entry] = is_file($path) ? (string) file_get_contents($path) : '<dir>';
        }
        ksort($result);

        return $result;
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
