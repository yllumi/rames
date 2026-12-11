<?php
declare(strict_types=1);

namespace Tests;

use app\library\Domain\ParkedDomainContent;
use app\library\Domain\ParkedVhostOps;
use app\library\SSL\ParkedSslIssuer;
use app\library\Storage\ParkedDomainStore;
use app\library\Storage\ServerStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\StoreDbFiles;

/**
 * Transport aksi tulis **palsu** untuk issuer (menggantikan job agent
 * `parked_ssl_issue`) — tanpa HTTP, Docker, Nginx, maupun certbot.
 */
final class ParkedSslFakeHost implements ParkedVhostOps
{
    /** @var array<int,array{op:string,domain:string,html:?string}> */
    public array $calls = [];

    public ?string $expiry = '2027-01-01T00:00:00+00:00';

    public ?RuntimeException $issueError = null;

    public function write(array $entry, ?string $html): void
    {
        $this->calls[] = ['op' => 'write', 'domain' => (string) ($entry['domain'] ?? ''), 'html' => $html];
    }

    public function remove(array $entry): void
    {
        $this->calls[] = ['op' => 'remove', 'domain' => (string) ($entry['domain'] ?? ''), 'html' => null];
    }

    public function issueSsl(array $entry, ?string $html = null): ?string
    {
        $this->calls[] = ['op' => 'issue', 'domain' => (string) ($entry['domain'] ?? ''), 'html' => $html];
        if ($this->issueError !== null) {
            throw $this->issueError;
        }

        return $this->expiry;
    }

    public function revokeSsl(array $entry): void
    {
        $this->calls[] = ['op' => 'revoke', 'domain' => (string) ($entry['domain'] ?? ''), 'html' => null];
    }

    /**
     * @return array<int,array{op:string,domain:string,html:?string}>
     */
    public function ops(string $op): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => $call['op'] === $op));
    }
}

/**
 * Test orkestrasi penerbitan SSL domain parkir (`ParkedSslIssuer`, fase 5c).
 *
 * Kontrak yang dikunci:
 *  - penerbitan didelegasikan ke **host pemilik entri** (job agent
 *    `parked_ssl_issue`), bukan dijalankan di control plane;
 *  - sukses ⇒ status `active` + `ssl_expires_at` dari hasil agent;
 *  - gagal di agent ⇒ status `failed` + `ssl_error`, tanpa menghapus tanggal
 *    kedaluwarsa lama (sertifikat bisa sudah terbit sebelum langkah berikutnya
 *    gagal);
 *  - entri legacy `server_id='local'` digagalkan dengan **pesan kebijakan**
 *    tanpa mengirim job apa pun.
 *
 * Semua data di direktori/berkas temp — `database/`, `nginx-status/`, dan
 * `/etc/letsencrypt` nyata tidak disentuh; certbot tidak pernah dijalankan.
 */
class ParkedSslIssuerTest extends TestCase
{
    private const AGENT = 'vps-1';

    private string $base;
    private string $db;
    private ParkedDomainStore $store;
    private ParkedDomainContent $content;
    private ParkedSslFakeHost $host;
    private ParkedSslIssuer $service;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/rames-parked-ssl-' . bin2hex(random_bytes(4));
        $this->db = $this->base . '/rames.sqlite';
        mkdir($this->base . '/parked', 0775, true);

