<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Backup\BackupRegistry;
use app\library\Backup\BackupSelection;
use app\library\Storage\ServerStore;

/**
 * Remap riwayat/seleksi backup volume ke scope server tujuan setelah migrasi
 * **sukses**, sehingga tab Backup app menunjuk server baru.
 *
 * Kegagalan remap **tidak** menggagalkan migrasi (data sudah berpindah);
 * dilaporkan sebagai warning supaya operator bisa memperbaiki store/scope
 * secara manual. `include_data=false` tidak memindahkan data, jadi riwayat
 * backup sengaja dibiarkan di server sumber. Tanpa state lintas pemakaian.
 */
final class MigrationBackupRemap
{
    private readonly MigrationProgress $progress;

    private readonly ?BackupSelection $selection;

    private readonly ?BackupRegistry $registry;

    /**
     * @param MigrationProgress      $progress  rekaman/progres (langkah + pesan galat)
     * @param BackupSelection|null   $selection seleksi backup (seam uji path temp)
     * @param BackupRegistry|null    $registry  registry riwayat backup (seam uji path temp)
     */
    public function __construct(
        MigrationProgress $progress,
        ?BackupSelection $selection = null,
        ?BackupRegistry $registry = null,
    ) {
        $this->progress = $progress;
        $this->selection = $selection;
        $this->registry = $registry;
    }

    /**
     * @param array<int,string>   $volumes nama volume yang benar-benar dipindahkan (push sumber)
     * @param array<string,mixed> $summary ringkasan dimutasi (warnings)
     */
    public function remapBackupsAfterMigration(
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

        $this->progress->step($migrationId, 'backup', 'Memindahkan riwayat backup volume ke server tujuan ...');

        try {
            $selection = $this->selection ?? new BackupSelection();
            if ($from === ServerStore::LOCAL_ID) {
                $selection->remapToServer($to, $volumes);
            } else {
                $selection->remapBetweenServers($from, $to, $volumes);
            }
        } catch (\Throwable $e) {
            $summary['warnings'][] = 'Seleksi backup tidak bisa diremap ke server tujuan: ' . $this->progress->errorText($e);
        }

        try {
            $registry = $this->registry ?? new BackupRegistry();
            if ($from === ServerStore::LOCAL_ID) {
                $registry->remapToServer($to, $volumes, $appId, $appName);
            } else {
                $registry->remapBetweenServers($from, $to, $volumes, $appId, $appName);
            }
        } catch (\Throwable $e) {
            $summary['warnings'][] = 'Registry backup tidak bisa diremap ke server tujuan: ' . $this->progress->errorText($e);
        }
    }
}
