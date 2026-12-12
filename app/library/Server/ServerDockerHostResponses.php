<?php
declare(strict_types=1);

namespace app\library\Server;

use app\library\Docker\DockerHostMaintenance;
use app\library\Docker\DockerHostService;

/**
 * Bentuk respons JSON aksi pemeliharaan host Docker — dipindahkan apa adanya
 * dari `ServerController` (controller tetap hanya memanggil service seam lalu
 * mengirim body yang dirakit di sini).
 *
 * Kontrak yang dipertahankan:
 *  - `GET  …/docker-host` ⇒ `{code:0,data:{server_id,is_agent,report,status,pool_default}}`;
 *  - `GET  …/docker-host/status` ⇒ **200** `state=unreachable` bila agent tidak
 *    terjangkau (restart Docker memutus transport sesaat — UI harus polling);
 *  - `POST …/docker-host/prune` ⇒ **200** `{code:0,data:{ok,removed,skipped,error}}`
 *    atau **400** `{code:400,msg,data}` (data parsial tetap disertakan);
 *  - `POST …/docker-host/pool` ⇒ **200** `{code:0,data:{queued,operation_id},msg}`
 *    atau **400** `{code:400,msg}`.
 */
final class ServerDockerHostResponses
{
    /**
     * Laporan pemeliharaan host Docker satu server.
     *
     * `pool_default` = target pool dari config **control plane** (server agent
     * memakai config miliknya sendiri saat menjalankan helper). Untuk agent, satu
     * panggilan `GET /system/docker-host` sudah membawa `{report,status}` — tidak
     * ada panggilan status kedua.
     *
     * @return array<string,mixed>
     */
    public function report(DockerHostService $service, string $id): array
    {
        $report = $service->report();
        $status = [];

        if ($service->isAgent()) {
            // Endpoint agent mengembalikan `{report,status}` dalam satu `data`.
            if (is_array($report['report'] ?? null)) {
                $status = is_array($report['status'] ?? null) ? $report['status'] : [];
                $report = $report['report'];
            }
        } else {
            $status = $service->status();
        }

        return [
            'code' => 0,
            'data' => [
                'server_id' => $id,
                'is_agent' => $service->isAgent(),
                'report' => $report,
                'status' => $status,
                'pool_default' => [
                    'base' => (string) config('deploy.docker_pool_base', DockerHostMaintenance::DEFAULT_POOL_BASE),
                    'size' => (int) config('deploy.docker_pool_size', DockerHostMaintenance::DEFAULT_POOL_SIZE),
                ],
            ],
        ];
    }

    /**
     * Status operasi pool terakhir.
     *
     * `unreachable` **hanya** untuk galat transport/konfigurasi agent (tidak ada
     * penanda `state` sama sekali). Status sah yang berakhir `failed` juga
     * membawa `error` (mis. keluaran `systemctl` + info rollback) dan wajib
     * diteruskan apa adanya supaya kegagalan asli tidak tersamarkan.
     *
     * @return array<string,mixed>
     */
    public function status(DockerHostService $service): array
    {
        $status = $service->status();

        if ($service->isAgent() && !isset($status['state'])) {
            return [
                'code' => 0,
                'data' => [
                    'state' => 'unreachable',
                    'docker_reachable' => false,
                    'message' => 'Server tidak terjangkau — kemungkinan sedang restart.',
                ],
            ];
        }

        return ['code' => 0, 'data' => $status];
    }

    /**
     * Hasil penghapusan network yatim: `[status HTTP, body]`.
     *
     * @param array{ok:bool,removed:array<int,string>,skipped:array<int,string>,error:?string} $result
     * @return array{0:int,1:array<string,mixed>}
     */
    public function prune(array $result): array
    {
        $data = [
            'ok' => $result['ok'],
            'removed' => $result['removed'],
            'skipped' => $result['skipped'],
            'error' => $result['error'],
        ];

        if (!$result['ok']) {
            return [400, [
                'code' => 400,
                'msg' => $result['error'] ?? 'Penghapusan network Docker gagal.',
                'data' => $data,
            ]];
        }

        return [200, ['code' => 0, 'data' => $data]];
    }

    /**
     * Hasil penjadwalan perbesar pool alamat: `[status HTTP, body]`.
     *
     * Restart Docker memutus semua container (termasuk dashboard/agent) sesaat,
     * jadi pesan sukses menjelaskannya.
     *
     * @param array{ok:bool,queued:bool,error:?string,message:string,operation_id:?string} $result
     * @return array{0:int,1:array<string,mixed>}
     */
    public function pool(array $result, string $serverName): array
    {
        if (!$result['ok'] || !$result['queued']) {
            return [400, [
                'code' => 400,
                'msg' => $result['error'] ?? ($result['message'] !== ''
                    ? $result['message']
                    : 'Perbesar pool alamat Docker gagal dijadwalkan.'),
            ]];
        }

        return [200, [
            'code' => 0,
            'data' => [
                'queued' => true,
                'operation_id' => $result['operation_id'],
            ],
            'msg' => 'Docker di server "' . $serverName . '" akan restart segera. '
                . 'Semua container di server itu — termasuk dashboard/agent — ikut restart sehingga '
                . 'koneksi ke server dapat terputus sementara. Pantau status pemeliharaan sampai '
                . 'operasi selesai.',
        ]];
    }
}
