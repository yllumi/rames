<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentAppProjection;
use app\library\Deploy\ServerResolver;
use app\library\Deploy\SubdomainRebase;
use app\library\Storage\AppStore;

/**
 * Mutasi state app selama migrasi: pindah `server_id` + reset state turunan
 * ({@see self::switchServer()}), tempel sebagian dokumen state hasil
 * deploy/pull ({@see self::applyState()}), potret state untuk rollback
 * ({@see self::stateSnapshot()}), dan pengembalian record ke server sumber
 * ({@see self::revertRecord()}).
 *
 * Tidak ada logika orkestrasi di sini — urutan langkah tetap milik
 * {@see MigrationService}. Tanpa state lintas pemakaian; store lewat
 * konstruktor (seam uji path temp).
 */
final class MigrationAppState
{
    /**
     * Field state yang dipulihkan dari snapshot `stateSnapshot()` saat rollback.
     * `host_ports` **bukan** bagian daftar ini — snapshot-nya diambil terpisah di
     * `stateSnapshot()` dan memang ikut dikembalikan saat rollback (lihat
     * `rollback()` yang meng-unset lalu menulis ulang `host_ports`).
     */
    private const STATE_FIELDS = [
        'status',
        'stage',
        'message',
        'error',
        'containers',
        'deploy_history',
        'ssl_status',
        'ssl_stage',
        'ssl_message',
        'ssl_error',
        'ssl_expires_at',
        'custom_ssl_status',
        'custom_ssl_stage',
        'custom_ssl_message',
        'custom_ssl_error',
        'custom_ssl_expires_at',
        // Flag "minta SSL" untuk domain utama & entri alias (status SSL-nya ikut
        // direset saat switch server: sertifikat tidak ikut pindah).
        'custom_needs_ssl',
        'custom_domains',
        // Record subdomain lama (FQDN turunan server sumber) dinormalkan menjadi
        // label saat switch; rollback wajib mengembalikan nilai aslinya + slot
        // SSL subdomain yang ikut di-reset.
        'subdomain',
        'needs_ssl',
    ];

    private readonly ?AppStore $apps;

    public function __construct(?AppStore $apps = null)
    {
        $this->apps = $apps;
    }

    /**
     * Pindahkan `server_id` + reset state turunan (atomik di store).
     *
     * Record `subdomain` lama yang masih berupa FQDN turunan domain server
     * **sumber** dinormalkan menjadi label ({@see SubdomainRebase::detect()})
     * sehingga domain efektif otomatis mengikuti server tujuan; slot SSL
     * subdomain di-reset persis seperti
     * {@see \app\library\Nginx\NginxConfigGuard::applySubdomain()} (sertifikat
     * lama terikat FQDN lama). `custom_domain`/`custom_domains[]` tidak diubah.
     * Deteksi dijalankan **sebelum** `server_id` ditulis.
     *
     * **Seluruh slot SSL direset** (subdomain, domain utama, dan setiap entri
     * `custom_domains[]`), bukan hanya saat rebase: sertifikat Let's Encrypt
     * bersifat **host-local** (`/etc/letsencrypt` tidak ikut pindah server), jadi
     * status `active` di server tujuan pasti basi — vhost 443-nya akan membuat
     * `nginx -t` gagal (`cannot load certificate`) dan memblokir semua reload
     * Nginx berikutnya. Domain (`subdomain`, `custom_domain`,
     * `custom_domains[].domain`) **tetap**; user menerbitkan ulang SSL dari
     * halaman Domain setelah deploy di server tujuan.
     *
     * @param array<string,mixed> $app dokumen app pra-switch
     * @return array<string,mixed> dokumen app setelah switch
     */
    public function switchServer(array $app, string $to, string $migrationId, ServerResolver $resolver): array
    {
        $appId = trim((string) ($app['id'] ?? ''));
        // Server pemilik app **setelah** switch = target, sehingga server sumber
        // (tempat FQDN lama berasal) tetap menjadi kandidat rebase.
        $probe = $app;
        $probe['server_id'] = $to;
        $rebase = SubdomainRebase::detect($probe, $resolver);

        return $this->apps()->update($appId, static function (array &$row) use ($to, $migrationId, $rebase): void {
            $row['server_id'] = $to;
            $row['status'] = 'unknown';
            $row['stage'] = 'migration';
            $row['message'] = 'Migrasi ke server ' . $to . ' berjalan (migrasi ' . $migrationId . ').';
            $row['error'] = null;
            $row['containers'] = [];
            unset($row['host_ports']);

            if ($rebase !== null) {
                $row['subdomain'] = (string) $rebase['label'];
            }

            // Sertifikat tidak ikut pindah server ⇒ semua slot SSL direset.
            $row['ssl_status'] = 'disabled';
            $row['ssl_stage'] = null;
            $row['ssl_message'] = null;
            $row['ssl_error'] = null;
            $row['ssl_expires_at'] = null;
            $row['needs_ssl'] = false;
            $row['custom_ssl_status'] = 'disabled';
            $row['custom_ssl_stage'] = null;
            $row['custom_ssl_message'] = null;
            $row['custom_ssl_error'] = null;
            $row['custom_ssl_expires_at'] = null;
            $row['custom_needs_ssl'] = false;

            // Domain tambahan: status SSL per entri, domainnya tidak disentuh.
            if (is_array($row['custom_domains'] ?? null)) {
                foreach ($row['custom_domains'] as $index => $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $row['custom_domains'][$index]['ssl_status'] = 'disabled';
                    $row['custom_domains'][$index]['ssl_stage'] = null;
                    $row['custom_domains'][$index]['ssl_message'] = null;
                    $row['custom_domains'][$index]['ssl_error'] = null;
                    $row['custom_domains'][$index]['ssl_expires_at'] = null;
                }
            }
        });
    }

