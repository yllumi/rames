<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Agent\AgentArtifactPackager;
use app\library\Agent\AgentClient;
use app\library\Agent\AgentError;
use app\library\Deploy\Remote\AgentBackupOps;
use app\library\Deploy\Remote\AgentContext;
use app\library\Deploy\Remote\AgentFileOps;
use app\library\Deploy\Remote\AgentJobRunner;
use app\library\Deploy\Remote\AgentMigrationOps;
use app\library\Deploy\Remote\AgentNetworkOps;
use app\library\Deploy\Remote\AgentNginxSslOps;
use app\library\Deploy\Remote\AgentResticOps;
use app\library\Deploy\Remote\AgentSettingsOps;
use app\library\Deploy\Remote\AgentService;
use app\library\Docker\AppContainers;
use app\library\Docker\VolumeUsage;
use app\library\Git\GitService;
use RuntimeException;

/**
 * Facade {@see DeployerInterface} untuk server **`kind=agent`** (multi-server F1)
 * — hasil pemecahan kelas besar menjadi facade + kelas domain di
 * `app\library\Deploy\Remote`. **Kontrak publik tidak berubah**: konstruktor,
 * seluruh method publik, dan konstanta tetap sama (konstanta yang pindah
 * dialiaskan di sini).
 *
 * Aturan plan yang dijaga facade maupun kelas domainnya:
 *
 *  - **operasi panjang** (deploy/rebuild/rollback/apply/apply_env/apply_limits/
 *    apply_ports/stop/start/teardown) → job async di agent
 *    ({@see AgentJobRunner}: `POST /jobs` → polling `GET /jobs/{id}` +
 *    `GET /jobs/{id}/log?offset=N`); baris log baru diteruskan
 *    `$logger($stage, $message)` sehingga UI tidak berubah;
 *  - **state eksekusi** (status/stage/message/error/containers/deploy_history/
 *    ssl_status) ditarik dari agent (`GET /apps/{id}`) lalu digabung ke dokumen
 *    app; metadata tetap milik control plane;
 *  - **Nginx & SSL** ({@see AgentNginxSslOps}), **berkas container**
 *    ({@see AgentFileOps}), **backup/restore/dump** ({@see AgentBackupOps}), dan
 *    **network** ({@see AgentNetworkOps}) semuanya dieksekusi **di server agent**
 *    — tidak ada jalur mundur ke `LocalDeployer`;
 *  - **artefak app** (file compose / deploy key / template / override port)
 *    dipaketkan {@see AgentArtifactPackager} **sebelum** `POST /jobs`; gagal
 *    memaketkan ⇒ job tidak dikirim sama sekali;
 *  - **offset log wajib**: polling mulai dari `log_offset` respons `POST /jobs`
 *    dan baris diteruskan tepat sekali (potongan baris dibaca ulang).
 *
 * Tanpa state lintas-request: seluruh properti `readonly` dan hanya diisi
 * konstruktor (`$sleep`/`$clock` adalah seam uji yang dibawa
 * {@see AgentContext}). `AgentClient` disuntikkan supaya uji berjalan **tanpa
 * jaringan & tanpa Docker**.
 */
final class AgentDeployer extends AgentService implements DeployerInterface
{
    /**
     * Batas ukuran teks log per respons (byte). **Satu sumber** kontrak ini:
     * sisi agent (`AgentLogController`) memotong ke plafon yang sama, dan control
     * plane memotong lagi sebagai jaring pengaman supaya satu respons tidak
     * pernah menahan memori worker tanpa batas.
     */
    public const MAX_LOG_BYTES = 1048576;

    // Konstanta yang pindah ke kelas domain — dialiaskan supaya
    // `AgentDeployer::X` tetap dapat dipakai pemanggil lama.
    public const DEFAULT_POLL_INTERVAL_MS = AgentJobRunner::DEFAULT_POLL_INTERVAL_MS;
    public const MIN_POLL_INTERVAL_MS = AgentJobRunner::MIN_POLL_INTERVAL_MS;
    public const MAX_POLL_INTERVAL_MS = AgentJobRunner::MAX_POLL_INTERVAL_MS;
    public const MAX_POLL_FAILURES = AgentJobRunner::MAX_POLL_FAILURES;
    public const DEFAULT_TIMEOUT_SECONDS = AgentJobRunner::DEFAULT_TIMEOUT_SECONDS;
    public const MAX_TRANSFER_BYTES = AgentFileOps::MAX_TRANSFER_BYTES;
    public const DUMP_CHUNK_BYTES = AgentBackupOps::DUMP_CHUNK_BYTES;
    public const MAX_DUMP_BYTES = AgentBackupOps::MAX_DUMP_BYTES;

    /** Bentuk nama token sesi terminal (pola yang dibuat `DockerExec::open()`). */
    private const TOKEN_PATTERN = '/^[a-f0-9]{32}$/';

    private readonly AgentJobRunner $jobs;
    private readonly AgentFileOps $files;
    private readonly AgentNetworkOps $network;
    private readonly AgentNginxSslOps $nginxSsl;
    private readonly AgentBackupOps $backup;
    private readonly AgentMigrationOps $migration;
    private readonly AgentResticOps $restic;
    private readonly AgentSettingsOps $settings;

