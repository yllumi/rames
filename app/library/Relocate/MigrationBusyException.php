<?php
declare(strict_types=1);

namespace app\library\Relocate;

use RuntimeException;

/**
 * Migrasi app ditolak karena app sedang diproses (status `deploying`, stage
 * `migration`, atau lock migrasi per app sudah dipegang proses lain).
 *
 * Exception khusus (bukan `RuntimeException` generik) supaya CLI/control plane
 * dapat membedakan **busy/sibuk** dari kegagalan migrasi nyata dan menampilkan
 * pesan actionable tanpa menebak.
 */
final class MigrationBusyException extends RuntimeException
{
}
