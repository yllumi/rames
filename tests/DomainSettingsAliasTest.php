<?php
declare(strict_types=1);

namespace Tests;

use app\controller\app\DomainSettingsController;
use app\library\Agent\AgentClient;
use app\library\Agent\TlsPinMaterializer;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Deploy\ServerResolver;
use app\library\Nginx\NginxReloader;
use app\library\Storage\AppStore;
use app\library\Storage\ParkedDomainStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as PsrResponse;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use support\Request;
use Webman\Config;

// Helper webman (`config()`, `app_subdomain*()`, `flash_*`) hanya tersedia bila
// `app/functions.php` dimuat; stubs global dipasang di proses anak.
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/** Reloader lokal tiruan: tidak menyentuh Docker/nginx nyata. */
final class DomainSettingsAliasReloader extends NginxReloader
{
    public int $calls = 0;

    public function __construct()
    {
        // reload() di-override ⇒ konstruktor induk (config/Docker) tidak dipakai.
    }

    public function reload(): array
    {
        $this->calls++;

        return ['ok' => true, 'message' => '', 'error' => null, 'output' => ''];
    }
}

/**
 * Agent palsu: menjawab siklus job (`POST /jobs` → status → log) tanpa jaringan
 * dan merekam op + body job. `$failOps` = op yang jobnya berakhir `error`.
 */
final class DomainSettingsAliasFakeAgent
{
    /** @var array<int,array{method:string,path:string,body:string}> */
    public array $calls = [];

    /** @var array<string,string> op => pesan error */
    public array $failOps = [];

    private int $seq = 0;

    /** @var array<string,string> job_id => op */
    private array $jobOps = [];

    /** @return array<int,string> */
    public function ops(): array
    {
        $ops = [];
        foreach ($this->calls as $call) {
            if ($call['path'] !== '/jobs' || $call['method'] !== 'POST') {
                continue;
            }
            $decoded = json_decode($call['body'], true);
            $ops[] = is_array($decoded) ? (string) ($decoded['op'] ?? '') : '';
        }

        return $ops;
    }

    /**
     * Body job terakhir untuk op tertentu (`app` = dokumen app yang dikirim).
     *
     * @return array<string,mixed>
     */
    public function jobBody(string $op): array
    {
        for ($i = count($this->calls) - 1; $i >= 0; $i--) {
            $call = $this->calls[$i];
            if ($call['path'] !== '/jobs' || $call['method'] !== 'POST') {
                continue;
            }
            $decoded = json_decode($call['body'], true);
            if (is_array($decoded) && ($decoded['op'] ?? '') === $op) {
                return $decoded;
            }
        }

        return [];
    }

    public function __invoke(object $request, array $options): mixed
    {
        /** @var \Psr\Http\Message\RequestInterface $request */
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        $body = (string) $request->getBody();
        $this->calls[] = ['method' => $method, 'path' => $path, 'body' => $body];

        if ($method === 'POST' && $path === '/jobs') {
            $decoded = json_decode($body, true);
            $op = is_array($decoded) ? (string) ($decoded['op'] ?? '') : '';
            $id = 'job' . (++$this->seq);
            $this->jobOps[$id] = $op;

            return Create::promiseFor($this->json(['code' => 0, 'job_id' => $id, 'op' => $op, 'log_offset' => 0]));
        }

        if ($method === 'GET' && preg_match('#^/jobs/([A-Za-z0-9_-]+)$#', $path, $match) === 1) {
            $op = $this->jobOps[$match[1]] ?? '';
            if (isset($this->failOps[$op])) {
                return Create::promiseFor($this->json(['code' => 0, 'job' => ['status' => 'error', 'error' => $this->failOps[$op]]]));
            }

            return Create::promiseFor($this->json(['code' => 0, 'job' => ['status' => 'done']]));
        }

        if ($method === 'GET' && str_ends_with($path, '/log')) {
            return Create::promiseFor(new PsrResponse(200, ['Content-Type' => 'text/plain'], ''));
        }

        return Create::promiseFor(new PsrResponse(404, ['Content-Type' => 'application/json'], '{"code":1,"error":"tidak ada"}'));
    }

    /** @param array<string,mixed> $payload */
    private function json(array $payload): PsrResponse
    {
        return new PsrResponse(200, ['Content-Type' => 'application/json'], (string) json_encode($payload));
    }
}

