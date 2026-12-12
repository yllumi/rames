<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Agent\AgentError;
use app\library\Docker\AppContainers;

/**
 * Inspeksi app **di server agent**: container, service, volume project, inventaris
 * project, dan state eksekusi (`GET /apps*`, `GET /volumes`, `GET /inventory/apps`).
 *
 * Hasil pemecahan `AgentDeployer` (facade `app\library\Deploy\AgentDeployer`):
 * seluruh I/O ke agent lewat `AgentClient`, tanpa state lintas-pemakaian.
 */
final class AgentAppInspectOps extends AgentService
{
    public function __construct(AgentContext $ctx, private readonly AgentJobRunner $jobs)
    {
        parent::__construct($ctx);
    }

    /**
     * Info container project **dari agent** (`GET /apps/{id}`) — jangan pernah
     * membaca Docker Engine host control plane.
     *
     * `$project` di kontrak interface = nama project compose, sementara agent
     * menyimpan app dengan id control plane; pemanggil yang sudah memegang
     * dokumen app sebaiknya memakai {@see self::getContainersForApp()} supaya
     * tidak bergantung pada kebetulan `id === name`.
     *
     * @return array<int,array{service_name:string,container_name:string,image:string,internal_port:?int,host_port:?int,status:string}>
     */
    public function getContainers(string $project): array
    {
        return $this->getContainersForApp(['id' => trim($project), 'name' => trim($project)]);
    }

    /**
     * Info container milik app tertentu, diambil dari agent (`GET /apps/{id}`).
     *
     * @param array<string,mixed> $app
     * @return array<int,array<string,mixed>>
     */
    public function getContainersForApp(array $app): array
    {
        $doc = $this->jobs->pullApp($app);
        $containers = $doc['containers'] ?? [];

        return is_array($containers) ? array_values($containers) : [];
    }

