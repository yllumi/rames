<?php
declare(strict_types=1);

namespace Tests;

use app\library\Agent\AgentRuntimeSettings;
use PHPUnit\Framework\TestCase;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * `secrets/agent-settings.env` — pengaturan runtime agent yang dikelola
 * dashboard. Dibaca ulang tiap preflight sehingga berlaku tanpa recreate.
 *
 * Direktori temp lewat seam `RAMES_AGENT_SETTINGS_BASE_DIR` (tidak menyentuh
 * `secrets/` runtime nyata).
 */
class AgentRuntimeSettingsTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/rames_agent_settings_' . bin2hex(random_bytes(4));
        mkdir($this->base, 0777, true);
        putenv('RAMES_AGENT_SETTINGS_BASE_DIR=' . $this->base);
    }

    protected function tearDown(): void
    {
        putenv('RAMES_AGENT_SETTINGS_BASE_DIR');
        $this->removeTree($this->base);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);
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

    public function testAbsentFileMeansUnset(): void
    {
        self::assertNull(AgentRuntimeSettings::updateAllowRoot());
        self::assertSame([], AgentRuntimeSettings::load());
        self::assertFileDoesNotExist(AgentRuntimeSettings::filePath());
    }

    public function testWriteSetsValueWith0600AndRoundTrips(): void
    {
        AgentRuntimeSettings::writeUpdateAllowRoot(true);

        $path = AgentRuntimeSettings::filePath();
        self::assertFileExists($path);
        self::assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        self::assertTrue(AgentRuntimeSettings::updateAllowRoot());
        self::assertStringContainsString('UPDATE_ALLOW_ROOT=true', (string) file_get_contents($path));

        AgentRuntimeSettings::writeUpdateAllowRoot(false);
        self::assertFalse(AgentRuntimeSettings::updateAllowRoot());
    }

    public function testUnknownKeysAndCommentsAreIgnored(): void
    {
        $dir = dirname(AgentRuntimeSettings::filePath());
        mkdir($dir, 0775, true);
        file_put_contents(AgentRuntimeSettings::filePath(), "# komentar\nFOO=bar\nUPDATE_ALLOW_ROOT=yes\n");

        self::assertTrue(AgentRuntimeSettings::updateAllowRoot());
        self::assertSame(['UPDATE_ALLOW_ROOT' => 'yes'], AgentRuntimeSettings::load());

        // Menulis nilai baru tidak boleh menyalin kunci yang tidak dikenal.
        AgentRuntimeSettings::writeUpdateAllowRoot(false);
        self::assertSame('false', AgentRuntimeSettings::load()['UPDATE_ALLOW_ROOT']);
        self::assertStringNotContainsString('FOO=', (string) file_get_contents(AgentRuntimeSettings::filePath()));
    }
}
