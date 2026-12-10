<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentAppProjection;
use app\library\Agent\AgentArtifactPackager;
use app\library\Agent\AgentClient;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\AppDirectory;
use app\library\Deploy\ComposeSource;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Deploy\ServerResolver;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Update\AgentVersionGate;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * **Claim** app lama ke server agent (fase 3 relokasi dashboard).
 *
 * Skenario: dashboard dipulihkan di server C (`cli/relocate.php restore`),
 * sedangkan server A — dulu dashboard — masih menjalankan container app-nya.
 * Server A didaftarkan sebagai server `kind=agent`, lalu app yang dulu lahir di
 * server A (`server_id=local`) di-*claim*: record app di control plane
 * dipindahkan ke server A **tanpa menyentuh container yang sudah berjalan**.
 *
 * Alur per app (atomik per app, satu per satu):
 *
 *  1. **preflight** (sebelum efek samping apa pun): server ada & `kind=agent` &
 *     aktif & `base_url` sah; agen melaporkan dukungan op {@see self::OP}
 *     (fail-closed bila capabilities belum dilaporkan — agen lama tidak boleh
 *     ditebak); app ada & masih lokal; `origin=folder`/`origin=imported` ditolak
 *     (artefaknya di host lain / project eksternal, tidak bisa dikelola agent);
 *  2. `server_id` app diset ke server target (nilai lama dicatat);
 *  3. job `adopt` dikirim ke agen ({@see AgentDeployer::adopt()}) dengan dokumen
 *     app penuh — env ikut dokumen, deploy key lewat `artifacts` (dipilih
 *     {@see AgentArtifactPackager::secrets()} agar **tidak** mengirim compose);
 *  4. state eksekusi ditarik dari agen (`GET /apps/{id}`,
 *     {@see AgentDeployer::appState()}) dan diterapkan ke store control plane
 *     (status/containers/deploy_history/SSL). `host_ports` diisi dari port yang
 *     benar-benar di-publish bila metadata itu belum ada — tanpa itu tab
 *     Container app agent tidak punya rencana port di host ini;
 *  5. **gagal job `adopt`** ⇒ `server_id` **dikembalikan** ke nilai lama, app
 *     dilaporkan `failed`, dan app berikutnya tetap diproses (app yang sudah
 *     sukses tidak di-rollback). Proyeksi yang sempat tertulis di agen **tidak**
 *     dibuang: adopsi idempoten, claim ulang menimpanya, dan container app tidak
 *     pernah disentuh oleh langkah mana pun di sini;
 *  6. **job `adopt` sukses tetapi penarikan state gagal** (timeout/5xx/404 —
 *     state adalah best-effort, pola `AgentJobRunner::mergeExecutionState`)
 *     ⇒ `server_id` **DIPERTAHANKAN** (record sudah menunjuk server yang benar
 *     dan proyeksi/env/key sudah tertulis di sana), satu percobaan tarik ulang
 *     dilakukan, lalu bila tetap gagal app masuk `claimed` dengan `warning`,
 *     `status='unknown'`, `stage='claimed'`, dan pesan yang menyuruh
 *     Refresh/Test connection — **bukan** `failed`.
 *
 * `dry_run` hanya menyusun rencana: tanpa tulis store, tanpa HTTP.
 *
 * Ringkasan: `{claimed[], skipped[], failed[{app,error}], dry_run}` — `claimed`
 * berisi `{app,name,server_id,status,containers,message,warning}` (`warning`
 * terisi bila job sukses tetapi state belum tersalin; app tetap `claimed`),
 * `skipped` berisi
 * `{app,name,reason}` (preflight menolak), `failed` berisi `{app,name,error}`.
 *
 * Tanpa state lintas-request (hanya dependensi yang disuntikkan; `null` ⇒
 * store/klien bawaan). Tanpa secret di log: pesan galat agen sudah disanitasi
 * {@see AgentDeployer}/`AgentError`, dan `artifacts` tidak pernah masuk ringkasan.
 */
final class ClaimService
{
    /** Op job agent yang dipakai klaim (= mode `cli/deploy.php`). */
    public const OP = 'adopt';

