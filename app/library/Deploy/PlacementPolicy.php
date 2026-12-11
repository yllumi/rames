<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use RuntimeException;

/**
 * Satu sumber kebijakan **penempatan app** (dashboard = control plane).
 *
 * Aturan produk yang ditegakkan di sini:
 *  - app baru (create/import) wajib ditargetkan ke server `kind=agent`;
 *  - scope `local` hanya untuk app **legacy** dan bersifat read-only +
 *    siklus hidup dasar: lihat, stop, start, logs, terminal, files,
 *    backup/restore volume, delete (teardown);
 *  - app legacy **tidak boleh** di-deploy/di-apply lewat worker
 *    ({@see DeployWorkerLauncher::MODES}) — dashboard tidak lagi menjadi
 *    target deploy;
 *  - aksi tulis runtime lain untuk app legacy (recreate container `apply_env`,
 *    vhost/rute/reload Nginx `nginx_write`, penerbitan sertifikat `ssl_issue`)
 *    ikut ditolak lewat {@see self::assertLegacyReadOnly()} — hanya baca/tampil
 *    status yang tersisa.
 *
 * Kelas statik murni (tanpa I/O selain membaca dokumen yang diberikan) supaya
 * mudah diuji dan dipakai bersama controller, spawner, dan library. Jangan
 * menyalin daftar mode ke tempat lain — tambah/kurangi di sini.
 */
final class PlacementPolicy
{
    /**
     * Mode worker yang **tetap diizinkan** untuk app legacy scope `local`
     * (subset {@see DeployWorkerLauncher::MODES}).
     *
     * @var array<int,string>
     */
    public const LEGACY_ALLOWED_MODES = ['stop', 'start', 'teardown'];

    /**
     * Mode worker yang **dilarang** untuk app legacy scope `local` — seluruh
     * mode lain di {@see DeployWorkerLauncher::MODES}. Daftar eksplisit supaya
     * kebijakan terbaca tanpa menghitung selisih; tes menjaga kesesuaiannya
     * dengan `MODES`.
     *
     * @var array<int,string>
     */
    public const LEGACY_FORBIDDEN_MODES = [
        'deploy',
        'rebuild',
        'rollback',
        'switch_branch',
        'apply',
        'apply_env',
        'apply_limits',
        'apply_ports',
        'adopt',
        'nginx_write',
        'nginx_remove',
        'nginx_reload',
        'ssl_issue',
        'ssl_revoke',
        'backup_run',
        'restore',
        'db_dump',
        'restore_archived',
        'template_pull',
        'self_update',
        'migration_push',
        'migration_pull',
        // Op domain parkir fase 5c (`DeployWorkerLauncher::PARKED_OPS`):
        // **bukan** aksi app — didaftarkan di sini supaya invarian "setiap mode
        // worker terklasifikasi izin/larangan" tetap utuh (diverifikasi
        // `PlacementPolicyTest`). Kebijakan app tidak berubah: mode ini memang
        // tidak pernah diizinkan untuk app legacy maupun dipakai app agent.
        'parked_nginx_write',
        'parked_nginx_remove',
        'parked_ssl_issue',
        'parked_ssl_revoke',
    ];

    /**
     * App berada di scope `local` (server dashboard) — termasuk dokumen lama
     * tanpa `server_id` yang dinormalisasi ke {@see ServerStore::LOCAL_ID}.
     *
     * @param array<string,mixed> $app
     */
    public static function isLegacyLocal(array $app): bool
    {
        return AppStore::serverIdOf($app) === ServerStore::LOCAL_ID;
    }

