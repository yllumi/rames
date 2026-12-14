<?php
declare(strict_types=1);

namespace app\library\Adminer;

/**
 * Aturan header proxy Adminer: sanitasi respons helper, rewrite `Location`,
 * pencarian header case-insensitive, guard batas ukuran, header `Cookie` dari
 * jar, serta header permintaan (`X-Forwarded-*` tidak pernah dari klien).
 *
 * Semua method statik murni — konteks proxy (`base_url`, `prefix`, proto, for)
 * dioper sebagai parameter, bukan state. Kontrak publiknya tetap diekspos lewat
 * {@see AdminerProxy}.
 */
final class AdminerHeaders
{
    /**
     * Header `X-Forwarded-*` yang **tidak pernah** diteruskan dari klien.
     * Nilainya selalu dibentuk dari konteks dashboard (spec `forwarded_proto` /
     * `forwarded_for`) atau konfigurasi (`X-Forwarded-Prefix`).
     */
    private const CLIENT_FORWARDED_HEADERS = [
        'x-forwarded-proto',
        'x-forwarded-for',
        'x-forwarded-host',
        'x-forwarded-port',
        'x-forwarded-prefix',
        'forwarded',
        'x-real-ip',
    ];

    /**
     * Header hop-by-hop (RFC 9110 §7.6.1) + `Set-Cookie`/`Content-Length`/
     * `Content-Encoding` yang tidak boleh diteruskan.
     */
    private const RESPONSE_DROP = [
        'connection',
        'keep-alive',
        'proxy-authenticate',
        'proxy-authorization',
        'te',
        'trailer',
        'transfer-encoding',
        'upgrade',
        'set-cookie',
        'content-length',
        'content-encoding',
    ];

    /** Header request browser yang boleh diteruskan ke helper. */
    private const FORWARD_REQUEST_HEADERS = ['content-type', 'accept', 'accept-language'];

    /**
     * Bersihkan header respons helper: buang hop-by-hop, `Set-Cookie`,
     * `Content-Length`, `Content-Encoding`, dan rewrite `Location` ke prefix.
     *
     * @param array<string,array<int,string>> $headers
     * @return array<string,array<int,string>>
     */
    public static function sanitizeResponseHeaders(array $headers, string $prefix): array
    {
        $out = [];
        foreach ($headers as $name => $headerValues) {
            $lower = strtolower((string) $name);
            if ($lower === '' || in_array($lower, self::RESPONSE_DROP, true)) {
                continue;
            }

            $values = [];
            foreach ((array) $headerValues as $value) {
                $value = (string) $value;
                if ($value !== '') {
                    $values[] = $value;
                }
            }
            if ($values === []) {
                continue;
            }

            if ($lower === 'location') {
                $values = [self::rewriteLocation($values[0], $prefix)];
            }

            $out[self::canonicalHeaderName($lower)] = $values;
        }

        return $out;
    }

    /**
     * Rewrite `Location` agar selalu berada di bawah prefix proxy.
     *
     * - absolut (`http(s)://…`) → diambil path+query-nya saja (cegah kebocoran
     *   host helper/redirect keluar),
     * - absolut-path yang sudah ber-prefix → dibiarkan,
     * - absolut-path lain → ditempeli prefix,
     * - relatif → dibiarkan (browser menyelesaikannya terhadap URL ber-prefix).
     */
    public static function rewriteLocation(string $location, string $prefix): string
    {
        $location = trim($location);
        if ($location === '') {
            return '';
        }
        $prefix = '/' . trim($prefix, '/');

        if (preg_match('#^https?://#i', $location) === 1) {
            $parts = parse_url($location);
            if (is_array($parts)) {
                $path = (string) ($parts['path'] ?? '/');
                $location = $path === '' ? '/' : $path;
                if (($parts['query'] ?? '') !== '') {
                    $location .= '?' . $parts['query'];
                }
            }
        }

        if (str_starts_with($location, '//')) {
            $location = '/' . ltrim($location, '/');
        }

        if (str_starts_with($location, '/')) {
            if (
                $location === $prefix
                || str_starts_with($location, $prefix . '/')
                || str_starts_with($location, $prefix . '?')
            ) {
                return $location;
            }

            return $prefix . $location;
        }

        return $location;
    }

    /**
     * `content-type` → `Content-Type` (Workerman memeriksa nama ini
     * case-sensitif saat mengirim berkas).
     */
    public static function canonicalHeaderName(string $name): string
    {
        return implode('-', array_map(static fn (string $part): string => ucfirst($part), explode('-', strtolower($name))));
    }

