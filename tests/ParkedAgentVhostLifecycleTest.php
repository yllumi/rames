<?php
declare(strict_types=1);

namespace Tests;

use app\library\Deploy\ServerResolver;
use app\library\Domain\ParkedDomainContent;
use app\library\Domain\ParkedDomainManager;
use app\library\Domain\ParkedVhostOps;
use app\library\Nginx\NginxConfigGenerator;
use app\library\Nginx\NginxReloader;
use app\library\Nginx\ParkedNginxConfig;
use app\library\Nginx\ParkedNginxOps;
use app\library\SSL\SslIssuer;
use app\library\Storage\AppStore;
use app\library\Storage\ParkedDomainStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use PHPUnit\Framework\TestCase;
use Tests\Support\StoreDbFiles;

// Helper webman (`base_path()`, `config()`, `app_subdomain_of()`) tidak dimuat
// di luar runtime webman: definisikan konstanta + fungsi (pola test lain).
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}
if (!function_exists('app_subdomain_of')) {
    require_once dirname(__DIR__) . '/app/functions.php';
}

/**
 * Reloader Nginx palsu (uji ini tidak menuntut `docker`/Nginx host): mencatat
 * setiap panggilan supaya tes bisa memastikan revoke **tidak** me-reload.
 */
final class ParkedLifecycleReloader extends NginxReloader
{
    public int $calls = 0;

    public function __construct()
    {
        // Sengaja tidak memanggil parent::__construct — reload() di-override.
    }

    public function reload(): array
    {
        $this->calls++;

        return ['ok' => true, 'message' => 'Reload Nginx berhasil (fake).', 'error' => null, 'output' => ''];
    }
}

/**
 * Issuer SSL palsu: mencatat `revoke()` tanpa certbot; `certExists` diatur tes
 * (mensimulasikan sertifikat yang benar-benar ada di host agent).
 */
final class ParkedLifecycleIssuer extends SslIssuer
{
    /** @var array<int,string> */
    public array $revoked = [];

    /** @var array<int,string> */
    public array $issued = [];

    public bool $certExists = false;

    public function __construct()
    {
        // Sengaja tidak memanggil parent::__construct — butuh config() runtime.
    }

    public function certExists(string $domain): bool
    {
        return $this->certExists;
    }

    public function certExpiry(string $domain): ?string
    {
        return null;
    }

    public function issue(string $domain): void
    {
        $this->issued[] = $domain;
        $this->certExists = true;
    }

    public function revoke(string $domain): void
    {
        $this->revoked[] = $domain;
        $this->certExists = false;
    }
}

/**
 * Transport host **nyata dengan direktori temp**: mendelegasikan setiap aksi
 * ke {@see ParkedNginxOps} (kelas produksi), bukan fake yang menyembunyikan
 * penulisan vhost. Hanya reloader & certbot yang dipalsukan.
 */
final class ParkedLifecycleHost implements ParkedVhostOps
{
    public function __construct(private readonly ParkedNginxOps $ops)
    {
    }

    public function write(array $entry, ?string $html): void
    {
        $this->ops->write($entry, (string) ($html ?? ''));
    }

    public function remove(array $entry): void
    {
        $this->ops->remove($entry);
    }

    public function issueSsl(array $entry, ?string $html = null): ?string
    {
        return $this->ops->issueSsl($entry, (string) ($html ?? ''))['expires_at'];
    }

    public function revokeSsl(array $entry): void
    {
        $this->ops->revoke($entry);
    }
}

/**
 * Regresi fase 5c (temuan Tinggi verifier): rantai **delete/rename** entri
 * domain parkir harus menghasilkan keadaan akhir yang benar di host agent.
 *
 * Bug lama: `ParkedNginxOps::revoke()` menulis ulang vhost sesudah
 * `ParkedDomainManager` menghapus vhost (delete) atau menulis vhost domain baru
 * (rename), sehingga tertinggal vhost basi (root ke direktori konten yang
 * sudah hilang) atau `server_name` domain lama kembali.
 *
 * Bukti di sini memakai **kelas asli** `ParkedNginxOps` + direktori temp —
 * bukan fake yang tidak menulis vhost (itulah yang membuat bug lolos) — dan
 * `ParkedDomainManager` yang sama dengan produksi. Yang dipalsukan hanya
 * reloader Nginx dan certbot.
 *
 * Semua path di temp: `database/`, `nginx-status/`, `/etc/nginx`, dan
 * `/etc/letsencrypt` nyata tidak disentuh; certbot tidak pernah dijalankan.
 */
