<?php
declare(strict_types=1);

namespace app\library\Adminer;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;

/**
 * Reverse proxy HTTP dari dashboard ke helper Adminer (fitur D1).
 *
 * Alur: browser → Webman (Auth + AppAccess + proxy ini) → helper Adminer
 * (`http://<container>:8080`, tanpa port publik) → container DB (TCP).
 *
 * Keputusan desain (terverifikasi pada spike Fase 0):
 *  1. **Kredensial tidak pernah ke browser.** Jar cookie hidup di sesi Webman;
 *     `Set-Cookie` dari Adminer selalu dibuang dan `Cookie` ke helper hanya dari
 *     jar. `adminer_key` wajib ikut disimpan (dekripsi password sesi Adminer).
 *  2. **Auto-login = POST sisi server** (bukan injeksi JS — CSP Adminer
 *     ber-`nonce`): `GET /` (token) → `POST /` (auth[…]) → 302; `Location`
 *     disimpan sebagai landing (`__landing`) untuk melengkapi URL tanpa konteks
 *     server. HTML Adminer **tidak pernah** disunting.
 *  3. `X-Forwarded-Prefix` memberi tahu Adminer prefix proxy (URL relatif).
 *  4. Klien Guzzle: `HandlerStack::create(new CurlHandler())`, `expect => false`,
 *     `timeout` ≤ 30 s, tanpa redirect, `stream`, `sink` ke
 *     {@see LimitedTempSink} (byte tidak pernah ditahan di memori PHP).
 *
 * Instance = satu permintaan (spec di-inject); tanpa state lintas-request.
 * Logika dipecah ke {@see AdminerRequestRules}, {@see AdminerHeaders},
 * {@see AdminerSession}, dan {@see AdminerTempStore}; kontrak publik tetap di sini.
 */
class AdminerProxy
{
    /** Pesan tunggal untuk semua pelanggaran batas ukuran (respons maupun request). */
    public const LIMIT_MESSAGE = 'Berkas terlalu besar untuk proxy Adminer — gunakan fitur Volume/backup atau Terminal untuk dump/import besar.';

    /**
     * Kunci jar non-cookie: `Location` hasil login (query relatif) untuk
     * melengkapi URL yang belum membawa konteks server Adminer.
     */
    public const JAR_LANDING = '__landing';

    /** Semua kunci jar berawalan ini tidak pernah dikirim sebagai cookie. */
    public const JAR_RESERVED_PREFIX = '__';

    /** Penanda form login Adminer (hanya halaman login yang memuat ini). */
    public const LOGIN_FORM_MARKER = 'auth[password]';

    /** Rencana sesi: sesi jar sudah ada. */
    public const MODE_READY = 'ready';

    /** Rencana sesi: kredensial ada → login otomatis sisi server. */
    public const MODE_AUTO = 'auto';

    /** Rencana sesi: kredensial tidak terdeteksi → user mengetik di form login. */
    public const MODE_MANUAL = 'manual';

    private Client $client;

    /** @var array<string,mixed> */
    private array $spec;

