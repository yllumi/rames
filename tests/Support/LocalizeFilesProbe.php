<?php
declare(strict_types=1);

namespace Tests\Support;

/**
 * Probe `MigrationFiles` untuk uji subproses worker `migration_push/pull`.
 * Dipasang lewat env `RAMES_MIGRATION_FILES_CLASS`.
 */
final class LocalizeFilesProbe
{
    public function __construct(
        private $a = null,
        private $b = null,
        private $c = null,
        private $d = null,
        private $e = null,
    ) {
    }

    /** @return array{status:string,paths:array<int,string>,snapshot:string} */
    public function push(array $app, string $migrationId): array
    {
        $this->note('files:push:' . $migrationId);

        return ['status' => 'ok', 'paths' => ['data'], 'snapshot' => '1a2b3c4d5e6f7890'];
    }

    /** @return array{status:string,paths:array<int,string>,snapshot:string} */
    public function pull(array $app, string $migrationId): array
    {
        $this->note('files:pull:' . $migrationId);

        return ['status' => 'ok', 'paths' => ['data'], 'snapshot' => '1a2b3c4d5e6f7890'];
    }

    private function note(string $line): void
    {
        $path = (string) getenv('RAMES_MIGRATION_PROBE_FILE');
        if ($path !== '') {
            @file_put_contents($path, $line . "\n", FILE_APPEND);
        }
    }
}