    /**
     * @param array<string,mixed> $server dokumen server (identitas di pesan galat
     *                                    + sanitasi token)
     * @param AgentClient         $client klien agent (disuntikkan; seam uji)
     * @param int|null            $timeout batas total waktu satu job (detik);
     *                                    null ⇒ `config('deploy.deploy_timeout')`
     * @param int                 $pollIntervalMs interval polling (ms)
     * @param callable|null       $sleep   seam uji: `(int $microseconds): void`
     * @param callable|null       $clock   seam uji: `(): float` detik (monoton naik)
     * @param AgentArtifactPackager|null $packager pemaket artefak app (null ⇒ bawaan)
     * @param string|null         $adminerTempDir direktori berkas sementara proxy
     *                                    Adminer (null ⇒ `runtime/adminer-proxy`)
     */
    public function __construct(
        array $server,
        AgentClient $client,
        ?int $timeout = null,
        int $pollIntervalMs = self::DEFAULT_POLL_INTERVAL_MS,
        ?callable $sleep = null,
        ?callable $clock = null,
        ?AgentArtifactPackager $packager = null,
        ?string $adminerTempDir = null,
    ) {
        $configured = (int) config('deploy.deploy_timeout', self::DEFAULT_TIMEOUT_SECONDS);
        if ($configured <= 0) {
            $configured = self::DEFAULT_TIMEOUT_SECONDS;
        }

        $ctx = new AgentContext(
            server: $server,
            client: $client,
            timeout: $timeout !== null && $timeout > 0 ? $timeout : $configured,
            pollIntervalMs: max(
                self::MIN_POLL_INTERVAL_MS,
                min(self::MAX_POLL_INTERVAL_MS, $pollIntervalMs)
            ),
            sleep: $sleep !== null
                ? \Closure::fromCallable($sleep)
                : static function (int $microseconds): void {
                    usleep($microseconds);
                },
            clock: $clock !== null ? \Closure::fromCallable($clock) : static fn (): float => microtime(true),
            // Bawaan dibangun langsung (bukan lazy): konstruksinya hanya menyimpan
            // path — pembacaan config & disk terjadi saat `pack()` dipanggil.
            packager: $packager ?? new AgentArtifactPackager(),
            adminerTempDir: $adminerTempDir !== null ? rtrim($adminerTempDir, '/') : null,
        );

        $this->jobs = new AgentJobRunner($ctx);
        $this->files = new AgentFileOps($ctx);
        $this->network = new AgentNetworkOps($ctx);
        $this->nginxSsl = new AgentNginxSslOps($ctx, $this->jobs);
        $this->backup = new AgentBackupOps($ctx, $this->jobs);
        $this->migration = new AgentMigrationOps($ctx, $this->jobs);
        $this->restic = new AgentResticOps($ctx);
        $this->settings = new AgentSettingsOps($ctx);

        parent::__construct($ctx);
    }

    /** Batas total waktu satu job (detik) — untuk diagnostik/uji. */
    public function timeout(): int
    {
        return $this->ctx->timeout;
    }

    public function deploy(array $app, callable $logger): array
    {
        return $this->jobs->runJob('deploy', $app, $logger);
    }

    public function rebuild(array $app, callable $logger): array
    {
        return $this->jobs->runJob('rebuild', $app, $logger);
    }

    public function rollback(array $app, string $ref, callable $logger): array
    {
        $ref = trim($ref);
        if ($ref === '') {
            throw new RuntimeException($this->label() . ': rollback butuh ref commit.');
        }

        return $this->jobs->runJob('rollback', $app, $logger, ['ref' => $ref]);
    }

    /**
     * Jalankan pergantian branch + build sepenuhnya di server agent. `ref` pada
     * payload/argv adalah nama branch target; metadata app baru dikembalikan
     * dengan branch baru setelah job agent sukses.
     */
    public function switchBranch(array $app, string $branch, callable $logger): array
    {
        ImportedApp::assertManageable($app, 'Pindah branch');
        if (!ComposeSource::isGit($app) || trim((string) ($app['repo_url'] ?? '')) === '') {
            throw new RuntimeException('Pindah branch hanya tersedia untuk app yang dibuat dari repo Git.');
        }
        $branch = GitService::validateBranchName($branch);

        $app = $this->jobs->runJob('switch_branch', $app, $logger, ['ref' => $branch]);
        $app['branch'] = $branch;

        return $app;
    }

    public function apply(array $app, callable $logger): array
    {
        return $this->jobs->runJob('apply', $app, $logger);
    }

    public function applyEnv(array $app, callable $logger): array
    {
        return $this->jobs->runJob('apply_env', $app, $logger);
    }

    /**
     * Terapkan batas CPU/memori di server agent (op job `apply_limits`) —
     * worker agent menyinkronkan override limits dari metadata `limits` lalu
     * `up -d` tanpa build. Metadata app (`limits`/`compose_files`) sudah ikut
     * payload job lewat dokumen `app` (proyeksi agent menimpanya), jadi tidak
     * ada artefak yang perlu dipaketkan di sini.
     */
    public function applyLimits(array $app, callable $logger): array
    {
        return $this->jobs->runJob('apply_limits', $app, $logger);
    }

    /**
     * Terapkan perubahan host port app di server agent (op job `apply_ports`) —
     * worker agent menyinkronkan override port hasil regenerasi metadata
     * `host_ports` lalu `up -d` tanpa build, kemudian menulis ulang vhost Nginx
     * agar `proxy_pass` mengikuti host port baru.
     *
     * Berbeda dari `apply_limits`, op ini **memaketkan artefak**
     * (lihat {@see AgentJobRunner}): berkas override port
     * (`docker-compose.override.yml` + `…override.ports.yml`) diregenerasi
     * `AgentArtifactPackager` dari `host_ports` dan wajib ikut payload job —
     * tanpa itu agent hanya menjalankan `up -d` dengan port lama.
     */
    public function applyPorts(array $app, callable $logger): array
    {
        return $this->jobs->runJob('apply_ports', $app, $logger);
    }

