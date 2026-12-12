<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentAppProjection;
use app\library\Deploy\AppDirectory;
use app\library\Deploy\ComposeSource;
use app\library\Docker\AppContainers;
use app\library\Docker\DockerClient;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;

/**
 * Perpindahan scope `local` + rollback `localize`: snapshot state, switch
 * `server_id`, hapus container lokal, tarik state lokal, dan guard app sibuk.
 *
 * **Rollback** hanya dijalankan bila `server_id` sudah dipindahkan:
 *  - gagal sebelum switch ⇒ penanganan ada di {@see LocalizeService} (app
 *    di-`start` lagi di agent, tidak ada perubahan record);
 *  - gagal setelah switch ⇒ record dikembalikan + state lama dipulihkan,
 *    container lokal dihapus (tanpa volume), agent di-deploy ulang (`deploy`)
 *    lalu di-`start`, dan state agent ditarik kembali. Direktori app lokal
 *    **tidak** dihapus: pada host yang sama path itu kemungkinan besar berisi
 *    data bind milik app agent (menghapusnya justru kehilangan data; volume juga
 *    tidak pernah disentuh).
 *
 * Tidak ada state lintas-pemakaian: store/Engine/progres disuntik lewat
 * konstruktor dan seluruh pembacaan dilakukan per panggilan.
 *
 * Hasil ekstraksi dari {@see LocalizeService} (deprecated) tanpa perubahan
 * perilaku, urutan efek samping, maupun pesan.
 *
 * @internal
 */
final class LocalizeRollback
{
    /** Stage app selama apply (`stage=localizing`) — satu sumber nilai di {@see LocalizeService::STAGE}. */
    private const STAGE = LocalizeService::STAGE;

    /** Stage penanda rollback yang belum berhasil menarik state agent. */
    private const STAGE_ROLLBACK = LocalizeService::STAGE_ROLLBACK;

    /**
     * Field state yang dipulihkan saat rollback. `host_ports` ditangani
     * terpisah (snapshot + unset lalu tulis ulang) — sama dengan
     * `MigrationAppState::STATE_FIELDS`.
     */
    private const STATE_FIELDS = [
        'status',
        'stage',
        'message',
        'error',
        'containers',
        'deploy_history',
        'ssl_status',
        'ssl_stage',
        'ssl_message',
        'ssl_error',
        'ssl_expires_at',
        'custom_ssl_status',
        'custom_ssl_stage',
        'custom_ssl_message',
        'custom_ssl_error',
        'custom_ssl_expires_at',
    ];

    private readonly ?AppStore $apps;

    private readonly ?DockerClient $docker;

    private readonly LocalizeProgress $progress;

    /**
     * @param AppStore|null        $apps     store app control plane (seam uji)
     * @param DockerClient|null    $docker   Engine **host ini** (seam uji)
     * @param LocalizeProgress     $progress rekaman/progres run yang sama
     */
    public function __construct(?AppStore $apps, ?DockerClient $docker, LocalizeProgress $progress)
    {
        $this->apps = $apps;
        $this->docker = $docker;
        $this->progress = $progress;
    }

