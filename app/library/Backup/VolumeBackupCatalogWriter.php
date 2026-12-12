<?php
declare(strict_types=1);

namespace app\library\Backup;

/**
 * Penulis cache katalog ringkasan + riwayat (registry) volume backup.
 *
 * Diekstrak dari `VolumeBackupService`: menulis cache baris ringkasan
 * (`BackupCatalog`), mem-backfill seleksi/riwayat, menghitung jumlah snapshot
 * live per volume, dan menyinkronkan hitungan registry. Semua operasi tulis di
 * sini **best-effort** — kegagalan tidak boleh menggagalkan run/refresh.
 * Instance per pemakaian; tanpa state lintas-request.
 */
final class VolumeBackupCatalogWriter
{
    /**
     * Timeout (detik) untuk panggilan `restic snapshots` **penghitung** di
     * endpoint status (`GET /api/backups/status`). Sengaja pendek agar S3 yang
     * lambat/tak terjangkau tidak menggantung UI sampai `volume_backup_timeout`
     * (3600 dtk); timeout → exception tertangkap → jumlah snapshot `0` tanpa
     * menutup bagian status lain.
     */
    private const SNAPSHOT_COUNT_TIMEOUT = 15;

    public function __construct(
        private BackupCatalog $catalog,
        private BackupRegistry $registry,
        private BackupSelection $selection,
        private VolumeBackupResticSpec $spec,
    ) {
    }

    /**
     * Tulis cache baris ringkasan dari data live. **Best-effort** — kegagalan
     * (Engine/restic/berkas) diabaikan agar tidak menggagalkan run yang sudah
     * sukses.
     *
     * @param array<string,mixed> $run status run baru (untuk kolom `last_*`)
     */
    public function writeCatalog(array $run, VolumeBackupView $view): void
    {
        try {
            $counts = $this->snapshotCountsByVolume();
            $rows = $view->overviewWithCounts($view->targets(), $run, $counts ?? []);
            $this->backfillScheduled($rows);
            $this->catalog->write($rows, true);
            $this->syncRegistryCounts($counts);
            $this->backfillRegistry($rows);
        } catch (\Throwable $e) {
            // Cache bersifat best-effort.
        }
    }

    /**
     * Backfill flag `scheduled` untuk volume yang **sudah** punya snapshot
     * (default kini OFF/opt-in): volume yang pernah ter-backup otomatis tetap
     * ON tanpa intervensi UI. Dipanggil dari jalur cache (`refreshCatalog()`/
     * `writeCatalog()`), jadi kegagalannya tidak boleh menggagalkan run.
     *
     * @param array<int,array<string,mixed>> $rows baris hasil `overview()`
     */
    public function backfillScheduled(array $rows): void
    {
        $names = [];
        foreach ($rows as $row) {
            if (is_array($row) && (int) ($row['snapshots'] ?? 0) > 0) {
                $names[] = (string) ($row['name'] ?? '');
            }
        }
        $this->selection->backfill($names);
    }

