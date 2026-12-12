<?php
declare(strict_types=1);

namespace Tests;

use app\library\Deploy\DeployerInterface;
use app\library\Deploy\ServerResolver;
use app\library\Domain\DomainRepairService;
use app\library\Storage\AppStore;
use app\library\Storage\ParkedDomainStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\StoreDbFiles;

// Helper webman (`config()`, `app_subdomain_of()`) tidak dimuat di luar runtime
// webman: definisikan konstanta + fungsi (pola SubdomainTest).
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}
if (!function_exists('app_subdomain_of')) {
    require_once dirname(__DIR__) . '/app/functions.php';
}

/**
 * Deployer palsu: merekam vhost yang ditulis/dihapus (tanpa Docker/Nginx).
 */
final class RepairRecordingDeployer extends FakeCliDeployer
{
    /** @var array<int,array<string,mixed>> */
    public array $writes = [];

    /** @var array<int,array<string,mixed>> */
    public array $removes = [];

    public ?RuntimeException $writeError = null;

    public function writeNginxConfig(array $app): void
    {
        if ($this->writeError !== null) {
            throw $this->writeError;
        }
        $this->writes[] = $app;
    }

    public function removeNginxConfig(array $app): void
    {
        $this->removes[] = $app;
    }
}

/**
 * Normalisasi record subdomain FQDN lama + vhost + redirect parkir
 * ({@see DomainRepairService}).
 *
 * Seluruh state di SQLite temp; deployer & redirector palsu (tanpa
 * Docker/HTTP/Nginx/certbot, tanpa menyentuh `database/` nyata).
 */
