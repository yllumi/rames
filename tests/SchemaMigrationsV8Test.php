<?php
declare(strict_types=1);

namespace Tests;

use app\library\Storage\SchemaMigrations;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\StoreDbFiles;

/**
 * Test migrasi skema v8: konfigurasi repo restic migrasi global.
 *
 * Yang dikunci:
 *  - tabel `restic_migration_settings` (kolom standar SqliteStore, tanpa kolom
 *    rahasia) ada;
 *  - data lama `servers.restic` dipindahkan ke dokumen global id `migration`
 *    (server pertama dengan `restic.repository` non-kosong) dan key `restic`
 *    dihapus dari SEMUA dokumen server;
 *  - dokumen global yang sudah ada tidak ditimpa;
 *  - idempoten; DB temp saja.
 */
class SchemaMigrationsV8Test extends TestCase
{
    private string $file = '';
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rames-schema-v8-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->pdo = new PDO('sqlite:' . $this->file);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    protected function tearDown(): void
    {
        StoreDbFiles::remove($this->file);
    }

    public function testMigrateFromEmptyDatabaseCreatesResticMigrationTable(): void
    {
        self::assertSame(8, SchemaMigrations::LATEST);
        self::assertSame(SchemaMigrations::LATEST, SchemaMigrations::migrate($this->pdo));
        self::assertSame(SchemaMigrations::LATEST, (int) $this->pdo->query('PRAGMA user_version')->fetchColumn());

        self::assertContains('restic_migration_settings', $this->tables());

        $columns = $this->columns('restic_migration_settings');
        foreach (['id', 'ord', 'data', 'updated_at'] as $column) {
            self::assertContains($column, $columns);
        }
        foreach (['password', 'token', 'private_key', 'passphrase', 'secret'] as $secret) {
            self::assertNotContains($secret, $columns);
        }

        $definition = SchemaMigrations::storeDefinitions()['restic_migration'][0];
        self::assertSame('settings', $definition['table']);
        self::assertSame('', $definition['path']);
        self::assertSame('id', $definition['idField']);
        self::assertSame([], $definition['columns']);
    }

    public function testMigrationIsIdempotent(): void
    {
        self::assertSame(SchemaMigrations::LATEST, SchemaMigrations::migrate($this->pdo));
        self::assertSame(0, SchemaMigrations::migrate($this->pdo), 'panggilan kedua tidak menerapkan apa pun');

        $versions = array_map(
            'intval',
            $this->pdo->query('SELECT "version" FROM "schema_migrations" ORDER BY "version"')->fetchAll(PDO::FETCH_COLUMN)
        );
        self::assertSame(range(1, SchemaMigrations::LATEST), $versions);
    }

    public function testV8MigratesLegacyServerResticToGlobalAndStripsServers(): void
    {
        $this->prepareV7StateWithLegacyRestic();

        self::assertSame(1, SchemaMigrations::migrate($this->pdo), 'hanya migrasi v8 yang tertunda');
        self::assertContains('restic_migration_settings', $this->tables());

        $row = $this->pdo->query('SELECT * FROM "restic_migration_settings"')->fetch();
        self::assertIsArray($row);
        self::assertSame('migration', $row['id']);
        self::assertSame(0, (int) $row['ord']);
        self::assertSame('2026-01-01T00:00:00+00:00', $row['updated_at']);

        $doc = json_decode((string) $row['data'], true);
        self::assertSame('migration', $doc['id']);
        self::assertSame('s3:https://s3.example.test/rames/migration', $doc['repository']);
        self::assertSame('sg-sgp-1', $doc['region']);
        self::assertSame('AKIA-1', $doc['access_key_id']);
        self::assertSame('secret-1', $doc['secret_access_key']);
        self::assertSame('pass-1', $doc['passphrase']);
        self::assertSame('2026-01-01T00:00:00+00:00', $doc['updated_at']);

        // Semua dokumen server kehilangan key `restic` (rahasia satu tempat).
        foreach ($this->serverDocs() as $id => $server) {
            self::assertArrayNotHasKey('restic', $server, 'restic dihapus dari server ' . $id);
        }
        $first = $this->serverDocs()['srv-a'];
        self::assertSame('srv-a', $first['id']);
        self::assertSame('vps-a', $first['name']);
        $second = $this->serverDocs()['srv-b'];
        self::assertSame('vps-b', $second['name']);

        $serverUpdatedAt = (string) $this->pdo->query(
            'SELECT "updated_at" FROM "servers_servers" WHERE "id" = \'srv-a\''
        )->fetchColumn();
        self::assertNotSame('2020-01-01T00:00:00+00:00', $serverUpdatedAt, 'updated_at server ikut diperbarui');
    }

