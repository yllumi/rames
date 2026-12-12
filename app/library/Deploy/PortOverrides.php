<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Storage\AppStore;

/**
 * Override **port container** per service per app — façade publik untuk render
 * & tulis dua lapis berkas override port.
 *
 * ## Mengapa yang diedit adalah port *container*, bukan port host
 *
 * Port **host** adalah kontrak dengan dunia luar app ini: vhost Nginx dashboard
 * me-reverse-proxy domain app ke `127.0.0.1:<host port>` yang dipilih saat app
 * dibuat ({@see \app\library\Docker\AppPorts::primaryHostPort()}). Mengubahnya
 * dari dashboard akan memindahkan target `proxy_pass`, memutus tautan
 * domain/subdomain yang sudah dipakai user, dan gampang bentrok dengan container
 * lain di server yang sama.
 *
 * Port **container** justru milik image/aplikasi itu sendiri: image dari repo
 * compose bisa listen di port yang berbeda dari yang dipikirkan dashboard (mis.
 * `lscr.io/linuxserver/picoclaw:launcher` listen di `3000`, bukan `8080`).
 * Karena itu form "Port container" mengunci host port dan hanya membuka port
 * container untuk diedit; hasilnya dipetakan ke host port yang **sama**
 * (`host:container`), sehingga `proxy_pass` tetap sahih dan tidak ada host port
 * baru yang perlu diperebutkan.
 *
 * Compose **menggabungkan** daftar `ports:` (base + override, bukan mengganti),
 * jadi perubahan peta port perlu dua lapis (docs/SPECS.md §7.2 langkah 8):
 *
 *   1. `docker-compose.override.yml`       → `ports: !reset []` per service
 *      (membuang port bawaan repo; butuh compose v2.6+);
 *   2. `docker-compose.override.ports.yml` → daftar port final
 *      (`[host:]container[/proto]`).
 *
 * Bentuk berkas **identik** dengan yang dulu dirender `AppArtifactControllerBase::
 * writeOverride()` (`Yaml::dump(…, 4, 2)` + `TaggedValue('reset', [])`), dan
 * `AgentArtifactPackager::renderPortOverrides()` kini **mendelegasi** ke kelas
 * ini, supaya app lokal dan app di server agent menerima isi yang sama persis.
 *
 * ## Bentuk baris (row)
 *
 * ```
 * {service:string, container:int, host:?int, protocol:string, raw:?string, editable:bool}
 * ```
 *
 *  - `host` null = port hanya diekspos (tanpa publish ke host) — **tanpa
 *    identitas host**, jadi tidak ada yang bisa diedit dari dashboard;
 *  - `raw` = entri asli dari berkas compose/override (null untuk baris yang
 *    berasal dari metadata `host_ports`);
 *  - `editable` false = entri non-sederhana (port range, IP bind, bentuk tak
 *    terbaca). Entri itu **selalu** ditulis ulang apa adanya (`raw`) dan port
 *    containernya tidak boleh diubah dari dashboard — menormalkannya akan
 *    mengubah port yang dipublikasikan tanpa persetujuan user.
 *
 * ## Sumber baris (lihat {@see PortOverrideParser::rows()})
 *
 *  1. metadata `host_ports` app (rencana host port app di server **agent** —
 *     satu-satunya sumber di sana karena direktori app tidak ada di host ini);
 *  2. berkas override port di disk (port hasil edit user yang sedang berlaku),
 *     **digabung** dengan service baru dari base compose;
 *  3. base compose app (app yang belum pernah diedit, mis. app lama).
 *
 * ## Pembagian tanggung jawab (implementasi)
 *
 *  - {@see PortOverrideParser}   — baca & normalisasi baris dari metadata/berkas;
 *  - {@see PortOverrideRenderer} — render YAML dua lapis (murni);
 *  - {@see PortOverridePlanner}  — rencana port dari input form + `primary_port`;
 *  - {@see PortOverrideWriter}   — tulis berkas override / metadata `host_ports`.
 *
 * Semua method di kelas ini delegator tipis: signature, tipe, dan perilaku
 * identik dengan implementasi sebelumnya. Stateless (statik murni) untuk
 * render/perencanaan; I/O hanya di `rows()` (baca), `write()`/`persist()`/
 * `persistMetadata()` (tulis).
 */
final class PortOverrides
{
    /** Dua lapis berkas override port, urut prioritas compose. */
    public const OVERRIDE_FILES = [ComposeSource::RESET_OVERRIDE_FILE, ComposeSource::PORTS_OVERRIDE_FILE];

