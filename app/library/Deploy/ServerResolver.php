<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Storage\ServerStore;
use RuntimeException;
use Throwable;

/**
 * Satu titik resolusi server (multi-server F0 — plan §4, §4.2, §4.3, §11).
 *
 * Tujuan kelas ini: **"app X di server Y" tidak pernah lagi diam-diam dijalankan
 * di server lokal**. Karena itu setiap jalur resolusi bersifat *fail-fast*:
 * id server yang tidak dikenal MELEMPAR, bukan jatuh ke server lokal, dan
 * accessor yang nilainya wajib ada pada server `kind=agent` (`base_url`, `token`,
 * `tls_cert_pem`) juga melempar bila kosong.
 *
 * Bentuk kelas (pilihan sadar, konsisten dengan gaya repo):
 *  - **logika murni = statik** dipindahkan utuh ke {@see ServerSpec}
 *    (`isLocal()`, `domainFor()`, `configDomain()`, `portRange()`, `baseUrl()`,
 *    `token()`, `tlsCertPem()`, `agentPort()`, `fingerprintFromPem()`, …) —
 *    tanpa I/O, mudah diuji tanpa store. Method publik di kelas ini tetap ada
 *    sebagai **delegator tipis** supaya pemanggil/test lama tidak berubah;
 *  - **logika yang menyentuh store = instance** (`local()`, `resolve()`,
 *    `resolveForApp()`/`serverForApp()`, `domainForApp()`). `findForApp()`
 *    adalah varian `null` khusus jalur pembersihan record app (§7.14) —
 *    **bukan** untuk operasi.
 *    Store disuntikkan lewat konstruktor,
 *    sehingga tes cukup memakai `new ServerResolver(new ServerStore($pathTemp))`
 *    — pola yang sama dengan `AppStore`/`UserStore` (path `.sqlite` di
 *    konstruktor), jadi kelas ini tidak perlu tahu-menahu soal path;
 *  - **validasi payload form** ada di {@see ServerValidator} (`validate()`,
 *    `validateLocal()` + normalizer) — statik murni, tetap dijangkau lewat
 *    method publik kelas ini;
 *  - **varian toleran untuk perakitan FQDN/display = statik** dengan resolver
 *    opsional ({@see self::domainForAppOrLocal()}) supaya helper view tidak
 *    pernah meledak hanya karena registry server tidak terbaca.
 *
 * Tidak ada state lintas-request: satu-satunya properti instance hanya handle
 * store dan seluruh pembacaan dilakukan per panggilan — aman untuk worker
 * Webman persistent. Pengecualian yang **disengaja** (misi `ms-f1-domain`):
 * `self::$memo` — snapshot registry server yang divalidasi ulang terhadap cap
 * berkas basis data (**path + mtime + size**, termasuk `-wal`/`-shm`) pada tiap
 * pembacaan. Kunci memo memuat identitas berkas sehingga ia tidak pernah
 * menyajikan data dari berkas store lain, dan perubahan store (WAL bertambah
 * tiap commit) selalu membatalkannya. Lihat {@see self::snapshot()} dan
 * {@see self::forgetMemo()}.
 *
 * Catatan peran: fase F0 **tidak** melakukan panggilan HTTP ke agent (itu F1).
 * Kelas ini hanya menyiapkan nilai yang nanti dipakai `AgentClient`; nilainya
 * dipakai apa adanya (base_url https, token, PEM, domain, port range).
 */
final class ServerResolver
{
    /**
     * Batas & capability server — **sumber tunggal** ada di {@see ServerSpec}.
     * Konstanta publik dipertahankan di sini (nilai identik) karena dipakai
     * pemanggil lama (`ServerResolver::DEFAULT_AGENT_PORT`, …).
     */
    public const MAX_NAME_LENGTH = ServerSpec::MAX_NAME_LENGTH;

    public const DEFAULT_AGENT_PORT = ServerSpec::DEFAULT_AGENT_PORT;

    public const MAX_DOMAIN_LENGTH = ServerSpec::MAX_DOMAIN_LENGTH;

    public const MAX_NOTES_LENGTH = ServerSpec::MAX_NOTES_LENGTH;

