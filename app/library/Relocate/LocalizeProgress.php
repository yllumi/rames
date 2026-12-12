<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Storage\JsonStore;
use Closure;
use RuntimeException;

/**
 * Rekaman + progres satu run localize (`<runId>.json` dan `<runId>.log`) serta
 * penyiapan direktori app lokal.
 *
 * Seluruh I/O bersifat best-effort: kegagalan menulis rekaman/log **tidak**
 * boleh menggagalkan localize yang sudah berjalan. Instance hidup per run —
 * direktori rekaman dan logger disuntik lewat konstruktor, tanpa state lintas
 * pemakaian.
 *
 * Hasil ekstraksi dari {@see LocalizeService} (deprecated) tanpa perubahan
 * perilaku, urutan efek samping, maupun pesan.
 *
 * @internal
 */
final class LocalizeProgress
{
    private readonly string $recordDir;

    /** @var Closure(string,string):void|null */
    private readonly ?Closure $logger;

    /**
     * @param string       $recordDir direktori rekaman (sudah divalidasi pemanggil)
     * @param Closure|null $logger    `fn(string $stage, string $message): void`
     */
    public function __construct(string $recordDir, ?Closure $logger = null)
    {
        $this->recordDir = $recordDir;
        $this->logger = $logger;
    }

    /**
     * Tulis rekaman run (JSON atomik). Best-effort: kegagalan menulis rekaman
     * tidak boleh menggagalkan localize yang sudah berjalan.
     *
     * @param array<string,mixed> $record
     */
    public function writeRecord(string $runId, array $record): void
    {
        try {
            if (!is_dir($this->recordDir) && !@mkdir($this->recordDir, 0775, true) && !is_dir($this->recordDir)) {
                return;
            }
            (new JsonStore($this->recordDir . '/' . $runId . '.json'))->write($record);
        } catch (\Throwable) {
            // rekaman bersifat best-effort
        }
    }

    /**
     * Catat satu langkah: tambahkan ke rekaman, tulis rekaman, lalu progres.
     *
     * @param array<string,mixed> $record
     */
    public function step(string $runId, string $stage, string $message, array &$record): void
    {
        $record['steps'][] = ['at' => date('c'), 'stage' => $stage, 'message' => $message];
        $this->writeRecord($runId, $record);
        $this->progress($runId, $stage, $message);
    }

    /** Callback logger untuk job agent (meneruskan baris log ke log run). */
    public function progressLogger(string $runId): callable
    {
        return function (string $stage, string $message) use ($runId): void {
            $this->progress($runId, $stage, $message);
        };
    }

    /** Tulis progres ke berkas log run + teruskan ke logger pemanggil. */
    public function progress(string $runId, string $stage, string $message): void
    {
        try {
            if (is_dir($this->recordDir) || @mkdir($this->recordDir, 0775, true) || is_dir($this->recordDir)) {
                $line = trim(str_replace(["\r\n", "\r"], ' ', $stage . ' ' . $message));
                @file_put_contents(
                    $this->recordDir . '/' . $runId . '.log',
                    '[' . date('c') . '] ' . $line . PHP_EOL,
                    FILE_APPEND | LOCK_EX
                );
            }
        } catch (\Throwable) {
            // log bersifat best-effort
        }

        $this->logLine($stage, $message);
    }

    /** Logger pemanggil saja (tanpa I/O). */
    public function logLine(string $stage, string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($stage, $message);
        }
    }

    /**
     * Pastikan direktori app lokal ada (tidak menghapus apa pun bila sudah ada).
     *
     * @throws RuntimeException direktori tidak bisa dibuat
     */
    public function ensureDir(string $dir): void
    {
        if ($dir === '' || $dir === '/') {
            throw new RuntimeException('Direktori app lokal tidak sah.');
        }
        if (is_dir($dir)) {
            return;
        }
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Tidak bisa membuat direktori app lokal: ' . $dir . '.');
        }
    }
}
