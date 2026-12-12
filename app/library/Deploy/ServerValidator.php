<?php
declare(strict_types=1);

namespace app\library\Deploy;

use RuntimeException;

/**
 * Normalisasi + validasi payload form/CRUD server (bagian "validasi" dari
 * {@see ServerResolver}; multi-server F0 — dipakai UI F0 & F1).
 *
 * Semua method statik murni tanpa I/O: masukannya array payload/dokumen,
 * keluarannya array ternormalisasi atau **RuntimeException** berbahasa
 * Indonesia yang siap ditampilkan ke user. Nilai rahasia (`token`/PEM) tidak
 * pernah ditulis ke pesan galat atau log.
 *
 * Normalisasi bentuk nilai yang **juga** dibaca accessor dokumen
 * (`port_range`) tetap tinggal di {@see ServerSpec::normalizePortRange()}
 * supaya hanya ada satu implementasi.
 */
final class ServerValidator
{
    /** Slug nama server: huruf kecil/angka, `-` boleh di tengah (pola prefix container). */
    private const NAME_PATTERN = '/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/';

    /**
     * Field yang **dikunci** pada baris server lokal (lihat {@see self::validateLocal()}).
     *
     * `id`, `tls_fingerprint`, serta state koneksi (`status`, `agent_version`,
     * `capabilities`, `last_seen_at`) tidak ada di sini karena memang tidak pernah
     * dibaca dari payload form — jadi tidak ada yang bisa dipalsukan lewat daftar ini.
     */
    private const LOCAL_LOCKED = ['name', 'kind', 'base_url', 'token', 'tls_cert_pem', 'enabled', 'port_range'];

    /**
     * Field yang boleh disesuaikan pada baris server lokal. `rates` bukan
     * identitas server (tarif per server untuk billing), jadi aman diubah.
     */
    private const LOCAL_EDITABLE = ['domain', 'notes', 'rates'];

    /** Key tarif per server yang dikenal (`rates.{cpu,ram,backup}`). */
    private const RATE_KEYS = ['cpu', 'ram', 'backup'];

    /** Domain dasar: huruf/angka/titik/strip, diawali & diakhiri alfanumerik. */
    private const DOMAIN_PATTERN = '/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/';

