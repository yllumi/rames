<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentAppProjection;
use app\library\Agent\AgentClient;
use app\library\Agent\AgentError;
use app\library\Backup\BackupRegistry;
use app\library\Backup\BackupSelection;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\AppDirectory;
use app\library\Deploy\ComposeOverrides;
use app\library\Deploy\ComposeSource;
use app\library\Deploy\ContainerNames;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Deploy\PortOverrides;
use app\library\Deploy\ServerResolver;
use app\library\Docker\AppContainers;
use app\library\Docker\AppPorts;
use app\library\Docker\DockerClient;
use app\library\Docker\PortManager;
use app\library\Domain\AppDomains;
use app\library\Storage\AppStore;
use app\library\Storage\JsonStore;
use app\library\Storage\ServerStore;
use app\library\Update\AgentVersionGate;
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
 * Bedanya dengan {@see MigrationService}: target bukan host lain, jadi data
 * **named volume** tidak perlu dipindahkan — nama project compose app tidak
 * berubah, sehingga volume lama otomatis dipakai deploy lokal. Yang dipindahkan
 * hanya **berkas bind** (`migration_push` files-only → `migration_pull`
 * files-only). Bukti bahwa host/daemon memang sama **wajib** sebelum efek
 * samping apa pun (preflight):
 *
 *  - Docker lokal punya ≥1 container project `app.name`, dan **himpunan nama
 *    container** sama dengan `containers[].container_name` dari state agent
 *    (`GET /apps/{id}`);
 *  - nama volume project lokal (`com.docker.compose.project=<name>`) sama
 *    dengan daftar volume project agent (`GET /volumes?project=<name>`).
 *
 * Bila salah satu tidak terbukti ⇒ app ditolak (tanpa efek samping) dengan
 * pesan "bukan host/daemon yang sama atau volume/container tidak cocok".
 * Galat **konektivitas** Engine/agent tidak disamarkan menjadi mismatch; pesannya
 * menyebut sumbernya (disanitasi) dan app masuk `failed`.
 *
 * **Batasan kompatibilitas agen (dicatat untuk Docs Architect):** agen versi
 * lama yang belum mengenal `include_volumes` tetap menjalankan perilaku lama
 * (ikut mem-backup named volume) meskipun control plane mengirim `false`. Ini
 * **tidak merusak** apa pun — hanya snapshot volume yang berlebih di repo
 * migrasi; volume sumber tidak pernah dihapus dan `localize` di sisi lokal tetap
 * tidak memanggil `MigrationVolumes`. Tidak ada gate versi baru yang ditambahkan
 * untuk ini (gate lama tetap fail-closed bila op tidak dilaporkan).
 *
 * **Cakupan berkas = seluruh direktori app** (`include_app_dir=true`). Pada host
 * yang sama pun root app agent (`<apps_path agent>/<name>`) ≠ root app lokal
 * (`<apps_path dashboard>/<name>`), dan container dashboard hanya me-mount
 * `${PWD}` (direktori instalasi dashboard) — jadi menyalin langsung dari
 * direktori agent tidak mungkin. Snapshot restic lewat agent adalah satu-satunya
 * jalur. Karena source compose app bisa tidak punya `volumes:` sama sekali
 * (mis. build context Next.js `build: .`), daftar bind saja tidak cukup: push
 * dan pull memakai mode direktori penuh. `.git` **hanya** dikecualikan untuk app
 * mode compose (`ComposeSource::isCompose()`); app berbasis repo Git ikut
 * membawa `.git` agar direktori tujuan tetap sah sebagai clone
 * (`AgentArtifactMaterializer::ensureRepoClone()`) dan bisa `git pull`/rollback.
 * Named volume tetap tidak disalin (`include_volumes=false`).
 *
 * Alur apply per app (sequential; downtime terjadwal):
 *
 *  1. stop app di agent (job `stop`);
 *  2. `migration_push` **files-only** (`include_volumes=false`) dengan
 *     `include_app_dir=true` (seluruh direktori app) → snapshot
 *     `migration:<id>`;
 *  3. pindah `server_id` → `local` (atomik); metadata (`subdomain`,
 *     `custom_domain(s)`, `primary_*`, `container_prefix`, SSL, `limits`,
 *     `env`, `repo_url`) **dipertahankan**; `status=unknown`,
 *     `stage=localizing`, `containers=[]`, `host_ports` dihapus;
 *  4. hapus **container** sumber lewat Engine lokal (stop + remove
 *     `force=true, removeVolumes=false`) — volume/network **tidak pernah**
 *     dihapus;
 *  5. siapkan direktori app lokal lalu pull berkas (seluruh direktori app,
 *     `LocalMigrationSide` files-only + `include_app_dir=true`);
 *  6. alokasikan ulang host port dari rentang server **local** (port lama
 *     dipertahankan bila masih di rentang & bebas), tulis override port, lalu
 *     deploy lokal (`DeployerFactory`/`LocalDeployer` — vhost ditulis ulang);
 *  7. verifikasi container berjalan + tarik state lokal (`containers`,
 *     `status`, `host_ports`) — sumber yang sama dengan
 *     `ReconcileService` jalur lokal;
 *  8. remap entri `BackupSelection`/`BackupRegistry` `{serverId}::{volume}` →
 *     `{volume}` **hanya** untuk volume app ini (kunci tujuan yang sudah ada
 *     tidak ditimpa; kegagalan ⇒ warning, bukan rollback data).
 *
 * **Rollback**:
 *  - gagal sebelum switch ⇒ app di-`start` lagi di agent, tidak ada perubahan
 *    record;
 *  - gagal setelah switch ⇒ `server_id` kembali ke agent + state lama
 *    dipulihkan, container lokal dihapus (tanpa volume), agent di-deploy ulang
 *    (`deploy`) lalu di-`start`, dan state agent ditarik kembali. Direktori app
 *    lokal **tidak** dihapus: pada host yang sama path itu kemungkinan besar
 *    berisi data bind milik app agent (menghapusnya justru kehilangan data).
 *
 * Lock per app ({@see MigrationLock}, direktori yang sama dengan migrasi) dan
 * guard app sibuk (`status=deploying`, `stage=migration|localizing`) dijaga;
 * lock selalu dilepas di `finally`. Tanpa secret di argv/log/rekaman: hanya
 * nama app/container/volume dan nomor port.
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

    /** Plafon panjang pesan galat di ringkasan (tanpa newline). */
    private const MAX_ERROR_LENGTH = 500;

    /**
     * Field state yang dipulihkan saat rollback. `host_ports` ditangani
     * terpisah (snapshot + unset lalu tulis ulang) — sama dengan
     * `MigrationService::STATE_FIELDS`.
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
        $server = $this->agentServer($serverId);
        $this->assertCapable($server);
        $this->repo()->assertConfigured();

        $summary = [
            'localized' => [],
            'skipped' => [],
            'failed' => [],
            'warnings' => [],
            'dry_run' => $dryRun,
        ];

        $resolver = $this->resolver();
        $localServer = $this->localServer($resolver);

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

            $reason = $this->rejectReason($fresh, $serverId);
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
                    $summary['skipped'][] = ['app' => $id, 'name' => $name, 'reason' => $this->errorText($e)];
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
                $summary['skipped'][] = ['app' => $id, 'name' => $name, 'reason' => $this->errorText($e)];
            } catch (\Throwable $e) {
                $summary['failed'][] = [
                    'app' => $id,
                    'name' => $name,
                    'error' => $this->errorText($e),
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

        $this->assertNotBusy($app);
        $this->assertLocalAvailable($app, $resolver);

        $agent = $this->agentFor($server);
        // Engine/agent tak terjangkau dilempar sebagai galat konektivitas apa
        // adanya (disanitasi); pesan "bukan host/daemon yang sama" HANYA untuk
        // perbedaan nama container/volume.
        $proof = $this->proveSameHost($app, $agent, $server);

        $dir = AppDirectory::of($app, $this->appsPath);
        $plan = $this->planPorts($app, $localServer, $dir);
        $warnings = array_merge($warnings, $plan['warnings']);

        if ($dryRun) {
            $this->logLine('plan', 'Rencana localize "' . $name . '" (dry-run) — tidak ada yang ditulis/dihapus.');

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
        $this->writeRecord($runId, $record);

        $localSide = $this->localSide !== null ? ($this->localSide)($app) : new LocalMigrationSide();
        $agentSide = $this->agentSide !== null ? ($this->agentSide)($server, $app) : new AgentMigrationSide($agent);

        $previous = $this->stateSnapshot($app);
        $sourceStopped = false;
        $switched = false;
        $localDoc = [];

        try {
            $this->step($runId, 'stop', 'Menghentikan app "' . $name . '" di server agent (' . $serverId . ') ...', $record);
            $agentSide->stop($app);
            $sourceStopped = true;

            $this->step($runId, 'push', 'Mengirim snapshot berkas app (tanpa volume) ke repo migrasi ...', $record);
            $snapshots = $agentSide->pushData($app, $runId, true, $this->progressLogger($runId), false, true);
            // Fail-fast: agent lama mengabaikan `include_app_dir`, sehingga push
            // mengembalikan `status: skipped` dan direktori app lokal nanti kosong.
            // Jangan lanjut ke switch/deploy — gejalanya menyesatkan ("Base compose
            // tidak ditemukan") dan langsung menunjuk agent yang perlu diperbarui.
            $this->assertFilesTransferred($snapshots['files'] ?? [], 'push', $serverId);
            $record['snapshots'] = $snapshots;
            $this->writeRecord($runId, $record);

            $this->step($runId, 'switch', 'Memindahkan app ke scope local ...', $record);
            $localDoc = $this->switchToLocal($appId, $runId);
            $switched = true;

            $this->step($runId, 'containers', 'Menghapus container sumber di Engine lokal (volume dipertahankan) ...', $record);
            $this->removeLocalContainers($name);

            $this->step($runId, 'prepare', 'Menyiapkan direktori app lokal ...', $record);
            $this->ensureDir($dir);

            $this->step($runId, 'pull', 'Memulihkan berkas app di direktori lokal ...', $record);
            $pulled = $localSide->pullData($localDoc, $runId, true, $this->progressLogger($runId), false, true);
            // Sama seperti push: `skipped`/snapshot kosong berarti berkas app
            // tidak pernah dipulihkan — hentikan sebelum alokasi port/deploy.
            $this->assertFilesTransferred($pulled['files'] ?? [], 'pull', $serverId);

            $this->step($runId, 'ports', 'Mengalokasikan host port dari rentang server local ...', $record);
            // Rencana port dihitung ulang di dalam lock (setelah container
            // sumber hilang) memakai dokumen lokal terbaru — meminimalkan
            // balapan port dengan localize app lain yang berjalan paralel.
            $localApp = $this->apps()->find($appId) ?? $localDoc;
            $applyPlan = $this->planPorts($localApp, $localServer, $dir);
            $warnings = array_merge($warnings, $applyPlan['warnings']);
            if ($applyPlan['warnings'] !== []) {
                $record['warnings'] = $warnings;
            }
            $deployDoc = $this->writeLocalPorts($appId, $dir, $applyPlan['rows'], $applyPlan['ports'], $record);
            $record['plan']['ports'] = is_array($deployDoc['host_ports'] ?? null) ? $deployDoc['host_ports'] : [];

            $this->step($runId, 'deploy', 'Deploy app di server lokal ...', $record);
            $patch = $localSide->deploy($deployDoc, $this->progressLogger($runId));
            $localDoc = $this->applyState($appId, $localDoc, $patch);

            $this->step($runId, 'verify', 'Memverifikasi container & menarik state lokal ...', $record);
            $state = $this->localState($name, $localDoc);
            if (($state['status'] ?? '') !== 'running') {
                throw new RuntimeException(
                    'Container app tidak berjalan setelah deploy lokal (status: '
                    . (string) ($state['status'] ?? '-') . ') — localize dibatalkan.'
                );
            }

            // Host port rencana vs port yang benar-benar dipublikasikan container:
            // perbedaan berarti vhost bisa menunjuk port mati. Metadata disesuaikan
            // ke kenyataan dan operator diberi warning (deploy/reload berikutnya).
            $hostPortsWarning = $this->syncHostPorts($appId, $localDoc, $state);
            if ($hostPortsWarning !== null) {
                $warnings[] = $hostPortsWarning;
                $record['warnings'] = $warnings;
            }
            $localDoc = $this->applyState($appId, $localDoc, $state);

            $this->step($runId, 'backup', 'Memindahkan entri backup ke scope local ...', $record);
            $backupWarnings = $this->remapBackups($serverId, $appId, $name, $proof['volumes']);
            $warnings = array_merge($warnings, $backupWarnings);
            if ($backupWarnings !== []) {
                $record['warnings'] = $warnings;
            }

            $this->progress($runId, 'done', 'App "' . $name . '" berhasil dilokalkan.');

            $record['status'] = self::STATUS_DONE;
            $record['server_id'] = ServerStore::LOCAL_ID;
            $record['warnings'] = $warnings;
            $record['finished_at'] = date('c');
            $this->writeRecord($runId, $record);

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
            $error = $this->errorText($e);
            $this->progress($runId, 'error', $error);

            if (!$switched) {
                // Belum ada perubahan record: kembalikan app agent agar tidak
                // tertinggal mati bila kegagalan terjadi setelah stop/push.
                if ($sourceStopped) {
                    try {
                        $agentSide->start($app);
                    } catch (\Throwable $restart) {
                        $warnings[] = 'App agent gagal dijalankan kembali: ' . $this->errorText($restart);
                    }
                }
            } else {
                $warnings = array_merge(
                    $warnings,
                    $this->rollback($appId, $serverId, $name, $previous, $agentSide, $runId)
                );
                $this->lastRolledBack[$appId] = true;
            }

            $record['status'] = self::STATUS_ERROR;
            $record['server_id'] = $switched ? ServerStore::LOCAL_ID : $serverId;
            $record['error'] = $error;
            $record['warnings'] = $warnings;
            $record['rolled_back'] = $switched;
            $record['finished_at'] = date('c');
            $this->writeRecord($runId, $record);

            if ($switched) {
                throw new RuntimeException($error . ' (rollback dijalankan: app kembali ke server ' . $serverId . ')', 0, $e);
            }

            throw $e;
        }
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
    private function rollback(
        string $appId,
        string $serverId,
        string $name,
        array $previous,
        MigrationSide $agentSide,
        string $runId,
    ): array {
        $warnings = [];
        $this->progress($runId, 'rollback', 'Rollback: mengembalikan app ke server ' . $serverId . ' ...');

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
            $warnings[] = 'Container lokal tidak bisa dibersihkan otomatis: ' . $this->errorText($e);
        }

        try {
            $this->progress($runId, 'rollback', 'Deploy ulang app di server agent ...');
            $patch = $agentSide->deploy($reverted, $this->progressLogger($runId));
            $reverted = $this->applyState($appId, $reverted, $patch);
        } catch (\Throwable $e) {
            $warnings[] = 'Deploy ulang di server agent gagal: ' . $this->errorText($e);
        }

        try {
            $agentSide->start($reverted);
        } catch (\Throwable $e) {
            $warnings[] = 'App agent gagal dijalankan kembali: ' . $this->errorText($e);
        }

        try {
            $doc = $agentSide->state($reverted);
            if ($doc !== []) {
                $reverted = $this->applyState($appId, $reverted, $doc);
            }
        } catch (\Throwable $e) {
            $warnings[] = 'State app agent belum tersalin setelah rollback: ' . $this->errorText($e);
            $this->apps()->update($appId, static function (array &$row): void {
                $row['status'] = 'unknown';
                $row['stage'] = self::STAGE_ROLLBACK;
            });
        }

        return $warnings;
    }

    /**
     * Bukti host/daemon sama: nama container project lokal == state agent, dan
     * nama volume project lokal == daftar volume project agent.
     *
     * Kegagalan **konektivitas** (Engine lokal/agent) dilempar apa adanya dengan
     * pesan yang menyebut sumbernya — bukan disamarkan sebagai mismatch.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $server
     * @return array{containers:array<int,string>,volumes:array<int,string>}
     * @throws InvalidArgumentException nama container/volume tidak cocok
     * @throws RuntimeException Engine lokal/agent tidak bisa dibaca
     */
    private function proveSameHost(array $app, AgentDeployer $agent, array $server): array
    {
        $name = trim((string) ($app['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('App tanpa nama — bukti host/daemon tidak bisa dijalankan.');
        }

        try {
            $localContainerRows = $this->docker()->listContainersForProject($name);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Gagal membaca container project "' . $name . '" dari Docker Engine host ini: '
                . $this->errorText($e),
                0,
                $e
            );
        }

        $localNames = [];
        foreach ($localContainerRows as $row) {
            $container = self::containerNameOf($row);
            if ($container !== '') {
                $localNames[$container] = $container;
            }
        }
        if ($localNames === []) {
            throw new InvalidArgumentException(
                'Tidak ada container project "' . $name . '" di Docker host ini — bukan host/daemon yang sama '
                . 'atau volume/container tidak cocok.'
            );
        }

        try {
            $doc = $agent->appState($app);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Gagal membaca state app "' . $name . '" dari server agent: '
                . AgentError::sanitizeForServer($this->errorText($e), $server),
                0,
                $e
            );
        }
        if ($doc === []) {
            throw new InvalidArgumentException(
                'Server agent tidak mengembalikan state app "' . $name . '" — bukti host/daemon tidak bisa diambil.'
            );
        }

        $agentNames = [];
        foreach ((array) ($doc['containers'] ?? []) as $container) {
            if (!is_array($container)) {
                continue;
            }
            $containerName = is_scalar($container['container_name'] ?? null)
                ? trim((string) $container['container_name'])
                : '';
            if ($containerName !== '') {
                $agentNames[$containerName] = $containerName;
            }
        }
        if ($agentNames === []) {
            throw new InvalidArgumentException(
                'State agent app "' . $name . '" tidak memuat nama container — bukan host/daemon yang sama '
                . 'atau volume/container tidak cocok.'
            );
        }

        $local = array_values($localNames);
        $remote = array_values($agentNames);
        sort($local, SORT_STRING);
        sort($remote, SORT_STRING);
        if ($local !== $remote) {
            throw new InvalidArgumentException(
                'Nama container project "' . $name . '" tidak cocok antara Docker lokal (' . implode(', ', $local)
                . ') dan state agent (' . implode(', ', $remote) . ') — bukan host/daemon yang sama atau '
                . 'volume/container tidak cocok.'
            );
        }

        $localVolumes = [];
        try {
            $volumeRows = $this->docker()->listVolumesForProject($name);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Gagal membaca volume project "' . $name . '" dari Docker Engine host ini: '
                . $this->errorText($e),
                0,
                $e
            );
        }
        foreach ($volumeRows as $row) {
            $volume = is_array($row) ? trim((string) ($row['Name'] ?? '')) : '';
            if ($volume !== '') {
                $localVolumes[$volume] = $volume;
            }
        }
        try {
            $remoteVolumeNames = $agent->getProjectVolumes($name);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Gagal membaca volume project "' . $name . '" dari server agent: '
                . AgentError::sanitizeForServer($this->errorText($e), $server),
                0,
                $e
            );
        }
        $remoteVolumes = [];
        foreach ($remoteVolumeNames as $volume) {
            $volume = trim((string) $volume);
            if ($volume !== '') {
                $remoteVolumes[$volume] = $volume;
            }
        }

        $localVolumes = array_values($localVolumes);
        $remoteVolumes = array_values($remoteVolumes);
        sort($localVolumes, SORT_STRING);
        sort($remoteVolumes, SORT_STRING);
        if ($localVolumes !== $remoteVolumes) {
            throw new InvalidArgumentException(
                'Daftar volume project "' . $name . '" tidak cocok antara Docker lokal ('
                . ($localVolumes === [] ? 'kosong' : implode(', ', $localVolumes)) . ') dan agent ('
                . ($remoteVolumes === [] ? 'kosong' : implode(', ', $remoteVolumes)) . ') — bukan host/daemon '
                . 'yang sama atau volume/container tidak cocok.'
            );
        }

        return ['containers' => $local, 'volumes' => $localVolumes];
    }

    /**
     * Konflik scope `local`: nama app, domain (subdomain/utama/alias), dan prefix
     * container. Port tidak diperiksa di sini — host port dialokasikan ulang dari
     * rentang local pada langkah apply.
     *
     * @param array<string,mixed> $app
     * @throws InvalidArgumentException bentrok
     */
    private function assertLocalAvailable(array $app, ServerResolver $resolver): void
    {
        $appId = (string) ($app['id'] ?? '');
        $name = trim((string) ($app['name'] ?? ''));
        $apps = $this->apps()->all();

        if ($name !== '' && $this->apps()->nameExistsOnServer($name, ServerStore::LOCAL_ID)) {
            throw new InvalidArgumentException(
                'Nama app "' . $name . '" sudah dipakai app lain di server lokal — localize dibatalkan.'
            );
        }

        $probe = $app;
        $probe['server_id'] = ServerStore::LOCAL_ID;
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
            $owner = AppDomains::ownerOf($apps, $domain, $appId, ServerStore::LOCAL_ID);
            if ($owner !== null) {
                throw new InvalidArgumentException(
                    'Domain ' . $domain . ' sudah dipakai app "' . (string) ($owner['app_name'] ?? '?')
                    . '" di server lokal — localize dibatalkan.'
                );
            }
        }

        $prefix = ContainerNames::normalizePrefix($app['container_prefix'] ?? '');
        if ($prefix !== '') {
            foreach ($apps as $other) {
                if (!is_array($other)
                    || (string) ($other['id'] ?? '') === $appId
                    || AppStore::serverIdOf($other) !== ServerStore::LOCAL_ID) {
                    continue;
                }
                if (ContainerNames::normalizePrefix($other['container_prefix'] ?? '') === $prefix) {
                    throw new InvalidArgumentException(
                        'Prefix container "' . $prefix . '" sudah dipakai app "' . (string) ($other['name'] ?? '?')
                        . '" di server lokal — localize dibatalkan.'
                    );
                }
            }
        }
    }

    /**
     * Rencana host port lokal — **read-only** (aman untuk `--dry-run`).
     *
     * Port lama dipertahankan bila masih di dalam rentang server lokal dan bebas
     * dari app lokal lain; selain itu dialokasikan berikutnya dari rentang
     * ({@see PortManager}).
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $localServer
     * @return array{rows:array<int,array<string,mixed>>,ports:array<int,array<string,mixed>>,warnings:array<int,string>}
     */
    private function planPorts(array $app, array $localServer, string $dir): array
    {
        $name = trim((string) ($app['name'] ?? ''));
        $warnings = [];
        $hasDir = $dir !== '' && $dir !== '/' && is_dir($dir);

        $rows = [];
        if ($hasDir) {
            $probe = $app;
            // Rencana port dibaca dari override/base compose di disk — **bukan**
            // dari metadata `host_ports` agent (metadata itu milik scope agent
            // dan dihapus saat switch; sumber yang sama dipakai dry-run & apply).
            unset($probe['host_ports']);
            $rows = PortOverrides::rows(
                $probe,
                $dir,
                array_values(array_map('strval', (array) ($app['compose_files'] ?? [])))
            );
        }

        if ($rows === []) {
            // Direktori app belum ada di host dashboard (mis. dry-run sebelum
            // pull) ATAU compose tidak memuat port terbaca ⇒ susun rencana dari
            // port container/state agent (`containers[].ports` atau metadata
            // `host_ports`). Direktori hanya dibutuhkan saat apply (menulis
            // override port).
            $rows = self::rowsFromAppPorts($app);
            if ($rows !== []) {
                $warnings[] = $hasDir
                    ? $name . ': compose tidak memuat port — rencana port memakai metadata/state agent.'
                    : $name . ': direktori app belum ada di host dashboard — rencana port memakai state agent.';
            }
        }

        if ($rows === []) {
            return ['rows' => [], 'ports' => [], 'warnings' => $warnings];
        }

        $range = ServerResolver::portRange($localServer);
        $manager = new PortManager((int) $range['start'], (int) $range['end']);
        $taken = [];
        foreach (AppPorts::usedOn($this->apps()->all(), ServerStore::LOCAL_ID) as $port) {
            $taken[(int) $port] = true;
        }

        $own = [];
        $pairHost = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row) || ($row['host'] ?? null) === null) {
                continue;
            }
            $pair = trim((string) ($row['service'] ?? '')) . '|' . (int) ($row['container'] ?? 0);
            if (isset($pairHost[$pair])) {
                // Protokol berbeda (mis. `53/tcp` + `53/udp`) tetap satu host
                // port: satu pasangan service+container hanya didaftarkan sekali.
                $rows[$index]['host'] = $pairHost[$pair];
                continue;
            }
            $host = (int) $row['host'];
            if ($host < (int) $range['start'] || $host > (int) $range['end'] || isset($taken[$host]) || isset($own[$host])) {
                $host = $manager->suggestPort(array_merge(array_keys($taken), array_keys($own)));
            }
            $own[$host] = true;
            $pairHost[$pair] = $host;
            $rows[$index]['host'] = $host;
        }

        return ['rows' => $rows, 'ports' => self::metadataFromRows($rows), 'warnings' => $warnings];
    }

    /**
     * Baris port dari dokumen app **tanpa filesystem**: metadata `host_ports`
     * (bila ada) atau `containers[].ports` state agent. Dipakai saat direktori
     * app belum ada di host dashboard (dry-run).
     *
     * @param array<string,mixed> $app
     * @return array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>
     */
    private static function rowsFromAppPorts(array $app): array
    {
        $rows = [];
        $seen = [];

        $add = static function (string $service, int $container, ?int $host, string $protocol) use (&$rows, &$seen): void {
            $service = trim($service);
            if ($service === '' || $container < 1 || $container > 65535) {
                return;
            }
            if ($host !== null && ($host < 1 || $host > 65535)) {
                return;
            }
            $protocol = strtolower(trim($protocol));
            if (!in_array($protocol, PortOverrides::PROTOCOLS, true)) {
                $protocol = PortOverrides::DEFAULT_PROTOCOL;
            }
            $key = $service . ':' . $container . ':' . ($host === null ? '-' : (string) $host) . ':' . $protocol;
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $rows[] = [
                'service' => $service,
                'container' => $container,
                'host' => $host,
                'protocol' => $protocol,
                'raw' => null,
                'editable' => true,
            ];
        };

        foreach ((array) ($app['host_ports'] ?? []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $service = is_scalar($entry['service'] ?? null) ? (string) $entry['service'] : '';
            $container = is_scalar($entry['container'] ?? null) ? (int) $entry['container'] : 0;
            $rawHost = $entry['host'] ?? null;
            $host = $rawHost === null ? null : (is_scalar($rawHost) ? (int) $rawHost : null);
            $protocol = is_scalar($entry['protocol'] ?? null)
                ? (string) $entry['protocol']
                : PortOverrides::DEFAULT_PROTOCOL;
            $add($service, $container, $host, $protocol);
        }

        if ($rows === []) {
            foreach ((array) ($app['containers'] ?? []) as $container) {
                if (!is_array($container)) {
                    continue;
                }
                $service = is_scalar($container['service_name'] ?? null) ? (string) $container['service_name'] : '';
                foreach ((array) ($container['ports'] ?? []) as $port) {
                    if (!is_array($port)) {
                        continue;
                    }
                    $containerPort = (int) ($port['container'] ?? 0);
                    $host = (int) ($port['host'] ?? 0);
                    $protocol = is_scalar($port['protocol'] ?? null)
                        ? (string) $port['protocol']
                        : PortOverrides::DEFAULT_PROTOCOL;
                    $add($service, $containerPort, $host > 0 ? $host : null, $protocol);
                }
            }
        }

        return $rows;
    }

    /**
     * Tulis override port hasil alokasi + persist metadata (`compose_files`,
     * `host_ports`), lalu kembalikan dokumen deploy dengan `containers` sintetis
     * agar `LocalDeployer` menulis vhost dengan **host port baru**.
     *
     * @param array<int,array<string,mixed>> $rows
     * @param array<int,array<string,mixed>> $ports
     * @param array<string,mixed>            $record (by ref; dipakai jejak)
     * @return array<string,mixed>
     */
    private function writeLocalPorts(string $appId, string $dir, array $rows, array $ports, array &$record): array
    {
        if ($dir === '' || $dir === '/' || !is_dir($dir)) {
            throw new RuntimeException(
                'Direktori app lokal tidak ditemukan (' . $dir . ') — port/vhost tidak bisa disiapkan.'
            );
        }

        $app = $this->apps()->find($appId);
        if ($app === null) {
            throw new RuntimeException('App hilang dari store saat menyiapkan port lokal.');
        }

        $overrides = ComposeOverrides::forApp($app, $dir);
        $written = PortOverrides::write($dir, $rows, $overrides);

        $generated = $overrides->names(PortOverrides::OVERRIDE_FILES);
        $files = [];
        foreach ((array) ($app['compose_files'] ?? []) as $file) {
            $file = (string) $file;
            if ($file !== '' && !in_array($file, $generated, true)) {
                $files[] = $file;
            }
        }
        if ($written) {
            $files = array_merge($files, $generated);
        }
        $files = ComposeSource::orderFiles(array_values(array_unique($files)));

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
            'message' => 'Host port lokal: ' . ($ports === []
                ? '(tanpa port terpublish)'
                : implode(', ', array_map(
                    static fn (array $port): string => (string) $port['host'] . '→' . (string) $port['container'],
                    $ports
                ))),
        ];

        $deploy = $updated;
        $deploy['containers'] = self::containersFromPorts($ports);

        return $deploy;
    }

    /**
     * Pindahkan `server_id` ke `local` + reset state turunan (atomik). Metadata
     * (`subdomain`, `custom_domain(s)`, `primary_*`, `container_prefix`, SSL,
     * `limits`, `env`, `repo_url`) **tidak disentuh**.
     *
     * @return array<string,mixed> dokumen app setelah switch
     */
    private function switchToLocal(string $appId, string $runId): array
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
     * @throws RuntimeException Engine gagal dibaca/ditulis
     */
    private function removeLocalContainers(string $project): void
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
    private function localState(string $project, array $app): array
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
            $derived = self::hostPortsFromContainers($containers);
            if ($derived !== []) {
                $state['host_ports'] = $derived;
            }
        }

        return $state;
    }

    /**
     * Bandingkan `host_ports` rencana dengan port yang **benar-benar**
     * dipublikasikan container (`containers[].ports`). Bila berbeda, metadata
     * diperbarui dari kenyataan dan warning dikembalikan (vhost memakai rencana
     * saat deploy, jadi mungkin perlu ditulis ulang/reload).
     *
     * Hanya dilakukan bila rencana awal tidak kosong — app tanpa metadata port
     * sudah diisi `localState()` dari container aktual.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $state hasil `localState()`
     * @return string|null warning (null = sama/tidak relevan)
     */
    private function syncHostPorts(string $appId, array $app, array $state): ?string
    {
        $planned = self::normalizePortList(is_array($app['host_ports'] ?? null) ? $app['host_ports'] : []);
        if ($planned === []) {
            return null;
        }

        $actual = self::normalizePortList(self::hostPortsFromContainers((array) ($state['containers'] ?? [])));

        // Perbandingan **toleran protokol**: `AppContainers::fromEngineRows()`
        // tidak membawa `Type`, sehingga port UDP aktual tampil tanpa `protocol`.
        // Selama pasangan service+container+host cocok, entri RENCANA (lengkap
        // dengan `protocol`) dipertahankan dan tidak ada warning.
        if (self::portHostPairs($planned) === self::portHostPairs($actual)) {
            return null;
        }

        // Host benar-benar berbeda: ikuti kenyataan, tetapi pertahankan SELURUH
        // protokol rencana untuk pasangan service+container yang sama — satu
        // pasangan sah punya dua entri (`53/tcp` + `53/udp`) pada nomor host
        // yang sama, sementara engine tidak membedakan protokolnya.
        $protocolsByPair = [];
        foreach ($planned as $port) {
            $pair = (string) $port['service'] . '|' . (int) $port['container'];
            $protocolsByPair[$pair][] = isset($port['protocol']) ? (string) $port['protocol'] : '';
        }
        $merged = [];
        foreach ($actual as $port) {
            $pair = (string) $port['service'] . '|' . (int) $port['container'];
            $actualProtocol = isset($port['protocol']) ? (string) $port['protocol'] : '';
            $protocols = $protocolsByPair[$pair] ?? [$actualProtocol];
            if ($actualProtocol !== '' && !in_array($actualProtocol, $protocols, true)) {
                $protocols[] = $actualProtocol;
            }
            foreach (array_unique($protocols) as $protocol) {
                $entry = [
                    'service' => (string) $port['service'],
                    'container' => (int) $port['container'],
                    'host' => (int) $port['host'],
                ];
                if ($protocol !== '') {
                    $entry['protocol'] = $protocol;
                }
                $merged[] = $entry;
            }
        }
        $merged = self::normalizePortList($merged);

        $this->apps()->update($appId, static function (array &$row) use ($merged): void {
            if ($merged === []) {
                unset($row['host_ports']);
            } else {
                $row['host_ports'] = $merged;
            }
        });

        return 'host_ports disesuaikan dengan port yang benar-benar dipublikasikan container (rencana: '
            . self::describePorts($planned) . '; aktual: ' . self::describePorts($actual)
            . ') — vhost Nginx mungkin perlu ditulis ulang/reload.';
    }

    /**
     * Himpunan identitas port `service|container|host` (urut, unik) —
     * pembanding toleran protokol. Duplikat dibuang karena satu pasangan bisa
     * tercatat dua kali (`tcp` + `udp`), sedangkan daftar port aktual selalu
     * di-dedupe per `service+container+host`.
     *
     * @param array<int,array<string,mixed>> $ports
     * @return array<int,string>
     */
    private static function portHostPairs(array $ports): array
    {
        $keys = [];
        foreach ($ports as $port) {
            $keys[] = (string) $port['service'] . '|' . (int) $port['container'] . '|' . (int) $port['host'];
        }
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * Normalisasi daftar port metadata (buang entri rusak, urut stabil).
     *
     * @param array<int,mixed> $ports
     * @return array<int,array<string,mixed>>
     */
    private static function normalizePortList(array $ports): array
    {
        $out = [];
        foreach ($ports as $port) {
            if (!is_array($port)) {
                continue;
            }
            $service = is_scalar($port['service'] ?? null) ? trim((string) $port['service']) : '';
            $container = is_scalar($port['container'] ?? null) ? (int) $port['container'] : 0;
            $host = is_scalar($port['host'] ?? null) ? (int) $port['host'] : 0;
            if ($service === '' || $container <= 0 || $host <= 0) {
                continue;
            }
            $entry = ['service' => $service, 'container' => $container, 'host' => $host];
            $protocol = strtolower(trim((string) (is_scalar($port['protocol'] ?? null) ? $port['protocol'] : '')));
            if ($protocol !== '' && $protocol !== 'tcp') {
                $entry['protocol'] = $protocol;
            }
            $out[] = $entry;
        }

        usort($out, static function (array $a, array $b): int {
            return $a['host'] <=> $b['host']
                ?: $a['container'] <=> $b['container']
                ?: strcmp($a['service'], $b['service']);
        });

        return $out;
    }

    /**
     * Ringkasan port untuk warning: `41100→80/tcp, …` (tanpa secret).
     *
     * @param array<int,array<string,mixed>> $ports
     */
    private static function describePorts(array $ports): string
    {
        if ($ports === []) {
            return '(tidak ada)';
        }

        return implode(', ', array_map(
            static fn (array $port): string => (string) $port['host'] . '→' . (string) $port['container']
                . (isset($port['protocol']) ? '/' . (string) $port['protocol'] : ''),
            $ports
        ));
    }

    /**
     * Remap entri backup app ini dari scope agent ke scope local. Kegagalan
     * (store/API) menjadi warning — data app sudah aman; jangan rollback hanya
     * karena metadata jadwal.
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
            $result = $selection->remapToLocal($serverId, $volumes);
            foreach ((array) ($result['skipped'] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $warnings[] = 'Seleksi backup volume "' . (string) ($row['volume'] ?? '') . '" tidak dipindahkan ('
                    . (string) ($row['reason'] ?? 'tidak diketahui') . ').';
            }
        } catch (\Throwable $e) {
            $warnings[] = 'Seleksi backup tidak bisa diremap ke scope local: ' . $this->errorText($e);
        }

        try {
            $registry = $this->registry ?? new BackupRegistry();
            $result = $registry->remapToLocal($serverId, $volumes, $appId, $appName);
            foreach ((array) ($result['skipped'] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $warnings[] = 'Riwayat backup volume "' . (string) ($row['volume'] ?? '') . '" tidak dipindahkan ('
                    . (string) ($row['reason'] ?? 'tidak diketahui') . ').';
            }
        } catch (\Throwable $e) {
            $warnings[] = 'Registry backup tidak bisa diremap ke scope local: ' . $this->errorText($e);
        }

        return $warnings;
    }

    /**
     * Terapkan sebagian dokumen state ke store (field eksekusi + `host_ports`).
     * Field metadata control plane (env/subdomain/SSL/…) tidak pernah ditimpa.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    private function applyState(string $appId, array $app, array $patch): array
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
    private function stateSnapshot(array $app): array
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
    private function assertNotBusy(array $app): void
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
    private function rejectReason(array $app, string $serverId): ?string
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
            throw new InvalidArgumentException('Server tidak dikenal: ' . $this->errorText($e), 0, $e);
        }

        $kind = strtolower(trim((string) ($server['kind'] ?? '')));
        if ($kind !== 'agent') {
            throw new InvalidArgumentException(
                'Server "' . $serverId . '" bukan server agent (kind=' . ($kind !== '' ? $kind : '-') . ') — '
                . 'localize hanya untuk app di server agent.'
            );
        }
        if (!ServerResolver::isEnabled($server)) {
            throw new InvalidArgumentException('Server "' . $serverId . '" dinonaktifkan — aktifkan dulu.');
        }
        try {
            ServerResolver::baseUrl($server);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException('Konfigurasi server tidak valid: ' . $this->errorText($e), 0, $e);
        }

        return $server;
    }

    /**
     * Baris server lokal (sumber rentang port).
     *
     * @return array<string,mixed>
     */
    private function localServer(ServerResolver $resolver): array
    {
        try {
            return $resolver->resolve(ServerStore::LOCAL_ID);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException(
                'Server lokal tidak terbaca dari registry: ' . $this->errorText($e),
                0,
                $e
            );
        }
    }

    /**
     * Fail-closed dukungan op migrasi oleh agent (capabilities wajib dilaporkan).
     *
     * @param array<string,mixed> $server
     * @throws InvalidArgumentException|RuntimeException
     */
    private function assertCapable(array $server): void
    {
        foreach (['migration_push', 'migration_pull'] as $op) {
            if (!in_array($op, DeployWorkerLauncher::MODES, true)) {
                throw new RuntimeException(
                    'Op "' . $op . '" belum ada di worker deploy kode ini — localize dibatalkan (kesalahan implementasi).'
                );
            }
        }

        $report = AgentVersionGate::check($server, 'migration_push');
        if (!$report['ok']) {
            throw new InvalidArgumentException(implode(' ', $report['errors']));
        }
        if (!in_array('migration_push', $report['capabilities'], true)) {
            throw new InvalidArgumentException(
                'Server "' . trim((string) ($server['name'] ?? ($server['id'] ?? ''))) . '": agen belum melaporkan '
                . 'dukungan op `migration_push` — perbarui agen di server itu lalu jalankan Test connection sebelum '
                . 'localize (capabilities lama/kosong tidak ditebak).'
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
            throw new RuntimeException('Server bukan server agent — localize dibatalkan.');
        }

        return $agent;
    }

    /**
     * Pastikan direktori app lokal ada (tidak menghapus apa pun bila sudah ada).
     *
     * @throws RuntimeException direktori tidak bisa dibuat
     */
    private function ensureDir(string $dir): void
    {
        if ($dir === '' || $dir === '/') {
            throw new RuntimeException('Direktori app lokal tidak sah.');
        }
        if (is_dir($dir)) {
            return;
        }
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Tidak bisa membuat direktori app lokal: ' . $dir . '.');
        }
    }

    /** Nama container dari baris Engine (`Names[0]`, tanpa `/`). */
    private static function containerNameOf(mixed $row): string
    {
        if (!is_array($row)) {
            return '';
        }
        $names = $row['Names'] ?? [];
        $first = is_array($names) ? ($names[0] ?? '') : (is_string($names) ? $names : '');
        $first = is_scalar($first) ? trim((string) $first) : '';

        return ltrim($first, '/');
    }

    /**
     * Metadata `host_ports` dari baris port (`protocol` hanya bila bukan tcp —
     * `host` null tetap dicatat, sama dengan `PortOverrides::persistMetadata`).
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private static function metadataFromRows(array $rows): array
    {
        $metadata = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $service = trim((string) ($row['service'] ?? ''));
            $container = (int) ($row['container'] ?? 0);
            if ($service === '' || $container <= 0) {
                continue;
            }
            $host = ($row['host'] ?? null) === null ? null : (int) $row['host'];
            $entry = ['service' => $service, 'container' => $container, 'host' => $host];
            $protocol = strtolower(trim((string) ($row['protocol'] ?? 'tcp')));
            if ($protocol !== '' && $protocol !== 'tcp') {
                $entry['protocol'] = $protocol;
            }
            $metadata[] = $entry;
        }

        return $metadata;
    }

    /**
     * Container sintetis dari metadata port — hanya dipakai sebagai dokumen
     * deploy agar `LocalDeployer` menulis vhost dengan host port baru. Hasil
     * deploy nyata tetap dibaca dari Engine setelah `up`.
     *
     * @param array<int,array<string,mixed>> $ports
     * @return array<int,array<string,mixed>>
     */
    private static function containersFromPorts(array $ports): array
    {
        $grouped = [];
        foreach ($ports as $port) {
            if (!is_array($port)) {
                continue;
            }
            $service = trim((string) ($port['service'] ?? ''));
            $host = (int) ($port['host'] ?? 0);
            $container = (int) ($port['container'] ?? 0);
            if ($service === '' || $host <= 0 || $container <= 0) {
                continue;
            }
            $grouped[$service][] = ['host' => $host, 'container' => $container];
        }

        $containers = [];
        foreach ($grouped as $service => $list) {
            $first = $list[0];
            $containers[] = [
                'service_name' => (string) $service,
                'container_name' => '',
                'internal_port' => $first['container'],
                'host_port' => $first['host'],
                'ports' => $list,
                'status' => 'unknown',
            ];
        }

        return $containers;
    }

    /**
     * `host_ports` dari `containers[].ports` (bentuk kanonik metadata app) —
     * hanya dipakai bila metadata port kosong.
     *
     * @param array<int,array<string,mixed>> $containers
     * @return array<int,array<string,mixed>>
     */
    private static function hostPortsFromContainers(array $containers): array
    {
        $ports = [];
        $seen = [];
        foreach ($containers as $container) {
            if (!is_array($container)) {
                continue;
            }
            $service = trim((string) ($container['service_name'] ?? ''));
            if ($service === '') {
                continue;
            }
            foreach ((array) ($container['ports'] ?? []) as $port) {
                if (!is_array($port)) {
                    continue;
                }
                $host = (int) ($port['host'] ?? 0);
                $containerPort = (int) ($port['container'] ?? 0);
                if ($host <= 0 || $containerPort <= 0) {
                    continue;
                }
                $key = $service . ':' . $containerPort . ':' . $host;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $ports[] = ['service' => $service, 'container' => $containerPort, 'host' => $host];
            }
        }

        return $ports;
    }

    /**
     * Tulis rekaman run (JSON atomik). Best-effort: kegagalan menulis rekaman
     * tidak boleh menggagalkan localize yang sudah berjalan.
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

    /** Tulis progres ke berkas log run + teruskan ke logger pemanggil. */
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

    /** Pesan galat ringkas satu baris (tanpa newline, dibatasi). */
    private function errorText(\Throwable $e): string
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));
        if ($message === '') {
            $message = 'galat tanpa pesan';
        }

        return strlen($message) > self::MAX_ERROR_LENGTH
            ? substr($message, 0, self::MAX_ERROR_LENGTH) . '…'
            : $message;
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
