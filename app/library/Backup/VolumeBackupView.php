<?php
declare(strict_types=1);

namespace app\library\Backup;

use app\library\Docker\DockerClient;
use app\library\Storage\AppStore;

/**
 * Bacaan status backup untuk UI (`GET /api/backups/status`, arsip, ringkasan).
 *
 * Diekstrak dari `VolumeBackupService`: enumerasi target volume, cache katalog,
 * status run terakhir, overlay `container_state` live, entri arsip, snapshot
 * per volume, dan penyusunan baris ringkasan. Tanpa state lintas-request.
 */
final class VolumeBackupView
{
    /**
     * Timeout (detik) panggilan Engine **read-only** yang menyegarkan
     * `container_state` live pada `GET /api/backups/status` (satu panggilan
     * `GET /containers/json?all=1` per respons). Sengaja pendek: Engine yang
     * menggantung tidak boleh menahan polling UI — gagal/timeout ⇒ pemanggil
     * jatuh ke nilai cache, halaman tetap jalan.
     */
    private const LIVE_STATE_TIMEOUT = 5;

    public function __construct(
        private DockerClient $docker,
        private AppStore $apps,
        private VolumeStateGuard $guard,
        private BackupReport $report,
        private BackupCatalog $catalog,
        private BackupRegistry $registry,
        private VolumeBackupResticSpec $spec,
        private VolumeBackupCatalogWriter $catalogWriter,
    ) {
    }

    /**
     * Semua target backup (volume ber-label compose) + flag `orphaned`.
     *
     * @return array<int,array{name:string,project:string,app_id:?string,app_name:?string,orphaned:bool}>
     */
    public function targets(): array
    {
        $apps = $this->apps->all();
        $volumes = $this->docker->listVolumes(['label' => [VolumeTargetMap::LABEL_PROJECT]]);
        return VolumeTargetMap::build($volumes, $apps);
    }

    /**
     * Cache baris ringkasan terakhir — **tanpa** Engine/restic (murni baca file).
     * Dipakai `GET /api/backups/status`; polling hanya menyentuh Docker lewat
     * **satu** panggilan read-only untuk `container_state` (`overlayLiveContainerStates()`),
     * bukan Engine+restic penuh seperti "Segarkan" (`refreshCatalog()`).
     *
     * @return array{volumes:array<int,array<string,mixed>>,cached_at:?string}
     */
    public function catalog(): array
    {
        return $this->catalog->read();
    }

    /**
     * Status run terakhir **server ini** (`runtime/backup/status.json`).
     *
     * Dipakai `BackupJobRunner::volumeRows()` (agent) agar baris volume yang
     * dilaporkan ke control plane membawa `last_run_at`/`last_ok`/`last_message`
     * dari run terakhir server itu — tanpa ini kolom **Backup terakhir** selalu
     * "belum pernah" meski snapshot sudah ada.
     *
     * @return array<string,mixed>
     */
    public function lastStatus(): array
    {
        return $this->report->readStatus();
    }

    /**
     * Hitung ulang ringkasan secara **live** (Engine + restic) lalu simpan ke
     * cache; mengembalikan baris live. Dipakai tombol "Segarkan"
     * (`POST /backups/refresh`) — bukan polling status.
     *
     * @return array<int,array<string,mixed>>
     */
    public function refreshCatalog(): array
    {
        $targets = $this->targets();
        // Hitung snapshot live SEKALI: dipakai untuk kolom `snapshots` baris
        // maupun sinkronisasi/prune registry. `null` (repo tak terjangkau) dan
        // `[]` (repo terjangkau tetapi kosong/salah bucket) = "tidak diketahui"
        // → jangan prune (riwayat bisa hilang keliru); guard ada di
        // `BackupRegistry::syncCounts()`.
        $counts = $this->catalogWriter->snapshotCountsByVolume();
        $rows = $this->overviewWithCounts($targets, $this->report->readStatus(), $counts ?? []);
        $this->catalogWriter->backfillScheduled($rows);
        // Jalur lokal: pertahankan baris server agent yang sudah ada (Engine
        // host ini tidak bisa menghasilkannya kembali).
        $this->catalog->write($rows, true);
        $this->catalogWriter->syncRegistryCounts($counts);
        $this->catalogWriter->backfillRegistry($rows);

        return $rows;
    }