    public const MIN_PORT = ServerSpec::MIN_PORT;

    public const MAX_PORT = ServerSpec::MAX_PORT;

    /** @var array<int,string> */
    public const READY_CAPABILITIES = ServerSpec::READY_CAPABILITIES;

    private readonly ServerStore $servers;

    /**
     * Memo per-proses snapshot registry server (misi `ms-f1-domain`).
     *
     * Bukan cache lintas-request yang bocor: tiap pembacaan memvalidasi cap
     * berkas basis data (**path + mtime + size** berkas `.sqlite` beserta
     * `-wal`/`-shm`) yang disimpan bersama snapshot, sehingga setiap perubahan
     * store otomatis membatalkan memo dan tidak ada data basi yang disajikan.
     * Kunci = path berkas, jadi dua store berbeda (mis. `database/rames.sqlite`
     * dan berkas temp saat tes) tidak pernah saling menyilang.
     *
     * Alasan keberadaannya: `app_subdomain_of()` dipanggil per baris app di
     * daftar app; tanpa memo itu berarti satu kueri penuh + decode JSON per
     * baris. Pola ini sama dengan `SqliteStore::$schemaReady`.
     *
     * @var array<string,array{stamp:string,servers:array<int,array<string,mixed>>}>
     */
    private static array $memo = [];

    /**
     * @param ServerStore|null $servers store server; null = `ServerStore()` bawaan
     *                                  (path `config('deploy.sqlite_file')`).
     *                                  Tes memakai `new ServerStore($fileTemp)`.
     */
    public function __construct(?ServerStore $servers = null)
    {
        $this->servers = $servers ?? new ServerStore();
    }

    /**
     * Kosongkan memo snapshot registry server.
     *
     * Dipakai tes yang mengganti isi berkas store di luar jalur normal, dan
     * sebagai jaring pengaman operasional. `null`/kosong = bersihkan semua.
     */
    public static function forgetMemo(?string $file = null): void
    {
        if ($file === null || $file === '') {
            self::$memo = [];

            return;
        }

        unset(self::$memo[$file]);
    }

    // ==================================================================
    // Resolusi (menyentuh store)
    // ==================================================================

    /**
     * Dokumen server lokal (diri sendiri) — `ServerStore::local()` (termasuk
     * self-heal bila barisnya hilang dari snapshot lama).
     *
     * @return array<string,mixed>
     */
    public function local(): array
    {
        return $this->servers->local();
    }

    /**
     * Seluruh baris registry server (server lokal selalu yang pertama).
     *
     * **Tanpa** penyaringan hak akses: pemanggil yang menyaring (mis.
     * `ServerAccess`) — kelas ini tidak menyalin logika role. Dipakai form
     * wizard create untuk menyusun daftar pilihan server (misi
     * `ms-f1-create-server`).
     *
     * @return array<int,array<string,mixed>>
     */
    public function all(): array
    {
        return $this->servers->all();
    }

    /**
     * Server dari registry berdasarkan id.
     *
     * `$serverId` kosong ⇒ `LOCAL_ID` (kompatibilitas app lama yang belum punya
     * `server_id`). Id tidak dikenal ⇒ **RuntimeException** — TIDAK pernah
     * mengembalikan server lokal secara diam-diam (itulah bug paling berbahaya
     * yang dicegah kelas ini, plan §3 butir 4).
     *
     * Baris lokal dibaca dari snapshot (memo) dan di-self-heal lewat
     * {@see self::local()} hanya bila barisnya memang hilang.
     *
     * @return array<string,mixed>
     * @throws RuntimeException bila id tidak ada di registry server
     */
    public function resolve(string $serverId): array
    {
        $id = trim($serverId);
        if ($id === '') {
            $id = ServerStore::LOCAL_ID;
        }

        if ($id === ServerStore::LOCAL_ID) {
            // Lewat snapshot (memo) supaya daftar app tidak menembak store per
            // baris; baris yang hilang tetap di-self-heal lewat `local()`.
            return $this->findInSnapshot($id) ?? $this->local();
        }

        $server = $this->findInSnapshot($id);
        if ($server === null) {
            throw new RuntimeException(
                "Server tidak dikenal: \"{$id}\". Periksa registry server (halaman Servers) — "
                . 'operasi dibatalkan, bukan dijalankan di server lokal.'
            );
        }

        return $server;
    }

