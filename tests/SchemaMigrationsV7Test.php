<?php
declare(strict_types=1);

namespace Tests;

use app\library\Storage\SchemaMigrations;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\StoreDbFiles;

/**
 * Test migrasi skema v7: koleksi audit `notices` pada store `billing`
 * (notifikasi kredit tidak cukup, docs/SPECS.md §7.12).
 *
 * DB dibuat di path temp via PDO — `database/rames.sqlite` nyata tidak pernah
 * disentuh. Yang dikunci:
 *  - DB kosong → tabel `billing_notices` + indeks turunan ada, `user_version`
 *    = LATEST;
 *  - migrasi idempoten (dijalankan 2×, yang kedua 0);
 *  - DB v6 yang kehilangan tabel notices dipulihkan oleh migrasi 7;
 *  - tabel tanpa kolom rahasia (password/token/private key).
 */
class SchemaMigrationsV7Test extends TestCase
{
    private string $file = '';
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rames-schema-v7-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->pdo = new PDO('sqlite:' . $this->file);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    protected function tearDown(): void
    {
        StoreDbFiles::remove($this->file);
    }

    public function testMigrateFromEmptyDatabaseCreatesBillingNotices(): void
    {
        $this->assertSame(SchemaMigrations::LATEST, SchemaMigrations::migrate($this->pdo));
        $this->assertSame(SchemaMigrations::LATEST, (int) $this->pdo->query('PRAGMA user_version')->fetchColumn());

        $this->assertContains('billing_notices', $this->tables());

        $columns = $this->columns('billing_notices');
        foreach (['id', 'ord', 'data', 'updated_at', 'user_id', 'period', 'status'] as $column) {
            $this->assertContains($column, $columns, 'kolom wajib ada: ' . $column);
        }
        foreach (['password', 'token', 'private_key', 'passphrase', 'secret'] as $secret) {
            $this->assertNotContains($secret, $columns);
        }

        $indexes = $this->indexes('billing_notices');
        foreach (['idx_billing_notices_user_id', 'idx_billing_notices_period', 'idx_billing_notices_status'] as $index) {
            $this->assertContains($index, $indexes);
        }
    }

    public function testMigrationIsIdempotent(): void
    {
        $this->assertSame(SchemaMigrations::LATEST, SchemaMigrations::migrate($this->pdo));
        $this->assertSame(0, SchemaMigrations::migrate($this->pdo), 'panggilan kedua tidak menerapkan apa pun');

        $versions = array_map(
            'intval',
            $this->pdo->query('SELECT "version" FROM "schema_migrations" ORDER BY "version"')->fetchAll(PDO::FETCH_COLUMN)
        );
        $this->assertSame(range(1, SchemaMigrations::LATEST), $versions);

        $this->assertSame(1, (int) $this->pdo->query(
            'SELECT COUNT(*) FROM "sqlite_master" WHERE "type" = \'table\' AND "name" = \'billing_notices\''
        )->fetchColumn());
    }

    public function testMigrationSevenRecreatesNoticesWhenMissing(): void
    {
        SchemaMigrations::migrate($this->pdo);

        // Tiru DB v6 yang kehilangan tabel & catatan versi 7.
        $this->pdo->exec('DROP TABLE "billing_notices"');
        $this->pdo->exec('DELETE FROM "schema_migrations" WHERE "version" = 7');

        $this->assertSame(1, SchemaMigrations::migrate($this->pdo), 'hanya migrasi 7 yang tertunda');
        $this->assertContains('billing_notices', $this->tables());
        $this->assertContains('idx_billing_notices_status', $this->indexes('billing_notices'));
    }

    public function testNoticesCollectionIsRegistered(): void
    {
        $billing = SchemaMigrations::storeDefinitions()['billing'];
        $paths = array_column($billing, 'path');

        $this->assertContains('notices', $paths);
        $index = array_search('notices', $paths, true);
        $this->assertSame('billing_notices', SchemaMigrations::tableName('billing', $billing[$index]['table']));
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

    /**
     * @return array<int,string>
     */
    private function indexes(string $table): array
    {
        $rows = $this->pdo->query('PRAGMA index_list("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $row): string => (string) $row['name'], $rows);
    }
}
