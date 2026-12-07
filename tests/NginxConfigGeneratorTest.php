<?php
declare(strict_types=1);

namespace Tests;

use app\library\Nginx\NginxConfigGenerator;
use PHPUnit\Framework\TestCase;

// render() memakai helper webman `base_path()` yang membaca konstanta BASE_PATH;
// konstanta itu tidak ada di luar runtime webman, jadi didefinisikan di sini
// (tanpa menyentuh data runtime) agar config Nginx bisa diuji langsung.
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Unit test NginxConfigGenerator::render() — mengunci dukungan WebSocket pada
 * serve block (HTTP 80 & HTTPS 443) tanpa bocor ke redirect block / blok ACME.
 *
 * Prasyarat app UI berbasis WebSocket (mis. OpenClaw Control UI): nginx harus
 * memakai HTTP/1.1 dan meneruskan header Upgrade/Connection.
 */
class NginxConfigGeneratorTest extends TestCase
{
    private const WS_DIRECTIVES = [
        'proxy_http_version 1.1;',
        'proxy_set_header Upgrade $http_upgrade;',
        'proxy_set_header Connection "upgrade";',
    ];

    private function generator(): NginxConfigGenerator
    {
        return new NginxConfigGenerator(sys_get_temp_dir(), '');
    }

    /**
     * @return array<int,string> blok `server { ... }` hasil render
     */
    private function serverBlocks(string $config): array
    {
        preg_match_all('/^server \{.*?^\}/ms', $config, $matches);

        return $matches[0];
    }

    public function testHttpServeBlockForwardsWebSocketUpgrade(): void
    {
        $config = $this->generator()->render(8080, [
            ['server_name' => 'app.example.com'],
        ]);

        foreach (self::WS_DIRECTIVES as $directive) {
            $this->assertStringContainsString($directive, $config);
        }
        // `$http_upgrade` harus literal (bukan hasil interpolasi PHP).
        $this->assertStringNotContainsString('proxy_set_header Upgrade ;', $config);
    }

    public function testHttpsServeBlockForwardsWebSocketUpgrade(): void
    {
        $config = $this->generator()->render(8080, [
            ['server_name' => 'app.example.com', 'ssl' => true],
        ]);

        $blocks = $this->serverBlocks($config);
        $this->assertCount(2, $blocks, 'HTTP 80→https + HTTPS 443');

        $https = '';
        $http = '';
        foreach ($blocks as $block) {
            if (str_contains($block, 'listen 443')) {
                $https = $block;
            } else {
                $http = $block;
            }
        }

        $this->assertNotSame('', $https, 'blok serve 443 harus ada');
        foreach (self::WS_DIRECTIVES as $directive) {
            $this->assertStringContainsString($directive, $https);
        }

        // Blok 80 hanya redirect — tidak mem-proxy, jadi tanpa direktif WebSocket.
        $this->assertStringContainsString('return 301 https://', $http);
        foreach (self::WS_DIRECTIVES as $directive) {
            $this->assertStringNotContainsString($directive, $http);
        }
    }

    public function testRedirectBlockHasNoWebSocketDirectives(): void
    {
        $config = $this->generator()->render(8080, [
            [
                'server_name' => 'sub.app.example.com',
                'redirect_to' => 'https://custom.example.com',
            ],
        ]);

        $blocks = $this->serverBlocks($config);
        $this->assertCount(1, $blocks);
        $this->assertStringContainsString('return 301 https://custom.example.com$request_uri;', $blocks[0]);

        // Redirect block tidak mem-proxy → tidak boleh ada direktif WebSocket.
        foreach (self::WS_DIRECTIVES as $directive) {
            $this->assertStringNotContainsString($directive, $blocks[0]);
        }
        $this->assertStringNotContainsString('proxy_pass', $blocks[0]);
    }

    public function testRedirectBlockWithoutSslStaysSingleHttpBlock(): void
    {
        $config = $this->generator()->render(8080, [
            [
                'server_name' => 'sub.app.example.com',
                'redirect_to' => 'http://custom.example.com',
                'ssl' => false,
            ],
        ]);

        $blocks = $this->serverBlocks($config);
        $this->assertCount(1, $blocks, 'redirect tanpa SSL = satu blok 80');
        $this->assertStringContainsString('listen 80;', $blocks[0]);
        $this->assertStringNotContainsString('listen 443', $config);
        $this->assertStringContainsString('location ^~ /.well-known/acme-challenge/', $blocks[0]);
        $this->assertStringContainsString('return 301 http://custom.example.com$request_uri;', $blocks[0]);
    }

