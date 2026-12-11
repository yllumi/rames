<?php
declare(strict_types=1);

namespace Tests;

use app\library\Domain\ParkedDomainContent;
use app\library\Nginx\NginxConfigGenerator;
use app\library\Nginx\NginxReloader;
use app\library\Nginx\ParkedNginxConfig;
use app\library\Nginx\ParkedNginxOps;
use app\library\SSL\SslIssuer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Reloader fake — hasil bisa diatur per-tes, tanpa menyentuh Nginx host.
 */
final class ParkedOpsFakeReloader extends NginxReloader
{
    public int $calls = 0;

    /** @var array<string,mixed> */
    public array $result = ['ok' => true, 'error' => null];

    public function __construct()
    {
        // Sengaja tidak memanggil parent::__construct — reload() di-override.
    }

    public function reload(): array
    {
        $this->calls++;

        return $this->result;
    }
}

/**
 * Issuer SSL fake — mencatat `issue()`/`revoke()` tanpa certbot/disk.
 */
final class ParkedOpsFakeSslIssuer extends SslIssuer
{
    /** @var array<int,string> */
    public array $issued = [];

    /** @var array<int,string> */
    public array $revoked = [];

    public bool $certExists = false;

    public ?string $expiry = '2027-05-06T07:08:09+00:00';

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
        return $this->expiry;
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
 * Aksi tulis **host pemilik** domain parkir (`ParkedNginxOps`) — sisi server
 * agent. Yang dikunci:
 *
 *  - `write` menulis vhost + berkas konten lalu reload **tepat sekali**;
 *  - `remove` menghapus keduanya (idempoten) lalu reload;
 *  - `issueSsl` melewati certbot bila sertifikat sudah ada, menulis vhost 443,
 *    lalu melaporkan `expires_at` — kegagalan reload **melempar** (harus
 *    terlihat di rekaman job, bukan didiamkan);
 *  - `revoke` **murni operasi sertifikat**: hanya certbot revoke, tanpa
 *    menulis/menghapus vhost dan tanpa reload (regresi fase 5c: revoke yang
 *    menulis ulang vhost menghidupkan vhost basi setelah delete / mengembalikan
 *    `server_name` lama setelah rename);
 *  - id entri yang tidak berpola `pd_` ditolak sebelum menyentuh disk.
 *
 * Semua path di direktori temp; `database/`, `nginx-status/`, dan
 * `/etc/letsencrypt` nyata tidak disentuh dan certbot tidak pernah dijalankan.
 */
class ParkedNginxOpsTest extends TestCase
{
    private string $base;
    private string $conf;
    private string $enabled;
    private string $root;
    private string $le;
    private ParkedDomainContent $content;
    private ParkedOpsFakeReloader $reloader;
    private ParkedOpsFakeSslIssuer $issuer;
    private ParkedNginxOps $ops;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/rames-parked-ops-' . bin2hex(random_bytes(4));
        $this->conf = $this->base . '/sites-available';
        $this->enabled = $this->base . '/sites-enabled';
        $this->root = $this->base . '/parked';
        $this->le = $this->base . '/letsencrypt';
        mkdir($this->conf, 0775, true);
        mkdir($this->enabled, 0775, true);
        mkdir($this->le, 0775, true);

        $this->content = new ParkedDomainContent($this->root);
        $this->reloader = new ParkedOpsFakeReloader();
        $this->issuer = new ParkedOpsFakeSslIssuer();
        $this->ops = new ParkedNginxOps(
            new ParkedNginxConfig(new NginxConfigGenerator($this->conf, $this->enabled)),
            $this->content,
            $this->reloader,
            $this->issuer,
            $this->base . '/webroot',
            $this->le
        );
    }

    protected function tearDown(): void
    {
        self::rmTree($this->base);
    }

