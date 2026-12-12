<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Deploy\AgentDeployer;
use app\library\Docker\DockerClient;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use Closure;

/**
 * Efek samping **pemindahan** app ke server agent: switch `server_id`
 * (+reset state turunan), pembersihan container agent **tanpa volume**, dan
 * rollback ke scope lokal bila apply gagal setelah switch.
 *
 * Rollback mengembalikan record + metadata `compose_files` lama, membersihkan
 * container agent (volume dipertahankan), deploy ulang + start lokal, lalu
 * menarik state lokal; kegagalan tiap tahap menjadi warning (state app tidak
 * pernah ditinggalkan tanpa jejak). Tanpa state lintas-pemakaian; store, Engine,
 * factory deployer agent, factory teardown seam, dan rekaman progres lewat
 * konstruktor.
 */
final class AgentifyRollback
{
    private readonly AppStore $apps;

    /** @var Closure():DockerClient */
    private readonly Closure $docker;

    /** @var Closure(array<string,mixed>,array<string,mixed>,array<int,string>):void|null */
    private readonly ?Closure $agentTeardown;

    /** @var Closure(array<string,mixed>):AgentDeployer */
    private readonly Closure $agentFor;

    private readonly AgentifyProgress $progress;

    /**
     * @param AppStore      $apps          store app control plane
     * @param callable      $docker        `fn(): DockerClient` — Engine host ini
     * @param callable|null $agentTeardown pembersih container agent (seam uji):
     *                                     `fn(array $server, array $app, array $volumes): void`
     * @param callable      $agentFor      `fn(array $server): AgentDeployer`
     * @param AgentifyProgress $progress   rekaman/progres run
     */
    public function __construct(
        AppStore $apps,
        callable $docker,
        ?callable $agentTeardown,
        callable $agentFor,
        AgentifyProgress $progress,
    ) {
        $this->apps = $apps;
        $this->docker = Closure::fromCallable($docker);
        $this->agentTeardown = $agentTeardown !== null ? Closure::fromCallable($agentTeardown) : null;
        $this->agentFor = Closure::fromCallable($agentFor);
        $this->progress = $progress;
    }

    /**
     * Rollback setelah `server_id` dipindahkan: kembalikan record + metadata
     * lama, bersihkan container agent **tanpa volume**, deploy + start lokal,
     * lalu tarik state lokal.
     *
     * @param array<string,mixed>    $previous            snapshot state sebelum switch
     * @param array<int,string>|null $previousComposeFiles daftar compose_files lama
     * @param array<int,string>      $proofVolumes        volume project (fallback bukti)
     * @return array<int,string> warning tambahan
     */
    public function rollback(
        string $appId,
        array $server,
        string $name,
        array $previous,
        ?array $previousComposeFiles,
        array $proofVolumes,
        MigrationSide $localSide,
        string $runId,
    ): array {
        $warnings = [];
        $this->progress->progress($runId, 'rollback', 'Rollback: mengembalikan app ke server lokal ...');

        $reverted = $this->apps->update($appId, static function (array &$row) use ($previous, $previousComposeFiles): void {
            $row['server_id'] = ServerStore::LOCAL_ID;
            foreach (RelocationSupport::STATE_FIELDS as $field) {
                unset($row[$field]);
            }
            unset($row['host_ports']);
            foreach ($previous as $field => $value) {
                $row[$field] = $value;
            }
            if ($previousComposeFiles !== null) {
                $row['compose_files'] = $previousComposeFiles;
            }
            $row['stage'] = AgentifyService::STAGE_ROLLBACK;
            $row['message'] = 'Rollback agentify: memulihkan app di server lokal ...';
        });

        $warnings = array_merge($warnings, $this->removeAgentContainers($server, $reverted, $proofVolumes, $runId));

        try {
            $this->progress->progress($runId, 'rollback', 'Deploy ulang app di server lokal ...');
            $patch = $localSide->deploy($reverted, $this->progress->progressLogger($runId));
            $reverted = RelocationSupport::applyState($this->apps, $appId, $reverted, $patch);
        } catch (\Throwable $e) {
            $warnings[] = 'Deploy ulang di server lokal gagal: ' . RelocationSupport::errorText($e);
        }

        try {
            $localSide->start($reverted);
        } catch (\Throwable $e) {
            $warnings[] = 'App lokal gagal dijalankan kembali: ' . RelocationSupport::errorText($e);
        }

        try {
            $doc = $localSide->state($reverted);
            if ($doc === []) {
                $doc = RelocationSupport::engineState(($this->docker)(), $name, $reverted);
            }
            if ($doc !== []) {
                $reverted = RelocationSupport::applyState($this->apps, $appId, $reverted, $doc);
            }
        } catch (\Throwable $e) {
            $warnings[] = 'State app lokal belum tersalin setelah rollback: ' . RelocationSupport::errorText($e);
            $this->apps->update($appId, static function (array &$row): void {
                $row['status'] = 'unknown';
                $row['stage'] = AgentifyService::STAGE_ROLLBACK;
            });
        }

        return $warnings;
    }