    /**
     * Keadaan container **live** per volume — SATU panggilan read-only
     * `GET /containers/json?all=1` untuk **seluruh** volume sekaligus (bukan
     * satu panggilan per volume: `N` volume tidak boleh berarti `N` panggilan
     * Engine pada jalur polling).
     *
     * Peta dibangun dari `Mounts[]` baris Engine (`Type === 'volume'` **dan**
     * `Name` non-kosong; bind mount / mount tanpa nama diabaikan), lalu tiap
     * volume diringkas dengan **presedensi yang sama** seperti
     * `{@see self::containerState()}` (ada `running` ⇒ `running`; selain itu
     * state non-kosong pertama; tanpa container ⇒ `none`) — presedensi tidak
     * diduplikasi.
     *
     * Kegagalan Engine (socket hilang, timeout, respons rusak) ⇒ `null`
     * (bukan exception): pemanggil memakai nilai cache agar halaman tetap jalan.
     *
     * @param int $timeoutSeconds timeout per-request panggilan Engine (detik)
     * @return array<string,string>|null nama volume ⇒ state; `null` = Engine tak terbaca
     */
    public function containerStatesLive(int $timeoutSeconds = self::LIVE_STATE_TIMEOUT): ?array
    {
        try {
            // Argumen ke-2 = timeout per-request (`DockerClient::listContainers()`).
            $containers = $this->docker->listContainers([], $timeoutSeconds);
        } catch (\Throwable $e) {
            // Engine tak terjangkau/gagal → "tidak diketahui" (bukan error keras).
            return null;
        }

        $byVolume = [];
        foreach ($containers as $container) {
            if (!is_array($container)) {
                continue;
            }

            // Bentuk minimal yang dibaca `self::containerState()` — `State` huruf
            // besar dari Engine dinormalkan seperti `VolumeStateGuard::containersForVolume()`.
            $state = strtolower((string) ($container['State'] ?? ''));
            $summary = ['state' => $state, 'running' => $state === 'running'];

            foreach (self::volumeMountNames($container) as $name) {
                $byVolume[$name][] = $summary;
            }
        }

        $states = [];
        foreach ($byVolume as $name => $summaries) {
            $states[$name] = self::containerState($summaries);
        }

        return $states;
    }

    /**
     * Tempelkan `container_state` **live** ke baris ringkasan (hasil cache).
     *
     * Kolom lain (`snapshots`, `last_run_at`, `last_ok`, `last_message`,
     * `strategy`, `orphaned`, `app_*`, `scheduled`, biaya) **tidak** disentuh —
     * hanya `container_state` yang diambil dari Engine, karena itulah satu-satunya
     * kolom yang bisa basi antara dua run/refresh.
     *
     * Jalur murah: tanpa baris ⇒ **tanpa** panggilan Engine; Engine gagal ⇒ baris
     * dikembalikan apa adanya (nilai cache dipertahankan). Kunci & urutan baris
     * tidak berubah (`container_state` sudah ada di baris cache).
     *
     * @param array<int,array<string,mixed>> $rows baris ringkasan (hasil cache/`overview()`)
     * @param int $timeoutSeconds timeout per-request panggilan Engine (detik)
     * @return array<int,array<string,mixed>>
     */
    public function overlayLiveContainerStates(array $rows, int $timeoutSeconds = self::LIVE_STATE_TIMEOUT): array
    {
        if ($rows === []) {
            return $rows;
        }

        $states = $this->containerStatesLive($timeoutSeconds);
        if ($states === null) {
            return $rows;
        }

        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = (string) ($row['name'] ?? '');
            // Volume tanpa container hidup ⇒ `none` (sama dengan `overview()`).
            $row['container_state'] = $states[$name] ?? 'none';
            $rows[$index] = $row;
        }

