<?php
declare(strict_types=1);

namespace app\library\Backup;

use RuntimeException;

/**
 * Operasi backup **per volume/project**: dump DB, snapshot volume (dengan
 * stop/start terjamin `finally`), tunggu container berhenti, dan retensi
 * `forget` per mode.
 *
 * Diekstrak dari `VolumeBackupService`; isi method dipindahkan apa adanya agar
 * urutan efek samping (start ulang di `finally`, retensi per mode) dan bentuk
 * baris tetap identik. Instance per pemakaian; tanpa state lintas-request.
 */
final class VolumeBackupWorker
{
    private const POLICY_STOP = 'stop';
    private const POLICY_SKIP = 'skip';

    public function __construct(
        private VolumeStateGuard $guard,
        private DumpRunner $dumper,
        private VolumeBackupResticSpec $spec,
        private BackupSelection $selection,
    ) {
    }

    /**
     * @param array{target:array,containers:array,strategy:string} $plan
     * @param array<string,array> $appById
     * @param string $mode mode retensi (`snapshot`/`sync`) untuk `forget`
     * @return array<string,mixed>
     */
    public function backupDump(array $plan, array $appById, string $host, string $project, string $mode = BackupSelection::MODE_SNAPSHOT): array
    {
        $target = $plan['target'];
        $t0 = microtime(true);
        $row = $this->baseRow($target, BackupStrategyResolver::STRATEGY_DUMP);
        $row['started_at'] = date('c');

        try {
            $container = '';
            foreach ($plan['containers'] as $candidate) {
                if (!empty($candidate['is_db']) && !empty($candidate['running'])) {
                    $container = (string) $candidate['name'];
                    break;
                }
            }
            if ($container === '') {
                throw new RuntimeException('Container DB berjalan tidak ditemukan untuk strategi dump.');
            }

            $app = $appById[(string) ($target['app_id'] ?? '')] ?? [];
            $timestamp = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
            $dump = $this->dumper->dump($project, $app, $container, $timestamp);

            try {
                $outcome = $this->withResticSpec(
                    [$dump['dir'] . ':' . ResticRunner::DATA_PATH . ':ro'],
                    function (array $spec) use ($target, $host, $mode): array {
                        $runner = $this->spec->createRunner($spec);
                        $result = $runner->backup(
                            [ResticRunner::DATA_PATH],
                            $this->tags($target, BackupStrategyResolver::STRATEGY_DUMP),
                            $host
                        );

                        return [
                            'result' => $result,
                            'forget_error' => $this->forget($runner, (string) $target['name'], $mode),
                        ];
                    }
                );
            } catch (\Throwable $e) {
                // Dump sudah dibuat tetapi unggah restic gagal: buang hanya
                // direktori dump run ini (dump sukses sebelumnya tetap utuh).
                try {
                    $this->dumper->cleanup((string) ($dump['dir'] ?? ''));
                } catch (\Throwable) {
                    // best-effort: jangan menutupi error restic asli.
                }
                throw $e;
            }

            $row['status'] = 'ok';
            $row['snapshot_id'] = ResticRunner::parseSnapshotId($outcome['result']['stdout'] . "\n" . $outcome['result']['stderr']);
            $row['bytes'] = (int) $dump['bytes'];
            $row['error'] = $outcome['forget_error'];

            // Staging dump **dipertahankan** (unduhan agent `GET /backups/dump`
            // membaca dump terbaru via `DumpStaging::latest()`); rapikan dump
            // lama lewat retensi bersama. Best-effort: kegagalan prune tidak
            // menggagalkan run yang sudah sukses.
            $this->pruneStagingBestEffort();
        } catch (\Throwable $e) {
            $row['status'] = 'failed';
            $row['error'] = $e->getMessage();
        }

        $row['finished_at'] = date('c');
        $row['duration_ms'] = (int) round((microtime(true) - $t0) * 1000);
        return $row;
    }