class ParkedAgentVhostLifecycleTest extends TestCase
{
    private const AGENT = 'vps-1';
    private const ID_PATTERN = '/^pd_[0-9a-f]{12}$/';

    private string $base;
    private string $conf;
    private string $enabled;
    private string $parked;
    private ParkedDomainContent $content;
    private ParkedDomainStore $store;
    private ServerStore $servers;
    private ParkedLifecycleReloader $reloader;
    private ParkedLifecycleIssuer $issuer;
    private ParkedDomainManager $manager;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/rames-parked-lifecycle-' . bin2hex(random_bytes(5));
        $this->conf = $this->base . '/nginx/sites-available';
        $this->enabled = $this->base . '/nginx/sites-enabled';
        $this->parked = $this->base . '/parked';
        mkdir($this->conf, 0775, true);
        mkdir($this->enabled, 0775, true);
        mkdir($this->parked, 0775, true);
        mkdir($this->base . '/letsencrypt', 0775, true);

        SqliteDatabase::reset();
        ServerResolver::forgetMemo();

        $db = $this->base . '/rames.sqlite';
        $this->content = new ParkedDomainContent($this->parked);
        $this->store = new ParkedDomainStore($db);
        $this->servers = new ServerStore($db);
        $this->servers->create([
            'id' => self::AGENT,
            'name' => 'VPS Satu',
            'kind' => 'agent',
            'enabled' => true,
            'status' => 'online',
            'domain' => 'vps-1.example.test',
        ]);
        ServerResolver::forgetMemo();

        $this->reloader = new ParkedLifecycleReloader();
        $this->issuer = new ParkedLifecycleIssuer();
        $ops = new ParkedNginxOps(
            new ParkedNginxConfig(new NginxConfigGenerator($this->conf, $this->enabled)),
            $this->content,
            $this->reloader,
            $this->issuer,
            $this->base . '/webroot',
            $this->base . '/letsencrypt'
        );

