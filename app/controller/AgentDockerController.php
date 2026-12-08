<?php
declare(strict_types=1);

namespace app\controller;

use app\library\Agent\AgentAppProjection;
use app\library\Backup\VolumeTargetMap;
use app\library\Docker\DockerClient;
use app\library\Docker\DockerHostRunner;
use app\library\Docker\VolumeUsage;
use app\library\Monitor\AppStorage;
use app\library\Monitor\ResourceCollector;
use app\library\Storage\AppStore;
use support\Request;
use Webman\Http\Response;

/**
 * Monitoring **sisi agent** (F3c multi-server, plan §4.1/§5):
 *
 * ```
 * GET /system/host-usage   → {code:0,data:{host,at}}          (/proc SERVER INI)
 * GET /monitor/containers  → {code:0,data:{containers,totals,error,at}}
 * GET /system/disk-usage   → {code:0,data:{available,…,at}}   (/system/df SERVER INI)
 * ```
 *
 * Dipanggil control plane (`MonitorController` ⇒ `AgentDeployer`), bukan UI:
 * route ini hanya terdaftar di mode `agent` dan otomatis tertutup
 * `AgentAuthMiddleware` (token + timestamp + nonce + signature).
 *
 * Aturan yang dijaga kelas ini: **metrik yang keluar selalu milik server ini**.
 * Pemakaian host dibaca `ResourceCollector::hostSnapshot()` (⇒ `System\HostUsage`
 * atas `/proc` server agent) dan statistik container dirakit
 * `ResourceCollector::collect()` dengan `DockerClient` **server ini** — tidak ada
 * jalur di mana `/proc` atau Engine host control plane terbaca untuk app remote
 * (plan §3 butir 4; kebalikannya juga berlaku: control plane tidak boleh
 * membaca Engine-nya sendiri untuk server agent).
 *
 * Otorisasi **tidak** dilakukan di sini: agent tidak memiliki identitas user
 * dashboard, dan penyaringan (`AppAccess::visible()`) adalah tanggung jawab
 * control plane (`MonitorController`) — satu tempat, sisi server.
 *
 * Controller hanya mediator: seluruh penafsiran `/proc` dan perakitan baris ada
 * di `Monitor\ResourceCollector`/`System\HostUsage`/`Docker\ContainerStats`.
 * Stateless: properti hanya seam uji (nullable).
 */
class AgentDockerController
{
    private ?AppStore $apps;

    private ?DockerClient $docker;

    /**
     * Bentuk nama compose project yang boleh masuk query Engine (huruf kecil,
     * angka, `-`; ≤63 karakter = batas label Docker). Nilai tidak sah ditolak
     * **tanpa** menggemakan kembali ke respons.
     */
    private const PROJECT_PATTERN = '/^[a-z0-9][a-z0-9-]*$/';

    private const PROJECT_MAX_LENGTH = 63;

    /**
     * Bentuk nama network Docker yang boleh diminta untuk dihapus. Nilai tidak
     * sah ditolak tanpa digemakan ke respons.
     */
    private const NETWORK_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/';

    /** Batas jumlah nama network per permintaan prune. */
    private const MAX_PRUNE_NAMES = 200;

    /**
     * @param AppStore|null     $apps   proyeksi app agent (seam uji; null ⇒ bawaan)
     * @param DockerClient|null $docker Engine API server ini (seam uji; null ⇒ bawaan)
     */
    public function __construct(?AppStore $apps = null, ?DockerClient $docker = null)
    {
        $this->apps = $apps;
        $this->docker = $docker;
    }

    /**
     * `GET /system/host-usage` — CPU/memori/load/uptime host + storage server
     * (filesystem `DISK_PATH`) **server agent**.
     *
     * Field yang tidak terbaca bernilai `null` (bukan galat): halaman monitor
     * control plane tetap tampil walau satu server melaporkan sebagian metrik.
     */
    public function hostUsage(Request $request): Response
    {
        try {
            $host = ResourceCollector::hostSnapshot($this->hostProcPath(), $this->diskPath());
        } catch (\Throwable $e) {
            return $this->error('Gagal membaca metrik host di server agent: ' . $e->getMessage(), 'host_failed', 502);
        }

        return json(['code' => 0, 'data' => ['host' => $host, 'at' => date('H:i:s')]]);
    }

    /**
     * `GET /monitor/containers` — baris monitoring seluruh container di server
     * ini (termasuk container di luar app dashboard; penyaringan hak akses
     * dilakukan control plane).
     *
     * `apps` = proyeksi app agent supaya `managed`/`app_id`/`app_name` baris
     * benar (dipakai control plane untuk menyaring per app yang boleh dilihat
     * user). Kegagalan Engine **tidak** menggagalkan respons: `error` ikut
     * terisi (halaman monitor satu server rusak tidak boleh mematikan halaman
     * agregat).
     */
    public function containers(Request $request): Response
    {
        try {
            $apps = $this->appStore()->all();
        } catch (\Throwable) {
            // Basis data agent tidak terbaca: API mesin tetap menjawab JSON.
            return $this->error('Gagal membaca proyeksi app di server agent.', 'store_failed', 500);
        }

        $data = ResourceCollector::collect($apps, true, $this->docker());

        return json(['code' => 0, 'data' => [
            'containers' => $data['containers'],
            'totals' => $data['totals'],
            'error' => $data['error'],
            'at' => date('H:i:s'),
        ]]);
    }

