<?php
declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;

/**
 * Regression statis untuk env repo restic MIGRASI app antar-server (Fase 4).
 *
 * Repo migrasi adalah repo restic KETIGA (terpisah dari RESTIC_REPOSITORY =
 * volume app per-server dan RESTIC_STATE_REPOSITORY = state dashboard), jadi
 * kuncinya wajib lolos dari `.env` host ke container dashboard maupun
 * didokumentasikan untuk agent sumber/target.
 *
 * Murni membaca berkas — tidak menjalankan Docker/Compose.
 */
class MigrationEnvWiringTest extends TestCase
{
    /** @var array<int,string> */
    private const KEYS = [
        'RESTIC_MIGRATION_REPOSITORY',
        'RESTIC_MIGRATION_PASSWORD_FILE',
        'MIGRATION_TIMEOUT',
        'MIGRATION_IMAGE',
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__);
    }

    public function testComposeMeneruskanKeempatKeyDariEnvHost(): void
    {
        $compose = $this->read('docker-compose.yml');

        foreach (self::KEYS as $key) {
            $pattern = '/^\s+' . preg_quote($key, '/') . ':\s+"\$\{' . preg_quote($key, '/') . ':-[^}]*\}"\s*$/m';
            $this->assertMatchesRegularExpression(
                $pattern,
                $compose,
                $key . ' wajib dipassthrough sebagai "${' . $key . ':-}" di blok environment dashboard'
            );
        }

        // Default aman: timeout 3600; sisanya kosong (default library).
        $this->assertMatchesRegularExpression('/^\s+MIGRATION_TIMEOUT:\s+"\$\{MIGRATION_TIMEOUT:-3600\}"$/m', $compose);
        $this->assertMatchesRegularExpression('/^\s+RESTIC_MIGRATION_REPOSITORY:\s+"\$\{RESTIC_MIGRATION_REPOSITORY:-\}"$/m', $compose);
        $this->assertMatchesRegularExpression('/^\s+RESTIC_MIGRATION_PASSWORD_FILE:\s+"\$\{RESTIC_MIGRATION_PASSWORD_FILE:-\}"$/m', $compose);
        $this->assertMatchesRegularExpression('/^\s+MIGRATION_IMAGE:\s+"\$\{MIGRATION_IMAGE:-\}"$/m', $compose);

        // Repo migrasi bukan alias repo volume app / state dashboard.
        $this->assertDoesNotMatchRegularExpression(
            '/^\s+RESTIC_MIGRATION_REPOSITORY:\s+"\$\{(RESTIC_REPOSITORY|RESTIC_STATE_REPOSITORY)\b/m',
            $compose,
            'repo migrasi wajib TERPISAH dari repo volume app & state dashboard'
        );
    }

    public function testEnvExampleMendokumentasikanKeempatKeyDenganDefaultAman(): void
    {
        $example = $this->read('.env.example');

        $this->assertMatchesRegularExpression('/^RESTIC_MIGRATION_REPOSITORY=$/m', $example);
        $this->assertMatchesRegularExpression('/^RESTIC_MIGRATION_PASSWORD_FILE=$/m', $example);
        $this->assertMatchesRegularExpression('/^MIGRATION_TIMEOUT=3600$/m', $example);
        $this->assertMatchesRegularExpression('/^MIGRATION_IMAGE=$/m', $example);

        foreach (self::KEYS as $key) {
            $this->assertSame(
                1,
                preg_match_all('/^' . preg_quote($key, '/') . '\s*=/m', $example),
                $key . ' wajib muncul tepat sekali di .env.example'
            );
        }

        // Passphrase tidak boleh dicontohkan bernilai; hanya path berkas.
        $this->assertStringNotContainsString('RESTIC_MIGRATION_PASSWORD=', $example);

        // Keterjangkauan lintas server + larangan payload/log wajib tertulis.
        $this->assertMatchesRegularExpression('/passphrase[^\n]*SAMA \/ dapat diakses/im', $example);
        $this->assertMatchesRegularExpression('/server yang ikut migrasi \(dashboard \+ agent sumber & target\)/i', $example);
        $this->assertMatchesRegularExpression('/DILARANG[^\n]*payload job\/log/im', $example);
    }

    public function testAgentReadmeMenjelaskanEnvMigrasiDiWilayahOperator(): void
    {
        $readme = $this->read('agent/README.md');

        $this->assertStringContainsString('rames-installer:preserved', $readme);
        $section = $this->sectionContaining($readme, 'RESTIC_MIGRATION_REPOSITORY');
        $this->assertStringContainsString('RESTIC_MIGRATION_PASSWORD_FILE', $section);
        $this->assertStringContainsString('MIGRATION_TIMEOUT', $section);
        $this->assertStringContainsString('MIGRATION_IMAGE', $section);
        $this->assertStringContainsString('wilayah operator', $section);
        $this->assertStringContainsString('recreate', $section);
    }

    /**
     * Potongan README di sekitar kemunculan pertama $needle (1 blok bullet).
     */
    private function sectionContaining(string $haystack, string $needle): string
    {
        $pos = strpos($haystack, $needle);
        $this->assertNotFalse($pos, 'README agent wajib menyebut ' . $needle);

        $start = (int) strrpos(substr($haystack, 0, (int) $pos), "\n- ");
        $start = $start === false ? max(0, (int) $pos - 400) : $start;

        return substr($haystack, $start, 1600);
    }

    private function read(string $relative): string
    {
        $path = $this->root . '/' . $relative;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