    /**
     * Adopsi app lama di server agent (op job `adopt`, fase 3 relokasi).
     *
     * **Bukan deploy**: worker agent hanya mencatat proyeksi + managed env lalu
     * mengamati Engine server itu untuk `containers`/`host_ports`
     * ({@see \app\library\Agent\AgentAdoption}). Tidak ada artefak yang
     * dipaketkan otomatis di sini (compose app lama hidup di server agent, bukan
     * di control plane); `$payload['artifacts']` hanya boleh memuat `ssh_key`
     * bila pemanggil memang memilikinya (`AgentArtifactPackager::secrets()`).
     *
     * Job ditunggu sampai `done`/`error` lewat {@see AgentJobRunner::dataJob()}
     * (tanpa penarikan state — pemanggil yang memutuskan kapan menarik
     * `appState()`), sehingga kegagalan job menjadi exception yang bisa
     * ditindaklanjuti (mis. revert `server_id`).
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $payload payload tambahan (mis. `artifacts`)
     * @return array{status:string,message:string}
     * @throws AgentError|RuntimeException job gagal / transport
     */
    public function adopt(array $app, array $payload = [], ?callable $logger = null): array
    {
        return $this->jobs->dataJob('adopt', $app, $logger, $payload);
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

    public function stop(array $app): void
    {
        $this->jobs->runJob('stop', $app, null);
    }

    public function start(array $app): void
    {
        $this->jobs->runJob('start', $app, null);
    }

    /**
     * Teardown di agent (`docker compose down`).
     *
     * `$preserveVolumes === null` ⇒ hapus semua volume (`down -v`). Array nama
     * volume diteruskan sebagai `preserve_volumes` di payload job; worker agent
     * (`cli/deploy.php` mode `teardown`) membacanya dari rekaman job dan
     * mempertahankan volume tersebut (perilaku sama `LocalDeployer::teardown()`).
     *
     * `$logger` tidak ada di {@see DeployerInterface} (parameter opsional,
     * perluasan yang sama dengan `LocalDeployer::teardown()`) sehingga log job
     * tetap bisa diteruskan ke pemanggil yang membutuhkannya.
     *
     * Payload job membawa `forget: true`: `teardown` **hanya** dipanggil saat
     * app dihapus di control plane, jadi worker agent membuang proyeksi app di
     * sana setelah teardown sukses (§5.25). Tanpa itu nama app tetap terpakai
     * di store agent dan create berikutnya dengan nama sama ditolak
     * (`projection_failed`) — jebakan "app tidak bisa dibuat maupun dihapus".
     *
     * @param array<int,string>|null $preserveVolumes
     */
    public function teardown(array $app, ?array $preserveVolumes = null, ?callable $logger = null): void
    {
        $preserve = $preserveVolumes === null
            ? null
            : array_values(array_map('strval', $preserveVolumes));

        $this->jobs->runJob('teardown', $app, $logger, ['preserve_volumes' => $preserve, 'forget' => true]);
    }

    /** Kirim job tingkat server tanpa menunggu selesai. {@see AgentJobRunner::startServerJob()} */
    public function startServerJob(string $op, string $target, array $payload = [], ?callable $logger = null): array
    {
        return $this->jobs->startServerJob($op, $target, $payload, $logger);
    }

    /**
     * Jalankan op tingkat server **sinkron** (job agent + polling).
     *
     * Dipakai aksi domain parkir fase 5c (`parked_nginx_write`,
     * `parked_nginx_remove`, `parked_ssl_issue`, `parked_ssl_revoke`) lewat
     * {@see AgentParkedOps}: dashboard tidak menulis Nginx/berkas konten parkir
     * atau menjalankan certbot di host-nya sendiri.
     *
     * @param array<string,mixed> $payload field payload sempit op (tanpa `op`/`target`)
     * @return array<string,mixed> rekaman job final dari agent
     *
     * @throws \RuntimeException op/target tidak sah atau job gagal di agent
     * @see AgentJobRunner::serverOpJob()
     */
    public function runServerOp(string $op, string $target, array $payload = [], ?callable $logger = null): array
    {
        return $this->jobs->serverOpJob($op, $target, $payload, $logger);
    }

    /** Status + potongan log baru satu job tingkat server. {@see AgentJobRunner::serverJobProgress()} */
    public function serverJobProgress(string $jobId, int $offset = 0): array
    {
        return $this->jobs->serverJobProgress($jobId, $offset);
    }

    /** Pesan galat job tingkat server (disanitasi). {@see AgentJobRunner::serverJobFailure()} */
    public function serverJobFailure(array $job, string $op): string
    {
        return $this->jobs->serverJobFailure($job, $op);
    }

    /** `POST /jobs/{id}/cancel` — hentikan job yang berjalan di server agent. {@see AgentJobRunner::cancelJob()} */
    public function cancelJob(string $jobId): void
    {
        $this->jobs->cancelJob($jobId);
    }

    /** Bentuk id job yang sah untuk membaca progres job agent. {@see AgentJobRunner::isValidJobId()} */
    public static function isValidJobId(string $jobId): bool
    {
        return AgentJobRunner::isValidJobId($jobId);
    }

    /** Galat agent yang boleh dianggap sementara saat memantau job. {@see AgentJobRunner::isTransientJobPollError()} */
    public static function isTransientJobPollError(AgentError $error): bool
    {
        return AgentJobRunner::isTransientJobPollError($error);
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
     * Deployer **agent** untuk app, atau `null` bila app dilayani server lokal
     * (satu pintu, dipakai `LogController`/`TerminalController`).
     *
     * Sengaja tidak menyentuh Docker/Nginx host ini: hanya resolusi registry
     * server (`server_id` app). Server `kind=agent` yang konfigurasinya cacat
     * ⇒ `AgentError` (fail-fast), **bukan** `null` — `null` selalu berarti
     * "server lokal" dan tidak boleh dipakai sebagai jalur mundur.
     *
     * @param array<string,mixed> $app
     * @param AgentClient|null    $client klien agent siap pakai (seam uji — tanpa
     *                                    jaringan & tanpa menulis `runtime/agent-tls`)
     * @throws AgentError|RuntimeException server agent cacat / `server_id` tak dikenal
     */
    public static function forApp(array $app, ?ServerResolver $resolver = null, ?AgentClient $client = null): ?self
    {
        $server = ($resolver ?? new ServerResolver())->resolveForApp($app);

        return self::forServer($server, $client);
    }

    /**
     * Deployer **agent** untuk dokumen server, atau `null` bila servernya lokal.
     *
     * Dipakai operasi yang **tidak terikat satu app** (mis. daftar volume
     * project, daftar/daftar-ulang network, daftar container DB server itu) —
     * halaman control plane memilih server lebih dulu, lalu memanggil endpoint
     * agent lewat server yang sama dengan {@see self::forApp()} (satu pintu, satu
     * pesan galat). Server `kind=agent` yang cacat tetap **melempar**
     * (`AgentError`), bukan mengembalikan `null`.
     *
     * @param array<string,mixed> $server
     * @throws AgentError|RuntimeException
     */
    public static function forServer(array $server, ?AgentClient $client = null): ?self
    {
        if (ServerResolver::isLocal($server)) {
            return null;
        }

        $deployer = DeployerFactory::createFor($server, $client);

        return $deployer instanceof self ? $deployer : null;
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
     * Log container app **dari agent** (`GET /apps/{id}/logs`) — Docker Engine
     * host control plane tidak pernah dibaca untuk app server agent.
     *
     * @param array<string,mixed> $app
     * @throws AgentError
     */
    public function containerLogs(array $app, string $container, int $tail, bool $timestamps = true): string
    {
        $id = $this->appId($app);
        $data = $this->short('membaca log container', fn (): array => $this->ctx->client->getWithQuery(
            '/apps/' . rawurlencode($id) . '/logs',
            [
                'container' => $container,
                'tail' => $tail,
                'timestamps' => $timestamps ? 1 : 0,
            ]
        ));
        $data = $this->ok($data, 'membaca log container');

        $payload = $data['data'] ?? null;
        $text = is_array($payload) ? (string) ($payload['text'] ?? '') : '';
        if (strlen($text) > self::MAX_LOG_BYTES) {
            $text = substr($text, -self::MAX_LOG_BYTES);
        }

        return $text;
    }

    /**
     * `POST /terminal/open` — buka sesi shell interaktif **di server agent**
     * (sesi hidup di sana; control plane hanya memegang token).
     *
     * @param array<string,mixed>   $app
     * @param array{shell?:string,user?:string} $opts
     * @return array{token:string,pid:int,shell:string,user:string,container:string}
     * @throws AgentError
     */
    public function terminalOpen(array $app, string $container, array $opts): array
    {
        $id = $this->appId($app);
        $data = $this->short('membuka sesi terminal', fn (): array => $this->ctx->client->post('/terminal/open', [
            'app_id' => $id,
            'container' => $container,
            'shell' => (string) ($opts['shell'] ?? ''),
            'user' => (string) ($opts['user'] ?? ''),
        ]));
        $data = $this->ok($data, 'membuka sesi terminal');

        $session = $data['data'] ?? null;
        if (!is_array($session)) {
            throw new AgentError(
                $this->label() . ': agent tidak mengembalikan data sesi terminal.',
                AgentError::BAD_RESPONSE
            );
        }

        $token = trim((string) ($session['token'] ?? ''));
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            throw new AgentError(
                $this->label() . ': agent tidak mengembalikan token sesi terminal yang sah.',
                AgentError::BAD_RESPONSE
            );
        }

        // Whitelist field (bukan salin lalu hapus): hanya yang dipakai UI.
        return [
            'token' => $token,
            'pid' => (int) ($session['pid'] ?? 0),
            'shell' => (string) ($session['shell'] ?? ''),
            'user' => (string) ($session['user'] ?? ''),
            'container' => (string) ($session['container'] ?? $container),
        ];
    }

    /**
     * `POST /terminal/{token}/input` — kirim input keyboard/resize ke sesi yang
     * hidup di agent.
     *
     * @param array<string,mixed> $app
     * @throws AgentError
     */
    public function terminalInput(array $app, string $token, string $data): void
    {
        $id = $this->appId($app);
        $data = $this->short('mengirim input terminal', fn (): array => $this->ctx->client->post(
            '/terminal/' . $this->tokenRef($token) . '/input',
            ['app_id' => $id, 'data' => $data]
        ));

        $this->ok($data, 'mengirim input terminal');
    }

    /**
     * `POST /terminal/{token}/close` — tutup sesi **di agent** (hanya jalur ini
     * yang menutup sesi; koneksi stream yang drop tidak pernah menutupnya).
     *
     * @param array<string,mixed> $app
     * @throws AgentError
     */
    public function terminalClose(array $app, string $token): void
    {
        $id = $this->appId($app);
        $data = $this->short('menutup sesi terminal', fn (): array => $this->ctx->client->post(
            '/terminal/' . $this->tokenRef($token) . '/close',
            ['app_id' => $id]
        ));

        $this->ok($data, 'menutup sesi terminal');
    }

    /**
     * `GET /terminal/{token}/stream` — aliran output sesi dari agent, sudah
     * terhubung & **tidak** di-buffer (dibaca bertahap oleh controller lewat
     * `Workerman\Timer`).
     *
     * `close()` pada handle hanya menutup socket upstream; sesi di agent tetap
     * hidup sampai `terminalClose()` / TTL-nya sendiri (aturan repo: koneksi
     * SSE drop ≠ sesi berakhir, supaya `EventSource` boleh menyambung ulang).
     *
     * @param array<string,mixed> $app
     * @return array{status:int,headers:array<string,string>,read:callable():?string,close:callable():void}
     * @throws AgentError
     */
    public function terminalStream(array $app, string $token): array
    {
        $id = $this->appId($app);

        return $this->short('membuka aliran terminal', fn (): array => $this->ctx->client->openStream(
            '/terminal/' . $this->tokenRef($token) . '/stream',
            ['app_id' => $id]
        ));
    }

    /**
     * `POST /terminal/run` — jalankan **satu perintah (one-shot, non-interaktif)**
     * di container app yang hidup **di server agent**, lalu kembalikan hasilnya
     * (kode keluar, stdout, stderr) ke control plane.
     *
     * Ini mekanisme yang **sama** dengan jalur lokal (`DockerExec::runCommand()`
     * di server itu) — bukan sesi terminal interaktif: tanpa FIFO/PTY, output
     * dibatasi `timeout`, dan tidak ada sesi yang tertinggal di agent.
     *
     * `timeout` dibatasi **anggaran HTTP** klien agent (`AgentClient` ≤30 s,
     * aturan repo #7): satu panggilan tidak boleh menggantung melewati timeout
     * klien. Nilai lebih besar dipangkas (dan `timedOut` dari container tetap
     * dilaporkan apa adanya), sedangkan `timeout <= 0` memakai anggaran penuh.
     *
     * @param array<string,mixed> $app
     * @return array{code:int,stdout:string,stderr:string,timedOut:bool}
     * @throws AgentError koneksi/HTTP ke agent atau container tidak dikenali
     */
    public function runCommand(
        array $app,
        string $container,
        string $command,
        int $timeout = 0,
        string $user = '',
    ): array {
        $id = $this->appId($app);

        $budget = max(1, $this->ctx->client->timeout() - 5);
        $timeout = $timeout > 0 ? min($timeout, $budget) : $budget;

        $data = $this->short('menjalankan perintah di container', fn (): array => $this->ctx->client->post('/terminal/run', [
            'app_id' => $id,
            'container' => $container,
            'command' => $command,
            'timeout' => $timeout,
            'user' => $user,
        ]));
        $data = $this->ok($data, 'menjalankan perintah di container');

        $payload = $data['data'] ?? null;
        if (!is_array($payload)) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan hasil perintah (kontrak: `{code:0,data:{code,stdout,stderr,timedOut}}`).'
            );
        }

        return [
            'code' => (int) ($payload['code'] ?? 0),
            'stdout' => (string) ($payload['stdout'] ?? ''),
            'stderr' => (string) ($payload['stderr'] ?? ''),
            'timedOut' => (bool) ($payload['timedOut'] ?? false),
        ];
    }

