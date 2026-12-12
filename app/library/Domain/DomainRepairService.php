<?php
declare(strict_types=1);

namespace app\library\Domain;

use app\library\Deploy\DeployerFactory;
use app\library\Deploy\DeployerInterface;
use app\library\Deploy\ServerResolver;
use app\library\Deploy\SubdomainRebase;
use app\library\Storage\AppStore;
use app\library\Storage\ParkedDomainStore;
use Closure;
use Throwable;

/**
 * Perbaikan **record app lama** yang `subdomain`-nya masih berupa FQDN penuh
 * milik server sumber (pasca-migrasi antar-server versi lama).
 *
 * Dipakai CLI `php cli/relocate.php normalize-domains [--app=<id>]
 * [--dry-run] [--no-redirect] [--rewrite-vhosts]`. Per app yang terdeteksi
 * ({@see SubdomainRebase::detect()}) urutannya:
 *
 *  1. simpan `subdomain` = label + reset slot SSL subdomain persis seperti
 *     {@see \app\library\Nginx\NginxConfigGuard::applySubdomain()};
 *  2. tulis vhost di server app **saat ini** (best-effort — gagal ⇒ peringatan
 *     "jalankan Deploy Ulang", bukan kegagalan);
 *  3. hapus vhost lama di server sumber (hanya `kind=agent`; sumber lokal ⇒
 *     peringatan, host dashboard tidak disentuh);
 *  4. buat redirect Domain Parkir 301 domain lama → domain baru (kecuali
 *     `no_redirect`).
 *
 * `rewrite_vhosts` (`--rewrite-vhosts`) menambahkan langkah **tulis ulang
 * vhost** untuk app target yang **tidak** terdeteksi rebase (dengan `--app`
 * hanya app itu; tanpa `--app` semua app). Ini jalur pemulihan setelah state
 * dipulihkan/dimigrasikan: worker agent menegakkan guard SSL host-local
 * ({@see \app\library\SSL\SslStateGuard}) saat menulis vhost, sehingga vhost
 * 443 yang menunjuk sertifikat yang tidak ada di host itu dibersihkan dan
 * reload Nginx (yang tadinya gagal total) pulih. Best-effort: kegagalan tulis ⇒
 * peringatan "jalankan Deploy Ulang", bukan kegagalan; `dry_run` hanya
 * merencanakan (tanpa memanggil deployer).
 *
 * `custom_domain`/`custom_domains[]` **tidak** disentuh. Idempoten: setelah
 * normalisasi, `subdomain` berupa label sehingga `detect()` menghasilkan
 * `null` dan run berikutnya tidak melakukan apa pun.
 *
 * Record yang FQDN-nya kebetulan turunan server **lain** berdomain dasar sama
 * (domain efektif tidak berubah) dilewati untuk normalisasi/redirect: itu bukan
 * relokasi domain, dan menghapus vhost/redirect ke diri sendiri hanya
 * menimbulkan risiko. Vhost-nya tetap ditulis ulang bila `rewrite_vhosts`
 * aktif (tujuannya membersihkan config basi, bukan memindahkan domain).
 *
 * Seluruh dependensi berupa seam (`AppStore`, `ServerResolver`,
 * `ParkedDomainStore`, factory deployer, redirector) sehingga teruji tanpa
 * Docker/HTTP/Nginx. Tanpa state lintas-request dan tanpa secret di pesan.
 */
final class DomainRepairService
{
    /** @var Closure(array<string,mixed>):DeployerInterface|null */
    private readonly ?Closure $deployerFor;

    /** @var Closure(string,string,string,string,bool,bool):array{ok:bool,error:string}|null */
    private readonly ?Closure $redirector;

    /**
     * @param AppStore|null                        $apps        store app (seam uji path temp)
     * @param ServerResolver|null                  $resolver    registry server
     * @param ParkedDomainStore|null               $parked      store domain parkir (cek idempoten + default redirector)
     * @param callable|null                        $deployerFor `fn(array $app): DeployerInterface`
     * @param callable|null                        $redirector  `fn(string $old, string $new, string $source, string $actor, bool $issueSsl, bool $secure): array{ok:bool,error:string}`
     */
    public function __construct(
        private readonly ?AppStore $apps = null,
        private readonly ?ServerResolver $resolver = null,
        private readonly ?ParkedDomainStore $parked = null,
        ?callable $deployerFor = null,
        ?callable $redirector = null,
    ) {
        $this->deployerFor = $deployerFor !== null ? Closure::fromCallable($deployerFor) : null;
        $this->redirector = $redirector !== null ? Closure::fromCallable($redirector) : null;
    }

