<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentClient;
use app\library\Agent\AgentError;
use app\library\Backup\BackupRegistry;
use app\library\Backup\BackupSelection;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\AppDirectory;
use app\library\Deploy\ComposeSource;
use app\library\Deploy\ContainerNames;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Deploy\PlacementPolicy;
use app\library\Deploy\PortOverrides;
use app\library\Deploy\ServerResolver;
use app\library\Docker\AppPorts;
use app\library\Docker\DockerClient;
use app\library\Domain\AppDomains;
use app\library\Storage\AppStore;
use app\library\Storage\JsonStore;
use app\library\Storage\ServerStore;
use app\library\Update\AgentVersionGate;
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
 * tanpa state lintas-request.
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

        $name = trim((string) ($app['name'] ?? ''));
        $this->assertLegacyManaged($app);

        // Guard sibuk **sebelum** I/O apa pun (termasuk HTTP agent/dry-run).
        $busy = RelocationSupport::busyReason($app);
        if ($busy !== null) {
            $summary['skipped'][] = ['app' => $appId, 'name' => $name, 'reason' => $busy];

            return $summary;
        }

        $this->repo()->assertConfigured();

        $target = $this->resolveTarget($app, $requestedServer);
        $server = $target['server'];
        $serverId = (string) ($server['id'] ?? '');
        $this->assertCapable($server);
        $this->assertServerAvailable($app, $serverId);
        $this->assertBindsMovable($app);

        $plan = $this->planPorts($app, $server, $serverId);
        $warnings = array_merge($target['warnings'], $plan['warnings']);
        $summary['warnings'] = $warnings;

        if ($dryRun) {
            $this->logLine('plan', 'Rencana agentify "' . $name . '" ke server ' . $serverId . ' (dry-run) — tidak ada yang ditulis/dihapus.');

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
            $result = $this->agentifyOne($app, $server, $target['proof'], $plan, $warnings);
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
    private function agentifyOne(array $app, array $server, array $proof, array $plan, array $warnings): array
    {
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
        $this->writeRecord($runId, $record);

        $localSide = $this->localSide !== null ? ($this->localSide)($app) : new LocalMigrationSide();
        $agentSide = $this->agentSide !== null
            ? ($this->agentSide)($server, $app)
            : new AgentMigrationSide($this->agentFor($server));

        $previous = RelocationSupport::stateSnapshot($app);
        $previousComposeFiles = is_array($app['compose_files'] ?? null) ? $app['compose_files'] : null;

        $stopped = false;
        $switched = false;

        try {
            $this->step($runId, 'stop', 'Menghentikan app "' . $name . '" di server lokal ...', $record);
            $localSide->stop($app);
            $stopped = true;

            $this->step($runId, 'push', 'Mengirim snapshot seluruh direktori app (tanpa named volume) ke repo migrasi ...', $record);
            $snapshots = $localSide->pushData($app, $runId, true, $this->progressLogger($runId), false, true);
            RelocationSupport::assertFilesTransferred(
                is_array($snapshots['files'] ?? null) ? $snapshots['files'] : [],
                'push',
                'Periksa repo restic migrasi dan direktori app lokal lalu ulangi agentify.'
            );
            $record['snapshots'] = $snapshots;
            $this->writeRecord($runId, $record);

            $this->step($runId, 'switch', 'Memindahkan app ke server agent ' . $serverId . ' ...', $record);
            $this->switchToServer($appId, $serverId, $runId);
            $switched = true;

            $this->step($runId, 'containers', 'Menghapus container project lokal (volume dipertahankan) ...', $record);
            RelocationSupport::removeProjectContainers($this->docker(), $name);

            // Rencana port dihitung ulang di dalam lock (sumber: dokumen app
            // sebelum switch agar metadata/protokol port tidak hilang) memakai
            // port terpakai scope server agent yang terbaru.
            $applyPlan = $this->planPorts($app, $server, $serverId);
            $warnings = array_merge($warnings, $applyPlan['warnings']);
            $record['warnings'] = $warnings;

            $this->step($runId, 'ports', 'Mengalokasikan host port dari rentang server agent ' . $serverId . ' ...', $record);
            $deployDoc = $this->writeAgentPorts($appId, $applyPlan['ports'], $record);
            $record['plan']['ports'] = is_array($deployDoc['host_ports'] ?? null) ? $deployDoc['host_ports'] : [];

            $this->step($runId, 'pull', 'Memulihkan seluruh direktori app di server agent ...', $record);
            $pulled = $agentSide->pullData($deployDoc, $runId, true, $this->progressLogger($runId), false, true);
            RelocationSupport::assertFilesTransferred(
                is_array($pulled['files'] ?? null) ? $pulled['files'] : [],
                'pull',
                'Agent ' . $serverId . ' kemungkinan masih versi lama (belum mendukung include_app_dir) — '
                . 'perbarui kode agent di server itu lalu ulangi agentify.'
            );

            $this->step($runId, 'deploy', 'Deploy app di server agent ' . $serverId . ' ...', $record);
            $patch = $agentSide->deploy($deployDoc, $this->progressLogger($runId));
            $agentDoc = RelocationSupport::applyState($this->apps(), $appId, $deployDoc, $patch);

            $this->step($runId, 'verify', 'Memverifikasi container & menarik state agent ...', $record);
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

            $this->step($runId, 'backup', 'Memindahkan entri backup ke scope server agent ...', $record);
            $backupWarnings = $this->remapBackups($serverId, $appId, $name, $proof['volumes']);
            $warnings = array_merge($warnings, $backupWarnings);
            $record['warnings'] = $warnings;

            $this->progress($runId, 'done', 'App "' . $name . '" berhasil dipindahkan ke server agent ' . $serverId . '.');

            $record['status'] = self::STATUS_DONE;
            $record['server_id'] = $serverId;
            $record['warnings'] = $warnings;
            $record['finished_at'] = date('c');
            $this->writeRecord($runId, $record);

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
            $this->progress($runId, 'error', $error);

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
                    $this->rollback($appId, $server, $name, $previous, $previousComposeFiles, $proof['volumes'], $localSide, $runId)
                );
            }

            $record['status'] = self::STATUS_ERROR;
            $record['server_id'] = $switched ? $serverId : ServerStore::LOCAL_ID;
            $record['error'] = $error;
            $record['warnings'] = $warnings;
            $record['rolled_back'] = $switched;
            $record['finished_at'] = date('c');
            $this->writeRecord($runId, $record);

            return [
                'failed' => true,
                'rolled_back' => $switched,
                'error' => $error,
                'warnings' => $warnings,
            ];
        }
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
    private function rollback(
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
        $this->progress($runId, 'rollback', 'Rollback: mengembalikan app ke server lokal ...');

        $reverted = $this->apps()->update($appId, static function (array &$row) use ($previous, $previousComposeFiles): void {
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
            $row['stage'] = self::STAGE_ROLLBACK;
            $row['message'] = 'Rollback agentify: memulihkan app di server lokal ...';
        });

        $warnings = array_merge($warnings, $this->removeAgentContainers($server, $reverted, $proofVolumes, $runId));

        try {
            $this->progress($runId, 'rollback', 'Deploy ulang app di server lokal ...');
            $patch = $localSide->deploy($reverted, $this->progressLogger($runId));
            $reverted = RelocationSupport::applyState($this->apps(), $appId, $reverted, $patch);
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
                $doc = RelocationSupport::engineState($this->docker(), $name, $reverted);
            }
            if ($doc !== []) {
                $reverted = RelocationSupport::applyState($this->apps(), $appId, $reverted, $doc);
            }
        } catch (\Throwable $e) {
            $warnings[] = 'State app lokal belum tersalin setelah rollback: ' . RelocationSupport::errorText($e);
            $this->apps()->update($appId, static function (array &$row): void {
                $row['status'] = 'unknown';
                $row['stage'] = self::STAGE_ROLLBACK;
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
            $agent = $this->agentFor($server);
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
            $this->progress($runId, 'rollback', 'Membersihkan container app di server agent (volume dipertahankan) ...');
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
    private function switchToServer(string $appId, string $serverId, string $runId): array
    {
        return $this->apps()->update($appId, static function (array &$row) use ($serverId, $runId): void {
            $row['server_id'] = $serverId;
            $row['status'] = 'unknown';
            $row['stage'] = self::STAGE;
            $row['message'] = 'Pemindahan app ke server agent berjalan (agentify ' . $runId . ') — downtime terjadwal.';
            $row['error'] = null;
            $row['containers'] = [];
            unset($row['host_ports']);
        });
    }

    /**
     * Tulis metadata port agent (`compose_files` + `host_ports`) hasil alokasi.
     *
     * Agent membangkitkan override port dari `host_ports` lewat
     * `AgentArtifactPackager`, jadi host ini **tidak** menulis berkas override
     * untuk app agent.
     *
     * @param array<int,array<string,mixed>> $ports
     * @param array<string,mixed>            $record (by ref)
     * @return array<string,mixed>
     */
    private function writeAgentPorts(string $appId, array $ports, array &$record): array
    {
        $app = $this->apps()->find($appId);
        if ($app === null) {
            throw new RuntimeException('App hilang dari store saat menyiapkan port server agent.');
        }

        $files = RelocationSupport::agentComposeFiles($app, $ports);

        $updated = $this->apps()->update($appId, static function (array &$row) use ($files, $ports): void {
            $row['compose_files'] = $files;
            if ($ports === []) {
                unset($row['host_ports']);
            } else {
                $row['host_ports'] = $ports;
            }
        });

        $record['steps'][] = [
            'at' => date('c'),
            'stage' => 'ports',
            'message' => 'Host port server agent: ' . ($ports === []
                ? '(tanpa port terpublish)'
                : implode(', ', array_map(
                    static fn (array $port): string => (string) $port['host'] . '→' . (string) $port['container'],
                    $ports
                ))),
        ];
        $this->writeRecord((string) $record['id'], $record);

        return $updated;
    }

    /**
     * Rencana host port dari rentang server agent — **read-only** (aman untuk
     * `--dry-run`).
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $server
     * @return array{rows:array<int,array<string,mixed>>,ports:array<int,array<string,mixed>>,warnings:array<int,string>}
     */
    private function planPorts(array $app, array $server, string $serverId): array
    {
        $name = trim((string) ($app['name'] ?? ''));
        $warnings = [];
        $dir = AppDirectory::of($app, $this->appsPath);
        $hasDir = $dir !== '' && $dir !== '/' && is_dir($dir);

        $rows = [];
        if ($hasDir) {
            $rows = PortOverrides::rows(
                $app,
                $dir,
                array_values(array_map('strval', (array) ($app['compose_files'] ?? [])))
            );
        }
        if ($rows === []) {
            $rows = RelocationSupport::rowsFromAppPorts($app);
            if ($rows !== []) {
                $warnings[] = $hasDir
                    ? $name . ': compose tidak memuat port — rencana port memakai metadata/state lokal.'
                    : $name . ': direktori app tidak ditemukan — rencana port memakai metadata/state lokal.';
            }
        }
        if ($rows === []) {
            return ['rows' => [], 'ports' => [], 'warnings' => $warnings];
        }

        $used = AppPorts::usedOn($this->apps()->all(), $serverId);
        try {
            $rows = RelocationSupport::allocatePorts($rows, $server, $used);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException(
                'Rentang port server agent tidak bisa dipakai untuk rencana port: '
                . RelocationSupport::errorText($e),
                0,
                $e
            );
        }

        return [
            'rows' => $rows,
            'ports' => RelocationSupport::metadataFromRows($rows),
            'warnings' => $warnings,
        ];
    }

    /**
     * Bukti host/daemon sama + pemilihan server agent target.
     *
     * @param array<string,mixed> $app
     * @return array{server:array<string,mixed>,proof:array{containers:array<int,string>,volumes:array<int,string>},warnings:array<int,string>}
     * @throws InvalidArgumentException tidak ada kandidat/bukti tidak cocok
     * @throws RuntimeException Engine/agent tidak bisa dibaca (galat konektivitas)
     */
    private function resolveTarget(array $app, string $requestedServer): array
    {
        $name = trim((string) ($app['name'] ?? ''));
        $proof = $this->localProof($app);

        if ($requestedServer !== '') {
            if ($requestedServer === ServerStore::LOCAL_ID) {
                throw new InvalidArgumentException(
                    'Server "local" tidak bisa menjadi target agentify — pilih server agent.'
                );
            }
            $server = $this->agentServer($requestedServer);
            $remote = $this->agentVolumes($server, $name);
            $this->assertVolumeProof($name, $proof['volumes'], $remote);

            return ['server' => $server, 'proof' => $proof, 'warnings' => []];
        }

        $agents = [];
        foreach ($this->resolver()->all() as $server) {
            if (strtolower(trim((string) ($server['kind'] ?? ''))) !== 'agent') {
                continue;
            }
            if (!ServerResolver::isEnabled($server)) {
                continue;
            }
            $agents[] = $server;
        }
        if ($agents === []) {
            throw new InvalidArgumentException(
                'Tidak ada server agent aktif di registry — tambahkan/aktifkan server agent yang menunjuk '
                . 'daemon Docker host ini terlebih dahulu.'
            );
        }

        $matches = [];
        $mismatches = [];
        $errors = [];
        foreach ($agents as $server) {
            $serverId = (string) ($server['id'] ?? '');
            try {
                $remote = $this->agentVolumes($server, $name);
                if (self::sameNames($proof['volumes'], $remote)) {
                    $matches[] = $server;
                } else {
                    $mismatches[] = $serverId;
                }
            } catch (\Throwable $e) {
                $errors[] = ['server' => $serverId, 'message' => RelocationSupport::errorText($e)];
            }
        }

        if (count($matches) === 1) {
            return ['server' => $matches[0], 'proof' => $proof, 'warnings' => []];
        }
        if (count($matches) > 1) {
            $ids = array_map(
                static fn (array $server): string => (string) ($server['id'] ?? ''),
                $matches
            );
            throw new InvalidArgumentException(
                'Lebih dari satu server agent menunjuk daemon/host yang sama (' . implode(', ', $ids)
                . ') — pilih target eksplisit dengan `--server=<id>`.'
            );
        }

        if ($errors !== []) {
            $first = $errors[0];
            throw new RuntimeException(
                'Gagal menghubungi server agent untuk bukti host/daemon: server ' . $first['server']
                . ' — ' . $first['message']
            );
        }

        throw new InvalidArgumentException(
            'Tidak ada server agent yang menunjuk daemon/host yang sama untuk app "' . $name . '"'
            . ($mismatches !== [] ? ' (kandidat: ' . implode(', ', $mismatches) . ')' : '')
            . ' — bukan host/daemon yang sama atau volume/container tidak cocok dengan Docker host ini.'
        );
    }

    /**
     * Bukti sisi lokal: nama container Engine == `containers[].container_name`
     * state app, dan daftar volume project lokal.
     *
     * @param array<string,mixed> $app
     * @return array{containers:array<int,string>,volumes:array<int,string>}
     */
    private function localProof(array $app): array
    {
        $name = trim((string) ($app['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('App tanpa nama — bukti host/daemon tidak bisa dijalankan.');
        }

        try {
            $rows = $this->docker()->listContainersForProject($name);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Gagal membaca container project "' . $name . '" dari Docker Engine host ini: '
                . RelocationSupport::errorText($e),
                0,
                $e
            );
        }

        $localNames = [];
        foreach ($rows as $row) {
            $container = RelocationSupport::containerNameOf($row);
            if ($container !== '') {
                $localNames[$container] = $container;
            }
        }
        $localNames = array_values($localNames);
        sort($localNames, SORT_STRING);
        if ($localNames === []) {
            throw new InvalidArgumentException(
                'Tidak ada container project "' . $name . '" di Docker Engine host ini — app tidak sedang berjalan '
                . 'sebagai app lokal yang bisa dipindahkan.'
            );
        }

        $stateNames = [];
        foreach ((array) ($app['containers'] ?? []) as $container) {
            if (!is_array($container)) {
                continue;
            }
            $containerName = is_scalar($container['container_name'] ?? null)
                ? trim((string) $container['container_name'])
                : '';
            if ($containerName !== '') {
                $stateNames[$containerName] = $containerName;
            }
        }
        $stateNames = array_values($stateNames);
        sort($stateNames, SORT_STRING);
        if ($stateNames === []) {
            throw new InvalidArgumentException(
                'State app "' . $name . '" tidak memuat nama container — bukti host/daemon tidak bisa diambil.'
            );
        }
        if ($localNames !== $stateNames) {
            throw new InvalidArgumentException(
                'Nama container project "' . $name . '" tidak cocok antara Docker Engine host ini ('
                . implode(', ', $localNames) . ') dan state app (' . implode(', ', $stateNames)
                . ') — bukan app lokal yang state-nya sinkron; jalankan reconcile lebih dulu.'
            );
        }

        try {
            $volumeRows = $this->docker()->listVolumesForProject($name);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Gagal membaca volume project "' . $name . '" dari Docker Engine host ini: '
                . RelocationSupport::errorText($e),
                0,
                $e
            );
        }
        $volumes = [];
        foreach ($volumeRows as $row) {
            $volume = is_array($row) ? trim((string) ($row['Name'] ?? '')) : '';
            if ($volume !== '') {
                $volumes[$volume] = $volume;
            }
        }
        $volumes = array_values($volumes);
        sort($volumes, SORT_STRING);

        return ['containers' => $localNames, 'volumes' => $volumes];
    }

    /**
     * Daftar volume project yang dilaporkan server agent (galat konektivitas
     * dilempar apa adanya dengan sumbernya, bukan disamarkan mismatch).
     *
     * @param array<string,mixed> $server
     * @return array<int,string>
     */
    private function agentVolumes(array $server, string $project): array
    {
        try {
            return $this->agentFor($server)->getProjectVolumes($project);
        } catch (\Throwable $e) {
            $serverId = (string) ($server['id'] ?? '');
            throw new RuntimeException(
                'Gagal membaca volume project "' . $project . '" dari server agent ' . $serverId . ': '
                . AgentError::sanitizeForServer(RelocationSupport::errorText($e), $server),
                0,
                $e
            );
        }
    }

    /**
     * @param array<int,string> $local
     * @param array<int,string> $remote
     * @throws InvalidArgumentException daftar volume tidak cocok
     */
    private function assertVolumeProof(string $name, array $local, array $remote): void
    {
        if (self::sameNames($local, $remote)) {
            return;
        }

        throw new InvalidArgumentException(
            'Daftar volume project "' . $name . '" tidak cocok antara Docker host ini ('
            . ($local === [] ? 'kosong' : implode(', ', $local)) . ') dan server agent ('
            . ($remote === [] ? 'kosong' : implode(', ', $remote)) . ') — bukan host/daemon yang sama atau '
            . 'volume/container tidak cocok.'
        );
    }

    /**
     * @param array<int,string> $left
     * @param array<int,string> $right
     */
    private static function sameNames(array $left, array $right): bool
    {
        $left = array_values(array_unique(array_map('strval', $left)));
        $right = array_values(array_unique(array_map('strval', $right)));
        sort($left, SORT_STRING);
        sort($right, SORT_STRING);

        return $left === $right;
    }

    /**
     * Prasyarat app: legacy local + origin managed (penolakan sama dengan
     * `migrate`).
     *
     * @param array<string,mixed> $app
     * @throws InvalidArgumentException
     */
    private function assertLegacyManaged(array $app): void
    {
        if (!PlacementPolicy::isLegacyLocal($app)) {
            throw new InvalidArgumentException(
                'App "' . trim((string) ($app['name'] ?? ($app['id'] ?? '?'))) . '" bukan app legacy scope local '
                . '(server_id=' . AppStore::serverIdOf($app) . ') — `agentify` hanya untuk app di server lokal.'
            );
        }
        if (AppDirectory::isFolder($app)) {
            throw new InvalidArgumentException(
                'App mode folder project (origin=folder) memakai folder milik host ini — tidak bisa di-agentify.'
            );
        }
        if (ComposeSource::isImported($app)) {
            throw new InvalidArgumentException(
                'App hasil impor project compose eksternal (origin=imported) tidak dikelola Rames — tidak bisa di-agentify.'
            );
        }
    }

    /**
     * Bind di luar direktori app / source tak dikenal ⇒ tolak sebelum app
     * dihentikan (jalur yang sama dengan `migrate`).
     *
     * @param array<string,mixed> $app
     * @throws InvalidArgumentException
     */
    private function assertBindsMovable(array $app): void
    {
        try {
            (new MigrationFiles($this->appsPath, $this->repo()))->assertMovable($app);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Konflik nama/domain/prefix di scope server target (port dialokasikan
     * ulang dari rentang server itu, jadi tidak diperiksa di sini).
     *
     * @param array<string,mixed> $app
     * @throws InvalidArgumentException bentrok
     */
    private function assertServerAvailable(array $app, string $serverId): void
    {
        $appId = (string) ($app['id'] ?? '');
        $name = trim((string) ($app['name'] ?? ''));
        $apps = $this->apps()->all();

        if ($name !== '' && $this->apps()->nameExistsOnServer($name, $serverId)) {
            $owner = $this->apps()->findByNameOnServer($name, $serverId);
            if ((string) ($owner['id'] ?? '') !== $appId) {
                throw new InvalidArgumentException(
                    'Nama app "' . $name . '" sudah dipakai app lain di server agent ' . $serverId
                    . ' — agentify dibatalkan.'
                );
            }
        }

        $resolver = $this->resolver();
        $probe = $app;
        $probe['server_id'] = $serverId;
        $domains = [app_subdomain_of($probe, $resolver)];
        $custom = trim((string) ($app['custom_domain'] ?? ''));
        if ($custom !== '') {
            $domains[] = $custom;
        }
        foreach ((array) ($app['custom_domains'] ?? []) as $alias) {
            if (is_array($alias) && trim((string) ($alias['domain'] ?? '')) !== '') {
                $domains[] = trim((string) $alias['domain']);
            }
        }

        foreach (array_values(array_unique($domains)) as $domain) {
            $owner = AppDomains::ownerOf($apps, $domain, $appId, $serverId);
            if ($owner !== null) {
                throw new InvalidArgumentException(
                    'Domain ' . $domain . ' sudah dipakai app "' . (string) ($owner['app_name'] ?? '?')
                    . '" di server agent ' . $serverId . ' — agentify dibatalkan.'
                );
            }
        }

        $prefix = ContainerNames::normalizePrefix($app['container_prefix'] ?? '');
        if ($prefix !== '') {
            foreach ($apps as $other) {
                if (!is_array($other)
                    || (string) ($other['id'] ?? '') === $appId
                    || AppStore::serverIdOf($other) !== $serverId) {
                    continue;
                }
                if (ContainerNames::normalizePrefix($other['container_prefix'] ?? '') === $prefix) {
                    throw new InvalidArgumentException(
                        'Prefix container "' . $prefix . '" sudah dipakai app "' . (string) ($other['name'] ?? '?')
                        . '" di server agent ' . $serverId . ' — agentify dibatalkan.'
                    );
                }
            }
        }
    }

    /**
     * Baris server agent yang sah (ada, `kind=agent`, aktif, `base_url` benar).
     *
     * @return array<string,mixed>
     * @throws InvalidArgumentException
     */
    private function agentServer(string $serverId): array
    {
        try {
            $server = $this->resolver()->resolve($serverId);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Server tidak dikenal: ' . RelocationSupport::errorText($e), 0, $e);
        }

        $kind = strtolower(trim((string) ($server['kind'] ?? '')));
        if ($kind !== 'agent') {
            throw new InvalidArgumentException(
                'Server "' . $serverId . '" bukan server agent (kind=' . ($kind !== '' ? $kind : '-') . ') — '
                . 'agentify hanya menargetkan server agent.'
            );
        }
        if (!ServerResolver::isEnabled($server)) {
            throw new InvalidArgumentException('Server "' . $serverId . '" dinonaktifkan — aktifkan dulu.');
        }
        try {
            ServerResolver::baseUrl($server);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException('Konfigurasi server tidak valid: ' . RelocationSupport::errorText($e), 0, $e);
        }

        return $server;
    }

    /**
     * Fail-closed dukungan op migrasi pull oleh agent.
     *
     * @param array<string,mixed> $server
     * @throws InvalidArgumentException|RuntimeException
     */
    private function assertCapable(array $server): void
    {
        foreach (['migration_push', 'migration_pull'] as $op) {
            if (!in_array($op, DeployWorkerLauncher::MODES, true)) {
                throw new RuntimeException(
                    'Op "' . $op . '" belum ada di worker deploy kode ini — agentify dibatalkan (kesalahan implementasi).'
                );
            }
        }

        $report = AgentVersionGate::check($server, 'migration_pull');
        if (!$report['ok']) {
            throw new InvalidArgumentException(implode(' ', $report['errors']));
        }
        if (!in_array('migration_pull', $report['capabilities'], true)) {
            throw new InvalidArgumentException(
                'Server "' . trim((string) ($server['name'] ?? ($server['id'] ?? ''))) . '": agen belum melaporkan '
                . 'dukungan op `migration_pull` — perbarui agen di server itu lalu jalankan Test connection sebelum '
                . 'agentify (capabilities lama/kosong tidak ditebak).'
            );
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

    /**
     * Remap seleksi + riwayat backup dari scope local ke scope server agent.
     * Kegagalan metadata menjadi warning — data app sudah aman.
     *
     * @param array<int,string> $volumes
     * @return array<int,string>
     */
    private function remapBackups(string $serverId, string $appId, string $appName, array $volumes): array
    {
        if ($volumes === []) {
            return [];
        }

        $warnings = [];
        try {
            $selection = $this->selection ?? new BackupSelection();
            $result = $selection->remapToServer($serverId, $volumes);
            foreach ((array) ($result['skipped'] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $warnings[] = 'Seleksi backup volume "' . (string) ($row['volume'] ?? '') . '" tidak dipindahkan ('
                    . (string) ($row['reason'] ?? 'tidak diketahui') . ').';
            }
        } catch (\Throwable $e) {
            $warnings[] = 'Seleksi backup tidak bisa diremap ke scope server agent: ' . RelocationSupport::errorText($e);
        }

        try {
            $registry = $this->registry ?? new BackupRegistry();
            $result = $registry->remapToServer($serverId, $volumes, $appId, $appName);
            foreach ((array) ($result['skipped'] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $warnings[] = 'Riwayat backup volume "' . (string) ($row['volume'] ?? '') . '" tidak dipindahkan ('
                    . (string) ($row['reason'] ?? 'tidak diketahui') . ').';
            }
        } catch (\Throwable $e) {
            $warnings[] = 'Registry backup tidak bisa diremap ke scope server agent: ' . RelocationSupport::errorText($e);
        }

        return $warnings;
    }

    /**
     * Tulis rekaman run (JSON atomik). Best-effort: kegagalan menulis rekaman
     * tidak boleh menggagalkan agentify yang sudah berjalan.
     *
     * @param array<string,mixed> $record
     */
    private function writeRecord(string $runId, array $record): void
    {
        try {
            if (!is_dir($this->recordDir) && !@mkdir($this->recordDir, 0775, true) && !is_dir($this->recordDir)) {
                return;
            }
            (new JsonStore($this->recordDir . '/' . $runId . '.json'))->write($record);
        } catch (\Throwable) {
            // rekaman bersifat best-effort
        }
    }

    /**
     * @param array<string,mixed> $record
     */
    private function step(string $runId, string $stage, string $message, array &$record): void
    {
        $record['steps'][] = ['at' => date('c'), 'stage' => $stage, 'message' => $message];
        $this->writeRecord($runId, $record);
        $this->progress($runId, $stage, $message);
    }

    /** Callback logger untuk job agent (meneruskan baris log ke log run). */
    private function progressLogger(string $runId): callable
    {
        return function (string $stage, string $message) use ($runId): void {
            $this->progress($runId, $stage, $message);
        };
    }

    /** Tulis progres ke log run + teruskan ke logger pemanggil. */
    private function progress(string $runId, string $stage, string $message): void
    {
        try {
            if (is_dir($this->recordDir) || @mkdir($this->recordDir, 0775, true) || is_dir($this->recordDir)) {
                $line = trim(str_replace(["\r\n", "\r"], ' ', $stage . ' ' . $message));
                @file_put_contents(
                    $this->recordDir . '/' . $runId . '.log',
                    '[' . date('c') . '] ' . $line . PHP_EOL,
                    FILE_APPEND | LOCK_EX
                );
            }
        } catch (\Throwable) {
            // log bersifat best-effort
        }

        $this->logLine($stage, $message);
    }

    /** Logger pemanggil saja (tanpa I/O). */
    private function logLine(string $stage, string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($stage, $message);
        }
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
