<?php
declare(strict_types=1);

namespace Tests;

use app\controller\NginxController;
use app\library\Auth\AppAccessDenied;
use app\library\Deploy\ServerResolver;
use app\library\Storage\MigrationResticStore;
use app\library\Storage\ServerStore;
use app\library\Storage\SqliteDatabase;
use PHPUnit\Framework\TestCase;
use support\Request;
use Tests\Support\StoreDbFiles;

/**
 * Test mediator konfigurasi repo restic migrasi global di halaman Config
 * (`NginxController::saveRestic`, tab `restic`).
 *
 * Tanpa HTTP/jaringan: admin, flash, store SQLite, registry server, dan
 * sinkronisasi agent disuntik lewat seam; semua data memakai direktori temp.
 */
class NginxResticControllerTest extends TestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        SqliteDatabase::reset();
        $this->file = sys_get_temp_dir() . '/rames-nginx-restic-' . bin2hex(random_bytes(5)) . '.sqlite';
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        StoreDbFiles::remove($this->file);
    }

    public function testMemberCannotSaveRestic(): void
    {
        $controller = new FakeResticNginxController(false, new ServerStore($this->file), $this->file);
        (new ServerStore($this->file))->create([
            'name' => 'vps-a',
            'kind' => 'agent',
            'base_url' => 'https://10.0.0.1:8443',
        ]);

        try {
            $controller->saveRestic($this->post('/nginx/restic', [
                'restic_repository' => 's3:https://s3.example.test/rames/migration',
                'restic_passphrase' => 'pass-1',
            ]));
            self::fail('Non-admin seharusnya ditolak.');
        } catch (AppAccessDenied $e) {
            self::assertSame(404, $e->getCode());
            self::assertSame('nginx', $e->ability);
        }

        self::assertNull((new MigrationResticStore($this->file))->get(), 'penolakan tidak boleh mengubah store');
        self::assertSame([], $controller->syncCalls);
        self::assertSame([], $controller->flashes);
    }

    public function testAdminSavesAppliesToAllAgentsAndRedirectsToResticTab(): void
    {
        $servers = new ServerStore($this->file);
        $servers->create(['name' => 'vps-a', 'kind' => 'agent', 'base_url' => 'https://10.0.0.1:8443']);
        $servers->create(['name' => 'vps-b', 'kind' => 'agent', 'base_url' => 'https://10.0.0.2:8443']);
        $controller = new FakeResticNginxController(true, $servers, $this->file);

        $response = $controller->saveRestic($this->post('/nginx/restic', [
            'restic_repository' => 's3:https://s3.example.test/rames/migration',
            'restic_region' => 'sg-sgp-1',
            'restic_access_key_id' => 'AKIA-1',
            'restic_s3_access_key' => 'secret-1',
            'restic_passphrase' => 'pass-1',
        ]));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/nginx?tab=restic', $response->getHeader('Location'));

        $stored = (new MigrationResticStore($this->file))->get();
        self::assertNotNull($stored);
        self::assertSame('s3:https://s3.example.test/rames/migration', $stored['repository']);
        self::assertSame('secret-1', $stored['secret_access_key']);
        self::assertSame('pass-1', $stored['passphrase']);
        self::assertNotEmpty($stored['synced_at']);
        self::assertSame('', $stored['sync_error']);

        self::assertCount(2, $controller->syncCalls);
        foreach ($controller->syncCalls as $call) {
            self::assertSame('init', $call['action']);
            self::assertSame('s3:https://s3.example.test/rames/migration', $call['config']['repository'] ?? null);
        }
        self::assertSame(['vps-a', 'vps-b'], array_column($controller->syncCalls, 'server_name'));

        $messages = implode(' | ', array_column($controller->flashes, 'message'));
        self::assertStringContainsString('Diterapkan ke 2 server agent', $messages);

        $global = $controller->globalPanel();
        self::assertSame('s3:https://s3.example.test/rames/migration', $global['repository'] ?? null);
        self::assertTrue($global['has_secret_key'] ?? false);
        self::assertTrue($global['has_passphrase'] ?? false);
        $encoded = (string) json_encode($global);
        self::assertStringNotContainsString('secret-1', $encoded);
        self::assertStringNotContainsString('pass-1', $encoded);
    }

    public function testFailureReportsWarningAndRecordsSyncError(): void
    {
        $servers = new ServerStore($this->file);
        $servers->create(['name' => 'vps-a', 'kind' => 'agent', 'base_url' => 'https://10.0.0.1:8443']);
        $controller = new FakeResticNginxController(true, $servers, $this->file);
        $controller->syncResult = [
            'ok' => false,
            'error' => 'repository tidak bisa diakses',
            'action' => 'init',
            'repository' => '',
            'snapshots' => null,
        ];

        $response = $controller->saveRestic($this->post('/nginx/restic', [
            'restic_repository' => 's3:https://s3.example.test/rames/migration',
            'restic_passphrase' => 'pass-1',
        ]));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/nginx?tab=restic', $response->getHeader('Location'));
        $messages = implode(' | ', array_column($controller->flashes, 'message'));
        self::assertStringContainsString('vps-a', $messages);
        self::assertStringContainsString('repository tidak bisa diakses', $messages);
        self::assertStringNotContainsString('pass-1', $messages);

        $stored = (new MigrationResticStore($this->file))->get();
        self::assertNotNull($stored);
        self::assertStringContainsString('vps-a', $stored['sync_error']);
        self::assertStringContainsString('repository tidak bisa diakses', $stored['sync_error']);
        self::assertNotEmpty($stored['synced_at']);
    }

    public function testNoAgentStoresOnly(): void
    {
        $controller = new FakeResticNginxController(true, new ServerStore($this->file), $this->file);

        $response = $controller->saveRestic($this->post('/nginx/restic', [
            'restic_repository' => 's3:https://s3.example.test/rames/migration',
            'restic_passphrase' => 'pass-1',
        ]));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame([], $controller->syncCalls);
        self::assertNotNull((new MigrationResticStore($this->file))->get());
        $messages = implode(' | ', array_column($controller->flashes, 'message'));
        self::assertStringContainsString('Belum ada server agent', $messages);
    }

    public function testJsonResponseAndClear(): void
    {
        $servers = new ServerStore($this->file);
        $servers->create(['name' => 'vps-a', 'kind' => 'agent', 'base_url' => 'https://10.0.0.1:8443']);
        $controller = new FakeResticNginxController(true, $servers, $this->file);

        $jsonResponse = $controller->saveRestic($this->postJson('/nginx/restic', [
            'restic_repository' => 's3:https://s3.example.test/rames/migration',
            'restic_passphrase' => 'pass-1',
        ]));
        self::assertSame(200, $jsonResponse->getStatusCode());
        $json = json_decode((string) $jsonResponse->rawBody(), true);
        self::assertIsArray($json);
        self::assertSame(0, $json['code'] ?? null);
        self::assertSame(1, count($json['data']['results'] ?? []));
        self::assertSame('vps-a', $json['data']['results'][0]['name'] ?? null);
        self::assertTrue($json['data']['results'][0]['ok'] ?? false);
        self::assertTrue($json['data']['config']['has_passphrase'] ?? false);
        self::assertStringNotContainsString('pass-1', (string) $jsonResponse->rawBody());

        $callsBeforeClear = count($controller->syncCalls);
        $clear = $controller->saveRestic($this->postJson('/nginx/restic', ['restic_clear' => '1']));
        self::assertSame(200, $clear->getStatusCode());
        $clearJson = json_decode((string) $clear->rawBody(), true);
        self::assertIsArray($clearJson);
        self::assertSame(0, $clearJson['code'] ?? null);
        self::assertSame([], $clearJson['data']['results'] ?? null);
        self::assertNull((new MigrationResticStore($this->file))->get());
        self::assertCount($callsBeforeClear, $controller->syncCalls, 'hapus tidak mendorong ke agent');
    }

    public function testValidationErrorIs422OrFlash(): void
    {
        $controller = new FakeResticNginxController(true, new ServerStore($this->file), $this->file);

        $json = $controller->saveRestic($this->postJson('/nginx/restic', [
            'restic_repository' => 'http://s3.example.test/bucket',
            'restic_passphrase' => 'pass-1',
        ]));
        self::assertSame(422, $json->getStatusCode());
        $payload = json_decode((string) $json->rawBody(), true);
        self::assertSame(1, $payload['code'] ?? null);
        self::assertNull((new MigrationResticStore($this->file))->get());
        self::assertSame([], $controller->syncCalls);

        $html = $controller->saveRestic($this->post('/nginx/restic', [
            'restic_repository' => 'http://s3.example.test/bucket',
        ]));
        self::assertSame(302, $html->getStatusCode());
        self::assertSame('/nginx?tab=restic', $html->getHeader('Location'));
        self::assertSame('error', $controller->flashes[0]['type'] ?? null);
    }

    public function testBackUrlKeepsResticTab(): void
    {
        $controller = new FakeResticNginxController(true, new ServerStore($this->file), $this->file);

        self::assertSame('/nginx?tab=restic', $controller->back('/nginx', 'restic'));
        self::assertSame('/nginx?tab=restic', $controller->back('/nginx?tab=update', 'restic'));
        self::assertSame('/nginx', $controller->back('/nginx', 'jahat'));
    }

    /** @param array<string,string> $fields */
    private function post(string $path, array $fields): Request
    {
        return $this->request('POST', $path, $fields, false);
    }

    /** @param array<string,string> $fields */
    private function postJson(string $path, array $fields): Request
    {
        return $this->request('POST', $path, $fields, true);
    }

    /** @param array<string,string> $fields */
    private function request(string $method, string $path, array $fields = [], bool $json = false): Request
    {
        $body = http_build_query($fields);
        $headers = "Host: localhost\r\n" . ($json ? "Accept: application/json\r\n" : '');
        if ($body !== '') {
            $headers .= "Content-Type: application/x-www-form-urlencoded\r\n"
                . 'Content-Length: ' . strlen($body) . "\r\n";
        }

        return new Request("{$method} {$path} HTTP/1.1\r\n{$headers}\r\n{$body}");
    }
}

