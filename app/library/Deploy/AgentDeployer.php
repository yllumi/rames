<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Agent\AgentArtifactPackager;
use app\library\Agent\AgentClient;
use app\library\Agent\AgentError;
use app\library\Deploy\Remote\AgentAppInspectOps;
use app\library\Deploy\Remote\AgentBackupOps;
use app\library\Deploy\Remote\AgentContext;
use app\library\Deploy\Remote\AgentFileOps;
use app\library\Deploy\Remote\AgentJobRunner;
use app\library\Deploy\Remote\AgentMigrationOps;
use app\library\Deploy\Remote\AgentNetworkOps;
use app\library\Deploy\Remote\AgentNginxSslOps;
use app\library\Deploy\Remote\AgentPreflightOps;
use app\library\Deploy\Remote\AgentResticOps;
use app\library\Deploy\Remote\AgentSettingsOps;
use app\library\Deploy\Remote\AgentService;
use app\library\Deploy\Remote\AgentTerminalOps;
use app\library\Deploy\Remote\AgentUsageOps;
use app\library\Git\GitService;
use RuntimeException;

/**
 * Facade {@see DeployerInterface} untuk server **`kind=agent`** (multi-server F1):
 * seluruh method di sini **hanya** mendelegasikan ke kelas domain di
 * `app\library\Deploy\Remote`, kontrak publik (konstruktor/method/konstanta)
 * tidak berubah, dan konstanta yang pindah dialiaskan di sini.
 *
 * Invariant bersama kelas domain: operasi panjang = job async agent
 * ({@see AgentJobRunner}; log `$logger($stage,$message)` mulai `log_offset`);
 * state eksekusi ditarik dari agent ({@see AgentAppInspectOps}); artefak app
 * dipaketkan {@see AgentArtifactPackager} **sebelum** `POST /jobs`; Nginx/SSL,
 * berkas, backup, network, terminal/log, metrik/storage/Adminer, dan preflight
 * dieksekusi **di server agent** (tanpa jalur mundur ke `LocalDeployer`).
 * Seluruh properti `readonly` (tanpa state lintas-request).
 *
 * Catatan payload: `apply_ports` **memaketkan** override port (apply_limits
 * tidak), `teardown` membawa `forget: true`, dan `adopt` **bukan** deploy.
 */
final class AgentDeployer extends AgentService implements DeployerInterface
{
    /** Batas ukuran teks log per respons (byte) — dialias ke {@see AgentTerminalOps}. */
    public const MAX_LOG_BYTES = AgentTerminalOps::MAX_LOG_BYTES;

    // Konstanta yang pindah ke kelas domain — dialiaskan supaya `AgentDeployer::X` tetap sah.
    public const DEFAULT_POLL_INTERVAL_MS = AgentJobRunner::DEFAULT_POLL_INTERVAL_MS;
    public const MIN_POLL_INTERVAL_MS = AgentJobRunner::MIN_POLL_INTERVAL_MS;
    public const MAX_POLL_INTERVAL_MS = AgentJobRunner::MAX_POLL_INTERVAL_MS;
    public const MAX_POLL_FAILURES = AgentJobRunner::MAX_POLL_FAILURES;
    public const DEFAULT_TIMEOUT_SECONDS = AgentJobRunner::DEFAULT_TIMEOUT_SECONDS;
    public const MAX_TRANSFER_BYTES = AgentFileOps::MAX_TRANSFER_BYTES;
    public const DUMP_CHUNK_BYTES = AgentBackupOps::DUMP_CHUNK_BYTES;
    public const MAX_DUMP_BYTES = AgentBackupOps::MAX_DUMP_BYTES;

    private readonly AgentJobRunner $jobs;
    private readonly AgentFileOps $files;
    private readonly AgentNetworkOps $network;
    private readonly AgentNginxSslOps $nginxSsl;
    private readonly AgentBackupOps $backup;
    private readonly AgentMigrationOps $migration;
    private readonly AgentResticOps $restic;
    private readonly AgentSettingsOps $settings;
    private readonly AgentTerminalOps $terminal;
    private readonly AgentAppInspectOps $inspect;
    private readonly AgentUsageOps $usage;
    private readonly AgentPreflightOps $preflight;

