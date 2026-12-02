<?php
declare(strict_types=1);

namespace Tests;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Regresi self-update/instalasi non-root (docs/ARCHITECTURE/05-06-monitoring-update-backup.md §5.14).
 *
 * Prefix PSR-4 kosong (`"" => "./"`) membuat `composer install --optimize-autoloader`
 * — yang dijalankan helper self-update sebagai **pemilik repo**, bukan root —
 * memindai SELURUH akar proyek. Data runtime dimiliki root dengan mode 0700
 * (`database/keys`, `runtime/terminal`, `runtime/upload-tmp`, …), sehingga Composer
 * berhenti di `Generating optimized autoload files` dengan
 * `RecursiveDirectoryIterator::__construct(…): Failed to open directory: Permission denied`
 * lalu update di-rollback. `exclude-from-classmap` TIDAK menolong: Composer
 * menyaring per berkas SETELAH traversal direktori.
 *
 * Uji ini mengunci dua hal:
 *  1. tidak ada prefix PSR-4 yang memetakan ke akar proyek (`.`, `./`, `""`);
 *  2. setiap namespace yang dideklarasikan di kode proyek tetap tercakup prefix
 *     PSR-4 — pengaman yang dulu datang "gratis" dari prefix kosong.
 */
class ComposerAutoloadScanTest extends TestCase
{
    /**
     * Direktori yang boleh memuat kelas proyek. `vendor/` & `tests/` di luar
     * cakupan (Composer mengurusnya lewat autoload paket / `autoload-dev`).
     */
    private const SCAN_DIRS = ['app', 'support', 'cli', 'config', 'tools', 'host', 'agent', 'templates'];

    public function testPsr4DoesNotScanProjectRoot(): void
    {
        foreach ($this->psr4() as $prefix => $paths) {
            $this->assertNotSame(
                '',
                (string) $prefix,
                'prefix PSR-4 kosong memindai akar proyek (database/keys & runtime/* tidak terbaca uid helper)'
            );

            foreach ((array) $paths as $path) {
                $normalized = trim(str_replace('\\', '/', (string) $path), '/');
                $this->assertNotContains(
                    $normalized,
                    ['', '.'],
                    sprintf('prefix PSR-4 "%s" memetakan ke akar proyek: %s', $prefix, (string) $path)
                );
            }
        }
    }

    public function testSupportNamespaceIsMappedToProjectDirectory(): void
    {
        $psr4 = $this->psr4();
        $this->assertArrayHasKey('support\\', $psr4, 'namespace support wajib punya prefix eksplisit setelah prefix kosong dihapus');

        $paths = array_map(
            static fn ($path): string => preg_replace('#^(\./)+#', '', trim(str_replace('\\', '/', (string) $path), '/')),
            (array) $psr4['support\\']
        );
        $this->assertContains('support', $paths, 'kelas support\\* milik proyek (override skeleton webman) harus tetap ditemukan');
    }

    public function testDeclaredNamespacesAreCoveredByPsr4(): void
    {
        $prefixes = array_keys($this->psr4());
        $root = dirname(__DIR__);
        $found = 0;
        $uncovered = [];

        foreach (self::SCAN_DIRS as $dir) {
            $base = $root . '/' . $dir;
            if (!is_dir($base)) {
                continue;
            }

            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file->isFile() || strtolower($file->getExtension()) !== 'php' || !$file->isReadable()) {
                    continue;
                }

                $namespace = $this->namespaceOf($file->getPathname());
                if ($namespace === null) {
                    continue;
                }

                $found++;
                if (!$this->isCovered($namespace, $prefixes)) {
                    $uncovered[] = $namespace . ' (' . substr($file->getPathname(), strlen($root) + 1) . ')';
                }
            }
        }

        $this->assertGreaterThan(100, $found, 'pemindaian harus menemukan kelas proyek yang cukup');
        $this->assertSame([], $uncovered, "namespace tanpa prefix PSR-4:\n" . implode("\n", $uncovered));
    }

    /**
     * @return array<string,array<int,string>|string>
     */
    private function psr4(): array
    {
        $raw = (string) file_get_contents(dirname(__DIR__) . '/composer.json');
        $json = json_decode($raw, true);
        $this->assertIsArray($json, 'composer.json harus JSON yang valid');

        $psr4 = $json['autoload']['psr-4'] ?? null;
        $this->assertIsArray($psr4, 'composer.json wajib punya autoload.psr-4');

        return $psr4;
    }

    private function namespaceOf(string $path): ?string
    {
        $source = (string) file_get_contents($path);
        if (preg_match('/^\s*namespace\s+([A-Za-z_][A-Za-z0-9_\\\\]*)\s*;/m', $source, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    /**
     * @param array<int,string> $prefixes
     */
    private function isCovered(string $namespace, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            $prefix = (string) $prefix;
            if ($prefix !== '' && str_starts_with($namespace . '\\', $prefix)) {
                return true;
            }
        }

        return false;
    }
}