        $this->manager = new ParkedDomainManager(
            $this->store,
            new AppStore($db),
            $this->content,
            new ParkedLifecycleHost($ops),
            new ServerResolver($this->servers)
        );
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        ServerResolver::forgetMemo();
        StoreDbFiles::remove($this->base . '/rames.sqlite');
        self::rmTree($this->base);
    }

    /**
     * `delete()` entri agent ber-SSL ⇒ vhost + symlink + konten **hilang**,
     * sertifikat dicabut, record hilang, dan revoke **tidak** menghidupkan
     * kembali vhost (bug lama meninggalkan `_parked_{id}.conf` basi).
     */
    public function testDeleteAgentEntryRemovesVhostAndRevokesWithoutRecreatingIt(): void
    {
        $entry = $this->createEntry('parkir.example.com', '<h1>Halo</h1>');
        $id = (string) $entry['id'];

        $confFile = $this->conf . '/_parked_' . $id . '.conf';
        $linkFile = $this->enabled . '/_parked_' . $id . '.conf';
        $this->assertFileExists($confFile, 'create harus menulis vhost di host agent');
        $this->assertTrue(is_link($linkFile));
        $this->assertDirectoryExists($this->content->dirFor($id));

        $this->seedSslActive($id);
        $this->issuer->certExists = true;
        $reloadsBeforeDelete = $this->reloader->calls;

        $result = $this->manager->delete($id);

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertSame('', $result['error'], 'tidak ada PERINGATAN revoke');
        $this->assertNull($this->store->find($id), 'record terhapus');
        $this->assertFileDoesNotExist($confFile, 'vhost tidak boleh ditulis ulang oleh revoke');
        $this->assertFalse(is_link($linkFile) || file_exists($linkFile), 'symlink enabled ikut hilang');
        $this->assertDirectoryDoesNotExist($this->content->dirFor($id), 'konten entri hilang');
        $this->assertSame([], glob($this->conf . '/*') ?: [], 'tidak ada vhost yatim setelah delete');

        $this->assertSame(['parkir.example.com'], $this->issuer->revoked, 'sertifikat aktif dicabut');
        // Satu reload dari `remove()`; revoke tidak menambah reload.
        $this->assertSame($reloadsBeforeDelete + 1, $this->reloader->calls, 'revoke tidak me-reload Nginx');
    }

    /**
     * `delete()` entri agent tanpa SSL aktif ⇒ vhost tetap hilang, **tanpa**
     * revoke (tidak ada sertifikat yang dikelola dashboard).
     */
    public function testDeleteAgentEntryWithoutActiveSslSkipsRevoke(): void
    {
        $entry = $this->createEntry('tanpa-ssl.example.com', '<h1>Halo</h1>');
        $id = (string) $entry['id'];

        $result = $this->manager->delete($id);

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertSame([], $this->issuer->revoked, 'tanpa ssl_status=active tidak ada revoke');
        $this->assertFileDoesNotExist($this->conf . '/_parked_' . $id . '.conf');
        $this->assertNull($this->store->find($id));
    }

    /**
     * Rename domain entri ber-SSL ⇒ vhost memakai domain **baru** (tidak
     * dikembalikan ke domain lama oleh revoke), state SSL di-reset, dan
     * sertifikat domain lama dicabut.
     */
    public function testRenameOfSslEntryKeepsNewServerNameAndRevokesOldCertificate(): void
    {
        $entry = $this->createEntry('lama.example.com', '<h1>Lama</h1>');
        $id = (string) $entry['id'];
        $this->seedSslActive($id);
        $this->issuer->certExists = true;

        $result = $this->manager->update($id, [
            'domain' => 'baru.example.com',
            'mode' => 'html',
            'html' => '<h1>Baru</h1>',
        ]);

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertSame('', $result['error'], 'tidak ada PERINGATAN');
        $this->assertSame(['lama.example.com'], $this->issuer->revoked, 'cert domain lama dicabut');
        $this->assertSame([], $this->issuer->issued, 'rename tidak menerbitkan cert ke domain otomatis');

        $confFile = $this->conf . '/_parked_' . $id . '.conf';
        $this->assertFileExists($confFile, 'vhost entri tetap ada (hanya nama domain berubah)');
        $config = (string) file_get_contents($confFile);
        $this->assertStringContainsString('server_name baru.example.com;', $config);
        $this->assertStringNotContainsString('lama.example.com', $config, 'revoke tidak mengembalikan server_name lama');
        $this->assertStringNotContainsString('listen 443', $config, 'state SSL di-reset saat rename');
        $this->assertTrue(is_link($this->enabled . '/_parked_' . $id . '.conf'));

        $stored = $this->store->find($id);
        $this->assertNotNull($stored);
        $this->assertSame('baru.example.com', $stored['domain']);
        $this->assertSame('disabled', $stored['ssl_status']);
        $this->assertSame('<h1>Baru</h1>', $this->content->read($id));
    }

    // ==================================================================
    // Helper
    // ==================================================================

    /**
     * @return array<string,mixed> entri hasil create
     */
    private function createEntry(string $domain, string $html): array
    {
        $result = $this->manager->create([
            'domain' => $domain,
            'mode' => 'html',
            'html' => $html,
            'server_id' => self::AGENT,
        ]);

        $this->assertTrue($result['ok'], $result['error']);
        $created = $result['created'][0] ?? null;
        $this->assertIsArray($created);
        $this->assertMatchesRegularExpression(self::ID_PATTERN, (string) ($created['id'] ?? ''));

        return $created;
    }

    /**
     * Tandai entri ber-SSL aktif langsung di store (mensimulasikan worker SSL
     * yang sudah menerbitkan sertifikat di host agent).
     */
    private function seedSslActive(string $id): void
    {
        $this->store->update($id, static function (array &$row): void {
            $row['ssl_status'] = 'active';
            $row['ssl_stage'] = 'issued';
            $row['ssl_message'] = 'Sertifikat terbit';
            $row['ssl_expires_at'] = '2027-01-01T00:00:00+00:00';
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