    public function __construct(
        array $server,
        AgentClient $client,
        ?int $timeout = null,
        int $pollIntervalMs = self::DEFAULT_POLL_INTERVAL_MS,
        ?callable $sleep = null,
        ?callable $clock = null,
        ?AgentArtifactPackager $packager = null,
        ?string $adminerTempDir = null,
    ) {
        $configured = (int) config('deploy.deploy_timeout', self::DEFAULT_TIMEOUT_SECONDS);
        if ($configured <= 0) {
            $configured = self::DEFAULT_TIMEOUT_SECONDS;
        }

        $ctx = new AgentContext(
            server: $server,
            client: $client,
            timeout: $timeout !== null && $timeout > 0 ? $timeout : $configured,
            pollIntervalMs: max(
                self::MIN_POLL_INTERVAL_MS,
                min(self::MAX_POLL_INTERVAL_MS, $pollIntervalMs)
            ),
            sleep: $sleep !== null
                ? \Closure::fromCallable($sleep)
                : static function (int $microseconds): void {
                    usleep($microseconds);
                },
            clock: $clock !== null ? \Closure::fromCallable($clock) : static fn (): float => microtime(true),
            // Bawaan dibangun langsung (bukan lazy): konstruksinya hanya menyimpan
            // path — pembacaan config & disk terjadi saat `pack()` dipanggil.
            packager: $packager ?? new AgentArtifactPackager(),
            adminerTempDir: $adminerTempDir !== null ? rtrim($adminerTempDir, '/') : null,
        );

        $this->jobs = new AgentJobRunner($ctx);
        $this->files = new AgentFileOps($ctx);
        $this->network = new AgentNetworkOps($ctx);
        $this->nginxSsl = new AgentNginxSslOps($ctx, $this->jobs);
        $this->backup = new AgentBackupOps($ctx, $this->jobs);
        $this->migration = new AgentMigrationOps($ctx, $this->jobs);
        $this->restic = new AgentResticOps($ctx);
        $this->settings = new AgentSettingsOps($ctx);
        $this->terminal = new AgentTerminalOps($ctx);
        $this->inspect = new AgentAppInspectOps($ctx, $this->jobs);
        $this->usage = new AgentUsageOps($ctx);
        $this->preflight = new AgentPreflightOps($ctx);

        parent::__construct($ctx);
    }

    public function timeout(): int
    {
        return $this->ctx->timeout;
    }

    public function deploy(array $app, callable $logger): array
    {
        return $this->jobs->runJob('deploy', $app, $logger);
    }

    public function rebuild(array $app, callable $logger): array
    {
        return $this->jobs->runJob('rebuild', $app, $logger);
    }

    public function rollback(array $app, string $ref, callable $logger): array
    {
        $ref = trim($ref);
        if ($ref === '') {
            throw new RuntimeException($this->label() . ': rollback butuh ref commit.');
        }

        return $this->jobs->runJob('rollback', $app, $logger, ['ref' => $ref]);
    }

    /** Pindah branch **di agent**; `branch` baru dipasang setelah job sukses. */
    public function switchBranch(array $app, string $branch, callable $logger): array
    {
        ImportedApp::assertManageable($app, 'Pindah branch');
        if (!ComposeSource::isGit($app) || trim((string) ($app['repo_url'] ?? '')) === '') {
            throw new RuntimeException('Pindah branch hanya tersedia untuk app yang dibuat dari repo Git.');
        }
        $branch = GitService::validateBranchName($branch);

        $app = $this->jobs->runJob('switch_branch', $app, $logger, ['ref' => $branch]);
        $app['branch'] = $branch;

        return $app;
    }

    public function apply(array $app, callable $logger): array
    {
        return $this->jobs->runJob('apply', $app, $logger);
    }

    public function applyEnv(array $app, callable $logger): array
    {
        return $this->jobs->runJob('apply_env', $app, $logger);
    }

