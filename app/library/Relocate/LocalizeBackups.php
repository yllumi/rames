<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Backup\BackupRegistry;
use app\library\Backup\BackupSelection;

/**
 * Remap entri backup `{serverId}::{volume}` → `{volume}` saat app dilokalkan.
 *
 * Hanya volume app ini yang disentuh; kunci tujuan yang sudah ada **tidak**
 * ditimpa. Kegagalan (store/API) menjadi warning, bukan rollback — data app
 * sudah aman, jangan batalkan localize hanya karena metadata jadwal.
 *
 * Tidak ada state lintas-pemakaian: seleksi/registry backup disuntik lewat
 * konstruktor (seam uji). Hasil ekstraksi dari {@see LocalizeService}
 * (deprecated) tanpa perubahan perilaku maupun pesan.
 *
 * @internal
 */
final class LocalizeBackups
{
    private readonly ?BackupSelection $selection;

    private readonly ?BackupRegistry $registry;

    /**
     * @param BackupSelection|null $selection seleksi backup (seam uji)
     * @param BackupRegistry|null  $registry  registry backup (seam uji)
     */
    public function __construct(?BackupSelection $selection = null, ?BackupRegistry $registry = null)
    {
        $this->selection = $selection;
        $this->registry = $registry;
    }

    /**
     * Remap entri backup app ini dari scope agent ke scope local.
     *
     * @param array<int,string> $volumes
     * @return array<int,string> warning non-fatal
     */
    public function remap(string $serverId, string $appId, string $appName, array $volumes): array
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
            $warnings[] = 'Seleksi backup tidak bisa diremap ke scope local: ' . RelocationSupport::errorText($e);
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
            $warnings[] = 'Registry backup tidak bisa diremap ke scope local: ' . RelocationSupport::errorText($e);
        }

        return $warnings;
    }
}
