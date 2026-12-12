<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentClient;
use app\library\Backup\BackupRegistry;
use app\library\Backup\BackupSelection;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\ServerResolver;
use app\library\Docker\DockerClient;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * **Agentify** app dari scope `local` (legacy) ke server **agent** pada
 * host/daemon yang sama — kebalikan `localize` (yang kini dinonaktifkan).
 *
 * Prasyarat yang dibuktikan **sebelum** efek samping apa pun:
 *  - app ada di control plane, `PlacementPolicy::isLegacyLocal()` = true, dan
 *    `origin` bukan folder/imported (penolakan yang sama dengan `migrate`);
 *  - ada server `kind=agent` yang menunjuk daemon/host yang sama. Buktinya:
 *    nama container project lokal (Docker Engine host ini) sama dengan
 *    `containers[].container_name` di state app, **dan** nama volume project
 *    lokal (`GET /volumes?project=`) sama dengan daftar volume yang dilaporkan
 *    agent. Galat konektivitas tidak disamarkan menjadi mismatch;
 *  - tidak ada bind di luar direktori app (`MigrationFiles::assertMovable()`);
 *  - app tidak sibuk (`status=deploying` / `stage=migration|agentifying|…`).
 *
 * Alur apply (di bawah {@see MigrationLock} per app + rekaman
 * `runtime/relocate/agentify/<run>.json`):
 *
 *  1. stop app lokal (deployer lokal);
 *  2. `migration_push` **direktori penuh** (`include_app_dir=true`) dari sisi
 *     lokal, **tanpa** named volume (`include_volumes=false`) — volume tetap
 *     dipakai project compose dengan nama yang sama karena daemon-nya sama;
 *  3. pindah `server_id` → agent (atomik); `container_prefix`/port metadata
 *     dipertahankan; state turunan direset;
 *  4. hapus **container** project lokal lewat Engine (force, `removeVolumes=false`,
 *     tanpa network removal);
 *  5. `migration_pull` di agent (`include_app_dir=true`, `include_volumes=false`)
 *     ke root app agent;
 *  6. alokasikan host port dari rentang server agent + perbarui metadata
 *     (`compose_files`/`host_ports`) lalu deploy via {@see AgentDeployer}
 *     (vhost/SSL ditulis di host agent);
 *  7. verifikasi status `running` + sesuaikan `host_ports` dari port yang
 *     benar-benar dipublikasikan (toleran protokol, warning bila host berubah);
 *  8. remap seleksi/riwayat backup `{volume}` (local) → `{serverId}::{volume}`;
 *  9. reconcile field state (status/containers/SSL/message).
 *
 * **Rollback** bila gagal setelah switch: `server_id` kembali `local`, metadata
 * state + `compose_files` lama dipulihkan, container agent dibersihkan **tanpa
 * menghapus volume**, app di-deploy+start lokal, lalu state lokal ditarik.
 * Ringkasan menandai `rolled_back=true`.
 *
 * Tanpa secret di ringkasan/rekaman/log: hanya nama app/container/volume dan
 * nomor port. Instance (path store/lock/log dapat di-override) untuk tes;
 * tanpa state lintas-request. Kelas ini adalah mediator alur; klaster preflight
 * ada di {@see AgentifyProof}, port di {@see AgentifyPorts}, efek samping
 * switch/rollback di {@see AgentifyRollback}, rekaman/progres di
 * {@see AgentifyProgress}, dan remap metadata backup di {@see AgentifyState}.
 */
final class AgentifyService
{
    /** Ringkasan: app hanya direncanakan (`--dry-run`). */
    public const STATUS_PLANNED = 'planned';

    /** Ringkasan/rekaman: app berhasil dipindahkan ke agent. */
    public const STATUS_DONE = 'done';

    /** Ringkasan/rekaman: app gagal (mungkin sudah di-rollback). */
    public const STATUS_ERROR = 'error';

    /** Stage app selama apply. */
    public const STAGE = 'agentifying';

    /** Stage penanda rollback yang belum berhasil menarik state lokal. */
    public const STAGE_ROLLBACK = 'agentifying_rollback';

    private readonly ?AppStore $apps;

    private readonly ?ServerStore $servers;

    private readonly ?MigrationRepo $repo;

    private readonly ?AgentClient $client;

    private readonly ?DockerClient $docker;

    private readonly ?MigrationLock $lock;

    /** @var Closure(array<string,mixed>):MigrationSide|null */
    private readonly ?Closure $localSide;

    /** @var Closure(array<string,mixed>,array<string,mixed>):MigrationSide|null */
    private readonly ?Closure $agentSide;

