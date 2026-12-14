<?php
declare(strict_types=1);

namespace app\library\Storage;

/**
 * Konfigurasi repo restic **migrasi global** (satu repo untuk semua server
 * agent) — store logis `restic_migration` (tabel fisik
 * `restic_migration_settings`) di basis data SQLite.
 *
 * Hanya ada satu dokumen, ber-id {@see self::DOC_ID}. Nilai rahasia
 * (`secret_access_key`, `passphrase`) tidak pernah dicetak ke log/UI;
 * ringkasan publik dibuat lewat `MigrationResticConfig::publicView()`.
 *
 * Path dapat di-override lewat `$filePath` (berkas .sqlite) agar tes memakai
 * direktori temp (pola {@see BrandingStore}/{@see ServerStore}).
 */
final class MigrationResticStore
{
    /** Id dokumen tunggal konfigurasi repo migrasi global. */
    public const DOC_ID = 'migration';

    private const FIELDS = [
        'repository',
        'region',
        'access_key_id',
        'secret_access_key',
        'passphrase',
    ];

    private SqliteStore $store;

    /**
     * @param string|null $filePath berkas .sqlite; null = `config('deploy.sqlite_file')`
     */
    public function __construct(?string $filePath = null)
    {
        $this->store = new SqliteStore(
            'restic_migration',
            SchemaMigrations::storeDefinitions()['restic_migration'],
            $filePath
        );
    }

    /**
     * Path berkas basis data .sqlite.
     */
    public function path(): string
    {
        return $this->store->path();
    }

    /**
     * Konfigurasi tersimpan (`null` bila belum ada / kosong).
     *
     * @return array{repository:string,region:string,access_key_id:string,secret_access_key:string,passphrase:string,updated_at:string,synced_at:string,sync_error:string}|null
     */
    public function get(): ?array
    {
        foreach ($this->store->read() as $row) {
            if (!is_array($row) || (string) ($row['id'] ?? '') !== self::DOC_ID) {
                continue;
            }
            $doc = self::normalizeDoc($row);
            if ($doc['repository'] === '' && $doc['access_key_id'] === ''
                && $doc['secret_access_key'] === '' && $doc['passphrase'] === ''
            ) {
                return null;
            }

            return $doc;
        }

        return null;
    }

    /**
     * Upsert dokumen konfigurasi global (id `migration`).
     *
     * Konfigurasi diharapkan sudah dinormalisasi pemanggil
     * (`ServerResticConfig::merge()` / `MigrationResticConfig::normalize()`).
     * Jejak sinkronisasi lama (`synced_at`/`sync_error`) dipertahankan sampai
     * pemanggil berikutnya memanggil {@see self::recordApply()}.
     *
     * @param array<string,mixed> $config
     * @return array{repository:string,region:string,access_key_id:string,secret_access_key:string,passphrase:string,updated_at:string,synced_at:string,sync_error:string}
     */
    public function save(array $config): array
    {
        $existing = null;
        foreach ($this->store->read() as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === self::DOC_ID) {
                $existing = $row;
                break;
            }
        }

        $doc = ['id' => self::DOC_ID];
        foreach (self::FIELDS as $field) {
            $value = $config[$field] ?? '';
            $doc[$field] = is_scalar($value) ? trim((string) $value) : '';
        }
        $doc['updated_at'] = date('c');
        $doc['synced_at'] = is_scalar($existing['synced_at'] ?? null)
            ? trim((string) $existing['synced_at'])
            : '';
        $doc['sync_error'] = is_scalar($existing['sync_error'] ?? null)
            ? (string) $existing['sync_error']
            : '';

        $this->store->update(function (array &$data) use ($doc): void {
            foreach ($data as $index => $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') === self::DOC_ID) {
                    $data[$index] = $doc;
                    return;
                }
            }
            $data[] = $doc;
        });

        return self::normalizeDoc($doc);
    }

    /**
     * Catat hasil penerapan konfigurasi global ke server agent.
     */
    public function recordApply(string $warning = ''): void
    {
        $this->store->update(static function (array &$data) use ($warning): void {
            foreach ($data as $index => $row) {
                if (!is_array($row) || (string) ($row['id'] ?? '') !== self::DOC_ID) {
                    continue;
                }
                $row['synced_at'] = date('c');
                $row['sync_error'] = $warning;
                $data[$index] = $row;
                return;
            }
        });
    }

    /**
     * Hapus dokumen konfigurasi global. Idempoten.
     */
    public function reset(): void
    {
        $this->store->update(static function (array &$data): void {
            $data = array_values(array_filter(
                $data,
                static fn ($row): bool => !is_array($row) || (string) ($row['id'] ?? '') !== self::DOC_ID
            ));
        });
    }

    /**
     * @param array<string,mixed> $row
     * @return array{repository:string,region:string,access_key_id:string,secret_access_key:string,passphrase:string,updated_at:string,synced_at:string,sync_error:string}
     */
    private static function normalizeDoc(array $row): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            $value = $row[$field] ?? '';
            $out[$field] = is_scalar($value) ? trim((string) $value) : '';
        }
        $out['updated_at'] = is_scalar($row['updated_at'] ?? null) ? trim((string) $row['updated_at']) : '';
        $out['synced_at'] = is_scalar($row['synced_at'] ?? null) ? trim((string) $row['synced_at']) : '';
        $out['sync_error'] = is_scalar($row['sync_error'] ?? null) ? (string) $row['sync_error'] : '';

        return $out;
    }
}
