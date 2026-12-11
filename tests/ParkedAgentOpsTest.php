<?php
declare(strict_types=1);

namespace Tests;

use app\library\Agent\AgentClient;
use app\library\Agent\AgentError;
use app\library\Agent\TlsPinMaterializer;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\AgentParkedOps;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Deploy\ServerResolver;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Webman\Config;

// Helper webman (`base_path()`, `config()`) hanya dimuat di runtime webman.
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Transport domain parkir → server agent (fase 5c), sisi **control plane**.
 *
 * Kontrak yang dikunci:
 *  1. tiap aksi tulis = **job agent** op `parked_*` dengan `target` = id entri
 *     (`pd_` + 12 hex) dan payload sempit (domain/mode/redirect/HTML) — **tanpa**
 *     path filesystem, **tanpa** `app`, **tanpa** kredensial;
 *  2. job dikirim ke **server pemilik entri** (bukan server lain);
 *  3. agen yang sudah melaporkan `capabilities` tanpa op ini ditolak
 *     `unsupported` **sebelum** panggilan HTTP (fail-fast versi lama);
 *  4. entri legacy `server_id='local'` ditolak kebijakan tanpa HTTP;
 *  5. `issueSsl()` mengembalikan `result.expires_at` dari agent (dicatat store
 *     oleh `ParkedSslIssuer`).
 *
 * Semua tanpa jaringan (handler tiruan), tanpa Docker/Nginx/certbot, dan tanpa
 * data runtime nyata (`database/` hanya dibaca lewat berkas sqlite temp).
 */
class ParkedAgentOpsTest extends TestCase
{
    private const TOKEN = 'agt_uji_parked_5c31';
    private const ENTRY_ID = 'pd_0123456789ab';

    private static ?string $pem = null;

    private string $tmp;
    private string $db;

    /** @var array<string,mixed> */
    private array $configState = [];

    protected function setUp(): void
    {
        SqliteDatabase::reset();
        $this->tmp = sys_get_temp_dir() . '/rames-parked-agent-' . bin2hex(random_bytes(5));
        $this->db = $this->tmp . '/rames.sqlite';
        mkdir($this->tmp . '/config', 0777, true);

        $this->configState = $this->snapshotConfigState();
        $this->useConfig();
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();
        $this->restoreConfigState($this->configState);
        self::removeTree($this->tmp);
        @unlink(dirname(__DIR__) . '/runtime/logs/deploy/' . self::ENTRY_ID . '.log');
    }

    // ==================================================================
    // Payload & tujuan job
    // ==================================================================

    public function testWriteSendsParkedJobToOwningAgentWithoutPathsOrApp(): void
    {
        $server = $this->agent('vps-1');
        $handler = new ParkedOpsFakeHandler();
        $this->queueSuccessfulJob($handler);

        $this->ops($handler)->write($this->entry('vps-1'), '<h1>Halo</h1>');

        $call = $handler->call(0);
        $this->assertSame('POST', $call['method']);
        $this->assertSame('/jobs', $call['path']);

        $body = $handler->jsonBody(0);
        $this->assertSame('parked_nginx_write', $body['op'] ?? null);
        $this->assertSame(self::ENTRY_ID, $body['target'] ?? null);
        $this->assertSame('parkir.example.test', $body['domain'] ?? null);
        $this->assertSame('html', $body['parked_mode'] ?? null);
        $this->assertSame('<h1>Halo</h1>', $body['parked_html'] ?? null);
        $this->assertFalse($body['parked_ssl_active'] ?? true);
        $this->assertArrayNotHasKey('app', $body, 'op domain parkir tidak membawa dokumen app');
        $this->assertArrayNotHasKey('artifacts', $body);
        $this->assertArrayNotHasKey('path', $body, 'path filesystem tidak pernah dikirim');
        $this->assertStringNotContainsString('/srv/', $call['body'], 'tidak ada path host di payload');

        // Satu-satunya server yang dipanggil = pemilik entri.
        $this->assertSame($server['base_url'], $handler->hosts[0] ?? null);
    }

    public function testRedirectEntrySendsTargetAndCode(): void
    {
        $this->agent('vps-1');
        $handler = new ParkedOpsFakeHandler();
        $this->queueSuccessfulJob($handler);

        $this->ops($handler)->write($this->entry('vps-1', [
            'mode' => 'redirect',
            'redirect_to' => 'https://tujuan.example',
            'redirect_code' => 302,
        ]), null);

        $body = $handler->jsonBody(0);
        $this->assertSame('redirect', $body['parked_mode'] ?? null);
        $this->assertSame('https://tujuan.example', $body['parked_redirect_to'] ?? null);
        $this->assertSame(302, $body['parked_redirect_code'] ?? null);
        $this->assertSame('', $body['parked_html'] ?? null);
    }