    /** @var Closure(string,string):void|null */
    private readonly ?Closure $logger;

    private readonly string $recordDir;

    private readonly ?BackupSelection $selection;

    private readonly ?BackupRegistry $registry;

    private readonly ?string $appsPath;

    /** @var Closure(array<string,mixed>,array<string,mixed>,array<int,string>):void|null */
    private readonly ?Closure $agentTeardown;

    /**
     * @param AppStore|null        $apps          store app control plane
     * @param ServerStore|null     $servers       registry server
     * @param MigrationRepo|null   $repo          repo restic migrasi (control plane)
     * @param AgentClient|null     $client        klien agent (seam uji)
     * @param DockerClient|null    $docker        Engine **host ini** (seam uji)
     * @param MigrationLock|null   $lock          lock per app; null = direktori migrasi
     * @param callable|null        $localSide     factory sisi lokal: `fn(array $app): MigrationSide`
     * @param callable|null        $agentSide     factory sisi agent: `fn(array $server, array $app): MigrationSide`
     * @param callable|null        $logger        `fn(string $stage, string $message): void`
     * @param string|null          $recordDir     direktori rekaman; null = `runtime/relocate/agentify`
     * @param BackupSelection|null $selection     seleksi backup (seam uji)
     * @param BackupRegistry|null  $registry      registry backup (seam uji)
     * @param string|null          $appsPath      akar direktori app; null = `deploy.apps_path`
     * @param callable|null        $agentTeardown pembersih container agent:
     *                                            `fn(array $server, array $app, array $volumes): void`
     */
    public function __construct(
        ?AppStore $apps = null,
        ?ServerStore $servers = null,
        ?MigrationRepo $repo = null,
        ?AgentClient $client = null,
        ?DockerClient $docker = null,
        ?MigrationLock $lock = null,
        ?callable $localSide = null,
        ?callable $agentSide = null,
        ?callable $logger = null,
        ?string $recordDir = null,
        ?BackupSelection $selection = null,
        ?BackupRegistry $registry = null,
        ?string $appsPath = null,
        ?callable $agentTeardown = null,
    ) {
        $this->apps = $apps;
        $this->servers = $servers;
        $this->repo = $repo;
        $this->client = $client;
        $this->docker = $docker;
        $this->lock = $lock;
        $this->localSide = $localSide !== null ? Closure::fromCallable($localSide) : null;
        $this->agentSide = $agentSide !== null ? Closure::fromCallable($agentSide) : null;
        $this->logger = $logger !== null ? Closure::fromCallable($logger) : null;

        $dir = trim((string) $recordDir);
        $this->recordDir = rtrim($dir !== '' ? $dir : runtime_path('relocate/agentify'), '/');
        if ($this->recordDir === '' || $this->recordDir === '/') {
            throw new InvalidArgumentException('Direktori rekaman agentify tidak sah.');
        }

        $this->selection = $selection;
        $this->registry = $registry;

        $path = trim((string) $appsPath);
        $this->appsPath = $path !== '' ? rtrim($path, '/') : null;

        $this->agentTeardown = $agentTeardown !== null ? Closure::fromCallable($agentTeardown) : null;
    }