    /**
     * `GET /system/disk-usage?project=<app-name>` — ukuran storage **server
     * ini** untuk satu compose project: volume project + writable layer
     * container (image bersama tidak dihitung).
     *
     * Dipanggil control plane (`AgentDeployer::diskUsage()`) untuk tab Info
     * app yang berjalan di server agent. Parameter `project` wajib berbentuk
     * nama project compose; nilai tidak sah ditolak 400 tanpa menggemukannya.
     * Kegagalan Engine ⇒ 502 (pola `hostUsage()`), bukan respons setengah jadi.
     */
    public function diskUsage(Request $request): Response
    {
        $rawProject = $request->get('project', '');
        if ($rawProject !== null && !is_scalar($rawProject)) {
            // `?project[]=x` dsb. — tolak bentuknya tanpa menggemakan nilai.
            return json(['code' => 1, 'error' => 'Parameter tidak valid.'])->withStatus(400);
        }
        $project = trim((string) ($rawProject ?? ''));
        if (
            $project === ''
            || strlen($project) > self::PROJECT_MAX_LENGTH
            || preg_match(self::PROJECT_PATTERN, $project) !== 1
        ) {
            return json(['code' => 1, 'error' => 'Parameter project tidak sah.'])->withStatus(400);
        }

        try {
            $df = $this->docker()->getDiskUsage(['volume', 'container']);
        } catch (\Throwable $e) {
            return $this->error(
                'Gagal menghitung ukuran storage di server agent: ' . $e->getMessage(),
                'disk_failed',
                502
            );
        }

        return json(['code' => 0, 'data' => AppStorage::summarize(is_array($df) ? $df : [], $project) + [
            'at' => date('H:i:s'),
        ]]);
    }

    /**
     * `GET /system/volume-usage` — ukuran terpakai **setiap volume ber-label
     * compose** di server ini (`GET /system/df` Engine server ini).
     *
     * Dipakai control plane untuk mengisi kolom Ukuran baris volume server agent
     * di halaman `/volumes`; bentuk baris memuat `project` supaya control plane
     * dapat menyaringnya dengan aturan hak akses yang sama seperti daftar
     * volume. Sama seperti `diskUsage()`: tidak menyentuh Engine host control
     * plane, dan kegagalan Engine ⇒ 502 (bukan respons setengah jadi).
     */
    public function volumeUsage(Request $request): Response
    {
        try {
            $df = $this->docker()->getDiskUsage(['volume']);
        } catch (\Throwable $e) {
            return $this->error(
                'Gagal menghitung ukuran volume di server agent: ' . $e->getMessage(),
                'volume_usage_failed',
                502
            );
        }

        $volumes = [];
        foreach (is_array($df['Volumes'] ?? null) ? $df['Volumes'] : [] as $volume) {
            // Volume DB dashboard/agent (label `rames.role`) bukan volume app —
            // sama dengan pengecualian daftar/target backup.
            if (is_array($volume) && !VolumeTargetMap::isDashboardVolume($volume)) {
                $volumes[] = $volume;
            }
        }

        return json(['code' => 0, 'data' => [
            'volumes' => VolumeUsage::composeRows($volumes),
            'at' => date('H:i:s'),
        ]]);
    }

    /**
     * `GET /system/docker-host` — laporan pemeliharaan host Docker **server
     * ini** (network prunable, kapasitas pool alamat, status `daemon.json`)
     * plus status operasi terakhir.
     *
     * Semua pembacaan (Engine API, `daemon.json` host lewat helper read-only)
     * ada di {@see DockerHostRunner}; controller hanya mediator.
     */
    public function dockerHost(Request $request): Response
    {
        try {
            $runner = $this->hostRunner();
            return json(['code' => 0, 'data' => [
                'report' => $runner->report(),
                'status' => $runner->status(),
            ]]);
        } catch (\Throwable) {
            return $this->error(
                'Gagal memeriksa pemeliharaan host Docker di server agent.',
                'host_failed',
                502
            );
        }
    }

    /**
     * `GET /system/docker-host/status` — status operasi pool terakhir
     * (`idle|running|ok|failed`, `stale`, `docker_reachable`).
     */
    public function dockerHostStatus(Request $request): Response
    {
        try {
            return json(['code' => 0, 'data' => $this->hostRunner()->status()]);
        } catch (\Throwable) {
            return $this->error(
                'Gagal membaca status pemeliharaan host Docker di server agent.',
                'host_failed',
                502
            );
        }
    }

