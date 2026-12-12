<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Agent\AgentError;
use app\library\Docker\VolumeUsage;

/**
 * Metrik server agent, ukuran storage, container DB, dan jalur proxy Adminer
 * (`GET /system/*`, `GET /monitor/containers`, `GET /database/containers`).
 *
 * Hasil pemecahan `AgentDeployer` (facade `app\library\Deploy\AgentDeployer`):
 * seluruh I/O ke agent lewat `AgentClient`, tanpa state lintas-pemakaian.
 */
final class AgentUsageOps extends AgentService
{
    /**
     * Metrik host **server agent** (`GET /system/host-usage`) — `/proc` milik
     * server itu, bukan `/proc` host control plane.
     *
     * @return array<string,mixed> hasil `HostUsage::snapshot()` server agent
     * @throws AgentError
     */
    public function hostUsage(): array
    {
        $data = $this->short('membaca pemakaian host', fn (): array => $this->ctx->client->get('/system/host-usage'));
        $data = $this->ok($data, 'membaca pemakaian host');

        $host = $data['data']['host'] ?? null;
        if (!is_array($host)) {
            throw AgentError::badResponse($this->label() . ': agent tidak mengembalikan metrik host (kontrak: `{code:0,data:{host}}`).');
        }

        return $host;
    }

    /**
     * Statistik container **server agent** (`GET /monitor/containers`) — baris
     * sudah dirakit `ResourceCollector` di sana (Engine server itu).
     *
     * Penyaringan hak akses **tidak** dilakukan di sini: itu milik control plane
     * (`MonitorController`, satu tempat dengan `AppAccess::visible()`), karena
     * agent tidak mengetahui identitas user dashboard.
     *
     * @return array{containers:array<int,array>,totals:array<string,mixed>,error:?string}
     * @throws AgentError
     */
    public function containerStats(): array
    {
        $data = $this->short('membaca statistik container', fn (): array => $this->ctx->client->get('/monitor/containers'));
        $data = $this->ok($data, 'membaca statistik container');

        $payload = $data['data'] ?? [];
        if (!is_array($payload)) {
            throw AgentError::badResponse($this->label() . ': agent tidak mengembalikan statistik container (kontrak: `{code:0,data:{containers,totals}}`).');
        }
        $containers = $payload['containers'] ?? [];
        $error = $payload['error'] ?? null;

        return [
            'containers' => is_array($containers) ? array_values(array_filter($containers, 'is_array')) : [],
            'totals' => is_array($payload['totals'] ?? null) ? $payload['totals'] : [],
            'error' => is_string($error) && trim($error) !== '' ? $error : null,
        ];
    }

