<?php
declare(strict_types=1);

namespace app\library\Deploy;

use RuntimeException;

/**
 * Bagian **murni statik** dari {@see ServerResolver}: predikat & accessor
 * dokumen server (multi-server F0 — plan §4, §4.2, §4.3, §11).
 *
 * Semua method di sini **tanpa I/O** (tidak menyentuh store, tidak memanggil
 * jaringan): masukannya satu baris/dokumen server, keluarannya nilai proyeksi
 * atau **RuntimeException** yang siap ditampilkan. Pemisahan ini menjaga
 * `ServerResolver` (facade + memo snapshot) tetap kecil, sementara aturan
 * "nilai wajib server `kind=agent`" tetap satu tempat.
 *
 * Sifat *fail-fast* dipertahankan apa adanya: accessor yang nilainya wajib ada
 * pada server `kind=agent` (`base_url`, `token`, `tls_cert_pem`) MELEMPAR bila
 * kosong — tidak pernah jatuh diam-diam ke nilai lokal.
 *
 * Helper internal (`text()`, `label()`, `assertValidPem()`,
 * `assertAgentBaseUrl()`, `configPortRange()`, `isEmptyRange()`,
 * `normalizePortRange()`, `intFrom()`) ikut di sini karena dipakai lintas
 * kelas (mis. {@see ServerValidator}); semuanya statik murni tanpa state.
 */
final class ServerSpec
{
    /** Batas panjang nama server (slug) — pola sama `ContainerNames::MAX_PREFIX_LENGTH`. */
    public const MAX_NAME_LENGTH = 32;

    /** Port default agent (plan §10.6: agent diekspos di `:8443` HTTPS self-signed). */
    public const DEFAULT_AGENT_PORT = 8443;

    /** Batas panjang domain dasar server (batas FQDN). */
    public const MAX_DOMAIN_LENGTH = 253;

    /** Batas panjang catatan server (dokumen JSON di SQLite, bukan tempat teks bebas). */
    public const MAX_NOTES_LENGTH = 1000;

    /** Batas port TCP yang sah. */
    public const MIN_PORT = 1;
    public const MAX_PORT = 65535;

    /**
     * Capability minimal yang **wajib** sudah dilaporkan server `kind=agent`
     * sebelum app baru boleh dibuat di sana (misi `ms-f1-create-server`).
     *
     * Nilainya = op job yang benar-benar dipicu jalur create/deploy
     * (`deploy` — mode pertama {@see DeployWorkerLauncher::MODES}, satu sumber
     * yang sama dengan `capabilities` yang dilaporkan agent). Daftar ini
     * sengaja kecil: ia hanya menjaga "server yang belum pernah diuji" atau
     * "agent yang belum mendukung op dasar" agar tidak menerima app.
     *
     * @var array<int,string>
     */
    public const READY_CAPABILITIES = ['deploy'];

    /**
     * Server lokal? Berdasarkan `kind` (bukan sekadar id) — dokumen yang
     * mengaku ber-id `local` tapi ber-`kind` agent tetap BUKAN server lokal.
     *
     * @param array<string,mixed> $server
     */
    public static function isLocal(array $server): bool
    {
        return strtolower(trim(self::text($server['kind'] ?? ''))) === 'local';
    }

    /**
     * Proyeksi satu baris server untuk **pilihan di form** (kontrak view wizard
     * create — misi `ms-f1-create-server` & misi Frontend UI).
     *
     * Field yang keluar sengaja minimal dan **tidak rahasia**: `id`, `name`,
     * `kind`, `domain` (domain dasar efektif), `enabled`, `status`, dan
     * `capabilities` (jumlahnya saja tidak cukup untuk UI memutuskan — agent
     * yang belum siap harus terlihat). Token, PEM, `base_url`, dan `notes`
     * **tidak pernah** ikut: daftar ini dirender di HTML.
     *
     * @param array<string,mixed> $server
     * @return array{id:string,name:string,kind:string,domain:string,enabled:bool,status:string,capabilities:array<int,string>}
     */
    public static function option(array $server): array
    {
        $capabilities = [];
        foreach ((array) ($server['capabilities'] ?? []) as $capability) {
            $capability = trim(self::text($capability));
            if ($capability !== '') {
                $capabilities[$capability] = $capability;
            }
        }

        return [
            'id' => trim(self::text($server['id'] ?? '')),
            'name' => trim(self::text($server['name'] ?? '')),
            'kind' => self::isLocal($server) ? 'local' : 'agent',
            'domain' => self::domainFor($server),
            'enabled' => self::isEnabled($server),
            'status' => strtolower(trim(self::text($server['status'] ?? ''))),
            'capabilities' => array_values($capabilities),
        ];
    }