    public function applyLimits(array $app, callable $logger): array
    {
        return $this->jobs->runJob('apply_limits', $app, $logger);
    }

    public function applyPorts(array $app, callable $logger): array
    {
        return $this->jobs->runJob('apply_ports', $app, $logger);
    }

    /** Adopsi app lama di agent — **bukan deploy**; job ditunggu sampai selesai. */
    public function adopt(array $app, array $payload = [], ?callable $logger = null): array
    {
        return $this->jobs->dataJob('adopt', $app, $logger, $payload);
    }

    public function appInventory(): array
    {
        return $this->inspect->appInventory();
    }

    public function stop(array $app): void
    {
        $this->jobs->runJob('stop', $app, null);
    }

    public function start(array $app): void
    {
        $this->jobs->runJob('start', $app, null);
    }

    /** Teardown di agent (`docker compose down`); payload `forget: true` (§5.25). */
    public function teardown(array $app, ?array $preserveVolumes = null, ?callable $logger = null): void
    {
        $preserve = $preserveVolumes === null
            ? null
            : array_values(array_map('strval', $preserveVolumes));

        $this->jobs->runJob('teardown', $app, $logger, ['preserve_volumes' => $preserve, 'forget' => true]);
    }

    public function startServerJob(string $op, string $target, array $payload = [], ?callable $logger = null): array
    {
        return $this->jobs->startServerJob($op, $target, $payload, $logger);
    }

    /** Op tingkat server **sinkron** (job + polling), dipakai aksi domain parkir 5c. */
    public function runServerOp(string $op, string $target, array $payload = [], ?callable $logger = null): array
    {
        return $this->jobs->serverOpJob($op, $target, $payload, $logger);
    }

    public function serverJobProgress(string $jobId, int $offset = 0): array
    {
        return $this->jobs->serverJobProgress($jobId, $offset);
    }

    public function serverJobFailure(array $job, string $op): string
    {
        return $this->jobs->serverJobFailure($job, $op);
    }

    public function cancelJob(string $jobId): void
    {
        $this->jobs->cancelJob($jobId);
    }

    public static function isValidJobId(string $jobId): bool
    {
        return AgentJobRunner::isValidJobId($jobId);
    }

    public static function isTransientJobPollError(AgentError $error): bool
    {
        return AgentJobRunner::isTransientJobPollError($error);
    }

    public function getContainers(string $project): array
    {
        return $this->inspect->getContainers($project);
    }

    public function getContainersForApp(array $app): array
    {
        return $this->inspect->getContainersForApp($app);
    }

    public function appServices(array $app): array
    {
        return $this->inspect->appServices($app);
    }

    public function getProjectVolumes(string $project): array
    {
        return $this->inspect->getProjectVolumes($project);
    }

    public static function forApp(array $app, ?ServerResolver $resolver = null, ?AgentClient $client = null): ?self
    {
        $server = ($resolver ?? new ServerResolver())->resolveForApp($app);

        return self::forServer($server, $client);
    }

    public static function forServer(array $server, ?AgentClient $client = null): ?self
    {
        if (ServerResolver::isLocal($server)) {
            return null;
        }

        $deployer = DeployerFactory::createFor($server, $client);

        return $deployer instanceof self ? $deployer : null;
    }

    public static function containerRef(array $app, string $requested): ?string
    {
        return AgentAppInspectOps::containerRef($app, $requested);
    }

    public function containerLogs(array $app, string $container, int $tail, bool $timestamps = true): string
    {
        return $this->terminal->containerLogs($app, $container, $tail, $timestamps);
    }

    public function terminalOpen(array $app, string $container, array $opts): array
    {
        return $this->terminal->terminalOpen($app, $container, $opts);
    }

    public function terminalInput(array $app, string $token, string $data): void
    {
        $this->terminal->terminalInput($app, $token, $data);
    }

    public function terminalClose(array $app, string $token): void
    {
        $this->terminal->terminalClose($app, $token);
    }

    public function terminalStream(array $app, string $token): array
    {
        return $this->terminal->terminalStream($app, $token);
    }

