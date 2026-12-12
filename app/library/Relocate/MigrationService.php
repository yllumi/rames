<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentClient;
use app\library\Backup\BackupRegistry;
use app\library\Backup\BackupSelection;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\ServerResolver;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Migrasi **satu app** antar-server beserta datanya (relokasi fase 4a).
 *
 * Alur (semua langkah dicatat {@see MigrationLog}):
 *
 *  1. **preflight fail-fast** (tanpa efek samping): app ada; `origin` managed
 *     (folder/imported ditolak); sumber ≠ target; target ada & aktif; capability
 *     `migration_push` (sumber agent) / `migration_pull` (target agent)
 *     fail-closed; repo restic migrasi terkonfigurasi di control plane; nama/
 *     domain/port/prefix container tidak bentrok di target; bind di luar
 *     direktori app ditolak (sumber lokal); target `local` **ditolak**
 *     (dashboard bukan target deploy — arah resmi `agentify` menyusul) —
 *     `--dry-run` berhenti di sini;
 *  2. catat rekaman migrasi (`running`);
 *  3. stop app di sumber;
 *  4. push data (sumber) — volume project + berkas bind;
 *  5. pindahkan `server_id` (atomik) + reset state turunan
 *     (`status=unknown`, `stage=migration`, `containers=[]`, `host_ports` hapus);
 *  6. deploy di target (volume dibuat **kosong**);
 *  7. bila data: stop target → pull data → start target;
 *  8. tarik state target, tandai migrasi `done`;
 *  9. **rollback** bila gagal pada/setelah langkah 5: `server_id` kembali,
 *     sumber di-start, state sumber dipulihkan, target di-teardown bila
 *     `keep_target_on_failure=false`. Data/volume sumber **tidak pernah**
 *     dihapus — snapshot hanya dibaca.
 *
 * `include_data=false` melewati langkah push/pull data (stop sumber tetap
 * dilakukan supaya app tidak berjalan ganda; rollback men-start-nya kembali).
 *
 * Instance: seluruh dependensi dapat disuntikkan (store temp, factory sisi
 * lokal/agent) sehingga teruji tanpa Docker/HTTP. Tanpa state lintas-request
 * dan tanpa secret di ringkasan/log. Helper besar dipisah ke kolaborator:
 * {@see MigrationPreflight}, {@see MigrationProgress},
 * {@see MigrationAppState}, {@see MigrationDomainHandover}, dan
 * {@see MigrationBackupRemap}.
 */
final class MigrationService
{
    /**
     * Status ringkasan/rekaman yang dikenali CLI.
     *
     * Kegagalan **setelah** `server_id` dipindahkan tetap berstatus `error`
     * (tidak ada status `rolled_back` terpisah); field boolean `rolled_back`
     * pada ringkasan/rekaman menandai bahwa rollback dijalankan dan app sudah
     * kembali ke server sumber. CLI menampilkan ringkasan "gagal & di-rollback"
     * bila `rolled_back=true`.
     */
    public const STATUS_PLANNED = 'planned';
    public const STATUS_DONE = 'done';
    public const STATUS_ERROR = 'error';

    private readonly ?AppStore $apps;

    private readonly ?ServerStore $servers;

    private readonly ?MigrationLog $log;

    private readonly ?MigrationRepo $repo;

    private readonly ?AgentClient $client;

    private readonly ?MigrationLock $lock;

    /** @var Closure(array<string,mixed>):MigrationSide|null */
    private readonly ?Closure $localSide;

    /** @var Closure(array<string,mixed>,array<string,mixed>):MigrationSide|null */
    private readonly ?Closure $agentSide;

    /** @var Closure(string,string):void|null */
    private readonly ?Closure $logger;

    private readonly ?BackupSelection $backupSelection;

    private readonly ?BackupRegistry $backupRegistry;

    /**
     * Pembuat redirect domain lama (pasca-sukses). Signature:
     * `fn(string $oldFqdn, string $newFqdn, string $sourceServerId, string $actorId, bool $issueSsl, bool $secure): array{ok:bool,error:string}`
     * — `$secure` opsional (pemanggil lama 5 argumen tetap kompatibel).
     *
     * @var Closure(string,string,string,string,bool,bool):array{ok:bool,error:string}|null
     */
    private readonly ?Closure $redirector;

