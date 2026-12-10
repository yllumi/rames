<?php
declare(strict_types=1);

namespace Tests;

use app\library\Agent\AgentArtifactPackager;
use app\library\Agent\AgentClient;
use app\library\Agent\TlsPinMaterializer;
use app\library\Relocate\ClaimService;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Handler Guzzle tiruan (tanpa jaringan): merekam method/path/body dan melayani
 * respons dari antrean. Deklarasi di berkas uji ini agar tetap ter-autoload saat
 * dijalankan dengan `--filter`.
 */
final class ClaimServiceHandler
{
    /** @var array<int,array{method:string,path:string,body:string}> */
    public array $calls = [];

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

    /** @return array{method:string,path:string,body:string} */
    public function call(int $index): array
    {
        if (!isset($this->calls[$index])) {
            throw new RuntimeException("panggilan HTTP #{$index} tidak ada (total {$this->count()})");
        }

        return $this->calls[$index];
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
        $this->calls[] = [
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
            'body' => (string) $request->getBody(),
        ];

        if ($this->queue === []) {
            throw new RuntimeException('ClaimServiceHandler: antrean respons habis');
        }

        $next = array_shift($this->queue);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return Create::promiseFor($next);
    }
}

/**
 * `ClaimService` (fase 3 relokasi) — memindahkan record app lokal ke server
 * `kind=agent` tanpa men-deploy ulang (job `adopt`).
 *
 * Kontrak yang dikunci:
 *  1. preflight fail-fast : server tak dikenal / bukan agent / nonaktif /
 *     base_url cacat ⇒ `InvalidArgumentException` tanpa efek samping;
 *  2. capability `adopt` **fail-closed**: capabilities kosong/tanpa `adopt` ⇒
 *     ditolak dengan pesan "perbarui agen";
 *  3. `origin=folder`/`origin=imported` & app yang sudah di server lain ⇒
 *     `skipped` (alasan jelas), tanpa HTTP;
 *  4. `--dry-run` hanya rencana: tanpa tulis store, tanpa HTTP;
 *  5. jalur sukses: `server_id` diset, job `adopt` membawa dokumen app penuh
 *     (tanpa compose; deploy key lewat `artifacts` bila ada), state agen ditarik
 *     & diterapkan (status/containers/deploy_history/SSL + `host_ports` turunan);
 *  6. gagal per app ⇒ `server_id` dikembalikan, app itu masuk `failed`, app
 *     berikutnya tetap diproses (app sukses tidak di-rollback).
 *
 * Seluruh state di `/tmp`; HTTP = handler tiruan (tanpa jaringan/Docker nyata).
 */
class ClaimServiceTest extends TestCase
{
    private const APP_ID = 'a1b2c3d4e5f60718';

    private string $tmp = '';

    private string $db = '';

    private AppStore $apps;

    private ServerStore $servers;

    private ClaimServiceHandler $handler;

    private static ?string $pem = null;

    protected function setUp(): void
    {
        SqliteDatabase::reset();

        $this->tmp = sys_get_temp_dir() . '/rames_claim_' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/apps', 0777, true);
        mkdir($this->tmp . '/keys', 0777, true);
        mkdir($this->tmp . '/database/keys', 0777, true);

        $this->db = $this->tmp . '/rames.sqlite';
        $this->apps = new AppStore($this->db);
        $this->servers = new ServerStore($this->db);
        $this->handler = new ClaimServiceHandler();
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        self::removeTree($this->tmp);
        self::$pem = null;
    }