    /** Operasi berkas container di server agent. {@see AgentFileOps::fileList()} */
    public function fileList(array $app, string $container, string $path): array
    {
        return $this->files->fileList($app, $container, $path);
    }

    /** Operasi berkas container di server agent. {@see AgentFileOps::fileRead()} */
    public function fileRead(array $app, string $container, string $path): array
    {
        return $this->files->fileRead($app, $container, $path);
    }

    /** Operasi berkas container di server agent. {@see AgentFileOps::fileDownload()} */
    public function fileDownload(array $app, string $container, string $path): array
    {
        return $this->files->fileDownload($app, $container, $path);
    }

    /** Operasi berkas container di server agent. {@see AgentFileOps::fileWrite()} */
    public function fileWrite(array $app, string $container, string $path, string $text): array
    {
        return $this->files->fileWrite($app, $container, $path, $text);
    }

    /** Operasi berkas container di server agent. {@see AgentFileOps::fileMkdir()} */
    public function fileMkdir(array $app, string $container, string $target): array
    {
        return $this->files->fileMkdir($app, $container, $target);
    }

    /** Operasi berkas container di server agent. {@see AgentFileOps::fileRename()} */
    public function fileRename(array $app, string $container, string $from, string $to): array
    {
        return $this->files->fileRename($app, $container, $from, $to);
    }