    /**
     * Nilai pertama sebuah header — pencarian **case-insensitive**.
     *
     * Kunci `getHeaders()` PSR-7 memakai casing asli dari server (`Location`,
     * `Set-Cookie`), jadi tidak boleh diindeks dengan literal lowercase.
     *
     * @param array<string,array<int,string>> $headers
     */
    public static function headerFirst(array $headers, string $name): string
    {
        $needle = strtolower($name);
        foreach ($headers as $key => $values) {
            if (strtolower((string) $key) !== $needle) {
                continue;
            }
            foreach ((array) $values as $value) {
                $value = (string) $value;
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }

    /**
     * Semua nilai sebuah header (case-insensitive).
     *
     * @param array<string,array<int,string>> $headers
     * @return array<int,string>
     */
    public static function headerAll(array $headers, string $name): array
    {
        $needle = strtolower($name);
        $out = [];
        foreach ($headers as $key => $values) {
            if (strtolower((string) $key) !== $needle) {
                continue;
            }
            foreach ((array) $values as $value) {
                $value = (string) $value;
                if ($value !== '') {
                    $out[] = $value;
                }
            }
        }

        return $out;
    }

    /**
     * Guard batas ukuran; pesannya tunggal & jelas (lihat {@see AdminerProxy::LIMIT_MESSAGE}).
     *
     * @throws AdminerProxyLimitExceeded
     */
    public static function assertWithinLimit(int $bytes, int $maxBytes): void
    {
        if ($maxBytes > 0 && $bytes > $maxBytes) {
            throw new AdminerProxyLimitExceeded(AdminerProxy::LIMIT_MESSAGE);
        }
    }

    /**
     * Header `Cookie` dari jar — kunci reserved (`__…`) tidak ikut dikirim.
     *
     * @param array<string,string> $jar
     */
    public static function cookieHeader(array $jar): string
    {
        $pairs = [];
        foreach ($jar as $name => $value) {
            $name = (string) $name;
            if ($name === '' || str_starts_with($name, AdminerProxy::JAR_RESERVED_PREFIX)) {
                continue;
            }
            $pairs[] = $name . '=' . (string) $value;
        }

        return implode('; ', $pairs);
    }

    /**
     * Ambil `name=value` pertama dari satu header `Set-Cookie`.
     *
     * @return array{0:string,1:string}|null
     */
    public static function parseSetCookie(string $raw): ?array
    {
        $pair = explode(';', $raw, 2)[0];
        $eq = strpos($pair, '=');
        if ($eq === false) {
            return null;
        }
        $name = trim(substr($pair, 0, $eq));
        if ($name === '') {
            return null;
        }

        return [$name, trim(substr($pair, $eq + 1))];
    }

    /**
     * Apakah header berasal dari klien (dan karena itu tidak boleh diteruskan).
     * Statik murni — dipakai test & dokumentasi kontrak.
     */
    public static function isClientForwardedHeader(string $name): bool
    {
        return in_array(strtolower(trim($name)), self::CLIENT_FORWARDED_HEADERS, true);
    }

    /**
     * Skema eksternal dashboard (`http`/`https`) yang dikirim ke helper.
     *
     * Nilainya berasal dari konteks permintaan dashboard (spec `forwarded_proto`
     * — diisi pemanggil dari skema request, mis. `X-Forwarded-Proto` yang di-set
     * Nginx), **bukan** dari header yang dibawa klien ke endpoint proxy. Nilai
     * tak dikenal jatuh ke `http`.
     */
    public static function forwardedProto(string $raw): string
    {
        $proto = strtolower(trim($raw));

        return $proto === 'https' ? 'https' : 'http';
    }

    /**
     * Alamat klien dashboard untuk `X-Forwarded-For` (spec `forwarded_for` —
     * diisi pemanggil dari `REMOTE_ADDR`). Hanya IP valid yang diteruskan;
     * rantai/hostname/port ditolak agar tidak bisa diselundupkan klien.
     */
    public static function forwardedFor(string $raw): string
    {
        $for = trim($raw);

        return filter_var($for, FILTER_VALIDATE_IP) !== false ? $for : '';
    }

    /**
     * Header request ke helper: hanya subset aman + konteks proxy.
     *
     * `Cookie` milik browser TIDAK pernah diteruskan (hanya jar); `Referer`/
     * `Origin` ditulis ulang ke host helper agar host dashboard tidak bocor.
     *
     * `X-Forwarded-*` milik klien **tidak pernah** diteruskan apa adanya
     * (temuan Fase 5a INFO):`X-Forwarded-Proto`/`X-Forwarded-For` dibentuk dari
     * konteks dashboard (spec `forwarded_proto`/`forwarded_for`, yaitu skema
     * permintaan dashboard & `REMOTE_ADDR` yang divalidasi), dan
     * `X-Forwarded-Prefix` selalu dari konfigurasi prefix — bukan referensi
     * klien. `X-Forwarded-Host` tidak pernah dikirim.
     *
     * @param array<string,string> $incoming
     * @return array<string,string>
     */
    public static function forwardHeaders(
        array $incoming,
        string $path,
        string $query,
        string $baseUrl,
        string $prefix,
        string $proto,
        string $for
    ): array {
        $incoming = array_change_key_case($incoming, CASE_LOWER);

        // Buang eksplisit setiap `X-Forwarded-*`/`Forwarded`/`X-Real-IP` dari
        // klien — jangan hanya bergantung pada whitelist di bawah, supaya
        // kebocoran tidak kembali bila suatu saat whitelist diperluas.
        foreach (array_keys($incoming) as $name) {
            if (self::isClientForwardedHeader((string) $name)) {
                unset($incoming[$name]);
            }
        }

        $out = [];
        foreach (self::FORWARD_REQUEST_HEADERS as $name) {
            $value = (string) ($incoming[$name] ?? '');
            if ($value !== '') {
                $out[$name] = $value;
            }
        }

        $out['X-Forwarded-Prefix'] = $prefix;
        $out['X-Forwarded-Proto'] = $proto;
        // Adminer memverifikasi `Sec-Fetch-Site` untuk token form
        // (`verify_token()`). Browser→dashboard tidak diteruskan apa adanya;
        // proxy ini sendiri adalah klien same-origin tepercaya bagi helper,
        // jadi nilainya ditetapkan eksplisit (bukan dari klien).
        $out['Sec-Fetch-Site'] = 'same-origin';

        if ($for !== '') {
            $out['X-Forwarded-For'] = $for;
        }

        if ((string) ($incoming['referer'] ?? '') !== '') {
            $out['Referer'] = AdminerRequestRules::targetUrl($baseUrl, $path, $query);
        }
        if ((string) ($incoming['origin'] ?? '') !== '') {
            $out['Origin'] = $baseUrl;
        }

        return $out;
    }
}