    public function testClaimMovesAppToAgentAndCopiesExecutionState(): void
    {
        $server = $this->agent();
        $this->localApp();

        $this->queueSuccessfulAdopt();

        $summary = $this->service($server)->claim(['server_id' => (string) $server['id']]);

        $this->assertSame([], $summary['failed'], json_encode($summary['failed']));
        $this->assertCount(1, $summary['claimed']);
        $this->assertSame(self::APP_ID, $summary['claimed'][0]['app']);
        $this->assertSame('running', $summary['claimed'][0]['status']);
        $this->assertSame(1, $summary['claimed'][0]['containers']);

        // Job dikirim dengan dokumen app penuh & server_id target; tanpa compose.
        $post = $this->handler->call(0);
        $this->assertSame('/jobs', $post['path']);
        $body = $this->handler->jsonBody(0);
        $this->assertSame('adopt', $body['op']);
        $this->assertSame(self::APP_ID, $body['app']['id']);
        $this->assertSame((string) $server['id'], $body['app']['server_id']);
        $this->assertSame(['APP_ENV' => 'prod'], $body['app']['env']);
        $this->assertArrayNotHasKey('artifacts', $body, 'tanpa deploy key tidak ada artefak yang dikirim');

        // State eksekusi agen diterapkan ke store control plane.
        $stored = $this->apps->find(self::APP_ID);
        $this->assertNotNull($stored);
        $this->assertSame((string) $server['id'], $stored['server_id']);
        $this->assertSame('running', $stored['status']);
        $this->assertSame('web', $stored['containers'][0]['service_name']);
        $this->assertSame([['status' => 'success']], $stored['deploy_history']);
        $this->assertSame('active', $stored['ssl_status']);
        $this->assertSame(
            [['service' => 'web', 'container' => 80, 'host' => 8080]],
            $stored['host_ports'],
            'host_ports diisi dari port yang benar-benar di-publish (metadata app lokal lama kosong)'
        );
        $this->assertNull($stored['stage']);
        $this->assertStringContainsString('diadopsi', (string) $stored['message']);

        // Satu-satunya panggilan HTTP: job + polling + tarik state (tanpa deploy).
        $this->assertSame(5, $this->handler->count());
        $this->assertSame('/apps/' . self::APP_ID, $this->handler->call(4)['path']);
    }

    public function testDryRunPlansWithoutWritingOrHttp(): void
    {
        $server = $this->agent();
        $this->localApp();

        $summary = $this->service($server)->claim([
            'server_id' => (string) $server['id'],
            'dry_run' => true,
        ]);

        $this->assertTrue($summary['dry_run']);
        $this->assertCount(1, $summary['claimed']);
        $this->assertSame(self::APP_ID, $summary['claimed'][0]['app']);
        $this->assertSame([], $summary['failed']);
        $this->assertSame(0, $this->handler->count(), 'dry-run tidak boleh memanggil agent');
        $this->assertSame(ServerStore::LOCAL_ID, $this->apps->find(self::APP_ID)['server_id'], 'dry-run tidak menulis');
    }