    /**
     * Pindahkan satu app lokal ke server agent pada host/daemon yang sama.
     *
     * @param array{app_id?:mixed,server_id?:mixed,dry_run?:mixed} $options
     * @return array{agentified:array<int,array<string,mixed>>,skipped:array<int,array<string,mixed>>,failed:array<int,array<string,mixed>>,warnings:array<int,string>,dry_run:bool}
     * @throws InvalidArgumentException preflight/konfigurasi tidak sah (tanpa efek samping)
     */
    public function agentify(array $options): array
    {
        $appId = is_scalar($options['app_id'] ?? null) ? trim((string) $options['app_id']) : '';
        $requestedServer = is_scalar($options['server_id'] ?? null) ? trim((string) $options['server_id']) : '';
        $dryRun = (bool) ($options['dry_run'] ?? false);

        if ($appId === '') {
            throw new InvalidArgumentException('`--app=<id>` wajib diisi untuk agentify.');
        }

        $summary = [
            'agentified' => [],
            'skipped' => [],
            'failed' => [],
            'warnings' => [],
            'dry_run' => $dryRun,
        ];

        $app = $this->apps()->find($appId);
        if ($app === null) {
            throw new InvalidArgumentException('App tidak ditemukan di dashboard ini: ' . $appId . '.');
        }

        $proof = $this->proof();
        $progress = $this->progressService();
        $name = trim((string) ($app['name'] ?? ''));
        $proof->assertLegacyManaged($app);

        // Guard sibuk **sebelum** I/O apa pun (termasuk HTTP agent/dry-run).
        $busy = RelocationSupport::busyReason($app);
        if ($busy !== null) {
            $summary['skipped'][] = ['app' => $appId, 'name' => $name, 'reason' => $busy];

            return $summary;
        }

        $this->repo()->assertConfigured();

        $target = $proof->resolveTarget($app, $requestedServer);
        $server = $target['server'];
        $serverId = (string) ($server['id'] ?? '');
        $proof->assertCapable($server);
        $proof->assertServerAvailable($app, $serverId);
        $proof->assertBindsMovable($app);

        $plan = $this->ports()->planPorts($app, $server, $serverId);
        $warnings = array_merge($target['warnings'], $plan['warnings']);
        $summary['warnings'] = $warnings;

        if ($dryRun) {
            $progress->logLine('plan', 'Rencana agentify "' . $name . '" ke server ' . $serverId . ' (dry-run) — tidak ada yang ditulis/dihapus.');

            $summary['agentified'][] = [
                'app' => $appId,
                'name' => $name,
                'server_id' => $serverId,
                'status' => self::STATUS_PLANNED,
                'run_status' => self::STATUS_PLANNED,
                'containers' => $target['proof']['containers'],
                'volumes' => $target['proof']['volumes'],
                'ports' => $plan['ports'],
                'downtime' => true,
                'message' => 'Rencana: stop app lokal, snapshot seluruh direktori app (tanpa named volume), pindah ke '
                    . 'server agent, hapus container lokal, pull di agent, alokasi host port agent, deploy, remap backup. '
                    . 'Named volume tidak disentuh.',
                'warning' => implode(' ', $warnings),
            ];

            return $summary;
        }

        // Lock diambil **sebelum** catch: kegagalan setup I/O lock = konfigurasi
        // (exit 2), hanya lock yang dipegang proses lain yang di-skip.
        $lockHandle = null;
        try {
            $lockHandle = $this->lock()->acquire($appId);
        } catch (MigrationBusyException $e) {
            $summary['skipped'][] = ['app' => $appId, 'name' => $name, 'reason' => RelocationSupport::errorText($e)];

            return $summary;
        }

        try {
            $result = $this->agentifyOne($app, $server, $target['proof'], $plan, $warnings, $progress);
            if (($result['failed'] ?? false) === true) {
                $summary['failed'][] = [
                    'app' => $appId,
                    'name' => $name,
                    'error' => (string) ($result['error'] ?? 'agentify gagal'),
                    'rolled_back' => (bool) ($result['rolled_back'] ?? false),
                ];
                $summary['warnings'] = is_array($result['warnings'] ?? null) ? $result['warnings'] : $warnings;
            } elseif (($result['skipped'] ?? false) === true) {
                $summary['skipped'][] = ['app' => $appId, 'name' => $name, 'reason' => (string) ($result['reason'] ?? 'busy')];
            } else {
                $summary['agentified'][] = $result['row'];
                $summary['warnings'] = is_array($result['warnings'] ?? null) ? $result['warnings'] : $warnings;
            }
        } catch (\Throwable $e) {
            $summary['failed'][] = [
                'app' => $appId,
                'name' => $name,
                'error' => RelocationSupport::errorText($e),
                'rolled_back' => false,
            ];
        } finally {
            if ($lockHandle !== null) {
                $this->lock()->release($lockHandle);
            }
        }

        return $summary;
    }