    /**
     * Field **state** yang disalin dari proyeksi agen — state eksekusi
     * ({@see AgentAppProjection::EXECUTION}) ditambah state SSL per domain.
     *
     * @var array<int,string>
     */
    public const SSL_FIELDS = [
        'ssl_stage',
        'ssl_message',
        'ssl_error',
        'ssl_expires_at',
        'custom_ssl_status',
        'custom_ssl_stage',
        'custom_ssl_message',
        'custom_ssl_error',
        'custom_ssl_expires_at',
    ];

    /** Plafon panjang pesan galat di ringkasan (tanpa newline). */
    private const MAX_ERROR_LENGTH = 500;

    private readonly ?AppStore $apps;

    private readonly ?ServerStore $servers;

    private readonly ?AgentClient $client;

    private readonly ?AgentArtifactPackager $packager;

    private readonly ?Closure $logger;

    /**
     * @param AppStore|null              $apps     store app control plane (seam uji)
     * @param ServerStore|null           $servers  registry server (seam uji)
     * @param AgentClient|null           $client   klien agent siap pakai (seam uji)
     * @param AgentArtifactPackager|null $packager pemaket artefak (seam uji)
     * @param callable|null              $logger   callable(string $stage, string $message): void
     */
    public function __construct(
        ?AppStore $apps = null,
        ?ServerStore $servers = null,
        ?AgentClient $client = null,
        ?AgentArtifactPackager $packager = null,
        ?callable $logger = null,
    ) {
        $this->apps = $apps;
        $this->servers = $servers;
        $this->client = $client;
        $this->packager = $packager;
        $this->logger = $logger !== null ? Closure::fromCallable($logger) : null;
    }

    /**
     * Klaim app lokal ke server agent.
     *
     * @param array{server_id?:mixed,app_id?:mixed,dry_run?:mixed} $options
     * @return array{claimed:array<int,array<string,mixed>>,skipped:array<int,array<string,mixed>>,failed:array<int,array<string,mixed>>,dry_run:bool}
     * @throws InvalidArgumentException server/agen tidak memenuhi prasyarat (tanpa efek samping)
     */
    public function claim(array $options): array
    {
        $serverId = is_scalar($options['server_id'] ?? null) ? trim((string) $options['server_id']) : '';
        $appId = is_scalar($options['app_id'] ?? null) ? trim((string) $options['app_id']) : '';
        $dryRun = (bool) ($options['dry_run'] ?? false);

        $summary = ['claimed' => [], 'skipped' => [], 'failed' => [], 'dry_run' => $dryRun];

        if ($serverId === '') {
            throw new InvalidArgumentException('`--server=<id>` wajib diisi untuk claim.');
        }

        // Fail-fast tingkat server: tanpa server agent yang siap, tidak ada satu
        // app pun yang boleh disentuh (termasuk penulisan `server_id`).
        $server = $this->server($serverId);
        $this->assertCapable($server);

        if ($appId !== '') {
            $app = $this->apps()->find($appId);
            if ($app === null) {
                $summary['failed'][] = [
                    'app' => $appId,
                    'name' => '',
                    'error' => 'App tidak ditemukan di dashboard ini.',
                ];

                return $summary;
            }
            $apps = [$app];
        } else {
            // Default: semua app yang masih milik server lokal.
            $apps = array_values(array_filter(
                $this->apps()->all(),
                static fn (array $app): bool => AppStore::serverIdOf($app) === ServerStore::LOCAL_ID
            ));
        }

        foreach ($apps as $app) {
            $id = is_scalar($app['id'] ?? null) ? trim((string) $app['id']) : '';
            $name = is_scalar($app['name'] ?? null) ? trim((string) $app['name']) : '';
            if ($id === '') {
                continue;
            }

            $reason = $this->rejectReason($app);
            if ($reason !== null) {
                $summary['skipped'][] = ['app' => $id, 'name' => $name, 'reason' => $reason];
                continue;
            }

            if ($dryRun) {
                $summary['claimed'][] = [
                    'app' => $id,
                    'name' => $name,
                    'server_id' => $serverId,
                    'status' => (string) ($app['status'] ?? ''),
                    'containers' => count((array) ($app['containers'] ?? [])),
                    'message' => 'Rencana: app akan diadopsi ke server ' . $serverId . ' (dry-run).',
                    'warning' => '',
                ];
                continue;
            }

            try {
                $summary['claimed'][] = $this->claimOne($app, $server, $serverId);
            } catch (\Throwable $e) {
                $summary['failed'][] = ['app' => $id, 'name' => $name, 'error' => $this->errorText($e)];
            }
        }

        return $summary;
    }

