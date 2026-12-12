<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Deploy\AgentDeployer;

/**
 * Sisi migrasi untuk server **`kind=agent`** — semua operasi dikirim sebagai
 * job agent (`stop`/`start`/`deploy`/`teardown`/`migration_push`/
 * `migration_pull`) dan dieksekusi di server itu.
 *
 * Control plane tidak pernah menjalankan restic pada volume/berkas server agent,
 * dan payload job tidak membawa kredensial: agent memakai env & berkas
 * passphrase miliknya sendiri.
 */
final class AgentMigrationSide implements MigrationSide
{
    public function __construct(private readonly AgentDeployer $agent)
    {
    }

    public function stop(array $app): void
    {
        $this->agent->stop($app);
    }

    public function start(array $app): void
    {
        $this->agent->start($app);
    }

    public function deploy(array $app, callable $logger): array
    {
        return $this->agent->deploy($app, $logger);
    }

    public function teardown(array $app): void
    {
        $this->agent->teardown($app);
    }

    public function removeVhost(array $app): void
    {
        $this->agent->removeNginxConfig($app);
    }

    public function pushData(array $app, string $migrationId, bool $includeFiles, callable $logger, bool $includeVolumes = true, bool $includeAppDir = false): array
    {
        $result = $this->agent->migrationPush($app, $migrationId, $includeFiles, $logger, $includeVolumes, $includeAppDir);

        return [
            'volumes' => is_array($result['volumes'] ?? null) ? $result['volumes'] : [],
            'files' => is_array($result['files'] ?? null) ? $result['files'] : [],
        ];
    }

    public function pullData(array $app, string $migrationId, bool $includeFiles, callable $logger, bool $includeVolumes = true, bool $includeAppDir = false): array
    {
        $result = $this->agent->migrationPull($app, $migrationId, $includeFiles, $logger, $includeVolumes, $includeAppDir);

        return [
            'volumes' => is_array($result['volumes'] ?? null) ? $result['volumes'] : [],
            'files' => is_array($result['files'] ?? null) ? $result['files'] : [],
        ];
    }

    public function state(array $app): array
    {
        return $this->agent->appState($app);
    }
}
