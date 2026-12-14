<?php
declare(strict_types=1);

namespace app\library\Adminer;

use InvalidArgumentException;

/**
 * Aturan permintaan proxy Adminer: deteksi halaman login, keputusan pemulihan
 * sesi, normalisasi path (guard SSRF), dan pelengkapan query login.
 *
 * Semua method statik murni (tanpa I/O/state) supaya bisa diuji tanpa HTTP
 * maupun Docker. Kontrak publiknya tetap diekspos lewat {@see AdminerProxy}.
 */
final class AdminerRequestRules
{
    /** Batas byte yang dipindai untuk mendeteksi halaman login (respons HTML). */
    public const STALE_SCAN_BYTES = 65536;

    /**
     * Token form login Adminer (`name='token' value='…'`).
     */
    public static function extractToken(string $html): ?string
    {
        if (preg_match('/name=[\'"]token[\'"]\s+value=[\'"]([^\'"]+)[\'"]/', $html, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    /**
     * Query (tanpa '?') dari sebuah `Location`.
     */
    public static function queryOfLocation(string $location): string
    {
        $pos = strpos($location, '?');
        if ($pos === false) {
            return '';
        }
        $query = substr($location, $pos + 1);
        $hash = strpos($query, '#');
        if ($hash !== false) {
            $query = substr($query, 0, $hash);
        }

        return $query;
    }

    /**
     * Apakah potongan body ini halaman login Adminer (bukan halaman data).
     */
    public static function looksLikeLoginForm(string $body): bool
    {
        return str_contains($body, AdminerProxy::LOGIN_FORM_MARKER);
    }

    /**
     * Apakah respons ini halaman login Adminer ⇒ sesi helper tidak dikenal (basi)
     * atau kredensial otomatis ditolak.
     *
     * Status yang mungkin: 200 (tanpa konteks server) atau 401/403 (`auth_error()`
     * saat URL membawa `?username=`). Status lain (413 batas ukuran, 500, …)
     * **bukan** halaman login → tidak pernah dipulihkan/diulang.
     *
     * @param array{status:int,headers:array<string,array<int,string>>,body_file:string,size:int} $result
     */
    public static function isLoginPageResponse(array $result): bool
    {
        if (!in_array((int) $result['status'], [200, 401, 403], true)) {
            return false;
        }
        if (!str_contains(strtolower(AdminerHeaders::headerFirst((array) $result['headers'], 'content-type')), 'text/html')) {
            return false;
        }
        $size = (int) $result['size'];
        if ($size <= 0 || $size > self::STALE_SCAN_BYTES) {
            return false;
        }

        return self::looksLikeLoginForm(AdminerTempStore::readBody((string) $result['body_file'], self::STALE_SCAN_BYTES));
    }

    /**
     * Boleh tidaknya halaman login dipulihkan (login ulang + ulangi SEKALI).
     *
     * Hanya bila sesi lama memang pernah ada (basi) atau login otomatis baru saja
     * dijalankan. Mode manual tanpa sesi (kunjungan pertama, user mengetik sendiri)
     * → halaman login adalah hasil yang diharapkan, tidak perlu diulang.
     */
    public static function canRecoverLoginPage(bool $hadSession, bool $autoLoggedIn): bool
    {
        return $hadSession || $autoLoggedIn;
    }

    /**
     * Apakah metode ini mengubah data (efek samping bila diulang).
     */
    public static function isMutating(string $method): bool
    {
        return in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }

    /**
     * Apakah hasil akhir harus diganti halaman pesan "sesi Adminer kedaluwarsa"
     * (bukan body Adminer) karena aksi pengguna **tidak dijalankan**.
     *
     * Hanya untuk permintaan yang mengubah data, dan hanya bila:
     *  - Adminer menjawab halaman login (form tidak diproses sama sekali ⇒ input
     *    pengguna hilang), atau
     *  - Adminer menolak otorisasinya (401/403) setelah sesi dibangun ulang pada
     *    request ini — baik lewat percobaan ulang setelah login ulang maupun
     *    login otomatis karena jar sesi hilang/dibuang (mis. helper di-recreate).
     *    Kasus nyata: token CSRF form terikat ke sesi lama sehingga Adminer
     *    menolaknya walaupun sesinya sudah diperbarui. Token TIDAK dipalsukan
     *    (lihat {@see AdminerProxy::recoverLoginPage()}).
     *
     * Status lain **tidak pernah** diganti: 413 (batas ukuran) diteruskan apa
     * adanya, begitu juga 5xx/4xx lain dan respons sukses (200/302).
     *
     * @param array{status:int,headers:array<string,array<int,string>>,body_file:string,size:int} $result
     * @param bool $loginPage    hasil {@see self::isLoginPageResponse()}
     * @param bool $retried      apakah permintaan sudah diulang sekali
     * @param bool $autoLoggedIn apakah sesi baru dibangun otomatis pada request ini
     */
    public static function needsSessionExpiredNotice(
        string $method,
        array $result,
        bool $loginPage,
        bool $retried,
        bool $autoLoggedIn = false
    ): bool {
        if (!self::isMutating($method)) {
            return false;
        }
        if ($loginPage) {
            return true;
        }

        // Token form milik sesi lama ⇒ setelah sesi dibangun ulang (retry maupun
        // auto-login) Adminer menolak dengan 401/403. Input pengguna hilang.
        return ($retried || $autoLoggedIn) && in_array((int) $result['status'], [401, 403], true);
    }

    /**
     * Normalisasi path dari route `{path:.*}`.
     *
     * Guard SSRF: menolak `..`, path absolut, `//`, backslash, dan karakter
     * kontrol — proxy hanya boleh menuju helper (base URL dari config), tidak
     * pernah host lain.
     *
     * Bentuk **ter-encode** ditolak juga (temuan Fase 5a RENDAH): `%2e` (`.`),
     * `%2f` (`/`), dan `%5c` (`\`) tidak boleh lolos walau framework URL sudah
     * menolak sebagian besar variasi — guard ini tidak boleh bergantung pada
     * lapisan lain.
     */
    public static function normalizePath(string $path): string
    {
        if ($path === '') {
            return '';
        }
        if (preg_match('#%2e|%2f|%5c#i', $path) === 1) {
            throw new InvalidArgumentException('Path proxy Adminer tidak valid (bentuk ter-encode).');
        }
        if (str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, '//')) {
            throw new InvalidArgumentException('Path proxy Adminer tidak valid.');
        }
        if (str_starts_with($path, '/')) {
            throw new InvalidArgumentException('Path proxy Adminer tidak boleh absolut.');
        }
        if (preg_match('#[\x00-\x1f\x7f]#', $path) === 1) {
            throw new InvalidArgumentException('Path proxy Adminer memuat karakter kontrol.');
        }

        return $path;
    }

    /**
     * URL target di helper. Selalu `base_url` + path ternormalisasi (+ query) —
     * host tidak pernah berasal dari input pengguna.
     */
    public static function targetUrl(string $baseUrl, string $path, string $query): string
    {
        $url = rtrim($baseUrl, '/') . '/' . $path;
        if ($query !== '') {
            $url .= '?' . ltrim($query, '?');
        }

        return $url;
    }

    /**
     * Lengkapi query dengan konteks login (`server`/`username`/`db`) bila
     * permintaan belum membawanya — sehingga prefix polos (atau tautan UI tanpa
     * query) tetap menampilkan halaman DB, bukan form login.
     *
     * @param array<string,string> $jar
     */
    public static function effectiveQuery(string $query, array $jar): string
    {
        $query = ltrim($query, '?');
        if (self::hasQueryParam($query, 'server')) {
            return $query;
        }
        $landing = (string) ($jar[AdminerProxy::JAR_LANDING] ?? '');
        if ($landing === '') {
            return $query;
        }

        return $query === '' ? $landing : $landing . '&' . $query;
    }

    private static function hasQueryParam(string $query, string $name): bool
    {
        if ($query === '') {
            return false;
        }
        foreach (explode('&', $query) as $pair) {
            $key = explode('=', $pair, 2)[0];
            if (rawurldecode($key) === $name) {
                return true;
            }
        }

        return false;
    }
}
