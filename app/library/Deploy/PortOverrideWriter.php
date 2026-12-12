<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Storage\AppStore;
use RuntimeException;

/**
 * Penulis override port: berkas dua lapis (`docker-compose.override.yml` +
 * `docker-compose.override.ports.yml`) untuk app lokal, atau metadata
 * `host_ports` untuk app di server agent.
 *
 * Urutan efek samping dipertahankan ketat: berkas ditulis **sebelum**
 * `apps.json` diperbarui, dan entri `compose_files` hanya ditambahkan bila
 * berkasnya benar-benar ditulis (lihat {@see self::persist()}).
 */
final class PortOverrideWriter
{
    /**
     * Tulis kedua berkas override ke direktori app.
     *
     * Baris kosong ⇒ **hapus** kedua berkas (app tanpa port terpublish) dan
     * kembalikan false supaya pemanggil tidak menambahkan entri `compose_files`
     * yang file-nya tidak ada.
     *
     * @param array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}> $rows
     * @param ComposeOverrides|null $overrides layout berkas override (null = managed
     *                                         di direktori app)
     * @return bool true = berkas ditulis
     * @throws RuntimeException berkas gagal ditulis
     */
    public static function write(string $dir, array $rows, ?ComposeOverrides $overrides = null): bool
    {
        $overrides ??= ComposeOverrides::managed(rtrim($dir, '/'));

        if ($rows === []) {
            foreach (PortOverrides::OVERRIDE_FILES as $name) {
                $overrides->remove($name);
            }
            return false;
        }

        $yaml = PortOverrideRenderer::render($rows);
        $rendered = [
            ComposeSource::RESET_OVERRIDE_FILE => $yaml['reset'],
            ComposeSource::PORTS_OVERRIDE_FILE => $yaml['ports'],
        ];

        foreach ($rendered as $name => $content) {
            $overrides->write($name, $content);
        }

        return true;
    }

    /**
     * Simpan port app **lokal**: `rows()` → `plan()` → `write()` → metadata.
     *
     * Berkas override ditulis **sebelum** `apps.json` diperbarui: gagal menulis
     * ⇒ metadata tidak berubah (tidak ada entri `compose_files` yatim). Entri
     * `OVERRIDE_FILES` lama dibuang lebih dulu (urutan kanonik lewat
     * {@see ComposeSource::orderFiles()}) lalu ditambahkan lagi hanya bila
     * berkasnya benar-benar ditulis.
     *
     * `primary_port` (= port container yang di-proxy Nginx) ikut diperbarui bila
     * pemetaan yang sedang di-proxy berubah port containernya: host port target
     * `proxy_pass` dihitung **sebelum** perubahan
     * ({@see AppPorts::primaryHostPort()}), lalu baris rencana dengan host itu —
     * dan service `primary_service` bila diisi — menjadi sumber `primary_port`
     * baru. Pemetaan lain tidak menyentuh `primary_port`.
     *
     * @param array<string,mixed>     $app
     * @param array<int|string,mixed> $posted
     * @param array<int,int|string>   $usedPorts tidak dipakai (host port tidak berubah)
     * @param ComposeOverrides|null   $overrides layout berkas override app (null =
     *                                           layout sesuai record app: `.rames/`
     *                                           untuk app folder project)
     * @return array{rows:array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>,app:array<string,mixed>}
     * @throws RuntimeException rencana tidak sah atau berkas gagal ditulis
     */
    public static function persist(AppStore $store, array $app, string $dir, array $posted, array $usedPorts, ?ComposeOverrides $overrides = null): array
    {
        $id = self::appId($app);
        $proxiedHost = PortOverridePlanner::proxiedHostPort($app);
        $primaryService = (string) ($app['primary_service'] ?? '');
        $overrides ??= ComposeOverrides::forApp($app, $dir);

        $plan = PortOverridePlanner::plan(
            PortOverrideParser::rows($app, $dir, (array) ($app['compose_files'] ?? []), $overrides),
            $posted,
            $usedPorts
        );
        $written = self::write($dir, $plan, $overrides);

        $files = self::withoutOverrideEntries((array) ($app['compose_files'] ?? []), $overrides);
        if ($written) {
            $files = array_merge($files, $overrides->names(PortOverrides::OVERRIDE_FILES));
        }
        $files = ComposeSource::orderFiles($files);

        $store->update($id, static function (array &$s) use ($files, $plan, $proxiedHost, $primaryService): void {
            $s['compose_files'] = $files;
            $primaryPort = PortOverridePlanner::primaryPortFromPlan($plan, $proxiedHost, $primaryService);
            if ($primaryPort !== null) {
                $s['primary_port'] = $primaryPort;
            }
        });

        return ['rows' => $plan, 'app' => $store->find($id) ?? $app];
    }