    /**
     * `POST /system/docker-host/prune` — hapus network compose yatim.
     *
     * Body `{names: string[]}` (maks 200, pola nama network Docker). Nama yang
     * tidak termasuk `prunable` laporan server ini **tidak** dihapus; runner
     * mengembalikan `removed`/`skipped`/`error`.
     */
    public function dockerHostPrune(Request $request): Response
    {
        $payload = json_decode((string) $request->rawBody(), true);
        if (!is_array($payload)) {
            return $this->invalidRequest('Body request harus JSON objek yang valid.');
        }

        $names = $payload['names'] ?? null;
        if (!is_array($names) || $names === [] || count($names) > self::MAX_PRUNE_NAMES) {
            return $this->invalidRequest('`names` wajib berupa daftar 1..200 nama network.');
        }

        $clean = [];
        foreach ($names as $name) {
            if (!is_string($name) || preg_match(self::NETWORK_NAME_PATTERN, $name) !== 1) {
                // Pesan sengaja tidak menggemakan nilai yang dikirim klien.
                return $this->invalidRequest('`names` memuat nama network yang tidak sah.');
            }
            $clean[$name] = true;
        }

        try {
            $result = $this->hostRunner()->prune(array_keys($clean));
        } catch (\Throwable) {
            return $this->error(
                'Gagal menghapus network Docker di server agent.',
                'prune_failed',
                502
            );
        }

        return json(['code' => 0, 'data' => $result]);
    }

    /**
     * `POST /system/docker-host/pool` — perbesar pool alamat Docker **server
     * ini** memakai nilai config server (`docker_pool_base`/`docker_pool_size`).
     *
     * Klien hanya mengirim konfirmasi eksplisit `{"confirm":"RESTART"}` (restart
     * Docker memutus sesi sebentar); nilai base/size **tidak** diterima dari
     * body. Hasil runner: `{ok, queued, operation_id, message, error}`.
     */
    public function dockerHostPool(Request $request): Response
    {
        $payload = json_decode((string) $request->rawBody(), true);
        $confirm = is_array($payload) && is_string($payload['confirm'] ?? null)
            ? $payload['confirm']
            : '';
        if ($confirm !== 'RESTART') {
            return $this->invalidRequest('Konfirmasi wajib bernilai "RESTART".');
        }

        try {
            $result = $this->hostRunner()->expand();
        } catch (\Throwable) {
            return $this->error(
                'Gagal memperbesar pool alamat Docker di server agent.',
                'pool_failed',
                502
            );
        }

        return json(['code' => 0, 'data' => $result]);
    }

    /**
     * Direktori `/proc` yang dibaca — **selalu milik server ini**
     * (`deploy.host_proc_path` server agent). Seam uji supaya metrik host dapat
     * diuji tanpa `/proc` nyata.
     */
    protected function hostProcPath(): string
    {
        return (string) config('deploy.host_proc_path', '/proc');
    }

    /**
     * Path yang filesystem-nya dilaporkan sebagai storage server (seam uji).
     * Default `deploy.disk_path` (= direktori repo yang di-mount dari host).
     */
    protected function diskPath(): ?string
    {
        $path = (string) config('deploy.disk_path', '');

        return $path === '' ? null : $path;
    }

    /**
     * Respons galat seragam (`code:1`, sama pola `AgentLogController::error()`).
     */
    private function error(string $message, string $reason, int $status): Response
    {
        return json(['code' => 1, 'error' => $message, 'reason' => $reason])->withStatus($status);
    }

    /**
     * Permintaan klien tidak sah untuk endpoint pemeliharaan host Docker.
     * Bentuk `{code:400,msg}` (kontrak endpoint `docker-host/*`).
     */
    private function invalidRequest(string $message): Response
    {
        return json(['code' => 400, 'msg' => $message])->withStatus(400);
    }

    /**
     * Runner pemeliharaan host Docker server ini (seam uji).
     *
     * `DockerClient` yang disuntikkan ke controller dipakai ulang supaya
     * laporan/prune/pool membaca Engine server ini (bukan Engine baru).
     */
    protected function hostRunner(): DockerHostRunner
    {
        return new DockerHostRunner(null, $this->docker);
    }

    /** Proyeksi app agent (path mengikuti seam yang disuntikkan). */
    private function appStore(): AppStore
    {
        return $this->apps ?? new AppStore((new AgentAppProjection())->path());
    }

    /** Engine API server ini (bukan host control plane) — seam uji. */
    protected function docker(): DockerClient
    {
        return $this->docker ?? new DockerClient(
            (string) config('deploy.docker_socket', '/var/run/docker.sock'),
            (int) config('deploy.monitor_stats_timeout', 20)
        );
    }
}
