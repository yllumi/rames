<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentClient;
use app\library\Backup\BackupRegistry;
use app\library\Backup\BackupSelection;
use app\library\Deploy\AppDirectory;
use app\library\Deploy\ServerResolver;
use app\library\Docker\DockerClient;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * **Localize** app dari server agent ke scope `local` pada **host/daemon yang
 * sama** (konsolidasi dashboard baru + agent B yang berjalan di satu Docker
 * daemon).
 *
 * @deprecated Dashboard tidak lagi menjadi target deploy — `localize`
 *             berlawanan arah dengan aturan produk (arah resmi `agentify`
 *             menyusul). Subcommand CLI `localize` menolak dengan exit 2;
 *             kelas ini dipertahankan hanya untuk kompatibilitas/tes.
 *
 * Kelas ini **hanya kerangka orkestrasi**; tiap tahap ada di kolaborator
 * stateless yang disuntik lewat konstruktor:
 *  - {@see LocalizeProof} — bukti host/daemon sama, ketersediaan scope `local`,
 *    dan validasi server agent (semua **sebelum** efek samping apa pun);
 *  - {@see LocalizePorts} — rencana/alokasi host port + metadata port;
 *  - {@see LocalizeRollback} — snapshot state, switch `server_id`, hapus
 *    container lokal, rollback, dan guard app sibuk;
 *  - {@see LocalizeProgress} — rekaman `.json`/`.log` + direktori app lokal;
 *  - {@see LocalizeBackups} — remap entri backup ke scope local.
 *
 * Bedanya dengan {@see MigrationService}: target bukan host lain, jadi named
 * volume tidak perlu dipindahkan — nama project compose app tidak berubah
 * sehingga volume lama otomatis dipakai deploy lokal. Yang dipindahkan hanya
 * berkas bind (`migration_push`/`migration_pull` files-only,
 * `include_app_dir=true`, `include_volumes=false`); `.git` hanya dikecualikan
 * untuk app mode compose. Bukti host/daemon sama wajib sebelum efek samping
 * ({@see LocalizeProof::proveSameHost()}); bila tidak terbukti ⇒ app ditolak
 * tanpa efek samping, sedangkan galat konektivitas Engine/agent dilempar apa
 * adanya (disanitasi) dan app masuk `failed`.
 *
 * Alur apply per app (sequential; downtime terjadwal): stop → push berkas →
 * switch `server_id=local` (metadata dipertahankan) → hapus container sumber
 * (volume tidak disentuh) → pull berkas → tulis override host port → deploy
 * lokal → tarik state lokal → remap backup. Lock per app ({@see MigrationLock})
 * dan guard app sibuk dijaga; lock selalu dilepas di `finally`. Tanpa secret di
 * argv/log/rekaman.
 *
 * Agen versi lama yang belum mengenal `include_volumes` tetap mem-backup named
 * volume meski control plane mengirim `false` — tidak merusak apa pun (hanya
 * snapshot berlebih; volume sumber tidak pernah dihapus).
 */
final class LocalizeService
{
    /** Ringkasan/rekaman: app hanya direncanakan (`--dry-run`). */
    public const STATUS_PLANNED = 'planned';

    /** Ringkasan/rekaman: app berhasil dilokalkan. */
    public const STATUS_DONE = 'done';

    /** Ringkasan/rekaman: app gagal (mungkin sudah di-rollback). */
    public const STATUS_ERROR = 'error';

    /** Stage app selama apply (`stage=localizing`). */
    public const STAGE = 'localizing';

    /** Stage penanda rollback yang belum berhasil menarik state agent. */
    public const STAGE_ROLLBACK = 'localizing_rollback';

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

    /** Kolaborator stateless per run (bukan cache lintas-request). */
    private readonly LocalizeProof $proofCheck;
    private readonly LocalizePorts $portPlanner;
    private readonly LocalizeRollback $rollbackRunner;
    private readonly LocalizeProgress $runLog;
    private readonly LocalizeBackups $backupMapper;

    /**
     * Penanda rollback per app pada satu run (dibaca `localize()` saat menyusun
     * ringkasan `failed`). Instance hidup per run, bukan state lintas-request.
     *
     * @var array<string,bool>
     */
    private array $lastRolledBack = [];

