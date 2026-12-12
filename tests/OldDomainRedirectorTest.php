<?php
declare(strict_types=1);

namespace Tests;

use app\library\Deploy\ServerResolver;
use app\library\Domain\OldDomainRedirector;
use app\library\Domain\ParkedVhostOps;
use app\library\SSL\ParkedSslIssuer;
use app\library\Storage\AppStore;
use app\library\Storage\ParkedDomainStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\StoreDbFiles;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}
if (!function_exists('app_subdomain_of')) {
    require_once dirname(__DIR__) . '/app/functions.php';
}

/**
 * Transport aksi tulis domain parkir palsu (tanpa job agent/Nginx/certbot).
 */
final class RedirectRecordingHost implements ParkedVhostOps
{
    /** @var array<int,array{op:string,domain:string}> */
    public array $calls = [];

    /** @var array<int,array<string,mixed>> */
    public array $entries = [];

    public ?RuntimeException $issueError = null;

    public function write(array $entry, ?string $html): void
    {
        $this->record('write', $entry);
    }

    public function remove(array $entry): void
    {
        $this->record('remove', $entry);
    }

    public function issueSsl(array $entry, ?string $html = null): ?string
    {
        $this->record('issue', $entry);
        if ($this->issueError !== null) {
            throw $this->issueError;
        }

        return '2027-01-01T00:00:00+00:00';
    }

    public function revokeSsl(array $entry): void
    {
        $this->record('revoke', $entry);
    }

    /**
     * @param array<string,mixed> $entry
     */
    private function record(string $op, array $entry): void
    {
        $this->calls[] = ['op' => $op, 'domain' => strtolower((string) ($entry['domain'] ?? ''))];
        $this->entries[] = $entry;
    }
}

/**
 * Pembuat redirect domain lama pasca-migrasi ({@see OldDomainRedirector}):
 * entri 301, skema https, kegagalan SSL hanya peringatan, tanpa Throwable.
 *
 * Store app/parkir/servers di SQLite temp; transport vhost palsu.
 */
class OldDomainRedirectorTest extends TestCase
{
    private string $tmp;
    private string $db;
    private AppStore $apps;
    private ParkedDomainStore $store;
    private ServerStore $servers;
    private ServerResolver $resolver;
    private RedirectRecordingHost $host;

    protected function setUp(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();

        $this->tmp = sys_get_temp_dir() . '/rames-old-redirect-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        $this->db = $this->tmp . '/rames.sqlite';

        $this->apps = new AppStore($this->db);
        $this->store = new ParkedDomainStore($this->db);
        $this->servers = new ServerStore($this->db);
        $this->servers->create([
            'id' => 'srv-web',
            'name' => 'jetorbit',
            'kind' => 'agent',
            'enabled' => true,
            'status' => 'online',
            'domain' => 'web.appdata.id',
        ]);
        ServerResolver::forgetMemo();
        $this->resolver = new ServerResolver($this->servers);
        $this->host = new RedirectRecordingHost();
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();
        StoreDbFiles::remove($this->db);
        @rmdir($this->tmp);
    }

    public function testCreatesHttpsRedirectEntryWithSslWhenRequested(): void
    {
        $result = $this->redirector()->create(
            'Wasender.Web.AppData.ID',
            'wasender.tc.appdata.id',
            'srv-web',
            'migration:0123456789abcdef',
            true
        );

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertSame('', $result['error']);
        $this->assertNotSame('', $result['id']);

        $entry = $this->store->find($result['id']);
        $this->assertNotNull($entry);
        $this->assertSame('wasender.web.appdata.id', $entry['domain']);
        $this->assertSame('redirect', $entry['mode']);
        $this->assertSame('https://wasender.tc.appdata.id', $entry['redirect_to']);
        $this->assertSame(301, $entry['redirect_code']);
        $this->assertSame('srv-web', $entry['server_id']);
        $this->assertSame('migration:0123456789abcdef', $entry['created_by']);

        $ops = array_map(static fn (array $call): string => $call['op'], $this->host->calls);
        $this->assertContains('write', $ops);
        $this->assertContains('issue', $ops, 'SSL entri parkir diterbitkan saat diminta');
    }

    public function testHttpSchemeWhenNeitherSecureNorIssueSsl(): void
    {
        $result = $this->redirector()->create(
            'wasender.web.appdata.id',
            'wasender.tc.appdata.id',
            'srv-web',
            'repair:uji',
            false,
            false
        );

        $this->assertTrue($result['ok'], $result['error']);
        $entry = $this->store->find($result['id']);
        $this->assertNotNull($entry);
        $this->assertSame('http://wasender.tc.appdata.id', $entry['redirect_to']);
        $this->assertNotContains('issue', array_map(static fn (array $c): string => $c['op'], $this->host->calls));
    }

    public function testSslFailureBecomesWarningNotFailure(): void
    {
        $this->host->issueError = new RuntimeException('certbot gagal (uji)');

        $result = $this->redirector()->create(
            'wasender.web.appdata.id',
            'wasender.tc.appdata.id',
            'srv-web',
            'migration:0123456789abcdef',
            true
        );

        $this->assertTrue($result['ok'], 'redirect tetap sukses');
        $this->assertStringContainsString('PERINGATAN', $result['error']);
        $this->assertStringContainsString('certbot gagal', $result['error']);
        $this->assertNotSame('', $result['id']);
    }

    public function testAlreadyParkedIsReportedWithoutThrowing(): void
    {
        $first = $this->redirector()->create(
            'wasender.web.appdata.id',
            'wasender.tc.appdata.id',
            'srv-web',
            'repair:uji'
        );
        $this->assertTrue($first['ok'], $first['error']);

        $second = $this->redirector()->create(
            'wasender.web.appdata.id',
            'wasender.tc.appdata.id',
            'srv-web',
            'repair:uji'
        );

        $this->assertFalse($second['ok']);
        $this->assertStringContainsString('sudah terparkir', $second['error']);
        $this->assertSame('', $second['id']);
    }

    public function testEmptyDomainFailsWithoutThrowing(): void
    {
        $result = $this->redirector()->create('', 'wasender.tc.appdata.id', 'srv-web');

        $this->assertFalse($result['ok']);
        $this->assertNotSame('', $result['error']);
    }

    private function redirector(): OldDomainRedirector
    {
        return new OldDomainRedirector(
            $this->store,
            $this->host,
            $this->apps,
            $this->resolver,
            new ParkedSslIssuer($this->store, $this->host)
        );
    }
}