    /**
     * Klaim satu app: set `server_id` → job `adopt` → tarik state agen →
     * terapkan ke store.
     *
     * Dua jenis kegagalan diperlakukan berbeda (penting):
     *  - **job `adopt` gagal** ⇒ belum ada yang tercatat di agen yang sah untuk
     *    app ini ⇒ `server_id` dikembalikan & app masuk `failed`;
     *  - **job sukses, tarik state gagal** ⇒ agen sudah memegang proyeksi + env
     *    (+ key dari controller), jadi `server_id` **dipertahankan**; state
     *    ditandai `unknown`/`claimed` + `warning` dan app tetap `claimed`
     *    (state adalah best-effort — pola `AgentJobRunner::mergeExecutionState`).
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $server
     * @return array<string,mixed> baris ringkasan `claimed` (memuat `warning`)
     */
    private function claimOne(array $app, array $server, string $serverId): array
    {
        $id = (string) $app['id'];
        $previousServerId = AppStore::serverIdOf($app);

        // 1) Record app menunjuk server target lebih dulu supaya jalur agent
        //    (AgentDeployer) membaca `server_id` yang benar dari dokumen app.
        $updated = $this->apps()->update($id, static function (array &$row) use ($serverId): void {
            $row['server_id'] = $serverId;
        });

        try {
            $agent = $this->agent($server);

            // Artefak: HANYA deploy key (bila ada). Compose/override milik app
            // lama ada di server agent — mengirimnya justru berisiko menimpa
            // artefak hidup itu.
            $payload = [];
            $artifacts = $this->packager()->secrets($updated);
            if (($artifacts[AgentArtifactPackager::KEY_SSH_KEY] ?? null) !== null) {
                $payload['artifacts'] = $artifacts;
            }

            $this->log('claim', 'Mengadopsi app "' . (string) ($updated['name'] ?? $id) . '" di server ' . $serverId . ' ...');
            $job = $agent->adopt($updated, $payload, $this->logger);
        } catch (\Throwable $e) {
            // Job `adopt` gagal ⇒ belum ada proyeksi sah di agen ⇒ kembalikan
            // dimensi server app. App berikutnya tetap diproses; app yang sudah
            // sukses TIDAK di-rollback.
            $revertError = '';
            try {
                $this->apps()->update($id, static function (array &$row) use ($previousServerId): void {
                    $row['server_id'] = $previousServerId;
                });
            } catch (\Throwable $revert) {
                $revertError = ' GAGAL mengembalikan server_id ke "' . $previousServerId . '": ' . $revert->getMessage();
            }

            throw new RuntimeException($this->errorText($e) . $revertError, 0, $e);
        }

        $jobMessage = trim((string) ($job['message'] ?? ''));

        // 2) Tarik state — best-effort: satu percobaan + satu tarik ulang.
        [$doc, $pullError] = $this->pullClaimedState($agent, $updated);

        if ($doc === []) {
            // Job sukses TAPI state gagal disalin. JANGAN revert `server_id`:
            // proyeksi + env (+ key) sudah tertulis di server target, dan
            // menunjuk server lama justru mengarahkan detail app ke host salah.
            $warning = 'App sudah diadopsi di server ' . $serverId . ', tetapi state-nya belum tersalin: '
                . ($pullError !== '' ? $pullError : 'state tidak terbaca dari agen')
                . ' — jalankan Refresh/Test connection di halaman Servers untuk menyelaraskan state.';

            $final = $this->apps()->update($id, static function (array &$row) use ($warning): void {
                $row['status'] = 'unknown';
                $row['stage'] = 'claimed';
                $row['message'] = $warning;
                $row['error'] = null;
            });

            $this->log('claim', $warning);

            return [
                'app' => $id,
                'name' => (string) ($final['name'] ?? ''),
                'server_id' => $serverId,
                'status' => 'unknown',
                'containers' => count((array) ($final['containers'] ?? [])),
                'message' => $warning,
                'warning' => $warning,
            ];
        }

        $final = $this->apps()->update($id, function (array &$row) use ($doc): void {
            foreach (array_merge(AgentAppProjection::EXECUTION, self::SSL_FIELDS) as $field) {
                if (array_key_exists($field, $doc)) {
                    $row[$field] = $doc[$field];
                }
            }

            // host_ports = metadata milik control plane, tetapi app lokal
            // lama belum tentu memilikinya (port-nya dulu dibaca dari base
            // compose di host). Setelah claim host ini tidak punya base
            // compose app, jadi isi dari port yang benar-benar di-publish.
            // Metadata yang SUDAH ada tidak pernah ditimpa.
            if (!is_array($row['host_ports'] ?? null) || $row['host_ports'] === []) {
                $derived = self::hostPortsFromContainers($doc['containers'] ?? null);
                if ($derived !== []) {
                    $row['host_ports'] = $derived;
                }
            }
        });

        $this->log('claim', 'App "' . (string) ($final['name'] ?? $id) . '" diadopsi (' . (string) ($final['status'] ?? '-') . ').');

        return [
            'app' => $id,
            'name' => (string) ($final['name'] ?? ''),
            'server_id' => $serverId,
            'status' => (string) ($final['status'] ?? ''),
            'containers' => count((array) ($final['containers'] ?? [])),
            'message' => $jobMessage !== '' ? $jobMessage : (string) ($final['message'] ?? ''),
            'warning' => '',
        ];
    }