    /**
     * Terapkan sebagian dokumen state (hasil deploy/pull) ke store.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    public function applyState(string $appId, array $app, array $patch): array
    {
        $fields = array_merge(AgentAppProjection::EXECUTION, ['ssl_stage', 'ssl_message', 'ssl_error', 'ssl_expires_at', 'custom_ssl_status', 'custom_ssl_stage', 'custom_ssl_message', 'custom_ssl_error', 'custom_ssl_expires_at', 'host_ports']);
        foreach ($fields as $field) {
            if (array_key_exists($field, $patch)) {
                $app[$field] = $patch[$field];
            }
        }

        $fresh = $this->apps()->find($appId);
        if ($fresh === null) {
            return $app;
        }

        $changes = array_intersect_key($app, array_flip($fields));
        if ($changes === []) {
            return $fresh;
        }

        return $this->apps()->update($appId, static function (array &$row) use ($changes): void {
            foreach ($changes as $field => $value) {
                $row[$field] = $value;
            }
        });
    }

    /**
     * Snapshot field state (untuk rollback).
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     */
    public function stateSnapshot(array $app): array
    {
        $snapshot = [];
        foreach (self::STATE_FIELDS as $field) {
            if (array_key_exists($field, $app)) {
                $snapshot[$field] = $app[$field];
            }
        }
        if (array_key_exists('host_ports', $app)) {
            $snapshot['host_ports'] = $app['host_ports'];
        }

        return $snapshot;
    }

    /**
     * Kembalikan record app ke server sumber: `server_id` + field state dari
     * snapshot (atomik di store). Urutan keputusan rollback tetap milik
     * {@see MigrationService}.
     *
     * @param array<string,mixed> $previous snapshot `stateSnapshot()`
     * @return array<string,mixed> dokumen app setelah dikembalikan
     */
    public function revertRecord(string $appId, string $from, array $previous): array
    {
        return $this->apps()->update($appId, static function (array &$row) use ($from, $previous): void {
            $row['server_id'] = $from;
            foreach (self::STATE_FIELDS as $field) {
                unset($row[$field]);
            }
            unset($row['host_ports']);
            foreach ($previous as $field => $value) {
                $row[$field] = $value;
            }
        });
    }

    private function apps(): AppStore
    {
        return $this->apps ?? new AppStore();
    }
}
