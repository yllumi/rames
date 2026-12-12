<?php
declare(strict_types=1);

namespace Tests;

use app\library\Deploy\ServerResolver;
use app\library\Deploy\SubdomainRebase;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use PHPUnit\Framework\TestCase;
use Tests\Support\StoreDbFiles;

// Helper webman (`config()`, `app_subdomain_valid()`) tidak dimuat di luar
// runtime webman: definisikan konstanta + fungsi (pola SubdomainTest).
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}
if (!function_exists('app_subdomain_valid')) {
    require_once dirname(__DIR__) . '/app/functions.php';
}

/**
 * Deteksi record `subdomain` lama berupa FQDN turunan domain server **lain**
 * (pasca-migrasi antar-server) — {@see SubdomainRebase::detect()}.
 *
 * Semua data di SQLite temp; registry server tidak menyentuh `database/` nyata.
 */
class SubdomainRebaseTest extends TestCase
{
    private string $tmp;
    private string $db;
    private AppStore $apps;
    private ServerStore $servers;
    private ServerResolver $resolver;

    protected function setUp(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();

        $this->tmp = sys_get_temp_dir() . '/rames-subdomain-rebase-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        $this->db = $this->tmp . '/rames.sqlite';

        $this->apps = new AppStore($this->db);
        $this->servers = new ServerStore($this->db);
        $this->servers->create([
            'id' => 'srv-web',
            'name' => 'jetorbit',
            'kind' => 'agent',
            'enabled' => true,
            'status' => 'online',
            'domain' => 'web.appdata.id',
        ]);
        $this->servers->create([
            'id' => 'srv-root',
            'name' => 'root-appdata',
            'kind' => 'agent',
            'enabled' => true,
            'status' => 'online',
            'domain' => 'appdata.id',
        ]);
        $this->servers->create([
            'id' => 'srv-tc',
            'name' => 'tencent',
            'kind' => 'agent',
            'enabled' => true,
            'status' => 'online',
            'domain' => 'tc.appdata.id',
        ]);
        ServerResolver::forgetMemo();

        $this->resolver = new ServerResolver($this->servers);
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();
        StoreDbFiles::remove($this->db);
        @rmdir($this->tmp);
    }

    public function testDetectsFqdnOfOtherServerWithLongestSuffix(): void
    {
        $app = $this->app('srv-tc', 'wasender.web.appdata.id');

        $result = SubdomainRebase::detect($app, $this->resolver);

        $this->assertNotNull($result);
        $this->assertSame('wasender', $result['label']);
        $this->assertSame('wasender.web.appdata.id', $result['old']);
        $this->assertSame('wasender.tc.appdata.id', $result['new'], 'domain baru mengikuti server pemilik app');
        $this->assertSame('srv-web', $result['source_server_id']);
        $this->assertSame('web.appdata.id', $result['source_domain'], 'sufiks terpanjang menang');
    }

    public function testLabelWithoutDotNeedsNoRebase(): void
    {
        $this->assertNull(SubdomainRebase::detect(
            $this->app('srv-tc', 'wasender'),
            $this->resolver
        ));
    }

    public function testEmptySubdomainNeedsNoRebase(): void
    {
        $this->assertNull(SubdomainRebase::detect($this->app('srv-tc', ''), $this->resolver));
    }

    public function testFqdnOfOwnServerNeedsNoRebase(): void
    {
        // Server pemilik app dilewati; srv-root hanya cocok dengan label
        // `wasender.web` yang bukan label DNS sah ⇒ tidak ada kandidat.
        $app = $this->app('srv-web', 'wasender.web.appdata.id');

        $this->assertNull(SubdomainRebase::detect($app, $this->resolver));
    }

    public function testUnknownSuffixIsRespectedAsIs(): void
    {
        $app = $this->app('srv-tc', 'wasender.example.org');

        $this->assertNull(SubdomainRebase::detect($app, $this->resolver));
    }

    public function testInvalidLabelPrefixIsRejected(): void
    {
        $app = $this->app('srv-tc', 'was_ender.web.appdata.id');

        $this->assertNull(SubdomainRebase::detect($app, $this->resolver));
    }

    public function testLocalSourceUsesConfiguredAppDomain(): void
    {
        $configDomain = strtolower(rtrim(trim((string) config('deploy.app_domain', 'example.com')), '.'));
        $this->assertNotSame('', $configDomain);

        $app = $this->app('srv-tc', 'wasender.' . $configDomain);

        $result = SubdomainRebase::detect($app, $this->resolver);

        $this->assertNotNull($result);
        $this->assertSame('wasender', $result['label']);
        $this->assertSame(ServerStore::LOCAL_ID, $result['source_server_id']);
        $this->assertSame($configDomain, $result['source_domain']);
        $this->assertSame('wasender.tc.appdata.id', $result['new']);
    }

    /**
     * @return array<string,mixed>
     */
    private function app(string $serverId, string $subdomain): array
    {
        $row = [
            'id' => 'app-' . bin2hex(random_bytes(4)),
            'name' => 'wasender',
            'server_id' => $serverId,
        ];
        if ($subdomain !== '') {
            $row['subdomain'] = $subdomain;
        }

        return $this->apps->create($row);
    }
}
