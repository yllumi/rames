<?php
declare(strict_types=1);

namespace Tests;

use app\library\Deploy\ServerResolver;
use app\library\Domain\ParkedDomainContent;
use app\library\Domain\ParkedDomainManager;
use app\library\Domain\ParkedTargetPolicy;
use app\library\Domain\ParkedVhostOps;
use app\library\Storage\AppStore;
use app\library\Storage\ParkedDomainStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\StoreDbFiles;

// Helper webman (`base_path()`, `config()`, `app_subdomain_of()`) tidak dimuat
// di luar runtime webman: definisikan konstanta + fungsi (pola SubdomainTest).
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}
if (!function_exists('app_subdomain_of')) {
    require_once dirname(__DIR__) . '/app/functions.php';
}

/**
 * Transport aksi tulis **palsu** (menggantikan job agent): mencatat setiap
 * panggilan, tanpa HTTP/Docker/Nginx/certbot.
 */
final class ParkedFakeHost implements ParkedVhostOps
{
    public const OP_WRITE = 'write';
    public const OP_REMOVE = 'remove';
    public const OP_ISSUE = 'issue';
    public const OP_REVOKE = 'revoke';

    /** @var array<int,array{op:string,domain:string,html:?string,ssl_status:string}> */
    public array $calls = [];

    /** Galat yang dilempar per op (simulasi agent gagal). */
    public ?RuntimeException $writeError = null;

    public ?RuntimeException $removeError = null;

    public ?RuntimeException $issueError = null;

    public ?RuntimeException $revokeError = null;

    public ?string $expiry = '2027-01-01T00:00:00+00:00';

    public function write(array $entry, ?string $html): void
    {
        $this->record(self::OP_WRITE, $entry, $html);
        if ($this->writeError !== null) {
            throw $this->writeError;
        }
    }

    public function remove(array $entry): void
    {
        $this->record(self::OP_REMOVE, $entry, null);
        if ($this->removeError !== null) {
            throw $this->removeError;
        }
    }

    public function issueSsl(array $entry, ?string $html = null): ?string
    {
        $this->record(self::OP_ISSUE, $entry, $html);
        if ($this->issueError !== null) {
            throw $this->issueError;
        }

        return $this->expiry;
    }

    public function revokeSsl(array $entry): void
    {
        $this->record(self::OP_REVOKE, $entry, null);
        if ($this->revokeError !== null) {
            throw $this->revokeError;
        }
    }

    /**
     * @return array<int,array{op:string,domain:string,html:?string,ssl_status:string}>
     */
    public function ops(string $op): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => $call['op'] === $op));
    }

    /**
     * @param array<string,mixed> $entry
     */
    private function record(string $op, array $entry, ?string $html): void
    {
        $this->calls[] = [
            'op' => $op,
            'domain' => strtolower((string) ($entry['domain'] ?? '')),
            'html' => $html,
            'ssl_status' => (string) ($entry['ssl_status'] ?? ''),
        ];
    }
}

/**
 * Test orkestrasi domain parking (fase 5c): create/update/delete **di server
 * agent** dengan rollback transaksional, plus gerbang kebijakan penempatan.
 *
 * Yang dikunci:
 *  - registrasi wajib `server_id` server `kind=agent` (kosong/local/non-agent
 *    ditolak **tanpa** efek samping);
 *  - aksi tulis untuk entri legacy `server_id='local'` ditolak, sedangkan hapus
 *    record tetap boleh (tanpa menyentuh host mana pun);
 *  - kegagalan di server agent memicu rollback penuh (store + konten + vhost);
 *  - entri agent tetap berfungsi normal (write/remove/revoke lewat transport).
 *
 * Semua data di direktori/berkas temp — `database/`, `apps/`, `nginx-status/`
 * nyata tidak disentuh dan tidak ada HTTP/Docker/Nginx/certbot.
 */
class ParkedDomainManagerTest extends TestCase
{
    private const AGENT = 'vps-1';

    private string $base;
    private string $db;
    private ParkedDomainContent $content;
    private ParkedDomainStore $store;
    private AppStore $apps;
    private ServerStore $servers;
    private ParkedFakeHost $host;
    private ParkedDomainManager $manager;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/rames-parked-manager-' . bin2hex(random_bytes(4));
        $this->db = $this->base . '/rames.sqlite';
        mkdir($this->base . '/parked', 0775, true);