    public function testRedirectBlockWithSslRendersAcme80AndSsl443(): void
    {
        $config = $this->generator()->render(8080, [
            [
                'server_name' => 'sub.app.example.com',
                'redirect_to' => 'https://custom.example.com',
                'ssl' => true,
            ],
        ], self::SAMPLE_ROUTES);

        $blocks = $this->serverBlocks($config);
        $this->assertCount(2, $blocks, 'redirect ber-SSL = blok 80→https + blok 443');

        $http = '';
        $https = '';
        foreach ($blocks as $block) {
            if (str_contains($block, 'listen 443')) {
                $https = $block;
            } else {
                $http = $block;
            }
        }
        $this->assertNotSame('', $http, 'blok 80 harus ada');
        $this->assertNotSame('', $https, 'blok 443 harus ada');

        // Blok 80: ACME tetap di sini + 301 ke https.
        $this->assertStringContainsString('location ^~ /.well-known/acme-challenge/', $http);
        $this->assertStringContainsString('return 301 https://$host$request_uri;', $http);
        $this->assertStringNotContainsString('ssl_certificate ', $http);

        // Blok 443: sertifikat domain redirect + 301 ke target.
        $le = (string) config('deploy.letsencrypt_path', '/etc/letsencrypt');
        $this->assertStringContainsString('listen 443 ssl;', $https);
        $this->assertStringContainsString(
            'ssl_certificate ' . $le . '/live/sub.app.example.com/fullchain.pem;',
            $https
        );
        $this->assertStringContainsString(
            'ssl_certificate_key ' . $le . '/live/sub.app.example.com/privkey.pem;',
            $https
        );
        $this->assertStringContainsString('ssl_protocols TLSv1.2 TLSv1.3;', $https);
        $this->assertStringContainsString('return 301 https://custom.example.com$request_uri;', $https);
        $this->assertStringNotContainsString(
            'location ^~ /.well-known/acme-challenge/',
            $https,
            'ACME cukup di blok 80'
        );

        // Blok redirect tidak mem-proxy: tanpa proxy_pass / WebSocket / rute.
        $this->assertStringNotContainsString('proxy_pass', $config);
        $this->assertStringNotContainsString('location ^~ /api/', $config);
        foreach (self::WS_DIRECTIVES as $directive) {
            $this->assertStringNotContainsString($directive, $config);
        }
    }

    public function testAcmeChallengeBlockStaysFreeOfProxyDirectives(): void
    {
        $config = $this->generator()->render(8080, [
            ['server_name' => 'app.example.com', 'ssl' => true],
        ]);

        preg_match_all('/location \^~ \/\.well-known\/acme-challenge\/ \{.*?^\s*\}/ms', $config, $m);
        $this->assertNotEmpty($m[0], 'blok ACME harus dirender');
        foreach ($m[0] as $acme) {
            $this->assertStringContainsString('root ', $acme);
            $this->assertStringNotContainsString('proxy_', $acme);
        }
    }

    public function testWebSocketDirectivesOnlyOnProxyingLocations(): void
    {
        // ssl=true → 2 server block, tapi hanya satu `location /` yang mem-proxy.
        $config = $this->generator()->render(8080, [
            ['server_name' => 'app.example.com', 'ssl' => true],
        ]);

        $this->assertSame(1, substr_count($config, 'proxy_http_version 1.1;'));
        $this->assertSame(1, substr_count($config, 'proxy_set_header Upgrade $http_upgrade;'));
        $this->assertSame(1, substr_count($config, 'proxy_set_header Connection "upgrade";'));
    }

    // ------------------------------------------------------------------
    // Rute proxy tambahan per app (NginxRoutes) — hanya di serve block.
    // ------------------------------------------------------------------

    /** @var array<int,array{path:string,target:string}> */
    private const SAMPLE_ROUTES = [
        ['path' => '/api/', 'target' => 'http://127.0.0.1:3001'],
        ['path' => '/gateway/', 'target' => 'http://127.0.0.1:3002'],
    ];

