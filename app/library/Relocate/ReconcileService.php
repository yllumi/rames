<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentAppProjection;
use app\library\Agent\AgentError;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\DeployerFactory;
use app\library\Deploy\DeployerInterface;
use app\library\Deploy\LocalDeployer;
use app\library\Deploy\ServerResolver;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * **Reconcile** state turunan app dengan kenyataan di server pemiliknya
 * (pasca `cli/relocate.php restore`).
 *
 * `StateRestore::resetApps()` sengaja mengosongkan state turunan seluruh app
 * (`status=unknown`, `containers=[]`, `host_ports` dihapus, `ssl_status=unknown`)
 * karena dashboard baru tidak bisa membuktikan apa pun tentang host baru.
 * Akibatnya dashboard menampilkan semua app **Unknown** — termasuk kolom Domain,
 * yang dibaca {@see \app\library\Docker\AppPorts::hasHostPort()} dari
 * `containers[].ports` — sampai ada job deploy/stop/start yang memicu pull
 * state. Perintah ini menutup celah itu dengan pembacaan **read-only**:
 *
 *  - **server agent**: ambil proyeksi app dari agen
 *    ({@see AgentDeployer::appState()} → `GET /apps/{id}`) lalu salin **hanya**
 *    field state — {@see AgentAppProjection::EXECUTION} + {@see ClaimService::SSL_FIELDS}.
 *    Metadata (`name`, `env`, `ssh_key`, `server_id`, `subdomain`, `custom_domain`,
 *    `custom_domains`, …) tidak pernah disalin dari agen: pemiliknya control
 *    plane (`AgentAppProjection` §4.3), dan reconcile bukan jalur metadata.
 *  - **server lokal** (engine dashboard): baca container project app
 *    ({@see LocalDeployer::getContainers()}) → `containers`; `status` =
 *    `running` bila ada container berjalan, selain itu `stopped` (termasuk saat
 *    project tidak punya container). SSL lokal **tidak** disentuh: status
 *    sertifikat tidak bisa diverifikasi tanpa membaca config Nginx/cert, dan
 *    menebaknya lebih buruk daripada membiarkannya.
 *
 * **`host_ports`** (metadata port publish, bentuk kanonik
 * `{service,container,host,protocol?}`) diisi dari `containers[].ports`
 * **hanya bila kosong/tidak ada** — di kedua jalur. Rencana port yang sudah ada
 * (mis. hasil edit user / claim sebelumnya) tidak pernah ditimpa, tetapi app
 * hasil restore (yang `host_ports`-nya dihapus) mendapat rencana port lagi
 * sehingga tab Container & kolom Domain app agent/lokal kembali benar.
 *
 *  - **Proyeksi tidak ada** (agen menjawab 404 ⇒ `appState()` = `[]`, atau app
 *    belum pernah di-claim): app ditandai `status='unknown'`,
 *    `stage='unreconciled'`, pesan yang menyuruh claim/adopt, `error=null`,
 *    `containers=[]`; dicatat di `warnings`. App **tetap** app yang sah di
 *    control plane (bisa saja memang belum diproyeksikan), jadi ini bukan
 *    `failed`.
 *  - **Agen tak terjangkau / galat lain**: app **tidak diubah** sama sekali dan
 *    masuk `failed`; app berikutnya tetap diproses (satu server mati tidak
 *    menggagalkan seluruh run).
 *
 * Invarian operasional: **tanpa job/HTTP tulis, tanpa compose, tanpa
 * start/stop/remove container**. Idempoten: nilai yang sudah sama tidak ditulis
 * (tidak menyentuh `updated_at`), dan `dry_run` hanya menghitung rencana.
 *
 * **Guard app sibuk** (penting): app dengan `status=deploying` atau
 * `stage=migration` **dilewati** (tidak diubah sama sekali) dan dicatat di
 * `skipped` (`reason=busy`) + `warnings` — bukan `failed`. Menulis `status`/
 * `stage`/`message` dari observasi container pada app yang sedang sibuk akan
 * menghapus penanda sibuk (migrasi/deploy kedua bisa lolos). `dry_run` juga
 * melaporkan `skipped`.
 *
 * Ringkasan: `{reconciled:int, unchanged:int, skipped[{app,name,reason}],
 * failed[{app,name,error}], warnings[string], dry_run:bool,
 * results[{app,name,server_id,status,changed,warning,skipped?,reason?}]}`.
 * `reconciled` = app yang (akan) ditulis; `unchanged` = state sudah sama;
 * `skipped` = app sibuk yang sengaja dilewati.
 *
 * Tanpa state lintas-request: dependensi disuntikkan (store/registry/factory),
 * `null` ⇒ bawaan. `$deployerFactory` adalah seam uji — produksi selalu memakai
 * {@see DeployerFactory::createFor()} supaya pemilihan lokal/agent tetap di satu
 * pintu dan tidak ada HTTP agent yang diduplikasi di sini.
 */