    public function testWriteCreatesContentVhostAndEnabledSymlinkThenReloads(): void
    {
        $entry = $this->entry();

        $result = $this->ops->write($entry, '<h1>Halo</h1>');

        $this->assertStringContainsString('Nginx', $result['message']);
        $this->assertSame(1, $this->reloader->calls);
        $this->assertSame('<h1>Halo</h1>', $this->content->read((string) $entry['id']));
        $config = (string) file_get_contents($this->conf . '/_parked_' . $entry['id'] . '.conf');
        $this->assertStringContainsString('server_name parkir.example.com;', $config);
        $this->assertStringContainsString('root ' . $this->root . '/' . $entry['id'] . ';', $config);
        $this->assertStringNotContainsString('listen 443', $config, 'entri non-SSL tidak memakai 443');
        $this->assertTrue(is_link($this->enabled . '/_parked_' . $entry['id'] . '.conf'));
    }

    public function testWriteRedirectSkipsContentFile(): void
    {
        $entry = $this->entry([
            'mode' => 'redirect',
            'redirect_to' => 'https://tujuan.example',
            'redirect_code' => 302,
        ]);

        $this->ops->write($entry, '');

        $config = (string) file_get_contents($this->conf . '/_parked_' . $entry['id'] . '.conf');
        $this->assertStringContainsString('return 302 https://tujuan.example$request_uri;', $config);
        $this->assertNull($this->content->read((string) $entry['id']));
        $this->assertSame(1, $this->reloader->calls);
    }

    public function testRemoveDeletesVhostAndContentThenReloads(): void
    {
        $entry = $this->entry();
        $this->ops->write($entry, '<h1>Halo</h1>');

        $this->ops->remove($entry);

        $this->assertFileDoesNotExist($this->conf . '/_parked_' . $entry['id'] . '.conf');
        $this->assertFalse(is_link($this->enabled . '/_parked_' . $entry['id'] . '.conf'));
        $this->assertDirectoryDoesNotExist($this->content->dirFor((string) $entry['id']));
        $this->assertSame(2, $this->reloader->calls);
    }

    public function testIssueSslSkipsCertbotWhenCertificateExistsAndReportsExpiry(): void
    {
        $entry = $this->entry();
        $this->issuer->certExists = true;

        $result = $this->ops->issueSsl($entry, '<h1>Halo</h1>');

        $this->assertSame([], $this->issuer->issued, 'certbot dilewati bila sertifikat sudah ada');
        $this->assertSame('2027-05-06T07:08:09+00:00', $result['expires_at']);
        $this->assertSame(1, $this->reloader->calls);
    }

    public function testIssueSslIssuesCertificateThenWritesSslVhost(): void
    {
        $entry = $this->entry();
        // Sertifikat "baru terbit" harus ada di disk agar blok 443 dirender.
        $this->issuer->certExists = false;

        $this->ops->issueSsl($entry, '<h1>Halo</h1>');

        $this->assertSame(['parkir.example.com'], $this->issuer->issued);
        $this->assertSame(1, $this->reloader->calls);
        // Fake issuer tidak menulis berkas cert ⇒ render jatuh ke HTTP-only
        // (fallback yang disengaja `ParkedNginxConfig`), tetap tanpa error.
        $config = (string) file_get_contents($this->conf . '/_parked_' . $entry['id'] . '.conf');
        $this->assertStringContainsString('server_name parkir.example.com;', $config);
    }

