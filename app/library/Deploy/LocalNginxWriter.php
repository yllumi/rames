<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Docker\AppPorts;
use app\library\Domain\AppDomains;
use app\library\Nginx\NginxConfigGenerator;
use app\library\Nginx\NginxRoutes;
use app\library\Nginx\NginxUploadLimit;

/**
 * Penyusun & penulis config Nginx untuk deployer lokal (vhost per app, server
 * block domain/alias, prasyarat tulis direktori Nginx).
 *
 * Renderer disuntikkan pemanggil pada `writeNginxConfig()` agar override
 * `LocalDeployer::renderNginxConfig()` tetap dihormati. Tanpa state
 * lintas-pemakaian.
 */
final class LocalNginxWriter
{
    public function __construct(
        private readonly NginxConfigGenerator $nginx,
        private readonly LocalAppFiles $files,
    ) {
    }

    /**
     * Konten config Nginx app (vhost primary + server block domain/alias).
     */
    public function renderNginxConfig(array $app): string
    {
        $hostPort = $this->files->primaryHostPort($app);

        // Rute proxy tambahan (apps.json: nginx_routes). all() toleran data
        // rusak → [] sehingga data lama/rusak tidak menggagalkan deploy.
        $routes = NginxRoutes::all($app);

        // Batas unggah Nginx per app (apps.json: nginx_upload_limit_mb);
        // fromApp() toleran data rusak → 0 = tanpa direktif (default host).
        return $this->nginx->render(
            $hostPort,
            $this->domainServerBlocks($app),
            $routes,
            NginxUploadLimit::fromApp($app)
        );
    }

    /**
     * Server block domain app, dalam urutan render:
     *  1. **subdomain** — melayani app bila app tidak punya `custom_domain`
     *     (perilaku default), selain itu redirect 301 ke custom domain utama;
     *  2. **custom domain utama** — melayani app (hanya bila ada);
     *  3. **domain tambahan** (`apps.json.custom_domains[]`) — satu serve block
     *     per alias, mem-proxy ke host port primary app (bukan redirect) atau ke
     *     host port lain yang dipilih user untuk alias itu
     *     (`target_host_port`, mis. service kedua app), dengan status SSL
     *     sendiri: blok `listen 443 ssl` dirender hanya bila status slot
     *     `alias:<domain>` bernilai `active`, sehingga generator memakai path
     *     cert `/etc/letsencrypt/live/<alias>/`.
     *
     * Pilihan target alias yang sudah tidak dipublikasikan app (port dihapus
     * setelah alias dibuat) otomatis kembali ke host port primary —
     * {@see AppDomains::aliasTargetPort()} yang memutuskan, bukan deployer.
     *
     * Keberadaan alias **tidak** mengubah blok subdomain/domain utama (target
     * redirect tetap domain utama). Alias yang kebetulan sama dengan subdomain
     * atau domain utama (data rusak hasil sunting manual) dilewati: server_name
     * ganda membuat nginx memakai blok pertama & menulis warning saat reload.
     *
     * @param array<string,mixed> $app
     * @return array<int,array{server_name:string,ssl?:bool,redirect_to?:string,port?:int}>
     */
    private function domainServerBlocks(array $app): array
    {
        // Subdomain efektif (field `subdomain` app bila ada, selain itu `name`).
        $subdomain = app_subdomain_of($app);
        $customDomain = (string) ($app['custom_domain'] ?? '');
        $servers = [];

        if ($customDomain === '') {
            // Tanpa custom domain: subdomain melayani app (perilaku default).
            $servers[] = ['server_name' => $subdomain, 'ssl' => ($app['ssl_status'] ?? null) === 'active'];
        } else {
            // Dengan custom domain: subdomain redirect (301) ke custom domain,
            // custom domain melayani app. Redirect pakai https bila SSL custom
            // aktif, selain itu http agar tidak memutus akses sebelum cert
            // terpasang. Subdomain redirect ikut di-SSL-kan bila SSL subdomain
            // (`ssl_status`) aktif — user bisa memilih SSL untuk subdomain dan
            // custom domain sekaligus. Bila belum aktif, redirect tetap HTTP
            // (lihat generator).
            $customSsl = ($app['custom_ssl_status'] ?? null) === 'active';
            $target = ($customSsl ? 'https://' : 'http://') . $customDomain;
            $subdomainSsl = ($app['ssl_status'] ?? null) === 'active';

            $servers[] = ['server_name' => $subdomain, 'redirect_to' => $target, 'ssl' => $subdomainSsl];
            $servers[] = ['server_name' => $customDomain, 'ssl' => $customSsl];
        }

        $taken = [AppDomains::normalizeDomain($subdomain)];
        if ($customDomain !== '') {
            $taken[] = AppDomains::normalizeDomain($customDomain);
        }

        foreach (AppDomains::aliases($app) as $alias) {
            // aliases() sudah menormalkan/menyaring domain tidak valid.
            $domain = (string) ($alias['domain'] ?? '');
            if ($domain === '' || in_array($domain, $taken, true)) {
                continue;
            }
            $taken[] = $domain;

            $block = [
                'server_name' => $domain,
                'ssl' => AppDomains::status($app, AppDomains::ALIAS_SLOT_PREFIX . $domain)['ssl_status'] === 'active',
            ];
            // Target per-domain (host port service lain app yang sama); 0 =
            // primary, yaitu perilaku default alias.
            $target = AppDomains::aliasTargetPort($app, $domain);
            if ($target > 0) {
                $block['port'] = $target;
            }
            $servers[] = $block;
        }

        return $servers;
    }

    /**
     * Tulis vhost app.
     *
     * App tanpa host port terpublish (mis. service database yang sengaja tidak
     * di-publish ke host) tidak punya target `proxy_pass`: tidak dibuatkan
     * vhost/subdomain. Config lama dibuang supaya tidak menyisakan vhost yang
     * menunjuk port mati — deploy TIDAK gagal karena kondisi ini (SPECS §7.2).
     *
     * @param callable(array):string $render renderer milik pemanggil
     */
    public function writeNginxConfig(array $app, callable $render): void
    {
        if (!AppPorts::hasHostPort($app)) {
            $this->removeNginxConfig($app);
            return;
        }

        $this->nginx->write($app['name'], $render($app));
    }

    /**
     * Prasyarat tulis direktori Nginx (fail-fast) — hanya bila app ini memang
     * akan punya port yang di-proxy: dari container yang sudah ada
     * (`AppPorts::hasHostPort`) atau dari deklarasi `ports:` compose (deploy
     * pertama, sebelum container ada). App tanpa port tidak menyentuh direktori
     * Nginx sama sekali, sehingga direktori Nginx yang tidak tersedia / tidak
     * writable tidak menggagalkan deploy-nya.
     *
     * @param array<int,string> $files
     */
    public function ensureNginxPrecondition(array $app, string $dir, array $files): void
    {
        if (AppPorts::hasHostPort($app) || ComposeSource::declaresPorts($dir, $files)) {
            $this->nginx->ensureWritable();
        }
    }

    public function removeNginxConfig(array $app): void
    {
        $this->nginx->remove($app['name']);
    }
}