    public function testRemoveAndRevokeUseNarrowPayloads(): void
    {
        $this->agent('vps-1');
        $handler = new ParkedOpsFakeHandler();
        $this->queueSuccessfulJob($handler);
        $this->queueSuccessfulJob($handler);

        $ops = $this->ops($handler);
        $ops->remove($this->entry('vps-1'));
        $ops->revokeSsl($this->entry('vps-1', ['ssl_status' => 'active']));

        $jobs = $handler->jobBodies();
        $this->assertCount(2, $jobs, 'satu job per aksi');

        $remove = $jobs[0];
        $this->assertSame('parked_nginx_remove', $remove['op'] ?? null);
        $this->assertSame(self::ENTRY_ID, $remove['target'] ?? null);
        // Kontrak hapus (satu sumber dengan agent): `{target, domain}` saja —
        // tanpa mode/redirect/HTML. Domain wajib ikut supaya worker agent bisa
        // menghapus vhost tanpa `ParkedJobPayload::entry()`.
        $this->assertSame(
            ['domain' => 'parkir.example.test', 'op' => 'parked_nginx_remove', 'target' => self::ENTRY_ID],
            $this->sortedKeys($remove),
            'payload hapus = target + domain tervalidasi (tanpa mode/redirect/HTML)'
        );
        $this->assertArrayNotHasKey('parked_html', $remove);
        $this->assertArrayNotHasKey('parked_mode', $remove);

        $revoke = $jobs[1];
        $this->assertSame('parked_ssl_revoke', $revoke['op'] ?? null);
        $this->assertSame(self::ENTRY_ID, $revoke['target'] ?? null);
        // Revoke = operasi sertifikat saja (vhost tidak disentuh agent), jadi
        // kontraknya sama sempit dengan hapus: `{target, domain}` — tanpa
        // mode/redirect/HTML. Menuntut metadata render hanya membuat revoke
        // gagal untuk entri yang domainnya tetap dikelola.
        $this->assertSame(
            ['domain' => 'parkir.example.test', 'op' => 'parked_ssl_revoke', 'target' => self::ENTRY_ID],
            $this->sortedKeys($revoke),
            'payload revoke = target + domain tervalidasi (tanpa mode/redirect/HTML)'
        );
        $this->assertArrayNotHasKey('parked_mode', $revoke);
        $this->assertArrayNotHasKey('parked_ssl_active', $revoke);
        $this->assertArrayNotHasKey('parked_html', $revoke);
    }

    /**
     * Revoke entri `redirect` **tidak** mengirim mode/target redirect: agent
     * tidak merender vhost saat revoke (regresi fase 5c), sehingga metadata itu
     * tidak relevan dan tidak boleh ikut payload.
     */
    public function testRevokeSendsNoRenderingMetadata(): void
    {
        $this->agent('vps-1');
        $handler = new ParkedOpsFakeHandler();
        $this->queueSuccessfulJob($handler);

        $this->ops($handler)->revokeSsl($this->entry('vps-1', [
            'mode' => 'redirect',
            'redirect_to' => 'https://tujuan.example',
            'redirect_code' => 301,
            'ssl_status' => 'active',
        ]));

        $body = $handler->jsonBody(0);
        $this->assertSame('parked_ssl_revoke', $body['op'] ?? null);
        $this->assertSame(
            ['domain' => 'parkir.example.test', 'op' => 'parked_ssl_revoke', 'target' => self::ENTRY_ID],
            $this->sortedKeys($body),
            'revoke tidak membawa mode/redirect/SSL-active'
        );
    }

    /**
     * Job SSL harus pergi ke server **pemilik entri**, bukan server lain yang
     * terdaftar di registry.
     */
    public function testSslIssueGoesToTheEntrysServerAndReturnsExpiry(): void
    {
        $this->agent('vps-1');
        $other = $this->agent('vps-2');
        $handler = new ParkedOpsFakeHandler();
        $this->queueSuccessfulJob($handler, [
            'status' => 'done',
            'message' => 'Sertifikat terbit & vhost SSL ditulis.',
            'result' => ['expires_at' => '2027-03-04T05:06:07+00:00'],
        ]);

        $expires = $this->ops($handler)->issueSsl($this->entry('vps-1'), '<h1>Halo</h1>');

        $this->assertSame('2027-03-04T05:06:07+00:00', $expires);
        $body = $handler->jsonBody(0);
        $this->assertSame('parked_ssl_issue', $body['op'] ?? null);
        $this->assertSame(self::ENTRY_ID, $body['target'] ?? null);
        $this->assertTrue($body['parked_ssl_active'] ?? false, 'op penerbitan memaksa vhost 443');

        $this->assertNotSame($other['base_url'], $handler->hosts[0] ?? null, 'server lain tidak boleh dipanggil');
        $this->assertSame('https://vps-1.internal.test:8443', $handler->hosts[0] ?? null);
    }

