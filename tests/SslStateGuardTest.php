<?php
declare(strict_types=1);

namespace Tests;

use app\library\SSL\SslIssuer;
use app\library\SSL\SslStateGuard;
use app\library\Storage\AppStore;
use app\library\Storage\SqliteDatabase;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Tests\Support\StoreDbFiles;
use Webman\Config;

// Helper webman (`config()`, `app_subdomain_of()`) tidak dimuat di luar runtime
// webman: definisikan konstanta + fungsi (pola SubdomainTest/DomainRepairServiceTest).
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}
if (!function_exists('app_subdomain_of')) {
    require_once dirname(__DIR__) . '/app/functions.php';
}

/**
 * Guard SSL host-local ({@see SslStateGuard}).
 *
 * Kontrak yang dikunci:
 *  1. slot `active` tetapi sertifikatnya TIDAK ada di host ini ⇒ slot
 *     dinonaktifkan + `needs_ssl`/`custom_needs_ssl` dimatikan + peringatan
 *     (penyebab insiden: vhost 443 basi membuat `nginx -t` global gagal);
 *  2. sertifikat ADA ⇒ status tidak disentuh (penerbitan sah tidak dibatalkan);
 *  3. slot custom domain utama & setiap alias ikut diperiksa;
 *  4. idempoten — run kedua tanpa perubahan tidak menulis store;
 *  5. app tanpa SSL aktif ⇒ no-op (dokumen tidak berubah sama sekali).
 *
 * Sertifikat & basis data berada di direktori TEMP (`deploy.letsencrypt_path`
 * lewat config temp); tidak ada `/etc/letsencrypt`, `database/`, atau Nginx
 * nyata yang disentuh.
 */