    /**
     * Normalisasi + validasi payload form server. **Hanya** boleh membuat
     * server `kind=agent` dari input user: server lokal adalah milik sistem
     * (hanya satu, yaitu "server ini sendiri").
     *
     * Aturan:
     *  - `name` wajib, slug huruf kecil/angka/`-`, ≤ 32 karakter (dinormalkan
     *    trim + lowercase); keunikan nama tetap ditegakkan `ServerStore::create()`;
     *  - `kind` default `agent`; nilai `local`/tak dikenal DITOLAK;
     *  - `base_url` wajib absolut `https://` (tanpa query/fragment/userinfo);
     *  - `token` wajib non-kosong;
     *  - `tls_cert_pem` wajib PEM X.509 valid; `tls_fingerprint` dihitung di sini;
     *  - `domain` opsional (kosong ⇒ ikut `APP_DOMAIN`);
     *  - `port_range` opsional: array `{start,end}` atau teks `"31000-31999"`;
     *    wajib 1–65535 dan `start < end`. Tumpang tindih dengan rentang server
     *    lain **DIIZINKAN** (port host bersifat per server) — bawaannya justru
     *    sama dengan rentang dashboard, lihat GOTCHA multi-server no. 70;
     *  - `notes`/`enabled` opsional;
     *  - `rates` opsional: array `{cpu, ram, backup}`; hanya nilai **numerik > 0**
     *    yang disimpan (0/negatif/string sampah dibuang). Key hasil validasi
     *    **selalu ada** (array, boleh kosong) sehingga penghapusan tarif bisa
     *    disimpan; key yang tidak diisi memakai tarif global (`Pricing`).
     *
     * Mengembalikan payload **ternormalisasi** yang hanya berisi field yang
     * dikenal (field asing — termasuk `id`/`created_at` — dibuang, jadi payload
     * tidak bisa dipakai untuk memalsukan identitas/jejak waktu). Rahasia
     * (token/PEM) tidak pernah ditulis ke log/pesan galat.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     * @throws RuntimeException pesan bahasa Indonesia yang siap ditampilkan ke user
     */
    public static function validate(array $payload): array
    {
        $name = strtolower(trim(ServerSpec::text($payload['name'] ?? '')));
        if ($name === '') {
            throw new RuntimeException('Nama server wajib diisi.');
        }
        if (strlen($name) > ServerSpec::MAX_NAME_LENGTH || preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new RuntimeException(
                'Nama server hanya boleh huruf kecil a-z, angka, dan strip (-), maksimal '
                . ServerSpec::MAX_NAME_LENGTH . ' karakter, serta diawali & diakhiri huruf/angka.'
            );
        }

        $kind = strtolower(trim(ServerSpec::text($payload['kind'] ?? '')));
        if ($kind === '') {
            $kind = 'agent';
        }
        if ($kind === 'local') {
            throw new RuntimeException(
                'Server lokal tidak bisa dibuat dari form: `kind=local` hanya milik sistem (satu server lokal = server ini sendiri).'
            );
        }
        if ($kind !== 'agent') {
            throw new RuntimeException("Jenis server \"{$kind}\" tidak dikenal; nilai yang sah: agent.");
        }

        $baseUrl = ServerSpec::assertAgentBaseUrl(trim(ServerSpec::text($payload['base_url'] ?? '')), []);

        $token = trim(ServerSpec::text($payload['token'] ?? $payload['token_ref'] ?? ''));
        if ($token === '') {
            throw new RuntimeException(
                'Token agent wajib diisi (salin dari keluaran agent/install.sh — hanya ditampilkan sekali di server itu).'
            );
        }

        $pem = trim(ServerSpec::text($payload['tls_cert_pem'] ?? ''));
        if ($pem === '') {
            throw new RuntimeException(
                'PEM sertifikat TLS agent wajib diisi (salin dari keluaran agent/install.sh).'
            );
        }

        $server = [
            'name' => $name,
            'kind' => $kind,
            'enabled' => self::normalizeEnabled($payload['enabled'] ?? true),
            'domain' => self::normalizeDomain(ServerSpec::text($payload['domain'] ?? '')),
            'notes' => self::normalizeNotes($payload['notes'] ?? ''),
            'base_url' => $baseUrl,
            'token' => $token,
            'tls_cert_pem' => $pem,
            // Fingerprint dihitung dashboard (bukan diketik user) — sekaligus
            // memvalidasi PEM; nilai itu dipakai UI untuk verifikasi manual.
            'tls_fingerprint' => ServerSpec::fingerprintFromPem($pem),
            // Tarif per server (opsional; kosong = tarif global). Selalu hadir
            // agar update bisa menghapus tarif lama dengan array kosong.
            'rates' => self::normalizeRates($payload['rates'] ?? null),
        ];

        // Port host bersifat PER SERVER (host berbeda), jadi rentang yang sama
        // dengan server lokal/agent lain SAH — lihat catatan di
        // {@see ServerSpec::normalizePortRange()}. Bentrok nyata tetap dicegah
        // saat alokasi port app (`AppPorts::onServer`).
        $range = ServerSpec::normalizePortRange($payload['port_range'] ?? null);
        if ($range !== null) {
            $server['port_range'] = $range;
        }

        return $server;
    }