    /**
     * @param AppStore|null     $apps     store app control plane
     * @param ServerStore|null  $servers  registry server
     * @param MigrationLog|null $log      rekaman/log migrasi
     * @param MigrationRepo|null $repo    repo restic migrasi (control plane)
     * @param AgentClient|null  $client   klien agent (seam uji)
     * @param callable|null     $localSide factory sisi lokal: `fn(array $app): MigrationSide`
     * @param callable|null     $agentSide factory sisi agent: `fn(array $server, array $app): MigrationSide`
     * @param callable|null     $logger    `fn(string $stage, string $message): void`
     * @param MigrationLock|null $lock     lock per app; null = direktori rekaman migrasi
     * @param BackupSelection|null $backupSelection seleksi backup (seam uji path temp)
     * @param BackupRegistry|null  $backupRegistry  registry riwayat backup (seam uji path temp)
     * @param callable|null     $redirector pembuat redirect domain lama (seam uji); null = {@see \app\library\Domain\OldDomainRedirector}
     */
    public function __construct(
        ?AppStore $apps = null,
        ?ServerStore $servers = null,
        ?MigrationLog $log = null,
        ?MigrationRepo $repo = null,
        ?AgentClient $client = null,
        ?callable $localSide = null,
        ?callable $agentSide = null,
        ?callable $logger = null,
        ?MigrationLock $lock = null,
        ?BackupSelection $backupSelection = null,
        ?BackupRegistry $backupRegistry = null,
        ?callable $redirector = null,
    ) {
        $this->apps = $apps;
        $this->servers = $servers;
        $this->log = $log;
        $this->repo = $repo;
        $this->client = $client;
        $this->localSide = $localSide !== null ? Closure::fromCallable($localSide) : null;
        $this->agentSide = $agentSide !== null ? Closure::fromCallable($agentSide) : null;
        $this->logger = $logger !== null ? Closure::fromCallable($logger) : null;
        $this->lock = $lock;
        $this->backupSelection = $backupSelection;
        $this->backupRegistry = $backupRegistry;
        $this->redirector = $redirector !== null ? Closure::fromCallable($redirector) : null;
    }