    /**
     * @param array<string,mixed> $spec `base_url`, `prefix`, `timeout`,
     *        `max_bytes`, `temp_dir`, `credentials` (driver/server/username/
     *        password/db)
     */
    public function __construct(array $spec = [], ?Client $client = null)
    {
        $this->spec = self::normalizeSpec($spec);

        $this->client = $client ?? new Client([
            'handler' => HandlerStack::create(new CurlHandler()),
            'timeout' => (int) $this->spec['timeout'],
            'connect_timeout' => min(10, (int) $this->spec['timeout']),
            'http_errors' => false,
            'allow_redirects' => false,
            'expect' => false,
            'stream' => true,
            'decode_content' => false,
            // Selalu minta byte identitas: byte yang diterima == byte yang
            // diteruskan, sehingga `content-encoding` boleh dibuang.
            'headers' => ['Accept-Encoding' => 'identity'],
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    public function spec(): array
    {
        return $this->spec;
    }

    /**
     * Base URL helper Adminer.
     */
    public function baseUrl(): string
    {
        return rtrim((string) $this->spec['base_url'], '/');
    }

    /**
     * Prefix URL publik halaman Adminer (mis. `/database/myapp-db-1/adminer`).
     */
    public function prefix(): string
    {
        return (string) $this->spec['prefix'];
    }

    // ==================================================================
    // Proxy satu permintaan
    // ==================================================================

    /**
     * Teruskan satu permintaan browser ke helper Adminer.
     *
     * Mode sesi: **auto** (kredensial DB terdeteksi → login otomatis sisi server)
     * atau **manual** (kredensial tak terdeteksi → auto-login dilewati; helper
     * hanya diberi `?server=<host:port>` sehingga form login Adminer ter-prefill
     * dan user mengetik sendiri).
     *
     * @param string               $method  metode HTTP
     * @param string               $path    path SETELAH prefix ('' = root helper)
     * @param string               $query   query string mentah tanpa '?'
     * @param string|null          $body    body mentah (multipart JANGAN diparse)
     * @param array<string,string> $headers header terpilih; `X-Forwarded-*` milik
     *                                      klien **diabaikan** (dibentuk dari spec)
     * @param array<string,string> $jar     jar cookie server-side (by reference —
     *                                      dirotasi Set-Cookie & diisi `__landing`)
     * @return array{status:int,headers:array<string,array<int,string>>,body_file:string,size:int,session_expired:bool}
     *         `session_expired = true` ⇒ pemanggil wajib merender halaman pesan.
     * @throws AdminerProxyError
     * @throws AdminerProxyLimitExceeded
     */
    public function forward(string $method, string $path, string $query, ?string $body, array $headers, array &$jar): array
    {
        $jar = AdminerTempStore::sanitizeJar($jar);
        $method = strtoupper($method);
        if ($method === '') {
            $method = 'GET';
        }

        $this->pruneTempDir();

        if ($body !== null && $body !== '') {
            AdminerHeaders::assertWithinLimit(strlen($body), (int) $this->spec['max_bytes']);
        }

        $cleanPath = AdminerRequestRules::normalizePath($path);

        // 1) Sesi: login otomatis bila kredensial tersedia, selain itu mode manual.
        $hadSession = self::sessionPlan($this->spec['credentials'], $jar) === self::MODE_READY;
        $autoLoggedIn = false;
        if (!$hadSession) {
            $autoLoggedIn = $this->session()->establishSession($jar);
        }

        // 2) Kirim permintaan yang diminta.
        $result = $this->sendAndSanitize($method, $cleanPath, $query, $body, $headers, $jar);
        $loginPage = self::isLoginPageResponse($result);

        // 3) Halaman login = sesi helper tidak dikenal (basi) ATAU kredensial
        //    otomatis ditolak. Pulihkan SEKALI (lihat recoverLoginPage()).
        $retried = false;
        if ($loginPage && self::canRecoverLoginPage($hadSession, $autoLoggedIn)) {
            $retried = true;
            $retry = $this->recoverLoginPage($method, $cleanPath, $query, $body, $headers, $jar, $hadSession && !$autoLoggedIn);
            if ($retry !== null) {
                AdminerTempStore::discard((string) $result['body_file']);
                $result = $retry;
                $loginPage = self::isLoginPageResponse($result);
            }
        }

        // 4) Hasil akhir.
        $result['session_expired'] = false;
        if (self::needsSessionExpiredNotice($method, $result, $loginPage, $retried, $autoLoggedIn)) {
            // Permintaan yang mengubah data + halaman login/gagal otorisasi ⇒
            // input pengguna hilang. Percobaan pertama TIDAK berefek samping
            // (halaman login berarti Adminer tidak memproses form), percobaan
            // kedua pun tidak berhasil ⇒ pemanggil menampilkan halaman pesan Rames.
            AdminerTempStore::discard((string) $result['body_file']);
            $result['status'] = 409;
            $result['headers'] = ['Content-Type' => ['text/html; charset=utf-8']];
            $result['body_file'] = '';
            $result['size'] = 0;
            $result['session_expired'] = true;

            return $result;
        }

        if ($loginPage) {
            // Halaman login adalah respons normal untuk navigasi GET. Adminer
            // memberi 403 saat URL membawa `?username=` (`auth_error()`) →
            // status dinormalkan ke 200 agar browser memperlakukannya sebagai
            // halaman biasa (HTML Adminer tidak disunting).
            $result['status'] = 200;
        }

        if ((string) $result['body_file'] !== '') {
            // Workerman membaca berkas SETELAH handler kembali → jadwalkan
            // pembersihan (juga menutup jalur stream besar).
            $this->scheduleCleanup((string) $result['body_file']);
        }

        return $result;
    }

    /**
     * Kirim satu permintaan + bersihkan header responsnya.
     *
     * @param array<string,string> $headers
     * @param array<string,string> $jar
     * @return array{status:int,headers:array<string,array<int,string>>,body_file:string,size:int}
     */
    private function sendAndSanitize(string $method, string $path, string $query, ?string $body, array $headers, array &$jar): array
    {
        $effectiveQuery = self::effectiveQuery($query, $jar);
        $result = $this->send(
            $method,
            self::targetUrl($this->baseUrl(), $path, $effectiveQuery),
            $body,
            AdminerHeaders::forwardHeaders(
                $headers,
                $path,
                $effectiveQuery,
                $this->baseUrl(),
                $this->prefix(),
                $this->forwardedProto(),
                $this->forwardedFor()
            ),
            $jar
        );
        $result['headers'] = self::sanitizeResponseHeaders($result['headers'], $this->prefix());

        return $result;
    }

    /**
     * Pulihkan sesi Adminer setelah helper menjawab halaman login.
     *
     * Dipanggil **paling banyak sekali** per permintaan (tanpa loop) dan **hanya**
     * bila responsnya benar-benar halaman login (bukan 413/500/dll). Mengulang
     * aman — termasuk POST — karena halaman login berarti Adminer **tidak
     * memproses** permintaan itu (tanpa efek samping).
     *
     * Token CSRF Adminer **tidak** disegarkan/dipalsukan: token terikat sesi
     * (`get_token()`/`verify_token()`), jadi POST dari sesi lama tetap ditolak
     * setelah login ulang. Pemanggil menampilkan halaman pesan Rames
     * (`session_expired`) agar user mengulang aksi.
     *
     * @param bool $reLogin true bila sesi lama pernah ada & kredensial tersedia
     * @param array<string,string> $headers
     * @param array<string,string> $jar
     * @return array{status:int,headers:array<string,array<int,string>>,body_file:string,size:int}|null
     */
    private function recoverLoginPage(string $method, string $path, string $query, ?string $body, array $headers, array &$jar, bool $reLogin): ?array
    {
        $session = $this->session();
        AdminerSession::forgetSession($jar);
        try {
            if ($reLogin && $session->hasCredentials()) {
                $session->autoLogin($jar);
            } else {
                // Kredensial otomatis tidak ada/ditolak → mode manual: halaman
                // login berikutnya tampil dengan Server ter-prefill.
                $session->setManualLanding($jar);
            }
        } catch (AdminerProxyLimitExceeded $e) {
            throw $e;
        } catch (AdminerProxyError $e) {
            // Helper/Engine bermasalah saat login ulang → biarkan respons asli
            // (halaman Adminer) dikembalikan, bukan 502.
            $session->setManualLanding($jar);

            return null;
        }

        try {
            return $this->sendAndSanitize($method, $path, $query, $body, $headers, $jar);
        } catch (AdminerProxyLimitExceeded $e) {
            // Batas ukuran harus tetap diteruskan apa adanya (bukan dipulihkan).
            throw $e;
        } catch (AdminerProxyError $e) {
            return null;
        }
    }

    // ==================================================================
    // Eksekusi HTTP (internal)
    // ==================================================================

    /**
     * Kirim satu permintaan ke helper; isi jar dari `Set-Cookie`; simpan body ke
     * berkas sementara (byte tidak ditahan di memori PHP).
     *
     * @param array<string,string> $headers
     * @param array<string,string> $jar
     * @return array{status:int,headers:array<string,array<int,string>>,body_file:string,size:int}
     * @throws AdminerProxyError|AdminerProxyLimitExceeded
     */
    private function send(string $method, string $url, ?string $body, array $headers, array &$jar): array
    {
        $cookie = self::cookieHeader($jar);
        if ($cookie !== '') {
            $headers['Cookie'] = $cookie;
        }

        $store = $this->tempStore();
        $created = AdminerTempDir::create($store->tempDir());
        if ($created === null) {
            throw new AdminerProxyError('Tidak bisa membuat berkas sementara proxy Adminer di "' . $store->tempDir() . '".');
        }
        [$path, $handle] = $created;
        $sink = new LimitedTempSink($handle, (int) $this->spec['max_bytes']);
        $maxBytes = (int) $this->spec['max_bytes'];
        $options = [
            'headers' => $headers,
            'stream' => true,
            'sink' => $sink,
            'http_errors' => false,
            'allow_redirects' => false,
            'decode_content' => false,
            'timeout' => (int) $this->spec['timeout'],
            'expect' => false,
            // Tolak lebih awal bila `Content-Length` sudah melewati batas.
            'on_headers' => static function ($response) use ($maxBytes): void {
                $length = (int) $response->getHeaderLine('Content-Length');
                if ($length > 0 && $length > $maxBytes) {
                    throw new AdminerProxyLimitExceeded(AdminerProxy::LIMIT_MESSAGE);
                }
            },
        ];
        if ($body !== null) {
            $options['body'] = $body;
        }

        try {
            $response = $this->client->request($method, $url, $options);
        } catch (\Throwable $e) {
            $sink->close();
            @unlink($path);
            if (self::isLimitExceeded($e)) {
                throw new AdminerProxyLimitExceeded(self::LIMIT_MESSAGE, 0, $e);
            }
            throw new AdminerProxyError('Proxy Adminer gagal menghubungi helper: ' . $e->getMessage(), 0, $e);
        }

        $sink->close();

        $size = @filesize($path);
        $size = $size === false ? 0 : (int) $size;
        if ($maxBytes > 0 && $size > $maxBytes) {
            @unlink($path);
            throw new AdminerProxyLimitExceeded(self::LIMIT_MESSAGE);
        }

        // Rotasi cookie Adminer (`adminer_sid`) + `adminer_key` — wajib disimpan
        // karena Adminer memakainya untuk mendekripsi password di sesinya.
        foreach (self::headerAll($response->getHeaders(), 'set-cookie') as $rawCookie) {
            $parsed = self::parseSetCookie($rawCookie);
            if ($parsed === null) {
                continue;
            }
            [$name, $value] = $parsed;
            if ($value === '') {
                unset($jar[$name]);
                continue;
            }
            $jar[$name] = $value;
        }

        return [
            'status' => (int) $response->getStatusCode(),
            'headers' => $response->getHeaders(),
            'body_file' => $path,
            'size' => $size,
        ];
    }

    /**
     * Apakah kegagalan berasal dari guard batas ukuran (langsung atau dibungkus Guzzle).
     */
    private static function isLimitExceeded(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof AdminerProxyLimitExceeded) {
                return true;
            }
        }

        return str_contains($e->getMessage(), self::LIMIT_MESSAGE);
    }

    // ==================================================================
    // Kontrak publik — delegasi tipis (logika di kelas kohesif)
    // ==================================================================

    // --- Aturan permintaan: {@see AdminerRequestRules} -------------------

    /** @see AdminerRequestRules::extractToken() */
    public static function extractToken(string $html): ?string
    {
        return AdminerRequestRules::extractToken($html);
    }

    /** @see AdminerRequestRules::queryOfLocation() */
    public static function queryOfLocation(string $location): string
    {
        return AdminerRequestRules::queryOfLocation($location);
    }

    /** @see AdminerRequestRules::looksLikeLoginForm() */
    public static function looksLikeLoginForm(string $body): bool
    {
        return AdminerRequestRules::looksLikeLoginForm($body);
    }

    /** @see AdminerRequestRules::isLoginPageResponse() */
    public static function isLoginPageResponse(array $result): bool
    {
        return AdminerRequestRules::isLoginPageResponse($result);
    }

    /** @see AdminerRequestRules::canRecoverLoginPage() */
    public static function canRecoverLoginPage(bool $hadSession, bool $autoLoggedIn): bool
    {
        return AdminerRequestRules::canRecoverLoginPage($hadSession, $autoLoggedIn);
    }

    /** @see AdminerRequestRules::isMutating() */
    public static function isMutating(string $method): bool
    {
        return AdminerRequestRules::isMutating($method);
    }

    /** @see AdminerRequestRules::needsSessionExpiredNotice() */
    public static function needsSessionExpiredNotice(
        string $method,
        array $result,
        bool $loginPage,
        bool $retried,
        bool $autoLoggedIn = false
    ): bool {
        return AdminerRequestRules::needsSessionExpiredNotice($method, $result, $loginPage, $retried, $autoLoggedIn);
    }

    /** @see AdminerSession::sessionPlan() */
    public static function sessionPlan(array $credentials, array $jar): string
    {
        return AdminerSession::sessionPlan($credentials, $jar);
    }

    /** @see AdminerSession::manualLanding() */
    public static function manualLanding(array $credentials): string
    {
        return AdminerSession::manualLanding($credentials);
    }

    /** @see AdminerRequestRules::normalizePath() */
    public static function normalizePath(string $path): string
    {
        return AdminerRequestRules::normalizePath($path);
    }

    /** @see AdminerRequestRules::targetUrl() */
    public static function targetUrl(string $baseUrl, string $path, string $query): string
    {
        return AdminerRequestRules::targetUrl($baseUrl, $path, $query);
    }

    /** @see AdminerRequestRules::effectiveQuery() */
    public static function effectiveQuery(string $query, array $jar): string
    {
        return AdminerRequestRules::effectiveQuery($query, $jar);
    }

    // --- Header: {@see AdminerHeaders} ----------------------------------

    /** @see AdminerHeaders::sanitizeResponseHeaders() */
    public static function sanitizeResponseHeaders(array $headers, string $prefix): array
    {
        return AdminerHeaders::sanitizeResponseHeaders($headers, $prefix);
    }

    /** @see AdminerHeaders::rewriteLocation() */
    public static function rewriteLocation(string $location, string $prefix): string
    {
        return AdminerHeaders::rewriteLocation($location, $prefix);
    }

    /** @see AdminerHeaders::canonicalHeaderName() */
    public static function canonicalHeaderName(string $name): string
    {
        return AdminerHeaders::canonicalHeaderName($name);
    }

    /** @see AdminerHeaders::headerFirst() */
    public static function headerFirst(array $headers, string $name): string
    {
        return AdminerHeaders::headerFirst($headers, $name);
    }

    /** @see AdminerHeaders::headerAll() */
    public static function headerAll(array $headers, string $name): array
    {
        return AdminerHeaders::headerAll($headers, $name);
    }

    /** @see AdminerHeaders::assertWithinLimit() */
    public static function assertWithinLimit(int $bytes, int $maxBytes): void
    {
        AdminerHeaders::assertWithinLimit($bytes, $maxBytes);
    }

    /** @see AdminerHeaders::cookieHeader() */
    public static function cookieHeader(array $jar): string
    {
        return AdminerHeaders::cookieHeader($jar);
    }

    /** @see AdminerHeaders::parseSetCookie() */
    public static function parseSetCookie(string $raw): ?array
    {
        return AdminerHeaders::parseSetCookie($raw);
    }

    /** @see AdminerHeaders::isClientForwardedHeader() */
    public static function isClientForwardedHeader(string $name): bool
    {
        return AdminerHeaders::isClientForwardedHeader($name);
    }

    // --- Konteks instance: {@see AdminerHeaders} / {@see AdminerTempStore} ---

    /** @see AdminerHeaders::forwardedProto() */
    public function forwardedProto(): string
    {
        return AdminerHeaders::forwardedProto((string) $this->spec['forwarded_proto']);
    }

    /** @see AdminerHeaders::forwardedFor() */
    public function forwardedFor(): string
    {
        return AdminerHeaders::forwardedFor((string) $this->spec['forwarded_for']);
    }

    /** @see AdminerTempStore::scheduleCleanup() */
    public function scheduleCleanup(string $path, int $delaySeconds = 600): void
    {
        $this->tempStore()->scheduleCleanup($path, $delaySeconds);
    }

    /** @see AdminerTempStore::pruneTempDir() */
    public function pruneTempDir(): void
    {
        $this->tempStore()->pruneTempDir();
    }

    // ==================================================================
    // Helper internal
    // ==================================================================

    private function tempStore(): AdminerTempStore
    {
        return new AdminerTempStore((string) $this->spec['temp_dir']);
    }

    private function session(): AdminerSession
    {
        return new AdminerSession(
            (array) $this->spec['credentials'],
            $this->baseUrl(),
            function (string $method, string $url, ?string $body, array $headers, array &$jar): array {
                return $this->send($method, $url, $body, $headers, $jar);
            }
        );
    }

    /**
     * Default spec dari config (tanpa I/O).
     *
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    public static function normalizeSpec(array $overrides): array
    {
        return AdminerSpec::normalize($overrides);
    }
}
