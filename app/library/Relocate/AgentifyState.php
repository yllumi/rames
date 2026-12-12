<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Backup\BackupRegistry;
use app\library\Backup\BackupSelection;

/**
 * Remap **metadata backup** app dari scope `local` ke scope server agent
 * (`{volume}` → `{serverId}::{volume}`): seleksi backup + riwayat registry.
 *
 * Kegagalan metadata hanya menjadi warning — data app sudah aman di tujuan.
 * Tanpa state lintas-pemakaian; seleksi/registry (seam uji) lewat konstruktor.
 */
final class AgentifyState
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
     * Remap seleksi + riwayat backup dari scope local ke scope server agent.
     * Kegagalan metadata menjadi warning — data app sudah aman.
     *
     * @param array<int,string> $volumes
     * @return array<int,string>
     */
    public function remapBackups(string $serverId, string $appId, string $appName, array $volumes): array
    {
        if ($volumes === []) {
            return [];
        }

        $warnings = [];
        try {
            $selection = $this->selection ?? new BackupSelection();
            $result = $selection->remapToServer($serverId, $volumes);
            foreach ((array) ($result['skipped'] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $warnings[] = 'Seleksi backup volume "' . (string) ($row['volume'] ?? '') . '" tidak dipindahkan ('
                    . (string) ($row['reason'] ?? 'tidak diketahui') . ').';
            }
        } catch (\Throwable $e) {
            $warnings[] = 'Seleksi backup tidak bisa diremap ke scope server agent: ' . RelocationSupport::errorText($e);
        }

        try {
            $registry = $this->registry ?? new BackupRegistry();
            $result = $registry->remapToServer($serverId, $volumes, $appId, $appName);
            foreach ((array) ($result['skipped'] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $warnings[] = 'Riwayat backup volume "' . (string) ($row['volume'] ?? '') . '" tidak dipindahkan ('
                    . (string) ($row['reason'] ?? 'tidak diketahui') . ').';
            }
        } catch (\Throwable $e) {
            $warnings[] = 'Registry backup tidak bisa diremap ke scope server agent: ' . RelocationSupport::errorText($e);
        }

        return $warnings;
    }
}