    /**
     * Blok rute yang diharapkan (indent 4 spasi, `location ^~`, tanpa nested).
     */
    private function expectedRouteBlock(string $path, string $targetBase): string
    {
        $prefix = rtrim($path, '/');

        // Location absolut dari upstream (origin miliknya sendiri) ikut
        // di-rewrite; host/port diambil dari target.
        $host = preg_quote((string) parse_url($targetBase, PHP_URL_HOST), '#');
        $port = parse_url($targetBase, PHP_URL_PORT);
        $portRegex = is_int($port) ? ':' . $port : '(?::\d+)?';

        return <<<NGINX
    location ^~ {$path} {
        rewrite ^{$prefix}/(.+)/\$ \$1 permanent;

        proxy_pass {$targetBase}/;
        proxy_redirect ~^/(.*)$ {$prefix}/\$1;
        proxy_redirect ~^https?://{$host}{$portRegex}/(.*)$ {$prefix}/\$1;

        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Prefix {$prefix};

        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";

        proxy_connect_timeout 60s;
        proxy_send_timeout 60s;
        proxy_read_timeout 60s;
    }
NGINX;
    }


    public function testRouteBlocksRenderedAfterLocationSlashInHttpServeBlock(): void
    {
        $config = $this->generator()->render(8080, [
            ['server_name' => 'app.example.com'],
        ], self::SAMPLE_ROUTES);

        $this->assertStringContainsString(
            $this->expectedRouteBlock('/api/', 'http://127.0.0.1:3001'),
            $config
        );
        $this->assertStringContainsString(
            $this->expectedRouteBlock('/gateway/', 'http://127.0.0.1:3002'),
            $config
        );

        // Rute diletakkan SETELAH blok `location /`, bukan nested di dalamnya.
        $location = strpos($config, "location / {");
        $route = strpos($config, 'location ^~ /api/ {');
        $this->assertNotFalse($location);
        $this->assertNotFalse($route);
        $this->assertGreaterThan($location, $route);

        preg_match('/^    location \/ \{.*?^    \}/ms', $config, $m);
        $this->assertNotEmpty($m);
        $this->assertStringNotContainsString('location ^~ /api/', $m[0], 'rute tidak boleh nested di location /');
    }

    /**
     * Inti perbaikan: prefix rute DILEPAS ke upstream, URL balik di-rewrite ke
     * prefix, dan prefix dikirim lewat X-Forwarded-Prefix — tanpa ini aset
     * absolut upstream menunjuk ke app utama (bukan rute).
     */
    public function testRoutePrefixIsStrippedAndForwarded(): void
    {
        $config = $this->generator()->render(8080, [
            ['server_name' => 'app.example.com'],
        ], [['path' => '/dashboard/', 'target' => 'http://127.0.0.1:30018']]);

        $this->assertStringContainsString('location ^~ /dashboard/ {', $config);
        $this->assertStringContainsString('proxy_pass http://127.0.0.1:30018/;', $config);
        $this->assertStringContainsString('proxy_redirect ~^/(.*)$ /dashboard/$1;', $config);
        $this->assertStringContainsString(
            'proxy_redirect ~^https?://127\.0\.0\.1:30018/(.*)$ /dashboard/$1;',
            $config,
            'Location absolut ke origin upstream harus ikut di-rewrite ke prefix'
        );
        $this->assertStringContainsString('proxy_set_header X-Forwarded-Prefix /dashboard;', $config);
        $this->assertStringContainsString('rewrite ^/dashboard/(.+)/$ $1 permanent;', $config);
        $this->assertStringContainsString('proxy_connect_timeout 60s;', $config);
        $this->assertStringContainsString('proxy_send_timeout 60s;', $config);
        $this->assertStringContainsString('proxy_read_timeout 60s;', $config);
        // `$1`/`$host` harus literal (bukan variabel PHP).
        $this->assertStringNotContainsString('proxy_redirect ~^/(.*)$ /dashboard/;', $config);
    }