    /**
     * Jalankan migrasi satu app.
     *
     * @param array{app_id?:mixed,to?:mixed,include_data?:mixed,dry_run?:mixed,keep_target_on_failure?:mixed} $options
     * @return array{migration_id:string,from:string,to:string,status:string,snapshots:array<string,mixed>,warnings:array<int,string>,error?:string,app:string,dry_run:bool,rolled_back:bool}
     * @throws InvalidArgumentException preflight gagal (tanpa efek samping)
     * @throws MigrationBusyException app sedang deploying/migrating atau lock migrasi per app dipegang
     */
    public function migrate(array $options): array
    {
        if (array_key_exists('allow_outside_binds', $options)) {
            throw new InvalidArgumentException(
                'Opsi `allow_outside_binds` tidak didukung: bind di luar direktori app harus dipindahkan manual '
                . 'atau migrasi dijalankan dengan `--no-data`.'
            );
        }

        $appId = is_scalar($options['app_id'] ?? null) ? trim((string) $options['app_id']) : '';
        $toRaw = is_scalar($options['to'] ?? null) ? trim((string) $options['to']) : '';
        $includeData = array_key_exists('include_data', $options) ? (bool) $options['include_data'] : true;
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $keepTarget = (bool) ($options['keep_target_on_failure'] ?? false);
        // Id yang sudah dialokasikan pemanggil (launcher UI) agar status bisa
        // dipantau sejak `queued`; CLI tanpa opsi ini tetap memakai id acak.
        $providedId = is_scalar($options['migration_id'] ?? null)
            ? trim((string) $options['migration_id'])
            : '';

        if ($appId === '') {
            throw new InvalidArgumentException('`--app=<id>` wajib diisi untuk migrate.');
        }
        if ($toRaw === '') {
            throw new InvalidArgumentException('`--to=<server_id|local>` wajib diisi untuk migrate.');
        }

        $to = $toRaw === ServerStore::LOCAL_ID ? ServerStore::LOCAL_ID : $toRaw;

        // Dashboard = control plane: target migrasi `local` dihapus dari
        // arah resmi (localize deprecated). Tolak SEBELUM menyentuh store/
        // sisi mana pun; arahkan ke server agent.
        if ($to === ServerStore::LOCAL_ID) {
            throw new InvalidArgumentException(
                'Target migrasi "local" tidak didukung: dashboard tidak lagi menjadi target deploy. '
                . 'Pilih server agent sebagai target (`--to=<server_id>`); pemindahan app lokal ke '
                . 'server agent (agentify) menyusul.'
            );
        }

        if ($providedId !== '') {
            $providedId = MigrationRepo::assertMigrationId($providedId);
        }

        $app = $this->apps()->find($appId);
        if ($app === null) {
            throw new InvalidArgumentException('App tidak ditemukan di dashboard ini: ' . $appId . '.');
        }

        $appName = trim((string) ($app['name'] ?? ''));
        $from = AppStore::serverIdOf($app);

        $preflight = $this->preflight();
        $progress = $this->progressLog();
        $appState = $this->appState();

        $preflight->assertOriginManaged($app);
        if ($from === $to) {
            throw new InvalidArgumentException(
                'Server sumber dan tujuan sama (' . $to . ') — migrasi tidak diperlukan.'
            );
        }

        $preflight->assertNotBusy($app, $appId);

        $resolver = $this->resolver();
        $sourceServer = $preflight->resolveServer($resolver, $from, 'sumber');
        $targetServer = $preflight->resolveServer($resolver, $to, 'tujuan');

        $preflight->assertCapable($sourceServer, 'migration_push');
        $preflight->assertCapable($targetServer, 'migration_pull');

        // Repo migrasi di control plane hanya dipakai bila **sumber lokal**
        // (control plane menjalankan restic untuk push). Untuk agent → agent,
        // kedua worker memakai konfigurasi repo server masing-masing — termasuk
        // yang dikelola dashboard (`secrets/agent-restic.env`), sehingga .env
        // dashboard yang kosong tidak boleh memblokir migrasi antar-agent.
        if ($from === ServerStore::LOCAL_ID) {
            $this->repo()->assertConfigured();
        }

        $preflight->assertTargetAvailable($app, $to, $resolver);

        if ($includeData) {
            if ($from === ServerStore::LOCAL_ID) {
                // Bind di luar direktori app tidak bisa dipindahkan otomatis —
                // tolak SEBELUM app dihentikan. Sumber agent memeriksa ini di
                // server itu saat job `migration_push` berjalan.
                (new MigrationFiles(null, $this->repo()))->assertMovable($app);
            }
        }

        $migrationId = $providedId !== '' ? $providedId : bin2hex(random_bytes(8));

        if ($dryRun) {
            $progress->logLine($migrationId, 'plan', 'Preflight lolos (dry-run) — tidak ada efek samping.');

            return [
                'migration_id' => $migrationId,
                'from' => $from,
                'to' => $to,
                'status' => self::STATUS_PLANNED,
                'snapshots' => ['volumes' => [], 'files' => []],
                'warnings' => $from !== ServerStore::LOCAL_ID
                    ? ['Sumber adalah server agent: bind di luar direktori app baru diperiksa saat job `migration_push`.']
                    : [],
                'app' => $appName,
                'dry_run' => true,
                'rolled_back' => false,
            ];
        }

        $existingRecord = $providedId !== '' ? $this->log()->read($providedId) : [];
        if ($existingRecord !== [] && (string) ($existingRecord['app_id'] ?? '') !== $appId) {
            throw new InvalidArgumentException(
                'Rekaman migrasi ' . $providedId . ' milik app lain — id migrasi tidak boleh dipakai ulang.'
            );
        }
        if (
            $existingRecord !== []
            && !in_array((string) ($existingRecord['status'] ?? ''), ['queued', 'running'], true)
        ) {
            throw new InvalidArgumentException(
                'Rekaman migrasi ' . $providedId . ' sudah selesai/gagal — id migrasi tidak boleh dipakai ulang.'
            );
        }

        $lockHandle = $this->lock()->acquire($appId);
        try {
            $startedAt = date('c');
            if ($existingRecord !== []) {
                // Record `queued` dari launcher UI: pertahankan created_at dan
                // langkah awal, hanya ubah status + tambahkan penanda mulai.
                $this->log()->update($migrationId, static function (array &$row) use ($appId, $appName, $from, $to, $includeData, $keepTarget, $startedAt): void {
                    $row['status'] = 'running';
                    $row['app_id'] = $appId;
                    $row['name'] = $appName;
                    $row['from'] = $from;
                    $row['to'] = $to;
                    $row['include_data'] = $includeData;
                    $row['keep_target_on_failure'] = $keepTarget;
                    $row['started_at'] = $startedAt;
                    $row['steps'] = is_array($row['steps'] ?? null) ? $row['steps'] : [];
                    $row['steps'][] = ['at' => $startedAt, 'stage' => 'running', 'message' => 'Worker migrasi mulai bekerja.'];
                });
            } else {
                $this->log()->create([
                    'migration_id' => $migrationId,
                    'status' => 'running',
                    'app_id' => $appId,
                    'name' => $appName,
                    'from' => $from,
                    'to' => $to,
                    'include_data' => $includeData,
                    'keep_target_on_failure' => $keepTarget,
                    'created_at' => $startedAt,
                    'started_at' => $startedAt,
                    'steps' => [],
                    'snapshots' => ['volumes' => [], 'files' => []],
                    'warnings' => [],
                ]);
            }

            $inheritedWarnings = [];
            foreach ((array) ($existingRecord['warnings'] ?? []) as $inherited) {
                if (is_scalar($inherited) && trim((string) $inherited) !== '') {
                    $inheritedWarnings[] = trim((string) $inherited);
                }
            }

            $summary = [
                'migration_id' => $migrationId,
                'from' => $from,
                'to' => $to,
                'status' => 'running',
                'snapshots' => ['volumes' => [], 'files' => []],
                'warnings' => $inheritedWarnings,
                'app' => $appName,
                'dry_run' => false,
                'rolled_back' => false,
            ];

            $sourceSide = $this->side($from, $app);
            $targetSide = $this->side($to, $app);

            // Domain efektif SEBELUM switch — dipakai setelah sukses untuk
            // memutuskan redirect domain lama (FQDN lama bisa berubah karena
            // rebase subdomain ATAU karena domain server tujuan berbeda).
            $oldEffective = app_subdomain_of($app, $resolver);

            $previous = $appState->stateSnapshot($app);
            $switched = false;
            $targetTouched = false;
            $sourceStopped = false;
            $targetDoc = [];
            $transferredVolumes = [];

            try {
                $progress->step($migrationId, 'stop', 'Menghentikan app di server sumber (' . $from . ') ...');
                $sourceSide->stop($app);
                $sourceStopped = true;

                if ($includeData) {
                    $progress->step($migrationId, 'push', 'Mengirim data app ke repo migrasi ...');
                    $summary['snapshots'] = $sourceSide->pushData($app, $migrationId, true, $progress->progressLogger($migrationId));
                    foreach ((array) ($summary['snapshots']['volumes'] ?? []) as $volumeRow) {
                        $volumeName = is_array($volumeRow) ? trim((string) ($volumeRow['volume'] ?? '')) : '';
                        if ($volumeName !== '') {
                            $transferredVolumes[$volumeName] = $volumeName;
                        }
                    }
                    $progress->recordSnapshots($migrationId, $summary['snapshots']);
                }

                $progress->step($migrationId, 'switch', 'Memindahkan app ke server ' . $to . ' ...');
                $targetDoc = $appState->switchServer($app, $to, $migrationId, $resolver);
                $switched = true;
                $newEffective = app_subdomain_of($targetDoc, $resolver);

                $targetTouched = true;
                $progress->step($migrationId, 'deploy', 'Deploy app di server tujuan (' . $to . ') ...');
                $deployed = $targetSide->deploy($targetDoc, $progress->progressLogger($migrationId));
                $targetDoc = $appState->applyState($appId, $targetDoc, $deployed);

                if ($includeData) {
                    $progress->step($migrationId, 'stop-target', 'Menghentikan app di target untuk restore data ...');
                    $targetSide->stop($targetDoc);

                    $progress->step($migrationId, 'pull', 'Memulihkan data app di target ...');
                    $summary['snapshots'] = $targetSide->pullData($targetDoc, $migrationId, true, $progress->progressLogger($migrationId));

                    $progress->step($migrationId, 'start-target', 'Menjalankan kembali app di target ...');
                    $targetSide->start($targetDoc);
                }

                $progress->step($migrationId, 'state', 'Menarik state eksekusi target ...');
                $state = $targetSide->state($targetDoc);
                if ($state !== []) {
                    $targetDoc = $appState->applyState($appId, $targetDoc, $state);
                }

                $this->backupRemap($progress)->remapBackupsAfterMigration(
                    $migrationId,
                    $from,
                    $to,
                    $appId,
                    $appName,
                    $includeData,
                    array_values($transferredVolumes),
                    $summary
                );

                // Handover domain lama: vhost sumber dihapus + redirect parkir.
                // Hanya pasca-sukses, best-effort (kegagalan ⇒ warnings), tidak
                // pernah mengubah status migrasi.
                $this->domainHandover($progress, $resolver)->handoverOldDomain(
                    $summary,
                    $migrationId,
                    $from,
                    $app,
                    $sourceSide,
                    $oldEffective,
                    $newEffective
                );

                $this->log()->update($migrationId, function (array &$row) use ($summary): void {
                    $row['status'] = self::STATUS_DONE;
                    $row['snapshots'] = $summary['snapshots'];
                    $row['warnings'] = $summary['warnings'];
                    $row['finished_at'] = date('c');
                });
                $progress->progress($migrationId, 'done', 'Migrasi selesai.');

                $summary['status'] = self::STATUS_DONE;

                return $summary;
            } catch (\Throwable $e) {
                $error = $progress->errorText($e);
                $summary['status'] = self::STATUS_ERROR;
                $summary['error'] = $error;
                $progress->progress($migrationId, 'error', $error);

                if (!$switched) {
                    // Belum ada perubahan record. Kembalikan app sumber agar tidak
                    // tertinggal mati bila kegagalan terjadi setelah stop/push.
                    if ($sourceStopped) {
                        try {
                            $sourceSide->start($app);
                        } catch (\Throwable $restart) {
                            $summary['warnings'][] = 'App sumber gagal dijalankan kembali: ' . $progress->errorText($restart);
                        }
                    }
                } else {
                    $summary['rolled_back'] = true;
                    $this->rollback(
                        $summary,
                        $migrationId,
                        $appId,
                        $from,
                        $to,
                        $previous,
                        $sourceSide,
                        $targetSide,
                        $targetDoc,
                        $targetTouched,
                        $keepTarget
                    );
                }

                $this->log()->update($migrationId, function (array &$row) use ($summary, $error): void {
                    $row['status'] = self::STATUS_ERROR;
                    $row['error'] = $error;
                    $row['snapshots'] = $summary['snapshots'];
                    $row['warnings'] = $summary['warnings'];
                    $row['rolled_back'] = (bool) $summary['rolled_back'];
                    $row['finished_at'] = date('c');
                });

                return $summary;
            }
        } finally {
            $this->lock()->release($lockHandle);
        }
    }