    /**
     * Target create/import wajib server agent.
     *
     * `null` = belum dipilih (absen/kosong) — jangan pernah jatuh diam-diam ke
     * server lokal. Server non-agent (termasuk baris `local`) ditolak dengan
     * pesan yang sama-sama menyebut konteks aksi dan jalan keluarnya.
     *
     * @param array<string,mixed>|null $server dokumen server hasil resolver
     * @param string                   $context nama aksi untuk pesan galat
     * @throws RuntimeException target bukan/null server agent
     */
    public static function assertAgentTarget(?array $server, string $context): void
    {
        $context = trim($context) === '' ? 'aksi ini' : trim($context);

        if ($server === null) {
            throw new RuntimeException(
                'Server target untuk ' . $context . ' belum dipilih — pilih server agent; '
                . 'Rames tidak lagi men-deploy app di dashboard.'
            );
        }

        $kind = strtolower(trim((string) ($server['kind'] ?? '')));
        if ($kind === 'agent') {
            return;
        }

        $problem = $kind === 'local'
            ? 'adalah server lokal (dashboard)'
            : 'bukan server agent (kind=' . ($kind === '' ? '?' : $kind) . ')';

        throw new RuntimeException(
            'Server "' . self::serverLabel($server) . '" ' . $problem . ' — untuk '
            . $context . ' pilih server agent; Rames tidak lagi men-deploy app di dashboard.'
        );
    }

    /**
     * **Satu gerbang** aksi tulis untuk app legacy scope `local` (read-only).
     *
     * Dipakai bersama oleh:
     *  - spawner worker ({@see DeploySpawner}) lewat {@see self::assertWorkerMode()};
     *  - aksi dashboard/API yang menulis runtime app: recreate container
     *    (`apply_env`), vhost/route/reload Nginx (`nginx_write`), dan
     *    penerbitan sertifikat (`ssl_issue`) — lihat pemanggil di controller,
     *    `AppDomainService`, `SslActivationService`, dan `cli/ssl.php`.
     *
     * Aksi yang boleh tetap **baca/tampil status** tidak pernah memanggil
     * metode ini. Daftar aksi tidak diduplikasi: `$action` memakai nama mode
     * yang sama dengan {@see DeployWorkerLauncher::MODES}, dan hanya
     * {@see self::LEGACY_ALLOWED_MODES} yang lolos.
     *
     * @param array<string,mixed> $app
     * @param string              $action nama aksi/mode (mis. `apply_env`, `nginx_write`, `ssl_issue`)
     * @throws RuntimeException app legacy lokal + aksi tulis tidak diizinkan
     */
    public static function assertLegacyReadOnly(array $app, string $action): void
    {
        if (!self::isLegacyLocal($app)) {
            return;
        }

        $action = trim($action);
        if ($action === '') {
            $action = 'aksi tulis';
        }

        if (in_array($action, self::LEGACY_ALLOWED_MODES, true)) {
            return;
        }

        throw new RuntimeException(
            'App "' . self::appLabel($app) . '" berada di server lokal (legacy): deploy dilarang — '
            . 'dashboard tidak lagi men-deploy/mengelola app di host ini. Aksi "' . $action . '" tidak diizinkan; '
            . 'aksi tulis yang diizinkan untuk app legacy hanya ' . implode(', ', self::LEGACY_ALLOWED_MODES)
            . '. Pindahkan app ke server agent (agentify) lalu jalankan aksi itu di sana.'
        );
    }

    /**
     * Mode worker yang boleh dijalankan untuk app ini.
     *
     * No-op untuk app non-legacy (server agent). App legacy hanya boleh
     * `stop`/`start`/`teardown`; mode lain (deploy/rebuild/rollback/apply…)
     * melempar {@see RuntimeException} dengan daftar mode yang diizinkan dan
     * arah pemindahan ke server agent. Delegasi ke
     * {@see self::assertLegacyReadOnly()} supaya pesan & daftar aksi hanya
     * punya satu sumber.
     *
     * @param array<string,mixed> $app
     * @param string              $mode mode `cli/deploy.php`
     * @throws RuntimeException app legacy lokal + mode tidak diizinkan
     */
    public static function assertWorkerMode(array $app, string $mode): void
    {
        self::assertLegacyReadOnly($app, $mode);
    }

    /**
     * @param array<string,mixed> $server
     */
    private static function serverLabel(array $server): string
    {
        $name = trim((string) ($server['name'] ?? ''));
        if ($name !== '') {
            return $name;
        }

        $id = trim((string) ($server['id'] ?? ''));

        return $id !== '' ? $id : ServerStore::LOCAL_ID;
    }

    /**
     * @param array<string,mixed> $app
     */
    private static function appLabel(array $app): string
    {
        $name = trim((string) ($app['name'] ?? ''));
        if ($name !== '') {
            return $name;
        }

        $id = trim((string) ($app['id'] ?? ''));

        return $id !== '' ? $id : '?';
    }
}