    /**
     * Tarik proyeksi app dari agen — best-effort untuk kegagalan **setelah** job
     * `adopt` sukses (pola `AgentJobRunner::mergeExecutionState`): satu percobaan
     * langsung, lalu satu tarik ulang sebelum menyerah.
     *
     * @param array<string,mixed> $app dokumen app (sudah menunjuk server target)
     * @return array{0:array<string,mixed>,1:string} `[[] , alasan]` bila tetap gagal
     */
    private function pullClaimedState(AgentDeployer $agent, array $app): array
    {
        $error = '';
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $doc = $agent->appState($app);
                if ($doc !== []) {
                    return [$doc, ''];
                }
                $error = 'agen tidak mengembalikan proyeksi app setelah job `adopt` selesai';
            } catch (\Throwable $e) {
                $error = $this->errorText($e);
            }

            $this->log('claim', 'Tarik state percobaan ' . $attempt . ' gagal: ' . $error);
        }

        return [[], $error];
    }

    /**
     * Alasan app **tidak** boleh diklaim (`null` = boleh). Murni, tanpa I/O.
     *
     * @param array<string,mixed> $app
     */
    private function rejectReason(array $app): ?string
    {
        if (AppDirectory::isFolder($app)) {
            return 'App mode folder project (origin=folder) memakai folder milik host dashboard ini — '
                . 'artefaknya tidak ada di server agent sehingga tidak bisa dikelola agent.';
        }

        if (ComposeSource::isImported($app)) {
            return 'App hasil impor project compose eksternal (origin=imported) tidak punya artefak yang dikelola '
                . 'Rames — tidak bisa diadopsi server agent.';
        }

        $current = AppStore::serverIdOf($app);
        if ($current !== ServerStore::LOCAL_ID) {
            return 'App sudah berada di server lain (server_id=' . $current . ') — claim hanya untuk app lokal.';
        }

        return null;
    }

    /**
     * Baris server target yang lolos preflight.
     *
     * @return array<string,mixed>
     * @throws InvalidArgumentException server tidak ada/bukan agent/nonaktif/base_url cacat
     */
    private function server(string $serverId): array
    {
        $server = $this->servers()->find($serverId);
        if ($server === null) {
            throw new InvalidArgumentException(
                'Server tidak dikenal: "' . $serverId . '". Periksa registry server (halaman Servers).'
            );
        }

        $kind = strtolower(trim((string) ($server['kind'] ?? '')));
        if ($kind !== 'agent') {
            throw new InvalidArgumentException(
                'Server "' . $serverId . '" bukan server agent (kind=' . ($kind !== '' ? $kind : '-') . ') — '
                . 'claim hanya bisa ke server kind=agent.'
            );
        }

        if (!ServerResolver::isEnabled($server)) {
            throw new InvalidArgumentException(
                'Server "' . $serverId . '" dinonaktifkan — aktifkan dulu di halaman Servers.'
            );
        }

        try {
            ServerResolver::baseUrl($server);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException('Konfigurasi server tidak valid: ' . $e->getMessage());
        }

        return $server;
    }

    /**
     * Fail-fast dukungan op `adopt` oleh agen — **fail-closed** bila agen belum
     * melaporkan capabilities (agen lama tidak boleh ditebak).
     *
     * @param array<string,mixed> $server
     * @throws InvalidArgumentException agen tidak mendukung `adopt`
     */
    private function assertCapable(array $server): void
    {
        if (!in_array(self::OP, DeployWorkerLauncher::MODES, true)) {
            throw new RuntimeException(
                'Op "' . self::OP . '" belum ada di worker deploy kode ini — claim dibatalkan (kesalahan implementasi).'
            );
        }

        $report = AgentVersionGate::check($server, self::OP);
        if (!$report['ok']) {
            throw new InvalidArgumentException(implode(' ', $report['errors']));
        }

        if (!in_array(self::OP, $report['capabilities'], true)) {
            throw new InvalidArgumentException(
                'Server "' . trim((string) ($server['name'] ?? ($server['id'] ?? ''))) . '": agen belum melaporkan '
                . 'dukungan op `' . self::OP . '` — perbarui agen di server itu lalu jalankan Test connection '
                . 'sebelum mengadopsi app (capabilities lama/kosong tidak ditebak).'
            );
        }
    }

    /**
     * Deployer agent untuk server target (satu pintu `AgentDeployer::forServer`).
     *
     * @param array<string,mixed> $server
     */
    private function agent(array $server): AgentDeployer
    {
        $agent = AgentDeployer::forServer($server, $this->client);
        if ($agent === null) {
            throw new RuntimeException('Server bukan server agent — adopsi dibatalkan.');
        }

        return $agent;
    }

    /**
     * `host_ports` dari `containers[]` proyeksi agen (bentuk metadata kanonik
     * `{service,container,host}`), dedupe per service/port/host.
     *
     * @param mixed $containers `containers[]` dokumen app agen
     * @return array<int,array{service:string,container:int,host:int}>
     */
    private static function hostPortsFromContainers(mixed $containers): array
    {
        if (!is_array($containers)) {
            return [];
        }

        $ports = [];
        $seen = [];
        foreach ($containers as $container) {
            if (!is_array($container)) {
                continue;
            }
            $service = is_scalar($container['service_name'] ?? null) ? trim((string) $container['service_name']) : '';
            if ($service === '') {
                continue;
            }

            foreach ((array) ($container['ports'] ?? []) as $port) {
                if (!is_array($port)) {
                    continue;
                }
                $host = (int) (is_scalar($port['host'] ?? null) ? $port['host'] : 0);
                $containerPort = (int) (is_scalar($port['container'] ?? null) ? $port['container'] : 0);
                if ($host <= 0 || $containerPort <= 0) {
                    continue;
                }
                $key = $service . ':' . $containerPort . ':' . $host;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $ports[] = ['service' => $service, 'container' => $containerPort, 'host' => $host];
            }
        }

        return $ports;
    }

    /** Pesan galat ringkas untuk ringkasan (tanpa newline, dibatasi). */
    private function errorText(\Throwable $e): string
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));
        if ($message === '') {
            $message = 'galat tanpa pesan';
        }

        return strlen($message) > self::MAX_ERROR_LENGTH
            ? substr($message, 0, self::MAX_ERROR_LENGTH) . '…'
            : $message;
    }

    /** @param string $stage */
    private function log(string $stage, string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($stage, $message);
        }
    }

    private function apps(): AppStore
    {
        return $this->apps ?? new AppStore();
    }

    private function servers(): ServerStore
    {
        return $this->servers ?? new ServerStore();
    }

    private function packager(): AgentArtifactPackager
    {
        return $this->packager ?? new AgentArtifactPackager();
    }
}
