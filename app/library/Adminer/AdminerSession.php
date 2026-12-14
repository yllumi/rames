<?php
declare(strict_types=1);

namespace app\library\Adminer;

/**
 * Sesi Adminer sisi server: pemilihan rencana sesi, landing mode manual, dan
 * login otomatis (`GET /` ambil token → `POST /` auth[…]) tanpa kredensial
 * menyentuh browser.
 *
 * Jar tetap dimiliki pemanggil (parameter by-reference). Pengiriman HTTP
 * di-inject lewat konstruktor (callable) sehingga tidak ada state
 * lintas-request dan kelas ini mudah diuji.
 */
final class AdminerSession
{
    /** Batas byte yang dibaca dari halaman login saat mengekstrak token. */
    private const LOGIN_SCAN_BYTES = 524288;

    /** @var array<string,mixed> */
    private array $credentials;

    private string $baseUrl;

    /**
     * Pengirim HTTP: `(method, url, body, headers, &jar) => {status,headers,body_file,size}`.
     *
     * @var callable(string,string,?string,array<string,string>,array<string,string>&):array{status:int,headers:array<string,array<int,string>>,body_file:string,size:int}
     */
    private $sender;

    /**
     * @param array<string,mixed>                            $credentials driver/server/username/password/db
     * @param callable(string,string,?string,array<string,string>,array<string,string>&):array $sender
     */
    public function __construct(array $credentials, string $baseUrl, callable $sender)
    {
        $this->credentials = $credentials;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->sender = $sender;
    }

    /**
     * Rencana sesi untuk satu permintaan: `ready` (sesi jar sudah ada), `auto`
     * (kredensial tersedia → login otomatis), atau `manual` (kredensial tidak
     * terdeteksi → user mengetik sendiri di halaman login Adminer).
     *
     * Statik murni supaya pemilihan jalur kredensial-kosong bisa diuji tanpa HTTP
     * maupun Docker.
     *
     * @param array<string,mixed>  $credentials
     * @param array<string,string> $jar
     * @return string AdminerProxy::MODE_*
     */
    public static function sessionPlan(array $credentials, array $jar): string
    {
        if ((string) ($jar['adminer_sid'] ?? '') !== '' && (string) ($jar['adminer_key'] ?? '') !== '') {
            return AdminerProxy::MODE_READY;
        }

        return self::credentialsUsable($credentials) ? AdminerProxy::MODE_AUTO : AdminerProxy::MODE_MANUAL;
    }

    /**
     * Landing mode manual: `server=<host:port>` saja (tanpa username/db) sehingga
     * form login Adminer ter-prefill pada kolom Server dan user mengetik sisanya.
     *
     * @param array<string,mixed> $credentials
     * @return string query relatif ('' bila host tidak diketahui)
     */
    public static function manualLanding(array $credentials): string
    {
        $server = (string) ($credentials['server'] ?? '');
        if ($server === '') {
            return '';
        }

        return 'server=' . rawurlencode($server);
    }

    /**
     * Kredensial cukup untuk login otomatis: host + username harus ada.
     *
     * @param array<string,mixed> $credentials
     */
    public static function credentialsUsable(array $credentials): bool
    {
        return (string) ($credentials['server'] ?? '') !== '' && (string) ($credentials['username'] ?? '') !== '';
    }

    /**
     * Buang sesi Adminer dari jar (cookie sesi + landing) agar login/landing
     * dibangun ulang — dipakai saat sesi helper terbukti basi.
     *
     * @param array<string,string> $jar
     */
    public static function forgetSession(array &$jar): void
    {
        unset($jar['adminer_sid'], $jar['adminer_key'], $jar[AdminerProxy::JAR_LANDING]);
    }

    /**
     * Bangun sesi untuk permintaan ini.
     *
     * @param array<string,string> $jar
     * @return bool true bila login otomatis dijalankan (kredensial tersedia)
     */
    public function establishSession(array &$jar): bool
    {
        if ($this->hasCredentials()) {
            $this->autoLogin($jar);

            return true;
        }

        $this->setManualLanding($jar);

        return false;
    }

