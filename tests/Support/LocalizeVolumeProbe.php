<?php
declare(strict_types=1);

namespace Tests\Support;

/**
 * Probe `MigrationVolumes` untuk uji subproses worker `migration_push/pull`.
 *
 * Dipasang lewat env `RAMES_MIGRATION_VOLUMES_CLASS` (seam worker). Setiap
 * pemanggilan dicatat ke berkas `RAMES_MIGRATION_PROBE_FILE` sehingga test dapat
 * membuktikan `include_volumes=false` tidak menyentuh named volume sama sekali.
 */
final class LocalizeVolumeProbe
{
    public function __construct(
        private $a = null,
        private $b = null,
        private $c = null,
        private $d = null,
        private $e = null,
    ) {
    }

    /** @return array<int,array<string,mixed>> */
    public function push(array $app, string $migrationId): array
    {
        $this->note('volumes:push:' . $migrationId);

        return [];
    }

    /** @return array<int,array<string,mixed>> */
    public function pull(array $app, string $migrationId): array
    {
        $this->note('volumes:pull:' . $migrationId);

        return [];
    }

    private function note(string $line): void
    {
        $path = (string) getenv('RAMES_MIGRATION_PROBE_FILE');
        if ($path !== '') {
            @file_put_contents($path, $line . "\n", FILE_APPEND);
        }
    }
}