    /**
     * Rollback setelah `server_id` dipindahkan: kembalikan record, hapus container
     * lokal (tanpa volume), deploy ulang + start di agent, tarik state agent.
     *
     * Direktori app lokal **tidak dihapus** (pada host yang sama path itu bisa
     * berisi data bind app agent — menghapusnya kehilangan data; volume juga
     * tidak pernah disentuh).
     *
     * @param array<string,mixed> $previous snapshot state sebelum switch
     * @return array<int,string> warning tambahan
     */
    public function rollback(
        string $appId,
        string $serverId,
        string $name,
        array $previous,
        MigrationSide $agentSide,
        string $runId,
    ): array {
        $warnings = [];
        $this->progress->progress($runId, 'rollback', 'Rollback: mengembalikan app ke server ' . $serverId . ' ...');

        $reverted = $this->apps()->update($appId, static function (array &$row) use ($serverId, $previous): void {
            $row['server_id'] = $serverId;
            foreach (self::STATE_FIELDS as $field) {
                unset($row[$field]);
            }
            unset($row['host_ports']);
            foreach ($previous as $field => $value) {
                $row[$field] = $value;
            }
            $row['stage'] = self::STAGE_ROLLBACK;
            $row['message'] = 'Rollback localize: memulihkan app di server ' . $serverId . ' ...';
        });

        try {
            $this->removeLocalContainers($name);
        } catch (\Throwable $e) {
            $warnings[] = 'Container lokal tidak bisa dibersihkan otomatis: ' . RelocationSupport::errorText($e);
        }

        try {
            $this->progress->progress($runId, 'rollback', 'Deploy ulang app di server agent ...');
            $patch = $agentSide->deploy($reverted, $this->progress->progressLogger($runId));
            $reverted = $this->applyState($appId, $reverted, $patch);
        } catch (\Throwable $e) {
            $warnings[] = 'Deploy ulang di server agent gagal: ' . RelocationSupport::errorText($e);
        }

        try {
            $agentSide->start($reverted);
        } catch (\Throwable $e) {
            $warnings[] = 'App agent gagal dijalankan kembali: ' . RelocationSupport::errorText($e);
        }

        try {
            $doc = $agentSide->state($reverted);
            if ($doc !== []) {
                $reverted = $this->applyState($appId, $reverted, $doc);
            }
        } catch (\Throwable $e) {
            $warnings[] = 'State app agent belum tersalin setelah rollback: ' . RelocationSupport::errorText($e);
            $this->apps()->update($appId, static function (array &$row): void {
                $row['status'] = 'unknown';
                $row['stage'] = self::STAGE_ROLLBACK;
            });
        }

        return $warnings;
    }

    /**
     * Pindahkan `server_id` ke `local` + reset state turunan (atomik). Metadata
     * (`subdomain`, `custom_domain(s)`, `primary_*`, `container_prefix`, SSL,
     * `limits`, `env`, `repo_url`) **tidak disentuh**.
     *
     * @return array<string,mixed> dokumen app setelah switch
     */
    public function switchToLocal(string $appId, string $runId): array
    {
        return $this->apps()->update($appId, static function (array &$row) use ($runId): void {
            $row['server_id'] = ServerStore::LOCAL_ID;
            $row['status'] = 'unknown';
            $row['stage'] = self::STAGE;
            $row['message'] = 'Lokalisasi app berjalan (localize ' . $runId . ') — downtime terjadwal.';
            $row['error'] = null;
            $row['containers'] = [];
            unset($row['host_ports']);
        });
    }