    /**
     * Rollback setelah `server_id` dipindahkan: kembalikan record, start sumber,
     * pulihkan state sumber, lalu bersihkan target bila diminta.
     *
     * @param array<string,mixed> $summary
     * @param array<string,mixed> $previous
     * @param array<string,mixed> $targetDoc
     */
    private function rollback(
        array &$summary,
        string $migrationId,
        string $appId,
        string $from,
        string $to,
        array $previous,
        MigrationSide $sourceSide,
        MigrationSide $targetSide,
        array $targetDoc,
        bool $targetTouched,
        bool $keepTarget,
    ): void {
        $progress = $this->progressLog();
        $appState = $this->appState();

        $progress->progress($migrationId, 'rollback', 'Rollback: mengembalikan app ke server ' . $from . ' ...');

        $reverted = $appState->revertRecord($appId, $from, $previous);

        try {
            $sourceSide->start($reverted);
        } catch (\Throwable $e) {
            $summary['warnings'][] = 'App sumber gagal dijalankan kembali: ' . $progress->errorText($e);
        }

        // State sumber terbaru (bila agent) — state lokal sudah dikembalikan dari
        // snapshot `$previous`. Gagal menarik state ⇒ tandai `unknown`, jangan
        // mengaku app sehat.
        if ($from !== ServerStore::LOCAL_ID) {
            try {
                $doc = $sourceSide->state($reverted);
                if ($doc !== []) {
                    $appState->applyState($appId, $reverted, $doc);
                }
            } catch (\Throwable $e) {
                $summary['warnings'][] = 'State app sumber belum tersalin setelah rollback: ' . $progress->errorText($e);
                $this->apps()->update($appId, static function (array &$row): void {
                    $row['status'] = 'unknown';
                    $row['stage'] = 'migration_rollback';
                });
            }
        }

        if ($targetTouched && !$keepTarget) {
            $progress->progress($migrationId, 'rollback', 'Membersihkan target (' . $to . ') yang sempat ter-deploy ...');
            $cleanupDoc = $targetDoc !== [] ? $targetDoc : ['id' => $appId, 'name' => (string) ($summary['app'] ?? ''), 'server_id' => $to];
            try {
                $targetSide->teardown($cleanupDoc);
            } catch (\Throwable $e) {
                $summary['warnings'][] = 'Target tidak bisa dibersihkan otomatis: ' . $progress->errorText($e);
            }
        } elseif ($targetTouched) {
            $summary['warnings'][] = 'Target dibiarkan ter-deploy (--keep-target-on-failure).';
        }
    }