    public function testRouteTargetWithPathAdjustsProxyPassAndRedirectRegex(): void
    {
        $config = $this->generator()->render(8080, [
            ['server_name' => 'app.example.com'],
        ], [['path' => '/gateway/v1', 'target' => 'https://upstream.internal:8443/base']]);

        $this->assertStringContainsString('location ^~ /gateway/v1 {', $config);
        $this->assertStringContainsString('proxy_pass https://upstream.internal:8443/base/;', $config);
        $this->assertStringContainsString('proxy_redirect ~^/base/(.*)$ /gateway/v1/$1;', $config);
        $this->assertStringContainsString(
            'proxy_redirect ~^https?://upstream\.internal:8443/base/(.*)$ /gateway/v1/$1;',
            $config
        );
        $this->assertStringContainsString('proxy_set_header X-Forwarded-Prefix /gateway/v1;', $config);
        $this->assertStringContainsString('rewrite ^/gateway/v1/(.+)/$ $1 permanent;', $config);
    }

    /**
     * Regresi: blok rute **TIDAK** boleh memakai `map $http_upgrade`.
     *
     * `map` mendaftarkan variabel baru di konteks `http`; satu map per berkas
     * app membuat host dengan config padat gagal `nginx -t`
     * (`could not build variables_hash, you should increase
     * variables_hash_bucket_size`) — kegagalan yang memblokir reload SELURUH
     * host. `Connection "upgrade"` literal sama dengan `location /` app.
     */
    public function testRouteBlocksNeverDeclareUpgradeMap(): void
    {
        $config = $this->generator()->render(8080, [
            ['server_name' => 'sub.app.example.com'],
            ['server_name' => 'custom.example.com'],
        ], self::SAMPLE_ROUTES);

        $this->assertStringNotContainsString('map ', $config);
        $this->assertStringNotContainsString('rames_upgrade', $config);
        $this->assertStringNotContainsString('connection_upgrade', $config);

        // 2 serve block × 2 rute = 4 blok, semuanya memakai literal "upgrade".
        $this->assertSame(6, substr_count($config, 'proxy_set_header Connection "upgrade";'));
    }

    public function testNoUpgradeMapWithoutRoutes(): void
    {
        $config = $this->generator()->render(8080, [['server_name' => 'app.example.com']]);

        $this->assertStringNotContainsString('map ', $config);
        $this->assertSame(1, substr_count($config, 'proxy_set_header Connection "upgrade";'));
    }

    public function testRouteBlocksNotRenderedWhenEveryServerBlockIsRedirectOnly(): void
    {
        $config = $this->generator()->render(8080, [
            ['server_name' => 'sub.app.example.com', 'redirect_to' => 'https://custom.example.com'],
        ], self::SAMPLE_ROUTES);

        $this->assertStringNotContainsString('map ', $config);
        $this->assertStringNotContainsString('proxy_pass', $config);
        $this->assertStringNotContainsString('location ^~ /api/', $config);
    }

    public function testRouteBlocksRenderedOnlyInHttpsServeBlockWhenSsl(): void
    {
        $config = $this->generator()->render(8080, [
            ['server_name' => 'app.example.com', 'ssl' => true],
        ], self::SAMPLE_ROUTES);

        $blocks = $this->serverBlocks($config);
        $this->assertCount(2, $blocks, 'HTTP 80→https + HTTPS 443');

        $https = '';
        $httpRedirect = '';
        foreach ($blocks as $block) {
            if (str_contains($block, 'listen 443')) {
                $https = $block;
            } else {
                $httpRedirect = $block;
            }
        }

        // Serve block 443 memuat kedua rute.
        $this->assertStringContainsString('location ^~ /api/ {', $https);
        $this->assertStringContainsString('location ^~ /gateway/ {', $https);
        $this->assertSame(1, substr_count($https, 'proxy_pass http://127.0.0.1:3001/;'));

        // Blok 80→https hanya redirect → tanpa blok rute.
        $this->assertStringContainsString('return 301 https://', $httpRedirect);
        $this->assertStringNotContainsString('location ^~ /api/', $httpRedirect);
        $this->assertStringNotContainsString('location ^~ /gateway/', $httpRedirect);
    }

    public function testRouteBlocksNotRenderedInRedirectBlock(): void
    {
        // Kasus custom domain: subdomain redirect (301) ke custom domain, dan
        // custom domain (ssl) melayani app. Rute hanya di serve block.
        $config = $this->generator()->render(8080, [
            ['server_name' => 'sub.app.example.com', 'redirect_to' => 'https://custom.example.com'],
            ['server_name' => 'custom.example.com', 'ssl' => true],
        ], self::SAMPLE_ROUTES);

        $blocks = $this->serverBlocks($config);
        $this->assertCount(3, $blocks, 'redirect + 80→https + 443 serve');

        foreach ($blocks as $block) {
            if (str_contains($block, 'return 301 https://custom.example.com')) {
                $this->assertStringNotContainsString('location ^~ /api/', $block);
                $this->assertStringNotContainsString('proxy_pass', $block);
            }
        }

        // Hanya serve block 443 custom domain yang memuat rute.
        $this->assertSame(1, substr_count($config, 'location ^~ /api/ {'));
        $this->assertSame(1, substr_count($config, 'location ^~ /gateway/ {'));
    }