/**
 * Domain tambahan (alias) lewat controller — `POST /apps/{id}/domains` dan
 * `POST /apps/{id}/domains/remove`.
 *
 * Yang dikunci:
 *  1. tambah alias menyimpan entri `custom_domains[]` (status `disabled`),
 *     menulis ulang config Nginx, me-reload Nginx, dan flash sukses + hint DNS;
 *  2. penolakan: duplikat, domain milik app lain (subdomain **dan** alias),
 *     domain parkir, serta app tanpa host port — flash `error`, store utuh;
 *  3. hapus alias hanya membuang entri yang diminta (alias lain tetap), lalu
 *     menulis ulang config + reload.
 *
 * Seluruh data/config di `sys_get_temp_dir()`: `database/`, `apps/`,
 * `nginx-status/`, Docker, dan certbot nyata **tidak** disentuh.
 */
class DomainSettingsAliasTest extends TestCase
{
    private const ADMIN = ['id' => 'u1', 'username' => 'admin', 'role' => 'admin'];

    /** Server agent pemilik app uji (dashboard = control plane). */
    private const AGENT_ID = 'vps-alias';

    private DomainSettingsAliasFakeAgent $agent;

    private const STUB_SOURCE = <<<'PHP'
        <?php
        namespace {
            if (!function_exists('current_user')) {
                function current_user(): ?array
                {
                    return $GLOBALS['RAMES_TEST_USER'] ?? null;
                }
            }
            if (!function_exists('flash_set')) {
                function flash_set(string $type, string $message): void
                {
                    $GLOBALS['RAMES_FLASH'][] = ['type' => $type, 'message' => $message];
                }
            }
            if (!function_exists('flash_pull')) {
                function flash_pull(): ?array
                {
                    return null;
                }
            }
            if (!function_exists('session')) {
                function session(): object
                {
                    return new class {
                        public function get(?string $key = null): mixed
                        {
                            return $key === 'user' ? ($GLOBALS['RAMES_TEST_USER'] ?? null) : null;
                        }

                        public function set(string $key, mixed $value): void
                        {
                        }

                        public function delete(string $key): void
                        {
                        }

                        public function pull(string $key): mixed
                        {
                            return null;
                        }
                    };
                }
            }
        }
        PHP;

    private string $tmp = '';

    /** @var array<string,mixed> */
    private array $configState = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames-alias-controller-' . bin2hex(random_bytes(5));
        foreach (['config', 'apps', 'nginx/conf', 'nginx-status', 'sessions', 'letsencrypt'] as $dir) {
            mkdir($this->tmp . '/' . $dir, 0777, true);
        }

        $GLOBALS['RAMES_FLASH'] = [];
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();

        $this->configState = $this->snapshotConfigState();
        $this->useConfig();

