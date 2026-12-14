<?php
declare(strict_types=1);

namespace app\library\Server;

use app\library\Storage\ServerStore;

/**
 * Dorong pengaturan agent yang baru disimpan ke agent — dipindahkan apa adanya
 * dari `ServerController::update()`. Konfigurasi repo restic migrasi kini
 * global (bukan per server) sehingga tidak disinkronkan di sini; backup restic
 * per server bersifat fail-fast dan ditangani sebelum tulis.
 *
 * Baris server dibaca ulang **sebelum** panggilan supaya memuat nilai
 * tersimpan terbaru, lalu hasil sinkronisasi dicatat. Kegagalan sinkronisasi
 * **tidak** menggagalkan simpan — hanya menjadi kalimat peringatan yang
 * ditempel ke flash sukses.
 *
 * Fungsi sinkronisasi datang lewat callable dari controller supaya seam uji
 * `agentSettingsSync()` tetap dipakai (dan dapat di-override), tanpa kelas ini
 * memegang state lintas-request.
 */
final class ServerPostSaveSync
{
    public function __construct(
        private readonly ServerStore $servers,
        private readonly ServerSyncRecorder $recorder,
    ) {
    }

    /**
     * `''` bila semua sinkronisasi berhasil/dilewati; selain itu kalimat
     * peringatan berawalan spasi (siap ditempel setelah pesan sukses).
     *
     * @param array<string,mixed>      $server       dokumen tersimpan sebelum update (fallback)
     * @param array<string,mixed>|null $settings     subdokumen agent_settings yang disubmit
     * @param callable(array<string,mixed>,bool):array{ok:bool,error:string} $settingsSync seam controller
     */
    public function apply(
        string $id,
        array $server,
        ?array $settings,
        callable $settingsSync,
    ): string {
        $warning = '';

        if ($settings !== null) {
            $sync = $settingsSync(
                $this->servers->find($id) ?? $server,
                (bool) ($settings['update_allow_root'] ?? false)
            );
            $this->recorder->recordAgentSettingsSync($id, $sync);
            if (!$sync['ok']) {
                $warning .= ' Pengaturan update agen tersimpan tetapi belum diterapkan: ' . $sync['error'];
            }
        }

        return $warning;
    }
}