final class ReconcileService
{
    /** Stage app yang proyeksinya tidak ditemukan di server agent. */
    public const STAGE_UNRECONCILED = 'unreconciled';

    /** Pesan app tanpa proyeksi di server agent (juga dipakai `stage`-nya). */
    public const MESSAGE_NOT_PROJECTED = 'Proyeksi app tidak ditemukan di server agent — jalankan claim/adopt.';

    /** Protokol port yang boleh ikut di `host_ports` (selain tcp ditandai eksplisit). */
    private const PORT_PROTOCOLS = ['tcp', 'udp', 'sctp'];

    /** Alasan `skipped` untuk app yang sedang diproses proses lain. */
    public const SKIP_BUSY = 'busy';

    /** Plafon panjang pesan galat di ringkasan (tanpa newline). */
    private const MAX_ERROR_LENGTH = 500;

    private readonly ?AppStore $apps;

    private readonly ?ServerStore $servers;

    private readonly ?Closure $deployerFactory;

    /**
     * @param AppStore|null  $apps            store app control plane (seam uji)
     * @param ServerStore|null $servers       registry server (seam uji)
     * @param callable|null  $deployerFactory callable(array $server): DeployerInterface —
     *                                        seam uji; null ⇒ {@see DeployerFactory::createFor()}
     */
    public function __construct(
        ?AppStore $apps = null,
        ?ServerStore $servers = null,
        ?callable $deployerFactory = null,
    ) {
        $this->apps = $apps;
        $this->servers = $servers;
        $this->deployerFactory = $deployerFactory !== null ? Closure::fromCallable($deployerFactory) : null;
    }

    /**
     * Segarkan state turunan app terpilih dari server pemiliknya.
     *
     * Sasaran: `server_id` (`local` atau id server agent) dan/atau `app_id`, atau
     * `all=true` (semua app di semua server). Tanpa salah satunya ⇒
     * `InvalidArgumentException` (CLI memetakannya ke exit 2) **sebelum** efek
     * samping apa pun.
     *
     * @param array{server_id?:mixed,app_id?:mixed,dry_run?:mixed,all?:mixed} $options
     * @return array{reconciled:int,unchanged:int,skipped:array<int,array{app:string,name:string,reason:string}>,failed:array<int,array{app:string,name:string,error:string}>,warnings:array<int,string>,dry_run:bool,results:array<int,array<string,mixed>>}
     * @throws InvalidArgumentException sasaran tidak jelas / server tak dikenal / `kind` tak dikenal
     */
    public function reconcile(array $options): array
    {
        $serverId = is_scalar($options['server_id'] ?? null) ? trim((string) $options['server_id']) : '';
        $appId = is_scalar($options['app_id'] ?? null) ? trim((string) $options['app_id']) : '';
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $all = (bool) ($options['all'] ?? false);

        if ($serverId === '' && $appId === '' && !$all) {
            throw new InvalidArgumentException(
                'Reconcile butuh sasaran: `--server=<id|local>`, `--app=<id>`, atau `--all`.'
            );
        }

        $summary = [
            'reconciled' => 0,
            'unchanged' => 0,
            'skipped' => [],
            'failed' => [],
            'warnings' => [],
            'dry_run' => $dryRun,
            'results' => [],
        ];

        $resolver = $this->resolver();
        $scope = '';
        if ($serverId !== '') {
            // Fail-fast tingkat server: id tak dikenal / kind tak dikenal
            // membatalkan run sebelum satu app pun dibaca.
            $scope = AppStore::normalizeServerId($serverId);
            $this->server($resolver, $scope);
        }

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

            if ($scope !== '' && AppStore::serverIdOf($app) !== $scope) {
                $summary['failed'][] = [
                    'app' => $appId,
                    'name' => (string) ($app['name'] ?? ''),
                    'error' => 'App berada di server "' . AppStore::serverIdOf($app) . '", bukan di "' . $scope
                        . '" — tidak ada yang direkonsiliasi.',
                ];

                return $summary;
            }

            $apps = [$app];
        } else {
            $apps = [];
            foreach ($this->apps()->all() as $candidate) {
                if (!is_array($candidate)) {
                    continue;
                }
                if ($scope !== '' && AppStore::serverIdOf($candidate) !== $scope) {
                    continue;
                }
                $apps[] = $candidate;
            }
        }

