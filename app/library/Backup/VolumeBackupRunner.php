<?php
declare(strict_types=1);

namespace app\library\Backup;

use app\library\Docker\DockerClient;
use app\library\Storage\AppStore;
use RuntimeException;

/**
 * Orkestrasi satu run backup volume: seleksi target, proses serial per project,
 * lalu tulis status/katalog/riwayat.
 *
 * Diekstrak dari `VolumeBackupService` (method dipindahkan apa adanya) agar
 * service asli tetap menjadi fasad publik. Instance per pemakaian; tanpa state
 * lintas-request.
 */
final class VolumeBackupRunner
{
    private const POLICY_STOP = 'stop';
    private const POLICY_SKIP = 'skip';

    public function __construct(
        private DockerClient $docker,
        private AppStore $apps,
        private VolumeStateGuard $guard,
        private BackupSelection $selection,
        private VolumeBackupWorker $worker,
        private VolumeBackupCatalogWriter $catalogWriter,
        private VolumeBackupView $view,
        private BackupReport $report,
        private VolumeBackupResticSpec $spec,
        private \Closure $logger,
        private ?string $snapshotPolicy,
        private bool $recordHistory,
    ) {
    }

    /**
     * @param array{trigger?:string,host?:string,volumes?:array<int,string>|null,modes?:array<string,string>} $options
     * @return array<string,mixed>
     */
    public function execute(array $options): array
    {
        // Bersihkan sisa env-file kredensial dari run yang crash (SIGKILL dsb.)
        // SEBELUM menulis yang baru — kredensial tidak boleh menumpuk di disk.
        $this->spec->sweepStale();

        $startedAt = date('c');
        $runId = bin2hex(random_bytes(8));
        $trigger = (string) ($options['trigger'] ?? 'manual');
        $host = (string) ($options['host'] ?? (gethostname() ?: 'rames'));
        $filter = $this->volumeFilter($options['volumes'] ?? null);

        $dbDumpEnabled = (bool) config('deploy.volume_backup_db_dump_enabled', true);
        $policy = $this->snapshotPolicy ?? (string) config('deploy.volume_backup_snapshot_policy', self::POLICY_STOP);
        if (!in_array($policy, [self::POLICY_STOP, self::POLICY_SKIP], true)) {
            $policy = self::POLICY_STOP;
        }

        // Override mode eksplisit (jalur agent) menang atas store seleksi.
        $modeOverrides = self::modeOverrides($options['modes'] ?? null);

        $apps = $this->apps->all();
        $appById = [];
        foreach ($apps as $app) {
            $appById[(string) ($app['id'] ?? '')] = $app;
        }

        $targets = VolumeTargetMap::build(
            $this->docker->listVolumes(['label' => [VolumeTargetMap::LABEL_PROJECT]]),
            $apps
        );
        if ($filter !== null) {
            $targets = array_values(array_filter(
                $targets,
                static fn (array $t): bool => isset($filter[(string) $t['name']])
            ));
        } elseif ($trigger === 'schedule') {
            // Run berkala (timer) memilih volume lewat seleksi per-volume
            // (default OFF/opt-in; volume yang sudah punya snapshot di-backfill
            // otomatis ke ON). Murni baca store `backup` — tanpa
            // panggilan Engine/restic tambahan. Daftar volume eksplisit (manual)
            // TIDAK disaring; pemanggil sudah memilih.
            $targets = array_values(array_filter(
                $targets,
                fn (array $t): bool => $this->selection->isScheduled((string) $t['name'])
            ));
        }

        $this->report->writeStatus([
            'run_id' => $runId,
            'trigger' => $trigger,
            'host' => $host,
            'status' => 'running',
            'running' => true,
            'started_at' => $startedAt,
            'volumes' => [],
            'totals' => ['volumes' => count($targets), 'ok' => 0, 'failed' => 0, 'skipped' => 0, 'bytes' => 0],
        ]);

        $t0 = microtime(true);
        $rows = [];
        $byProject = [];
        foreach ($targets as $target) {
            $byProject[(string) $target['project']][] = $target;
        }

        foreach ($byProject as $project => $group) {
            foreach ($this->processProject((string) $project, $group, $appById, $dbDumpEnabled, $policy, $host, $modeOverrides) as $row) {
                $rows[] = $row;
                $this->logLine(
                    (string) $project,
                    sprintf(
                        '%s %s%s',
                        $row['name'],
                        $row['status'],
                        ($row['error'] ?? null) !== null ? ' — ' . $row['error'] : ''
                    )
                );
            }
        }

        $totals = ['volumes' => count($rows), 'ok' => 0, 'failed' => 0, 'skipped' => 0, 'bytes' => 0];
        foreach ($rows as $row) {
            if ($row['status'] === 'ok') {
                $totals['ok']++;
            } elseif ($row['status'] === 'skipped') {
                $totals['skipped']++;
            } else {
                $totals['failed']++;
            }
            $totals['bytes'] += (int) ($row['bytes'] ?? 0);
        }

        $status = $totals['failed'] === 0
            ? 'ok'
            : ($totals['ok'] > 0 ? 'partial' : 'failed');

        $run = [
            'run_id' => $runId,
            'trigger' => $trigger,
            'host' => $host,
            'status' => $status,
            'running' => false,
            'started_at' => $startedAt,
            'finished_at' => date('c'),
            'duration_ms' => (int) round((microtime(true) - $t0) * 1000),
            'totals' => $totals,
            'summary' => ['ok' => $totals['ok'], 'failed' => $totals['failed'], 'skipped' => $totals['skipped']],
            'volumes' => $rows,
        ];
        if ($status === 'failed' && $rows !== []) {
            $firstError = null;
            foreach ($rows as $row) {
                if (($row['error'] ?? null) !== null) {
                    $firstError = (string) $row['error'];
                    break;
                }
            }
            $run['error'] = $firstError ?? 'Semua volume gagal di-backup.';
        }

        $this->report->writeStatus($run);
        $this->report->appendRun($run);

        // Riwayat permanen: catat volume yang sukses (best-effort) — hanya di host
        // pemilik riwayat (control plane); server agent tidak menulis riwayat.
        if ($this->recordHistory) {
            $this->catalogWriter->recordRegistry($rows);
        }

        // Segarkan cache ringkasan dari data live (satu pass tambahan; run harian,
        // bukan polling). Fail-safe: kegagalan cache tidak menggagalkan run.
        $this->catalogWriter->writeCatalog($run, $this->view);

        return $run;
    }