    /**
     * Snapshot seluruh volume non-DB milik satu project. Stop/start dilakukan
     * **sekali per app**; start ulang dijamin lewat `finally`.
     *
     * @param array<int,array{target:array,containers:array,strategy:string}> $plans
     * @param array<string,array> $appById
     * @param array<string,string> $modeOverrides nama volume ⇒ mode retensi (override eksplisit)
     * @return array<int,array<string,mixed>>
     */
    public function backupSnapshots(
        string $project,
        array $plans,
        array $appById,
        string $policy,
        string $host,
        array $modeOverrides = []
    ): array {
        $count = count($plans);
        $rows = [];
        $target0 = $plans[0]['target'];
        $app = $appById[(string) ($target0['app_id'] ?? '')] ?? null;
        $projectKnown = $app !== null;

        $anyRunning = false;
        foreach ($plans as $plan) {
            if (self::anyRunning($plan['containers'])) {
                $anyRunning = true;
                break;
            }
        }

        $shouldStop = $anyRunning && $policy === self::POLICY_STOP && $projectKnown;
        $stoppedForBackup = false;
        $startError = null;

        try {
            if ($shouldStop) {
                // Tandai sebelum stop: bila stop gagal di tengah (sebagian
                // container sudah berhenti), finally tetap menyalakan ulang.
                $stoppedForBackup = true;
                $this->guard->stopProject($project);
                $this->waitStopped(array_map(
                    static fn (array $p): string => (string) $p['target']['name'],
                    $plans
                ));
            }

            for ($i = 0; $i < $count; $i++) {
                $plan = $plans[$i];
                $target = $plan['target'];
                $row = $this->baseRow($target, BackupStrategyResolver::STRATEGY_SNAPSHOT);

                if ($anyRunning && !$projectKnown) {
                    $row['status'] = 'skipped';
                    $row['error'] = 'Volume yatim: container berjalan tidak dapat dihentikan (project tidak ada di apps.json).';
                    $row['finished_at'] = date('c');
                    $rows[$i] = $row;
                    continue;
                }

                // Policy `skip`: snapshot hanya sah saat container berhenti.
                // Bila container masih hidup, volume ini DILEWATI (status
                // `skipped` + alasan) — bukan dicap gagal. Error nyata
                // (restic/Engine) tetap `failed`.
                if ($policy === self::POLICY_SKIP && self::anyRunning($plan['containers'])) {
                    $row['status'] = 'skipped';
                    $row['error'] = 'Container masih berjalan dan policy VOLUME_BACKUP_SNAPSHOT_POLICY=skip — snapshot dilewati.';
                    $row['finished_at'] = date('c');
                    $rows[$i] = $row;
                    continue;
                }

                $mode = $this->modeFor((string) ($target['name'] ?? ''), $modeOverrides);
                $rows[$i] = $this->backupSnapshot($plan, $host, $mode);
            }
        } catch (\Throwable $e) {
            for ($i = count($rows); $i < $count; $i++) {
                $row = $this->baseRow($plans[$i]['target'], BackupStrategyResolver::STRATEGY_SNAPSHOT);
                $row['status'] = 'failed';
                $row['error'] = $e->getMessage();
                $rows[$i] = $row;
            }
        } finally {
            if ($stoppedForBackup) {
                try {
                    $this->guard->startProject($project);
                } catch (\Throwable $e) {
                    $startError = $e->getMessage();
                }
            }
        }

        if ($startError !== null) {
            foreach ($rows as $index => $row) {
                $message = 'Gagal menyalakan ulang app setelah snapshot: ' . $startError;
                $rows[$index]['error'] = trim(($row['error'] ?? '') !== '' ? $row['error'] . ' | ' . $message : $message);
            }
        }

        ksort($rows);
        return array_values($rows);
    }

    /**
     * @param array{target:array,containers:array,strategy:string} $plan
     * @param string $mode mode retensi (`snapshot`/`sync`) untuk `forget`
     * @return array<string,mixed>
     */
    public function backupSnapshot(array $plan, string $host, string $mode = BackupSelection::MODE_SNAPSHOT): array
    {
        $target = $plan['target'];
        $volume = (string) $target['name'];
        $t0 = microtime(true);
        $row = $this->baseRow($target, BackupStrategyResolver::STRATEGY_SNAPSHOT);
        $row['started_at'] = date('c');

        try {
            if ((bool) config('deploy.volume_backup_require_stopped', true)) {
                $this->guard->assertStopped($volume);
            }

            $outcome = $this->withResticSpec(
                [ResticRunner::volumeBind($volume, 'ro')],
                function (array $spec) use ($target, $volume, $host, $mode): array {
                    $runner = $this->spec->createRunner($spec);
                    $result = $runner->backup(
                        [ResticRunner::DATA_PATH],
                        $this->tags($target, BackupStrategyResolver::STRATEGY_SNAPSHOT),
                        $host
                    );

                    return [
                        'result' => $result,
                        'forget_error' => $this->forget($runner, $volume, $mode),
                    ];
                }
            );

            $row['status'] = 'ok';
            $row['snapshot_id'] = ResticRunner::parseSnapshotId($outcome['result']['stdout'] . "\n" . $outcome['result']['stderr']);
            $row['error'] = $outcome['forget_error'];
        } catch (\Throwable $e) {
            $row['status'] = 'failed';
            $row['error'] = $e->getMessage();
        }

        $row['finished_at'] = date('c');
        $row['duration_ms'] = (int) round((microtime(true) - $t0) * 1000);
        return $row;
    }

