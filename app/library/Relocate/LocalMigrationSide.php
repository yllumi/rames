<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Deploy\DeployerFactory;
use app\library\Deploy\DeployerInterface;

/**
 * Sisi migrasi untuk **server lokal** (control plane) — memakai jalur yang
 * sudah ada: `DeployerInterface` (stop/start/deploy/teardown) dan service data
 * lokal (`MigrationVolumes`/`MigrationFiles`).
 *
 * Tidak ada Engine/HTTP baru di sini; seluruh eksekusi memakai library server
 * ini apa adanya.
 */
final class LocalMigrationSide implements MigrationSide
{
    private readonly ?DeployerInterface $deployer;

    private readonly ?MigrationVolumes $volumes;

    private readonly ?MigrationFiles $files;

    public function __construct(
        ?DeployerInterface $deployer = null,
        ?MigrationVolumes $volumes = null,
        ?MigrationFiles $files = null,
    ) {
        $this->deployer = $deployer;
        $this->volumes = $volumes;
        $this->files = $files;
    }

    public function stop(array $app): void
    {
        $this->deployer($app)->stop($app);
    }

    public function start(array $app): void
    {
        $this->deployer($app)->start($app);
    }

    public function deploy(array $app, callable $logger): array
    {
        return $this->deployer($app)->deploy($app, $logger);
    }

    public function teardown(array $app): void
    {
        $this->deployer($app)->teardown($app);
    }

    public function removeVhost(array $app): void
    {
        $this->deployer($app)->removeNginxConfig($app);
    }

    public function pushData(array $app, string $migrationId, bool $includeFiles, callable $logger, bool $includeVolumes = true, bool $includeAppDir = false): array
    {
        return [
            // `includeVolumes=false` (files-only, mis. `localize`) TIDAK boleh
            // menyentuh named volume sama sekali — volume lama tetap di tempatnya
            // dan dipakai project compose lokal yang namanya sama.
            'volumes' => $includeVolumes ? $this->volumes()->push($app, $migrationId) : [],
            'files' => $includeFiles
                ? $this->files()->push($app, $migrationId, $includeAppDir)
                : ['status' => 'skipped', 'paths' => [], 'snapshot' => null],
        ];
    }

    public function pullData(array $app, string $migrationId, bool $includeFiles, callable $logger, bool $includeVolumes = true, bool $includeAppDir = false): array
    {
        return [
            'volumes' => $includeVolumes ? $this->volumes()->pull($app, $migrationId) : [],
            'files' => $includeFiles
                ? $this->files()->pull($app, $migrationId, $includeAppDir)
                : ['status' => 'skipped', 'paths' => [], 'snapshot' => null],
        ];
    }

    public function state(array $app): array
    {
        // Server lokal: state eksekusi sudah berada di store control plane
        // (dikembalikan deploy()), jadi tidak ada sumber kedua yang perlu dibaca.
        return [];
    }

    /**
     * @param array<string,mixed> $app
     */
    private function deployer(array $app): DeployerInterface
    {
        return $this->deployer ?? DeployerFactory::createForApp($app);
    }

    private function volumes(): MigrationVolumes
    {
        return $this->volumes ?? new MigrationVolumes();
    }

    private function files(): MigrationFiles
    {
        return $this->files ?? new MigrationFiles();
    }
}