        $this->store = new ParkedDomainStore($this->db);
        $this->content = new ParkedDomainContent($this->base . '/parked');
        $this->host = new ParkedSslFakeHost();
        $this->service = new ParkedSslIssuer($this->store, $this->host, $this->content);
    }

    protected function tearDown(): void
    {
        StoreDbFiles::remove($this->db);
        self::rmTree($this->base);
    }

    // ==================================================================
    // Sukses
    // ==================================================================

    public function testIssueDelegatesToAgentAndStoresActiveState(): void
    {
        $id = $this->entry('parked.example.com', '<h1>Halo</h1>');

        $result = $this->service->issue($id);

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertSame('', $result['error']);
        $this->assertSame('parked.example.com', $result['domain']);

        $issues = $this->host->ops('issue');
        $this->assertCount(1, $issues, 'penerbitan = satu job ke server agent');
        $this->assertSame('parked.example.com', $issues[0]['domain']);
        $this->assertSame('<h1>Halo</h1>', $issues[0]['html'], 'konten tersinkron ikut dikirim');

        $stored = $this->store->find($id);
        $this->assertNotNull($stored);
        $this->assertSame('active', $stored['ssl_status']);
        $this->assertSame('2027-01-01T00:00:00+00:00', $stored['ssl_expires_at']);
        $this->assertNull($stored['ssl_stage']);
        $this->assertNull($stored['ssl_message']);
        $this->assertNull($stored['ssl_error']);
    }

    public function testIssueKeepsExistingExpiryWhenAgentDoesNotReportOne(): void
    {
        $id = $this->entry('parked.example.com', '<h1>Halo</h1>');
        $this->seed($id, ['ssl_expires_at' => '2026-12-01T00:00:00+00:00']);
        $this->host->expiry = null;

        $result = $this->service->issue($id);

        $this->assertTrue($result['ok'], $result['error']);
        $stored = $this->store->find($id);
        $this->assertNotNull($stored);
        $this->assertSame('active', $stored['ssl_status']);
        $this->assertSame('2026-12-01T00:00:00+00:00', $stored['ssl_expires_at'], 'tanggal lama dipertahankan');
    }

    // ==================================================================
    // Gagal di agent
    // ==================================================================

    public function testIssueFailureAtAgentMarksFailedWithMessage(): void
    {
        $id = $this->entry('parked.example.com', '<h1>Halo</h1>');
        $this->seed($id, ['ssl_expires_at' => '2026-12-01T00:00:00+00:00']);
        $this->host->issueError = new RuntimeException('Server "VPS Satu" gagal menjalankan `parked_ssl_issue`: '
            . 'certbot gagal (test)');

        $result = $this->service->issue($id);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('certbot gagal', $result['error']);
        $this->assertSame('parked.example.com', $result['domain']);

        $stored = $this->store->find($id);
        $this->assertNotNull($stored);
        $this->assertSame('failed', $stored['ssl_status']);
        $this->assertStringContainsString('certbot gagal', (string) $stored['ssl_error']);
        $this->assertNull($stored['ssl_stage']);
        $this->assertNull($stored['ssl_message']);
        $this->assertSame('2026-12-01T00:00:00+00:00', $stored['ssl_expires_at'], 'tanggal lama tidak dikosongkan');
    }

    // ==================================================================
    // Kebijakan & validasi (tanpa efek samping)
    // ==================================================================

    public function testLegacyLocalEntryIsRejectedByPolicyWithoutJob(): void
    {
        $entry = $this->store->create([
            'domain' => 'legacy.example.com',
            'mode' => 'html',
            'server_id' => ServerStore::LOCAL_ID,
            'ssl_status' => 'pending',
        ]);
        $id = (string) $entry['id'];

        $result = $this->service->issue($id);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('server lokal (legacy)', $result['error']);
        $this->assertSame([], $this->host->calls, 'entri legacy tidak boleh mengirim job ke agent');

        $stored = $this->store->find($id);
        $this->assertNotNull($stored);
        $this->assertSame('failed', $stored['ssl_status'], 'status gagal dicatat, bukan didiamkan');
        $this->assertStringContainsString('server lokal (legacy)', (string) $stored['ssl_error']);
    }

    public function testNonPublicDomainIsRejectedWithoutJob(): void
    {
        $id = $this->entry('parkir.local', '<h1>Halo</h1>');

        $result = $this->service->issue($id);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('bukan domain publik', $result['error']);
        $this->assertSame([], $this->host->calls);

        $stored = $this->store->find($id);
        $this->assertNotNull($stored);
        $this->assertSame('pending', $stored['ssl_status'], 'validasi domain tidak mengubah status');
    }

    public function testMissingEntryReturnsErrorWithoutJob(): void
    {
        $result = $this->service->issue('pd_ffffffffffff');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('tidak ditemukan', $result['error']);
        $this->assertSame([], $this->host->calls);
    }

    // ==================================================================
    // Helper
    // ==================================================================

    /**
     * Entri mode html di server agent + salinan konten lokal.
     */
    private function entry(string $domain, string $html): string
    {
        $entry = $this->store->create([
            'domain' => $domain,
            'mode' => 'html',
            'server_id' => self::AGENT,
            'ssl_status' => 'pending',
        ]);
        $id = (string) $entry['id'];
        $this->content->write($id, $html);

        return $id;
    }

    /**
     * @param array<string,mixed> $fields
     */
    private function seed(string $id, array $fields): void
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
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::rmTree($path . '/' . $entry);
        }
        @rmdir($path);
    }
}