    /**
     * Normalisasi record subdomain lama (+ opsional tulis ulang vhost semua app).
     *
     * @param array{app_id?:mixed,dry_run?:mixed,no_redirect?:mixed,rewrite_vhosts?:mixed} $options
     * @return array{ok:bool,error:string,plans:array<int,array<string,mixed>>,warnings:array<int,string>}
     */
    public function repair(array $options = []): array
    {
        $appId = is_scalar($options['app_id'] ?? null) ? trim((string) $options['app_id']) : '';
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $noRedirect = (bool) ($options['no_redirect'] ?? false);
        $rewriteVhosts = (bool) ($options['rewrite_vhosts'] ?? false);

        $apps = $this->apps();
        $resolver = $this->resolver();

        $targets = [];
        if ($appId !== '') {
            $app = $apps->find($appId);
            if ($app === null) {
                return [
                    'ok' => false,
                    'error' => 'App tidak ditemukan: ' . $appId . '.',
                    'plans' => [],
                    'warnings' => [],
                ];
            }
            $targets[] = $app;
        } else {
            $targets = $apps->all();
        }

        $plans = [];
        $warnings = [];

        foreach ($targets as $app) {
            if (!is_array($app)) {
                continue;
            }

            $appIdRow = trim((string) ($app['id'] ?? ''));
            if ($appIdRow === '') {
                continue;
            }

            try {
                $plan = SubdomainRebase::detect($app, $resolver);

                // Domain efektif tidak berubah (mis. server lain memakai domain
                // dasar yang sama): ini bukan relokasi domain. Jangan sentuh
                // vhost server lain & jangan buat redirect ke dirinya sendiri.
                if ($plan !== null && $plan['new'] === $plan['old']) {
                    $plan = null;
                }

                if ($plan !== null) {
                    $plans[] = $this->applyPlan($app, $plan, $dryRun, $noRedirect, $warnings);
                } elseif ($rewriteVhosts) {
                    // App tanpa rebase tetap ditulis ulang vhost-nya: guard SSL
                    // host-local (di worker agent) membersihkan blok 443 basi
                    // sehingga reload Nginx yang tadinya gagal total pulih.
                    $plans[] = $this->rewritePlan($app, $dryRun, $warnings);
                }
            } catch (Throwable $e) {
                $warnings[] = 'App ' . ($appIdRow !== '' ? $appIdRow : '?') . ': ' . $e->getMessage();
            }
        }

        return ['ok' => true, 'error' => '', 'plans' => $plans, 'warnings' => $warnings];
    }

    /**
     * Tulis ulang vhost app di server tempat app berjalan (tanpa perubahan
     * domain/state), best-effort.
     *
     * Dipakai `rewrite_vhosts`: vhost dirender ulang dari state yang sudah
     * ditegakkan guard SSL host-local, sehingga blok `listen 443 ssl` yang
     * menunjuk sertifikat hilang (sisa migrasi/restore) hilang dan reload Nginx
     * pulih. Kegagalan tulis ⇒ peringatan "jalankan Deploy Ulang"; deployer
     * tidak pernah dipanggil saat `$dryRun`.
     *
     * @param array<string,mixed> $app
     * @param array<int,string>   $warnings ringkasan dimutasi
     * @return array<string,mixed>
     */
    private function rewritePlan(array $app, bool $dryRun, array &$warnings): array
    {
        $appId = trim((string) ($app['id'] ?? ''));
        $name = trim((string) ($app['name'] ?? ''));
        $serverId = AppStore::serverIdOf($app);
        $effective = app_subdomain_of($app);

        $row = [
            'app_id' => $appId,
            'name' => $name,
            'label' => trim((string) ($app['subdomain'] ?? '')),
            'old' => $effective,
            'new' => $effective,
            'server_id' => $serverId,
            'source_server_id' => '',
            'source_domain' => '',
            'actions' => [],
            'redirect' => null,
            'applied' => !$dryRun,
            'rewrite_only' => true,
        ];

        if ($dryRun) {
            $row['actions'][] = 'tulis ulang vhost di server saat ini (' . $serverId . ')';

            return $row;
        }

        try {
            $this->deployer($app)->writeNginxConfig($app);
            $row['actions'][] = 'vhost ditulis ulang di server ' . $serverId;
        } catch (Throwable $e) {
            $row['actions'][] = 'vhost gagal ditulis di server ' . $serverId;
            $warnings[] = 'App ' . ($name !== '' ? $name : $appId)
                . ': vhost gagal ditulis di server ' . $serverId . ' (' . $e->getMessage()
                . ') — jalankan Deploy Ulang.';
        }

        return $row;
    }