/**
 * Seam uji: admin, flash, store restic, registry server, dan sinkronisasi agent
 * disuntik tanpa session/jaringan.
 */
class FakeResticNginxController extends NginxController
{
    /** @var array<int,array{type:string,message:string}> */
    public array $flashes = [];

    /** @var array<int,array{server:string,server_name:string,config:array<string,mixed>,action:string}> */
    public array $syncCalls = [];

    /** @var array{ok:bool,error:string,action:string,repository:string,snapshots:?int} */
    public array $syncResult = [
        'ok' => true,
        'error' => '',
        'action' => 'init',
        'repository' => 's3:https://s3.example.test/rames/migration',
        'snapshots' => 0,
    ];

    public function __construct(
        private readonly bool $admin,
        private readonly ServerStore $servers,
        private readonly string $file,
    ) {
    }

    protected function isAdmin(): bool
    {
        return $this->admin;
    }

    protected function flash(string $type, string $message): void
    {
        $this->flashes[] = ['type' => $type, 'message' => $message];
    }

    protected function serverResolver(): ServerResolver
    {
        return new ServerResolver($this->servers);
    }

    protected function migrationResticStore(): MigrationResticStore
    {
        return new MigrationResticStore($this->file);
    }

    protected function resticSync(array $server, array $config, string $action = 'init'): array
    {
        $this->syncCalls[] = [
            'server' => (string) ($server['id'] ?? ''),
            'server_name' => (string) ($server['name'] ?? ''),
            'config' => $config,
            'action' => $action,
        ];

        return array_merge($this->syncResult, ['action' => $action]);
    }

    /** @return array<string,mixed> */
    public function globalPanel(): array
    {
        return $this->resticGlobalPanel();
    }

    public function back(string $referer, string $tab): string
    {
        return $this->configBackUrl($referer, $tab);
    }
}