    /**
     * Backfill riwayat (registry) untuk volume yang **sudah punya snapshot**
     * (`snapshots > 0`) tetapi belum tercatat — mis. snapshot lama yang dibuat
     * SEBELUM fitur registry ada (yang hanya diisi `recordRegistry()` saat run
     * sukses). Tanpa ini, volume yang app+volumenya dihapus sebelum run
     * berikutnya tidak akan bisa direstore dari tab Arsip.
     *
     * Hanya menyentuh kunci `registry` (lewat `BackupRegistry::backfill()`, yang
     * idempotent & tak menimpa entri eksisting). Dipanggil dari jalur cache
     * (`refreshCatalog()`/`writeCatalog()`) → **best-effort**, kegagalan tidak
     * boleh menggagalkan run/refresh.
     *
     * @param array<int,array<string,mixed>> $rows baris hasil `overviewWithCounts()`
     */
    public function backfillRegistry(array $rows): void
    {
        $entries = [];
        foreach ($rows as $row) {
            if (!is_array($row) || (int) ($row['snapshots'] ?? 0) <= 0) {
                continue;
            }
            $name = (string) ($row['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $entries[$name] = [
                'project' => (string) ($row['project'] ?? ''),
                'app_id' => $row['app_id'] ?? null,
                'app_name' => $row['app_name'] ?? null,
                'strategy' => (string) ($row['strategy'] ?? ''),
                'snapshots' => (int) $row['snapshots'],
                'at' => $row['last_run_at'] ?? null,
            ];
        }
        if ($entries === []) {
            return;
        }

        try {
            $this->registry->backfill($entries);
        } catch (\Throwable $e) {
            // Registry bersifat best-effort (jangan gagalkan run/refresh).
        }
    }

    /**
     * Jumlah snapshot live per volume.
     *
     * `null` = **tidak diketahui** (fitur mati / repo-image-passphrase belum
     * lengkap / Engine-restic tak terjangkau). `[]` = repo terjangkau tetapi
     * **tak ada snapshot ber-tag volume** (kosong / salah bucket) — tak dapat
     * dibedakan dari "seluruh snapshot habis", jadi diperlakukan sama seperti
     * "tidak diketahui". Keduanya **tidak** memicu prune riwayat (guard di
     * `BackupRegistry::syncCounts()`); prune hanya sah bila peta non-kosong.
     * Pemanggil tetap memakai `[]` untuk kolom `snapshots` (bernilai 0).
     *
     * @return array<string,int>|null
     */
    public function snapshotCountsByVolume(): ?array
    {
        if (!(bool) config('deploy.volume_backup_enabled', true)) {
            return null;
        }
        try {
            return $this->spec->withResticSpec([], function (array $spec): ?array {
                if ((string) $spec['repository'] === '' || (string) $spec['image'] === '' || !is_file((string) $spec['password_file'])) {
                    return null;
                }

                // Batasi panggilan hitung snapshot: ini bagian dari respons status
                // interaktif, bukan run backup — jangan pakai `volume_backup_timeout`
                // (3600 dtk). Timeout → RuntimeException → catch di bawah → `null`.
                $spec['timeout'] = self::SNAPSHOT_COUNT_TIMEOUT;

                $rows = $this->spec->createRunner($spec)->snapshots([]);

                $counts = [];
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    foreach ((array) ($row['tags'] ?? []) as $tag) {
                        $tag = (string) $tag;
                        if (str_starts_with($tag, 'volume:')) {
                            $name = substr($tag, strlen('volume:'));
                            if ($name !== '') {
                                $counts[$name] = ($counts[$name] ?? 0) + 1;
                            }
                        }
                    }
                }

                return $counts;
            });
        } catch (\Throwable $e) {
            // Repo/image tak terkonfigurasi / Engine tak terjangkau: jumlah
            // snapshot tidak diketahui (bagian lain status tetap tampil).
            return null;
        }
    }

    /**
     * Sinkronkan jumlah snapshot registry (update + prune). **Best-effort** —
     * `null` (tidak diketahui) dilewati. Peta kosong (`[]`) juga **tidak**
     * mem-prune (guard di `BackupRegistry::syncCounts()`): repo yang terjangkau
     * tetapi kosong / salah bucket tak boleh menghapus riwayat.
     *
     * @param array<string,int>|null $counts
     */
    public function syncRegistryCounts(?array $counts): void
    {
        if ($counts === null) {
            return;
        }
        try {
            $this->registry->syncCounts($counts);
        } catch (\Throwable $e) {
            // Registry bersifat best-effort (jangan gagalkan run/refresh).
        }
    }

    /**
     * Catat tiap volume yang **sukses** (`status === 'ok'`) ke registry. Satu
     * tulis untuk seluruh run; `first_backed_up_at` dipertahankan oleh registry.
     *
     * @param array<int,array<string,mixed>> $rows
     */
    public function recordRegistry(array $rows): void
    {
        $entries = [];
        foreach ($rows as $row) {
            if (!is_array($row) || (string) ($row['status'] ?? '') !== 'ok') {
                continue;
            }
            $name = (string) ($row['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $entries[$name] = [
                'project' => (string) ($row['project'] ?? ''),
                'app_id' => $row['app_id'] ?? null,
                'app_name' => $row['app_name'] ?? null,
                'strategy' => (string) ($row['strategy'] ?? ''),
                'last_snapshot' => $row['snapshot_id'] ?? null,
                'bytes' => (int) ($row['bytes'] ?? 0),
            ];
        }
        if ($entries === []) {
            return;
        }

        try {
            $this->registry->upsertMany($entries);
        } catch (\Throwable $e) {
            // Registry bersifat best-effort (jangan gagalkan run).
        }
    }
}