    // ==================================================================
    // Fail-fast (tanpa HTTP)
    // ==================================================================

    public function testMissingCapabilityRejectsBeforeHttp(): void
    {
        // Agen lama: capabilities sudah dilaporkan, tanpa op parked_*.
        $this->agent('vps-1', ['deploy', 'stop', 'start']);
        $handler = new ParkedOpsFakeHandler();

        try {
            $this->ops($handler)->write($this->entry('vps-1'), '<h1>Halo</h1>');
            $this->fail('op di luar capabilities wajib ditolak');
        } catch (AgentError $e) {
            $this->assertSame(AgentError::UNSUPPORTED, $e->reason);
            $this->assertStringContainsString('parked_nginx_write', $e->getMessage());
        }

        $this->assertSame(0, $handler->count(), 'agen versi lama tidak boleh menerima job ini');
    }

    public function testLegacyLocalEntryIsRejectedBeforeHttp(): void
    {
        $handler = new ParkedOpsFakeHandler();

        try {
            $this->ops($handler)->write($this->entry(ServerStore::LOCAL_ID), '<h1>Halo</h1>');
            $this->fail('entri legacy harus ditolak kebijakan');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('server lokal (legacy)', $e->getMessage());
        }

        $this->assertSame(0, $handler->count());
    }

    public function testUnknownServerIsRejectedBeforeHttp(): void
    {
        $handler = new ParkedOpsFakeHandler();

        try {
            $this->ops($handler)->remove($this->entry('tidak-ada'));
            $this->fail('server tak dikenal harus ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tidak ditemukan', $e->getMessage());
        }

        $this->assertSame(0, $handler->count());
    }