    /**
     * Jalankan (atau rencanakan) satu app.
     *
     * @param array<string,mixed> $app
     * @param array{label:string,old:string,new:string,source_server_id:string,source_domain:string} $plan
     * @param array<int,string>   $warnings ringkasan dimutasi
     * @return array<string,mixed>
     */
    private function applyPlan(array $app, array $plan, bool $dryRun, bool $noRedirect, array &$warnings): array
    {
        $appId = trim((string) ($app['id'] ?? ''));
        $name = trim((string) ($app['name'] ?? ''));
        $label = $plan['label'];
        $sourceServerId = $plan['source_server_id'];
        $oldEffective = $plan['old'];
        $newEffective = $plan['new'];

        $customDomain = trim((string) ($app['custom_domain'] ?? ''));
        $secure = ($customDomain !== '' && strtolower(trim((string) ($app['custom_ssl_status'] ?? ''))) === 'active')
            || strtolower(trim((string) ($app['ssl_status'] ?? ''))) === 'active';
        $issueSsl = strtolower(trim((string) ($app['ssl_status'] ?? ''))) === 'active';

        $sourceLocal = $this->isLocalServer($sourceServerId, $warnings, $name);
        $sourceSkipped = $sourceLocal !== false;

        $row = [
            'app_id' => $appId,
            'name' => $name,
            'label' => $label,
            'old' => $oldEffective,
            'new' => $newEffective,
            'source_server_id' => $sourceServerId,
            'source_domain' => $plan['source_domain'],
            'actions' => [],
            'redirect' => null,
            'applied' => !$dryRun,
        ];

        if ($dryRun) {
            $row['actions'][] = 'normalisasi subdomain: ' . $oldEffective . ' → ' . $label;
            $row['actions'][] = 'tulis vhost di server saat ini (' . AppStore::serverIdOf($app) . ')';
            $row['actions'][] = $sourceSkipped
                ? 'lewati hapus vhost lama (sumber '
                    . ($sourceLocal === true ? 'server lokal' : 'tidak dikenal') . ')'
                : 'hapus vhost lama di server sumber (' . $sourceServerId . ')';
            $row['actions'][] = $noRedirect
                ? 'lewati redirect (--no-redirect)'
                : 'redirect 301 ' . $oldEffective . ' → ' . (($secure || $issueSsl) ? 'https' : 'http')
                    . '://' . $newEffective;

            return $row;
        }

        $updated = $this->apps()->update($appId, static function (array &$state) use ($label): void {
            $state['subdomain'] = $label;
            // Sentuhan SSL identik dengan NginxConfigGuard::applySubdomain():
            // sertifikat lama terikat FQDN lama sehingga tidak boleh dipertahankan.
            $state['ssl_status'] = 'disabled';
            $state['ssl_stage'] = null;
            $state['ssl_message'] = null;
            $state['ssl_error'] = null;
            $state['ssl_expires_at'] = null;
            $state['needs_ssl'] = false;
        });
        $row['actions'][] = 'subdomain dinormalisasi: ' . $oldEffective . ' → ' . $label;

        try {
            $this->deployer($updated)->writeNginxConfig($updated);
            $row['actions'][] = 'vhost ditulis di server ' . AppStore::serverIdOf($updated);
        } catch (Throwable $e) {
            $warnings[] = 'App ' . ($name !== '' ? $name : $appId)
                . ': vhost di server saat ini gagal ditulis (' . $e->getMessage()
                . ') — jalankan Deploy Ulang/Rebuild.';
        }

        if ($sourceSkipped) {
            if ($sourceLocal === true) {
                $warnings[] = 'App ' . ($name !== '' ? $name : $appId)
                    . ': sumber domain lama adalah server lokal — vhost lama tidak dihapus & redirect parkir dilewati.';
                $row['actions'][] = 'lewati hapus vhost lama (sumber server lokal)';
            } else {
                $row['actions'][] = 'lewati hapus vhost lama (server sumber tidak dikenal)';
            }
        } else {
            $sourceDoc = $updated;
            $sourceDoc['server_id'] = $sourceServerId;
            $sourceDoc['subdomain'] = $oldEffective;
            try {
                $this->deployer($sourceDoc)->removeNginxConfig($sourceDoc);
                $row['actions'][] = 'vhost lama dihapus di server ' . $sourceServerId;
            } catch (Throwable $e) {
                $warnings[] = 'App ' . ($name !== '' ? $name : $appId)
                    . ': vhost lama di server ' . $sourceServerId . ' gagal dihapus (' . $e->getMessage()
                    . ') — hapus manual agar tidak ada dua server_name.';
            }
        }

        if ($noRedirect) {
            $row['actions'][] = 'redirect dilewati (--no-redirect)';

            return $row;
        }

        if ($sourceSkipped) {
            return $row;
        }

        $existing = $this->parked()->byDomain($oldEffective);
        if ($existing !== null) {
            $row['redirect'] = [
                'ok' => true,
                'error' => '',
                'id' => trim((string) ($existing['id'] ?? '')),
                'note' => 'sudah terparkir',
            ];
            $row['actions'][] = 'redirect sudah ada (' . (string) ($existing['id'] ?? '-') . ')';

            return $row;
        }

        $result = $this->redirect(
            $oldEffective,
            $newEffective,
            $sourceServerId,
            'repair:normalize-domains',
            $issueSsl,
            $secure
        );
        $row['redirect'] = $result;

        if (($result['ok'] ?? false) === true) {
            $row['actions'][] = 'redirect 301 ' . $oldEffective . ' → ' . (($secure || $issueSsl) ? 'https' : 'http')
                . '://' . $newEffective;
            $sslWarning = trim((string) ($result['error'] ?? ''));
            if ($sslWarning !== '') {
                $warnings[] = 'App ' . ($name !== '' ? $name : $appId) . ': ' . $sslWarning;
            }
        } else {
            $warnings[] = 'App ' . ($name !== '' ? $name : $appId) . ': redirect ' . $oldEffective . ' gagal dibuat: '
                . (trim((string) ($result['error'] ?? '')) !== '' ? trim((string) $result['error']) : 'alasan tidak dilaporkan');
        }

        return $row;
    }

