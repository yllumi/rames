<?php
declare(strict_types=1);

namespace app\bootstrap;

use app\library\Errors\ErrorReporter;
use ErrorException;
use Throwable;
use Webman\Bootstrap;
use Workerman\Worker;

/**
 * Bootstrap pencatat **fatal error** (OOM, parse/compile error, dsb.) ke
 * "Rekam Error" lewat `ErrorReporter::reportServer()`.
 *
 * `app\exception\Handler` hanya melihat `Throwable` yang dilempar di dalam
 * request; `E_ERROR` (mis. kehabisan memori) menghentikan worker tanpa
 * melewati handler — tidak ada entri di Error Log dan Nginx melaporkan 502.
 * Shutdown function di sini menutup celah itu: hanya tipe fatal yang dilaporkan
 * (peringatan/non-fatal diabaikan, exception request tetap milik Handler, jadi
 * tidak ada double-report).
 *
 * Cadangan memori kecil dilepas di awal shutdown supaya `ErrorReporter` punya
 * ruang bernapas saat shutdown terjadi karena `memory_limit` habis.
 *
 * Stateless per-request: pendaftaran shutdown hanya sekali per proses worker.
 */
final class FatalErrorReporter implements Bootstrap
{
    /** Tipe error yang menghentikan eksekusi (layak dilaporkan di shutdown). */
    private const FATAL_TYPES = E_ERROR
        | E_PARSE
        | E_CORE_ERROR
        | E_COMPILE_ERROR
        | E_USER_ERROR;

    /** Ukuran cadangan memori yang dilepas saat shutdown (byte). */
    private const MEMORY_RESERVE_BYTES = 524288; // 512 KiB

    /** Shutdown handler hanya didaftarkan sekali per proses worker. */
    private static bool $registered = false;

    /** Cadangan memori proses; dikosongkan di awal shutdown. */
    private static ?string $memoryReserve = null;

    public static function start(?Worker $worker): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        self::$memoryReserve = str_repeat('x', self::MEMORY_RESERVE_BYTES);

        register_shutdown_function(static function (): void {
            // Lepas cadangan lebih dulu: shutdown fatal biasanya karena OOM,
            // dan ErrorReporter butuh memori untuk menulis event.
            self::$memoryReserve = null;

            self::recordFatalError(error_get_last());
        });
    }

    /**
     * Catat satu error fatal ke "Rekam Error". **Tidak pernah melempar**.
     *
     * Publik & dapat disuntik error/reporter agar dapat diuji tanpa memicu
     * fatal error nyata.
     *
     * @param array<string,mixed>|null $error    hasil `error_get_last()`
     * @param ErrorReporter|null       $reporter seam uji
     * @return bool true bila error fatal dicatat, false bila diabaikan
     */
    public static function recordFatalError(?array $error = null, ?ErrorReporter $reporter = null): bool
    {
        try {
            if ($error === null) {
                $error = error_get_last();
            }
            if (!is_array($error)) {
                return false;
            }

            $type = (int) ($error['type'] ?? 0);
            if (($type & self::FATAL_TYPES) === 0) {
                return false;
            }

            // Agent tidak punya UI `/errors` dan database-nya bisa berbeda.
            if ((string) config('deploy.mode', '') === 'agent') {
                return false;
            }

            $message = trim((string) ($error['message'] ?? ''));
            $file = (string) ($error['file'] ?? '');
            $line = (int) ($error['line'] ?? 0);

            $exception = new ErrorException('Fatal error: ' . $message, 0, $type, $file, $line);
            ($reporter ?? new ErrorReporter())->reportServer($exception);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