    /**
     * Server pemilik app: dari `$app['server_id']` (kosong/absen ⇒ server lokal).
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     * @throws RuntimeException bila `server_id` app menunjuk server yang tidak ada
     */
    public function resolveForApp(array $app): array
    {
        return $this->resolve(ServerSpec::text($app['server_id'] ?? ''));
    }

    /**
     * Server pemilik app **bila barisnya masih ada** di registry; `null` bila
     * `server_id` app menunjuk server yang sudah dihapus dari halaman Servers
     * (app yatim).
     *
     * Bedanya dengan {@see self::resolveForApp()}: hanya baris yang benar-benar
     * tidak ada yang menghasilkan `null` — registry yang **tidak terbaca** tetap
     * melempar, supaya kegagalan I/O tidak pernah disimpulkan sebagai "server
     * sudah dihapus". Dipakai jalur yang harus tetap bisa menuntaskan pekerjaan
     * lokal tanpa server (menghapus record app, §7.14) — operasi lain **wajib**
     * tetap memakai `resolveForApp()` yang fail-fast.
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>|null
     * @throws RuntimeException bila registry server tidak terbaca
     */
    public function findForApp(array $app): ?array
    {
        $id = trim(ServerSpec::text($app['server_id'] ?? ''));
        if ($id === '') {
            $id = ServerStore::LOCAL_ID;
        }

        if ($id === ServerStore::LOCAL_ID) {
            return $this->findInSnapshot($id) ?? $this->local();
        }

        return $this->findInSnapshot($id);
    }

    /**
     * Nama utama (misi `ms-f1-domain`) untuk {@see self::resolveForApp()} —
     * dipakai jalur domain supaya tidak ada dua kosakata untuk hal yang sama.
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     * @throws RuntimeException bila `server_id` app menunjuk server yang tidak ada
     */
    public function serverForApp(array $app): array
    {
        return $this->resolveForApp($app);
    }

    /**
     * Domain dasar efektif **server pemilik app** (keputusan 4: subdomain app =
     * `{label}.{servers.domain}`) — fail-fast: `server_id` yang menunjuk server
     * tak dikenal MELEMPAR, bukan diam-diam memakai `APP_DOMAIN` lokal.
     *
     * Pakai ini di jalur operasi (deploy/SSL/nginx), jangan menyusun sendiri
     * `domainFor(resolveForApp($app))` di pemanggil.
     *
     * @param array<string,mixed> $app
     * @throws RuntimeException bila server app tidak dikenal
     */
    public function domainForApp(array $app): string
    {
        return self::domainFor($this->serverForApp($app));
    }

    /**
     * Domain dasar efektif server pemilik app untuk **perakitan FQDN/display**
     * (helper `app_subdomain*()`, kebijakan subdomain): tidak pernah melempar —
     * bila registry server tidak bisa dibaca (belum dikonfigurasi, berkas tidak
     * terbaca) atau `server_id` app menunjuk server yang sudah hilang, dipakai
     * `config('deploy.app_domain')` seperti sebelum multi-server.
     *
     * Sifat toleran itu disengaja: helper ini merender daftar app, sehingga satu
     * baris data rusak tidak boleh membuat seluruh halaman gagal. Jalur operasi
     * tetap memakai {@see self::domainForApp()} yang fail-fast.
     *
     * Statik + resolver opsional supaya pemanggil yang sudah memiliki resolver
     * (mis. `SubdomainManager`, tes dengan store temp) memakai store yang sama
     * tanpa memaksa membuat store default di lingkungan yang belum siap.
     *
     * @param array<string,mixed> $app
     * @param self|null $resolver resolver yang dipakai; null = store default
     */
    public static function domainForAppOrLocal(array $app, ?self $resolver = null): string
    {
        try {
            return ($resolver ?? new self())->domainForApp($app);
        } catch (Throwable) {
            return self::configDomain();
        }
    }

