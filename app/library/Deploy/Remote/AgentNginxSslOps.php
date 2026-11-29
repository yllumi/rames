<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Agent\AgentError;
use app\library\Deploy\ServerResolver;
use RuntimeException;

/**
 * Nginx & SSL app **di server agent** (F2): perakitan config dibaca dari agent,
 * tulis/hapus vhost & reload = job `nginx_*`, sertifikat = job `ssl_*`.
 *
 * Hasil pemecahan `AgentDeployer` (facade `app\library\Deploy\AgentDeployer`).
 * Direktori Nginx/certbot host control plane **tidak pernah** disentuh.
 */
final class AgentNginxSslOps extends AgentService
{
    public function __construct(AgentContext $ctx, private readonly AgentJobRunner $jobs)
    {
        parent::__construct($ctx);
    }

    /**
     * Config Nginx app **sebagaimana dirakit di server agent** (`GET /apps/{id}/nginx`)
     * — perakitan memakai library yang sama di sana, jadi path webroot/letsencrypt
     * dan domain efektif server itu yang dipakai, bukan milik control plane.
     *
     * @param array<string,mixed> $app
     * @throws AgentError       transport/HTTP ke agent atau respons tanpa `config`
     * @throws RuntimeException app tanpa `id`, atau server agent tanpa `domain`
     */
    public function renderNginxConfig(array $app): string
    {
        $this->assertDomainBaseOrFail($app);
        $appId = $this->appId($app);

        try {
            $data = $this->ctx->client->get('/apps/' . rawurlencode($appId) . '/nginx');
        } catch (AgentError $e) {
            throw new AgentError(
                $this->label() . ": config Nginx app `{$appId}` gagal dirakit di server agent: "
                . $this->sanitize($e->getMessage()),
                $e->reason
            );
        }

        $config = $data['config'] ?? $data['data']['config'] ?? null;
        if (!is_string($config) || trim($config) === '') {
            throw AgentError::badResponse(
                $this->label() . ": agent tidak mengembalikan config Nginx app `{$appId}` (kontrak: `{code:0, config}`)."
            );
        }

        return $config;
    }

    /**
     * Tulis/segarkan vhost app **di server agent** (job `nginx_write`).
     *
     * Agent yang memutuskan bentuk config (termasuk membuang vhost bila app tidak
     * mem-publish port host) karena di sana container app diamati — control plane
     * tidak menyalin logika itu.
     *
     * @param array<string,mixed> $app
     */
    public function writeNginxConfig(array $app): void
    {
        $this->assertDomainBaseOrFail($app);
        $this->jobs->runJob('nginx_write', $app, null, [], false);
    }

    /**
     * Hapus vhost app **di server agent** (job `nginx_remove`).
     *
     * Tidak ada pemeriksaan domain di sini dengan sengaja: penghapusan harus
     * selalu bisa dilakukan (kalau tidak, vhost basi akan tertinggal).
     *
     * @param array<string,mixed> $app
     */
    public function removeNginxConfig(array $app): void
    {
        $this->jobs->runJob('nginx_remove', $app, null, [], false);
    }

    /**
     * Reload Nginx **di server agent** (job `nginx_reload`, memakai
     * `NginxReloader` milik agent).
     *
     * Reload bersifat host-wide di server itu; `$app` hanya konteks job/audit
     * (setiap `POST /jobs` memang selalu membawa app).
     *
     * @param array<string,mixed> $app
     * @param callable|null       $logger callable(string $stage, string $message): void
     */
    public function reloadNginx(array $app, ?callable $logger = null): void
    {
        $this->assertDomainBaseOrFail($app);
        $this->jobs->runJob('nginx_reload', $app, $logger, [], false);
    }

    /**
     * Terbitkan sertifikat SSL untuk `$domain` **di server agent** (job
     * `ssl_issue`): certbot + `/etc/letsencrypt` server itu, lalu agent menulis
     * ulang vhost & reload Nginx-nya sendiri.
     *
     * Kredensial DNS (mis. Cloudflare) **tidak pernah** ikut payload: agent
     * memakai berkas kredensial yang sudah ada di server itu (`CLOUDFLARE_CREDS`
     * pada konfigurasi agent) — pilihan sadar supaya secret tidak melintas HTTP,
     * tidak masuk rekaman job, dan tidak muncul di log/UI.
     *
     * @param array<string,mixed> $app
     * @param callable|null       $logger callable(string $stage, string $message): void
     * @throws RuntimeException app tanpa `id`, domain tak sah, server agent tanpa `domain`
     */
    public function issueSsl(array $app, string $domain, ?callable $logger = null): void
    {
        $this->runSslJob('ssl_issue', $app, $domain, $logger);
    }

    /**
     * Cabut (revoke) sertifikat `$domain` **di server agent** (job `ssl_revoke`)
     * lalu agent menulis ulang vhost tanpa SSL.
     *
     * @param array<string,mixed> $app
     * @param callable|null       $logger callable(string $stage, string $message): void
     */
    public function revokeSsl(array $app, string $domain, ?callable $logger = null): void
    {
        $this->runSslJob('ssl_revoke', $app, $domain, $logger);
    }