    /**
     * Server siap menerima app baru? **Fail-fast** — dipanggil jalur create
     * sebelum efek samping apa pun (misi `ms-f1-create-server`).
     *
     * Aturan (plan §4.2 & keputusan §9.3):
     *  - server lokal selalu siap (tidak ada prasyarat koneksi);
     *  - `enabled=false` ⇒ ditolak (admin sengaja menonaktifkannya);
     *  - `status=offline` ⇒ ditolak (Test connection terakhir gagal);
     *  - `kind=agent` **wajib** sudah melaporkan seluruh
     *    {@see self::READY_CAPABILITIES} dari hasil Test connection
     *    (`GET /version`); capability kosong/tidak lengkap ⇒ ditolak dengan
     *    pesan yang menyuruh admin menjalankan **Test connection** dulu
     *    (tanpa nilai itu tidak ada bukti agent hidup & mendukung op dasar).
     *
     * Pesan galat memuat identitas server (nama + id, **tanpa** token/base_url)
     * agar admin tahu server mana yang harus diperbaiki.
     *
     * @param array<string,mixed> $server
     * @throws RuntimeException server belum siap dipakai untuk membuat app
     */
    public static function assertReadyForCreate(array $server): void
    {
        if (self::isLocal($server)) {
            return;
        }

        $label = self::label($server);

        if (!self::isEnabled($server)) {
            throw new RuntimeException(
                $label . ' dinonaktifkan (enabled=false) — aktifkan dulu di halaman Servers sebelum '
                . 'membuat app di sana.'
            );
        }

        if (strtolower(trim(self::text($server['status'] ?? ''))) === 'offline') {
            throw new RuntimeException(
                $label . ' berstatus offline — jalankan Test connection di halaman Servers dan pastikan '
                . 'agent dapat dihubungi sebelum membuat app di sana.'
            );
        }

        $reported = [];
        foreach ((array) ($server['capabilities'] ?? []) as $capability) {
            $capability = trim(self::text($capability));
            if ($capability !== '') {
                $reported[$capability] = true;
            }
        }

        $missing = [];
        foreach (self::READY_CAPABILITIES as $capability) {
            if (!isset($reported[$capability])) {
                $missing[] = $capability;
            }
        }

        if ($missing !== []) {
            throw new RuntimeException(
                $label . ' belum siap menerima app baru: capability "'
                . implode('", "', $missing)
                . '" belum dilaporkan. Jalankan Test connection di halaman Servers dulu '
                . '(hasilnya menyimpan versi & capability agent).'
            );
        }
    }

    /**
     * Server aktif? Aturan **sama persis** dengan view form server
     * (`app/view/server/form.php`): nilai negatif eksplisit
     * (`0`/`false`/`no`/`off`/`tidak`/kosong) = non-aktif, selain itu aktif
     * (field absen ⇒ aktif — baris seed/registry lama tidak pernah terkunci).
     *
     * Sengaja tidak memakai `(bool)` langsung: `(bool) '0'` di PHP adalah
     * `false` **hanya** untuk string `"0"`, sedangkan `"false"`/`"off"` tetap
     * `true` — jebakan yang sudah dihindari normalizer `enabled` di
     * {@see ServerValidator::validate()}.
     *
     * @param array<string,mixed> $server
     */
    public static function isEnabled(array $server): bool
    {
        $raw = $server['enabled'] ?? '1';
        if (!is_scalar($raw)) {
            return true; // dokumen rusak → jangan mengunci server tanpa alasan
        }

        return !in_array(strtolower(trim((string) $raw)), ['', '0', 'false', 'no', 'off', 'tidak'], true);
    }