        /** @var array<string,DeployerInterface> $deployers cache per-server (satu run) */
        $deployers = [];

        foreach ($apps as $app) {
            $id = is_scalar($app['id'] ?? null) ? trim((string) $app['id']) : '';
            $name = is_scalar($app['name'] ?? null) ? trim((string) $app['name']) : '';
            if ($id === '') {
                continue;
            }

            // Guard app sibuk: deploy berjalan (`status=deploying`) atau migrasi
            // berjalan (`stage=migration`) TIDAK boleh disentuh — menulis
            // `status`/`stage`/`message` dari observasi container akan menghapus
            // penanda sibuk (migrasi/deploy kedua bisa lolos) dan menampilkan
            // hasil yang belum final. Dilewati, bukan `failed`.
            $busy = self::busyReason($app);
            if ($busy !== null) {
                $summary['skipped'][] = ['app' => $id, 'name' => $name, 'reason' => self::SKIP_BUSY];
                $summary['warnings'][] = ($name !== '' ? $name : $id) . ': ' . $busy;
                $summary['results'][] = [
                    'app' => $id,
                    'name' => $name,
                    'server_id' => AppStore::serverIdOf($app),
                    'status' => is_scalar($app['status'] ?? null) ? (string) $app['status'] : '',
                    'changed' => false,
                    'warning' => $busy,
                    'skipped' => true,
                    'reason' => self::SKIP_BUSY,
                ];
                continue;
            }

            try {
                $outcome = $this->reconcileOne($app, $resolver, $deployers, $summary['warnings'], $dryRun);
            } catch (\Throwable $e) {
                $summary['failed'][] = ['app' => $id, 'name' => $name, 'error' => $this->errorText($e)];
                continue;
            }

            $summary['results'][] = [
                'app' => $id,
                'name' => $name,
                'server_id' => AppStore::serverIdOf($app),
                'status' => $outcome['status'],
                'changed' => $outcome['changed'],
                'warning' => $outcome['warning'],
            ];

            if ($outcome['changed']) {
                $summary['reconciled']++;
            } else {
                $summary['unchanged']++;
            }
        }