    /**
     * Preflight + apply satu app (setelah lock).
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $server
     * @param array{containers:array<int,string>,volumes:array<int,string>} $proof
     * @param array{rows:array<int,array<string,mixed>>,ports:array<int,array<string,mixed>>,warnings:array<int,string>} $plan
     * @param array<int,string>   $warnings
     * @return array<string,mixed>
     */
    private function agentifyOne(
        array $app,
        array $server,
        array $proof,
        array $plan,
        array $warnings,
        AgentifyProgress $progress,
    ): array {
        $appId = (string) $app['id'];
        $name = trim((string) ($app['name'] ?? ''));
        $serverId = (string) ($server['id'] ?? '');

        $runId = bin2hex(random_bytes(8));
        $record = [
            'id' => $runId,
            'app_id' => $appId,
            'name' => $name,
            'from' => ServerStore::LOCAL_ID,
            'to' => $serverId,
            'status' => 'running',
            'server_id' => $serverId,
            'dry_run' => false,
            'started_at' => date('c'),
            'steps' => [],
            'proof' => $proof,
            'plan' => ['ports' => $plan['ports']],
            'snapshots' => ['volumes' => [], 'files' => []],
            'warnings' => $warnings,
            'rolled_back' => false,
        ];
        $progress->writeRecord($runId, $record);

        $ports = $this->ports();
        $rollbacks = $this->rollbacks($progress);
        $stateService = $this->stateService();

        $localSide = $this->localSide !== null ? ($this->localSide)($app) : new LocalMigrationSide();
        $agentSide = $this->agentSide !== null
            ? ($this->agentSide)($server, $app)
            : new AgentMigrationSide($this->agentFor($server));

        $previous = RelocationSupport::stateSnapshot($app);
        $previousComposeFiles = is_array($app['compose_files'] ?? null) ? $app['compose_files'] : null;

        $stopped = false;
        $switched = false;

        try {
            $progress->step($runId, 'stop', 'Menghentikan app "' . $name . '" di server lokal ...', $record);
            $localSide->stop($app);
            $stopped = true;

            $progress->step($runId, 'push', 'Mengirim snapshot seluruh direktori app (tanpa named volume) ke repo migrasi ...', $record);
            $snapshots = $localSide->pushData($app, $runId, true, $progress->progressLogger($runId), false, true);
            RelocationSupport::assertFilesTransferred(
                is_array($snapshots['files'] ?? null) ? $snapshots['files'] : [],
                'push',
                'Periksa repo restic migrasi dan direktori app lokal lalu ulangi agentify.'
            );
            $record['snapshots'] = $snapshots;
            $progress->writeRecord($runId, $record);

            $progress->step($runId, 'switch', 'Memindahkan app ke server agent ' . $serverId . ' ...', $record);
            $rollbacks->switchToServer($appId, $serverId, $runId);
            $switched = true;

            $progress->step($runId, 'containers', 'Menghapus container project lokal (volume dipertahankan) ...', $record);
            RelocationSupport::removeProjectContainers($this->docker(), $name);

            // Rencana port dihitung ulang di dalam lock (sumber: dokumen app
            // sebelum switch agar metadata/protokol port tidak hilang) memakai
            // port terpakai scope server agent yang terbaru.
            $applyPlan = $ports->planPorts($app, $server, $serverId);
            $warnings = array_merge($warnings, $applyPlan['warnings']);
            $record['warnings'] = $warnings;

            $progress->step($runId, 'ports', 'Mengalokasikan host port dari rentang server agent ' . $serverId . ' ...', $record);
            $deployDoc = $ports->writeAgentPorts($appId, $applyPlan['ports'], $record);
            $record['plan']['ports'] = is_array($deployDoc['host_ports'] ?? null) ? $deployDoc['host_ports'] : [];

            $progress->step($runId, 'pull', 'Memulihkan seluruh direktori app di server agent ...', $record);
            $pulled = $agentSide->pullData($deployDoc, $runId, true, $progress->progressLogger($runId), false, true);
            RelocationSupport::assertFilesTransferred(
                is_array($pulled['files'] ?? null) ? $pulled['files'] : [],
                'pull',
                'Agent ' . $serverId . ' kemungkinan masih versi lama (belum mendukung include_app_dir) — '
                . 'perbarui kode agent di server itu lalu ulangi agentify.'
            );

            $progress->step($runId, 'deploy', 'Deploy app di server agent ' . $serverId . ' ...', $record);
            $patch = $agentSide->deploy($deployDoc, $progress->progressLogger($runId));
            $agentDoc = RelocationSupport::applyState($this->apps(), $appId, $deployDoc, $patch);

            $progress->step($runId, 'verify', 'Memverifikasi container & menarik state agent ...', $record);
            $state = $agentSide->state($agentDoc);
            if ($state !== []) {
                $agentDoc = RelocationSupport::applyState($this->apps(), $appId, $agentDoc, $state);
            }
            $agentDoc = $this->apps()->find($appId) ?? $agentDoc;
            if (strtolower(trim((string) ($agentDoc['status'] ?? ''))) !== 'running') {
                throw new RuntimeException(
                    'Container app tidak berjalan setelah deploy di server agent (status: '
                    . (string) ($agentDoc['status'] ?? '-') . ') — agentify dibatalkan.'
                );
            }

            $hostPortsWarning = RelocationSupport::syncHostPorts($this->apps(), $appId, $agentDoc, $state);
            if ($hostPortsWarning !== null) {
                $warnings[] = $hostPortsWarning;
                $record['warnings'] = $warnings;
            }
            $agentDoc = $this->apps()->find($appId) ?? $agentDoc;

            $progress->step($runId, 'backup', 'Memindahkan entri backup ke scope server agent ...', $record);
            $backupWarnings = $stateService->remapBackups($serverId, $appId, $name, $proof['volumes']);
            $warnings = array_merge($warnings, $backupWarnings);
            $record['warnings'] = $warnings;

            $progress->progress($runId, 'done', 'App "' . $name . '" berhasil dipindahkan ke server agent ' . $serverId . '.');

            $record['status'] = self::STATUS_DONE;
            $record['server_id'] = $serverId;
            $record['warnings'] = $warnings;
            $record['finished_at'] = date('c');
            $progress->writeRecord($runId, $record);

            return [
                'row' => [
                    'app' => $appId,
                    'name' => $name,
                    'server_id' => $serverId,
                    'status' => (string) ($agentDoc['status'] ?? 'running'),
                    'run_status' => self::STATUS_DONE,
                    'containers' => is_array($agentDoc['containers'] ?? null) ? $agentDoc['containers'] : [],
                    'host_ports' => is_array($agentDoc['host_ports'] ?? null) ? $agentDoc['host_ports'] : [],
                    'ports' => is_array($agentDoc['host_ports'] ?? null) ? $agentDoc['host_ports'] : [],
                    'volumes' => $proof['volumes'],
                    'snapshots' => $snapshots,
                    'message' => 'App dipindahkan ke server agent.',
                    'warning' => implode(' ', $warnings),
                ],
                'warnings' => $warnings,
            ];
        } catch (\Throwable $e) {
            $error = RelocationSupport::errorText($e);
            $progress->progress($runId, 'error', $error);

            if (!$switched) {
                if ($stopped) {
                    try {
                        $localSide->start($app);
                    } catch (\Throwable $restart) {
                        $warnings[] = 'App lokal gagal dijalankan kembali: ' . RelocationSupport::errorText($restart);
                    }
                }
            } else {
                $warnings = array_merge(
                    $warnings,
                    $rollbacks->rollback($appId, $server, $name, $previous, $previousComposeFiles, $proof['volumes'], $localSide, $runId)
                );
            }

            $record['status'] = self::STATUS_ERROR;
            $record['server_id'] = $switched ? $serverId : ServerStore::LOCAL_ID;
            $record['error'] = $error;
            $record['warnings'] = $warnings;
            $record['rolled_back'] = $switched;
            $record['finished_at'] = date('c');
            $progress->writeRecord($runId, $record);

            return [
                'failed' => true,
                'rolled_back' => $switched,
                'error' => $error,
                'warnings' => $warnings,
            ];
        }
    }

