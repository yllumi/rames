<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Storage\JsonStore;
use InvalidArgumentException;

/**
 * Log + rekaman satu migrasi app (`runtime/relocate/migrations/<id>.log|.json`).
 *
 * Pola yang sama dengan `DeployLog`: berkas log ditulis append (satu baris per
 * langkah, `[waktu] [stage] pesan`), dibaca UI/CLI bila perlu. Rekaman
 * `<id>.json` ditulis lewat {@see JsonStore} (atomik + `flock`) berisi status,
 * dari/ke server, timestamp, dan ringkasan snapshot.
 *
 * **Tanpa secret**: record tidak pernah memuat passphrase, token agent, nilai
 * env app, atau isi snapshot. Path yang boleh muncul hanyalah path bundle-relatif
 * app (bukan path host rahasia).
 */
final class MigrationLog
{
    private readonly string $dir;

    /**
     * @param string|null $dir direktori rekaman migrasi; null = `runtime/relocate/migrations`
     * @throws InvalidArgumentException path tidak sah
     */
    public function __construct(?string $dir = null)
    {
        $dir = trim((string) $dir);
        $this->dir = rtrim($dir !== '' ? $dir : runtime_path('relocate/migrations'), '/');
        if ($this->dir === '' || $this->dir === '/') {
            throw new InvalidArgumentException('Direktori log migrasi tidak sah.');
        }
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /**
     * @throws InvalidArgumentException id migrasi tidak sah
     */
    public function logPath(string $migrationId): string
    {
        return $this->dir . '/' . MigrationRepo::assertMigrationId($migrationId) . '.log';
    }

    /**
     * @throws InvalidArgumentException id migrasi tidak sah
     */
    public function recordPath(string $migrationId): string
    {
        return $this->dir . '/' . MigrationRepo::assertMigrationId($migrationId) . '.json';
    }

    /**
     * Tambahkan satu baris progres (append atomic + `LOCK_EX`).
     */
    public function append(string $migrationId, string $stage, string $message): void
    {
        $path = $this->logPath($migrationId);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return; // log bersifat best-effort — jangan menggagalkan migrasi
        }

        $line = trim(str_replace(["\r\n", "\r"], ' ', $stage . ' ' . $message));
        @file_put_contents($path, '[' . date('c') . '] ' . $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    /**
     * Tulis rekaman baru (status awal `running`).
     *
     * @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    public function create(array $record): array
    {
        $id = MigrationRepo::assertMigrationId((string) ($record['migration_id'] ?? $record['id'] ?? ''));
        $record['migration_id'] = $id;
        unset($record['id']);
        $record['updated_at'] = date('c');

        $this->store($id)->write($record);

        return $record;
    }

    /**
     * Update rekaman (mutator menerima record by reference).
     *
     * @param callable(array<string,mixed>&):void $mutator
     * @return array<string,mixed>
     */
    public function update(string $migrationId, callable $mutator): array
    {
        $migrationId = MigrationRepo::assertMigrationId($migrationId);
        $store = $this->store($migrationId);
        $record = $store->read();
        $mutator($record);
        $record['migration_id'] = $migrationId;
        $record['updated_at'] = date('c');
        $store->write($record);

        return $record;
    }

    /**
     * Rekaman migrasi (`[]` bila belum ada).
     *
     * @return array<string,mixed>
     */
    public function read(string $migrationId): array
    {
        return $this->store(MigrationRepo::assertMigrationId($migrationId))->read();
    }

    /**
     * Rekaman migrasi terbaru untuk satu app (`[]` bila belum ada).
     *
     * Dipakai UI detail app untuk melanjutkan polling setelah halaman dimuat
     * ulang; hanya berkas `.json` yang dibaca (bukan `.bak`) dan berkas rusak
     * diabaikan.
     *
     * @return array<string,mixed>
     */
    public function latestForApp(string $appId): array
    {
        $appId = trim($appId);
        if ($appId === '') {
            return [];
        }

        $files = glob($this->dir . '/*.json');
        if (!is_array($files) || $files === []) {
            return [];
        }

        usort($files, static function (string $a, string $b): int {
            return (int) @filemtime($b) <=> (int) @filemtime($a);
        });

        foreach ($files as $file) {
            $raw = @file_get_contents($file);
            if (!is_string($raw) || $raw === '') {
                continue;
            }
            $row = json_decode($raw, true);
            if (!is_array($row)) {
                continue;
            }
            if ((string) ($row['app_id'] ?? '') === $appId) {
                return $row;
            }
        }

        return [];
    }

    private function store(string $migrationId): JsonStore
    {
        return new JsonStore($this->recordPath($migrationId));
    }
}