    /** Operasi berkas container di server agent. {@see AgentFileOps::fileDelete()} */
    public function fileDelete(array $app, string $container, string $path): array
    {
        return $this->files->fileDelete($app, $container, $path);
    }

    /** Operasi berkas container di server agent. {@see AgentFileOps::fileMove()} */
    public function fileMove(array $app, string $container, string $path, string $dir, ?string $name = null): array
    {
        return $this->files->fileMove($app, $container, $path, $dir, $name);
    }

    /** Operasi berkas container di server agent. {@see AgentFileOps::fileUpload()} */
    public function fileUpload(array $app, string $container, string $dir, string $localPath, string $name): array
    {
        return $this->files->fileUpload($app, $container, $dir, $localPath, $name);
    }

    /** Operasi berkas container di server agent. {@see AgentFileOps::fileExtract()} */
    public function fileExtract(array $app, string $container, string $dir, string $name, ?string $dest = null): array
    {
        return $this->files->fileExtract($app, $container, $dir, $name, $dest);
    }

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

    /**
     * Kirim pengaturan runtime agent (`POST /system/agent-settings`).
     *
     * @param array{update_allow_root:bool} $settings
     * @return array{update_allow_root:bool}
     */
    public function pushAgentSettings(array $settings): array
    {
        return $this->settings->pushSettings($settings);
    }