        SqliteDatabase::reset();
        ServerResolver::forgetMemo();

        $this->content = new ParkedDomainContent($this->base . '/parked');
        $this->store = new ParkedDomainStore($this->db);
        $this->apps = new AppStore($this->db);
        $this->servers = new ServerStore($this->db);
        $this->servers->create([
            'id' => self::AGENT,
            'name' => 'VPS Satu',
            'kind' => 'agent',
            'enabled' => true,
            'status' => 'online',
            'domain' => 'vps-1.example.test',
        ]);
        ServerResolver::forgetMemo();

        $this->host = new ParkedFakeHost();
        $this->manager = $this->managerWith($this->host);
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();
        StoreDbFiles::remove($this->db);
        self::rmTree($this->base);
    }

    // ==================================================================
    // CREATE
    // ==================================================================

    public function testCreateHtmlWritesEntryContentAndVhostOnAgent(): void
    {
        $result = $this->manager->create([
            'domain' => 'Parked.Example.COM.',
            'mode' => 'html',
            'html' => '<h1>Halo</h1>',
            'server_id' => self::AGENT,
        ], 'user-1');

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertTrue($result['reloaded']);
        $this->assertFalse($result['rolled_back']);
        $this->assertCount(1, $result['created']);

        $entry = $result['created'][0];
        $id = (string) $entry['id'];
        $this->assertSame('parked.example.com', $entry['domain']);
        $this->assertSame('html', $entry['mode']);
        $this->assertSame(self::AGENT, $entry['server_id'], 'target agent disimpan apa adanya');
        $this->assertSame('user-1', $entry['created_by']);

        $stored = $this->store->find($id);
        $this->assertNotNull($stored);
        $this->assertSame(self::AGENT, $stored['server_id']);
        $this->assertSame('<h1>Halo</h1>', $this->content->read($id), 'salinan konten untuk form edit');

        $writes = $this->host->ops(ParkedFakeHost::OP_WRITE);
        $this->assertCount(1, $writes);
        $this->assertSame('parked.example.com', $writes[0]['domain']);
        $this->assertSame('<h1>Halo</h1>', $writes[0]['html']);
        $this->assertSame('disabled', $writes[0]['ssl_status']);
    }

    public function testCreateRedirectSendsNoHtmlToAgent(): void
    {
        $result = $this->manager->create([
            'domain' => 'lama.example.com',
            'mode' => 'redirect',
            'redirect_to' => 'https://baru.example.com',
            'redirect_code' => '302',
            'html' => '<p>diabaikan</p>',
            'server_id' => self::AGENT,
        ]);

        $this->assertTrue($result['ok'], $result['error']);

        $entry = $result['created'][0];
        $id = (string) $entry['id'];
        $this->assertSame('redirect', $entry['mode']);
        $this->assertSame('https://baru.example.com', $entry['redirect_to']);
        $this->assertSame(302, $entry['redirect_code']);
        $this->assertNull($this->content->read($id), 'mode redirect tidak menulis berkas konten');

        $writes = $this->host->ops(ParkedFakeHost::OP_WRITE);
        $this->assertCount(1, $writes);
        $this->assertNull($writes[0]['html'], 'mode redirect tidak mengirim konten');
    }

    public function testCreateAddWwwPushesBothEntriesToAgent(): void
    {
        $result = $this->manager->create([
            'domain' => 'parked.example.com',
            'mode' => 'html',
            'html' => '<h1>Halo www</h1>',
            'add_www' => '1',
            'server_id' => self::AGENT,
        ]);

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertCount(2, $result['created']);
        $this->assertSame(2, count($this->store->all()));

        $domains = array_map(static fn (array $row): string => (string) $row['domain'], $this->store->all());
        sort($domains);
        $this->assertSame(['parked.example.com', 'www.parked.example.com'], $domains);

        $pushed = array_map(static fn (array $call): string => $call['domain'], $this->host->ops(ParkedFakeHost::OP_WRITE));
        sort($pushed);
        $this->assertSame(['parked.example.com', 'www.parked.example.com'], $pushed);

        foreach ($result['created'] as $entry) {
            $this->assertSame('<h1>Halo www</h1>', $this->content->read((string) $entry['id']));
            $this->assertSame(self::AGENT, $entry['server_id']);
        }
        $this->assertNotSame(
            (string) $result['created'][0]['id'],
            (string) $result['created'][1]['id'],
            'www = entri terpisah, bukan entri yang sama'
        );
    }

    public function testCreateStoresDisabledSslStateForHtmlAndRedirect(): void
    {
        $html = $this->manager->create([
            'domain' => 'parked.example.com',
            'mode' => 'html',
            'html' => '<h1>Halo</h1>',
            'server_id' => self::AGENT,
        ]);
        $this->assertTrue($html['ok'], $html['error']);

        $redirect = $this->manager->create([
            'domain' => 'redirect.example.com',
            'mode' => 'redirect',
            'redirect_to' => 'https://tujuan.example',
            'server_id' => self::AGENT,
        ]);
        $this->assertTrue($redirect['ok'], $redirect['error']);

        foreach ([$html['created'][0], $redirect['created'][0]] as $entry) {
            $this->assertSame('disabled', $entry['ssl_status']);
            foreach (['ssl_stage', 'ssl_message', 'ssl_error', 'ssl_expires_at'] as $key) {
                $this->assertArrayHasKey($key, $entry);
                $this->assertNull($entry[$key], $key . ' harus null sejak create');
            }

            $stored = $this->store->find((string) $entry['id']);
            $this->assertNotNull($stored);
            $this->assertSame('disabled', $stored['ssl_status']);
            foreach (['ssl_stage', 'ssl_message', 'ssl_error', 'ssl_expires_at'] as $key) {
                $this->assertArrayHasKey($key, $stored);
                $this->assertNull($stored[$key]);
            }
        }
    }

    public function testCreateVhostFailureRollsBackStoreContentAndHost(): void
    {
        $this->host->writeError = new RuntimeException('agent menolak config: emerg host not found');

        $result = $this->manager->create([
            'domain' => 'parked.example.com',
            'mode' => 'html',
            'html' => '<h1>Halo</h1>',
            'server_id' => self::AGENT,
        ]);

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['reloaded']);
        $this->assertStringContainsString('host not found', $result['error']);
        $this->assertSame([], $result['created']);
        $this->assertSame([], $this->store->all(), 'entri harus dibatalkan');
        $this->assertSame([], glob($this->base . '/parked/pd_*') ?: [], 'konten harus dibatalkan');
        $this->assertCount(
            1,
            $this->host->ops(ParkedFakeHost::OP_REMOVE),
            'rollback membersihkan vhost yang sempat ditulis di agent'
        );
    }

    public function testCreateDuplicateDomainHasNoSideEffects(): void
    {
        $first = $this->manager->create([
            'domain' => 'parked.example.com',
            'mode' => 'html',
            'html' => '<h1>Halo</h1>',
            'server_id' => self::AGENT,
        ]);
        $this->assertTrue($first['ok'], $first['error']);
        $hostCalls = $this->host->calls;

        $second = $this->manager->create([
            'domain' => 'PARKED.example.com',
            'mode' => 'html',
            'html' => '<h1>Lain</h1>',
            'server_id' => self::AGENT,
        ]);

        $this->assertFalse($second['ok']);
        $this->assertStringContainsString('sudah terparkir', $second['error']);
        $this->assertSame($hostCalls, $this->host->calls, 'permintaan ditolak tidak boleh menyentuh agent');
        $this->assertCount(1, $this->store->all());
    }

    public function testCreateInvalidInputHasNoSideEffects(): void
    {
        $cases = [
            ['domain' => 'bukan domain', 'mode' => 'html', 'html' => '<p>x</p>'],
            ['domain' => 'parked.example.com', 'mode' => '', 'html' => '<p>x</p>'],
            ['domain' => 'parked.example.com', 'mode' => 'html', 'html' => '   '],
            ['domain' => 'parked.example.com', 'mode' => 'redirect', 'redirect_to' => 'javascript:alert(1)'],
            [
                'domain' => 'parked.example.com',
                'mode' => 'redirect',
                'redirect_to' => 'https://ok.example',
                'redirect_code' => 308,
            ],
        ];

        foreach ($cases as $input) {
            $result = $this->manager->create($input + ['server_id' => self::AGENT]);
            $this->assertFalse($result['ok'], 'input harus ditolak: ' . json_encode($input));
            $this->assertNotSame('', $result['error']);
        }

        $this->assertSame([], $this->host->calls);
        $this->assertSame([], $this->store->all());
        $this->assertDirectoryDoesNotExist($this->base . '/parked/pd_');
    }

    /**
     * Target registrasi wajib server agent: `server_id` kosong, `local`, server
     * non-agent, dan server tak dikenal ditolak **sebelum** efek samping.
     */
    public function testCreateRequiresAgentServerTarget(): void
    {
        $this->insertServer('lokal-lain', 'local');
        $this->insertServer('lampau', 'legacy');

        $cases = [
            'kosong' => '',
            'local' => ServerStore::LOCAL_ID,
            'non-agent' => 'lampau',
            'tidak dikenal' => 'tidak-ada',
        ];

        foreach ($cases as $label => $serverId) {
            $result = $this->manager->create([
                'domain' => 'parked.example.com',
                'mode' => 'html',
                'html' => '<p>x</p>',
                'server_id' => $serverId,
            ]);

            $this->assertFalse($result['ok'], 'server_id ' . $label . ' harus ditolak');
            $this->assertNotSame('', $result['error']);
            $this->assertSame([], $result['created']);
        }

        // Pesan untuk target kosong menyebut cara memperbaikinya.
        $empty = $this->manager->create([
            'domain' => 'parked.example.com',
            'mode' => 'html',
            'html' => '<p>x</p>',
        ]);
        $this->assertStringContainsString('server agent', $empty['error']);

        $this->assertSame([], $this->host->calls, 'tidak boleh ada job ke agent untuk target yang ditolak');
        $this->assertSame([], $this->store->all());
        $this->assertDirectoryDoesNotExist($this->base . '/parked/pd_');
    }

    public function testCreateAddWwwRejectsWwwPrefixedDomain(): void
    {
        $result = $this->manager->create([
            'domain' => 'www.parked.example.com',
            'mode' => 'html',
            'html' => '<p>x</p>',
            'add_www' => true,
            'server_id' => self::AGENT,
        ]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('berawalan "www."', $result['error']);
        $this->assertSame([], $this->store->all());
        $this->assertSame([], $this->host->calls);
    }

    public function testCreateAddWwwFailsWhenWwwVariantAlreadyParked(): void
    {
        $existing = $this->manager->create([
            'domain' => 'www.parked.example.com',
            'mode' => 'redirect',
            'redirect_to' => 'https://tujuan.example',
            'server_id' => self::AGENT,
        ]);
        $this->assertTrue($existing['ok'], $existing['error']);
        $hostCalls = $this->host->calls;

        $result = $this->manager->create([
            'domain' => 'parked.example.com',
            'mode' => 'html',
            'html' => '<p>x</p>',
            'add_www' => 'on',
            'server_id' => self::AGENT,
        ]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('www.parked.example.com', $result['error']);
        $this->assertCount(1, $this->store->all(), 'domain utama tidak boleh tersimpan bila www bentrok');
        $this->assertSame($hostCalls, $this->host->calls);
    }

    // ==================================================================
    // UPDATE
    // ==================================================================

    public function testUpdateHtmlToRedirectRemovesOldContentAfterSuccess(): void
    {
        $created = $this->createHtml('parked.example.com', '<h1>Lama</h1>');
        $id = (string) $created['id'];

        $result = $this->manager->update($id, [
            'domain' => 'parked.example.com',
            'mode' => 'redirect',
            'redirect_to' => 'https://tujuan.example',
            'redirect_code' => 302,
        ]);

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertNotNull($result['domain']);
        $this->assertSame('redirect', $result['domain']['mode']);
        $this->assertSame(302, $result['domain']['redirect_code']);
        $this->assertSame('https://tujuan.example', $result['domain']['redirect_to']);
        $this->assertDirectoryDoesNotExist($this->content->dirFor($id), 'konten html lama dihapus setelah sukses');

        $writes = $this->host->ops(ParkedFakeHost::OP_WRITE);
        $this->assertCount(2, $writes, 'create + update');
        $this->assertNull($writes[1]['html'], 'update ke redirect tidak mengirim konten');
    }

    public function testUpdateSameDomainPreservesSslState(): void
    {
        $created = $this->createHtml('parked.example.com', '<h1>Lama</h1>');
        $id = (string) $created['id'];
        $this->seedSsl($id, [
            'ssl_status' => 'active',
            'ssl_stage' => 'issued',
            'ssl_message' => 'Sertifikat terbit',
            'ssl_error' => null,
            'ssl_expires_at' => '2026-12-01T00:00:00+00:00',
        ]);

        $result = $this->manager->update($id, [
            'domain' => 'parked.example.com',
            'mode' => 'html',
            'html' => '<h1>Baru</h1>',
        ]);

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertSame([], $this->host->ops(ParkedFakeHost::OP_REVOKE), 'domain sama ⇒ tanpa revoke');
        $this->assertNotNull($result['domain']);
        $this->assertSame('active', $result['domain']['ssl_status']);
        $this->assertSame('2026-12-01T00:00:00+00:00', $result['domain']['ssl_expires_at']);

        $stored = $this->store->find($id);
        $this->assertNotNull($stored);
        $this->assertSame('active', $stored['ssl_status']);
        $this->assertSame('issued', $stored['ssl_stage']);
        $this->assertSame('Sertifikat terbit', $stored['ssl_message']);

        $writes = $this->host->ops(ParkedFakeHost::OP_WRITE);
        $this->assertSame('active', $writes[1]['ssl_status'], 'vhost 443 ikut disegarkan di agent');
    }

    public function testUpdateRenameResetsSslStateAndRevokesOldDomainOnAgent(): void
    {
        $created = $this->createHtml('lama.example.com', '<h1>Lama</h1>');
        $id = (string) $created['id'];
        $this->seedSsl($id, [
            'ssl_status' => 'active',
            'ssl_stage' => 'issued',
            'ssl_message' => 'Sertifikat terbit',
            'ssl_error' => null,
            'ssl_expires_at' => '2026-12-01T00:00:00+00:00',
        ]);

        $result = $this->manager->update($id, [
            'domain' => 'baru.example.com',
            'mode' => 'html',
            'html' => '<h1>Baru</h1>',
        ]);

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertSame('', $result['error']);

        $revokes = $this->host->ops(ParkedFakeHost::OP_REVOKE);
        $this->assertCount(1, $revokes, 'revoke domain lama tepat sekali');
        $this->assertSame('lama.example.com', $revokes[0]['domain']);

        $stored = $this->store->find($id);
        $this->assertNotNull($stored);
        $this->assertSame('baru.example.com', $stored['domain']);
        $this->assertSame('disabled', $stored['ssl_status']);
        foreach (['ssl_stage', 'ssl_message', 'ssl_error', 'ssl_expires_at'] as $key) {
            $this->assertArrayHasKey($key, $stored);
            $this->assertNull($stored[$key], $key . ' harus di-reset saat rename');
        }

        $writes = $this->host->ops(ParkedFakeHost::OP_WRITE);
        $this->assertSame('baru.example.com', $writes[1]['domain']);
    }

    public function testUpdateRenameRevokeFailureKeepsChangeAndWarns(): void
    {
        $created = $this->createHtml('lama.example.com', '<h1>Lama</h1>');
        $id = (string) $created['id'];
        $this->seedSsl($id, ['ssl_status' => 'active']);
        $this->host->revokeError = new RuntimeException('certbot revoke gagal (test)');

        $result = $this->manager->update($id, [
            'domain' => 'baru.example.com',
            'mode' => 'html',
            'html' => '<h1>Baru</h1>',
        ]);

        $this->assertTrue($result['ok'], 'kegagalan revoke tidak membatalkan perubahan');
        $this->assertStringContainsString('PERINGATAN', $result['error']);
        $this->assertStringContainsString('lama.example.com', $result['error']);
        $this->assertFalse($result['rolled_back']);

        $stored = $this->store->find($id);
        $this->assertNotNull($stored);
        $this->assertSame('baru.example.com', $stored['domain']);
        $this->assertSame('disabled', $stored['ssl_status']);
    }

    public function testUpdateVhostFailureRestoresEntryContentAndOldVhost(): void
    {
        $created = $this->createHtml('parked.example.com', '<h1>Lama</h1>');
        $id = (string) $created['id'];
        $this->host->writeError = new RuntimeException('agent menolak config');

        $result = $this->manager->update($id, [
            'domain' => 'parked.example.com',
            'mode' => 'html',
            'html' => '<h1>Baru</h1>',
        ]);

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['reloaded']);
        $this->assertTrue($result['rolled_back'], $result['error']);
        $this->assertStringContainsString('dibatalkan', $result['error']);
        $this->assertSame('<h1>Lama</h1>', $this->content->read($id), 'konten lama harus dipulihkan');
        $this->assertSame('html', $this->store->find($id)['mode']);

        // write gagal dicatat, lalu write lama dicoba ulang pada rollback
        // (best-effort): create → update (gagal) → rollback.
        $writes = $this->host->ops(ParkedFakeHost::OP_WRITE);
        $this->assertCount(3, $writes);
        $this->assertSame('<h1>Baru</h1>', $writes[1]['html']);
        $this->assertSame('<h1>Lama</h1>', $writes[2]['html']);
    }

    public function testUpdateRenameFailureRestoresSslStateWithoutRevoke(): void
    {
        $created = $this->createHtml('lama.example.com', '<h1>Lama</h1>');
        $id = (string) $created['id'];
        $this->seedSsl($id, [
            'ssl_status' => 'active',
            'ssl_stage' => 'issued',
            'ssl_expires_at' => '2026-12-01T00:00:00+00:00',
        ]);
        $this->host->writeError = new RuntimeException('agent menolak config');

        $result = $this->manager->update($id, [
            'domain' => 'baru.example.com',
            'mode' => 'html',
            'html' => '<h1>Baru</h1>',
        ]);

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['rolled_back'], $result['error']);
        $this->assertSame([], $this->host->ops(ParkedFakeHost::OP_REVOKE), 'rollback ⇒ tidak boleh revoke');

        $stored = $this->store->find($id);
        $this->assertNotNull($stored);
        $this->assertSame('lama.example.com', $stored['domain']);
        $this->assertSame('active', $stored['ssl_status']);
        $this->assertSame('2026-12-01T00:00:00+00:00', $stored['ssl_expires_at']);
    }

    /**
     * Entri legacy `server_id='local'`: semua aksi tulis ditolak kebijakan,
     * tanpa efek samping (store, konten, maupun job ke agent).
     */
    public function testUpdateLegacyLocalEntryIsRejectedWithoutSideEffects(): void
    {
        $entry = $this->store->create([
            'domain' => 'legacy.example.com',
            'mode' => 'html',
            'server_id' => ServerStore::LOCAL_ID,
            'ssl_status' => 'active',
        ]);
        $id = (string) $entry['id'];

        $result = $this->manager->update($id, [
            'domain' => 'baru.example.com',
            'mode' => 'html',
            'html' => '<p>x</p>',
        ]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('server lokal (legacy)', $result['error']);
        $this->assertStringContainsString('hapus record tetap boleh', $result['error']);
        $this->assertSame([], $this->host->calls);

        $stored = $this->store->find($id);
        $this->assertNotNull($stored);
        $this->assertSame('legacy.example.com', $stored['domain']);
    }

    // ==================================================================
    // DELETE
    // ==================================================================

    public function testDeleteRemovesVhostOnAgentAndRecord(): void
    {
        $created = $this->createHtml('parked.example.com', '<h1>Halo</h1>');
        $id = (string) $created['id'];

        $result = $this->manager->delete($id);

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertTrue($result['reloaded']);
        $this->assertFalse($result['rolled_back']);
        $this->assertNull($this->store->find($id));
        $this->assertDirectoryDoesNotExist($this->content->dirFor($id));

        $removes = $this->host->ops(ParkedFakeHost::OP_REMOVE);
        $this->assertCount(1, $removes);
        $this->assertSame('parked.example.com', $removes[0]['domain']);
    }

    public function testDeleteActiveSslEntryRevokesCertificateOnAgent(): void
    {
        $created = $this->createHtml('parked.example.com', '<h1>Halo</h1>');
        $id = (string) $created['id'];
        $this->seedSsl($id, ['ssl_status' => 'active', 'ssl_expires_at' => '2026-12-01T00:00:00+00:00']);

        $result = $this->manager->delete($id);

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertSame('', $result['error']);
        $revokes = $this->host->ops(ParkedFakeHost::OP_REVOKE);
        $this->assertCount(1, $revokes);
        $this->assertSame('parked.example.com', $revokes[0]['domain']);
        $this->assertNull($this->store->find($id));
    }

    public function testDeleteSkipsRevokeWhenSslNeverActive(): void
    {
        $created = $this->createHtml('parked.example.com', '<h1>Halo</h1>');
        $id = (string) $created['id'];

        $result = $this->manager->delete($id);

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertSame([], $this->host->ops(ParkedFakeHost::OP_REVOKE));
    }

    public function testDeleteRevokeFailureKeepsDeletionAndWarns(): void
    {
        $created = $this->createHtml('parked.example.com', '<h1>Halo</h1>');
        $id = (string) $created['id'];
        $this->seedSsl($id, ['ssl_status' => 'active']);
        $this->host->revokeError = new RuntimeException('certbot revoke gagal (test)');

        $result = $this->manager->delete($id);

        $this->assertTrue($result['ok'], 'kegagalan revoke tidak membatalkan penghapusan');
        $this->assertStringContainsString('PERINGATAN', $result['error']);
        $this->assertStringContainsString('parked.example.com', $result['error']);
        $this->assertNull($this->store->find($id));
    }

    public function testDeleteVhostFailureKeepsRecord(): void
    {
        $created = $this->createHtml('parked.example.com', '<h1>Halo</h1>');
        $id = (string) $created['id'];
        $this->host->removeError = new RuntimeException('agent tidak terjangkau');

        $result = $this->manager->delete($id);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('agent tidak terjangkau', $result['error']);
        $this->assertNotNull($this->store->find($id), 'record dipertahankan selama vhost masih ada');
        $this->assertSame('<h1>Halo</h1>', $this->content->read($id));
    }

    /**
     * Legacy `local`: **hapus record tetap boleh** — tanpa job ke agent, dengan
     * catatan bahwa vhost host dashboard tidak ikut dihapus.
     */
    public function testDeleteLegacyLocalEntryRemovesRecordWithoutTouchingHost(): void
    {
        $entry = $this->store->create([
            'domain' => 'legacy.example.com',
            'mode' => 'html',
            'server_id' => ServerStore::LOCAL_ID,
            'ssl_status' => 'active',
        ]);
        $id = (string) $entry['id'];
        $this->content->write($id, '<h1>legacy</h1>');

        $result = $this->manager->delete($id);

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertNull($this->store->find($id));
        $this->assertDirectoryDoesNotExist($this->content->dirFor($id));
        $this->assertSame([], $this->host->calls, 'entri legacy tidak boleh menyentuh host/agent');
        $this->assertStringContainsString('TIDAK dihapus', $result['error']);
        $this->assertStringContainsString('sertifikat entri legacy tidak dicabut', $result['error']);
    }

    public function testDeleteUnknownEntryReportsClearError(): void
    {
        $result = $this->manager->delete('pd_ffffffffffff');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('tidak ditemukan', $result['error']);
        $this->assertSame([], $this->host->calls);
    }

    // ==================================================================
    // Helper
    // ==================================================================

    /**
     * @return array<string,mixed> entri hasil create
     */
    private function createHtml(string $domain, string $html): array
    {
        $result = $this->manager->create([
            'domain' => $domain,
            'mode' => 'html',
            'html' => $html,
            'server_id' => self::AGENT,
        ]);
        $this->assertTrue($result['ok'], $result['error']);

        return $result['created'][0];
    }

    private function managerWith(ParkedVhostOps $host): ParkedDomainManager
    {
        return new ParkedDomainManager(
            $this->store,
            $this->apps,
            $this->content,
            $host,
            new ServerResolver($this->servers)
        );
    }

    private function insertServer(string $id, string $kind): void
    {
        $this->servers->create([
            'id' => $id,
            'name' => $id,
            'kind' => $kind,
            'enabled' => true,
            'status' => 'online',
        ]);
        ServerResolver::forgetMemo();
    }

    /**
     * Tulis state SSL langsung ke store (mensimulasikan worker SSL yang sudah
     * menerbitkan sertifikat di agent).
     *
     * @param array<string,mixed> $fields
     */
    private function seedSsl(string $id, array $fields): void
    {
        $this->store->update($id, static function (array &$row) use ($fields): void {
            foreach ($fields as $key => $value) {
                $row[$key] = $value;
            }
        });
    }

    private static function rmTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $entries = scandir($path);
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::rmTree($path . '/' . $entry);
        }
        @rmdir($path);
    }
}