class SslStateGuardTest extends TestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718';

    private string $tmp;
    private string $db;
    private string $le;
    private AppStore $apps;

    /** @var array<string,mixed> */
    private array $configState = [];

    protected function setUp(): void
    {
        SqliteDatabase::reset();

        $this->tmp = sys_get_temp_dir() . '/rames-ssl-guard-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        $this->db = $this->tmp . '/rames.sqlite';
        $this->le = $this->tmp . '/letsencrypt';
        mkdir($this->tmp . '/config', 0777, true);

        $this->configState = $this->snapshotConfigState();
        $this->useConfig();

        $this->apps = new AppStore($this->db);
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        StoreDbFiles::remove($this->db);
        Config::clear();
        $this->restoreConfigState($this->configState);
        $this->removeTree($this->tmp);
    }

    public function testSlotActiveTanpaSertifikatDinonaktifkanDenganPeringatan(): void
    {
        $this->app([
            'subdomain' => 'demo',
            'ssl_status' => 'active',
            'ssl_stage' => 'done',
            'ssl_message' => 'Sertifikat terpasang.',
            'ssl_error' => '',
            'ssl_expires_at' => '2027-01-01T00:00:00+00:00',
            'needs_ssl' => true,
        ]);

        $warnings = (new SslStateGuard())->pruneMissing($this->apps, self::APP_ID);

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('demo.example.org', $warnings[0]);
        $this->assertStringContainsString('dinonaktifkan', $warnings[0]);
        $this->assertStringContainsString('halaman Domain', $warnings[0]);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame('disabled', $stored['ssl_status']);
        $this->assertNull($stored['ssl_stage']);
        $this->assertNull($stored['ssl_message']);
        $this->assertNull($stored['ssl_error']);
        $this->assertNull($stored['ssl_expires_at']);
        $this->assertFalse($stored['needs_ssl']);
        $this->assertSame('demo', $stored['subdomain'], 'domain tidak diubah');
    }

    public function testSertifikatAdaBerartiStatusTidakDisentuh(): void
    {
        $this->certificate('demo.example.org');
        $this->app([
            'subdomain' => 'demo',
            'ssl_status' => 'active',
            'ssl_expires_at' => '2027-01-01T00:00:00+00:00',
            'needs_ssl' => true,
        ]);
        $before = $this->apps->find(self::APP_ID);

        $warnings = (new SslStateGuard())->pruneMissing($this->apps, self::APP_ID);

        $this->assertSame([], $warnings);
        $this->assertSame($before, $this->apps->find(self::APP_ID), 'tanpa perubahan ⇒ store tidak ditulis');
    }

    public function testCustomDomainDanAliasIkutDinonaktifkan(): void
    {
        $this->certificate('primary.example.com');
        $this->app([
            'subdomain' => 'demo',
            'ssl_status' => 'disabled',
            'custom_domain' => 'primary.example.com',
            'custom_ssl_status' => 'active',
            'custom_ssl_expires_at' => '2027-01-01T00:00:00+00:00',
            'custom_needs_ssl' => true,
            'custom_domains' => [
                [
                    'domain' => 'alias-one.example.com',
                    'ssl_status' => 'active',
                    'ssl_stage' => 'issued',
                    'ssl_expires_at' => '2027-01-01T00:00:00+00:00',
                ],
                [
                    'domain' => 'alias-two.example.com',
                    'ssl_status' => 'active',
                ],
            ],
        ]);

        $warnings = (new SslStateGuard())->pruneMissing($this->apps, self::APP_ID);

        $this->assertCount(2, $warnings, 'sertifikat primary ada ⇒ hanya dua alias yang direset');
        $joined = implode(' | ', $warnings);
        $this->assertStringContainsString('alias-one.example.com', $joined);
        $this->assertStringContainsString('alias-two.example.com', $joined);
        $this->assertStringNotContainsString('primary.example.com', $joined);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame('active', $stored['custom_ssl_status'], 'domain utama bersertifikat tetap aktif');
        $this->assertSame('primary.example.com', $stored['custom_domain'], 'domain tidak diubah');
        $this->assertTrue($stored['custom_needs_ssl']);

        $aliases = $stored['custom_domains'] ?? [];
        $this->assertCount(2, $aliases);
        foreach ($aliases as $alias) {
            $this->assertSame('disabled', $alias['ssl_status']);
            $this->assertNull($alias['ssl_stage'] ?? null);
            $this->assertNull($alias['ssl_expires_at'] ?? null);
            $this->assertStringContainsString('example.com', (string) $alias['domain'], 'domain alias tidak diubah');
        }
    }

    public function testCustomDomainTanpaSertifikatMematikanFlagMintaSsl(): void
    {
        $this->app([
            'subdomain' => 'demo',
            'ssl_status' => 'disabled',
            'custom_domain' => 'primary.example.com',
            'custom_ssl_status' => 'active',
            'custom_needs_ssl' => true,
        ]);

        $warnings = (new SslStateGuard())->pruneMissing($this->apps, self::APP_ID);

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('primary.example.com', $warnings[0]);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame('disabled', $stored['custom_ssl_status']);
        $this->assertFalse($stored['custom_needs_ssl']);
        $this->assertSame('primary.example.com', $stored['custom_domain']);
    }

    public function testIdempotenRunKeduaTidakMengubahStore(): void
    {
        $this->app([
            'subdomain' => 'demo',
            'ssl_status' => 'active',
            'needs_ssl' => true,
        ]);

        $guard = new SslStateGuard();
        $first = $guard->pruneMissing($this->apps, self::APP_ID);
        $this->assertCount(1, $first);

        $afterFirst = $this->apps->find(self::APP_ID);
        $second = $guard->pruneMissing($this->apps, self::APP_ID);

        $this->assertSame([], $second, 'tidak ada slot aktif tersisa ⇒ tanpa peringatan');
        $this->assertSame($afterFirst, $this->apps->find(self::APP_ID), 'store tidak ditulis ulang');
    }

    public function testAppTanpaSslTidakBerubah(): void
    {
        $this->app([
            'subdomain' => 'demo',
            'ssl_status' => 'disabled',
            'custom_domain' => 'primary.example.com',
            'custom_ssl_status' => 'disabled',
        ]);
        $before = $this->apps->find(self::APP_ID);

        $warnings = (new SslStateGuard())->pruneMissing($this->apps, self::APP_ID);

        $this->assertSame([], $warnings);
        $this->assertSame($before, $this->apps->find(self::APP_ID));
    }

    public function testIssuerDapatDigantiSeam(): void
    {
        $this->app([
            'subdomain' => 'demo',
            'ssl_status' => 'active',
            'needs_ssl' => true,
        ]);

        $issuer = new SslStateGuardFakeIssuer(true);
        $warnings = (new SslStateGuard($issuer))->pruneMissing($this->apps, self::APP_ID);

        $this->assertSame([], $warnings);
        $this->assertSame(['demo.example.org'], $issuer->checked);
        $this->assertSame('active', $this->apps->find(self::APP_ID)['ssl_status'] ?? null);
    }

    public function testAppServerAgentBukanHostIniTidakDisentuh(): void
    {
        $this->app([
            'server_id' => 'srv-agent',
            'subdomain' => 'demo',
            'ssl_status' => 'active',
            'custom_domain' => 'primary.example.com',
            'custom_ssl_status' => 'active',
            'custom_domains' => [[
                'domain' => 'alias.example.com',
                'ssl_status' => 'active',
                'ssl_stage' => 'issued',
                'ssl_expires_at' => '2027-01-01T00:00:00+00:00',
            ]],
        ]);
        $before = $this->apps->find(self::APP_ID);

        $warnings = (new SslStateGuard())->pruneMissing($this->apps, self::APP_ID);

        $this->assertSame([], $warnings);
        $this->assertSame($before, $this->apps->find(self::APP_ID), 'worker control plane tidak boleh mereset SSL app server agent');
    }

    // ------------------------------------------------------------------ helper

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function app(array $overrides = []): array
    {
        return $this->apps->create(array_merge([
            'id' => self::APP_ID,
            'name' => 'demo',
            'server_id' => 'local',
            'source' => 'compose',
            'status' => 'running',
        ], $overrides));
    }

    /** Buat berkas sertifikat palsu (isi tidak dibaca guard — cukup keberadaannya). */
    private function certificate(string $domain): void
    {
        $dir = $this->le . '/live/' . $domain;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir . '/fullchain.pem', "-----BEGIN CERTIFICATE-----\nuji\n-----END CERTIFICATE-----\n");
        file_put_contents($dir . '/privkey.pem', "-----BEGIN PRIVATE KEY-----\nuji\n-----END PRIVATE KEY-----\n");
    }

    private function useConfig(): void
    {
        Config::clear();
        // `Config::load()` hanya memuat berkas di direktori yang juga punya app.php.
        file_put_contents($this->tmp . '/config/app.php', "<?php return [];\n");
        file_put_contents($this->tmp . '/config/deploy.php', '<?php return ' . var_export([
            'sqlite_file' => $this->db,
            'sqlite_dir' => $this->tmp,
            'apps_path' => $this->tmp . '/apps',
            'nginx_conf_path' => $this->tmp . '/nginx/conf',
            'nginx_enabled_path' => '',
            'letsencrypt_path' => $this->le,
            'ssl_webroot' => $this->tmp . '/webroot',
            'app_domain' => 'example.org',
        ], true) . ';' . PHP_EOL);
        Config::load($this->tmp . '/config');
    }

    /** @return array<string,mixed> */
    private function snapshotConfigState(): array
    {
        $state = [];
        foreach (['config', 'configPath', 'loaded', 'flatCache'] as $name) {
            $prop = new ReflectionProperty(Config::class, $name);
            $prop->setAccessible(true);
            $state[$name] = $prop->getValue();
        }

        return $state;
    }

    /** @param array<string,mixed> $state */
    private function restoreConfigState(array $state): void
    {
        foreach ($state as $name => $value) {
            $prop = new ReflectionProperty(Config::class, $name);
            $prop->setAccessible(true);
            $prop->setValue(null, $value);
        }
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}

/**
 * Issuer palsu: `certExists()` dijawab dari daftar domain yang "ada".
 */
final class SslStateGuardFakeIssuer extends SslIssuer
{
    /** @var array<int,string> */
    public array $checked = [];

    public function __construct(private readonly bool $exists)
    {
    }

    public function certExists(string $domain): bool
    {
        $this->checked[] = $domain;

        return $this->exists;
    }
}