    /**
     * Kirim konfigurasi repo restic migrasi ke agent (`POST /system/restic-config`).
     *
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    public function pushResticConfig(array $config): array
    {
        return $this->restic->pushConfig($config);
    }

    /**
     * Probe/inisialisasi repo restic migrasi di agent (`POST /system/restic-repo`).
     *
     * @return array{action:string,repository:string,snapshots?:int}
     */
    public function resticRepoAction(string $action): array
    {
        return $this->restic->repoAction($action);
    }

    /** Daftar network Docker server agent. {@see AgentNetworkOps::networks()} */
    public function networks(): array
    {
        return $this->network->networks();
    }

    /** Detail satu network server agent. {@see AgentNetworkOps::networkDetail()} */
    public function networkDetail(string $id): array
    {
        return $this->network->networkDetail($id);
    }

    /** Buat network di server agent. {@see AgentNetworkOps::createNetwork()} */
    public function createNetwork(array $config): void
    {
        $this->network->createNetwork($config);
    }

    /** Sambungkan container ke network di server agent. {@see AgentNetworkOps::connectNetwork()} */
    public function connectNetwork(string $id, string $container, string $alias = ''): void
    {
        $this->network->connectNetwork($id, $container, $alias);
    }

    /** Putuskan container dari network di server agent. {@see AgentNetworkOps::disconnectNetwork()} */
    public function disconnectNetwork(string $id, string $container): void
    {
        $this->network->disconnectNetwork($id, $container);
    }

    /** Hapus network di server agent. {@see AgentNetworkOps::deleteNetwork()} */
    public function deleteNetwork(string $id): void
    {
        $this->network->deleteNetwork($id);
    }

    /**
     * Preflight prasyarat tulis config Nginx **di server agent**
     * (`POST /nginx/check`): agent memakai `NginxConfigGenerator::ensureWritable()`
     * miliknya sendiri. Direktori Nginx host control plane **tidak pernah**
     * diperiksa (dulu itu justru sumber kesalahan: app remote "lolos" karena
     * host ini writable, padahal vhost-nya dibuat di server lain).
     *
     * Endpoint ini sengaja **bukan** job: `DeployerInterface::ensureWritable()`
     * tidak membawa konteks app, sedangkan `POST /jobs` selalu butuh app
     * (proyeksi + log per-app). Pemeriksaan ini read-only dan ≤30 s, jadi tidak
     * ada pekerjaan panjang yang perlu di-spawn.
     *
     * @throws AgentError          transport/HTTP ke agent
     * @throws RuntimeException    server agent tanpa `domain` (kontrak F2 §5)
     */
    public function ensureWritable(): void
    {
        AgentNginxSslOps::assertDomainBase($this->ctx->server);

        try {
            $this->ctx->client->post('/nginx/check', []);
        } catch (AgentError $e) {
            throw new AgentError(
                $this->label() . ': prasyarat direktori Nginx server agent tidak terpenuhi: '
                . $this->sanitize($e->getMessage()),
                $e->reason
            );
        }
    }