    public function testFailedJobSurfacesAgentMessage(): void
    {
        $this->agent('vps-1');
        $handler = new ParkedOpsFakeHandler();
        $handler
            ->reply(200, json_encode(['code' => 0, 'job_id' => 'job-park-1', 'log_offset' => 0]))
            ->reply(200, json_encode(['code' => 0, 'job' => [
                'status' => 'error',
                'error' => 'Config Nginx ditolak di server ini: emerg host not found',
            ]]))
            ->reply(200, '')
            ->reply(200, '');

        try {
            $this->ops($handler)->write($this->entry('vps-1'), '<h1>Halo</h1>');
            $this->fail('job error harus dilempar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('parked_nginx_write', $e->getMessage());
            $this->assertStringContainsString('host not found', $e->getMessage());
        }
    }

    // ==================================================================
    // Helper
    // ==================================================================

    private function ops(ParkedOpsFakeHandler $handler): AgentParkedOps
    {
        $servers = new ServerStore($this->db);
        ServerResolver::forgetMemo();

        return new AgentParkedOps(
            new ServerResolver($servers),
            function (array $server) use ($handler): AgentDeployer {
                $client = new AgentClient($server, $handler, 25, new TlsPinMaterializer($this->tmp . '/tls'));

                return new AgentDeployer(
                    $server,
                    $client,
                    30,
                    AgentDeployer::MIN_POLL_INTERVAL_MS,
                    static function (int $microseconds): void {
                        // tanpa tidur nyata di uji
                    }
                );
            }
        );
    }

    /**
     * @param array<string,mixed> $entryOverrides
     * @return array<string,mixed>
     */
    private function entry(string $serverId, array $entryOverrides = []): array
    {
        return array_merge([
            'id' => self::ENTRY_ID,
            'domain' => 'parkir.example.test',
            'mode' => 'html',
            'redirect_to' => null,
            'redirect_code' => 301,
            'server_id' => $serverId,
            'ssl_status' => 'disabled',
        ], $entryOverrides);
    }

    /**
     * Salinan array dengan kunci terurut — untuk `assertSame` bentuk payload
     * tanpa bergantung urutan kunci yang dirakit pemanggil.
     *
     * @param array<string,mixed> $value
     * @return array<string,mixed>
     */
    private function sortedKeys(array $value): array
    {
        ksort($value);

        return $value;
    }

    /**
     * @param array<int,string> $capabilities
     * @return array<string,mixed>
     */
    private function agent(string $id, array $capabilities = DeployWorkerLauncher::MODES): array
    {
        $server = (new ServerStore($this->db))->create([
            'id' => $id,
            'name' => $id,
            'kind' => 'agent',
            'enabled' => true,
            'domain' => $id . '.example.test',
            'base_url' => 'https://' . $id . '.internal.test:8443',
            'token' => self::TOKEN,
            'tls_cert_pem' => self::pem(),
            'status' => 'online',
            'capabilities' => $capabilities,
            'agent_version' => '0.1.0',
        ]);
        ServerResolver::forgetMemo();

        return $server;
    }

    /**
     * @param array<string,mixed> $job rekaman job final (`status`, `message`, `result`)
     */
    private function queueSuccessfulJob(ParkedOpsFakeHandler $handler, array $job = ['status' => 'done']): void
    {
        $handler
            ->reply(200, json_encode(['code' => 0, 'job_id' => 'job-park-ok', 'log_offset' => 0]))
            ->reply(200, json_encode(['code' => 0, 'job' => $job]))
            ->reply(200, '')
            ->reply(200, '');
    }

    private function useConfig(): void
    {
        Config::clear();
        file_put_contents($this->tmp . '/config/app.php', "<?php return [];\n");
        file_put_contents(
            $this->tmp . '/config/deploy.php',
            '<?php return ' . var_export([
                'sqlite_file' => $this->db,
                'deploy_timeout' => 30,
            ], true) . ';' . PHP_EOL
        );
        Config::load($this->tmp . '/config');
    }

    /** @return array<string,mixed> */
    private function snapshotConfigState(): array
    {
        $state = [];
        foreach (['config', 'configPath', 'loaded', 'flatCache'] as $name) {
            $prop = new ReflectionProperty(Config::class, $name);
            $prop->setAccessible(true);
            $state[$name] = $prop->getValue(null);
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

    private static function pem(): string
    {
        if (self::$pem !== null) {
            return self::$pem;
        }

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'agent.test'], $key, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $exported);

        return self::$pem = (string) $exported;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? self::removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}

/**
 * Handler Guzzle tiruan (tanpa jaringan): merekam method/path/body + host tujuan
 * dan melayani respons dari antrean.
 */
final class ParkedOpsFakeHandler
{
    /** @var array<int,array{method:string,path:string,body:string}> */
    public array $calls = [];

    /** @var array<int,string> host (skema + host + port) tiap panggilan */
    public array $hosts = [];

    /** @var list<GuzzleResponse|\Throwable> */
    private array $queue = [];

    public function reply(int $status, string $body = ''): self
    {
        $this->queue[] = new GuzzleResponse($status, ['Content-Type' => 'application/json'], $body);

        return $this;
    }

    public function count(): int
    {
        return count($this->calls);
    }

    /**
     * @return array{method:string,path:string,body:string}
     */
    public function call(int $index): array
    {
        if (!isset($this->calls[$index])) {
            throw new \LogicException("panggilan HTTP #{$index} tidak ada (total {$this->count()})");
        }

        return $this->calls[$index];
    }

    /**
     * Body setiap panggilan `POST /jobs` (satu per job), tanpa panggilan
     * polling (`GET /jobs/{id}`, `GET /jobs/{id}/log`).
     *
     * @return array<int,array<string,mixed>>
     */
    public function jobBodies(): array
    {
        $bodies = [];
        foreach ($this->calls as $index => $call) {
            if ($call['method'] !== 'POST' || $call['path'] !== '/jobs') {
                continue;
            }
            $bodies[] = $this->jsonBody($index);
        }

        return $bodies;
    }

    /** @return array<string,mixed> */
    public function jsonBody(int $index): array
    {
        $decoded = json_decode($this->call($index)['body'], true);

        return is_array($decoded) ? $decoded : [];
    }

    public function __invoke(object $request, array $options): mixed
    {
        /** @var \Psr\Http\Message\RequestInterface $request */
        $uri = $request->getUri();
        $this->calls[] = [
            'method' => $request->getMethod(),
            'path' => $uri->getPath(),
            'body' => (string) $request->getBody(),
        ];
        $this->hosts[] = $uri->getScheme() . '://' . $uri->getHost() . ($uri->getPort() !== null ? ':' . $uri->getPort() : '');

        if ($this->queue === []) {
            throw new \RuntimeException('ParkedOpsFakeHandler: antrean respons habis');
        }

        $next = array_shift($this->queue);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return Create::promiseFor($next);
    }
}
