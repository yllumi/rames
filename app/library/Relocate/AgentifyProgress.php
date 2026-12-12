<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Storage\JsonStore;
use Closure;

/**
 * Rekaman + progres run agentify: `runtime/relocate/agentify/<run>.json`
 * (JSON atomik) dan `<run>.log` (baris per progres) + penerusan ke logger
 * pemanggil.
 *
 * Seluruh I/O bersifat **best-effort**: kegagalan menulis rekaman/log tidak
 * boleh menggagalkan agentify yang sudah berjalan. Tanpa state lintas
 * pemakaian; direktori rekaman + logger lewat konstruktor. Tanpa secret —
 * hanya stage, pesan, nama app/container/volume, dan nomor port.
 */
final class AgentifyProgress
{
    private readonly string $recordDir;

    /** @var Closure(string,string):void|null */
    private readonly ?Closure $logger;

    /**
     * @param string        $recordDir direktori rekaman (sudah dinormalisasi pemanggil)
     * @param callable|null $logger    `fn(string $stage, string $message): void`
     */
    public function __construct(string $recordDir, ?callable $logger = null)
    {
        $this->recordDir = $recordDir;
        $this->logger = $logger !== null ? Closure::fromCallable($logger) : null;
    }

    /**
     * Tulis rekaman run (JSON atomik). Best-effort: kegagalan menulis rekaman
     * tidak boleh menggagalkan agentify yang sudah berjalan.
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

    /** Tulis progres ke log run + teruskan ke logger pemanggil. */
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
}
