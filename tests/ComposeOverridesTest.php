<?php
declare(strict_types=1);

namespace Tests;

use app\library\Deploy\ComposeOverrides;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit test `ComposeOverrides` — layout berkas override dashboard.
 *
 * Kontrak yang dikunci (plan folder-project §"Kelas baru"):
 *  1. layout **managed** tetap `prefix=''`, `outDir()` = direktori app (perilaku
 *     lama tidak berubah untuk app clone/unggah compose);
 *  2. layout **folder** `prefix='.rames/'`, `outDir()` = `<appDir>/.rames` yang
 *     dibuat saat menulis, `name()` memberi entri berprefiks;
 *  3. `.rames` berupa **symlink** ⇒ `outDir()`/`write()` melempar (tidak menulis
 *     menembus symlink ke direktori lain), `existingOutDir()` = `''`;
 *  4. `existingOutDir()` **tidak pernah** membuat direktori — jalur baca/hapus
 *     tidak meninggalkan `.rames/` baru pada folder yang belum punya;
 *  5. `prune()` hanya membuang `.rames` yang kosong; berkas user di dalamnya
 *     dipertahankan.
 *
 * Semua uji memakai direktori temp; tidak menyentuh `apps/`, `database/`, atau
 * volume nyata.
 */
final class ComposeOverridesTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames-overrides-' . bin2hex(random_bytes(5));
        mkdir($this->tmp, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmp);
    }

    // ==================================================================
    // Layout managed = perilaku lama
    // ==================================================================

    public function testManagedLayoutWritesDirectlyIntoAppDirectory(): void
    {
        $layout = ComposeOverrides::managed($this->tmp . '/app');

        self::assertSame('', $layout->prefix());
        self::assertSame($this->tmp . '/app', $layout->appDir());
        self::assertSame($this->tmp . '/app', $layout->outDir(), 'managed tidak membuat subdirektori');
        self::assertSame('docker-compose.override.limits.yml', $layout->name('docker-compose.override.limits.yml'));
        self::assertSame(
            ['a.yml', 'b.yml'],
            $layout->names(['a.yml', 'b.yml'])
        );
        self::assertDirectoryDoesNotExist($this->tmp . '/app', 'outDir() managed tidak membuat apa pun');
    }

    public function testForAppAndForPendingChooseLayoutByOrigin(): void
    {
        $folderApp = ['name' => 'demo', 'origin' => 'folder', 'compose_dir' => $this->tmp . '/demo'];
        self::assertSame('.rames/', ComposeOverrides::forApp($folderApp, $this->tmp . '/demo')->prefix());
        self::assertSame('.rames/', ComposeOverrides::forPending($folderApp, $this->tmp . '/demo')->prefix());

        $managedApp = ['name' => 'demo', 'source' => 'compose'];
        self::assertSame('', ComposeOverrides::forApp($managedApp, $this->tmp . '/app')->prefix());
        self::assertSame('', ComposeOverrides::forPending($managedApp, $this->tmp . '/app')->prefix());
    }

    // ==================================================================
    // Layout folder `.rames/`
    // ==================================================================

    public function testFolderLayoutCreatesOutDirOnlyWhenWriting(): void
    {
        $dir = $this->tmp . '/project';
        mkdir($dir, 0777, true);

        $layout = ComposeOverrides::forFolder($dir);
        self::assertSame('.rames/', $layout->prefix());
        self::assertSame('.rames/docker-compose.override.env.yml', $layout->name('docker-compose.override.env.yml'));
        self::assertSame('', $layout->existingOutDir(), 'belum ada .rames ⇒ string kosong');
        self::assertDirectoryDoesNotExist($dir . '/.rames', 'existingOutDir() DILARANG membuat direktori');

        $layout->write('docker-compose.override.env.yml', "services: {}\n");

        self::assertDirectoryExists($dir . '/.rames');
        self::assertSame($dir . '/.rames', $layout->existingOutDir());
        self::assertSame(
            "services: {}\n",
            (string) file_get_contents($dir . '/.rames/docker-compose.override.env.yml'),
            'isi ditulis di .rames/, bukan root folder user'
        );
        self::assertFileDoesNotExist($dir . '/docker-compose.override.env.yml', 'root folder user tidak dikotori');
        self::assertSame('0600', substr(sprintf('%o', fileperms($dir . '/.rames/docker-compose.override.env.yml')), -4), 'override folder memuat env app (rahasia)');
    }

    public function testRemoveDeletesGeneratedFileAndPrunesEmptyDirectory(): void
    {
        $dir = $this->tmp . '/project';
        mkdir($dir, 0777, true);
        $layout = ComposeOverrides::forFolder($dir);
        $layout->write('docker-compose.override.ports.yml', "services: {}\n");

        $layout->remove('docker-compose.override.ports.yml');

        self::assertFileDoesNotExist($dir . '/.rames/docker-compose.override.ports.yml');
        self::assertDirectoryDoesNotExist($dir . '/.rames', 'direktori override kosong ikut dibuang');
    }

    public function testRemoveKeepsDirectoryWhenUserStoredOtherFilesThere(): void
    {
        $dir = $this->tmp . '/project';
        mkdir($dir, 0777, true);
        $layout = ComposeOverrides::forFolder($dir);
        $layout->write('docker-compose.override.ports.yml', "services: {}\n");
        file_put_contents($dir . '/.rames/catatan-user.txt', "milik user\n");

        $layout->remove('docker-compose.override.ports.yml');

        self::assertDirectoryExists($dir . '/.rames');
        self::assertFileExists($dir . '/.rames/catatan-user.txt', 'berkas user di .rames/ tidak boleh dihapus');
    }

    public function testPruneIsNoOpForManagedLayout(): void
    {
        $layout = ComposeOverrides::managed($this->tmp . '/app');
        $layout->prune();

        self::assertDirectoryDoesNotExist($this->tmp . '/app');
    }

    // ==================================================================
    // Keamanan: symlink & nama berkas
    // ==================================================================

    public function testSymlinkedRamesDirectoryIsRefused(): void
    {
        $target = $this->tmp . '/di-luar';
        $dir = $this->tmp . '/project';
        mkdir($target, 0777, true);
        mkdir($dir, 0777, true);
        symlink($target, $dir . '/.rames');

        $layout = ComposeOverrides::forFolder($dir);

        try {
            $layout->outDir();
            self::fail('outDir() wajib menolak .rames berupa symlink');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('symlink', $e->getMessage());
        }

        try {
            $layout->write('docker-compose.override.limits.yml', "services: {}\n");
            self::fail('write() wajib menolak .rames berupa symlink');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('symlink', $e->getMessage());
        }

        self::assertSame('', $layout->existingOutDir(), 'existingOutDir() menolak symlink');
        self::assertSame([], array_values(array_diff((array) scandir($target), ['.', '..'])), 'direktori target symlink tidak disentuh');

        $layout->prune();
        self::assertDirectoryExists($dir . '/.rames', 'symlink tidak dihapus oleh prune()');
    }

    public function testUnsafeNamesAreRejected(): void
    {
        $layout = ComposeOverrides::forFolder($this->tmp);

        foreach (['', 'a/b', '..', '.', "a\0b", 'a\\b'] as $bad) {
            try {
                $layout->name($bad);
                self::fail('nama override tidak sah harus ditolak: ' . var_export($bad, true));
            } catch (RuntimeException $e) {
                self::assertStringContainsString('tidak valid', $e->getMessage());
            }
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