    /**
     * Apakah server sumber `kind=local`. `null` = server tidak dikenal (sudah
     * dicatat sebagai peringatan); pemanggil memperlakukan `null` seperti
     * "lewati" agar host asing tidak pernah disentuh tebakan.
     *
     * @param array<int,string> $warnings ringkasan dimutasi (server tak dikenal)
     */
    private function isLocalServer(string $serverId, array &$warnings, string $appName): ?bool
    {
        try {
            $server = $this->resolver()->resolve($serverId);
        } catch (Throwable $e) {
            $warnings[] = 'App ' . ($appName !== '' ? $appName : '?') . ': server sumber ' . $serverId
                . ' tidak dikenal (' . $e->getMessage() . ') — vhost lama & redirect dilewati.';

            return null;
        }

        return ServerResolver::isLocal($server);
    }

    /**
     * @return array{ok:bool,error:string,id:string}
     */
    private function redirect(
        string $oldFqdn,
        string $newFqdn,
        string $sourceServerId,
        string $actorId,
        bool $issueSsl,
        bool $secure,
    ): array {
        if ($this->redirector !== null) {
            $result = ($this->redirector)($oldFqdn, $newFqdn, $sourceServerId, $actorId, $issueSsl, $secure);

            return [
                'ok' => ($result['ok'] ?? false) === true,
                'error' => trim((string) ($result['error'] ?? '')),
                'id' => trim((string) ($result['id'] ?? '')),
            ];
        }

        return (new OldDomainRedirector($this->parked, null, $this->apps, $this->resolver))
            ->create($oldFqdn, $newFqdn, $sourceServerId, $actorId, $issueSsl, $secure);
    }

    /**
     * @param array<string,mixed> $app
     */
    private function deployer(array $app): DeployerInterface
    {
        if ($this->deployerFor !== null) {
            return ($this->deployerFor)($app);
        }

        return DeployerFactory::createForApp($app);
    }

    private function apps(): AppStore
    {
        return $this->apps ?? new AppStore();
    }

    private function resolver(): ServerResolver
    {
        return $this->resolver ?? new ServerResolver();
    }

    private function parked(): ParkedDomainStore
    {
        return $this->parked ?? new ParkedDomainStore();
    }
}