    /**
     * Job SSL (`ssl_issue`/`ssl_revoke`) di server agent — domain divalidasi di
     * sini (bentuk, bukan keberadaannya di app; itu tugas worker agent yang
     * memegang dokumen app) lalu dikirim sebagai satu-satunya field payload
     * tambahan.
     *
     * Kredensial DNS **tidak pernah** ikut: agent memakai berkas kredensial yang
     * sudah ada di server itu (`CLOUDFLARE_CREDS`-nya sendiri) — lihat
     * {@see self::issueSsl()}. Payload di sisi agent juga dibatasi whitelist
     * (`AgentJobController`), jadi kunci asing apa pun tidak masuk rekaman job.
     *
     * @param array<string,mixed> $app
     * @param callable|null       $logger
     * @throws RuntimeException domain kosong/tak sah, app tanpa id, server tanpa `domain`
     */
    private function runSslJob(string $op, array $app, string $domain, ?callable $logger): void
    {
        $domain = self::sslDomain($domain);

        $this->assertDomainBaseOrFail($app);
        $this->jobs->runJob($op, $app, $logger, ['domain' => $domain], false);
    }

    /**
     * Normalisasi + validasi bentuk domain SSL (fail-fast sebelum HTTP):
     * FQDN huruf kecil, tanpa skema/path/port/whitespace, ≤253 karakter.
     *
     * Keberlakuan domain terhadap app (subdomain bawaan vs custom domain)
     * diputuskan worker di server agent, yang memegang dokumen app-nya.
     *
     * @throws RuntimeException bentuk domain tidak sah
     */
    private static function sslDomain(string $domain): string
    {
        $domain = strtolower(rtrim(trim($domain), '.'));

        $label = $domain === '' ? '(kosong)' : $domain;
        if ($domain === '' || strlen($domain) > 253
            || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $domain) !== 1) {
            throw new RuntimeException(
                "Domain SSL `{$label}` tidak sah (harus FQDN tanpa skema/path/port). Penerbitan dibatalkan "
                . 'di control plane sebelum menyentuh server agent.'
            );
        }

        return $domain;
    }

    /**
     * Fail-fast domain server agent (kontrak F2 §5) — lihat
     * {@see self::assertDomainBase()}.
     *
     * @param array<string,mixed> $app dokumen app yang akan ditulis vhost/SSL-nya
     */
    private function assertDomainBaseOrFail(array $app = []): void
    {
        self::assertDomainBase($this->ctx->server, $app);
    }

    /**
     * Fail-fast kontrak F2 §5: server `kind=agent` **wajib** punya `domain`
     * (`APP_DOMAIN` server itu) sebelum vhost/SSL dibuat untuk app yang memakai
     * **subdomain bawaan**-nya.
     *
     * Tanpa itu domain efektif akan diisi `APP_DOMAIN` control plane — domain
     * milik server **lain** — sehingga vhost & permintaan sertifikat di agent
     * menunjuk domain yang salah. Lebih baik menolak dengan pesan yang meminta
     * admin mengisi domain server itu.
     *
     * Pengecualian: app ber-`custom_domain` tidak butuh domain dasar server
     * (vhost-nya domain custom itu) — hanya blok redirect subdomain yang memakai
     * domain server, dan itu tidak melayani app.
     *
     * Dipakai juga `SslController`/`cli/ssl.php` **sebelum** efek samping apa pun
     * (menandai status / meluncurkan worker), dan oleh operasi yang menulis vhost
     * di agent (deploy/rebuild/rollback/apply, nginx_*, ssl_*), sehingga satu
     * aturan hanya ada di satu tempat.
     *
     * @param array<string,mixed> $server dokumen server
     * @param array<string,mixed> $app    dokumen app (opsional; bila ber-`custom_domain`
     *                                    tidak butuh domain dasar server)
     * @throws RuntimeException server agent tanpa `domain` terisi
     */
    public static function assertDomainBase(array $server, array $app = []): void
    {
        if (ServerResolver::isLocal($server) || trim((string) ($server['domain'] ?? '')) !== '') {
            return;
        }

        if (trim((string) ($app['custom_domain'] ?? '')) !== '') {
            return;
        }

        $name = trim((string) ($server['name'] ?? ''));
        $id = trim((string) ($server['id'] ?? ''));
        $label = match (true) {
            $name !== '' && $id !== '' => "Server \"{$name}\" ({$id})",
            $name !== '' => "Server \"{$name}\"",
            $id !== '' => "Server ({$id})",
            default => 'Server tanpa id',
        };

        throw new RuntimeException(
            $label . ' belum mengisi APP_DOMAIN (`domain`). Vhost & SSL untuk app di server itu '
            . 'tidak bisa dibuat dengan domain yang benar — isi domain server itu di halaman Servers (admin), lalu ulangi.'
        );
    }
}