    /**
     * Ukuran storage satu app **di server agent** (`GET /system/disk-usage`):
     * volume project + writable layer container (image bersama tidak dihitung).
     *
     * Nama project = `apps.name` (label `com.docker.compose.project` di sana),
     * sama dengan jalur lokal. Bentuk nama dibatasi **sebelum** HTTP apa pun
     * supaya tidak bisa dipakai menyusun query aneh.
     *
     * Agent lama yang belum punya endpoint ini menjawab 404 ⇒
     * `AgentError::NOT_FOUND` (diteruskan, **tidak** ditelan) supaya pemanggil
     * bisa membedakan "belum didukung" dari kegagalan Engine.
     *
     * @return array{
     *   available:bool, volumes_bytes:int, containers_bytes:int, total_bytes:int,
     *   total_human:string,
     *   volumes:array<int,array{name:string,size:int,size_human:string}>,
     *   containers:array<int,array{name:string,size:int,size_human:string}>,
     *   error:?string
     * }
     * @throws AgentError
     */
    public function diskUsage(string $project): array
    {
        $project = trim($project);
        if ($project === '' || strlen($project) > 63 || preg_match('/^[a-z0-9][a-z0-9-]*$/', $project) !== 1) {
            throw AgentError::invalidConfig(
                $this->label() . ': nama project app tidak sah untuk permintaan ukuran storage.'
            );
        }

        $data = $this->short(
            'membaca ukuran storage',
            fn (): array => $this->ctx->client->getWithQuery('/system/disk-usage', ['project' => $project])
        );
        $data = $this->ok($data, 'membaca ukuran storage');

        $payload = $data['data'] ?? null;
        if (!is_array($payload) || !array_key_exists('available', $payload)) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan ukuran storage (kontrak: `{code:0,data:{available,…}}`).'
            );
        }

        $error = $payload['error'] ?? null;

        return [
            'available' => (bool) $payload['available'],
            'volumes_bytes' => (int) ($payload['volumes_bytes'] ?? 0),
            'containers_bytes' => (int) ($payload['containers_bytes'] ?? 0),
            'total_bytes' => (int) ($payload['total_bytes'] ?? 0),
            'total_human' => is_string($payload['total_human'] ?? null) && $payload['total_human'] !== ''
                ? $payload['total_human']
                : VolumeUsage::human((int) ($payload['total_bytes'] ?? 0)),
            'volumes' => self::sizeRows($payload['volumes'] ?? null),
            'containers' => self::sizeRows($payload['containers'] ?? null),
            'error' => is_string($error) && trim($error) !== '' ? $error : null,
        ];
    }

    /**
     * Ukuran terpakai tiap volume ber-label compose **di server agent**
     * (`GET /system/volume-usage`) — dipakai kolom Ukuran halaman `/volumes`.
     *
     * Baris memuat `project` supaya control plane menyaringnya dengan aturan
     * hak akses yang sama seperti daftar volume (nama volume app lain tidak
     * boleh tampil). Agent lama tanpa endpoint ini menjawab 404 ⇒
     * `AgentError::NOT_FOUND` diteruskan (pemanggil menampilkan "—" sekaligus
     * melaporkan bahwa versi agent belum mendukung ukuran). Bentuk baris
     * dinormalisasi; kunci asing dari Engine tidak diteruskan.
     *
     * @return array<int,array{name:string,project:string,size:int,ref_count:int,size_human:string}>
     * @throws AgentError
     */
    public function volumeUsage(): array
    {
        $data = $this->short(
            'membaca ukuran volume',
            fn (): array => $this->ctx->client->get('/system/volume-usage')
        );
        $data = $this->ok($data, 'membaca ukuran volume');

        $rows = $data['data']['volumes'] ?? null;
        if (!is_array($rows)) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan ukuran volume (kontrak: `{code:0,data:{volumes}}`).'
            );
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = is_scalar($row['name'] ?? null) ? trim((string) $row['name']) : '';
            $project = is_scalar($row['project'] ?? null) ? trim((string) $row['project']) : '';
            if ($name === '' || $project === '') {
                continue;
            }
            // Size absen = agent tidak melaporkan ukuran (bukan 0 byte) → -1
            // ("N/A"), agar control plane/UI tidak menjumlahkannya sebagai nol.
            $size = is_numeric($row['size'] ?? null) ? (int) $row['size'] : -1;
            $human = $row['size_human'] ?? null;
            $out[] = [
                'name' => $name,
                'project' => $project,
                'size' => $size,
                'ref_count' => is_numeric($row['ref_count'] ?? null) ? (int) $row['ref_count'] : 0,
                'size_human' => is_string($human) && $human !== '' ? $human : VolumeUsage::human($size),
            ];
        }

        return $out;
    }

    /**
     * Normalisasi daftar `{name,size,size_human}` dari agent (bentuk tak sah
     * dibuang; `size_human` hilang dihitung ulang dengan rumus yang sama).
     *
     * @return array<int,array{name:string,size:int,size_human:string}>
     */
    private static function sizeRows(mixed $rows): array
    {
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = is_scalar($row['name'] ?? null) ? trim((string) $row['name']) : '';
            if ($name === '') {
                continue;
            }
            $size = is_numeric($row['size'] ?? null) ? (int) $row['size'] : 0;
            $human = $row['size_human'] ?? null;
            $out[] = [
                'name' => $name,
                'size' => $size,
                'size_human' => is_string($human) && $human !== '' ? $human : VolumeUsage::human($size),
            ];
        }

        return $out;
    }

    /**
     * Daftar container MySQL/MariaDB **server agent** (`GET /database/containers`)
     * — dipakai halaman `/database` control plane supaya container DB app remote
     * tampil (dan bisa dibuka Adminer-nya) walau daemon host control plane tidak
     * pernah menyentuhnya.
     *
     * Kepemilikan (`owned`/`app_id`/`app_name`) **tidak** ditentukan di sini:
     * hasil agent dikembalikan apa adanya (hanya deteksi container), lalu control
     * plane memetakannya lewat `AppStore`-nya sendiri + `AppAccess::visible()` —
     * agent tidak mengetahui identitas user dashboard.
     *
     * @return array<int,array<string,mixed>>
     * @throws AgentError
     */
    public function dbContainers(): array
    {
        $data = $this->short('membaca container database', fn (): array => $this->ctx->client->get('/database/containers'));
        $data = $this->ok($data, 'membaca container database');

        $rows = $data['data']['rows'] ?? null;
        if (!is_array($rows)) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan daftar container DB (kontrak: `{code:0,data:{rows}}`).'
            );
        }

        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * Teruskan satu permintaan Adminer ke helper **di server agent** (F3d).
     *
     * Body `$body` = byte mentah dari browser (multipart import Adminer) dan
     * respons helper ditulis ke berkas sementara di control plane (dibaca
     * Workerman setelah handler kembali) — jalur ini **tidak** pernah menyentuh
     * Docker/Nginx host control plane.
     *
     * @param array<string,mixed>  $app       app pemilik container (validasi id)
     * @param string               $container nama container DB (divalidasi milik app)
     * @param string               $path      path SETELAH prefix ('' = root Adminer)
     * @param string               $query     query string mentah tanpa '?' (tidak ditandatangani)
     * @param array<string,string> $headers   header terpilih ke helper (mis.
     *                                        `Content-Type`, `X-Forwarded-Prefix`)
     * @return array{status:int,headers:array<string,array<int,string>>,body_file:string,size:int,too_large:bool}
     *         `body_file` wajib dihapus/dijadwalkan pembersihannya oleh pemanggil
     * @throws AgentError
     */
    public function adminerForward(
        array $app,
        string $container,
        string $method,
        string $path,
        string $query,
        ?string $body,
        array $headers,
    ): array {
        $container = $this->assertContainer($container);
        $agentPath = self::adminerAgentPath($container, $path);

        return $this->short('meneruskan permintaan Adminer', fn (): array => $this->ctx->client->forwardToFile(
            $method,
            $agentPath,
            $body,
            $query,
            $headers,
            $this->adminerTempDir(),
            $this->adminerMaxBytes()
        ));
    }

    /**
     * Path route proxy Adminer sisi agent (`/adminer/{container}[/{path}]`).
     *
     * Segmen path dinormalkan (`rawurldecode` → `rawurlencode`) supaya byte yang
     * sudah ter-encode tidak ter-encode dua kali, sementara spasi/karakter khusus
     * tetap aman di URL. Path **tidak** pernah diterjemahkan di sini: batas
     * direktori/alamat helper ditentukan `AdminerProxy` di agent.
     *
     * @throws AgentError path memuat karakter yang tidak diizinkan
     */
    public static function adminerAgentPath(string $container, string $path): string
    {
        if (preg_match('/[\r\n\0]/', $path) === 1) {
            throw new AgentError('Path Adminer memuat karakter yang tidak diizinkan.', AgentError::BAD_RESPONSE);
        }

        $segments = [];
        foreach (explode('/', trim($path, '/')) as $segment) {
            if ($segment === '') {
                continue;
            }
            $segments[] = rawurlencode(rawurldecode($segment));
        }

        return '/adminer/' . rawurlencode($container)
            . ($segments === [] ? '' : '/' . implode('/', $segments));
    }

    /**
     * Batas ukuran respons proxy Adminer jalur agent — **satu sumber** dengan
     * jalur lokal (`config('deploy.adminer_proxy_max_bytes')`, default 64 MiB).
     * DILARANG dinaikkan: batas ini menjaga satu respons tidak menahan disk/
     * memori worker control plane.
     */
    public function adminerMaxBytes(): int
    {
        return max(1024, (int) config('deploy.adminer_proxy_max_bytes', 67108864));
    }

    /**
     * Direktori berkas sementara respons proxy Adminer di control plane — sama
     * dengan jalur lokal (`AdminerTempDir`) supaya pembersihan/pemangkasan satu
     * jalur.
     */
    public function adminerTempDir(): string
    {
        return $this->ctx->adminerTempDir ?? runtime_path() . '/adminer-proxy';
    }
}