    /**
     * Tunggu seluruh container volume benar-benar berhenti (batas
     * `VOLUME_BACKUP_STOP_TIMEOUT`).
     *
     * @param array<int,string> $volumes
     */
    private function waitStopped(array $volumes): void
    {
        $timeout = max(1, (int) config('deploy.volume_backup_stop_timeout', 120));
        $deadline = microtime(true) + $timeout;
        foreach ($volumes as $volume) {
            while (true) {
                try {
                    $this->guard->assertStopped($volume);
                    break;
                } catch (\Throwable $e) {
                    if (microtime(true) >= $deadline) {
                        throw new RuntimeException(
                            "Container volume \"{$volume}\" belum berhenti setelah {$timeout} detik: " . $e->getMessage()
                        );
                    }
                    usleep(500000);
                }
            }
        }
    }

    /**
     * `restic forget --prune` retensi per volume, **per mode** (non-fatal: backup
     * sudah dibuat):
     *   - `sync`     ⇒ `--keep-last 1` (cermin: hanya snapshot terbaru);
     *   - `snapshot` ⇒ `--keep-daily` + `--keep-weekly` (tanpa `monthly`).
     *
     * Nilai ≤ 0 dibuang; tanpa kunci tersisa ⇒ tanpa forget (`null`).
     *
     * @return ?string pesan error retensi bila gagal (null bila sukses/dilewati)
     */
    private function forget(ResticRunner $runner, string $volume, string $mode): ?string
    {
        if (BackupSelection::normalizeMode($mode) === BackupSelection::MODE_SYNC) {
            $keep = ['last' => 1];
        } else {
            $keep = array_filter([
                'daily' => (int) config('deploy.volume_backup_keep_daily', 7),
                'weekly' => (int) config('deploy.volume_backup_keep_weekly', 4),
            ], static fn (int $value): bool => $value > 0);
        }
        if ($keep === []) {
            return null;
        }

        try {
            $runner->forget($keep, ['volume:' . $volume]);
            return null;
        } catch (\Throwable $e) {
            return 'Retensi (forget) gagal: ' . $e->getMessage();
        }
    }

    /**
     * Mode efektif sebuah volume: override eksplisit pemanggil menang, selain
     * itu store seleksi ({@see BackupSelection::modeOf()}; default `snapshot`).
     *
     * @param array<string,string> $modeOverrides
     */
    public function modeFor(string $volume, array $modeOverrides): string
    {
        return $modeOverrides[$volume] ?? $this->selection->modeOf($volume);
    }

    /**
     * Retensi staging dump (best-effort) memakai batas konfigurasi server yang
     * sama dengan `BackupJobRunner::dbDump()`. Kegagalan prune tidak pernah
     * menggagalkan run backup yang sudah sukses.
     */
    private function pruneStagingBestEffort(): void
    {
        try {
            (new DumpStaging($this->dumper->stagingRoot()))->pruneFromConfig();
        } catch (\Throwable $e) {
            // best-effort: dump terbaru tetap dipertahankan; percobaan berikutnya
            // akan merapikan lagi.
        }
    }

    /**
     * @param array<string,mixed> $target
     * @return array<string,mixed>
     */
    public static function baseRow(array $target, string $strategy): array
    {
        return [
            'name' => (string) $target['name'],
            'project' => (string) $target['project'],
            'app_id' => $target['app_id'] !== null ? (string) $target['app_id'] : null,
            'app_name' => $target['app_name'] !== null ? (string) $target['app_name'] : null,
            'orphaned' => (bool) $target['orphaned'],
            'strategy' => $strategy,
            'status' => 'failed',
            'snapshot_id' => null,
            'started_at' => null,
            'finished_at' => null,
            'duration_ms' => 0,
            'bytes' => 0,
            'error' => null,
        ];
    }

    /**
     * @param array<string,mixed> $target
     * @return array<int,string>
     */
    private function tags(array $target, string $strategy): array
    {
        $appId = (string) ($target['app_id'] ?? '');
        return [
            'volume:' . (string) $target['name'],
            'project:' . (string) $target['project'],
            'app:' . ($appId !== '' ? $appId : 'orphan'),
            'strategy:' . $strategy,
        ];
    }

    /**
     * Jalankan `$fn` dengan spec restic yang memakai env-file kredensial
     * per-run (lihat {@see VolumeBackupResticSpec::withResticSpec()}).
     *
     * @template T
     * @param array<int,string> $binds
     * @param callable(array<string,mixed>):T $fn
     * @return T
     */
    private function withResticSpec(array $binds, callable $fn): mixed
    {
        return $this->spec->withResticSpec($binds, $fn);
    }

    /**
     * Apakah ada container yang benar-benar `running` dalam daftar.
     *
     * @param array<int,array{running?:bool}> $containers
     */
    private static function anyRunning(array $containers): bool
    {
        foreach ($containers as $container) {
            if (!empty($container['running'])) {
                return true;
            }
        }
        return false;
    }
}