        return $rows;
    }

    /**
     * Nama named volume yang di-mount sebuah baris `/containers/json`.
     *
     * Hanya `Mounts[].Type === 'volume'` dengan `Name` non-kosong yang dihitung;
     * bind mount (`Type === 'bind'`), tmpfs, dan mount anonymous (tanpa `Name`)
     * diabaikan karena bukan target backup.
     *
     * @param array $container baris Engine (`Mounts[]`)
     * @return array<int,string>
     */
    private static function volumeMountNames(array $container): array
    {
        $names = [];
        foreach ((array) ($container['Mounts'] ?? []) as $mount) {
            if (!is_array($mount) || (string) ($mount['Type'] ?? '') !== 'volume') {
                continue;
            }
            $name = (string) ($mount['Name'] ?? '');
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Entri riwayat (registry) yang namanya **tidak ada** di daftar volume aktif
     * (cache `BackupCatalog`) — mis. app sudah dihapus total beserta volumenya.
     *
     * Murni baca berkas (tanpa Engine/restic) sehingga aman untuk polling status;
     * tiap entri diberi kunci `name`. Otorisasi (admin-only) ditegakkan controller.
     *
     * @return array<int,array<string,mixed>>
     */
    public function archived(): array
    {
        $active = [];
        foreach ($this->catalog->read()['volumes'] as $row) {
            if (is_array($row) && isset($row['name'])) {
                // Kunci aktif ikut dimensi server (F4): volume server agent tidak
                // boleh dianggap "masih ada" hanya karena namanya cocok dengan
                // volume lokal, dan sebaliknya.
                $serverId = isset($row['server_id']) && is_scalar($row['server_id'])
                    ? (string) $row['server_id']
                    : '';
                $active[BackupRegistry::scopeKey($serverId, (string) $row['name'])] = true;
            }
        }

        $rows = [];
        foreach ($this->registry->read() as $key => $entry) {
            $key = (string) $key;
            if (isset($active[$key])) {
                continue;
            }
            $entry['name'] = BackupRegistry::volumeOfKey($key);
            $entry['server_id'] = is_array($entry) && isset($entry['server_id']) && is_scalar($entry['server_id'])
                ? (string) $entry['server_id']
                : BackupRegistry::serverOfKey($key);
            $rows[] = $entry;
        }

        usort($rows, static function (array $a, array $b): int {
            return strcmp((string) ($a['last_backed_up_at'] ?? ''), (string) ($b['last_backed_up_at'] ?? ''))
                ?: strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        return $rows;
    }

    /**
     * Snapshot restic untuk sebuah volume (tag `volume:<nama>`).
     *
     * @return array<int,array{id:string,time:string,tags:array<int,string>,size:int,paths:array<int,string>}>
     */
    public function snapshotsFor(string $volume): array
    {
        VolumeStateGuard::assertVolumeName($volume);
        $rows = $this->spec->withResticSpec([], function (array $spec) use ($volume): array {
            return $this->spec->createRunner($spec)->snapshots(['volume:' . $volume]);
        });

        $snapshots = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['short_id'] ?? $row['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $summary = is_array($row['summary'] ?? null) ? $row['summary'] : [];
            $snapshots[] = [
                'id' => $id,
                'time' => (string) ($row['time'] ?? ''),
                'tags' => array_values(array_map('strval', (array) ($row['tags'] ?? []))),
                'size' => (int) ($summary['total_bytes_processed'] ?? $summary['total_bytes'] ?? $row['size'] ?? 0),
                'paths' => array_values(array_map('strval', (array) ($row['paths'] ?? []))),
            ];
        }

        return $snapshots;
    }

    /**
     * Ringkasan per volume untuk UI (`GET /api/backups/status`).
     *
     * `snapshots` = jumlah snapshot restic per volume (satu panggilan restic
     * untuk semua volume; dilewati bila repo belum dikonfigurasi).
     *
     * @param array<int,array{name:string,project:string,app_id:?string,app_name:?string,orphaned:bool}> $targets
     * @param array $lastStatus isi `status.json` (untuk `last_*`)
     * @return array<int,array<string,mixed>>
     */
    public function overview(array $targets, array $lastStatus = []): array
    {
        return $this->overviewWithCounts($targets, $lastStatus, $this->catalogWriter->snapshotCountsByVolume() ?? []);
    }

    /**
     * Inti `overview()` dengan jumlah snapshot yang sudah dihitung pemanggil —
     * menghindari panggilan restic ganda saat jalur refresh/run ingin **sekali**
     * hitung untuk kolom `snapshots` **dan** sinkronisasi registry.
     *
     * @param array<int,array{name:string,project:string,app_id:?string,app_name:?string,orphaned:bool}> $targets
     * @param array $lastStatus isi `status.json` (untuk `last_*`)
     * @param array<string,int> $counts jumlah snapshot per volume
     * @return array<int,array<string,mixed>>
     */
    public function overviewWithCounts(array $targets, array $lastStatus, array $counts): array
    {
        $byVolume = [];
        foreach ((array) ($lastStatus['volumes'] ?? []) as $row) {
            if (is_array($row) && isset($row['name'])) {
                $byVolume[(string) $row['name']] = $row;
            }
        }

        $dbDumpEnabled = (bool) config('deploy.volume_backup_db_dump_enabled', true);

        $rows = [];
        foreach ($targets as $target) {
            $name = (string) $target['name'];
            $containers = [];
            try {
                $containers = $this->guard->containersForVolume($name);
            } catch (\Throwable $e) {
                $containers = [];
            }

            $last = $byVolume[$name] ?? [];
            $rows[] = [
                'name' => $name,
                'project' => (string) $target['project'],
                'app_id' => $target['app_id'],
                'app_name' => $target['app_name'],
                'orphaned' => (bool) $target['orphaned'],
                'strategy' => BackupStrategyResolver::resolve($containers, $dbDumpEnabled),
                'container_state' => self::containerState($containers),
                'last_run_at' => $last['finished_at'] ?? null,
                'last_ok' => (($last['status'] ?? '') === 'ok'),
                'last_message' => $last['error'] ?? null,
                'snapshots' => (int) ($counts[$name] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * Presedensi state container (satu sumber untuk ringkasan & overlay live).
     *
     * @param array<int,array{state?:string,running?:bool}> $containers
     */
    private static function containerState(array $containers): string
    {
        if ($containers === []) {
            return 'none';
        }
        foreach ($containers as $container) {
            if (!empty($container['running'])) {
                return 'running';
            }
        }
        foreach ($containers as $container) {
            $state = (string) ($container['state'] ?? '');
            if ($state !== '') {
                return $state;
            }
        }
        return 'unknown';
    }
}