    /**
     * Hapus container project di Engine lokal — **tanpa** volume/network.
     *
     * @throws \RuntimeException Engine gagal dibaca/ditulis
     */
    public function removeLocalContainers(string $project): void
    {
        foreach ($this->docker()->listContainersForProject($project) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['Id'] ?? ''));
            if ($id === '') {
                continue;
            }
            if (strtolower(trim((string) ($row['State'] ?? ''))) === 'running') {
                $this->docker()->stopContainer($id);
            }
            $this->docker()->removeContainer($id, true, false);
        }
    }

    /**
     * State lokal app dari Engine (`containers`, `status` running/stopped,
     * `host_ports` dari port terpublish hanya bila metadata kosong) — sumber yang
     * sama dengan `ReconcileService` jalur lokal.
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     */
    public function localState(string $project, array $app): array
    {
        $containers = AppContainers::fromEngineRows($this->docker()->listContainersForProject($project));

        $running = false;
        foreach ($containers as $container) {
            if (strtolower(trim((string) ($container['status'] ?? ''))) === 'running') {
                $running = true;
                break;
            }
        }

        $state = [
            'status' => $running ? 'running' : 'stopped',
            'stage' => '',
            'message' => $running ? 'Container app berjalan di server lokal.' : 'Container app tidak berjalan.',
            'error' => null,
            'containers' => $containers,
        ];

        if (!is_array($app['host_ports'] ?? null) || $app['host_ports'] === []) {
            $derived = LocalizePorts::hostPortsFromContainers($containers);
            if ($derived !== []) {
                $state['host_ports'] = $derived;
            }
        }

        return $state;
    }

    /**
     * Terapkan sebagian dokumen state ke store (field eksekusi + `host_ports`).
     * Field metadata control plane (env/subdomain/SSL/…) tidak pernah ditimpa.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    public function applyState(string $appId, array $app, array $patch): array
    {
        $fields = array_merge(AgentAppProjection::EXECUTION, ['host_ports']);
        $changes = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $patch)) {
                $changes[$field] = $patch[$field];
            }
        }
        if ($changes === []) {
            return $app;
        }

        return $this->apps()->update($appId, static function (array &$row) use ($changes): void {
            foreach ($changes as $field => $value) {
                $row[$field] = $value;
            }
        });
    }

    /**
     * Snapshot field state (untuk rollback).
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     */
    public function stateSnapshot(array $app): array
    {
        $snapshot = [];
        foreach (self::STATE_FIELDS as $field) {
            if (array_key_exists($field, $app)) {
                $snapshot[$field] = $app[$field];
            }
        }
        if (array_key_exists('host_ports', $app)) {
            $snapshot['host_ports'] = $app['host_ports'];
        }

        return $snapshot;
    }

    /**
     * Alasan app **tidak boleh** disentuh saat ini (`null` = boleh). Murni.
     *
     * @param array<string,mixed> $app
     */
    private static function busyReason(array $app): ?string
    {
        $status = strtolower(trim((string) (is_scalar($app['status'] ?? null) ? $app['status'] : '')));
        $stage = strtolower(trim((string) (is_scalar($app['stage'] ?? null) ? $app['stage'] : '')));

        if ($status === 'deploying') {
            return 'App sedang deploying — tunggu sampai deploy selesai sebelum localize.';
        }
        if ($stage === 'migration') {
            return 'App sedang dimigrasikan (stage=migration) — localize tidak boleh berjalan bersamaan.';
        }
        if ($stage === self::STAGE) {
            return 'App sedang dilokalkan (stage=localizing) — localize lain tidak boleh berjalan bersamaan.';
        }

        return null;
    }

    /**
     * @param array<string,mixed> $app
     * @throws MigrationBusyException
     */
    public function assertNotBusy(array $app): void
    {
        $reason = self::busyReason($app);
        if ($reason !== null) {
            throw new MigrationBusyException($reason);
        }
    }

    /**
     * Prasyarat app sebelum efek samping: milik server yang diminta, origin
     * managed, dan tidak sibuk.
     *
     * @param array<string,mixed> $app
     */
    public function rejectReason(array $app, string $serverId): ?string
    {
        $current = AppStore::serverIdOf($app);
        if ($current !== $serverId) {
            return 'App bukan milik server "' . $serverId . '" (server_id=' . $current . ').';
        }

        if (AppDirectory::isFolder($app)) {
            return 'App mode folder project (origin=folder) memakai folder milik host ini — tidak bisa dilokalkan.';
        }

        if (ComposeSource::isImported($app)) {
            return 'App hasil impor project compose eksternal (origin=imported) tidak dikelola Rames — '
                . 'tidak bisa dilokalkan.';
        }

        return self::busyReason($app);
    }

    private function apps(): AppStore
    {
        return $this->apps ?? new AppStore();
    }

    private function docker(): DockerClient
    {
        return $this->docker ?? new DockerClient((string) config('deploy.docker_socket', '/var/run/docker.sock'), 30);
    }
}
