<?php
declare(strict_types=1);

namespace app\library\SSL;

use app\library\Domain\AppDomains;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use Throwable;

/**
 * Penjaga **konsistensi status SSL dengan keberadaan sertifikat di host ini**.
 *
 * Sertifikat Let's Encrypt bersifat **host-local**: berkasnya ada di
 * `{deploy.letsencrypt_path}/live/{domain}/` milik server yang menerbitkannya.
 * Metadata SSL di `apps.json` (`ssl_status`/`custom_ssl_status`/alias
 * `custom_domains[].ssl_status`) ikut tersalin saat migrasi/restore/clone state,
 * sedangkan `/etc/letsencrypt` **tidak** ikut pindah. Akibatnya vhost 443
 * dirender dari status `active` yang basi ⇒ `nginx -t` di host itu gagal
 * (`cannot load certificate "/etc/letsencrypt/live/<domain>/fullchain.pem"`),
 * dan kegagalan itulah yang membuat **semua** penulisan vhost/reload berikutnya
 * ikut gagal (domain baru berakhir di "Welcome to Nginx").
 *
 * Karena itu, di server tempat worker Nginx/SSL berjalan, status slot yang
 * `active` tetapi sertifikatnya tidak ada dinonaktifkan **sebelum** vhost
 * dirender ({@see \app\library\Deploy\LocalNginxWriter} tidak diubah: renderer
 * tetap murni membaca status). Guard hanya berlaku untuk app yang hosted di
 * host ini (`server_id` = `local`, normalisasi proyeksi agent); app server
 * agent yang dimuat worker control plane dilewati. Domain (`subdomain`,
 * `custom_domain`, `custom_domains[].domain`) **tidak** disentuh — user
 * tinggal menerbitkan ulang dari halaman Domain.
 *
 * Kelas ini best-effort: kegagalan baca/tulis store tidak pernah melempar
 * keluar (dilaporkan sebagai peringatan), karena tujuannya memulihkan jalur
 * reload Nginx, bukan menambah titik gagal baru.
 */
final class SslStateGuard
{
    /** Field status slot yang di-reset saat sertifikatnya terbukti tidak ada. */
    private const RESET_FIELDS = [
        'ssl_status' => 'disabled',
        'ssl_stage' => null,
        'ssl_message' => null,
        'ssl_error' => null,
        'ssl_expires_at' => null,
    ];

    private ?SslIssuer $issuer;

    public function __construct(?SslIssuer $issuer = null)
    {
        $this->issuer = $issuer;
    }

    /**
     * Nonaktifkan slot SSL app yang statusnya `active` tetapi sertifikatnya
     * tidak ada di host ini.
     *
     * Slot yang diperiksa: subdomain (`ssl`), domain utama (`custom_ssl`), dan
     * setiap domain tambahan (`alias:<domain>`) — semuanya lewat pemetaan
     * domain/slot tunggal {@see AppDomains::domainOfSlot()}. Slot tanpa domain
     * (mis. `custom_ssl` aktif padahal `custom_domain` kosong) ikut
     * dinonaktifkan: vhost 443 untuk domain kosong tidak mungkin valid.
     *
     * Penulisan store hanya terjadi bila ada slot yang benar-benar direset,
     * sehingga pemanggilan berulang idempoten (tidak menyentuh `updated_at`).
     *
     * @return array<int,string> peringatan untuk log/job (kosong = tidak ada perubahan)
     */
    public function pruneMissing(AppStore $store, string $appId): array
    {
        $appId = trim($appId);
        if ($appId === '') {
            return [];
        }

        $warnings = [];

        try {
            $app = $store->find($appId);
        } catch (Throwable) {
            // Store tidak terbaca: jangan menggagalkan pemanggil (deploy/SSL).
            return [];
        }
        if ($app === null) {
            return [];
        }

        // Sertifikat bersifat host-local: dokumen app milik server agent juga
        // dimuat worker control plane (server_id bukan `local`) sebagai payload
        // job. Menjalankan guard di sana akan menonaktifkan status SSL sah
        // (termasuk `custom_domains[].ssl_status`) lalu proyeksi agent menimpa
        // state agent dengan status disabled. Di server agent proyeksi selalu
        // menormalkan `server_id` ke `local`, jadi guard tetap berjalan di host
        // yang benar-benar memegang sertifikat.
        if (AppStore::serverIdOf($app) !== ServerStore::LOCAL_ID) {
            return [];
        }

        /** @var array<string,string> $reset slot => domain (boleh kosong) */
        $reset = [];
        foreach ($this->activeSlots($app) as $slot) {
            $domain = AppDomains::domainOfSlot($app, $slot) ?? '';
            if ($domain !== '' && $this->issuer()->certExists($domain)) {
                continue;
            }
            $reset[$slot] = $domain;
            $warnings[] = 'SSL ' . ($domain !== '' ? $domain : $slot)
                . ' dinonaktifkan: sertifikat tidak ada di host ini — terbitkan ulang dari halaman Domain.';
        }

        if ($reset === []) {
            return [];
        }

        try {
            $store->update($appId, static function (array &$row) use ($reset): void {
                foreach (array_keys($reset) as $slot) {
                    // Data bisa berubah antara baca & tulis; jangan menimpa
                    // status yang sudah diperbarui pemanggil lain.
                    if (!self::isActive($row, $slot)) {
                        continue;
                    }
                    AppDomains::writeStatus($row, $slot, self::RESET_FIELDS);
                    if ($slot === AppDomains::SLOT_SUBDOMAIN) {
                        $row['needs_ssl'] = false;
                    } elseif ($slot === AppDomains::SLOT_PRIMARY) {
                        $row['custom_needs_ssl'] = false;
                    }
                }
            });
        } catch (Throwable $e) {
            $warnings[] = 'Status SSL app ' . $appId . ' gagal disimpan ('
                . $e->getMessage() . ') — periksa halaman Domain.';
        }

        return $warnings;
    }

    /**
     * Slot SSL app yang statusnya `active` (urutan: subdomain, domain utama,
     * lalu domain tambahan sesuai urutan `custom_domains`).
     *
     * @param array<string,mixed> $app
     * @return list<string>
     */
    private function activeSlots(array $app): array
    {
        $slots = [];
        foreach ([AppDomains::SLOT_SUBDOMAIN, AppDomains::SLOT_PRIMARY] as $slot) {
            if (self::isActive($app, $slot)) {
                $slots[] = $slot;
            }
        }

        foreach (AppDomains::aliases($app) as $alias) {
            $domain = trim((string) ($alias['domain'] ?? ''));
            if ($domain === '') {
                continue;
            }
            $slot = AppDomains::ALIAS_SLOT_PREFIX . $domain;
            if (self::isActive($app, $slot)) {
                $slots[] = $slot;
            }
        }

        return $slots;
    }

    /**
     * Apakah slot berstatus `active`?
     *
     * Slot datar (`ssl`/`custom_ssl`) dibaca langsung dari `{slot}_status`
     * (tanpa cast paksa) supaya data rusak non-skalar tidak memunculkan warning
     * PHP; slot alias memakai pembaca resmi {@see AppDomains::status()} yang
     * sudah menoleransi entri rusak.
     *
     * @param array<string,mixed> $app
     */
    private static function isActive(array $app, string $slot): bool
    {
        if (AppDomains::isAliasSlot($slot)) {
            return AppDomains::status($app, $slot)['ssl_status'] === 'active';
        }

        $value = $app[$slot . '_status'] ?? null;

        return is_string($value) && trim($value) === 'active';
    }

    private function issuer(): SslIssuer
    {
        return $this->issuer ??= new SslIssuer();
    }
}