    /**
     * Domain dasar efektif server (keputusan 4: satu `APP_DOMAIN` per server;
     * subdomain app = `{subdomain}.{domain}`). Kosong ⇒ `config('deploy.app_domain')`
     * — jadi server lokal tetap memakai konfigurasi dashboard seperti sekarang.
     *
     * @param array<string,mixed> $server
     */
    public static function domainFor(array $server): string
    {
        $domain = strtolower(rtrim(trim(self::text($server['domain'] ?? '')), '.'));
        if ($domain !== '') {
            return $domain;
        }

        return self::configDomain();
    }

    /**
     * Domain dasar dari konfigurasi dashboard (`APP_DOMAIN`) — dipakai sebagai
     * fallback server ber-`domain` kosong dan oleh varian toleran
     * {@see ServerResolver::domainForAppOrLocal()} saat registry tidak terbaca.
     */
    public static function configDomain(): string
    {
        $fallback = strtolower(rtrim(trim((string) config('deploy.app_domain', 'example.com')), '.'));

        return $fallback !== '' ? $fallback : 'example.com';
    }

    /**
     * Rentang port host efektif server. Dokumen server menang; bila tidak ada
     * ⇒ `config('deploy.port_range')`.
     *
     * Dokumen yang ber-`port_range` **cacat** (bukan array/pasangan angka,
     * di luar 1–65535, `start >= end`) MELEMPAR — bukan diam-diam jatuh ke
     * rentang config, karena alokasi port dari rentang yang salah adalah bug
     * senyap. Pesannya memuat identitas server agar mudah didiagnosis.
     *
     * @param array<string,mixed> $server
     * @return array{start:int,end:int}
     * @throws RuntimeException bila `port_range` server cacat
     */
    public static function portRange(array $server): array
    {
        $raw = $server['port_range'] ?? null;
        if (self::isEmptyRange($raw)) {
            return self::configPortRange();
        }

        try {
            return self::normalizePortRange($raw) ?? self::configPortRange();
        } catch (RuntimeException $e) {
            throw new RuntimeException(
                self::label($server) . ' punya `port_range` yang tidak valid: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * Alamat dasar agent. Wajib ada, absolut, dan `https://` untuk server
     * `kind=agent` (keputusan 5: tidak ada fallback plain HTTP) — selain itu
     * MELEMPAR. Trailing slash dinormalkan (tanpa `/`).
     *
     * @param array<string,mixed> $server
     * @throws RuntimeException base_url kosong / bukan https absolut
     */
    public static function baseUrl(array $server): string
    {
        $baseUrl = trim(self::text($server['base_url'] ?? ''));
        if (self::isLocal($server)) {
            return $baseUrl;
        }

        return self::assertAgentBaseUrl($baseUrl, $server);
    }

    /**
     * Token bearer agent (alias lama: `token_ref`). Wajib non-kosong untuk
     * `kind=agent`.
     *
     * Jangan pernah menuliskan nilai kembalian ke log/pesan galat (rahasia).
     *
     * @param array<string,mixed> $server
     * @throws RuntimeException token kosong pada server agent
     */
    public static function token(array $server): string
    {
        $token = trim(self::text($server['token'] ?? $server['token_ref'] ?? ''));
        if ($token === '' && !self::isLocal($server)) {
            throw new RuntimeException(
                self::label($server) . ': token agent kosong — panggilan ke agent ditolak (fail-fast). '
                . 'Isi ulang di halaman Servers dari keluaran agent/install.sh.'
            );
        }

        return $token;
    }

    /**
     * PEM sertifikat TLS agent. Wajib ada & benar-benar sertifikat X.509 untuk
     * `kind=agent` (tanpa PEM, pinning tidak mungkin ⇒ tidak ada `verify=false`).
     *
     * @param array<string,mixed> $server
     * @throws RuntimeException PEM kosong atau tidak bisa dibaca sebagai X.509
     */
    public static function tlsCertPem(array $server): string
    {
        $pem = trim(self::text($server['tls_cert_pem'] ?? ''));
        if (self::isLocal($server)) {
            return $pem;
        }

        self::assertValidPem($pem, ' untuk ' . self::label($server));

        return $pem;
    }

    /**
     * Port TCP agent: port eksplisit pada `base_url`, jika tidak ada ⇒
     * {@see self::DEFAULT_AGENT_PORT} (`8443`, plan §10.6). Untuk server lokal
     * nilai ini tidak bermakna (dipakai hanya sebagai default aman).
     *
     * @param array<string,mixed> $server
     * @throws RuntimeException bila server agent tidak punya base_url sah
     */
    public static function agentPort(array $server): int
    {
        $baseUrl = self::baseUrl($server);
        if ($baseUrl === '') {
            return self::DEFAULT_AGENT_PORT;
        }

        $port = parse_url($baseUrl, PHP_URL_PORT);
        if (is_int($port) && $port >= self::MIN_PORT && $port <= self::MAX_PORT) {
            return $port;
        }

        return self::DEFAULT_AGENT_PORT;
    }

    /**
     * Fingerprint SHA-256 sertifikat (hex huruf kecil, tanpa `:`).
     *
     * Dipakai form Add Server (keputusan 6 / plan §11.5): dashboard menghitung
     * fingerprint dari PEM yang ditempel admin, sehingga **tidak ada peluang
     * salah ketik**; nilainya tetap ditampilkan untuk verifikasi manual.
     *
     * @throws RuntimeException PEM bukan sertifikat X.509 / gagal dihitung
     */
    public static function fingerprintFromPem(string $pem): string
    {
        $pem = trim($pem);
        self::assertValidPem($pem, '');

        $cert = @openssl_x509_read($pem);
        if ($cert === false) {
            throw new RuntimeException('Fingerprint sertifikat tidak bisa dihitung: PEM tidak bisa dibaca sebagai X.509.');
        }

        $fingerprint = @openssl_x509_fingerprint($cert, 'sha256');
        if (!is_string($fingerprint) || trim($fingerprint) === '') {
            throw new RuntimeException('Fingerprint SHA-256 sertifikat tidak bisa dihitung.');
        }

        return strtolower(str_replace(':', '', trim($fingerprint)));
    }

    // ==================================================================
    // Helper bersama (statik murni, dipakai ServerValidator)
    // ==================================================================

    /**
     * Ambil nilai sebagai string tanpa konversi liar: array/objek/null ⇒ ''
     * (pemanggil akan menolaknya sebagai "kosong" dengan pesan yang jelas),
     * sehingga tidak ada warning "Array to string conversion".
     */
    public static function text(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        return '';
    }

    /**
     * Label server untuk pesan galat (naik ke id bila nama kosong).
     *
     * @param array<string,mixed> $server
     */
    public static function label(array $server): string
    {
        $name = trim(self::text($server['name'] ?? ''));
        $id = trim(self::text($server['id'] ?? ''));
        if ($name !== '' && $id !== '') {
            return "Server \"{$name}\" ({$id})";
        }
        if ($name !== '') {
            return "Server \"{$name}\"";
        }

        return $id !== '' ? "Server ({$id})" : 'Server tanpa id';
    }

    /** @throws RuntimeException bila bukan PEM X.509 yang bisa dibaca */
    public static function assertValidPem(string $pem, string $where): void
    {
        if ($pem === '') {
            throw new RuntimeException(
                "PEM sertifikat TLS agent{$where} belum diisi — ambil dari keluaran agent/install.sh di server itu."
            );
        }
        if (!str_contains($pem, '-----BEGIN CERTIFICATE-----') || @openssl_x509_read($pem) === false) {
            throw new RuntimeException(
                "PEM sertifikat TLS agent{$where} tidak bisa dibaca (bukan sertifikat X.509 valid). "
                . 'Salin ulang seluruh blok -----BEGIN CERTIFICATE----- … -----END CERTIFICATE-----.'
            );
        }
    }

    /**
     * Validasi alamat agent: absolut `https://host[:port]`, tanpa userinfo,
     * query, fragment, atau spasi. Mengembalikan bentuk ternormalisasi (trailing
     * slash dibuang).
     *
     * @param array<string,mixed> $server untuk identitas di pesan galat
     * @throws RuntimeException
     */
    public static function assertAgentBaseUrl(string $baseUrl, array $server): string
    {
        $prefix = $server === [] ? '' : self::label($server) . ': ';
        if ($baseUrl === '') {
            throw new RuntimeException($prefix . 'alamat agent (base_url) wajib diisi, mis. https://10.0.0.12:8443.');
        }
        if (preg_match('/\s/', $baseUrl) === 1) {
            throw new RuntimeException($prefix . 'alamat agent tidak boleh mengandung spasi.');
        }

        $scheme = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));
        if ($scheme === 'http') {
            throw new RuntimeException(
                $prefix . 'alamat agent wajib https:// — TLS ter-pin adalah keputusan yang dikunci, '
                . 'tidak ada mode plain HTTP.'
            );
        }

        $host = (string) parse_url($baseUrl, PHP_URL_HOST);
        $port = parse_url($baseUrl, PHP_URL_PORT);
        if ($scheme !== 'https' || $host === '') {
            throw new RuntimeException(
                $prefix . 'alamat agent tidak valid: harus absolut https://host[:port] (tanpa path, query, atau fragment).'
            );
        }
        if ($port !== null && (!is_int($port) || $port < self::MIN_PORT || $port > self::MAX_PORT)) {
            throw new RuntimeException($prefix . 'port pada alamat agent tidak valid (harus 1–65535).');
        }
        if (parse_url($baseUrl, PHP_URL_USER) !== null || parse_url($baseUrl, PHP_URL_PASS) !== null) {
            throw new RuntimeException($prefix . 'alamat agent tidak boleh memuat kredensial user:pass.');
        }
        if (parse_url($baseUrl, PHP_URL_QUERY) !== null || parse_url($baseUrl, PHP_URL_FRAGMENT) !== null) {
            throw new RuntimeException($prefix . 'alamat agent tidak boleh memuat query atau fragment.');
        }

        return rtrim($baseUrl, '/');
    }

    /**
     * Rentang port config (`deploy.port_range`) sebagai bentuk baku.
     *
     * @return array{start:int,end:int}
     */
    public static function configPortRange(): array
    {
        $range = config('deploy.port_range', ['start' => 30000, 'end' => 30999]);
        $start = is_array($range) ? (int) ($range['start'] ?? 30000) : 30000;
        $end = is_array($range) ? (int) ($range['end'] ?? 30999) : 30999;

        return ['start' => $start, 'end' => $end];
    }

    /** `port_range` dianggap tidak ada? (null, '', array kosong) */
    public static function isEmptyRange(mixed $raw): bool
    {
        if ($raw === null) {
            return true;
        }
        if (is_string($raw)) {
            return trim($raw) === '';
        }
        if (is_array($raw)) {
            return $raw === [];
        }

        return false;
    }

    /**
     * Normalisasi `port_range` dari form: array `{start,end}` atau teks
     * `"31000-31999"` (`-`, `..`, atau `:` sebagai pemisah). Mengembalikan null
     * bila tidak diisi; MELEMPAR bila bentuk/nilainya tidak sah.
     *
     * Tumpang tindih antar-server **tidak** ditolak: port host milik masing-masing
     * server, dan rentang bawaan agent (30000–30999) memang sama dengan bawaan
     * dashboard. Satu-satunya bentrok yang nyata adalah port yang sudah dipakai di
     * server yang sama — itu dicegah saat alokasi (`AppPorts::onServer`). Bila
     * dashboard dan agent berada di HOST yang sama, operator wajib memilih rentang
     * berbeda secara manual (GOTCHA multi-server no. 70).
     *
     * @return array{start:int,end:int}|null
     * @throws RuntimeException
     */
    public static function normalizePortRange(mixed $raw): ?array
    {
        if (self::isEmptyRange($raw)) {
            return null;
        }

        $start = null;
        $end = null;
        if (is_array($raw)) {
            $start = self::intFrom($raw['start'] ?? null);
            $end = self::intFrom($raw['end'] ?? null);
        } elseif (is_string($raw)) {
            $parts = preg_split('/\s*(?:-|\.\.|:)\s*/', trim($raw)) ?: [];
            if (count($parts) === 2) {
                $start = self::intFrom($parts[0]);
                $end = self::intFrom($parts[1]);
            }
        }

        if ($start === null || $end === null
            || $start < self::MIN_PORT || $end > self::MAX_PORT || $start >= $end
        ) {
            throw new RuntimeException(
                'Rentang port server harus 1–65535 dengan start < end (mis. 31000–31999).'
            );
        }

        return ['start' => $start, 'end' => $end];
    }

    /** Angka bulat dari input form (string digit atau int); selain itu null. */
    public static function intFrom(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d{1,5}$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }
}