    // ==================================================================
    // Predikat & accessor (delegasi murni ke ServerSpec)
    // ==================================================================

    /**
     * Server lokal? Berdasarkan `kind` (bukan sekadar id) — lihat
     * {@see ServerSpec::isLocal()}.
     *
     * @param array<string,mixed> $server
     */
    public static function isLocal(array $server): bool
    {
        return ServerSpec::isLocal($server);
    }

    /**
     * Proyeksi satu baris server untuk **pilihan di form** (kontrak view wizard
     * create) — lihat {@see ServerSpec::option()}.
     *
     * @param array<string,mixed> $server
     * @return array{id:string,name:string,kind:string,domain:string,enabled:bool,status:string,capabilities:array<int,string>}
     */
    public static function option(array $server): array
    {
        return ServerSpec::option($server);
    }

    /**
     * Server siap menerima app baru? **Fail-fast** sebelum efek samping apa pun
     * (misi `ms-f1-create-server`) — aturan lengkap di
     * {@see ServerSpec::assertReadyForCreate()}.
     *
     * @param array<string,mixed> $server
     * @throws RuntimeException server belum siap dipakai untuk membuat app
     */
    public static function assertReadyForCreate(array $server): void
    {
        ServerSpec::assertReadyForCreate($server);
    }

    /**
     * Server aktif? Aturan **sama persis** dengan view form server — lihat
     * {@see ServerSpec::isEnabled()}.
     *
     * @param array<string,mixed> $server
     */
    public static function isEnabled(array $server): bool
    {
        return ServerSpec::isEnabled($server);
    }

    /**
     * Domain dasar efektif server; kosong ⇒ `config('deploy.app_domain')` —
     * lihat {@see ServerSpec::domainFor()}.
     *
     * @param array<string,mixed> $server
     */
    public static function domainFor(array $server): string
    {
        return ServerSpec::domainFor($server);
    }

    /**
     * Domain dasar dari konfigurasi dashboard (`APP_DOMAIN`) — lihat
     * {@see ServerSpec::configDomain()}.
     */
    public static function configDomain(): string
    {
        return ServerSpec::configDomain();
    }

    /**
     * Rentang port host efektif server (dokumen menang, lalu config) —
     * **MELEMPAR** bila `port_range` server cacat. Lihat
     * {@see ServerSpec::portRange()}.
     *
     * @param array<string,mixed> $server
     * @return array{start:int,end:int}
     * @throws RuntimeException bila `port_range` server cacat
     */
    public static function portRange(array $server): array
    {
        return ServerSpec::portRange($server);
    }

    /**
     * Alamat dasar agent (wajib absolut `https://` untuk `kind=agent`) — lihat
     * {@see ServerSpec::baseUrl()}.
     *
     * @param array<string,mixed> $server
     * @throws RuntimeException base_url kosong / bukan https absolut
     */
    public static function baseUrl(array $server): string
    {
        return ServerSpec::baseUrl($server);
    }

    /**
     * Token bearer agent (alias lama: `token_ref`); jangan pernah dicatat ke
     * log/pesan galat (rahasia). Lihat {@see ServerSpec::token()}.
     *
     * @param array<string,mixed> $server
     * @throws RuntimeException token kosong pada server agent
     */
    public static function token(array $server): string
    {
        return ServerSpec::token($server);
    }

    /**
     * PEM sertifikat TLS agent (wajib & harus X.509 untuk `kind=agent`) — lihat
     * {@see ServerSpec::tlsCertPem()}.
     *
     * @param array<string,mixed> $server
     * @throws RuntimeException PEM kosong atau tidak bisa dibaca sebagai X.509
     */
    public static function tlsCertPem(array $server): string
    {
        return ServerSpec::tlsCertPem($server);
    }

    /**
     * Port TCP agent (default {@see self::DEFAULT_AGENT_PORT}) — lihat
     * {@see ServerSpec::agentPort()}.
     *
     * @param array<string,mixed> $server
     * @throws RuntimeException bila server agent tidak punya base_url sah
     */
    public static function agentPort(array $server): int
    {
        return ServerSpec::agentPort($server);
    }