    public function testRouteBlocksRenderedInHttpServeBlockForCustomDomainWithoutSsl(): void
    {
        $config = $this->generator()->render(8080, [
            ['server_name' => 'sub.app.example.com', 'redirect_to' => 'http://custom.example.com'],
            ['server_name' => 'custom.example.com'],
        ], self::SAMPLE_ROUTES);

        $this->assertSame(1, substr_count($config, 'location ^~ /api/ {'));
        $this->assertSame(1, substr_count($config, 'location ^~ /gateway/ {'));
        $this->assertStringContainsString('return 301 http://custom.example.com$request_uri;', $config);
    }

    public function testRenderWithoutRoutesIsUnchanged(): void
    {
        $servers = [
            ['server_name' => 'app.example.com', 'ssl' => true],
        ];

        $withDefault = $this->generator()->render(8080, $servers);
        $withEmpty = $this->generator()->render(8080, $servers, []);

        $this->assertSame($withEmpty, $withDefault);
        // Satu-satunya `location ^~` yang tersisa adalah blok ACME.
        $this->assertSame(
            substr_count($withDefault, 'location ^~ /.well-known'),
            substr_count($withDefault, 'location ^~'),
            'tanpa rute tambahan tidak boleh ada location ^~ lain'
        );
        $this->assertSame(1, substr_count($withDefault, 'proxy_http_version 1.1;'));
    }

    public function testRenderRejectsInvalidRoutes(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->generator()->render(8080, [
            ['server_name' => 'app.example.com'],
        ], [['path' => '/', 'target' => 'http://127.0.0.1:3001']]);
    }

    // ------------------------------------------------------------------
    // Batas unggah Nginx (client_max_body_size) — hanya di serve block.
    // ------------------------------------------------------------------

    /**
     * Direktif harus muncul di SETIAP serve block yang mem-proxy app (HTTP 80 &
     * HTTPS 443 & serve block alias) dan TIDAK sama sekali di blok redirect
     * 80→https / redirect subdomain. Jumlah kemunculan dihitung (bukan sekadar
     * `contains`) supaya kebocoran ke blok redirect tertangkap.
     */
    public function testUploadLimitRenderedOnlyInServeBlocks(): void
    {
        $config = $this->generator()->render(8080, [
            ['server_name' => 'sub.app.example.com', 'redirect_to' => 'https://custom.example.com'],
            ['server_name' => 'custom.example.com', 'ssl' => true],
            ['server_name' => 'alias.example.org'],
        ], [], 512);

        $blocks = $this->serverBlocks($config);
        $this->assertCount(4, $blocks, 'redirect subdomain + 80→https + 443 serve + alias serve');

        $serve = 0;
        foreach ($blocks as $block) {
            if (str_contains($block, 'proxy_pass http://127.0.0.1:')) {
                $serve++;
                $this->assertStringContainsString('client_max_body_size 512m;', $block);
                // Letak: tepat setelah `server_name` (satu baris, indent 4 spasi).
                $this->assertMatchesRegularExpression(
                    '/^    server_name [^;]+;\n    client_max_body_size 512m;\n/m',
                    $block
                );
            } else {
                $this->assertStringNotContainsString('client_max_body_size', $block, 'blok redirect tidak boleh memuat direktif');
            }
        }

        $this->assertSame(2, $serve, 'serve block: 443 custom domain + alias 80');
        $this->assertSame(2, substr_count($config, 'client_max_body_size 512m;'));
    }

    public function testUploadLimitAppliesToHttpsAndAliasServeBlocks(): void
    {
        $config = $this->generator()->render(8080, [
            ['server_name' => 'app.example.com', 'ssl' => true],
            ['server_name' => 'api.example.org', 'port' => 3002],
        ], [], 10240);

        $this->assertSame(2, substr_count($config, 'client_max_body_size 10240m;'));
        $this->assertSame(1, substr_count($config, 'listen 443 ssl;'));
    }

