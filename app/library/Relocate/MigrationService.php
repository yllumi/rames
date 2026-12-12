<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentAppProjection;
use app\library\Agent\AgentClient;
use app\library\Backup\BackupRegistry;
use app\library\Backup\BackupSelection;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\AppDirectory;
use app\library\Deploy\ComposeSource;
use app\library\Deploy\ContainerNames;
use app\library\Deploy\ServerResolver;
use app\library\Domain\AppDomains;
use app\library\Docker\AppPorts;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Update\AgentVersionGate;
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
 * dan tanpa secret di ringkasan/log.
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

    /**
     * Field state yang dipulihkan dari snapshot `stateSnapshot()` saat rollback.
     * `host_ports` **bukan** bagian daftar ini — snapshot-nya diambil terpisah di
     * `stateSnapshot()` dan memang ikut dikembalikan saat rollback (lihat
     * `rollback()` yang meng-unset lalu menulis ulang `host_ports`).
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

        $this->assertOriginManaged($app);
        if ($from === $to) {
            throw new InvalidArgumentException(
                'Server sumber dan tujuan sama (' . $to . ') — migrasi tidak diperlukan.'
            );
        }

        $this->assertNotBusy($app, $appId);

        $resolver = $this->resolver();
        $sourceServer = $this->resolveServer($resolver, $from, 'sumber');
        $targetServer = $this->resolveServer($resolver, $to, 'tujuan');

        $this->assertCapable($sourceServer, 'migration_push');
        $this->assertCapable($targetServer, 'migration_pull');

        // Repo migrasi di control plane hanya dipakai bila **sumber lokal**
        // (control plane menjalankan restic untuk push). Untuk agent → agent,
        // kedua worker memakai konfigurasi repo server masing-masing — termasuk
        // yang dikelola dashboard (`secrets/agent-restic.env`), sehingga .env
        // dashboard yang kosong tidak boleh memblokir migrasi antar-agent.
        if ($from === ServerStore::LOCAL_ID) {
            $this->repo()->assertConfigured();
        }

        $this->assertTargetAvailable($app, $to, $resolver);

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
            $this->logLine($migrationId, 'plan', 'Preflight lolos (dry-run) — tidak ada efek samping.');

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

            $previous = $this->stateSnapshot($app);
            $switched = false;
            $targetTouched = false;
            $sourceStopped = false;
            $targetDoc = [];
            $transferredVolumes = [];

            try {
                $this->step($migrationId, 'stop', 'Menghentikan app di server sumber (' . $from . ') ...');
                $sourceSide->stop($app);
                $sourceStopped = true;

                if ($includeData) {
                    $this->step($migrationId, 'push', 'Mengirim data app ke repo migrasi ...');
                    $summary['snapshots'] = $sourceSide->pushData($app, $migrationId, true, $this->progressLogger($migrationId));
                    foreach ((array) ($summary['snapshots']['volumes'] ?? []) as $volumeRow) {
                        $volumeName = is_array($volumeRow) ? trim((string) ($volumeRow['volume'] ?? '')) : '';
                        if ($volumeName !== '') {
                            $transferredVolumes[$volumeName] = $volumeName;
                        }
                    }
                    $this->recordSnapshots($migrationId, $summary['snapshots']);
                }

                $this->step($migrationId, 'switch', 'Memindahkan app ke server ' . $to . ' ...');
                $targetDoc = $this->switchServer($appId, $to, $migrationId);
                $switched = true;

                $targetTouched = true;
                $this->step($migrationId, 'deploy', 'Deploy app di server tujuan (' . $to . ') ...');
                $deployed = $targetSide->deploy($targetDoc, $this->progressLogger($migrationId));
                $targetDoc = $this->applyState($appId, $targetDoc, $deployed);

                if ($includeData) {
                    $this->step($migrationId, 'stop-target', 'Menghentikan app di target untuk restore data ...');
                    $targetSide->stop($targetDoc);

                    $this->step($migrationId, 'pull', 'Memulihkan data app di target ...');
                    $summary['snapshots'] = $targetSide->pullData($targetDoc, $migrationId, true, $this->progressLogger($migrationId));

                    $this->step($migrationId, 'start-target', 'Menjalankan kembali app di target ...');
                    $targetSide->start($targetDoc);
                }

                $this->step($migrationId, 'state', 'Menarik state eksekusi target ...');
                $state = $targetSide->state($targetDoc);
                if ($state !== []) {
                    $targetDoc = $this->applyState($appId, $targetDoc, $state);
                }

                $this->remapBackupsAfterMigration(
                    $migrationId,
                    $from,
                    $to,
                    $appId,
                    $appName,
                    $includeData,
                    array_values($transferredVolumes),
                    $summary
                );

                $this->log()->update($migrationId, function (array &$row) use ($summary): void {
                    $row['status'] = self::STATUS_DONE;
                    $row['snapshots'] = $summary['snapshots'];
                    $row['warnings'] = $summary['warnings'];
                    $row['finished_at'] = date('c');
                });
                $this->progress($migrationId, 'done', 'Migrasi selesai.');

                $summary['status'] = self::STATUS_DONE;

                return $summary;
            } catch (\Throwable $e) {
                $error = $this->errorText($e);
                $summary['status'] = self::STATUS_ERROR;
                $summary['error'] = $error;
                $this->progress($migrationId, 'error', $error);

                if (!$switched) {
                    // Belum ada perubahan record. Kembalikan app sumber agar tidak
                    // tertinggal mati bila kegagalan terjadi setelah stop/push.
                    if ($sourceStopped) {
                        try {
                            $sourceSide->start($app);
                        } catch (\Throwable $restart) {
                            $summary['warnings'][] = 'App sumber gagal dijalankan kembali: ' . $this->errorText($restart);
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
        $this->progress($migrationId, 'rollback', 'Rollback: mengembalikan app ke server ' . $from . ' ...');

        $reverted = $this->apps()->update($appId, function (array &$row) use ($from, $previous): void {
            $row['server_id'] = $from;
            foreach (self::STATE_FIELDS as $field) {
                unset($row[$field]);
            }
            unset($row['host_ports']);
            foreach ($previous as $field => $value) {
                $row[$field] = $value;
            }
        });

        try {
            $sourceSide->start($reverted);
        } catch (\Throwable $e) {
            $summary['warnings'][] = 'App sumber gagal dijalankan kembali: ' . $this->errorText($e);
        }

        // State sumber terbaru (bila agent) — state lokal sudah dikembalikan dari
        // snapshot `$previous`. Gagal menarik state ⇒ tandai `unknown`, jangan
        // mengaku app sehat.
        if ($from !== ServerStore::LOCAL_ID) {
            try {
                $doc = $sourceSide->state($reverted);
                if ($doc !== []) {
                    $this->applyState($appId, $reverted, $doc);
                }
            } catch (\Throwable $e) {
                $summary['warnings'][] = 'State app sumber belum tersalin setelah rollback: ' . $this->errorText($e);
                $this->apps()->update($appId, static function (array &$row): void {
                    $row['status'] = 'unknown';
                    $row['stage'] = 'migration_rollback';
                });
            }
        }

        if ($targetTouched && !$keepTarget) {
            $this->progress($migrationId, 'rollback', 'Membersihkan target (' . $to . ') yang sempat ter-deploy ...');
            $cleanupDoc = $targetDoc !== [] ? $targetDoc : ['id' => $appId, 'name' => (string) ($summary['app'] ?? ''), 'server_id' => $to];
            try {
                $targetSide->teardown($cleanupDoc);
            } catch (\Throwable $e) {
                $summary['warnings'][] = 'Target tidak bisa dibersihkan otomatis: ' . $this->errorText($e);
            }
        } elseif ($targetTouched) {
            $summary['warnings'][] = 'Target dibiarkan ter-deploy (--keep-target-on-failure).';
        }
    }

    /**
     * Pindahkan `server_id` + reset state turunan (atomik di store).
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed> dokumen app setelah switch
     */
    private function switchServer(string $appId, string $to, string $migrationId): array
    {
        return $this->apps()->update($appId, static function (array &$row) use ($to, $migrationId): void {
            $row['server_id'] = $to;
            $row['status'] = 'unknown';
            $row['stage'] = 'migration';
            $row['message'] = 'Migrasi ke server ' . $to . ' berjalan (migrasi ' . $migrationId . ').';
            $row['error'] = null;
            $row['containers'] = [];
            unset($row['host_ports']);
        });
    }

    /**
     * Terapkan sebagian dokumen state (hasil deploy/pull) ke store.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    private function applyState(string $appId, array $app, array $patch): array
    {
        $fields = array_merge(AgentAppProjection::EXECUTION, ['ssl_stage', 'ssl_message', 'ssl_error', 'ssl_expires_at', 'custom_ssl_status', 'custom_ssl_stage', 'custom_ssl_message', 'custom_ssl_error', 'custom_ssl_expires_at', 'host_ports']);
        foreach ($fields as $field) {
            if (array_key_exists($field, $patch)) {
                $app[$field] = $patch[$field];
            }
        }

        $fresh = $this->apps()->find($appId);
        if ($fresh === null) {
            return $app;
        }

        $changes = array_intersect_key($app, array_flip($fields));
        if ($changes === []) {
            return $fresh;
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
     * Pindahkan riwayat/seleksi backup volume ke scope server tujuan setelah
     * migrasi sukses sehingga tab Backup app menunjuk server baru.
     *
     * Kegagalan remap **tidak** menggagalkan migrasi (data sudah berpindah);
     * dilaporkan sebagai warning supaya operator bisa memperbaiki store/scope
     * secara manual. `include_data=false` tidak memindahkan data, jadi riwayat
     * backup sengaja dibiarkan di server sumber.
     *
     * @param array<int,string>   $volumes nama volume yang benar-benar dipindahkan (push sumber)
     * @param array<string,mixed> $summary ringkasan dimutasi (warnings)
     */
    private function remapBackupsAfterMigration(
        string $migrationId,
        string $from,
        string $to,
        string $appId,
        string $appName,
        bool $includeData,
        array $volumes,
        array &$summary
    ): void {
        if (!$includeData) {
            $summary['warnings'][] = 'Migrasi tanpa data: riwayat backup volume tetap di server sumber.';

            return;
        }

        $volumes = array_values(array_unique(array_filter(array_map(
            static fn (mixed $volume): string => trim((string) $volume),
            $volumes
        ), static fn (string $volume): bool => $volume !== '')));
        if ($volumes === []) {
            return;
        }

        $this->step($migrationId, 'backup', 'Memindahkan riwayat backup volume ke server tujuan ...');

        try {
            $selection = $this->backupSelection ?? new BackupSelection();
            if ($from === ServerStore::LOCAL_ID) {
                $selection->remapToServer($to, $volumes);
            } else {
                $selection->remapBetweenServers($from, $to, $volumes);
            }
        } catch (\Throwable $e) {
            $summary['warnings'][] = 'Seleksi backup tidak bisa diremap ke server tujuan: ' . $this->errorText($e);
        }

        try {
            $registry = $this->backupRegistry ?? new BackupRegistry();
            if ($from === ServerStore::LOCAL_ID) {
                $registry->remapToServer($to, $volumes, $appId, $appName);
            } else {
                $registry->remapBetweenServers($from, $to, $volumes, $appId, $appName);
            }
        } catch (\Throwable $e) {
            $summary['warnings'][] = 'Registry backup tidak bisa diremap ke server tujuan: ' . $this->errorText($e);
        }
    }

    /**
     * Preflight bentrok nama/domain/port/prefix container di target.
     *
     * @param array<string,mixed> $app
     */
    private function assertTargetAvailable(array $app, string $to, ServerResolver $resolver): void
    {
        $appId = (string) ($app['id'] ?? '');
        $name = trim((string) ($app['name'] ?? ''));
        $apps = $this->apps()->all();

        if ($name !== '' && $this->apps()->nameExistsOnServer($name, $to)) {
            throw new InvalidArgumentException(
                'Nama app "' . $name . '" sudah dipakai di server tujuan (' . $to . ') — migrasi dibatalkan.'
            );
        }

        $probe = $app;
        $probe['server_id'] = $to;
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
            $owner = AppDomains::ownerOf($apps, $domain, $appId, $to);
            if ($owner !== null) {
                throw new InvalidArgumentException(
                    'Domain ' . $domain . ' sudah dipakai app "' . (string) ($owner['app_name'] ?? '?')
                    . '" di server tujuan (' . $to . ') — migrasi dibatalkan.'
                );
            }
        }

        foreach (AppPorts::all($app) as $port) {
            $host = (int) ($port['host'] ?? 0);
            if ($host <= 0) {
                continue;
            }
            $owner = AppPorts::conflictsOn($apps, $host, $to, $appId);
            if ($owner !== null) {
                throw new InvalidArgumentException(
                    'Host port ' . $host . ' sudah dipakai app "' . (string) ($owner['name'] ?? '?')
                    . '" di server tujuan (' . $to . ') — ubah port app sebelum migrasi.'
                );
            }
        }

        $prefix = ContainerNames::normalizePrefix($app['container_prefix'] ?? '');
        if ($prefix !== '') {
            foreach ($apps as $other) {
                if ((string) ($other['id'] ?? '') === $appId || AppStore::serverIdOf($other) !== $to) {
                    continue;
                }
                if (ContainerNames::normalizePrefix($other['container_prefix'] ?? '') === $prefix) {
                    throw new InvalidArgumentException(
                        'Prefix container "' . $prefix . '" sudah dipakai app "' . (string) ($other['name'] ?? '?')
                        . '" di server tujuan (' . $to . ') — migrasi dibatalkan.'
                    );
                }
            }
        }
    }

    /**
     * Tolak app yang sedang diproses proses lain: deploy berjalan (`status`
     * `deploying`) atau migrasi berjalan (`stage` `migration`). Lock per app
     * menutup sisa jendela balapan setelah preflight.
     *
     * @param array<string,mixed> $app
     * @throws MigrationBusyException
     */
    private function assertNotBusy(array $app, string $appId): void
    {
        $status = strtolower(trim((string) ($app['status'] ?? '')));
        $stage = strtolower(trim((string) ($app['stage'] ?? '')));

        if ($status === 'deploying') {
            throw new MigrationBusyException(
                'App "' . $appId . '" sedang deploying — tunggu sampai deploy selesai sebelum migrasi.'
            );
        }
        if ($stage === 'migration') {
            throw new MigrationBusyException(
                'App "' . $appId . '" sedang dimigrasikan (stage=migration) — migrasi lain tidak boleh berjalan bersamaan.'
            );
        }
    }

    /**
     * `origin` harus managed: app folder/imported tidak punya artefak yang bisa
     * dikelola server lain.
     *
     * @param array<string,mixed> $app
     * @throws InvalidArgumentException
     */
    private function assertOriginManaged(array $app): void
    {
        if (AppDirectory::isFolder($app)) {
            throw new InvalidArgumentException(
                'App mode folder project (origin=folder) memakai folder milik host ini — tidak bisa dimigrasikan.'
            );
        }
        if (ComposeSource::isImported($app)) {
            throw new InvalidArgumentException(
                'App hasil impor project compose eksternal (origin=imported) tidak dikelola Rames — tidak bisa dimigrasikan.'
            );
        }
    }

    /**
     * Baris server target/sumber yang aktif & sah.
     *
     * @return array<string,mixed>
     */
    private function resolveServer(ServerResolver $resolver, string $serverId, string $role): array
    {
        try {
            $server = $resolver->resolve($serverId);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException('Server ' . $role . ' tidak dikenal: ' . $e->getMessage());
        }

        if (!ServerResolver::isEnabled($server)) {
            throw new InvalidArgumentException('Server ' . $role . ' (' . $serverId . ') dinonaktifkan — aktifkan dulu.');
        }

        if (!ServerResolver::isLocal($server)) {
            try {
                ServerResolver::baseUrl($server);
            } catch (RuntimeException $e) {
                throw new InvalidArgumentException('Konfigurasi server ' . $role . ' tidak valid: ' . $e->getMessage());
            }
        }

        return $server;
    }

    /**
     * Fail-closed dukungan op migrasi oleh server agent. Server lokal selalu
     * mampu (kode yang sama sudah memuat kelasnya).
     *
     * @param array<string,mixed> $server
     * @throws InvalidArgumentException
     */
    private function assertCapable(array $server, string $op): void
    {
        if (ServerResolver::isLocal($server)) {
            return;
        }

        if (!in_array($op, \app\library\Deploy\DeployWorkerLauncher::MODES, true)) {
            throw new RuntimeException(
                'Op "' . $op . '" belum ada di worker deploy kode ini — migrasi dibatalkan (kesalahan implementasi).'
            );
        }

        $report = AgentVersionGate::check($server, $op);
        if (!$report['ok']) {
            throw new InvalidArgumentException(implode(' ', $report['errors']));
        }

        if (!in_array($op, $report['capabilities'], true)) {
            throw new InvalidArgumentException(
                'Server "' . trim((string) ($server['name'] ?? ($server['id'] ?? ''))) . '": agen belum melaporkan '
                . 'dukungan op `' . $op . '` — perbarui agen di server itu lalu jalankan Test connection sebelum migrasi '
                . '(capabilities lama/kosong tidak ditebak).'
            );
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

    /**
     * @param array<string,mixed> $snapshots
     */
    private function recordSnapshots(string $migrationId, array $snapshots): void
    {
        $this->log()->update($migrationId, static function (array &$row) use ($snapshots): void {
            $row['snapshots'] = $snapshots;
        });
    }

    private function step(string $migrationId, string $stage, string $message): void
    {
        $this->log()->update($migrationId, static function (array &$row) use ($stage, $message): void {
            $row['steps'][] = ['at' => date('c'), 'stage' => $stage, 'message' => $message];
        });
        $this->progress($migrationId, $stage, $message);
    }

    /** Callback logger untuk job agent (meneruskan baris log ke log migrasi). */
    private function progressLogger(string $migrationId): callable
    {
        return function (string $stage, string $message) use ($migrationId): void {
            $this->progress($migrationId, $stage, $message);
        };
    }

    /** Tulis progres ke berkas log migrasi + teruskan ke logger pemanggil. */
    private function progress(string $migrationId, string $stage, string $message): void
    {
        $this->log()->append($migrationId, $stage, $message);
        $this->logLine($migrationId, $stage, $message);
    }

    /** Logger pemanggil saja (dipakai dry-run yang tidak boleh menulis apa pun). */
    private function logLine(string $migrationId, string $stage, string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($stage, $message);
        }
    }

    /** Pesan galat ringkas satu baris (tanpa newline). */
    private function errorText(\Throwable $e): string
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));

        return $message !== '' ? $message : 'galat tanpa pesan';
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