        // App uji di server agent: aksi tulis domain untuk app legacy scope
        // `local` kini ditolak kebijakan penempatan.
        $servers = new ServerStore();
        $servers->local();
        $servers->create([
            'id' => self::AGENT_ID,
            'name' => self::AGENT_ID,
            'kind' => 'agent',
            'enabled' => true,
            'domain' => 'example.org',
            'base_url' => 'https://127.0.0.1:8443',
            'token' => 'tok-uji',
            'tls_cert_pem' => $this->selfSignedPem(),
            'status' => 'online',
            'capabilities' => DeployWorkerLauncher::MODES,
        ]);
        ServerResolver::forgetMemo();
        $this->agent = new DomainSettingsAliasFakeAgent();
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();
        $this->restoreConfigState($this->configState);
        self::removeTree($this->tmp);
        unset($GLOBALS['RAMES_FLASH'], $GLOBALS['RAMES_TEST_USER']);
    }

    // ==================================================================
    // addDomain — sukses
    // ==================================================================

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAddDomainStoresAliasAndRewritesNginxConfig(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->agentApp('app-alias');
        $reloader = new DomainSettingsAliasReloader();

        $response = (new DomainSettingsController())->addDomain(
            $this->post('domain=Multi.Example.ORG.'),
            $app['id'],
            $reloader,
            $this->agentClient()
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(0, $reloader->calls, 'host lokal tidak boleh disentuh');
        $this->assertSame(['nginx_write', 'nginx_reload'], $this->agent->ops(), 'vhost + reload di server agent');

        $saved = (new AppStore())->find($app['id']);
        $this->assertCount(1, $saved['custom_domains']);
        $entry = $saved['custom_domains'][0];
        $this->assertSame('multi.example.org', $entry['domain'], 'domain dinormalisasi');
        $this->assertSame('disabled', $entry['ssl_status']);
        $this->assertNull($entry['ssl_stage']);
        $this->assertNull($entry['ssl_error']);
        $this->assertNull($entry['ssl_expires_at']);
        $this->assertNotSame('', (string) $entry['created_at']);
        $this->assertArrayNotHasKey('custom_domain', $saved, 'domain utama tidak berubah dibuat');

        $jobApp = $this->agent->jobBody('nginx_write')['app'] ?? [];
        $this->assertSame('multi.example.org', (string) ($jobApp['custom_domains'][0]['domain'] ?? ''), 'job membawa alias terbaru');

        $flash = $this->lastFlash('success');
        $message = (string) ($flash['message'] ?? '');
        $this->assertStringContainsString('multi.example.org', $message);
        $this->assertStringContainsString('tanpa redirect', $message);
        $this->assertStringContainsString('DNS', $message, 'hint DNS disertakan seperti setDomain');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAddDomainKeepsExistingAliases(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->agentApp('app-alias-2');

        $controller = new DomainSettingsController();
        $controller->addDomain($this->post('domain=satu.example.org'), $app['id'], new DomainSettingsAliasReloader(), $this->agentClient());
        $controller->addDomain($this->post('domain=dua.example.org'), $app['id'], new DomainSettingsAliasReloader(), $this->agentClient());

        $saved = (new AppStore())->find($app['id']);
        $this->assertSame(
            ['satu.example.org', 'dua.example.org'],
            array_column($saved['custom_domains'], 'domain')
        );
    }

    // ==================================================================
    // addDomain — penolakan
    // ==================================================================

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAddDomainRejectsDuplicate(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->agentApp('app-alias-dup');
        $store = new AppStore();
        $store->update($app['id'], static function (array &$s): void {
            $s['custom_domains'] = [['domain' => 'multi.example.org', 'ssl_status' => 'disabled']];
        });
        $reloader = new DomainSettingsAliasReloader();

        $response = (new DomainSettingsController())->addDomain(
            $this->post('domain=MULTI.example.org'),
            $app['id'],
            $reloader
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(0, $reloader->calls, 'tidak ada efek samping pada penolakan');
        $this->assertStringContainsString(
            'sudah terdaftar sebagai domain tambahan app ini',
            (string) ($this->lastFlash('error')['message'] ?? '')
        );
        $this->assertCount(1, (new AppStore())->find($app['id'])['custom_domains']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAddDomainRejectsDomainOwnedByAnotherApp(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->agentApp('app-alias-own');
        $other = $this->agentApp('app-alias-other');
        (new AppStore())->update($other['id'], static function (array &$s): void {
            $s['custom_domains'] = [['domain' => 'multi.example.org', 'ssl_status' => 'disabled']];
        });
        $reloader = new DomainSettingsAliasReloader();

        (new DomainSettingsController())->addDomain($this->post('domain=multi.example.org'), $app['id'], $reloader);

        $this->assertSame(0, $reloader->calls);
        $this->assertSame(
            'Domain multi.example.org sudah dipakai sebagai domain tambahan app "app-alias-other".',
            (string) ($this->lastFlash('error')['message'] ?? '')
        );
        $this->assertArrayNotHasKey('custom_domains', (new AppStore())->find($app['id']));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAddDomainRejectsAnotherAppsSubdomain(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->agentApp('app-alias-owner');
        $this->agentApp('tetangga');
        $reloader = new DomainSettingsAliasReloader();

        (new DomainSettingsController())->addDomain($this->post('domain=tetangga.example.org'), $app['id'], $reloader);

        $this->assertSame(0, $reloader->calls);
        $this->assertSame(
            'Domain tetangga.example.org sudah dipakai sebagai subdomain app "tetangga".',
            (string) ($this->lastFlash('error')['message'] ?? '')
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAddDomainRejectsParkedDomain(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->agentApp('app-alias-parked');
        (new ParkedDomainStore())->create(['domain' => 'parkir.example.org', 'mode' => 'html']);
        $reloader = new DomainSettingsAliasReloader();

        (new DomainSettingsController())->addDomain($this->post('domain=parkir.example.org'), $app['id'], $reloader);

        $this->assertSame(0, $reloader->calls);
        $this->assertStringContainsString(
            'sudah dipakai sebagai domain parkir',
            (string) ($this->lastFlash('error')['message'] ?? '')
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAddDomainRejectsAppWithoutHostPort(): void
    {
        $this->installStubs(self::ADMIN);
        $app = (new AppStore())->create(['name' => 'app-tanpa-port', 'containers' => []]);
        $reloader = new DomainSettingsAliasReloader();

        (new DomainSettingsController())->addDomain($this->post('domain=multi.example.org'), $app['id'], $reloader);

        $this->assertSame(0, $reloader->calls);
        $this->assertStringContainsString(
            'tidak mem-publish port host',
            (string) ($this->lastFlash('error')['message'] ?? '')
        );
        $this->assertArrayNotHasKey('custom_domains', (new AppStore())->find($app['id']));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAddDomainRejectsInvalidFqdn(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->agentApp('app-alias-invalid');
        $reloader = new DomainSettingsAliasReloader();

        (new DomainSettingsController())->addDomain($this->post('domain=bukan-fqdn'), $app['id'], $reloader);

        $this->assertSame(0, $reloader->calls);
        $this->assertStringContainsString(
            'FQDN publik yang valid',
            (string) ($this->lastFlash('error')['message'] ?? '')
        );
    }

    // ==================================================================
    // removeDomainAlias
    // ==================================================================

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSetDomainRejectsOwnAlias(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->agentApp('app-alias-primary');
        (new AppStore())->update($app['id'], static function (array &$s): void {
            $s['custom_domains'] = [['domain' => 'dobel.example.org', 'ssl_status' => 'disabled']];
        });
        $reloader = new DomainSettingsAliasReloader();

        $response = (new DomainSettingsController())->setDomain(
            $this->post('domain=dobel.example.org'),
            $app['id'],
            $reloader
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(0, $reloader->calls, 'penolakan tidak menulis/memuat Nginx');
        $this->assertStringContainsString(
            'sudah terdaftar sebagai domain tambahan app ini',
            (string) ($this->lastFlash('error')['message'] ?? '')
        );

        $saved = (new AppStore())->find($app['id']);
        $this->assertArrayNotHasKey('custom_domain', $saved, 'domain utama tidak di-set');
        $this->assertSame(['dobel.example.org'], array_column($saved['custom_domains'], 'domain'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRemoveDomainAliasDeletesOnlyThatEntryAndReloads(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->agentApp('app-alias-remove');
        (new AppStore())->update($app['id'], static function (array &$s): void {
            $s['custom_domains'] = [
                ['domain' => 'satu.example.org', 'ssl_status' => 'active'],
                ['domain' => 'dua.example.org', 'ssl_status' => 'disabled'],
            ];
        });
        $reloader = new DomainSettingsAliasReloader();

        $response = (new DomainSettingsController())->removeDomainAlias(
            $this->post('domain=satu.example.org'),
            $app['id'],
            $reloader,
            $this->agentClient()
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(0, $reloader->calls, 'host lokal tidak boleh disentuh');
        $this->assertSame(['ssl_revoke', 'nginx_write', 'nginx_reload'], $this->agent->ops());

        $saved = (new AppStore())->find($app['id']);
        $this->assertSame(['dua.example.org'], array_column($saved['custom_domains'], 'domain'));

        $flash = $this->lastFlash('success');
        $this->assertStringContainsString('satu.example.org', (string) ($flash['message'] ?? ''));
        $this->assertStringContainsString('dihapus', (string) ($flash['message'] ?? ''));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRemoveDomainAliasForUnknownDomainIsInfoOnly(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->agentApp('app-alias-unknown');
        (new AppStore())->update($app['id'], static function (array &$s): void {
            $s['custom_domains'] = [['domain' => 'satu.example.org', 'ssl_status' => 'disabled']];
        });
        $reloader = new DomainSettingsAliasReloader();

        (new DomainSettingsController())->removeDomainAlias($this->post('domain=lain.example.org'), $app['id'], $reloader);

        $this->assertSame(0, $reloader->calls, 'tidak ada perubahan = tidak menulis config');
        $this->assertStringContainsString(
            'tidak ditemukan',
            (string) ($this->lastFlash('info')['message'] ?? '')
        );
        $this->assertCount(1, (new AppStore())->find($app['id'])['custom_domains']);
    }

    /**
     * Revoke gagal (sertifikat ada, certbot tidak tersedia) ⇒ peringatan `info`,
     * tetapi entri tetap dihapus dan config ditulis ulang.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRemoveDomainAliasKeepsRemovalWhenRevokeFails(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->agentApp('app-alias-revoke');
        (new AppStore())->update($app['id'], static function (array &$s): void {
            $s['custom_domains'] = [['domain' => 'satu.example.org', 'ssl_status' => 'active']];
        });
        // Revoke gagal DI SERVER AGENT (certbot agent tidak tersedia).
        $this->agent->failOps['ssl_revoke'] = 'certbot tidak tersedia di agent';
        $reloader = new DomainSettingsAliasReloader();

        (new DomainSettingsController())->removeDomainAlias(
            $this->post('domain=satu.example.org'),
            $app['id'],
            $reloader,
            $this->agentClient()
        );

        $this->assertSame(0, $reloader->calls, 'host lokal tidak boleh disentuh');
        $this->assertSame([], (new AppStore())->find($app['id'])['custom_domains'], 'hapus tetap dilanjutkan');

        $message = (string) ($this->lastFlash('info')['message'] ?? '');
        $this->assertStringContainsString('gagal revoke', $message);
        $this->assertStringContainsString('dihapus', $message);
    }

    // ==================================================================
    // Target proxy domain tambahan (`target_host_port`)
    // ==================================================================

    /**
     * Domain tambahan bisa diarahkan ke port/service lain milik app yang sama;
     * pilihan tersimpan di entri alias & dipakai sebagai `proxy_pass` vhost.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAddDomainStoresTargetHostPortAndRendersVhostTarget(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->multiPortApp('app-alias-target');
        $reloader = new DomainSettingsAliasReloader();

        (new DomainSettingsController())->addDomain(
            $this->post('domain=api.example.org&target_host_port=30002'),
            $app['id'],
            $reloader,
            $this->agentClient()
        );

        $saved = (new AppStore())->find($app['id']);
        $this->assertSame(30002, $saved['custom_domains'][0]['target_host_port']);
        $this->assertSame(0, $reloader->calls, 'host lokal tidak boleh disentuh');

        // Target proxy ikut terkirim ke agent (yang merender `proxy_pass`).
        $jobApp = $this->agent->jobBody('nginx_write')['app'] ?? [];
        $this->assertSame(30002, (int) ($jobApp['custom_domains'][0]['target_host_port'] ?? 0));

        $message = (string) ($this->lastFlash('success')['message'] ?? '');
        $this->assertStringContainsString('port host 30002', $message);
        $this->assertStringContainsString('service api', $message);
    }

    /** Tanpa pilihan target: alias memakai primary service (0). */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAddDomainWithoutTargetDefaultsToPrimary(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->multiPortApp('app-alias-primary-target');
        $reloader = new DomainSettingsAliasReloader();

        (new DomainSettingsController())->addDomain($this->post('domain=web.example.org'), $app['id'], $reloader, $this->agentClient());

        $saved = (new AppStore())->find($app['id']);
        $this->assertSame(0, $saved['custom_domains'][0]['target_host_port']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAddDomainRejectsUnpublishedTargetPort(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->multiPortApp('app-alias-target-bad');
        $reloader = new DomainSettingsAliasReloader();

        (new DomainSettingsController())->addDomain(
            $this->post('domain=api.example.org&target_host_port=30999'),
            $app['id'],
            $reloader
        );

        $this->assertSame(0, $reloader->calls, 'penolakan tidak menulis/memuat Nginx');
        $this->assertArrayNotHasKey('custom_domains', (new AppStore())->find($app['id']));
        $this->assertStringContainsString(
            'tidak dipublikasikan app ini',
            (string) ($this->lastFlash('error')['message'] ?? '')
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAddDomainRejectsNonNumericTargetPort(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->multiPortApp('app-alias-target-text');
        $reloader = new DomainSettingsAliasReloader();

        (new DomainSettingsController())->addDomain(
            $this->post('domain=api.example.org&target_host_port=web'),
            $app['id'],
            $reloader
        );

        $this->assertSame(0, $reloader->calls);
        $this->assertArrayNotHasKey('custom_domains', (new AppStore())->find($app['id']));
        $this->assertStringContainsString(
            'harus berupa angka',
            (string) ($this->lastFlash('error')['message'] ?? '')
        );
    }

    /** Ubah tujuan alias yang sudah ada, lalu kembali ke primary. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSetDomainTargetUpdatesAliasAndRewritesConfig(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->multiPortApp('app-alias-retarget');
        (new AppStore())->update($app['id'], static function (array &$s): void {
            $s['custom_domains'] = [['domain' => 'api.example.org', 'target_host_port' => 0, 'ssl_status' => 'disabled']];
        });
        $reloader = new DomainSettingsAliasReloader();
        $controller = new DomainSettingsController();

        $client = $this->agentClient();
        $controller->setDomainTarget($this->post('domain=api.example.org&target_host_port=30002'), $app['id'], $reloader, $client);

        $this->assertSame(30002, (new AppStore())->find($app['id'])['custom_domains'][0]['target_host_port']);
        $this->assertSame(0, $reloader->calls, 'host lokal tidak boleh disentuh');
        $this->assertSame(['nginx_write', 'nginx_reload'], $this->agent->ops());

        $controller->setDomainTarget($this->post('domain=api.example.org'), $app['id'], $reloader, $client);

        $this->assertSame(0, (new AppStore())->find($app['id'])['custom_domains'][0]['target_host_port'], 'field kosong = primary');
        $this->assertStringContainsString(
            'primary service',
            (string) ($this->lastFlash('success')['message'] ?? '')
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSetDomainTargetRejectsUnknownAlias(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->multiPortApp('app-alias-retarget-unknown');
        (new AppStore())->update($app['id'], static function (array &$s): void {
            $s['custom_domains'] = [['domain' => 'satu.example.org', 'target_host_port' => 0, 'ssl_status' => 'disabled']];
        });
        $reloader = new DomainSettingsAliasReloader();

        (new DomainSettingsController())->setDomainTarget(
            $this->post('domain=lain.example.org&target_host_port=30002'),
            $app['id'],
            $reloader
        );

        $this->assertSame(0, $reloader->calls);
        $this->assertStringContainsString(
            'tidak ditemukan',
            (string) ($this->lastFlash('error')['message'] ?? '')
        );
        $this->assertSame(0, (new AppStore())->find($app['id'])['custom_domains'][0]['target_host_port']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSetDomainTargetRejectsUnpublishedPort(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->multiPortApp('app-alias-retarget-bad');
        (new AppStore())->update($app['id'], static function (array &$s): void {
            $s['custom_domains'] = [['domain' => 'api.example.org', 'target_host_port' => 0, 'ssl_status' => 'disabled']];
        });
        $reloader = new DomainSettingsAliasReloader();

        (new DomainSettingsController())->setDomainTarget(
            $this->post('domain=api.example.org&target_host_port=30999'),
            $app['id'],
            $reloader
        );

        $this->assertSame(0, $reloader->calls);
        $this->assertStringContainsString(
            'tidak dipublikasikan app ini',
            (string) ($this->lastFlash('error')['message'] ?? '')
        );
        $this->assertSame(0, (new AppStore())->find($app['id'])['custom_domains'][0]['target_host_port']);
    }

    // ==================================================================
    // Kebijakan penempatan: app legacy `local` read-only
    // ==================================================================

    /**
     * Dashboard = control plane: ubah subdomain app legacy lokal ditolak
     * sebelum efek samping — store utuh, tidak ada vhost/berkas Nginx ditulis,
     * tidak ada panggilan agent/reloader.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSetSubdomainRejectsLegacyLocalAppWithoutSideEffects(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->legacyApp('legacy-subdomain');
        $before = (new AppStore())->find($app['id']);
        $confBefore = $this->nginxConfSnapshot();
        $reloader = new DomainSettingsAliasReloader();

        $response = (new DomainSettingsController())->setSubdomain(
            $this->post('subdomain=baru'),
            $app['id'],
            $reloader
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/apps/' . $app['id'], $response->getHeader('Location'));
        $this->assertSame($before, (new AppStore())->find($app['id']), 'store tidak boleh berubah');
        $this->assertSame($confBefore, $this->nginxConfSnapshot(), 'tidak ada vhost yang ditulis');
        $this->assertSame(0, $reloader->calls, 'host lokal tidak boleh di-reload');
        $this->assertSame([], $this->agent->ops(), 'agent tidak dipanggil');

        $flash = $this->lastFlash('error');
        $this->assertStringContainsString('server lokal (legacy)', (string) $flash['message']);
        $this->assertStringContainsString('Pindahkan app ke server agent', (string) $flash['message']);
    }

    /**
     * Rute proxy app legacy lokal ditolak: tidak ada tulis store/vhost/reload.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSaveRoutesRejectsLegacyLocalAppWithoutSideEffects(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->legacyApp('legacy-routes');
        $before = (new AppStore())->find($app['id']);
        $confBefore = $this->nginxConfSnapshot();
        $reloader = new DomainSettingsAliasReloader();

        $response = (new DomainSettingsController())->saveRoutes(
            $this->post('routes=api|/api|127.0.0.1:30001'),
            $app['id'],
            $reloader
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/apps/' . $app['id'], $response->getHeader('Location'));
        $this->assertSame($before, (new AppStore())->find($app['id']), 'nginx_routes tidak boleh ditulis');
        $this->assertSame($confBefore, $this->nginxConfSnapshot(), 'tidak ada vhost yang ditulis');
        $this->assertSame(0, $reloader->calls, 'host lokal tidak boleh di-reload');
        $this->assertSame([], $this->agent->ops(), 'agent tidak dipanggil');
        $this->assertStringContainsString('server lokal (legacy)', (string) ($this->lastFlash('error')['message'] ?? ''));
    }

    /**
     * Batas unggah Nginx app legacy lokal ditolak: tidak ada tulis store/vhost.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSaveUploadLimitRejectsLegacyLocalAppWithoutSideEffects(): void
    {
        $this->installStubs(self::ADMIN);
        $app = $this->legacyApp('legacy-upload');
        $before = (new AppStore())->find($app['id']);
        $confBefore = $this->nginxConfSnapshot();
        $reloader = new DomainSettingsAliasReloader();

        $response = (new DomainSettingsController())->saveUploadLimit(
            $this->post('upload_limit_mb=64'),
            $app['id'],
            $reloader
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/apps/' . $app['id'], $response->getHeader('Location'));
        $this->assertSame($before, (new AppStore())->find($app['id']), 'nginx_upload_limit_mb tidak boleh ditulis');
        $this->assertSame($confBefore, $this->nginxConfSnapshot(), 'tidak ada vhost yang ditulis');
        $this->assertSame(0, $reloader->calls, 'host lokal tidak boleh di-reload');
        $this->assertSame([], $this->agent->ops(), 'agent tidak dipanggil');
        $this->assertStringContainsString('server lokal (legacy)', (string) ($this->lastFlash('error')['message'] ?? ''));
    }

    // ==================================================================
    // Helper
    // ==================================================================

    /** @return array<string,mixed> */
    /**
     * Klien agent dengan transport Guzzle palsu (tanpa jaringan, tanpa menulis
     * `runtime/agent-tls` repo).
     */
    private function agentClient(): AgentClient
    {
        $server = (new ServerStore())->find(self::AGENT_ID) ?? ['id' => self::AGENT_ID, 'kind' => 'agent'];

        return new AgentClient(
            $server,
            $this->agent,
            AgentClient::DEFAULT_TIMEOUT,
            new TlsPinMaterializer($this->tmp . '/agent-tls')
        );
    }

    /** Sertifikat self-signed sekali pakai (pola `AgentClientTest`). */
    private function selfSignedPem(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'agent.test'], $key, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $pem);

        return (string) $pem;
    }

    /**
     * App legacy scope `local` (tanpa `server_id`) dengan host port — sasaran
     * kebijakan read-only, bukan target deploy.
     *
     * @return array<string,mixed>
     */
    private function legacyApp(string $name): array
    {
        return (new AppStore())->create([
            'name' => $name,
            'server_id' => ServerStore::LOCAL_ID,
            'status' => 'running',
            'containers' => [['host_port' => 30001, 'internal_port' => 80]],
        ]);
    }

    /**
     * Isi direktori config Nginx (deteksi tulisan vhost tak diinginkan).
     *
     * @return array<string,string>
     */
    private function nginxConfSnapshot(): array
    {
        $result = [];
        foreach (glob($this->tmp . '/nginx/conf/*') ?: [] as $file) {
            if (is_file($file)) {
                $result[basename($file)] = (string) file_get_contents($file);
            }
        }
        ksort($result);

        return $result;
    }

    /**
     * App di server agent (domain dasar `example.org` → FQDN tetap sama).
     *
     * @return array<string,mixed>
     */
    private function agentApp(string $name): array
    {
        return (new AppStore())->create([
            'name' => $name,
            'server_id' => self::AGENT_ID,
            'status' => 'running',
            'containers' => [['host_port' => 30001, 'internal_port' => 80]],
        ]);
    }

    /**
     * App dua service/port (web host 30000, api host 30002) — syarat menguji
     * `target_host_port` domain tambahan.
     *
     * @return array<string,mixed>
     */
    private function multiPortApp(string $name): array
    {
        return (new AppStore())->create([
            'name' => $name,
            'server_id' => self::AGENT_ID,
            'status' => 'running',
            'primary_service' => 'web',
            'primary_port' => 80,
            'containers' => [
                [
                    'service_name' => 'web',
                    'internal_port' => 80,
                    'host_port' => 30000,
                    'ports' => [['host' => 30000, 'container' => 80]],
                ],
                [
                    'service_name' => 'api',
                    'internal_port' => 8000,
                    'host_port' => 30002,
                    'ports' => [['host' => 30002, 'container' => 8000]],
                ],
            ],
        ]);
    }

    private function post(string $body = ''): Request
    {
        return new Request(
            "POST /apps/x/domains HTTP/1.1\r\nHost: localhost\r\n"
            . "Content-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($body)
            . "\r\n\r\n" . $body
        );
    }

    /** @return array<string,mixed> */
    private function lastFlash(string $type): array
    {
        foreach (array_reverse((array) ($GLOBALS['RAMES_FLASH'] ?? [])) as $flash) {
            if (($flash['type'] ?? '') === $type) {
                return $flash;
            }
        }

        $this->fail('flash ' . $type . ' tidak ditemukan: ' . var_export($GLOBALS['RAMES_FLASH'] ?? [], true));
    }

    /**
     * Pasang stub helper global + `app/functions.php` (hanya di proses anak).
     *
     * @param array<string,mixed>|null $user
     */
    private function installStubs(?array $user): void
    {
        $GLOBALS['RAMES_TEST_USER'] = $user;
        $GLOBALS['RAMES_FLASH'] = [];

        if (!function_exists('flash_set')) {
            $file = $this->tmp . '/stubs.php';
            file_put_contents($file, self::STUB_SOURCE);
            require $file;
        }

        if (!function_exists('app_subdomain_of')) {
            require_once dirname(__DIR__) . '/app/functions.php';
        }

        ini_set('session.save_path', $this->tmp . '/sessions');
    }

    private function useConfig(): void
    {
        Config::clear();
        file_put_contents($this->tmp . '/config/app.php', "<?php return [];\n");
        file_put_contents($this->tmp . '/config/deploy.php', '<?php return ' . var_export([
            'sqlite_file' => $this->tmp . '/rames.sqlite',
            'sqlite_dir' => $this->tmp,
            'apps_path' => $this->tmp . '/apps',
            'nginx_conf_path' => $this->tmp . '/nginx/conf',
            'nginx_enabled_path' => '',
            'nginx_reload_image' => 'rames-test.invalid/no-such-image:0',
            'nginx_bin' => '/nonexistent/nginx',
            'nginx_reload_status_file' => $this->tmp . '/nginx-status/last-reload.json',
            'letsencrypt_path' => $this->tmp . '/letsencrypt',
            'ssl_webroot' => $this->tmp . '/webroot',
            'app_domain' => 'example.org',
            'port_range' => ['start' => 30000, 'end' => 30999],
            'docker_socket' => $this->tmp . '/tidak-ada.sock',
            'deploy_timeout' => 5,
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

    private static function removeTree(string $path): void
    {
        if ($path === '' || !is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($path);
    }
}
