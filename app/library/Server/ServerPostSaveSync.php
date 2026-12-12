<?php
declare(strict_types=1);

namespace app\library\Server;

use app\library\Storage\ServerStore;

/**
 * Dorong konfigurasi agent/restic yang baru disimpan ke agent — dipindahkan apa
 * adanya dari `ServerController::update()`.
 *
 * Urutan efek samping dipertahankan: agent settings dulu (baris server dibaca
 * ulang **sebelum** panggilan), dicatat, lalu restic (baris dibaca ulang lagi
 * supaya memuat hasil pencatatan settings), dicatat. Kegagalan sinkronisasi
 * **tidak** menggagalkan simpan — hanya menjadi kalimat peringatan yang
 * ditempel ke flash sukses.
 *
 * Fungsi sinkronisasi datang lewat callable dari controller supaya seam uji
 * `agentSettingsSync()`/`resticSync()` tetap dipakai (dan dapat di-override),
 * tanpa kelas ini memegang state lintas-request.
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
     * @param array<string,mixed>|null $restic       konfigurasi restic yang disubmit
     * @param callable(array<string,mixed>,bool):array{ok:bool,error:string}                     $settingsSync seam controller
     * @param callable(array<string,mixed>,array<string,mixed>,string):array{ok:bool,error:string} $resticSync   seam controller
     */
    public function apply(
        string $id,
        array $server,
        ?array $settings,
        ?array $restic,
        callable $settingsSync,
        callable $resticSync,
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

        if ($restic !== null) {
            // Terapkan langsung ke agent supaya nilai yang disimpan == nilai yang
            // dipakai restic. Kegagalan tidak menggagalkan simpan.
            $sync = $resticSync($this->servers->find($id) ?? $server, $restic, 'status');
            $this->recorder->recordResticSync($id, $sync);
            if (!$sync['ok']) {
                $warning = ' Konfigurasi restic tersimpan tetapi belum diterapkan ke agent: ' . $sync['error'];
            }
        }

        return $warning;
    }
}