        return $summary;
    }

    /**
     * Rekonsiliasi satu app menurut jenis server pemiliknya.
     *
     * @param array<string,mixed>              $app
     * @param array<string,DeployerInterface>  $deployers cache per-server
     * @param array<int,string>                $warnings  (by ref)
     * @return array{changed:bool,status:string,warning:string}
     */
    private function reconcileOne(
        array $app,
        ServerResolver $resolver,
        array &$deployers,
        array &$warnings,
        bool $dryRun,
    ): array {
        $server = $resolver->resolveForApp($app);
        try {
            $deployer = $this->deployerFor($server, $deployers);
        } catch (\Throwable $e) {
            // Konfigurasi server agent cacat (base_url/token/PEM) gagal sebelum
            // satu pun app disentuh — pesan tetap disanitasi per server.
            throw new RuntimeException(
                'Gagal menyiapkan koneksi ke server: ' . AgentError::sanitizeForServer($e->getMessage(), $server),
                0,
                $e
            );
        }

        if (ServerResolver::isLocal($server)) {
            return $this->reconcileLocal($app, $deployer, $dryRun);
        }

        return $this->reconcileAgent($app, $server, $deployer, $warnings, $dryRun);
    }

    /**
     * Jalur server agent: tarik proyeksi, salin **state** saja.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $server
     * @param array<int,string>   $warnings (by ref)
     * @return array{changed:bool,status:string,warning:string}
     */
    private function reconcileAgent(
        array $app,
        array $server,
        DeployerInterface $deployer,
        array &$warnings,
        bool $dryRun,
    ): array {
        if (!$deployer instanceof AgentDeployer) {
            throw new RuntimeException(
                'Server "' . (string) ($server['id'] ?? '') . '" bukan server agent — reconcile dibatalkan.'
            );
        }

        $name = trim((string) ($app['name'] ?? ''));
        $label = $name !== '' ? $name : (string) ($app['id'] ?? '');

        try {
            $doc = $deployer->appState($app);
        } catch (\Throwable $e) {
            // Fail-fast app ini: state tidak diketahui ⇒ jangan menebak & jangan
            // menimpa data. Pesan disanitasi per server (base_url/token/PEM).
            throw new RuntimeException(
                'Gagal menarik proyeksi app dari server agent: '
                . AgentError::sanitizeForServer($e->getMessage(), $server),
                0,
                $e
            );
        }

        if ($doc === []) {
            $warnings[] = $label . ': ' . self::MESSAGE_NOT_PROJECTED;

            return array_merge(
                $this->write($app, [
                    'status' => 'unknown',
                    'stage' => self::STAGE_UNRECONCILED,
                    'message' => self::MESSAGE_NOT_PROJECTED,
                    'error' => null,
                    'containers' => [],
                ], $dryRun, 'unknown'),
                ['warning' => self::MESSAGE_NOT_PROJECTED]
            );
        }

        $fields = [];
        foreach (array_merge(AgentAppProjection::EXECUTION, ClaimService::SSL_FIELDS) as $field) {
            if (array_key_exists($field, $doc)) {
                $fields[$field] = $doc[$field];
            }
        }

        // `host_ports` = metadata control plane; app hasil restore kehilangan
        // nilainya. Isi ulang dari port yang benar-benar di-publish proyeksi
        // agen — HANYA bila kosong (rencana port yang ada tidak ditimpa).
        if (!is_array($app['host_ports'] ?? null) || $app['host_ports'] === []) {
            $derived = self::hostPortsFromContainers($doc['containers'] ?? null);
            if ($derived !== []) {
                $fields['host_ports'] = $derived;
            }
        }

        $status = is_scalar($fields['status'] ?? null)
            ? (string) $fields['status']
            : (is_scalar($app['status'] ?? null) ? (string) $app['status'] : '');

        return $this->write($app, $fields, $dryRun, $status);
    }

    /**
     * Jalur server lokal: baca container project app dari Docker Engine
     * (read-only) → `containers` + `status` + `host_ports` (bila kosong).
     *
     * SSL tidak disentuh: tidak ada pembacaan cert/config di sini.
     *
     * @param array<string,mixed> $app
     * @return array{changed:bool,status:string,warning:string}
     */
    private function reconcileLocal(array $app, DeployerInterface $deployer, bool $dryRun): array
    {
        if (!$deployer instanceof LocalDeployer) {
            throw new RuntimeException('Server lokal tidak menghasilkan LocalDeployer — reconcile dibatalkan.');
        }

        $name = trim((string) ($app['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('App tanpa nama — container project tidak bisa dibaca.');
        }

        $containers = $deployer->getContainers($name);

        $status = 'stopped';
        foreach ($containers as $container) {
            if (!is_array($container)) {
                continue;
            }
            if (strtolower(trim((string) ($container['status'] ?? ''))) === 'running') {
                $status = 'running';
                break;
            }
        }

        $fields = [
            'status' => $status,
            'stage' => '',
            'message' => '',
            'error' => null,
            'containers' => $containers,
        ];

        if (!is_array($app['host_ports'] ?? null) || $app['host_ports'] === []) {
            $derived = self::hostPortsFromContainers($containers);
            if ($derived !== []) {
                $fields['host_ports'] = $derived;
            }
        }

        return $this->write($app, $fields, $dryRun, $status);
    }

    /**
     * Tulis field yang **berbeda** saja (idempoten: state yang sudah sama tidak
     * menyentuh store/`updated_at`). `dry_run` menghitung tanpa menulis.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $fields
     * @return array{changed:bool,status:string,warning:string}
     */
    private function write(array $app, array $fields, bool $dryRun, string $status): array
    {
        $diff = [];
        foreach ($fields as $field => $value) {
            if (!array_key_exists($field, $app) || !self::sameValue($app[$field], $value)) {
                $diff[$field] = $value;
            }
        }

        if ($diff === []) {
            return ['changed' => false, 'status' => $status, 'warning' => ''];
        }

        if ($dryRun) {
            return ['changed' => true, 'status' => $status, 'warning' => ''];
        }

        $id = (string) $app['id'];
        $this->apps()->update($id, static function (array &$row) use ($diff): void {
            foreach ($diff as $field => $value) {
                $row[$field] = $value;
            }
        });

        return ['changed' => true, 'status' => $status, 'warning' => ''];
    }

    /**
     * Alasan app **tidak** boleh direkonsiliasi saat ini (`null` = aman). Murni,
     * tanpa I/O; predikatnya **sama** dengan guard `MigrationPreflight::assertNotBusy()`.
     *
     * @param array<string,mixed> $app
     */
    private static function busyReason(array $app): ?string
    {
        $status = strtolower(trim((string) (is_scalar($app['status'] ?? null) ? $app['status'] : '')));
        $stage = strtolower(trim((string) (is_scalar($app['stage'] ?? null) ? $app['stage'] : '')));

        if ($status === 'deploying') {
            return 'App sedang deploying — state tidak direkonsiliasi (jalankan lagi setelah deploy selesai).';
        }
        if ($stage === 'migration') {
            return 'App sedang dimigrasikan (stage=migration) — state tidak direkonsiliasi.';
        }

        return null;
    }

    /**
     * `host_ports` dari `containers[].ports` (bentuk kanonik metadata app:
     * `{service,container,host}` + `protocol` untuk non-tcp).
     *
     * Dedupe memakai kunci penuh `service:container:host[:protocol]` — Engine
     * mengembalikan satu entri per alamat IP untuk publish dual-stack, dan
     * proyeksi agen lama bisa memuat duplikat. Urutan hasil deterministik
     * (host → container → service) supaya perbandingan idempoten stabil.
     *
     * @param mixed $containers `containers[]` dokumen app (`AppContainers` form)
     * @return array<int,array{service:string,container:int,host:int,protocol?:string}>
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
            $service = is_scalar($container['service_name'] ?? null)
                ? trim((string) $container['service_name'])
                : '';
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

                $protocol = strtolower(trim((string) (
                    is_scalar($port['protocol'] ?? null)
                        ? $port['protocol']
                        : (is_scalar($port['type'] ?? null) ? $port['type'] : '')
                )));
                if (!in_array($protocol, self::PORT_PROTOCOLS, true)) {
                    $protocol = 'tcp';
                }

                $key = $service . ':' . $containerPort . ':' . $host . ':' . $protocol;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $entry = ['service' => $service, 'container' => $containerPort, 'host' => $host];
                if ($protocol !== 'tcp') {
                    $entry['protocol'] = $protocol;
                }
                $ports[] = $entry;
            }
        }

        usort($ports, static function (array $a, array $b): int {
            return $a['host'] <=> $b['host']
                ?: $a['container'] <=> $b['container']
                ?: strcmp($a['service'], $b['service']);
        });

        return $ports;
    }

    /**
     * Perbandingan nilai state yang toleran urutan kunci (objek JSON) tetapi
     * tetap ketat pada tipe & urutan list — cukup untuk memutuskan "sudah sama".
     */
    private static function sameValue(mixed $current, mixed $incoming): bool
    {
        if ($current === $incoming) {
            return true;
        }

        $left = json_encode(self::canonical($current), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $right = json_encode(self::canonical($incoming), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $left !== false && $left === $right;
    }

    /** Urutkan kunci array asosiatif (rekursif); list dibiarkan berurutan. */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $isList = array_is_list($value);
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = self::canonical($item);
        }
        if (!$isList) {
            ksort($out);
        }

        return $out;
    }

    /**
     * Baris server sasaran; id tak dikenal / `kind` tak dikenal ⇒
     * `InvalidArgumentException` (exit 2 di CLI), tanpa efek samping.
     *
     * @return array<string,mixed>
     */
    private function server(ServerResolver $resolver, string $serverId): array
    {
        try {
            $server = $resolver->resolve($serverId);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }

        $kind = strtolower(trim((string) ($server['kind'] ?? '')));
        if ($kind !== 'local' && $kind !== 'agent') {
            throw new InvalidArgumentException(
                'Server "' . $serverId . '" punya `kind` yang tidak dikenal: "'
                . ($kind !== '' ? $kind : '-') . '" — reconcile dibatalkan.'
            );
        }

        return $server;
    }

    /**
     * Deployer server (satu cache per run: satu klien agent per server, bukan per
     * app). Dibangun lewat {@see DeployerFactory::createFor()} supaya pemilihan
     * lokal/agent & fail-fast konfigurasi agent tetap satu pintu.
     *
     * @param array<string,mixed>             $server
     * @param array<string,DeployerInterface> $deployers (by ref)
     */
    private function deployerFor(array $server, array &$deployers): DeployerInterface
    {
        $key = (string) ($server['id'] ?? '');
        if ($key === '') {
            // Registry selalu menyimpan `id`; dokumen tanpa id tidak bisa
            // dipetakan ke deployer mana pun — fail-fast, bukan menebak.
            throw new RuntimeException('Dokumen server tanpa `id` — reconcile dibatalkan.');
        }

        if (!isset($deployers[$key])) {
            $deployers[$key] = $this->deployerFactory !== null
                ? ($this->deployerFactory)($server)
                : DeployerFactory::createFor($server);
        }

        return $deployers[$key];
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

    private function apps(): AppStore
    {
        return $this->apps ?? new AppStore();
    }

    private function resolver(): ServerResolver
    {
        return new ServerResolver($this->servers ?? new ServerStore());
    }
}