    public function testV8DoesNotOverwriteExistingGlobalDocument(): void
    {
        $this->prepareV7StateWithLegacyRestic();

        // Tiru dokumen global yang sudah ditulis sebelum migrasi v8 berjalan.
        SchemaMigrations::ensure(
            $this->pdo,
            'restic_migration',
            SchemaMigrations::storeDefinitions()['restic_migration'][0]
        );

        $insert = $this->pdo->prepare(
            'INSERT INTO "restic_migration_settings" ("id", "ord", "data", "updated_at") VALUES (?, ?, ?, ?)'
        );
        $insert->execute([
            'migration',
            0,
            (string) json_encode([
                'id' => 'migration',
                'repository' => 's3:https://s3.example.test/rames/existing',
                'region' => '',
                'access_key_id' => '',
                'secret_access_key' => '',
                'passphrase' => 'existing-pass',
                'updated_at' => '2025-12-31T00:00:00+00:00',
            ]),
            '2025-12-31T00:00:00+00:00',
        ]);

        self::assertSame(1, SchemaMigrations::migrate($this->pdo));

        $data = json_decode((string) $this->pdo->query(
            'SELECT "data" FROM "restic_migration_settings" WHERE "id" = \'migration\''
        )->fetchColumn(), true);
        self::assertSame('s3:https://s3.example.test/rames/existing', $data['repository']);
        self::assertSame('existing-pass', $data['passphrase']);

        foreach ($this->serverDocs() as $id => $server) {
            self::assertArrayNotHasKey('restic', $server, 'restic tetap dihapus dari ' . $id);
        }
    }

    public function testV8SkipsServerWithEmptyRestRepository(): void
    {
        SchemaMigrations::migrate($this->pdo);
        $this->pdo->exec('DROP TABLE "restic_migration_settings"');
        $this->pdo->exec('DELETE FROM "schema_migrations" WHERE "version" = 8');

        $this->insertServer('srv-empty', 1, [
            'id' => 'srv-empty',
            'name' => 'vps-empty',
            'kind' => 'agent',
            'restic' => ['repository' => '', 'passphrase' => 'p'],
        ]);
        $this->insertServer('srv-no-restic', 2, [
            'id' => 'srv-no-restic',
            'name' => 'vps-no',
            'kind' => 'agent',
        ]);

        self::assertSame(1, SchemaMigrations::migrate($this->pdo));
        self::assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM "restic_migration_settings"')->fetchColumn(),
            'repo kosong tidak dimigrasikan'
        );
        foreach ($this->serverDocs() as $id => $server) {
            self::assertArrayNotHasKey('restic', $server, 'key restic tetap dihapus dari ' . $id);
        }

        // Idempoten bila migrasi v8 diulang.
        $this->pdo->exec('DELETE FROM "schema_migrations" WHERE "version" = 8');
        self::assertSame(1, SchemaMigrations::migrate($this->pdo));
        self::assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM "restic_migration_settings"')->fetchColumn()
        );
    }

    /**
     * Siapkan DB ber-versi skema v7 dengan dua baris server ber-`restic`.
     */
    private function prepareV7StateWithLegacyRestic(): void
    {
        SchemaMigrations::migrate($this->pdo);

        // Turunkan tampilan ke v7: buang tabel + catatan versi 8.
        $this->pdo->exec('DROP TABLE "restic_migration_settings"');
        $this->pdo->exec('DELETE FROM "schema_migrations" WHERE "version" = 8');

        $this->insertServer('srv-a', 1, [
            'id' => 'srv-a',
            'name' => 'vps-a',
            'kind' => 'agent',
            'enabled' => true,
            'restic' => [
                'repository' => 's3:https://s3.example.test/rames/migration',
                'region' => 'sg-sgp-1',
                'access_key_id' => 'AKIA-1',
                'secret_access_key' => 'secret-1',
                'passphrase' => 'pass-1',
                'updated_at' => '2026-01-01T00:00:00+00:00',
            ],
        ]);
        $this->insertServer('srv-b', 2, [
            'id' => 'srv-b',
            'name' => 'vps-b',
            'kind' => 'agent',
            'enabled' => true,
            'restic' => [
                'repository' => 's3:https://s3.example.test/rames/migration-other',
                'passphrase' => 'pass-2',
            ],
        ]);
    }

    /**
     * @param array<string,mixed> $doc
     */
    private function insertServer(string $id, int $ord, array $doc): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO "servers_servers" ("id", "ord", "data", "updated_at", "name", "kind", "enabled") '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $id,
            $ord,
            (string) json_encode($doc, JSON_UNESCAPED_SLASHES),
            '2020-01-01T00:00:00+00:00',
            (string) ($doc['name'] ?? $id),
            'agent',
            1,
        ]);
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    private function serverDocs(): array
    {
        $out = [];
        $rows = $this->pdo->query('SELECT "id", "data" FROM "servers_servers"')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $out[(string) $row['id']] = json_decode((string) $row['data'], true);
        }

        return $out;
    }

    /**
     * @return array<int,string>
     */
    private function tables(): array
    {
        $rows = $this->pdo->query(
            'SELECT "name" FROM "sqlite_master" WHERE "type" = \'table\' ORDER BY "name"'
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $row): string => (string) $row['name'], $rows);
    }

    /**
     * @return array<int,string>
     */
    private function columns(string $table): array
    {
        $rows = $this->pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $row): string => (string) $row['name'], $rows);
    }
}