    /**
     * @param AppStore|null          $apps       store app control plane
     * @param ServerStore|null       $servers    registry server
     * @param MigrationRepo|null     $repo       repo restic migrasi (control plane)
     * @param AgentClient|null       $client     klien agent (seam uji)
     * @param DockerClient|null      $docker     Engine **host ini** (seam uji)
     * @param MigrationLock|null     $lock       lock per app; null = direktori migrasi
     * @param callable|null          $localSide  factory sisi lokal: `fn(array $app): MigrationSide`
     * @param callable|null          $agentSide  factory sisi agent: `fn(array $server, array $app): MigrationSide`
     * @param callable|null          $logger     `fn(string $stage, string $message): void`
     * @param string|null            $recordDir  direktori rekaman; null = `runtime/relocate/localize`
     * @param BackupSelection|null   $selection  seleksi backup (seam uji)
     * @param BackupRegistry|null    $registry   registry backup (seam uji)
     * @param string|null            $appsPath   akar direktori app; null = `deploy.apps_path`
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
        $this->recordDir = rtrim($dir !== '' ? $dir : runtime_path('relocate/localize'), '/');
        if ($this->recordDir === '' || $this->recordDir === '/') {
            throw new InvalidArgumentException('Direktori rekaman localize tidak sah.');
        }

        $this->selection = $selection;
        $this->registry = $registry;

        $path = trim((string) $appsPath);
        $this->appsPath = $path !== '' ? rtrim($path, '/') : null;

        $this->runLog = new LocalizeProgress($this->recordDir, $this->logger);
        $this->proofCheck = new LocalizeProof($this->apps, $this->servers, $this->docker, $this->client);
        $this->portPlanner = new LocalizePorts($this->apps);
        $this->rollbackRunner = new LocalizeRollback($this->apps, $this->docker, $this->runLog);
        $this->backupMapper = new LocalizeBackups($this->selection, $this->registry);
    }

    /**
     * Lokalkan app milik satu server agent ke scope `local`.
     *
     * @param array{server_id?:mixed,app_id?:mixed,dry_run?:mixed} $options
     * @return array{localized:array<int,array<string,mixed>>,skipped:array<int,array<string,mixed>>,failed:array<int,array<string,mixed>>,warnings:array<int,string>,dry_run:bool}
     * @throws InvalidArgumentException konfigurasi/server tidak sah (tanpa efek samping)
     */
    public function localize(array $options): array
    {
        $serverId = is_scalar($options['server_id'] ?? null) ? trim((string) $options['server_id']) : '';
        $appId = is_scalar($options['app_id'] ?? null) ? trim((string) $options['app_id']) : '';
        $dryRun = (bool) ($options['dry_run'] ?? false);

        if ($serverId === '') {
            throw new InvalidArgumentException('`--server=<id>` wajib diisi untuk localize.');
        }
        if ($serverId === ServerStore::LOCAL_ID) {
            throw new InvalidArgumentException(
                'Server `local` tidak bisa dilokalkan — app sudah berada di scope local.'
            );
        }

        // Fail-fast tingkat server: tanpa agent yang siap, tidak satu app pun
        // boleh disentuh (termasuk penulisan server_id/stop container).
        $server = $this->proofCheck->agentServer($serverId);
        $this->proofCheck->assertCapable($server);
        $this->repo()->assertConfigured();

        $summary = [
            'localized' => [],
            'skipped' => [],
            'failed' => [],
            'warnings' => [],
            'dry_run' => $dryRun,
        ];

        $resolver = $this->resolver();
        $localServer = $this->proofCheck->localServer($resolver);

        if ($appId !== '') {
            $app = $this->apps()->find($appId);
            if ($app === null) {
                $summary['failed'][] = [
                    'app' => $appId,
                    'name' => '',
                    'error' => 'App tidak ditemukan di dashboard ini.',
                ];

                return $summary;
            }
            $apps = [$app];
        } else {
            $apps = [];
            foreach ($this->apps()->all() as $candidate) {
                if (is_array($candidate) && AppStore::serverIdOf($candidate) === $serverId) {
                    $apps[] = $candidate;
                }
            }
        }

        if ($apps === []) {
            $summary['warnings'][] = 'Tidak ada app milik server "' . $serverId . '" yang perlu dilokalkan.';

            return $summary;
        }

        foreach ($apps as $app) {
            $id = is_scalar($app['id'] ?? null) ? trim((string) $app['id']) : '';
            $name = is_scalar($app['name'] ?? null) ? trim((string) $app['name']) : '';
            if ($id === '') {
                continue;
            }

            $fresh = $this->apps()->find($id);
            if ($fresh === null) {
                $summary['failed'][] = ['app' => $id, 'name' => $name, 'error' => 'App tidak ditemukan di dashboard ini.'];
                continue;
            }

            $reason = $this->rollbackRunner->rejectReason($fresh, $serverId);
            if ($reason !== null) {
                $summary['skipped'][] = ['app' => $id, 'name' => $name, 'reason' => $reason];
                continue;
            }

            // Lock diambil **sebelum** catch per app: kegagalan setup I/O lock
            // (direktori tak bisa dibuat/dibuka) adalah masalah konfigurasi dan
            // harus lolos ke CLI sebagai exit 2 — bukan `failed` (exit 1).
            // Hanya lock yang sudah dipegang proses lain (busy) yang di-skip.
            $lockHandle = null;
            if (!$dryRun) {
                try {
                    $lockHandle = $this->lock()->acquire($id);
                } catch (MigrationBusyException $e) {
                    $summary['skipped'][] = ['app' => $id, 'name' => $name, 'reason' => RelocationSupport::errorText($e)];
                    continue;
                }
            }

            try {
                $row = $this->localizeOne($fresh, $server, $serverId, $resolver, $localServer, $dryRun, $summary['warnings']);
                if (($row['skipped'] ?? false) === true) {
                    $summary['skipped'][] = ['app' => $id, 'name' => $name, 'reason' => (string) ($row['reason'] ?? 'busy')];
                    continue;
                }
                $summary['localized'][] = $row;
            } catch (MigrationBusyException $e) {
                $summary['skipped'][] = ['app' => $id, 'name' => $name, 'reason' => RelocationSupport::errorText($e)];
            } catch (\Throwable $e) {
                $summary['failed'][] = [
                    'app' => $id,
                    'name' => $name,
                    'error' => RelocationSupport::errorText($e),
                    'rolled_back' => (bool) ($this->lastRolledBack[$id] ?? false),
                ];
            } finally {
                if ($lockHandle !== null) {
                    $this->lock()->release($lockHandle);
                }
            }
        }

        return $summary;
    }