    /**
     * Daftar service + batas CPU/memori yang sudah tertulis di **base compose
     * server agent** (`GET /apps/{id}/services`) — sumber data form "Batas
     * resource" untuk app yang artefaknya hanya ada di sana.
     *
     * Envelope kontrak: `{code:0,data:{services:[…],detected:{…},error?:string}}`.
     * `error` non-kosong berarti agent **membaca** app tetapi base compose-nya
     * tidak terbaca (mis. checkout belum ada) — bentuk respons tetap sah, jadi
     * pemanggil dapat menampilkan peringatan alih-alih menggagalkan seluruh
     * halaman.
     *
     * Agent versi lama (endpoint belum ada) menjawab HTTP 404 ⇒
     * `AgentError::NOT_FOUND` (pemanggil menampilkan "perbarui agent").
     *
     * @param array<string,mixed> $app
     * @return array{services:array<int,string>,detected:array<string,array{cpus:?float,memory_mb:?int}>,error:?string}
     * @throws AgentError transport/HTTP/404/kontrak respons tidak sah
     * @throws RuntimeException app tanpa id yang sah
     */
    public function appServices(array $app): array
    {
        $appId = $this->appId($app);

        $data = $this->ctx->client->get('/apps/' . rawurlencode($appId) . '/services');
        $data = $this->ok($data, 'membaca daftar service app');

        $payload = $data['data'] ?? null;
        if (!is_array($payload)) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan daftar service app '
                . '(kontrak: `{code:0,data:{services,detected}}`).'
            );
        }

        $services = [];
        foreach (is_array($payload['services'] ?? null) ? $payload['services'] : [] as $service) {
            $service = is_scalar($service) ? trim((string) $service) : '';
            if ($service !== '' && !in_array($service, $services, true)) {
                $services[] = $service;
            }
        }

        $detected = [];
        $rawDetected = is_array($payload['detected'] ?? null) ? $payload['detected'] : [];
        foreach ($services as $service) {
            $entry = $rawDetected[$service] ?? null;
            $entry = is_array($entry) ? $entry : [];
            $cpus = $entry['cpus'] ?? null;
            $memory = $entry['memory_mb'] ?? null;
            $detected[$service] = [
                'cpus' => is_int($cpus) || is_float($cpus) ? (float) $cpus : null,
                'memory_mb' => is_int($memory) || (is_float($memory) && floor($memory) === $memory)
                    ? (int) $memory
                    : null,
            ];
        }

        $error = $payload['error'] ?? null;

        return [
            'services' => $services,
            'detected' => $detected,
            'error' => is_string($error) && trim($error) !== '' ? trim($error) : null,
        ];
    }

    /**
     * Volume project **dari server agent** (`GET /volumes?project=…`, F3) —
     * daftar nama named volume milik project compose app, dipakai modal
     * konfirmasi delete di control plane (plan §5).
     *
     * Nama volume dibaca dari Engine **server agent**; daemon host control plane
     * tidak pernah dibaca untuk app remote (plan §3 butir 4). Project diambil
     * dari `apps.name` (label `com.docker.compose.project` di sana) — sama
     * nilainya dengan jalur lokal.
     *
     * @return array<int,string> nama volume (kosong bila agent tidak melaporkan)
     * @throws AgentError
     */
    public function getProjectVolumes(string $project): array
    {
        $project = trim($project);
        if ($project === '' || preg_match(AgentNetworkOps::PROJECT_PATTERN, $project) !== 1) {
            return [];
        }

        $data = $this->short(
            'membaca volume project',
            fn (): array => $this->ctx->client->getWithQuery('/volumes', ['project' => $project])
        );
        $data = $this->ok($data, 'membaca volume project');

        $names = $data['data']['volumes'] ?? null;
        if (!is_array($names)) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan daftar volume (kontrak: `{code:0,data:{volumes}}`).'
            );
        }

        $volumes = [];
        foreach ($names as $name) {
            $name = is_scalar($name) ? trim((string) $name) : '';
            if ($name !== '') {
                $volumes[] = $name;
            }
        }

        return $volumes;
    }

    /**
     * Inventaris project compose server agent (`GET /inventory/apps`).
     *
     * Read-only & metadata saja: nama project, direktori kerja, berkas compose,
     * jumlah container, dan state. Bentuknya dinormalisasi di sini supaya CLI
     * (`cli/relocate.php inventory`) tidak perlu menebak bentuk respons.
     * Agen lama tanpa endpoint ini menjawab 404 ⇒ {@see AgentError} `not_found`
     * dengan pesan yang menyuruh memperbarui agen.
     *
     * @return array{projects:array<int,array{project:string,working_dir:string,config_files:array<int,string>,containers:int,state:string}>,truncated:bool}
     * @throws AgentError transport / respons tak dikenal
     */
    public function appInventory(): array
    {
        $data = $this->short('membaca inventaris app', fn (): array => $this->ctx->client->get('/inventory/apps'));
        $data = $this->ok($data, 'membaca inventaris app');

        $payload = $data['data'] ?? null;
        if (!is_array($payload) || !is_array($payload['projects'] ?? null)) {
            throw AgentError::badResponse($this->label() . ': respons inventaris app dari agent tidak dikenali.');
        }

        $projects = [];
        foreach ($payload['projects'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $projects[] = [
                'project' => (string) ($row['project'] ?? ''),
                'working_dir' => (string) ($row['working_dir'] ?? ''),
                'config_files' => array_values(array_map('strval', (array) ($row['config_files'] ?? []))),
                'containers' => (int) ($row['containers'] ?? 0),
                'state' => (string) ($row['state'] ?? ''),
            ];
        }

        return ['projects' => $projects, 'truncated' => (bool) ($payload['truncated'] ?? false)];
    }

    /**
     * Nama container dari request yang boleh diteruskan ke agent.
     *
     * Validasi control plane (tanpa I/O): bentuk nama + keanggotaan pada **data
     * proyeksi** app (`containers`) bila daftarnya sudah terisi. Daftar kosong
     * tidak ditolak: control plane kerap belum menarik state eksekusi agent, dan
     * daftar container hidupnya memang ada di sana — keputusan akhirnya di agent
     * (`AppContainers::resolve()` terhadap Engine server itu).
     *
     * `$requested` kosong ⇒ container default app (`primary_service`, pola sama
     * `AppContainers::defaultContainer()` — fungsi murni atas dokumen app).
     *
     * @param array<string,mixed> $app
     */
    public static function containerRef(array $app, string $requested): ?string
    {
        $name = trim($requested);
        if ($name === '') {
            $name = (string) (AppContainers::defaultContainer($app) ?? '');
        }
        if ($name === '' || preg_match(self::CONTAINER_PATTERN, $name) !== 1) {
            return null;
        }

        $known = [];
        foreach (($app['containers'] ?? []) as $container) {
            if (is_array($container) && (string) ($container['container_name'] ?? '') !== '') {
                $known[] = (string) $container['container_name'];
            }
        }
        if ($known !== [] && !in_array($name, $known, true)) {
            return null;
        }

        return $name;
    }

    /**
     * Dokumen app dari agent (whitelist field non-rahasia,
     * `AgentJobController::APP_FIELDS`) — dipakai jalur SSL control plane untuk
     * menyalin **state eksekusi** milik agent (`ssl_status`/`ssl_expires_at`/…)
     * setelah job SSL, tanpa menyentuh metadata control plane.
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed> `[]` bila app tidak dikenal agent
     * @throws AgentError transport selain 404
     */
    public function appState(array $app): array
    {
        return $this->jobs->pullApp($app);
    }
}