    public function testUploadLimitZeroLeavesConfigUnchanged(): void
    {
        $servers = [
            ['server_name' => 'sub.app.example.com', 'redirect_to' => 'https://custom.example.com'],
            ['server_name' => 'custom.example.com', 'ssl' => true],
            ['server_name' => 'alias.example.org'],
        ];
        $routes = [['path' => '/api/', 'target' => 'http://127.0.0.1:3001']];

        $legacy = $this->generator()->render(8080, $servers, $routes);
        $zero = $this->generator()->render(8080, $servers, $routes, 0);
        $negative = $this->generator()->render(8080, $servers, $routes, -5);

        $this->assertSame($legacy, $zero, 'limit 0 harus identik dengan perilaku lama');
        $this->assertSame($legacy, $negative, 'limit negatif juga tanpa direktif');
        $this->assertStringNotContainsString('client_max_body_size', $legacy);
        $this->assertStringNotContainsString('client_max_body_size', $zero);
    }

    /**
     * Domain tambahan bisa diarahkan ke service/port lain app yang sama:
     * `port` per server block menimpa host port primary, sedangkan block tanpa
     * `port` tetap memakai port primary.
     */
    public function testServeBlockUsesPerServerPortOverride(): void
    {
        $config = $this->generator()->render(30000, [
            ['server_name' => 'utama.example.com'],
            ['server_name' => 'api.example.org', 'port' => 30002],
        ]);

        $this->assertSame(1, substr_count($config, 'proxy_pass http://127.0.0.1:30000;'));
        $this->assertSame(1, substr_count($config, 'proxy_pass http://127.0.0.1:30002;'));
    }

    public function testPerServerPortOverrideAppliesToHttpsServeBlock(): void
    {
        $config = $this->generator()->render(30000, [
            ['server_name' => 'api.example.org', 'port' => 30002, 'ssl' => true],
        ]);

        // Blok 443 memakai port per-domain; blok 80 hanya redirect (tanpa proxy).
        $this->assertSame(1, substr_count($config, 'proxy_pass http://127.0.0.1:30002;'));
        $this->assertStringNotContainsString('127.0.0.1:30000', $config);
    }

    public function testPerServerPortIgnoresNonPositiveValue(): void
    {
        $config = $this->generator()->render(30000, [
            ['server_name' => 'app.example.com', 'port' => 0],
        ]);

        $this->assertStringContainsString('proxy_pass http://127.0.0.1:30000;', $config);
    }

    public function testWriteIsAtomicKeepsExactContentAndLeavesNoTempFile(): void
    {
        $base = sys_get_temp_dir() . '/rames-nginx-write-' . bin2hex(random_bytes(4));
        $conf = $base . '/sites-available';
        $enabled = $base . '/sites-enabled';
        mkdir($conf, 0775, true);
        mkdir($enabled, 0775, true);

        try {
            $generator = new NginxConfigGenerator($conf, $enabled);
            $content = "server {\n    listen 80;\n    server_name app.example.com;\n}\n";

            $generator->write('app_test', $content);

            $file = $conf . '/app_test.conf';
            $link = $enabled . '/app_test.conf';
            $this->assertFileExists($file);
            $this->assertSame($content, (string) file_get_contents($file), 'isi akhir harus persis');
            $this->assertSame([], glob($conf . '/*.tmp*') ?: [], 'tidak boleh menyisakan berkas sementara');
            $this->assertTrue(is_link($link), 'config aktif tetap di-symlink ke sites-enabled');
            $this->assertSame($file, readlink($link));

            // Tulis ulang (rename menimpa berkas lama) tetap atomik & tanpa sisa.
            $updated = "server {\n    listen 8080;\n}\n";
            $generator->write('app_test', $updated);
            $this->assertSame($updated, (string) file_get_contents($file));
            $this->assertSame([], glob($file . '.tmp*') ?: []);

            $generator->remove('app_test');
            $this->assertFileDoesNotExist($file);
            $this->assertFalse(is_link($link));
            $this->assertFileDoesNotExist($link);
        } finally {
            self::rmTree($base);
        }
    }

    private static function rmTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $entries = scandir($path);
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::rmTree($path . '/' . $entry);
        }
        @rmdir($path);
    }
}