    /**
     * Sisi migrasi untuk server tertentu.
     *
     * @param array<string,mixed> $app
     */
    private function side(string $serverId, array $app): MigrationSide
    {
        if ($serverId === ServerStore::LOCAL_ID) {
            return $this->localSide !== null
                ? ($this->localSide)($app)
                : new LocalMigrationSide();
        }

        $server = $this->resolver()->resolve($serverId);
        if ($this->agentSide !== null) {
            return ($this->agentSide)($server, $app);
        }

        $agent = AgentDeployer::forServer($server, $this->client);
        if ($agent === null) {
            throw new RuntimeException('Server ' . $serverId . ' bukan server agent — migrasi dibatalkan.');
        }

        return new AgentMigrationSide($agent);
    }

    /** Preflight fail-fast (tanpa efek samping) untuk satu migrasi. */
    private function preflight(): MigrationPreflight
    {
        return new MigrationPreflight($this->apps);
    }

    /** Rekaman langkah/log/progres migrasi. */
    private function progressLog(): MigrationProgress
    {
        return new MigrationProgress($this->log, $this->logger);
    }

    /** Mutasi state app selama migrasi (switch/apply/snapshot/rollback record). */
    private function appState(): MigrationAppState
    {
        return new MigrationAppState($this->apps);
    }

    /** Remap riwayat/seleksi backup ke server tujuan. */
    private function backupRemap(MigrationProgress $progress): MigrationBackupRemap
    {
        return new MigrationBackupRemap($progress, $this->backupSelection, $this->backupRegistry);
    }

    /** Handover domain lama (vhost sumber + redirect parkir). */
    private function domainHandover(MigrationProgress $progress, ServerResolver $resolver): MigrationDomainHandover
    {
        return new MigrationDomainHandover($progress, $resolver, $this->apps, $this->redirector);
    }

    private function resolver(): ServerResolver
    {
        return new ServerResolver($this->servers());
    }

    private function apps(): AppStore
    {
        return $this->apps ?? new AppStore();
    }

    private function servers(): ServerStore
    {
        return $this->servers ?? new ServerStore();
    }

    private function log(): MigrationLog
    {
        return $this->log ?? new MigrationLog();
    }

    private function repo(): MigrationRepo
    {
        return $this->repo ?? new MigrationRepo();
    }

    private function lock(): MigrationLock
    {
        return $this->lock ?? new MigrationLock($this->log()->dir());
    }
}