    /**
     * Preflight ketersediaan nama app **di server agent** (`POST /apps/check`) —
     * dipakai `CreateDeployController::createAndDeploy()` **sebelum** record app ditulis di
     * control plane.
     *
     * Tanpa preflight ini nama yang bentrok dengan data tak dikenal di server itu
     * baru ditolak saat materialisasi artefak (`AgentArtifactMaterializer`), yaitu
     * **sesudah** record app ada di control plane — user melihatnya sebagai
     * "deploy gagal" padahal app itu tidak pernah bisa dibuat. Guard di jalur job
     * (`ensureOwnedDir()`/`dropStaleDir()`) tetap dipertahankan; endpoint ini hanya
     * memindahkan penolakannya ke depan.
     *
     * Payload sempit `{id,name}` + `repo_url` **hanya** bila app ini app repo
     * (`source` git/repo, bukan template, `repo_url` terisi) — predikat yang sama
     * dengan {@see \app\library\Agent\AgentArtifactMaterializer} saat memutuskan
     * clone. Field lain (`env`, `ssh_key`, token, kredensial) **tidak pernah**
     * ikut; agent memakai `repo_url` semata-mata untuk membandingkan remote
     * checkout yang sudah ada di sana (read-only), sehingga app repo hasil deploy
     * lama tidak dilaporkan "bentrok" hanya karena direktori itu tanpa penanda.
     *
     * Kontrak jawaban agent: `available=false` (state `blocked`) ⇒
     * **RuntimeException** yang menyebut server, nama app, tindakan yang bisa
     * ditempuh, dan pesan dari agent (pesan itu dibuat library kita sendiri,
     * bukan input user). `available=true` (state `free`/`owned`/`stale`) ⇒ kembali
     * tanpa efek samping — state `stale` tetap aman karena
     * `AgentArtifactMaterializer::dropStaleDir()` membuangnya saat job benar-benar
     * datang.
     *
     * **Fail-closed untuk respons yang tak terbaca** (Fix R-3): pada respons 2xx,
     * `available` **wajib** boolean. Absen/`0`/`"false"`/`null` ⇒ `AgentError`
     * (`bad_response`) ber-label + pesan aksi — **tidak** dilewati, sebab preflight
     * yang diam-diam dilewati mengembalikan persis masalah yang ingin dicegah
     * ("deploy gagal" sesudah record app lahir).
     *
     * **Degradasi yang disengaja**: agent versi lama belum punya endpoint ini ⇒
     * HTTP 404 (`AgentError::NOT_FOUND`) **dilewati**, bukan digagalkan. Create app
     * yang sebelumnya jalan tidak boleh mati hanya karena control plane lebih dulu
     * di-update; guard di jalur job tetap berlaku di sana. Galat lain
     * (transport/TLS/5xx) **tidak** dilewati — create dibatalkan karena
     * ketersediaan namanya tidak bisa dipastikan.
     *
     * @param array<string,mixed> $app
     * @throws AgentError       agent tidak bisa dihubungi, jawabannya tak terbaca,
     *                          atau responsnya cacat (selain 404)
     * @throws RuntimeException nama app tidak bisa dipakai di server agent itu
     */
    public function assertAppTargetAvailable(array $app): void
    {
        $appId = $this->appId($app);
        $name = trim((string) ($app['name'] ?? ''));

        $payload = ['id' => $appId, 'name' => $name];
        $repoUrl = self::repoUrlForPreflight($app);
        if ($repoUrl !== '') {
            $payload['repo_url'] = $repoUrl;
        }

        try {
            $result = $this->ctx->client->post('/apps/check', ['app' => $payload]);
        } catch (AgentError $e) {
            if ($e->reason === AgentError::NOT_FOUND) {
                return;
            }

            throw new AgentError(
                $this->label() . ': tidak bisa memastikan ketersediaan nama app di server agent ini: '
                . $this->sanitize($e->getMessage()),
                $e->reason
            );
        }

        $available = $result['available'] ?? null;
        if (!is_bool($available)) {
            // Fail-closed: preflight yang dilewati tanpa alasan = "deploy gagal"
            // sesudah record app dibuat, persis yang dicegah endpoint ini.
            throw new AgentError(
                $this->label() . ': agent tidak mengembalikan status ketersediaan nama app yang bisa dibaca — '
                . 'perbarui/periksa agent itu lalu coba lagi.',
                AgentError::BAD_RESPONSE
            );
        }

        if ($available) {
            return;
        }

        $note = trim((string) ($result['message'] ?? ''));
        throw new RuntimeException(
            $this->label() . ': nama app "' . $this->sanitize($name) . '" tidak bisa dipakai di server agent itu. '
            . 'Pindahkan/hapus direktori app itu di server tersebut, atau pakai nama app lain, lalu deploy ulang.'
            . ($note !== '' ? ' Catatan dari server agent: ' . $this->sanitize($note) : '')
        );
    }

