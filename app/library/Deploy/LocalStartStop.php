<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Docker\DockerClient;

/**
 * Stop/start container app impor lewat Docker Engine API.
 *
 * App impor dikelola di terminal proyek aslinya (lihat {@see ImportedApp}):
 * Rames tidak menjalankan compose untuk app seperti ini, cukup stop/start
 * container yang sudah ada. Tanpa state lintas-pemakaian.
 */
final class LocalStartStop
{
    public function __construct(private readonly DockerClient $dockerClient)
    {
    }

    /**
     * Hentikan container project impor yang sedang berjalan (Engine API).
     * Container yang tidak `running` dilewati.
     *
     * Container sekali-jalan (`com.docker.compose.oneoff` = True/true) juga
     * dilewati: itu hasil `docker compose run` milik user, bukan service project.
     */
    public function stopImportedContainers(string $project): void
    {
        foreach ($this->dockerClient->listContainersForProject($project) as $container) {
            if (!is_array($container) || self::isOneOffContainer($container)) {
                continue;
            }
            if (strtolower((string) ($container['State'] ?? '')) !== 'running') {
                continue;
            }
            $id = $this->containerRef($container);
            if ($id !== '') {
                $this->dockerClient->stopContainer($id);
            }
        }
    }

    /**
     * Nyalakan seluruh container project impor (Engine API) — termasuk yang
     * sebelumnya berhenti. Container yang sudah berjalan tidak bermasalah
     * (Engine membalas 304, dianggap sukses oleh `startContainer()`).
     *
     * Container sekali-jalan dilewati (lihat `stopImportedContainers()`).
     */
    public function startImportedContainers(string $project): void
    {
        foreach ($this->dockerClient->listContainersForProject($project) as $container) {
            if (!is_array($container) || self::isOneOffContainer($container)) {
                continue;
            }
            $id = $this->containerRef($container);
            if ($id !== '') {
                $this->dockerClient->startContainer($id);
            }
        }
    }

    /**
     * Container hasil `docker compose run` (sekali-jalan) — tidak ikut stop/start.
     * Docker menulis label sebagai string `True`; terima juga `true` (defensif).
     */
    private static function isOneOffContainer(array $container): bool
    {
        $labels = is_array($container['Labels'] ?? null) ? $container['Labels'] : [];
        $value = strtolower(trim((string) ($labels['com.docker.compose.oneoff'] ?? '')));

        return $value === 'true';
    }

    /**
     * Id container dari baris Engine; fallback ke nama container (Engine API
     * menerima id maupun nama).
     */
    private function containerRef(array $container): string
    {
        $id = trim((string) ($container['Id'] ?? ''));
        if ($id !== '') {
            return $id;
        }

        $names = $container['Names'] ?? [];
        $first = is_array($names) ? ($names[0] ?? '') : '';

        return trim((string) $first, '/');
    }
}
