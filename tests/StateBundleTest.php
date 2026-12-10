<?php
declare(strict_types=1);

namespace Tests;

use app\library\Relocate\StateBundle;
use app\library\Storage\SchemaMigrations;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Test {@see StateBundle} — manifest tanpa rahasia, validasi manifest, dan
 * penjagaan path relatif. Semua berkas di direktori temp.
 */
class StateBundleTest extends TestCase
{
    private string $tmp;

    private string $root;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/statebundle_' . bin2hex(random_bytes(4));
        $this->root = $this->tmp . '/staging';
        mkdir($this->root . '/db', 0777, true);
        mkdir($this->root . '/data/env', 0777, true);
        mkdir($this->root . '/etc', 0777, true);

        file_put_contents($this->root . '/db/rames.sqlite', 'SQLite format 3');
        file_put_contents($this->root . '/data/env/app1.env', 'APP_SECRET=super-secret-value');
        file_put_contents($this->root . '/etc/dashboard.env', 'DASHBOARD_SECRET=another-secret');
    }

    protected function tearDown(): void
    {
        self::removeTree($this->tmp);
    }

    public function testBuildManifestOmitsSecretsAndRecordsFiles(): void
    {
        $manifest = StateBundle::buildManifest([
            'root' => $this->root,
            'base_path' => $this->tmp, // tanpa `.git` → git_ref/commit null
            'app_domain' => 'example.test',
            'created_at' => '2026-01-02T03:04:05+00:00',
            'includes' => ['db/rames.sqlite', 'data/env', 'etc/dashboard.env'],
            'counts' => ['apps' => 1, 'users' => 2, 'servers' => 1, 'parked' => 3],
            'servers' => [[
                'id' => 'srv-local',
                'kind' => 'local',
                'name' => 'Lokal',
                'domain' => 'example.test',
                'token' => 'agent-token-secret',
                'tls_cert_pem' => '-----BEGIN CERTIFICATE-----',
            ]],
            'apps' => [[
                'id' => 'app-1',
                'name' => 'demo',
                'server_id' => 'srv-local',
                'env' => ['DB_PASSWORD' => 'app-secret'],
            ]],
        ]);

        $this->assertSame(StateBundle::BUNDLE_VERSION, $manifest['bundle_version']);
        $this->assertSame('2026-01-02T03:04:05+00:00', $manifest['created_at']);
        $this->assertSame('example.test', $manifest['app_domain']);
        $this->assertNull($manifest['git_ref']);
        $this->assertNull($manifest['git_commit']);
        $this->assertSame(SchemaMigrations::LATEST, $manifest['schema_version']);
        $this->assertSame(['apps' => 1, 'users' => 2, 'servers' => 1, 'parked' => 3], $manifest['counts']);
        $this->assertSame('srv-local', $manifest['servers'][0]['id']);
        $this->assertArrayNotHasKey('token', $manifest['servers'][0]);
        $this->assertArrayNotHasKey('tls_cert_pem', $manifest['servers'][0]);
        $this->assertArrayNotHasKey('env', $manifest['apps'][0]);

        $encoded = (string) json_encode($manifest);
        foreach (['agent-token-secret', 'tls_cert_pem', 'BEGIN CERTIFICATE', 'app-secret', 'super-secret-value', 'another-secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }

        $paths = array_column($manifest['files'], 'path');
        $this->assertSame(['data/env/app1.env', 'db/rames.sqlite', 'etc/dashboard.env'], $paths);
        $first = $manifest['files'][0];
        $this->assertSame(strlen('APP_SECRET=super-secret-value'), $first['bytes']);
        $this->assertSame(hash('sha256', 'APP_SECRET=super-secret-value'), $first['sha256']);

        StateBundle::validateManifest($manifest);
    }

    public function testBuildManifestRecordsRelativeSymlinksAndWarnsOnEscapes(): void
    {
        mkdir($this->root . '/archive/example.test', 0777, true);
        file_put_contents($this->root . '/archive/example.test/fullchain1.pem', 'CERT');
        mkdir($this->root . '/live/example.test', 0777, true);
        symlink('../../archive/example.test/fullchain1.pem', $this->root . '/live/example.test/fullchain.pem');
        symlink('/etc/passwd', $this->root . '/live/example.test/absolute.pem');
        symlink('../../../../../etc/passwd', $this->root . '/live/example.test/escape.pem');

        $manifest = StateBundle::buildManifest(['root' => $this->root, 'base_path' => $this->tmp]);

        $byPath = [];
        foreach ($manifest['files'] as $file) {
            $byPath[$file['path']] = $file;
        }
        $this->assertSame('symlink', $byPath['live/example.test/fullchain.pem']['type']);
        $this->assertSame('../../archive/example.test/fullchain1.pem', $byPath['live/example.test/fullchain.pem']['target']);
        $this->assertArrayNotHasKey('sha256', $byPath['live/example.test/fullchain.pem']);
        $this->assertArrayNotHasKey('live/example.test/absolute.pem', $byPath);
        $this->assertArrayNotHasKey('live/example.test/escape.pem', $byPath);

        $warnings = implode("\n", $manifest['warnings']);
        $this->assertStringContainsString('live/example.test/absolute.pem', $warnings);
        $this->assertStringContainsString('live/example.test/escape.pem', $warnings);
        $this->assertStringNotContainsString($this->tmp, $warnings);

        StateBundle::validateManifest($manifest);
    }

    public function testValidateManifestAcceptsNullCountsAndSymlinkEntries(): void
    {
        $base = $this->validManifest();
        $base['counts'] = null;
        $base['files'][] = [
            'path' => 'data/live/fullchain.pem',
            'type' => 'symlink',
            'target' => '../../archive/example.test/fullchain1.pem',
        ];
        StateBundle::validateManifest($base);

        $broken = $base;
        $broken['files'][] = ['path' => 'data/live/escape.pem', 'type' => 'symlink', 'target' => '../../../../../../etc/passwd'];
        $this->assertRuntimeException(fn () => StateBundle::validateManifest($broken), 'keluar dari root');
    }

    public function testManifestRespectsGitHeadWhenAvailable(): void
    {
        mkdir($this->tmp . '/.git/refs/heads', 0777, true);
        file_put_contents($this->tmp . '/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents(
            $this->tmp . '/.git/refs/heads/main',
            "0123456789abcdef0123456789abcdef01234567\n"
        );

        $manifest = StateBundle::buildManifest(['root' => $this->root, 'base_path' => $this->tmp]);

        $this->assertSame('main', $manifest['git_ref']);
        $this->assertSame('0123456789abcdef0123456789abcdef01234567', $manifest['git_commit']);
    }

    public function testBuildManifestRejectsMissingStaging(): void
    {
        $this->assertRuntimeException(fn () => StateBundle::buildManifest(['root' => $this->tmp . '/tidak-ada']));
    }

    public function testValidateManifestRejectsUnsupportedVersionAndBrokenFields(): void
    {
        $base = $this->validManifest();

        $this->assertRuntimeException(
            fn () => StateBundle::validateManifest(array_replace($base, ['bundle_version' => 99])),
            'Versi bundle'
        );
        $this->assertRuntimeException(
            fn () => StateBundle::validateManifest(array_replace($base, ['created_at' => 'kemarin'])),
            'created_at'
        );
        $this->assertRuntimeException(
            fn () => StateBundle::validateManifest(array_replace($base, ['counts' => ['apps' => 'satu']])),
            'counts'
        );
        $this->assertRuntimeException(
            fn () => StateBundle::validateManifest(array_replace($base, ['files' => [['path' => '../x', 'bytes' => 1, 'sha256' => str_repeat('a', 64)]]])),
            'traversal'
        );
        $this->assertRuntimeException(
            fn () => StateBundle::validateManifest(array_replace($base, ['files' => [['path' => 'db/x', 'bytes' => 1, 'sha256' => 'bukan-hex']]])),
            'sha256'
        );
        $this->assertRuntimeException(
            fn () => StateBundle::validateManifest(array_replace($base, ['servers' => [[
                'id' => 'srv', 'kind' => 'local', 'name' => 'x', 'domain' => '', 'token' => 'rahasia',
            ]]])),
            'rahasia'
        );
    }

    public function testAssertSafeRelativePathRejectsDangerousInput(): void
    {
        foreach (['db/rames.sqlite', 'data/env/app.env', 'etc/letsencrypt/live/a.pem'] as $safe) {
            $this->assertSame($safe, StateBundle::assertSafeRelativePath($safe));
        }

        foreach ([
            '' => 'kosong',
            '/etc/passwd' => 'absolut',
            'C:/Windows' => 'absolut',
            '../secret' => 'traversal',
            'data/../../etc' => 'traversal',
            'data\\env' => 'backslash',
            "data/env\0evil" => 'kontrol',
            'data//env' => 'segmen',
        ] as $path => $expected) {
            try {
                StateBundle::assertSafeRelativePath($path);
                $this->fail('Path harus ditolak: ' . addcslashes($path, "\0"));
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($expected, $e->getMessage(), 'path: ' . addcslashes($path, "\0"));
            }
        }
    }

    public function testRestoreAllowlistAndSafeJoinRejectSymlink(): void
    {
        $this->assertTrue(StateBundle::isAllowedRestorePath('db/rames.sqlite'));
        $this->assertTrue(StateBundle::isAllowedRestorePath('data/keys/id_ed25519'));
        $this->assertFalse(StateBundle::isAllowedRestorePath('apps/demo/.git/config'));
        $this->assertFalse(StateBundle::isAllowedRestorePath('../db/rames.sqlite'));
        // Entri manifest (termasuk symlink) memakai allowlist yang sama.
        $this->assertTrue(StateBundle::isAllowedRestorePath([
            'path' => 'data/live/fullchain.pem',
            'type' => 'symlink',
            'target' => '../../archive/example.test/fullchain1.pem',
        ]));
        $this->assertFalse(StateBundle::isAllowedRestorePath(['path' => 'apps/demo/x', 'type' => 'file']));

        $outside = $this->tmp . '/outside';
        mkdir($outside, 0777, true);
        symlink($outside, $this->root . '/data/link');

        $this->assertRuntimeException(fn () => StateBundle::safeJoin($this->root, 'data/link/evil'));
    }

    public function testSha256File(): void
    {
        $path = $this->root . '/db/rames.sqlite';

        $this->assertSame(hash_file('sha256', $path), StateBundle::sha256File($path));
        $this->assertRuntimeException(fn () => StateBundle::sha256File($this->tmp . '/tidak-ada'));
    }

    /**
     * @return array<string,mixed>
     */
    private function validManifest(): array
    {
        return [
            'bundle_version' => StateBundle::BUNDLE_VERSION,
            'created_at' => '2026-01-02T03:04:05+00:00',
            'hostname' => 'rames-host',
            'app_domain' => 'example.test',
            'git_ref' => 'main',
            'git_commit' => str_repeat('a', 40),
            'schema_version' => SchemaMigrations::LATEST,
            'includes' => ['db/rames.sqlite'],
            'counts' => ['apps' => 0, 'users' => 0, 'servers' => 1, 'parked' => 0],
            'servers' => [['id' => 'srv', 'kind' => 'local', 'name' => 'x', 'domain' => '']],
            'apps' => [],
            'files' => [['path' => 'db/rames.sqlite', 'bytes' => 3, 'sha256' => str_repeat('a', 64)]],
        ];
    }

    private function assertRuntimeException(callable $fn, string $needle = ''): void
    {
        try {
            $fn();
        } catch (RuntimeException $e) {
            if ($needle !== '') {
                $this->assertStringContainsString($needle, $e->getMessage());
            } else {
                $this->addToAssertionCount(1);
            }

            return;
        }

        $this->fail('Seharusnya melempar RuntimeException.');
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeTree($path . '/' . $entry);
        }
        @rmdir($path);
    }
}