    /**
     * Simpan port app di server **agent** (tanpa filesystem): `plan()` lalu tulis
     * metadata saja — `host_ports` bentuk kanonik `[{service,container,host}]`
     * untuk **semua** baris (`host` null dipertahankan), ditambah `protocol`
     * **hanya** bila bukan `tcp` (entri TCP tetap ringkas; entri lama tanpa
     * `protocol` = tcp). `compose_files` dirapikan seperti
     * {@see self::persist()} (entri `OVERRIDE_FILES` hanya ada bila rencana tidak
     * kosong). `host_ports` dihapus bila rencana kosong.
     *
     * `primary_port` diperbarui dengan aturan yang sama seperti
     * {@see self::persist()} (port container hasil edit yang ikut tersimpan di
     * `host_ports`).
     *
     * @param array<string,mixed>     $app
     * @param array<int|string,mixed> $posted
     * @param array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}> $rows
     * @param array<int,int|string>   $usedPorts tidak dipakai (host port tidak berubah)
     * @param ComposeOverrides|null   $overrides layout berkas override app (null =
     *                                           layout sesuai record app)
     * @return array{rows:array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>,app:array<string,mixed>}
     * @throws RuntimeException rencana tidak sah
     */
    public static function persistMetadata(AppStore $store, array $app, array $posted, array $rows, array $usedPorts, ?ComposeOverrides $overrides = null): array
    {
        $overrides ??= ComposeOverrides::forApp($app, (string) ($app['compose_dir'] ?? ''));
        $id = self::appId($app);
        $proxiedHost = PortOverridePlanner::proxiedHostPort($app);
        $primaryService = (string) ($app['primary_service'] ?? '');

        $plan = PortOverridePlanner::plan($rows, $posted, $usedPorts);

        $metadata = [];
        foreach ($plan as $row) {
            $entry = [
                'service' => $row['service'],
                'container' => $row['container'],
                'host' => $row['host'],
            ];
            $protocol = PortOverrideRenderer::normalizeProtocol($row['protocol'] ?? null);
            if ($protocol !== PortOverrides::DEFAULT_PROTOCOL) {
                // Protokol non-tcp wajib ikut metadata: tanpa itu `apply_ports`
                // merender ulang port UDP sebagai TCP dan datagram berhenti.
                $entry['protocol'] = $protocol;
            }
            $metadata[] = $entry;
        }

        $files = self::withoutOverrideEntries((array) ($app['compose_files'] ?? []), $overrides);
        if ($metadata !== []) {
            $files = array_merge($files, $overrides->names(PortOverrides::OVERRIDE_FILES));
        }
        $files = ComposeSource::orderFiles($files);

        $store->update($id, static function (array &$s) use ($files, $metadata, $plan, $proxiedHost, $primaryService): void {
            $s['compose_files'] = $files;
            if ($metadata === []) {
                unset($s['host_ports']);
            } else {
                $s['host_ports'] = $metadata;
            }
            $primaryPort = PortOverridePlanner::primaryPortFromPlan($plan, $proxiedHost, $primaryService);
            if ($primaryPort !== null) {
                $s['primary_port'] = $primaryPort;
            }
        });

        return ['rows' => $plan, 'app' => $store->find($id) ?? $app];
    }

    /**
     * Buang entri override port **milik layout ini** dari daftar compose_files
     * (urutan entri lain dipertahankan) — dasar penyusunan ulang urutan kanonik.
     *
     * Perbandingan memakai nama lengkap dari layout (`$overrides->name()`), bukan
     * basename: app folder project bisa ikut memuat `docker-compose.override.yml`
     * milik user sebagai base compose, dan entri itu TIDAK boleh dibuang.
     *
     * @param array<int,mixed> $files
     * @return array<int,string>
     */
    private static function withoutOverrideEntries(array $files, ComposeOverrides $overrides): array
    {
        $own = $overrides->names(PortOverrides::OVERRIDE_FILES);
        $kept = [];
        foreach ($files as $file) {
            $name = (string) $file;
            if ($name === '' || in_array($name, $own, true)) {
                continue;
            }
            $kept[] = $name;
        }

        return $kept;
    }

    /**
     * @param array<string,mixed> $app
     * @throws RuntimeException app tanpa id (tidak bisa disimpan ke store)
     */
    private static function appId(array $app): string
    {
        $id = trim((string) ($app['id'] ?? ''));
        if ($id === '') {
            throw new RuntimeException('App tanpa id — port tidak bisa disimpan.');
        }

        return $id;
    }
}
