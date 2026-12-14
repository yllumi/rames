<?php
declare(strict_types=1);

namespace Tests;

use app\library\Storage\MigrationResticStore;
use app\library\Storage\SqliteDatabase;
use PHPUnit\Framework\TestCase;
use Tests\Support\StoreDbFiles;

/**
 * Test {@see MigrationResticStore}: konfigurasi repo restic migrasi global
 * (satu dokumen `migration` pada tabel `restic_migration_settings`).
 *
 * Semua tes memakai berkas .sqlite temp — `database/rames.sqlite` nyata tidak
 * pernah disentuh.
 */
class MigrationResticStoreTest extends TestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rames-migration-restic-' . bin2hex(random_bytes(5)) . '.sqlite';
    }

    protected function tearDown(): void
    {
        SqliteDatabase::reset();
        StoreDbFiles::remove($this->file);
    }

    public function testGetReturnsNullWhenAbsentOrEmpty(): void
    {
        $store = new MigrationResticStore($this->file);
        self::assertSame($this->file, $store->path());
        self::assertNull($store->get());

        $store->save([]);
        self::assertNull($store->get(), 'dokumen tanpa isi dianggap konfigurasi kosong');
    }

    public function testSaveGetRecordApplyAndReset(): void
    {
        $store = new MigrationResticStore($this->file);

        $saved = $store->save([
            'repository' => 's3:https://s3.example.test/rames/migration',
            'region' => 'sg-sgp-1',
            'access_key_id' => 'AKIA-1',
            'secret_access_key' => 'secret-1',
            'passphrase' => 'pass-1',
        ]);

        self::assertSame('s3:https://s3.example.test/rames/migration', $saved['repository']);
        self::assertSame('secret-1', $saved['secret_access_key']);
        self::assertNotEmpty($saved['updated_at']);
        self::assertSame('', $saved['synced_at']);
        self::assertSame('', $saved['sync_error']);

        $read = $store->get();
        self::assertNotNull($read);
        self::assertSame([
            'repository', 'region', 'access_key_id', 'secret_access_key',
            'passphrase', 'updated_at', 'synced_at', 'sync_error',
        ], array_keys($read));
        self::assertSame('pass-1', $read['passphrase']);

        $store->recordApply('server-a: gagal');
        $applied = $store->get();
        self::assertNotNull($applied);
        self::assertNotEmpty($applied['synced_at']);
        self::assertSame('server-a: gagal', $applied['sync_error']);

        // Simpan ulang mempertahankan jejak sinkronisasi lama.
        $updated = $store->save([
            'repository' => 's3:https://s3.example.test/rames/migration-2',
            'region' => 'sg-sgp-1',
            'access_key_id' => 'AKIA-2',
            'secret_access_key' => 'secret-2',
            'passphrase' => 'pass-2',
        ]);
        self::assertSame('s3:https://s3.example.test/rames/migration-2', $updated['repository']);
        self::assertSame($applied['synced_at'], $updated['synced_at']);
        self::assertSame('server-a: gagal', $updated['sync_error']);

        $store->reset();
        self::assertNull($store->get());
        $store->reset(); // idempoten
        self::assertNull($store->get());
    }

    public function testRecordApplyWithoutDocumentIsNoop(): void
    {
        $store = new MigrationResticStore($this->file);
        $store->recordApply('tidak ada');
        self::assertNull($store->get());
    }
}