    public function runCommand(
        array $app,
        string $container,
        string $command,
        int $timeout = 0,
        string $user = '',
    ): array {
        return $this->terminal->runCommand($app, $container, $command, $timeout, $user);
    }

    public function fileList(array $app, string $container, string $path): array
    {
        return $this->files->fileList($app, $container, $path);
    }

    public function fileRead(array $app, string $container, string $path): array
    {
        return $this->files->fileRead($app, $container, $path);
    }

    public function fileDownload(array $app, string $container, string $path): array
    {
        return $this->files->fileDownload($app, $container, $path);
    }

    public function fileWrite(array $app, string $container, string $path, string $text): array
    {
        return $this->files->fileWrite($app, $container, $path, $text);
    }

    public function fileMkdir(array $app, string $container, string $target): array
    {
        return $this->files->fileMkdir($app, $container, $target);
    }

    public function fileRename(array $app, string $container, string $from, string $to): array
    {
        return $this->files->fileRename($app, $container, $from, $to);
    }

    public function fileDelete(array $app, string $container, string $path): array
    {
        return $this->files->fileDelete($app, $container, $path);
    }

    public function fileMove(array $app, string $container, string $path, string $dir, ?string $name = null): array
    {
        return $this->files->fileMove($app, $container, $path, $dir, $name);
    }

    public function fileUpload(array $app, string $container, string $dir, string $localPath, string $name): array
    {
        return $this->files->fileUpload($app, $container, $dir, $localPath, $name);
    }

    public function fileExtract(array $app, string $container, string $dir, string $name, ?string $dest = null): array
    {
        return $this->files->fileExtract($app, $container, $dir, $name, $dest);
    }

    public function hostUsage(): array
    {
        return $this->usage->hostUsage();
    }

    public function containerStats(): array
    {
        return $this->usage->containerStats();
    }

    public function diskUsage(string $project): array
    {
        return $this->usage->diskUsage($project);
    }

    public function volumeUsage(): array
    {
        return $this->usage->volumeUsage();
    }

    public function dbContainers(): array
    {
        return $this->usage->dbContainers();
    }

    public function adminerForward(
        array $app,
        string $container,
        string $method,
        string $path,
        string $query,
        ?string $body,
        array $headers,
    ): array {
        return $this->usage->adminerForward($app, $container, $method, $path, $query, $body, $headers);
    }

    public static function adminerAgentPath(string $container, string $path): string
    {
        return AgentUsageOps::adminerAgentPath($container, $path);
    }

    public function adminerMaxBytes(): int
    {
        return $this->usage->adminerMaxBytes();
    }

    public function adminerTempDir(): string
    {
        return $this->usage->adminerTempDir();
    }

    public function pushAgentSettings(array $settings): array
    {
        return $this->settings->pushSettings($settings);
    }

    public function pushResticConfig(array $config): array
    {
        return $this->restic->pushConfig($config);
    }

    public function resticRepoAction(string $action): array
    {
        return $this->restic->repoAction($action);
    }

    /**
     * Konfigurasi repo restic **backup volume** di server agent
     * (`kind=volume`) — inisialisasi idempoten + probe.
     *
     * @param array<string,mixed> $config
     * @return array{action:string,repository:string,snapshots:int,config:array<string,mixed>}
     */
    public function applyVolumeBackupRepo(array $config): array
    {
        return $this->restic->applyVolumeConfig($config);
    }

    /**
     * Probe/inisialisasi repo restic backup volume di server agent.
     *
     * @return array{action:string,repository:string,snapshots:int}
     */
    public function volumeBackupRepoAction(string $action = 'status'): array
    {
        return $this->restic->volumeRepoAction($action);
    }

    public function networks(): array
    {
        return $this->network->networks();
    }

    public function networkDetail(string $id): array
    {
        return $this->network->networkDetail($id);
    }

    public function createNetwork(array $config): void
    {
        $this->network->createNetwork($config);
    }

    public function connectNetwork(string $id, string $container, string $alias = ''): void
    {
        $this->network->connectNetwork($id, $container, $alias);
    }

    public function disconnectNetwork(string $id, string $container): void
    {
        $this->network->disconnectNetwork($id, $container);
    }