    /**
     * @param array<string,mixed> $server
     */
    private function agentFor(array $server): AgentDeployer
    {
        $agent = AgentDeployer::forServer($server, $this->client);
        if ($agent === null) {
            throw new RuntimeException('Server bukan server agent — agentify dibatalkan.');
        }

        return $agent;
    }

    /** Rekaman/progres run (`recordDir` + logger pemanggil). */
    private function progressService(): AgentifyProgress
    {
        return new AgentifyProgress($this->recordDir, $this->logger);
    }

    /** Preflight bukti host/daemon + pemilihan target agent. */
    private function proof(): AgentifyProof
    {
        return new AgentifyProof(
            fn (): DockerClient => $this->docker(),
            $this->resolver(),
            $this->apps(),
            $this->repo(),
            $this->appsPath,
            fn (array $server): AgentDeployer => $this->agentFor($server),
        );
    }

    /** Rencana + penulisan metadata host port agent. */
    private function ports(): AgentifyPorts
    {
        return new AgentifyPorts($this->apps(), $this->appsPath, $this->progressService());
    }

    /** Switch `server_id`, pembersihan container agent, dan rollback. */
    private function rollbacks(AgentifyProgress $progress): AgentifyRollback
    {
        return new AgentifyRollback(
            $this->apps(),
            fn (): DockerClient => $this->docker(),
            $this->agentTeardown,
            fn (array $server): AgentDeployer => $this->agentFor($server),
            $progress,
        );
    }

    /** Remap seleksi/riwayat backup ke scope server agent. */
    private function stateService(): AgentifyState
    {
        return new AgentifyState($this->selection, $this->registry);
    }

    private function resolver(): ServerResolver
    {
        return new ServerResolver($this->servers ?? new ServerStore());
    }

    private function apps(): AppStore
    {
        return $this->apps ?? new AppStore();
    }

    private function repo(): MigrationRepo
    {
        return $this->repo ?? new MigrationRepo();
    }

    private function docker(): DockerClient
    {
        return $this->docker ?? new DockerClient((string) config('deploy.docker_socket', '/var/run/docker.sock'), 30);
    }

    private function lock(): MigrationLock
    {
        return $this->lock ?? new MigrationLock();
    }
}
