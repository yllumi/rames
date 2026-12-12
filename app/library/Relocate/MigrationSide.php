<?php
declare(strict_types=1);

namespace app\library\Relocate;

/**
 * Satu sisi migrasi app (server sumber atau tujuan) — kontrak sempit yang
 * dipakai {@see MigrationService}.
 *
 * Implementasi:
 *  - {@see LocalMigrationSide}: server lokal (control plane) memakai
 *    `DeployerInterface` + `MigrationVolumes` + `MigrationFiles`;
 *  - {@see AgentMigrationSide}: server `kind=agent` memakai job agent
 *    (`migration_push`/`migration_pull`) — eksekusi tidak pernah turun ke
 *    Engine/daemon tempat dashboard berjalan.
 *
 * Semua method menerima dokumen app **saat dipanggil** (bukan disimpan di
 * properti) supaya perubahan `server_id` di tengah migrasi tidak tertinggal di
 * cache.
 */
interface MigrationSide
{
    /** @param array<string,mixed> $app */
    public function stop(array $app): void;

    /** @param array<string,mixed> $app */
    public function start(array $app): void;

    /**
     * Deploy app di sisi ini.
     *
     * @param array<string,mixed> $app
     * @param callable(string,string):void $logger
     * @return array<string,mixed> dokumen/patch state hasil deploy
     */
    public function deploy(array $app, callable $logger): array;

    /** @param array<string,mixed> $app */
    public function teardown(array $app): void;

    /**
     * Hapus vhost Nginx app **di sisi ini** (server sumber pasca-migrasi).
     *
     * Dipakai sebelum membuat domain parkir redirect untuk domain lama: dua
     * `server_name` untuk FQDN yang sama (vhost app lama + vhost parkir) akan
     * membuat Nginx ambigu. Implementasi sisi lokal menulis lewat deployer
     * host ini, sisi agent lewat job `nginx_remove`.
     *
     * @param array<string,mixed> $app dokumen app **pra-switch** (masih di server ini)
     */
    public function removeVhost(array $app): void;

    /**
     * Kirim data app ke repo migrasi.
     *
     * `$includeVolumes` (default **true**) memisahkan snapshot **named volume**
     * dari berkas bind: `localize` (app agent → scope lokal di host yang sama)
     * hanya butuh berkas — volume bernama tetap dipakai apa adanya oleh project
     * compose lokal yang namanya sama. `$includeFiles` sudah ada sebelumnya.
     *
     * `$includeAppDir` (default **false**) memilih cakupan berkas: `false` =
     * hanya bind di dalam direktori app (perilaku `migrate`), `true` = **seluruh
     * direktori app**. `localize` memakai `true` karena root app di server agent
     * berbeda dengan root app lokal meski host/daemon-nya sama, dan source
     * compose-nya bisa tidak mendeklarasikan `volumes:` sama sekali (mis. build
     * context `build: .`) sehingga daftar bind kosong.
     *
     * @param array<string,mixed> $app
     * @param callable(string,string):void $logger
     * @return array{volumes:array<int,array<string,mixed>>,files:array<string,mixed>}
     */
    public function pushData(array $app, string $migrationId, bool $includeFiles, callable $logger, bool $includeVolumes = true, bool $includeAppDir = false): array;

    /**
     * Pulihkan data app dari repo migrasi.
     *
     * @param array<string,mixed> $app
     * @param callable(string,string):void $logger
     * @return array{volumes:array<int,array<string,mixed>>,files:array<string,mixed>}
     */
    public function pullData(array $app, string $migrationId, bool $includeFiles, callable $logger, bool $includeVolumes = true, bool $includeAppDir = false): array;

    /**
     * Dokumen state eksekusi dari sisi ini (`[]` bila state milik control plane).
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     */
    public function state(array $app): array;
}