    /**
     * Preflight + apply satu app.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $server
     * @param array<string,mixed> $localServer
     * @param array<int,string>   $warnings (by ref, ditambahkan warning non-fatal)
     * @return array<string,mixed> baris ringkasan `localized`/`skipped`
     * @throws MigrationBusyException lock per app dipegang proses lain
     */
    private function localizeOne(
        array $app,
        array $server,
        string $serverId,
        ServerResolver $resolver,
        array $localServer,
        bool $dryRun,
        array &$warnings,
    ): array {
        $appId = (string) $app['id'];
        $name = trim((string) ($app['name'] ?? ''));

        $this->rollbackRunner->assertNotBusy($app);
        $this->proofCheck->assertLocalAvailable($app, $resolver);

        $agent = $this->proofCheck->agentFor($server);
        // Engine/agent tak terjangkau dilempar sebagai galat konektivitas apa
        // adanya (disanitasi); pesan "bukan host/daemon yang sama" HANYA untuk
        // perbedaan nama container/volume.
        $proof = $this->proofCheck->proveSameHost($app, $agent, $server);

        $dir = AppDirectory::of($app, $this->appsPath);
        $plan = $this->portPlanner->planPorts($app, $localServer, $dir);
        $warnings = array_merge($warnings, $plan['warnings']);

        if ($dryRun) {
            $this->runLog->logLine('plan', 'Rencana localize "' . $name . '" (dry-run) — tidak ada yang ditulis/dihapus.');

            return [
                'app' => $appId,
                'name' => $name,
                'server_id' => $serverId,
                'status' => self::STATUS_PLANNED,
                'run_status' => self::STATUS_PLANNED,
                'containers' => $proof['containers'],
                'volumes' => $proof['volumes'],
                'ports' => $plan['ports'],
                'downtime' => true,
                'message' => 'Rencana: stop app, snapshot berkas, pindah ke local, hapus container sumber, '
                    . 'deploy ulang di local. Named volume tidak disentuh.',
                'warning' => implode(' ', $plan['warnings']),
            ];
        }

        $runId = bin2hex(random_bytes(8));
        $this->lastRolledBack[$appId] = false;

        $record = [
            'id' => $runId,
            'app_id' => $appId,
            'name' => $name,
            'from' => $serverId,
            'to' => ServerStore::LOCAL_ID,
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
        $this->runLog->writeRecord($runId, $record);

        $localSide = $this->localSide !== null ? ($this->localSide)($app) : new LocalMigrationSide();
        $agentSide = $this->agentSide !== null ? ($this->agentSide)($server, $app) : new AgentMigrationSide($agent);

        $previous = $this->rollbackRunner->stateSnapshot($app);
        $sourceStopped = false;
        $switched = false;
        $localDoc = [];

        try {
            $this->runLog->step($runId, 'stop', 'Menghentikan app "' . $name . '" di server agent (' . $serverId . ') ...', $record);
            $agentSide->stop($app);
            $sourceStopped = true;

            $this->runLog->step($runId, 'push', 'Mengirim snapshot berkas app (tanpa volume) ke repo migrasi ...', $record);
            $snapshots = $agentSide->pushData($app, $runId, true, $this->runLog->progressLogger($runId), false, true);
            // Fail-fast: agent lama mengabaikan `include_app_dir`, sehingga push
            // mengembalikan `status: skipped` dan direktori app lokal nanti kosong.
            // Jangan lanjut ke switch/deploy — gejalanya menyesatkan ("Base compose
            // tidak ditemukan") dan langsung menunjuk agent yang perlu diperbarui.
            $this->assertFilesTransferred($snapshots['files'] ?? [], 'push', $serverId);
            $record['snapshots'] = $snapshots;
            $this->runLog->writeRecord($runId, $record);

            $this->runLog->step($runId, 'switch', 'Memindahkan app ke scope local ...', $record);
            $localDoc = $this->rollbackRunner->switchToLocal($appId, $runId);
            $switched = true;

            $this->runLog->step($runId, 'containers', 'Menghapus container sumber di Engine lokal (volume dipertahankan) ...', $record);
            $this->rollbackRunner->removeLocalContainers($name);

            $this->runLog->step($runId, 'prepare', 'Menyiapkan direktori app lokal ...', $record);
            $this->runLog->ensureDir($dir);

            $this->runLog->step($runId, 'pull', 'Memulihkan berkas app di direktori lokal ...', $record);
            $pulled = $localSide->pullData($localDoc, $runId, true, $this->runLog->progressLogger($runId), false, true);
            // Sama seperti push: `skipped`/snapshot kosong berarti berkas app
            // tidak pernah dipulihkan — hentikan sebelum alokasi port/deploy.
            $this->assertFilesTransferred($pulled['files'] ?? [], 'pull', $serverId);

            $this->runLog->step($runId, 'ports', 'Mengalokasikan host port dari rentang server local ...', $record);
            // Rencana port dihitung ulang di dalam lock (setelah container
            // sumber hilang) memakai dokumen lokal terbaru — meminimalkan
            // balapan port dengan localize app lain yang berjalan paralel.
            $localApp = $this->apps()->find($appId) ?? $localDoc;
            $applyPlan = $this->portPlanner->planPorts($localApp, $localServer, $dir);
            $warnings = array_merge($warnings, $applyPlan['warnings']);
            if ($applyPlan['warnings'] !== []) {
                $record['warnings'] = $warnings;
            }
            $deployDoc = $this->portPlanner->writeLocalPorts($appId, $dir, $applyPlan['rows'], $applyPlan['ports'], $record);
            $record['plan']['ports'] = is_array($deployDoc['host_ports'] ?? null) ? $deployDoc['host_ports'] : [];

            $this->runLog->step($runId, 'deploy', 'Deploy app di server lokal ...', $record);
            $patch = $localSide->deploy($deployDoc, $this->runLog->progressLogger($runId));
            $localDoc = $this->rollbackRunner->applyState($appId, $localDoc, $patch);

            $this->runLog->step($runId, 'verify', 'Memverifikasi container & menarik state lokal ...', $record);
            $state = $this->rollbackRunner->localState($name, $localDoc);
            if (($state['status'] ?? '') !== 'running') {
                throw new RuntimeException(
                    'Container app tidak berjalan setelah deploy lokal (status: '
                    . (string) ($state['status'] ?? '-') . ') — localize dibatalkan.'
                );
            }

            // Host port rencana vs port yang benar-benar dipublikasikan container:
            // perbedaan berarti vhost bisa menunjuk port mati. Metadata disesuaikan
            // ke kenyataan dan operator diberi warning (deploy/reload berikutnya).
            $hostPortsWarning = $this->portPlanner->syncHostPorts($appId, $localDoc, $state);
            if ($hostPortsWarning !== null) {
                $warnings[] = $hostPortsWarning;
                $record['warnings'] = $warnings;
            }
            $localDoc = $this->rollbackRunner->applyState($appId, $localDoc, $state);

            $this->runLog->step($runId, 'backup', 'Memindahkan entri backup ke scope local ...', $record);
            $backupWarnings = $this->backupMapper->remap($serverId, $appId, $name, $proof['volumes']);
            $warnings = array_merge($warnings, $backupWarnings);
            if ($backupWarnings !== []) {
                $record['warnings'] = $warnings;
            }

            $this->runLog->progress($runId, 'done', 'App "' . $name . '" berhasil dilokalkan.');

            $record['status'] = self::STATUS_DONE;
            $record['server_id'] = ServerStore::LOCAL_ID;
            $record['warnings'] = $warnings;
            $record['finished_at'] = date('c');
            $this->runLog->writeRecord($runId, $record);

            return [
                'app' => $appId,
                'name' => $name,
                'server_id' => ServerStore::LOCAL_ID,
                'status' => (string) ($localDoc['status'] ?? 'running'),
                'run_status' => self::STATUS_DONE,
                'containers' => is_array($localDoc['containers'] ?? null) ? $localDoc['containers'] : [],
                'host_ports' => is_array($localDoc['host_ports'] ?? null) ? $localDoc['host_ports'] : [],
                'snapshots' => $snapshots,
                'message' => 'App dilokalkan ke server lokal.',
                'warning' => implode(' ', $warnings),
            ];
        } catch (\Throwable $e) {
            $error = RelocationSupport::errorText($e);
            $this->runLog->progress($runId, 'error', $error);

            if (!$switched) {
                // Belum ada perubahan record: kembalikan app agent agar tidak
                // tertinggal mati bila kegagalan terjadi setelah stop/push.
                if ($sourceStopped) {
                    try {
                        $agentSide->start($app);
                    } catch (\Throwable $restart) {
                        $warnings[] = 'App agent gagal dijalankan kembali: ' . RelocationSupport::errorText($restart);
                    }
                }
            } else {
                $warnings = array_merge(
                    $warnings,
                    $this->rollbackRunner->rollback($appId, $serverId, $name, $previous, $agentSide, $runId)
                );
                $this->lastRolledBack[$appId] = true;
            }

            $record['status'] = self::STATUS_ERROR;
            $record['server_id'] = $switched ? ServerStore::LOCAL_ID : $serverId;
            $record['error'] = $error;
            $record['warnings'] = $warnings;
            $record['rolled_back'] = $switched;
            $record['finished_at'] = date('c');
            $this->runLog->writeRecord($runId, $record);

            if ($switched) {
                throw new RuntimeException($error . ' (rollback dijalankan: app kembali ke server ' . $serverId . ')', 0, $e);
            }

            throw $e;
        }
    }

    /**
     * Pastikan push/pull berkas app benar-benar terjadi.
     *
     * Agent versi lama yang belum mengenal `include_app_dir` menjalankan
     * perilaku lama dan mengembalikan `status: skipped` (atau snapshot kosong);
     * localize **tidak boleh** diam-diam lanjut — direktori app lokal akan kosong
     * dan deploy gagal dengan pesan yang tidak menunjuk sebab. Pesan galat tidak
     * memuat kredensial apa pun, hanya id server.
     *
     * @param array<string,mixed> $files hasil `MigrationFiles::push()/pull()`
     */
    private function assertFilesTransferred(array $files, string $direction, string $serverId): void
    {
        $verb = $direction === 'push'
            ? 'mengirim berkas app ke repo migrasi'
            : 'memulihkan berkas app di server lokal';

        // Hasil data job kosong = agent tidak mengembalikan `result` sama sekali
        // (respons job agent lama tidak memuat hasil mesin). Jangan salah
        // menyimpulkan "snapshot kosong": worker bisa saja sudah membuat
        // snapshot — yang hilang adalah laporannya. Tetap fatal: deploy
        // direktori kosong tidak boleh lolos.
        if ($files === []) {
            throw new RuntimeException(
                'Gagal ' . $verb . ' (agent tidak melaporkan hasil migrasi) — agent ' . $serverId
                . ' kemungkinan masih versi lama (belum mengembalikan hasil job migrasi). '
                . 'Perbarui kode agent di server itu lalu ulangi localize.'
            );
        }

        $status = is_string($files['status'] ?? null) ? strtolower($files['status']) : '';
        $snapshot = $files['snapshot'] ?? null;
        $hasSnapshot = is_string($snapshot) && $snapshot !== '';

        if ($status !== 'skipped' && $hasSnapshot) {
            return;
        }

        $statusSafe = (string) preg_replace('/[^a-z0-9_-]/', '', $status);
        $statusSafe = substr($statusSafe, 0, 32);
        $detail = $statusSafe !== '' && $statusSafe !== 'ok'
            ? 'status: ' . $statusSafe
            : 'snapshot kosong';

        throw new RuntimeException(
            'Gagal ' . $verb . ' (' . $detail . ') — agent ' . $serverId
            . ' kemungkinan masih versi lama (belum mendukung include_app_dir). '
            . 'Perbarui kode agent di server itu lalu ulangi localize.'
        );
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

    private function lock(): MigrationLock
    {
        return $this->lock ?? new MigrationLock();
    }
}