    /**
     * @param array<int,array> $group
     * @param array<string,array> $appById
     * @param array<string,string> $modeOverrides nama volume ⇒ mode (override eksplisit)
     * @return array<int,array<string,mixed>>
     */
    private function processProject(
        string $project,
        array $group,
        array $appById,
        bool $dbDumpEnabled,
        string $policy,
        string $host,
        array $modeOverrides = []
    ): array {
        $rows = [];
        $plans = [];
        foreach ($group as $target) {
            try {
                $containers = $this->guard->containersForVolume((string) $target['name']);
                $strategy = BackupStrategyResolver::resolve($containers, $dbDumpEnabled);
            } catch (\Throwable $e) {
                // Tidak bisa memeriksa Engine untuk volume ini → catat gagal,
                // volume lain tetap diproses (kegagalan tidak menular).
                $row = VolumeBackupWorker::baseRow($target, BackupStrategyResolver::STRATEGY_SNAPSHOT);
                $row['status'] = 'failed';
                $row['error'] = $e->getMessage();
                $row['finished_at'] = date('c');
                $rows[] = $row;
                continue;
            }
            $plans[] = ['target' => $target, 'containers' => $containers, 'strategy' => $strategy];
        }

        // Fase 1 — strategi dump (container DB hidup).
        foreach ($plans as $plan) {
            if ($plan['strategy'] !== BackupStrategyResolver::STRATEGY_DUMP) {
                continue;
            }
            $volume = (string) ($plan['target']['name'] ?? '');
            $rows[] = $this->worker->backupDump(
                $plan,
                $appById,
                $host,
                $project,
                $this->worker->modeFor($volume, $modeOverrides)
            );
        }

        // Fase 2 — strategi snapshot (butuh container berhenti).
        $snapshotPlans = array_values(array_filter(
            $plans,
            static fn (array $p): bool => $p['strategy'] === BackupStrategyResolver::STRATEGY_SNAPSHOT
        ));
        if ($snapshotPlans !== []) {
            $rows = array_merge(
                $rows,
                $this->worker->backupSnapshots($project, $snapshotPlans, $appById, $policy, $host, $modeOverrides)
            );
        }

        return $rows;
    }

    /**
     * Normalisasi opsi `modes` (`nama volume ⇒ mode`) menjadi peta mode valid.
     *
     * Kunci kosong/bukan skalar diabaikan; nilai tak dikenal ⇒ `snapshot`
     * ({@see BackupSelection::normalizeMode()}).
     *
     * @param mixed $modes
     * @return array<string,string>
     */
    private static function modeOverrides(mixed $modes): array
    {
        if (!is_array($modes)) {
            return [];
        }

        $out = [];
        foreach ($modes as $name => $mode) {
            $name = trim((string) $name);
            if ($name === '' || !is_scalar($mode)) {
                continue;
            }
            $out[$name] = BackupSelection::normalizeMode((string) $mode);
        }

        return $out;
    }

    /**
     * Filter volume opsional dari pemanggil (`null` = semua); nama divalidasi.
     *
     * @param mixed $volumes
     * @return array<string,bool>|null
     */
    private function volumeFilter(mixed $volumes): ?array
    {
        if ($volumes === null) {
            return null;
        }
        $filter = [];
        foreach ((array) $volumes as $name) {
            $name = (string) $name;
            if ($name === '') {
                continue;
            }
            try {
                VolumeStateGuard::assertVolumeName($name);
            } catch (\Throwable $e) {
                throw new RuntimeException($e->getMessage());
            }
            $filter[$name] = true;
        }
        return $filter === [] ? null : $filter;
    }

    private function logLine(string $project, string $message): void
    {
        ($this->logger)($project, $message);
    }
}
