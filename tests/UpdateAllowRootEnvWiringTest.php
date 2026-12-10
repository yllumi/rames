<?php
declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;

/**
 * Regression statis: opt-in `UPDATE_ALLOW_ROOT` untuk self-update.
 *
 * `config/deploy.php` membaca `getenv('UPDATE_ALLOW_ROOT')`, sehingga nilai di
 * `.env` host TIDAK berpengaruh bila `docker-compose.yml` tidak meneruskannya
 * ke service `webman`. Gejala lapangan: pesan preflight menyuruh
 * `set UPDATE_ALLOW_ROOT=true` di environment dashboard, tetapi update tetap
 * menolak repo milik root karena container tidak pernah menerima variabelnya.
 *
 * Murni membaca berkas — tidak menjalankan Docker/Compose dan tidak menyentuh
 * `.env` maupun data runtime.
 */
class UpdateAllowRootEnvWiringTest extends TestCase
{
    private const KEY = 'UPDATE_ALLOW_ROOT';

    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__);
    }

    public function testComposeMeneruskanUpdateAllowRootDenganDefaultFalse(): void
    {
        $compose = $this->read('docker-compose.yml');

        $this->assertMatchesRegularExpression(
            '/^\s+' . self::KEY . ':\s+"\$\{' . self::KEY . ':-false\}"\s*$/m',
            $compose,
            self::KEY . ' wajib dipassthrough sebagai "${' . self::KEY . ':-false}" di blok environment dashboard'
        );

        // Tepat satu deklarasi: tidak boleh ada override kedua (mis. literal
        // "true") yang membatalkan default aman.
        $this->assertSame(
            1,
            preg_match_all('/^\s+' . self::KEY . ':/m', $compose),
            self::KEY . ' wajib muncul tepat sekali di docker-compose.yml'
        );

        // Passthrough harus berada di service `webman` (dashboard), bukan di
        // volume/labels, dan sebelum kunci top-level `volumes:`.
        $services = strpos($compose, "\nvolumes:");
        $this->assertNotFalse($services, 'docker-compose.yml wajib punya blok volumes top-level');
        $webman = strpos($compose, 'services:');
        $key = strpos($compose, self::KEY . ':');
        $this->assertNotFalse($webman, 'docker-compose.yml wajib punya service webman');
        $this->assertNotFalse($key, self::KEY . ' wajib ada di docker-compose.yml');
        $this->assertGreaterThan((int) $webman, (int) $key, self::KEY . ' wajib berada di bagian services');
        $this->assertLessThan((int) $services, (int) $key, self::KEY . ' wajib berada sebelum blok volumes top-level');
    }

    public function testEnvExampleMemuatUpdateAllowRootTepatSekaliDenganDefaultFalse(): void
    {
        $example = $this->read('.env.example');

        $this->assertMatchesRegularExpression(
            '/^' . self::KEY . '=false$/m',
            $example,
            '.env.example wajib mencontohkan ' . self::KEY . '=false (default fail-closed)'
        );
        $this->assertSame(
            1,
            preg_match_all('/^' . self::KEY . '\s*=/m', $example),
            self::KEY . ' wajib muncul tepat sekali (aktif) di .env.example'
        );

        // Komentar wajib: larangan instalasi campuran + recreate (bukan restart).
        $block = $this->commentBlockAbove($example, self::KEY);
        $this->assertMatchesRegularExpression('/campuran/i', $block, 'komentar wajib memperingatkan instalasi campuran');
        $this->assertMatchesRegularExpression('/recreate/i', $block, 'komentar wajib menyuruh RECREATE container');
        $this->assertStringContainsString('docker compose up -d', $block);
        $this->assertMatchesRegularExpression('/bukan\s+#?\s*`?restart/i', $block, 'komentar wajib menegaskan bukan restart');
    }

    public function testSkripHostDanAgentInstallerExecutableDiCheckout(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('bit executable hanya relevan untuk POSIX');
        }

        // Checkout baru mewarisi bit executable dari index git; skrip yang
        // tercatat 100644 membuat `chmod +x` installer mengotori repo (mode-only
        // change) dan memblokir self-update.
        $scripts = glob($this->root . '/host/*.sh') ?: [];
        $this->assertNotSame([], $scripts, 'host/*.sh wajib ada');
        $scripts[] = $this->root . '/agent/install.sh';

        foreach ($scripts as $script) {
            $this->assertTrue(
                is_executable($script),
                'skrip wajib executable di git: ' . substr($script, strlen($this->root) + 1)
            );
        }
    }

    /** Komentar (blok `#`) tepat di atas baris `<KEY>=...`. */
    private function commentBlockAbove(string $text, string $key): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $index = null;
        foreach ($lines as $i => $line) {
            if (preg_match('/^' . preg_quote($key, '/') . '\s*=/', $line) === 1) {
                $index = $i;
                break;
            }
        }
        $this->assertNotNull($index, $key . ' tidak ditemukan di .env.example');

        $collected = [];
        for ($i = (int) $index - 1; $i >= 0; $i--) {
            if (!str_starts_with(ltrim((string) $lines[$i]), '#')) {
                break;
            }
            array_unshift($collected, (string) $lines[$i]);
        }

        return implode("\n", $collected);
    }

    private function read(string $relative): string
    {
        $path = $this->root . '/' . $relative;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
