<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Storage\AppStore;

/**
 * Deteksi **record subdomain lama** yang nilainya masih berupa FQDN penuh milik
 * server **lain** (server sumber), lalu turunkan labelnya.
 *
 * Latar masalah (migrasi antar-server): `apps.json` versi lama menyimpan
 * `subdomain` sebagai FQDN (`wasender.web.appdata.id`). Helper
 * `app_subdomain_of()` menghormati nilai bertitik apa adanya, sehingga setelah
 * `server_id` dipindah ke server lain app **tidak** berpindah domain — FQDN
 * lama tetap dipakai dan domain server baru tidak pernah dipakai.
 *
 * Kelas ini murni analisis (**tanpa I/O tulis**, hanya baca registry server):
 *
 *  - `subdomain` kosong / berupa label (tanpa titik) ⇒ `null` (tidak perlu
 *    rebase);
 *  - kandidat domain = `ServerResolver::domainFor($server)` setiap server
 *    **selain** server pemilik app saat ini; server lokal yang `domain`-nya
 *    kosong memakai `config('deploy.app_domain')`;
 *  - dipilih sufiks **terpanjang** yang cocok (`.` + domain) dan prefix-nya
 *    harus label sah ({@see app_subdomain_valid()});
 *  - tanpa kandidat ⇒ `null` — FQDN yang bukan turunan server mana pun
 *    dihormati apa adanya (perilaku lama).
 *
 * Statik & stateless supaya aman dipakai worker Webman persistent maupun CLI.
 */
final class SubdomainRebase
{
    /**
     * Deteksi rebase subdomain satu app.
     *
     * "Server milik app" ditentukan `server_id` **dokumen yang dikirim**. Jalur
     * migrasi sengaja mengirim probe dengan `server_id` = server tujuan
     * (record belum diubah) supaya server **sumber** tetap menjadi kandidat;
     * `DomainRepairService` mengirim dokumen apa adanya (app sudah di server
     * baru sehingga server sumber yang tersisa sebagai kandidat).
     *
     * @param array<string,mixed> $app dokumen app (nilai `subdomain` diperiksa apa adanya)
     * @param ServerResolver|null $resolver registry server (seam uji; null = store default)
     * @return array{label:string,old:string,new:string,source_server_id:string,source_domain:string}|null
     */
    public static function detect(array $app, ?ServerResolver $resolver = null): ?array
    {
        $sub = strtolower(trim((string) ($app['subdomain'] ?? '')));
        if ($sub === '' || !str_contains($sub, '.')) {
            return null;
        }

        $resolver ??= new ServerResolver();
        $ownServerId = AppStore::serverIdOf($app);

        $best = null;
        foreach ($resolver->all() as $server) {
            if (!is_array($server)) {
                continue;
            }
            $serverId = trim((string) ($server['id'] ?? ''));
            if ($serverId === '' || $serverId === $ownServerId) {
                continue;
            }

            $domain = self::domainOf($server);
            if ($domain === '') {
                continue;
            }

            $suffix = '.' . $domain;
            if (!str_ends_with($sub, $suffix)) {
                continue;
            }

            $label = substr($sub, 0, -strlen($suffix));
            if ($label === '' || !app_subdomain_valid($label)) {
                continue;
            }

            // Sufiks terpanjang menang: `web.appdata.id` mengalahkan
            // `appdata.id` untuk `wasender.web.appdata.id`.
            if ($best === null || strlen($domain) > strlen((string) $best['domain'])) {
                $best = ['label' => $label, 'domain' => $domain, 'server_id' => $serverId];
            }
        }

        if ($best === null) {
            return null;
        }

        $newDomain = strtolower(trim(ServerResolver::domainForAppOrLocal($app, $resolver)));

        return [
            'label' => (string) $best['label'],
            'old' => $sub,
            'new' => (string) $best['label'] . '.' . $newDomain,
            'source_server_id' => (string) $best['server_id'],
            'source_domain' => (string) $best['domain'],
        ];
    }

    /**
     * Domain dasar efektif satu baris server; server lokal ber-`domain` kosong
     * memakai `config('deploy.app_domain')` (sama dengan fallback
     * {@see ServerResolver::domainFor()}, ditulis eksplisit di sini agar niat
     * aturan terbaca).
     *
     * @param array<string,mixed> $server
     */
    private static function domainOf(array $server): string
    {
        $domain = strtolower(rtrim(trim(ServerResolver::domainFor($server)), '.'));

        if (ServerResolver::isLocal($server) && trim((string) ($server['domain'] ?? '')) === '') {
            $configured = strtolower(rtrim(trim((string) config('deploy.app_domain', '')), '.'));

            return $configured !== '' ? $configured : $domain;
        }

        return $domain;
    }
}