    /**
     * `repo_url` yang boleh ikut payload preflight — predikat **sama** dengan
     * `AgentArtifactMaterializer::repoUrlOf()` yang memutuskan clone di agent
     * (app git/repo, bukan app template). Selain itu `''` (tidak dikirim).
     *
     * @param array<string,mixed> $app
     */
    private static function repoUrlForPreflight(array $app): string
    {
        if (!ComposeSource::isGit($app) || AgentArtifactPackager::templateSlug($app) !== '') {
            return '';
        }

        return is_scalar($app['repo_url'] ?? null) ? trim((string) $app['repo_url']) : '';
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

    /** Config Nginx app sebagaimana dirakit di server agent. {@see AgentNginxSslOps::renderNginxConfig()} */
    public function renderNginxConfig(array $app): string
    {
        return $this->nginxSsl->renderNginxConfig($app);
    }

    /** Tulis/segarkan vhost app di server agent (job `nginx_write`). {@see AgentNginxSslOps::writeNginxConfig()} */
    public function writeNginxConfig(array $app): void
    {
        $this->nginxSsl->writeNginxConfig($app);
    }

    /** Hapus vhost app di server agent (job `nginx_remove`). {@see AgentNginxSslOps::removeNginxConfig()} */
    public function removeNginxConfig(array $app): void
    {
        $this->nginxSsl->removeNginxConfig($app);
    }

    /** Reload Nginx di server agent (job `nginx_reload`). {@see AgentNginxSslOps::reloadNginx()} */
    public function reloadNginx(array $app, ?callable $logger = null): void
    {
        $this->nginxSsl->reloadNginx($app, $logger);
    }

    /** Terbitkan sertifikat SSL di server agent (job `ssl_issue`). {@see AgentNginxSslOps::issueSsl()} */
    public function issueSsl(array $app, string $domain, ?callable $logger = null): void
    {
        $this->nginxSsl->issueSsl($app, $domain, $logger);
    }

    /** Cabut sertifikat SSL di server agent (job `ssl_revoke`). {@see AgentNginxSslOps::revokeSsl()} */
    public function revokeSsl(array $app, string $domain, ?callable $logger = null): void
    {
        $this->nginxSsl->revokeSsl($app, $domain, $logger);
    }

    /** Fail-fast kontrak F2 §5: server agent wajib punya `domain`. {@see AgentNginxSslOps::assertDomainBase()} */
    public static function assertDomainBase(array $server, array $app = []): void
    {
        AgentNginxSslOps::assertDomainBase($server, $app);
    }

    /** Baris ringkasan volume backup server agent. {@see AgentBackupOps::backupVolumes()} */
    public function backupVolumes(): array
    {
        return $this->backup->backupVolumes();
    }

    /** Daftar snapshot restic satu volume di server agent. {@see AgentBackupOps::backupSnapshots()} */
    public function backupSnapshots(string $volume): array
    {
        return $this->backup->backupSnapshots($volume);
    }

    /** Jalankan backup satu volume di server agent. {@see AgentBackupOps::backupRun()} */
    public function backupRun(array $app, string $volume, string $trigger = 'manual', ?callable $logger = null, ?string $mode = null): array
    {
        return $this->backup->backupRun($app, $volume, $trigger, $logger, $mode);
    }

    /** Pulihkan volume dari snapshot di server agent. {@see AgentBackupOps::restoreVolume()} */
    public function restoreVolume(array $app, string $volume, string $snapshot, ?callable $logger = null): array
    {
        return $this->backup->restoreVolume($app, $volume, $snapshot, $logger);
    }

    /** Restore volume arsip ke volume target baru di server agent. {@see AgentBackupOps::restoreArchivedVolume()} */
    public function restoreArchivedVolume(
        string $volume,
        string $snapshot,
        string $targetName,
        ?callable $logger = null,
    ): array {
        return $this->backup->restoreArchivedVolume($volume, $snapshot, $targetName, $logger);
    }

    /**
     * Kirim data app ke repo migrasi dari server agent (job `migration_push`).
     *
     * @param array<string,mixed> $app
     * @return array{volumes:array<int,array<string,mixed>>,files:array<string,mixed>}
     * @see AgentMigrationOps::migrationPush()
     */
    public function migrationPush(
        array $app,
        string $migrationId,
        bool $includeFiles = true,
        ?callable $logger = null,
        bool $includeVolumes = true,
        bool $includeAppDir = false,
    ): array {
        return $this->migration->migrationPush($app, $migrationId, $includeFiles, $logger, $includeVolumes, $includeAppDir);
    }

    /**
     * Pulihkan data app dari repo migrasi di server agent (job `migration_pull`).
     *
     * @param array<string,mixed> $app
     * @return array{volumes:array<int,array<string,mixed>>,files:array<string,mixed>}
     * @see AgentMigrationOps::migrationPull()
     */
    public function migrationPull(
        array $app,
        string $migrationId,
        bool $includeFiles = true,
        ?callable $logger = null,
        bool $includeVolumes = true,
        bool $includeAppDir = false,
    ): array {
        return $this->migration->migrationPull($app, $migrationId, $includeFiles, $logger, $includeVolumes, $includeAppDir);
    }

    /** Unduh satu potongan dump `.sql` dari server agent. {@see AgentBackupOps::downloadDumpChunk()} */
    public function downloadDumpChunk(string $volume, int $offset, int $limit = self::DUMP_CHUNK_BYTES): array
    {
        return $this->backup->downloadDumpChunk($volume, $offset, $limit);
    }

    /** Unduh seluruh dump `.sql` dari server agent (bertahap). {@see AgentBackupOps::downloadDump()} */
    public function downloadDump(string $volume, ?callable $logger = null): array
    {
        return $this->backup->downloadDump($volume, $logger);
    }

    /**
     * Dump logis DB sebuah volume **di server agent** (job `db_dump`) — kredensial
     * DB dibaca di server itu (`DbCredentialResolver` + `MYSQL_PWD`), berkas `.sql`
     * tetap di staging server agent.
     *
     * @param array<string,mixed> $app
     * @return array{message:string,status:string}
     * @throws RuntimeException|AgentError
     */
    public function dbDump(array $app, string $volume, ?callable $logger = null): array
    {
        $volume = AgentBackupOps::assertVolumeName($volume);

        return $this->jobs->dataJob('db_dump', $app, $logger, ['volume' => $volume]);
    }

    /**
     * Kode `code` respons UI untuk kegagalan jalur agent (dipakai controller
     * proxy log/terminal): **404 dipertahankan** sebagai 404 (app/sesi tidak ada
     * di agent), sisanya 502 (`bad gateway` — control plane tidak bisa
     * menyelesaikan permintaan lewat server agent). Satu sumber pemetaan.
     */
    public static function failureCode(\Throwable $e): int
    {
        return $e instanceof AgentError && $e->reason === AgentError::NOT_FOUND ? 404 : 502;
    }

    /**
     * Token sesi terminal dari controller — dibatasi polanya sebelum masuk URL
     * (anti path traversal), tanpa memanggil agent.
     *
     * @throws AgentError bentuk token tidak sah (permintaan pemanggil, bukan respons agent)
     */
    private function tokenRef(string $token): string
    {
        $token = trim($token);
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            throw new AgentError(
                $this->label() . ': token sesi terminal tidak sah.',
                AgentError::BAD_RESPONSE
            );
        }

        return $token;
    }
}