    public function testRejectsNonAgentServer(): void
    {
        $local = $this->servers->create(['id' => 'local-x', 'name' => 'srv-lokal', 'kind' => 'local', 'enabled' => true]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('bukan server agent');

        $this->service($local)->claim(['server_id' => 'local-x']);
    }

    public function testRejectsUnknownDisabledAndMalformedServer(): void
    {
        $cases = [];

        try {
            $this->service(null)->claim(['server_id' => 'tidak-ada']);
            $this->fail('server tak dikenal harus ditolak');
        } catch (InvalidArgumentException $e) {
            $cases[] = $e->getMessage();
        }

        $disabled = $this->servers->create([
            'id' => 'srv-off',
            'name' => 'srv-off',
            'kind' => 'agent',
            'enabled' => false,
            'base_url' => 'https://off.test:8443',
            'token' => 'agt_x',
            'tls_cert_pem' => self::pem(),
        ]);
        try {
            $this->service(null)->claim(['server_id' => 'srv-off']);
            $this->fail('server nonaktif harus ditolak');
        } catch (InvalidArgumentException $e) {
            $cases[] = $e->getMessage();
        }

        $bad = $this->servers->create([
            'id' => 'srv-bad',
            'name' => 'srv-bad',
            'kind' => 'agent',
            'enabled' => true,
            'base_url' => 'http://bukan-https.test',
            'token' => 'agt_x',
            'tls_cert_pem' => self::pem(),
        ]);
        try {
            $this->service(null)->claim(['server_id' => 'srv-bad']);
            $this->fail('base_url non-https harus ditolak');
        } catch (InvalidArgumentException $e) {
            $cases[] = $e->getMessage();
        }

        $this->assertStringContainsString('tidak dikenal', $cases[0]);
        $this->assertStringContainsString('dinonaktifkan', $cases[1]);
        $this->assertStringContainsString('Konfigurasi server tidak valid', $cases[2]);
    }

    public function testRequiresReportedAdoptCapabilityFailClosed(): void
    {
        $this->localApp();

        $withoutAdopt = $this->agent(['id' => 'srv-a1', 'name' => 'srv-a1', 'capabilities' => ['deploy']]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/adopt/');
        $this->service($withoutAdopt)->claim(['server_id' => 'srv-a1']);
    }

    public function testEmptyCapabilitiesAreRejectedFailClosed(): void
    {
        $this->localApp();
        $server = $this->agent(['id' => 'srv-a2', 'name' => 'srv-a2', 'capabilities' => []]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/belum melaporkan.*adopt/s');

        $this->service($server)->claim(['server_id' => 'srv-a2']);
    }

    public function testFolderAndImportedAppsAreSkipped(): void
    {
        $server = $this->agent();
        $this->apps->create([
            'id' => 'folder-1',
            'name' => 'folder-app',
            'origin' => 'folder',
            'server_id' => 'local',
        ]);
        $this->apps->create([
            'id' => 'imported-1',
            'name' => 'imported-app',
            'origin' => 'imported',
            'server_id' => 'local',
        ]);

        $summary = $this->service($server)->claim(['server_id' => (string) $server['id']]);

        $this->assertSame([], $summary['claimed']);
        $this->assertSame([], $summary['failed']);
        $this->assertCount(2, $summary['skipped']);
        $this->assertStringContainsString('folder', strtolower((string) $summary['skipped'][0]['reason']));
        $this->assertStringContainsString('impor', strtolower((string) $summary['skipped'][1]['reason']));
        $this->assertSame(0, $this->handler->count(), 'app yang ditolak preflight tidak boleh memanggil agent');
    }

    public function testAppAlreadyOnAnotherServerIsSkipped(): void
    {
        $server = $this->agent();
        $this->apps->create(['id' => 'remote-1', 'name' => 'remote-app', 'server_id' => 'srv-lain']);

        $summary = $this->service($server)->claim([
            'server_id' => (string) $server['id'],
            'app_id' => 'remote-1',
        ]);

        $this->assertSame([], $summary['claimed']);
        $this->assertCount(1, $summary['skipped']);
        $this->assertStringContainsString('server lain', (string) $summary['skipped'][0]['reason']);
        $this->assertSame(0, $this->handler->count());
    }

    public function testUnknownAppIsReportedAsFailedWithoutHttp(): void
    {
        $server = $this->agent();

        $summary = $this->service($server)->claim([
            'server_id' => (string) $server['id'],
            'app_id' => 'tidak-ada',
        ]);

        $this->assertSame([], $summary['claimed']);
        $this->assertCount(1, $summary['failed']);
        $this->assertSame('tidak-ada', $summary['failed'][0]['app']);
        $this->assertStringContainsString('tidak ditemukan', (string) $summary['failed'][0]['error']);
        $this->assertSame(0, $this->handler->count());
    }

    public function testFailureRevertsServerIdAndContinuesWithNextApp(): void
    {
        $server = $this->agent();
        $first = $this->apps->create(['id' => 'app-gagal', 'name' => 'gagal', 'server_id' => 'local']);
        $second = $this->apps->create(['id' => 'app-ok', 'name' => 'demo', 'server_id' => 'local']);

        // App pertama: agent menolak job (500).
        $this->handler->reply(500, json_encode(['code' => 1, 'reason' => 'unsupported', 'error' => 'Op tidak didukung agent ini.']));
        // App kedua: sukses penuh.
        $this->queueSuccessfulAdopt('job-2');

        $summary = $this->service($server)->claim(['server_id' => (string) $server['id']]);

        $this->assertCount(1, $summary['failed']);
        $this->assertSame('app-gagal', $summary['failed'][0]['app']);
        $this->assertCount(1, $summary['claimed']);
        $this->assertSame('app-ok', $summary['claimed'][0]['app']);

        $this->assertSame(ServerStore::LOCAL_ID, $this->apps->find('app-gagal')['server_id'], 'server_id app gagal dikembalikan');
        $this->assertSame((string) $server['id'], $this->apps->find('app-ok')['server_id'], 'app sukses tidak di-rollback');
        $this->assertNotSame('', (string) $first['name']);
        $this->assertNotSame('', (string) $second['name']);
    }

    /**
     * T-1: job `adopt` sukses tetapi tarik state gagal (dua percobaan) ⇒
     * `server_id` **tetap** server target (proyeksi/env/key sudah ada di sana),
     * app masuk `claimed` dengan `warning`, status `unknown`/stage `claimed`.
     */
    public function testPullFailureAfterSuccessfulAdoptKeepsServerIdAndWarns(): void
    {
        $server = $this->agent();
        $this->localApp();

        $this->handler->reply(200, json_encode(['code' => 0, 'job_id' => 'job-pull-fail', 'op' => 'adopt', 'log_offset' => 0]));
        $this->handler->reply(200, json_encode([
            'code' => 0,
            'job' => ['id' => 'job-pull-fail', 'status' => 'done', 'message' => 'App diadopsi; 1 container berjalan.'],
        ]));
        $this->handler->reply(200, '');
        $this->handler->reply(200, '');
        // Dua percobaan tarik state (`AgentJobRunner::mergeExecutionState` pola).
        $this->handler->reply(502, json_encode(['code' => 1, 'error' => 'agent sibuk', 'reason' => 'server_error']));
        $this->handler->reply(502, json_encode(['code' => 1, 'error' => 'agent sibuk', 'reason' => 'server_error']));

        $summary = $this->service($server)->claim(['server_id' => (string) $server['id']]);

        $this->assertSame([], $summary['failed'], 'pull state best-effort tidak boleh menjadi failed');
        $this->assertCount(1, $summary['claimed']);
        $claimed = $summary['claimed'][0];
        $this->assertSame(self::APP_ID, $claimed['app']);
        $this->assertSame('unknown', $claimed['status']);
        $this->assertNotSame('', (string) ($claimed['warning'] ?? ''), 'warning wajib dilaporkan ke pemanggil');
        $this->assertStringContainsString('Refresh/Test connection', (string) $claimed['warning']);

        $stored = $this->apps->find(self::APP_ID);
        $this->assertSame((string) $server['id'], $stored['server_id'], 'server_id TIDAK boleh di-revert saat job sukses');
        $this->assertSame('unknown', $stored['status']);
        $this->assertSame('claimed', $stored['stage']);
        $this->assertStringContainsString('belum tersalin', (string) $stored['message']);
        $this->assertNull($stored['error']);

        // 6 panggilan: job + polling + 1×log sisa + 2× tarik state (retry).
        $this->assertSame(6, $this->handler->count());
    }

    /** Satu kegagalan tarik state yang sementara diselamatkan percobaan ulang. */
    public function testPullRetrySucceedsAfterTransientFailure(): void
    {
        $server = $this->agent();
        $this->localApp();

        $this->handler->reply(200, json_encode(['code' => 0, 'job_id' => 'job-retry', 'op' => 'adopt', 'log_offset' => 0]));
        $this->handler->reply(200, json_encode([
            'code' => 0,
            'job' => ['id' => 'job-retry', 'status' => 'done', 'message' => 'App diadopsi; 1 container berjalan.'],
        ]));
        $this->handler->reply(200, '');
        $this->handler->reply(200, '');
        $this->handler->reply(500, json_encode(['code' => 1, 'error' => 'sementara', 'reason' => 'server_error']));
        $this->handler->reply(200, json_encode([
            'code' => 0,
            'app' => [
                'id' => self::APP_ID,
                'status' => 'running',
                'stage' => null,
                'message' => 'App diadopsi; 1 container berjalan.',
                'containers' => [[
                    'service_name' => 'web',
                    'container_name' => 'demo-web-1',
                    'internal_port' => 80,
                    'host_port' => 8080,
                    'ports' => [['host' => 8080, 'container' => 80]],
                    'status' => 'running',
                ]],
                'deploy_history' => [['status' => 'success']],
                'ssl_status' => 'active',
            ],
        ]));

        $summary = $this->service($server)->claim(['server_id' => (string) $server['id']]);

        $this->assertSame([], $summary['failed']);
        $this->assertSame('running', $summary['claimed'][0]['status']);
        $this->assertSame('', (string) ($summary['claimed'][0]['warning'] ?? ''));
        $this->assertSame((string) $server['id'], $this->apps->find(self::APP_ID)['server_id']);
        $this->assertSame('running', $this->apps->find(self::APP_ID)['status']);
    }

    /** `host_ports` yang sudah ada di control plane tidak ditimpa hasil turunan. */
    public function testExistingHostPortsAreNotOverwritten(): void
    {
        $server = $this->agent();
        $legacy = [['service' => 'legacy', 'container' => 3000, 'host' => 19000]];
        $this->localApp(['host_ports' => $legacy]);

        $this->queueSuccessfulAdopt();

        $summary = $this->service($server)->claim(['server_id' => (string) $server['id']]);
        $this->assertSame([], $summary['failed'], json_encode($summary['failed']));

        $this->assertSame($legacy, $this->apps->find(self::APP_ID)['host_ports'], 'metadata host_ports control plane menang');
    }

    public function testDeployKeyIsSentAsSoleArtifact(): void
    {
        $server = $this->agent();
        $pem = "-----BEGIN OPENSSH PRIVATE KEY-----\ncmFoYXNpYS1rZXk=\n-----END OPENSSH PRIVATE KEY-----\n";
        file_put_contents($this->tmp . '/database/keys/demo', $pem);

        $this->apps->create([
            'id' => self::APP_ID,
            'name' => 'demo',
            'server_id' => 'local',
            'source' => 'git',
            'repo_url' => 'git@example.test:demo.git',
            'auth_method' => 'ssh',
            'ssh_key' => 'keys/demo',
            'env' => [],
        ]);

        $this->queueSuccessfulAdopt();

        $summary = $this->service($server)->claim(['server_id' => (string) $server['id']]);
        $this->assertSame([], $summary['failed'], json_encode($summary['failed']));

        $body = $this->handler->jsonBody(0);
        $this->assertSame(['ssh_key'], array_keys((array) ($body['artifacts'] ?? [])));
        $this->assertSame($pem, $body['artifacts']['ssh_key']);
    }

    // ==================================================================
    // Helper
    // ==================================================================

    /** Antrean respons sukses satu app: job → status done → log → log → app doc. */
    private function queueSuccessfulAdopt(string $jobId = 'job-1'): void
    {
        $this->handler->reply(200, json_encode(['code' => 0, 'job_id' => $jobId, 'op' => 'adopt', 'log_offset' => 0]));
        $this->handler->reply(200, json_encode([
            'code' => 0,
            'job' => [
                'id' => $jobId,
                'status' => 'done',
                'stage' => null,
                'message' => 'App diadopsi; 1 container berjalan.',
            ],
        ]));
        $this->handler->reply(200, '');
        $this->handler->reply(200, '');
        $this->handler->reply(200, json_encode([
            'code' => 0,
            'app' => [
                'id' => self::APP_ID,
                'server_id' => 'local',
                'status' => 'running',
                'stage' => null,
                'message' => 'App diadopsi; 1 container berjalan.',
                'containers' => [[
                    'service_name' => 'web',
                    'container_name' => 'demo-web-1',
                    'image' => 'nginx:alpine',
                    'internal_port' => 80,
                    'host_port' => 8080,
                    'ports' => [['host' => 8080, 'container' => 80]],
                    'status' => 'running',
                ]],
                'deploy_history' => [['status' => 'success']],
                'ssl_status' => 'active',
            ],
        ]));
    }

    private function service(?array $server): ClaimService
    {
        $serverRow = $server ?? $this->servers->find('srv-a');
        $client = $serverRow !== null && strtolower((string) ($serverRow['kind'] ?? '')) === 'agent'
            ? new AgentClient($serverRow, $this->handler, 25, new TlsPinMaterializer($this->tmp . '/agent-tls'))
            : null;

        return new ClaimService(
            $this->apps,
            $this->servers,
            $client,
            new AgentArtifactPackager($this->tmp . '/apps', $this->tmp . '/keys', $this->tmp . '/database')
        );
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function agent(array $overrides = []): array
    {
        return $this->servers->create(array_merge([
            'id' => 'srv-a',
            'name' => 'srv-a',
            'kind' => 'agent',
            'enabled' => true,
            'base_url' => 'https://srv-a.test:8443',
            'token' => 'agt_uji_claim_123',
            'tls_cert_pem' => self::pem(),
            'capabilities' => ['deploy', 'adopt'],
            'agent_version' => '0.1.0',
            'min_control_plane_version' => '0.1.0',
        ], $overrides));
    }

    /**
     * @return array<string,mixed>
     */
    private function localApp(array $overrides = []): array
    {
        return $this->apps->create(array_merge([
            'id' => self::APP_ID,
            'name' => 'demo',
            'server_id' => 'local',
            'source' => 'compose',
            'compose_files' => ['docker-compose.yml'],
            'env' => ['APP_ENV' => 'prod'],
            'status' => 'running',
            'containers' => [],
            'deploy_history' => [],
        ], $overrides));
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
