<?php
declare(strict_types=1);

namespace app\library\Nginx;

use app\library\Domain\ParkedDomainContent;
use app\library\SSL\SslIssuer;
use RuntimeException;
use Throwable;

/**
 * Aksi tulis **host pemilik** domain parkir: vhost `_parked_{id}.conf`, berkas
 * konten HTML, reload Nginx, dan sertifikat Let's Encrypt.
 *
 * Kelas ini dijalankan **di server agent** (worker `cli/deploy.php` mode
 * `parked_nginx_write|parked_nginx_remove|parked_ssl_issue|parked_ssl_revoke`).
 * Semua path berasal dari konfigurasi server itu sendiri (`deploy.parked_root`,
 * `deploy.ssl_webroot`, `deploy.letsencrypt_path`, `deploy.nginx_*`), **tidak
 * pernah** dari payload — payload hanya membawa id/domain/mode/redirect/HTML
 * (lihat {@see \app\library\Domain\ParkedJobPayload}), sehingga tidak ada path
 * traversal.
 *
 * Semua method **melempar** `RuntimeException` berbahasa Indonesia saat gagal
 * (tidak menelan galat seperti `ParkedSslIssuer` di control plane, karena di
 * sini tidak ada state yang perlu ditandai — kegagalan harus terlihat di
 * rekaman job agent dan log worker).
 *
 * Pembagian tanggung jawab yang mengikat:
 *  - **vhost** (`_parked_{id}.conf`, symlink, berkas konten) ⇒ `write()` /
 *    `remove()` saja;
 *  - **sertifikat** ⇒ `issueSsl()` (butuh vhost ber-443 ⇒ menulis ulang) dan
 *    `revoke()` (murni certbot; vhost tidak disentuh — lihat docblock-nya).
 */
final class ParkedNginxOps
{
    public function __construct(
        private readonly ParkedNginxConfig $config,
        private readonly ParkedDomainContent $content,
        private readonly NginxReloader $reloader,
        private readonly SslIssuer $issuer,
        private readonly string $webroot,
        private readonly string $letsencryptPath,
    ) {
    }

    /**
     * Tulis vhost (+ konten bila mode `html`) lalu reload Nginx.
     *
     * @param array<string,mixed> $entry
     * @param string              $html  isi halaman statis; `''` = jangan sentuh berkas konten
     * @return array{message:string}
     */
    public function write(array $entry, string $html): array
    {
        $id = self::idOf($entry);

        if ($html !== '') {
            $this->content->write($id, $html);
        }

        $this->config->write($entry, $this->content->dirFor($id), $this->webroot, $this->letsencryptPath);
        $this->reload();

        return ['message' => 'Vhost domain parkir ditulis & Nginx dimuat ulang.'];
    }

    /**
     * Hapus vhost + berkas konten lalu reload Nginx (idempoten).
     *
     * @param array<string,mixed> $entry
     * @return array{message:string}
     */
    public function remove(array $entry): array
    {
        $id = self::idOf($entry);

        $this->config->remove($id);
        $this->content->remove($id);
        $this->reload();

        return ['message' => 'Vhost domain parkir dihapus & Nginx dimuat ulang.'];
    }

    /**
     * Terbitkan sertifikat (certbot) lalu tulis ulang vhost ber-443 + reload.
     *
     * Idempoten: certbot dilewati bila sertifikat domain sudah ada di host ini,
     * sehingga tombol Retry juga merekonsiliasi kegagalan tulis/reload
     * sebelumnya tanpa memakan rate limit Let's Encrypt.
     *
     * @param array<string,mixed> $entry
     * @param string              $html  isi konten (mode `html`) agar berkas di sini ikut tersinkron; `''` = biarkan
     * @return array{message:string,expires_at:?string}
     */
    public function issueSsl(array $entry, string $html): array
    {
        $id = self::idOf($entry);
        $domain = self::domainOf($entry);
        if (!SslIssuer::isPublicDomain($domain)) {
            throw new RuntimeException(
                'Domain ' . $domain . ' bukan domain publik — SSL otomatis tidak didukung di server ini.'
            );
        }

        if ($html !== '') {
            $this->content->write($id, $html);
        }

        if (!$this->issuer->certExists($domain)) {
            $this->issuer->issue($domain);
        }

        $expires = null;
        try {
            $expires = $this->issuer->certExpiry($domain);
        } catch (Throwable) {
            // Tanggal kedaluwarsa bersifat informatif; jangan gagalkan alur.
        }

        $entry['ssl_status'] = 'active';
        $this->config->write($entry, $this->content->dirFor($id), $this->webroot, $this->letsencryptPath);
        $this->reload();

        return [
            'message' => 'Sertifikat ' . $domain . ' terbit & vhost SSL ditulis.',
            'expires_at' => $expires,
        ];
    }

    /**
     * Cabut sertifikat Let's Encrypt entri — **murni operasi sertifikat**:
     * vhost `_parked_{id}.conf`, symlink enabled, dan berkas konten **tidak
     * disentuh** (tidak ditulis, tidak dihapus) dan Nginx **tidak** di-reload
     * karena tidak ada config yang berubah.
     *
     * Vhost hanya dikelola {@see self::write()}/{@see self::remove()}. Menulis
     * ulang vhost di sini adalah regresi yang terbukti: pemanggil revoke adalah
     * `ParkedDomainManager::delete()` (vhost sudah dihapus sebelum revoke ⇒
     * vhost basi hidup lagi dengan `root` ke direktori konten yang sudah
     * hilang) dan rename domain (vhost sudah ditulis dengan domain **baru** ⇒
     * `server_name` lama kembali).
     *
     * Idempoten: certbot dilewati bila sertifikat domain tidak ada di host ini.
     *
     * @param array<string,mixed> $entry
     * @return array{message:string}
     */
    public function revoke(array $entry): array
    {
        $domain = self::domainOf($entry);

        if ($this->issuer->certExists($domain)) {
            $this->issuer->revoke($domain);
        }

        return ['message' => 'Sertifikat ' . $domain . ' dicabut; vhost domain parkir tidak diubah.'];
    }

    /**
     * Reload Nginx host ini; gagal ⇒ melempar (config invalid harus terlihat di
     * rekaman job, bukan didiamkan).
     */
    private function reload(): void
    {
        $result = $this->reloader->reload();
        if (($result['ok'] ?? false) === true) {
            return;
        }

        $reason = trim((string) ($result['error'] ?? ''));

        throw new RuntimeException(
            'Config Nginx ditolak di server ini: ' . ($reason !== '' ? $reason : 'nginx menolak config baru')
        );
    }

    /**
     * @param array<string,mixed> $entry
     *
     * @throws RuntimeException id tidak berpola aman (path traversal)
     */
    private static function idOf(array $entry): string
    {
        $id = is_scalar($entry['id'] ?? null) ? trim((string) $entry['id']) : '';
        ParkedNginxConfig::fileName($id); // validasi bentuk id (melempar bila tidak sah)

        return $id;
    }

    /**
     * @param array<string,mixed> $entry
     */
    private static function domainOf(array $entry): string
    {
        $domain = strtolower(trim(is_scalar($entry['domain'] ?? null) ? (string) $entry['domain'] : ''));
        if ($domain === '') {
            throw new RuntimeException('Entri domain parkir tanpa domain tidak bisa diproses di server ini.');
        }

        return $domain;
    }
}