    /**
     * Bersihkan container app di server agent **tanpa menghapus volume**.
     *
     * Implementasi bawaan memakai `AgentDeployer::teardown()` dengan daftar
     * volume project **saat ini** sebagai `preserve_volumes` — daftar itu
     * dibaca ulang tepat sebelum teardown agar volume yang baru dibuat deploy
     * pun tidak pernah ikut dihapus. Bila daftar volume tidak terbaca, teardown
     * **tidak** dijalankan (lebih aman meninggalkan container daripada
     * menebak volume mana yang boleh dihapus).
     *
     * @param array<int,string> $proofVolumes volume project hasil bukti host
     * @return array<int,string> warning
     */
    private function removeAgentContainers(array $server, array $app, array $proofVolumes, string $runId): array
    {
        $name = trim((string) ($app['name'] ?? ''));

        if ($this->agentTeardown !== null) {
            try {
                ($this->agentTeardown)($server, $app, $proofVolumes);
            } catch (\Throwable $e) {
                return ['Container agent tidak bisa dibersihkan otomatis: ' . RelocationSupport::errorText($e)];
            }

            return [];
        }

        try {
            $agent = ($this->agentFor)($server);
            // Gabungkan volume bukti + volume yang dilaporkan saat ini: daftar
            // laporan bisa terpotong, sedangkan volume bukti pernah ada sebelum
            // pemindahan. Semua nama dipertahankan (tidak ada yang dihapus).
            $volumes = array_values(array_unique(array_merge(
                array_map('strval', $proofVolumes),
                $agent->getProjectVolumes($name)
            )));
        } catch (\Throwable $e) {
            return [
                'Container agent "' . $name . '" tidak dibersihkan otomatis: daftar volume project tidak terbaca ('
                . RelocationSupport::errorText($e) . ') — bersihkan manual tanpa menghapus volume.',
            ];
        }

        try {
            $this->progress->progress($runId, 'rollback', 'Membersihkan container app di server agent (volume dipertahankan) ...');
            // `preserve_volumes` = SELURUH volume project saat ini → tidak ada
            // volume yang dihapus, termasuk volume yang baru dibuat deploy.
            $agent->teardown($app, $volumes);
        } catch (\Throwable $e) {
            return ['Container agent tidak bisa dibersihkan otomatis: ' . RelocationSupport::errorText($e)];
        }

        return [];
    }

    /**
     * Pindahkan `server_id` ke agent + reset state turunan (atomik). Metadata
     * (`container_prefix`, `primary_*`, subdomain/domain, SSL, limits, env,
     * repo_url) tidak disentuh.
     *
     * @return array<string,mixed> dokumen app setelah switch
     */
    public function switchToServer(string $appId, string $serverId, string $runId): array
    {
        return $this->apps->update($appId, static function (array &$row) use ($serverId, $runId): void {
            $row['server_id'] = $serverId;
            $row['status'] = 'unknown';
            $row['stage'] = AgentifyService::STAGE;
            $row['message'] = 'Pemindahan app ke server agent berjalan (agentify ' . $runId . ') — downtime terjadwal.';
            $row['error'] = null;
            $row['containers'] = [];
            unset($row['host_ports']);
        });
    }
}