    /**
     * Normalisasi + validasi payload untuk **baris server lokal** (diri sendiri).
     *
     * Server lokal bukan server agent: ia tidak punya `base_url`/token/PEM, dan
     * sebagian nilainya berasal dari `.env`/`config('deploy.*')`:
     *
     *  - **boleh diubah**: `domain` (opsional; dikosongkan ⇒ ikut `APP_DOMAIN`),
     *    `notes` (teks, ≤ {@see ServerSpec::MAX_NOTES_LENGTH}), dan `rates`
     *    (tarif billing per server — bukan identitas);
     *  - **dikunci**: `name`, `kind`, `base_url`, `token`, `tls_cert_pem`,
     *    `enabled`, `port_range`. Field yang dikirim dengan nilai **setara**
     *    (`"1"`/`on`/`true` untuk boolean, `"31000-31999"` ≡ `{start,end}` untuk
     *    rentang port) = **no-op**, bukan perubahan; nilai yang **berbeda**
     *    ditolak `RuntimeException` yang menyebut **nama** field-nya. Karena
     *    `kind` ada di daftar itu, `kind` tidak mungkin berubah dari `local`.
     *    Field yang tidak dikirim sama sekali tidak dianggap berubah.
     *
     * `port_range` **sengaja** dikunci: untuk baris lokal sumber kebenaran
     * rentang port adalah `.env` (`PORT_RANGE_START`/`PORT_RANGE_END`, lihat
     * `config('deploy.port_range')`), bukan registry server — membukanya lewat
     * jalur lain akan menciptakan sumber kebenaran kedua untuk hal yang sama.
     *
     * Mengembalikan payload ternormalisasi berisi **hanya** field yang boleh
     * berubah **dan** memang dikirim (field yang absen tidak ditulis ulang oleh
     * pemanggil, jadi nilai tersimpan tidak hilang). Rahasia (`token`/PEM) tidak
     * pernah masuk pesan galat: yang dibandingkan tetap nilainya, tetapi yang
     * disebut dalam pesan hanya **nama** field-nya — tidak ada nilai, tak ada log.
     *
     * @param array<string,mixed> $payload payload form (hanya field yang dikirim)
     * @param array<string,mixed> $local   dokumen baris lokal yang tersimpan
     * @return array<string,mixed>
     * @throws RuntimeException pesan bahasa Indonesia siap ditampilkan ke user
     */
    public static function validateLocal(array $payload, array $local): array
    {
        $changed = [];
        foreach (self::LOCAL_LOCKED as $field) {
            if (!array_key_exists($field, $payload)) {
                continue; // field tidak dikirim = tidak diubah
            }
            if (!self::localFieldUnchanged($field, $local[$field] ?? null, $payload[$field])) {
                $changed[] = $field;
            }
        }

        if ($changed !== []) {
            throw new RuntimeException(sprintf(
                'Server lokal adalah dashboard ini sendiri: field %s tidak bisa diubah dari halaman ini '
                . '(konfigurasinya datang dari .env/config). Yang bisa disesuaikan: %s.',
                implode(', ', $changed),
                implode(' & ', self::LOCAL_EDITABLE)
            ));
        }

        $out = [];
        if (array_key_exists('domain', $payload)) {
            $out['domain'] = self::normalizeDomain(ServerSpec::text($payload['domain']));
        }
        if (array_key_exists('notes', $payload)) {
            $out['notes'] = self::normalizeNotes($payload['notes']);
        }
        if (array_key_exists('rates', $payload)) {
            $out['rates'] = self::normalizeRates($payload['rates']);
        }

        return $out;
    }

    /**
     * Normalisasi tarif per server: hanya key `cpu`/`ram`/`backup` dengan nilai
     * **numerik > 0** yang dipertahankan. Key lain (termasuk yang bisa
     * menyesatkan) dibuang; nilai 0/negatif/string sampah juga dibuang sehingga
     * `Pricing::rates($server)` jatuh ke tarif global untuk key itu.
     *
     * @return array<string,float>
     */
    private static function normalizeRates(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $rates = [];
        foreach (self::RATE_KEYS as $key) {
            $value = $raw[$key] ?? null;
            if (!is_numeric($value)) {
                continue;
            }
            $rate = (float) $value;
            if ($rate > 0) {
                $rates[$key] = $rate;
            }
        }

        return $rates;
    }

    /**
     * Normalisasi domain dasar dari form (lowercase, tanpa titik akhir).
     * Kosong = ikut `APP_DOMAIN` (keputusan 4).
     *
     * @throws RuntimeException
     */
    private static function normalizeDomain(string $raw): string
    {
        $domain = strtolower(rtrim(trim($raw), '.'));
        if ($domain === '') {
            return '';
        }
        if (strlen($domain) > ServerSpec::MAX_DOMAIN_LENGTH
            || str_contains($domain, '://')
            || str_contains($domain, '/')
            || str_contains($domain, ':')
            || preg_match(self::DOMAIN_PATTERN, $domain) !== 1
        ) {
            throw new RuntimeException(
                'Domain server hanya boleh nama domain/IP (huruf kecil, angka, titik, strip) tanpa skema/path/port — '
                . 'atau dikosongkan agar mengikuti APP_DOMAIN.'
            );
        }

        return $domain;
    }