    /**
     * Mode manual: tanpa kredensial otomatis, user mengetik sendiri.
     *
     * Landing hanya berisi `server=<host:port>` supaya Adminer mengisi kolom
     * Server pada form login (Adminer memakai `$_GET['server']` sebagai nilai
     * field — terverifikasi dari respons nyata) dan URL turunannya tetap membawa
     * konteks server. **HTML Adminer tidak disunting.**
     *
     * `ADMINER_DEFAULT_SERVER` pada helper tidak diandalkan: satu helper dipakai
     * bersama banyak container DB, jadi nilai env itu (bawaan `db`) akan
     * menyesatkan.
     *
     * @param array<string,string> $jar
     */
    public function setManualLanding(array &$jar): void
    {
        $landing = self::manualLanding($this->credentials);
        if ($landing === '') {
            unset($jar[AdminerProxy::JAR_LANDING]);

            return;
        }
        $jar[AdminerProxy::JAR_LANDING] = $landing;
    }

    /**
     * Login otomatis: `GET /` (ambil token) → `POST /` (auth[…]) → simpan jar +
     * `Location` (landing). Kredensial **tidak pernah** menyentuh browser/argv.
     */
    public function autoLogin(array &$jar): void
    {
        $creds = $this->credentials();
        if ($creds['server'] === '' || $creds['username'] === '') {
            throw new AdminerProxyError(
                'Kredensial DB tidak tersedia untuk login otomatis ke Adminer '
                . '(host/username kosong — deteksi kredensial container gagal).'
            );
        }

        $get = ($this->sender)('GET', $this->baseUrl . '/', null, [
            'Accept' => 'text/html',
            'Sec-Fetch-Site' => 'same-origin',
        ], $jar);
        try {
            $html = AdminerTempStore::readBody($get['body_file'], self::LOGIN_SCAN_BYTES);
        } finally {
            AdminerTempStore::discard($get['body_file']);
        }

        if ($get['status'] >= 400) {
            throw new AdminerProxyError('Helper Adminer menolak permintaan halaman login (HTTP ' . $get['status'] . ').');
        }

        $token = AdminerRequestRules::extractToken($html);
        if ($token === null) {
            throw new AdminerProxyError('Tidak bisa membaca token login Adminer dari helper (helper belum siap?).');
        }

        $fields = http_build_query([
            'auth' => [
                'driver' => $creds['driver'],
                'server' => $creds['server'],
                'username' => $creds['username'],
                'password' => $creds['password'],
                'db' => $creds['db'],
            ],
            'token' => $token,
        ], '', '&', PHP_QUERY_RFC3986);

        $post = ($this->sender)(
            'POST',
            $this->baseUrl . '/',
            $fields,
            ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'text/html', 'Sec-Fetch-Site' => 'same-origin'],
            $jar
        );
        $location = AdminerHeaders::headerFirst($post['headers'], 'location');
        AdminerTempStore::discard($post['body_file']);

        if ($post['status'] !== 302 && $post['status'] !== 303) {
            throw new AdminerProxyError(
                'Login otomatis ke Adminer gagal (HTTP ' . $post['status'] . ') — periksa kredensial DB app.'
            );
        }

        $landing = AdminerRequestRules::queryOfLocation((string) $location);
        if ($landing !== '') {
            $jar[AdminerProxy::JAR_LANDING] = $landing;
        }
    }

    /**
     * @return array{driver:string,server:string,username:string,password:string,db:string}
     */
    public function credentials(): array
    {
        $creds = $this->credentials;

        return [
            'driver' => (string) (($creds['driver'] ?? '') ?: 'server'),
            'server' => (string) ($creds['server'] ?? ''),
            'username' => (string) ($creds['username'] ?? ''),
            'password' => (string) ($creds['password'] ?? ''),
            'db' => (string) ($creds['db'] ?? ''),
        ];
    }

    /**
     * Kredensial spes ini cukup untuk login otomatis (host + username).
     */
    public function hasCredentials(): bool
    {
        return self::credentialsUsable($this->credentials);
    }
}