    public function deleteNetwork(string $id): void
    {
        $this->network->deleteNetwork($id);
    }

    public function ensureWritable(): void
    {
        $this->preflight->ensureWritable();
    }

    public function assertAppTargetAvailable(array $app): void
    {
        $this->preflight->assertAppTargetAvailable($app);
    }

    /** Dokumen app dari agent (field non-rahasia); `[]` bila app tak dikenal agent. */
    public function appState(array $app): array
    {
        return $this->jobs->pullApp($app);
    }

    public function renderNginxConfig(array $app): string
    {
        return $this->nginxSsl->renderNginxConfig($app);
    }

    public function writeNginxConfig(array $app): void
    {
        $this->nginxSsl->writeNginxConfig($app);
    }

    public function removeNginxConfig(array $app): void
    {
        $this->nginxSsl->removeNginxConfig($app);
    }

    public function reloadNginx(array $app, ?callable $logger = null): void
    {
        $this->nginxSsl->reloadNginx($app, $logger);
    }

    public function issueSsl(array $app, string $domain, ?callable $logger = null): void
    {
        $this->nginxSsl->issueSsl($app, $domain, $logger);
    }

    public function revokeSsl(array $app, string $domain, ?callable $logger = null): void
    {
        $this->nginxSsl->revokeSsl($app, $domain, $logger);
    }

    public static function assertDomainBase(array $server, array $app = []): void
    {
        AgentNginxSslOps::assertDomainBase($server, $app);
    }

    public function backupVolumes(): array
    {
        return $this->backup->backupVolumes();
    }

    public function backupSnapshots(string $volume): array
    {
        return $this->backup->backupSnapshots($volume);
    }

    public function backupRun(array $app, string $volume, string $trigger = 'manual', ?callable $logger = null, ?string $mode = null): array
    {
        return $this->backup->backupRun($app, $volume, $trigger, $logger, $mode);
    }

    public function restoreVolume(array $app, string $volume, string $snapshot, ?callable $logger = null): array
    {
        return $this->backup->restoreVolume($app, $volume, $snapshot, $logger);
    }

    public function restoreArchivedVolume(
        string $volume,
        string $snapshot,
        string $targetName,
        ?callable $logger = null,
    ): array {
        return $this->backup->restoreArchivedVolume($volume, $snapshot, $targetName, $logger);
    }

    public function migrationPush(
        array $app,
        string $migrationId,
        bool $includeFiles = true,
        ?callable $logger = null,
        bool $includeVolumes = true,
        bool $includeAppDir = false,
    ): array {
        return $this->migration->migrationPush($app, $migrationId, $includeFiles, $logger, $includeVolumes, $includeAppDir);
    }

    public function migrationPull(
        array $app,
        string $migrationId,
        bool $includeFiles = true,
        ?callable $logger = null,
        bool $includeVolumes = true,
        bool $includeAppDir = false,
    ): array {
        return $this->migration->migrationPull($app, $migrationId, $includeFiles, $logger, $includeVolumes, $includeAppDir);
    }

    public function downloadDumpChunk(string $volume, int $offset, int $limit = self::DUMP_CHUNK_BYTES): array
    {
        return $this->backup->downloadDumpChunk($volume, $offset, $limit);
    }

    public function downloadDump(string $volume, ?callable $logger = null): array
    {
        return $this->backup->downloadDump($volume, $logger);
    }

    public function downloadDumpStream(string $volume): array
    {
        return $this->backup->downloadDumpStream($volume);
    }

    public function dbDump(array $app, string $volume, ?callable $logger = null): array
    {
        $volume = AgentBackupOps::assertVolumeName($volume);

        return $this->jobs->dataJob('db_dump', $app, $logger, ['volume' => $volume]);
    }

    /** Kode respons UI: 404 tetap 404 (app/sesi tak ada di agent), sisanya 502. */
    public static function failureCode(\Throwable $e): int
    {
        return $e instanceof AgentError && $e->reason === AgentError::NOT_FOUND ? 404 : 502;
    }
}