    public function testIssueSslRejectsNonPublicDomain(): void
    {
        $entry = $this->entry(['domain' => 'parkir.local']);

        try {
            $this->ops->issueSsl($entry, '<h1>Halo</h1>');
            $this->fail('domain non-publik harus ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('bukan domain publik', $e->getMessage());
        }

        $this->assertSame([], $this->issuer->issued);
        $this->assertSame(0, $this->reloader->calls);
    }

    public function testReloadFailureThrows(): void
    {
        $this->reloader->result = ['ok' => false, 'error' => 'nginx: [emerg] host not found'];

        try {
            $this->ops->write($this->entry(), '<h1>Halo</h1>');
            $this->fail('reload gagal harus melempar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('host not found', $e->getMessage());
        }
    }

    /**
     * Regresi fase 5c (temuan Tinggi): revoke **tidak** menulis ulang vhost.
     *
     * Bukti lama: `revoke()` men-set `ssl_status='disabled'` lalu memanggil
     * `ParkedNginxConfig::write()` ⇒ `_parked_{id}.conf` + symlink dibuat ulang.
     * Di rantai `delete()` vhost sudah dihapus sebelum revoke (vhost basi
     * hidup lagi dengan root direktori konten yang hilang), di rantai rename
     * vhost sudah memakai domain baru (server_name lama kembali).
     */
    public function testRevokeOnlyRevokesCertificateAndLeavesVhostUntouched(): void
    {
        $entry = $this->entry(['ssl_status' => 'active']);
        $this->ops->write($entry, '<h1>Halo</h1>');

        $confPath = $this->conf . '/_parked_' . $entry['id'] . '.conf';
        $linkPath = $this->enabled . '/_parked_' . $entry['id'] . '.conf';
        $vhostBefore = (string) file_get_contents($confPath);
        $linkBefore = (string) readlink($linkPath);
        $this->issuer->certExists = true;

        $result = $this->ops->revoke($entry);

        $this->assertStringContainsString('dicabut', $result['message']);
        $this->assertStringContainsString('tidak diubah', $result['message'], 'pesan menyatakan vhost tidak disentuh');
        $this->assertSame(['parkir.example.com'], $this->issuer->revoked);
        $this->assertFileExists($confPath, 'revoke tidak menghapus vhost');
        $this->assertSame($vhostBefore, (string) file_get_contents($confPath), 'revoke tidak menulis ulang vhost');
        $this->assertSame($linkBefore, (string) readlink($linkPath), 'symlink enabled tidak disentuh');
        // Hanya `write()` di awal yang me-reload; revoke tidak mengubah config.
        $this->assertSame(1, $this->reloader->calls, 'revoke tanpa perubahan config tidak me-reload Nginx');
    }

    /**
     * Revoke pada entri yang vhost-nya belum/tidak ada **tidak membuat** vhost
     * apa pun (kasus nyata: `delete()` menghapus vhost lebih dulu, lalu revoke).
     */
    public function testRevokeDoesNotCreateVhostWhenNoneExists(): void
    {
        $entry = $this->entry(['ssl_status' => 'active']);
        $this->issuer->certExists = true;

        $result = $this->ops->revoke($entry);

        $this->assertStringContainsString('dicabut', $result['message']);
        $this->assertSame(['parkir.example.com'], $this->issuer->revoked);
        $this->assertSame([], glob($this->conf . '/*') ?: [], 'revoke tidak membuat `_parked_*.conf`');
        $this->assertSame([], glob($this->enabled . '/*') ?: [], 'revoke tidak membuat symlink enabled');
        $this->assertDirectoryDoesNotExist($this->content->dirFor((string) $entry['id']));
        $this->assertSame(0, $this->reloader->calls, 'tanpa vhost tidak ada yang perlu di-reload');
    }

    /**
     * Idempoten: tanpa sertifikat di host ini, revoke tidak menjalankan certbot
     * dan tetap tidak menyentuh vhost.
     */
    public function testRevokeSkipsCertbotWhenCertificateMissing(): void
    {
        $entry = $this->entry(['ssl_status' => 'active']);
        $this->issuer->certExists = false;

        $this->ops->revoke($entry);

        $this->assertSame([], $this->issuer->revoked, 'certbot dilewati bila sertifikat tidak ada');
        $this->assertSame([], glob($this->conf . '/*') ?: []);
        $this->assertSame(0, $this->reloader->calls);
    }

    public function testUnsafeIdIsRejectedBeforeTouchingDisk(): void
    {
        try {
            $this->ops->write($this->entry(['id' => '../../etc/passwd']), '<h1>x</h1>');
            $this->fail('id tidak berpola pd_ harus ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Id domain parkir tidak valid', $e->getMessage());
        }

        $this->assertSame([], glob($this->conf . '/*') ?: []);
        $this->assertSame(0, $this->reloader->calls);
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function entry(array $overrides = []): array
    {
        return array_merge([
            'id' => 'pd_0123456789ab',
            'domain' => 'parkir.example.com',
            'mode' => 'html',
            'redirect_to' => null,
            'redirect_code' => 301,
            'server_id' => 'vps-1',
            'ssl_status' => 'disabled',
        ], $overrides);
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