    /** Protokol default compose bila entri tidak menyebut `/proto`. */
    public const DEFAULT_PROTOCOL = 'tcp';

    /** Protokol yang dikenali compose (selain ini diperlakukan sebagai tak terbaca). */
    public const PROTOCOLS = ['tcp', 'udp', 'sctp'];

    /**
     * Daftar baris port app (metadata `host_ports` → override port di disk +
     * service baru dari base → base compose).
     *
     * @see PortOverrideParser::rows()
     *
     * @param array<string,mixed>   $app
     * @param string                $dir          direktori app ('' = tanpa filesystem)
     * @param array<int,string>     $composeFiles daftar compose_files app
     * @param ComposeOverrides|null $overrides    layout berkas override app (null =
     *                                            layout sesuai record app)
     * @return array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>
     */
    public static function rows(array $app, string $dir = '', array $composeFiles = [], ?ComposeOverrides $overrides = null): array
    {
        return PortOverrideParser::rows($app, $dir, $composeFiles, $overrides);
    }

    /**
     * Baris dari hasil `ComposeParser::parse()['services']` (jalur create app &
     * editor compose).
     *
     * @see PortOverrideParser::rowsFromServices()
     *
     * @param array<string,array<string,mixed>> $services
     * @return array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>
     */
    public static function rowsFromServices(array $services): array
    {
        return PortOverrideParser::rowsFromServices($services);
    }

    /**
     * Render dua lapis override dari baris port — **murni**, tanpa I/O.
     *
     * @see PortOverrideRenderer::render()
     *
     * @param array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}> $rows
     * @return array{reset:string,ports:string}
     */
    public static function render(array $rows): array
    {
        return PortOverrideRenderer::render($rows);
    }

    /**
     * Tulis kedua berkas override ke direktori app (baris kosong ⇒ hapus berkas,
     * kembalikan false).
     *
     * @see PortOverrideWriter::write()
     *
     * @param array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}> $rows
     * @param ComposeOverrides|null $overrides layout berkas override (null = managed
     *                                         di direktori app)
     * @return bool true = berkas ditulis
     */
    public static function write(string $dir, array $rows, ?ComposeOverrides $overrides = null): bool
    {
        return PortOverrideWriter::write($dir, $rows, $overrides);
    }

    /**
     * Hitung rencana port dari input form (identitas baris = host port).
     *
     * @see PortOverridePlanner::plan()
     *
     * @param array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}> $rows
     * @param array<int|string,mixed> $posted
     * @param array<int,int|string>   $usedPorts tidak dipakai (host port tidak berubah)
     * @return array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>
     */
    public static function plan(array $rows, array $posted, array $usedPorts): array
    {
        return PortOverridePlanner::plan($rows, $posted, $usedPorts);
    }

    /**
     * Simpan port app **lokal**: `rows()` → `plan()` → `write()` → metadata.
     *
     * @see PortOverrideWriter::persist()
     *
     * @param array<string,mixed>     $app
     * @param array<int|string,mixed> $posted
     * @param array<int,int|string>   $usedPorts tidak dipakai (host port tidak berubah)
     * @param ComposeOverrides|null   $overrides layout berkas override app (null =
     *                                           layout sesuai record app)
     * @return array{rows:array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>,app:array<string,mixed>}
     */
    public static function persist(AppStore $store, array $app, string $dir, array $posted, array $usedPorts, ?ComposeOverrides $overrides = null): array
    {
        return PortOverrideWriter::persist($store, $app, $dir, $posted, $usedPorts, $overrides);
    }

    /**
     * Simpan port app di server **agent** (tanpa filesystem): tulis metadata
     * `host_ports` saja.
     *
     * @see PortOverrideWriter::persistMetadata()
     *
     * @param array<string,mixed>     $app
     * @param array<int|string,mixed> $posted
     * @param array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}> $rows
     * @param array<int,int|string>   $usedPorts tidak dipakai (host port tidak berubah)
     * @param ComposeOverrides|null   $overrides layout berkas override app (null =
     *                                           layout sesuai record app)
     * @return array{rows:array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>,app:array<string,mixed>}
     */
    public static function persistMetadata(AppStore $store, array $app, array $posted, array $rows, array $usedPorts, ?ComposeOverrides $overrides = null): array
    {
        return PortOverrideWriter::persistMetadata($store, $app, $posted, $rows, $usedPorts, $overrides);
    }
}