    /**
     * Normalisasi `enabled` (default true). String "0"/"false" tidak boleh
     * dianggap true (jebakan `(bool)` pada string).
     *
     * @throws RuntimeException
     */
    private static function normalizeEnabled(mixed $raw): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_int($raw)) {
            return $raw !== 0;
        }
        if (is_string($raw)) {
            $value = strtolower(trim($raw));
            if (in_array($value, ['1', 'true', 'yes', 'on', 'ya'], true)) {
                return true;
            }
            if (in_array($value, ['0', 'false', 'no', 'off', 'tidak'], true)) {
                return false;
            }
        }

        throw new RuntimeException('Nilai `enabled` server harus ya/tidak (true/false).');
    }

    /**
     * Normalisasi catatan server (opsional, teks pendek).
     *
     * @throws RuntimeException
     */
    private static function normalizeNotes(mixed $raw): string
    {
        if ($raw === null) {
            return '';
        }
        if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
            throw new RuntimeException('Catatan server harus berupa teks.');
        }

        $notes = trim((string) $raw);
        if (strlen($notes) > ServerSpec::MAX_NOTES_LENGTH) {
            throw new RuntimeException('Catatan server maksimal ' . ServerSpec::MAX_NOTES_LENGTH . ' karakter.');
        }

        return $notes;
    }

    /**
     * Field terkunci dianggap **tidak berubah**? Perbandingan longgar untuk bentuk
     * yang setara (boolean `"1"`/`on`/`true`, rentang port `"31000-31999"` ≡
     * `{start,end}`) supaya form yang mengirim ulang nilai yang sama tidak
     * ditolak; selebihnya perbandingan teks (trim, lowercase).
     *
     * Nilai tidak pernah masuk pesan galat — helper ini hanya mengembalikan bool.
     */
    private static function localFieldUnchanged(string $field, mixed $stored, mixed $submitted): bool
    {
        if ($field === 'enabled') {
            return self::boolText($stored) === self::boolText($submitted);
        }
        if ($field === 'port_range') {
            return self::rangeText($stored) === self::rangeText($submitted);
        }
        if ($field === 'base_url' || $field === 'tls_cert_pem') {
            return trim(ServerSpec::text($stored)) === trim(ServerSpec::text($submitted));
        }

        return strtolower(trim(ServerSpec::text($stored))) === strtolower(trim(ServerSpec::text($submitted)));
    }

    /** Bentuk baku boolean form (`"1"`/`"0"`, menerima `on`/`true`/`ya`, …). */
    private static function boolText(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $text = strtolower(trim(ServerSpec::text($value)));
        if (in_array($text, ['1', 'true', 'yes', 'on', 'ya'], true)) {
            return '1';
        }
        if (in_array($text, ['0', 'false', 'no', 'off', 'tidak', ''], true)) {
            return '0';
        }

        return $text;
    }

    /**
     * Bentuk teks rentang port (`"31000-31999"`) dari array `{start,end}` maupun
     * teks bebas (`-`, `..`, atau `:` sebagai pemisah) — dipakai **hanya** untuk
     * membandingkan nilai terkunci, bukan untuk validasi/penyimpanan.
     */
    private static function rangeText(mixed $value): string
    {
        if (is_array($value)) {
            return trim(ServerSpec::text($value['start'] ?? '')) . '-' . trim(ServerSpec::text($value['end'] ?? ''));
        }

        $parts = preg_split('/\s*(?:-|\.\.|:)\s*/', trim(ServerSpec::text($value))) ?: [];

        return count($parts) === 2 ? trim($parts[0]) . '-' . trim($parts[1]) : trim(ServerSpec::text($value));
    }
}
