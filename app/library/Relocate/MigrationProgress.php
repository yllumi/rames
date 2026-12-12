<?php
declare(strict_types=1);

namespace app\library\Relocate;

use Closure;

/**
 * Progres migrasi satu app: langkah pada rekaman (`steps`), potret snapshot
 * data, baris log migrasi, dan penerusan ke logger pemanggil (CLI/launcher).
 *
 * Semua penulisan memakai {@see MigrationLog} yang disuntikkan sehingga
 * rekaman tetap satu sumber. `logLine()` **tidak** menulis apa pun — dipakai
 * dry-run yang tidak boleh meninggalkan rekaman. Tanpa state lintas pemakaian
 * dan tanpa secret (hanya stage, pesan, dan id migrasi).
 */
final class MigrationProgress
{
    private readonly ?MigrationLog $log;

    /** @var Closure(string,string):void|null */
    private readonly ?Closure $logger;

    /**
     * @param MigrationLog|null $log    rekaman migrasi; null = direktori bawaan
     * @param callable|null     $logger `fn(string $stage, string $message): void`
     */
    public function __construct(?MigrationLog $log = null, ?callable $logger = null)
    {
        $this->log = $log;
        $this->logger = $logger !== null ? Closure::fromCallable($logger) : null;
    }

    /**
     * Tulis potret data (volume + berkas) ke rekaman migrasi.
     *
     * @param array<string,mixed> $snapshots
     */
    public function recordSnapshots(string $migrationId, array $snapshots): void
    {
        $this->log()->update($migrationId, static function (array &$row) use ($snapshots): void {
            $row['snapshots'] = $snapshots;
        });
    }

    /** Catat satu langkah pada rekaman + progres. */
    public function step(string $migrationId, string $stage, string $message): void
    {
        $this->log()->update($migrationId, static function (array &$row) use ($stage, $message): void {
            $row['steps'][] = ['at' => date('c'), 'stage' => $stage, 'message' => $message];
        });
        $this->progress($migrationId, $stage, $message);
    }

    /** Callback logger untuk job agent (meneruskan baris log ke log migrasi). */
    public function progressLogger(string $migrationId): callable
    {
        return function (string $stage, string $message) use ($migrationId): void {
            $this->progress($migrationId, $stage, $message);
        };
    }

    /** Tulis progres ke berkas log migrasi + teruskan ke logger pemanggil. */
    public function progress(string $migrationId, string $stage, string $message): void
    {
        $this->log()->append($migrationId, $stage, $message);
        $this->logLine($migrationId, $stage, $message);
    }

    /** Logger pemanggil saja (dipakai dry-run yang tidak boleh menulis apa pun). */
    public function logLine(string $migrationId, string $stage, string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($stage, $message);
        }
    }

    /** Pesan galat ringkas satu baris (tanpa newline). */
    public function errorText(\Throwable $e): string
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));

        return $message !== '' ? $message : 'galat tanpa pesan';
    }

    private function log(): MigrationLog
    {
        return $this->log ?? new MigrationLog();
    }
}