    /**
     * Fingerprint SHA-256 sertifikat (hex huruf kecil, tanpa `:`) — lihat
     * {@see ServerSpec::fingerprintFromPem()}.
     *
     * @throws RuntimeException PEM bukan sertifikat X.509 / gagal dihitung
     */
    public static function fingerprintFromPem(string $pem): string
    {
        return ServerSpec::fingerprintFromPem($pem);
    }

    // ==================================================================
    // Validasi form/CRUD server (delegasi murni ke ServerValidator)
    // ==================================================================

    /**
     * Normalisasi + validasi payload form server (`kind=agent` saja) — aturan
     * lengkap di {@see ServerValidator::validate()}.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     * @throws RuntimeException pesan bahasa Indonesia yang siap ditampilkan ke user
     */
    public function validate(array $payload): array
    {
        return ServerValidator::validate($payload);
    }

    /**
     * Normalisasi + validasi payload untuk **baris server lokal** — aturan
     * lengkap di {@see ServerValidator::validateLocal()}.
     *
     * @param array<string,mixed> $payload payload form (hanya field yang dikirim)
     * @param array<string,mixed> $local   dokumen baris lokal yang tersimpan
     * @return array<string,mixed>
     * @throws RuntimeException pesan bahasa Indonesia siap ditampilkan ke user
     */
    public static function validateLocal(array $payload, array $local): array
    {
        return ServerValidator::validateLocal($payload, $local);
    }

    // ==================================================================
    // Snapshot registry (memo per-proses)
    // ==================================================================

    /**
     * Snapshot registry server dengan memo per-proses (lihat {@see self::$memo}).
     *
     * Urutan penting: cap berkas dibaca **sebelum** dan **sesudah** kueri; hasil
     * hanya dimoisasi bila kedua cap sama. Bila berkas berubah di tengah
     * pembacaan, hasilnya bisa berasal dari dua keadaan berbeda — lebih baik
     * dibuang (dibaca lagi pada panggilan berikutnya) daripada disajikan basi.
     *
     * `clearstatcache()` dipanggil per cap: worker Webman persistent menyimpan
     * cache `stat` per proses, sehingga tanpa itu berkas yang berubah tidak
     * akan terlihat berubah.
     *
     * @return array<int,array<string,mixed>>
     */
    private function snapshot(): array
    {
        $file = $this->servers->path();
        $before = self::fileStamp($file);

        $cached = self::$memo[$file] ?? null;
        if ($cached !== null && $cached['stamp'] === $before) {
            return $cached['servers'];
        }

        $servers = $this->servers->all();
        if (self::fileStamp($file) === $before) {
            self::$memo[$file] = ['stamp' => $before, 'servers' => $servers];
        }

        return $servers;
    }

    /**
     * Cari server (termasuk baris lokal) di dalam snapshot.
     *
     * @return array<string,mixed>|null
     */
    private function findInSnapshot(string $id): ?array
    {
        foreach ($this->snapshot() as $server) {
            if ((string) ($server['id'] ?? '') === $id) {
                return $server;
            }
        }

        return null;
    }

    /**
     * Cap berkas basis data untuk validitas memo: `mtime:size:inode` berkas
     * utama + `-wal` + `-shm`.
     *
     * WAL wajib ikut: SQLite mode WAL menulis ke `-wal` dan menyentuh berkas
     * utama hanya saat checkpoint, sehingga `mtime`/`size` berkas utama saja
     * tidak cukup untuk mendeteksi commit (apalagi yang panjangnya kebetulan
     * sama dan terjadi dalam detik yang sama). Inode ikut supaya berkas yang
     * DIGANTI (restore/rename atomik) langsung dianggap berbeda.
     */
    private static function fileStamp(string $file): string
    {
        $parts = [];
        foreach ([$file, $file . '-wal', $file . '-shm'] as $path) {
            clearstatcache(true, $path);
            $stat = @stat($path);
            $parts[] = $stat === false ? '-' : $stat['mtime'] . ':' . $stat['size'] . ':' . $stat['ino'];
        }

        return implode('|', $parts);
    }
}