class DomainRepairServiceTest extends TestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718';

    private string $tmp;
    private string $db;
    private AppStore $apps;
    private ServerStore $servers;
    private ParkedDomainStore $parked;
    private ServerResolver $resolver;
    private RepairRecordingDeployer $deployer;

    /** @var array<int,array<string,mixed>> */
    private array $redirects = [];

    public ?RuntimeException $redirectError = null;

    protected function setUp(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();

        $this->tmp = sys_get_temp_dir() . '/rames-domain-repair-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        $this->db = $this->tmp . '/rames.sqlite';

        $this->apps = new AppStore($this->db);
        $this->servers = new ServerStore($this->db);
        $this->parked = new ParkedDomainStore($this->db);

        $this->servers->create([
            'id' => 'srv-web',
            'name' => 'jetorbit',
            'kind' => 'agent',
            'enabled' => true,
            'status' => 'online',
            'domain' => 'web.appdata.id',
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

        $this->deployer = new RepairRecordingDeployer();
        $this->redirects = [];
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();
        StoreDbFiles::remove($this->db);
        @rmdir($this->tmp);
    }

    public function testNormalizesSubdomainWritesVhostRemovesOldAndCreatesRedirect(): void
    {
        $this->app();

        $summary = $this->service()->repair([]);

        $this->assertTrue($summary['ok'], $summary['error']);
        $this->assertCount(1, $summary['plans']);
        $this->assertSame([], $summary['warnings'], implode(' | ', $summary['warnings']));

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame('wasender', $stored['subdomain']);
        $this->assertSame('wasender.tc.appdata.id', app_subdomain_of($stored, $this->resolver));
        $this->assertSame('disabled', $stored['ssl_status']);
        $this->assertFalse($stored['needs_ssl']);
        $this->assertSame('wasender.cloudapp.web.id', $stored['custom_domain'], 'custom domain tidak diubah');

        $this->assertCount(1, $this->deployer->writes, 'vhost server saat ini ditulis ulang');
        $this->assertSame('srv-tc', $this->deployer->writes[0]['server_id'] ?? null);
        $this->assertSame('wasender', $this->deployer->writes[0]['subdomain'] ?? null);

        $this->assertCount(1, $this->deployer->removes, 'vhost lama di server sumber dihapus');
        $this->assertSame('srv-web', $this->deployer->removes[0]['server_id'] ?? null);
        $this->assertSame('wasender.web.appdata.id', $this->deployer->removes[0]['subdomain'] ?? null);

        $this->assertCount(1, $this->redirects);
        $this->assertSame('wasender.web.appdata.id', $this->redirects[0]['old']);
        $this->assertSame('wasender.tc.appdata.id', $this->redirects[0]['new']);
        $this->assertSame('srv-web', $this->redirects[0]['source']);
        $this->assertFalse($this->redirects[0]['issueSsl'], 'SSL subdomain lama non-aktif');
        $this->assertTrue($this->redirects[0]['secure'], 'custom domain ber-SSL aktif ⇒ redirect https');
    }

    public function testDryRunCollectsPlansWithoutSideEffects(): void
    {
        $this->app();

        $summary = $this->service()->repair(['dry_run' => true]);

        $this->assertTrue($summary['ok'], $summary['error']);
        $this->assertCount(1, $summary['plans']);
        $this->assertFalse($summary['plans'][0]['applied']);
        $this->assertNotSame([], $summary['plans'][0]['actions']);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame('wasender.web.appdata.id', $stored['subdomain'], 'dry-run tidak menulis store');
        $this->assertSame([], $this->deployer->writes);
        $this->assertSame([], $this->deployer->removes);
        $this->assertSame([], $this->redirects);
    }

    public function testSecondRunIsIdempotent(): void
    {
        $this->app();

        $this->service()->repair([]);
        $writes = count($this->deployer->writes);
        $removes = count($this->deployer->removes);
        $redirects = count($this->redirects);

        $second = $this->service()->repair([]);

        $this->assertTrue($second['ok'], $second['error']);
        $this->assertSame([], $second['plans'], 'subdomain sudah label ⇒ tidak ada rencana');
        $this->assertCount($writes, $this->deployer->writes);
        $this->assertCount($removes, $this->deployer->removes);
        $this->assertCount($redirects, $this->redirects);
    }

    public function testFqdnWithoutKnownSourceServerIsLeftAlone(): void
    {
        $this->app('wasender.other.example');

        $summary = $this->service()->repair([]);

        $this->assertTrue($summary['ok'], $summary['error']);
        $this->assertSame([], $summary['plans']);
        $this->assertSame([], $this->deployer->writes);
        $this->assertSame([], $this->redirects);
    }

    public function testNoRedirectSkipsParkedEntry(): void
    {
        $this->app();

        $summary = $this->service()->repair(['no_redirect' => true]);

        $this->assertTrue($summary['ok'], $summary['error']);
        $this->assertSame([], $this->redirects, '--no-redirect tidak membuat entri parkir');
        $this->assertSame('wasender', $this->apps->find(self::APP_ID)['subdomain'] ?? null);
    }

    public function testVhostWriteFailureBecomesWarningAndStillNormalizes(): void
    {
        $this->app();
        $this->deployer->writeError = new RuntimeException('nginx menolak config (uji)');

        $summary = $this->service()->repair([]);

        $this->assertTrue($summary['ok'], $summary['error']);
        $this->assertSame('wasender', $this->apps->find(self::APP_ID)['subdomain'] ?? null);
        $joined = implode(' | ', $summary['warnings']);
        $this->assertStringContainsString('vhost', $joined);
        $this->assertStringContainsString('Deploy Ulang', $joined);
    }

    public function testSameBaseDomainOnAnotherServerIsSkipped(): void
    {
        // Dua server dengan domain dasar sama: FQDN record "cocok" dengan server
        // lain, tetapi domain efektifnya tidak berubah ⇒ bukan relokasi.
        $this->servers->create([
            'id' => 'srv-tc2',
            'name' => 'tencent-2',
            'kind' => 'agent',
            'enabled' => true,
            'status' => 'online',
            'domain' => 'tc.appdata.id',
        ]);
        $this->app('wasender.tc.appdata.id');

        $summary = $this->service()->repair([]);

        $this->assertTrue($summary['ok'], $summary['error']);
        $this->assertSame([], $summary['plans']);
        $this->assertSame([], $this->deployer->writes);
        $this->assertSame([], $this->deployer->removes);
        $this->assertSame([], $this->redirects);
        $this->assertSame('wasender.tc.appdata.id', $this->apps->find(self::APP_ID)['subdomain'] ?? null);
    }

    public function testUnknownAppReturnsError(): void
    {
        $summary = $this->service()->repair(['app_id' => 'tidak-ada']);

        $this->assertFalse($summary['ok']);
        $this->assertStringContainsString('tidak ditemukan', $summary['error']);
        $this->assertSame([], $summary['plans']);
    }

    public function testRewriteVhostsMenulisUlangVhostAppTanpaRebase(): void
    {
        // Subdomain sudah berupa label ⇒ tidak ada rebase, tetapi `--app` +
        // `--rewrite-vhosts` tetap harus menulis ulang vhost app itu.
        $this->app('wasender');

        $summary = $this->service()->repair([
            'app_id' => self::APP_ID,
            'rewrite_vhosts' => true,
        ]);

        $this->assertTrue($summary['ok'], $summary['error']);
        $this->assertSame([], $summary['warnings'], implode(' | ', $summary['warnings']));
        $this->assertCount(1, $summary['plans']);
        $this->assertTrue($summary['plans'][0]['rewrite_only'] ?? false);
        $this->assertTrue($summary['plans'][0]['applied'] ?? false);

        $this->assertCount(1, $this->deployer->writes, 'deployer dipanggil untuk app tanpa rebase');
        $this->assertSame('srv-tc', $this->deployer->writes[0]['server_id'] ?? null);
        $this->assertSame('wasender', $this->deployer->writes[0]['subdomain'] ?? null);
        $this->assertSame([], $this->deployer->removes, 'tulis ulang vhost tidak menghapus vhost server lain');
        $this->assertSame([], $this->redirects, 'tulis ulang vhost tidak membuat redirect');
        $this->assertSame('wasender', $this->apps->find(self::APP_ID)['subdomain'] ?? null);
    }

    public function testRewriteVhostsMenulisSemuaAppTanpaFilterApp(): void
    {
        $this->app('wasender');
        $this->apps->create([
            'id' => 'b1b2c3d4e5f60719',
            'name' => 'kedua',
            'server_id' => 'srv-tc',
            'subdomain' => 'kedua',
            'status' => 'running',
        ]);

        $summary = $this->service()->repair(['rewrite_vhosts' => true]);

        $this->assertTrue($summary['ok'], $summary['error']);
        $this->assertCount(2, $summary['plans'], 'tanpa --app: setiap app ditulis ulang vhost-nya');
        $this->assertCount(2, $this->deployer->writes);
        $this->assertSame([], $this->redirects);
    }

    public function testRewriteVhostsDryRunHanyaMerencanakan(): void
    {
        $this->app('wasender');

        $summary = $this->service()->repair([
            'rewrite_vhosts' => true,
            'dry_run' => true,
        ]);

        $this->assertTrue($summary['ok'], $summary['error']);
        $this->assertCount(1, $summary['plans']);
        $this->assertFalse($summary['plans'][0]['applied'] ?? true);
        $this->assertNotSame([], $summary['plans'][0]['actions'] ?? []);
        $this->assertSame([], $this->deployer->writes, 'dry-run tidak memanggil deployer');
    }

    public function testRewriteVhostsGagalMenjadiPeringatan(): void
    {
        $this->app('wasender');
        $this->deployer->writeError = new RuntimeException('nginx menolak config (uji)');

        $summary = $this->service()->repair(['rewrite_vhosts' => true]);

        $this->assertTrue($summary['ok'], 'kegagalan vhost bukan kegagalan perintah');
        $joined = implode(' | ', $summary['warnings']);
        $this->assertStringContainsString('vhost gagal ditulis', $joined);
        $this->assertStringContainsString('Deploy Ulang', $joined);
    }

    private function service(): DomainRepairService
    {
        return new DomainRepairService(
            $this->apps,
            $this->resolver,
            $this->parked,
            fn (array $app): DeployerInterface => $this->deployer,
            function (
                string $old,
                string $new,
                string $source,
                string $actor,
                bool $issueSsl,
                bool $secure = false
            ): array {
                $this->redirects[] = compact('old', 'new', 'source', 'actor', 'issueSsl', 'secure');
                if ($this->redirectError !== null) {
                    return ['ok' => false, 'error' => $this->redirectError->getMessage(), 'id' => ''];
                }

                return ['ok' => true, 'error' => '', 'id' => 'pd_0123456789ab'];
            }
        );
    }

    private function app(string $subdomain = 'wasender.web.appdata.id'): array
    {
        return $this->apps->create([
            'id' => self::APP_ID,
            'name' => 'wasender',
            'server_id' => 'srv-tc',
            'subdomain' => $subdomain,
            'custom_domain' => 'wasender.cloudapp.web.id',
            'custom_ssl_status' => 'active',
            'ssl_status' => 'disabled',
            'needs_ssl' => false,
            'status' => 'running',
        ]);
    }
}
