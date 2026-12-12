<?php
declare(strict_types=1);

namespace app\controller;

use app\library\Agent\AgentClient;
use app\library\Agent\AgentSettingsConfig;
use app\library\Agent\TlsPinMaterializer;
use app\library\Auth\AppAccessDenied;
use app\library\Auth\ServerAccess;
use app\library\Deploy\AgentDeployer;
use app\library\Deploy\ServerResolver;
use app\library\Docker\DockerHostService;
use app\library\Relocate\ServerResticConfig;
use app\library\Server\ServerAgentUpdate;
use app\library\Server\ServerAgentUpdateStatus;
use app\library\Server\ServerConnectionProbe;
use app\library\Server\ServerDockerHostInput;
use app\library\Server\ServerDockerHostResponses;
use app\library\Server\ServerPayload;
use app\library\Server\ServerPostSaveSync;
use app\library\Server\ServerRegistration;
use app\library\Server\ServerResticAction;
use app\library\Server\ServerSyncRecorder;
use app\library\Storage\ServerStore;
use RuntimeException;
use support\Request;
use Webman\Http\Response;

/**
 * Registry server (multi-server, fase F0) — **admin-only**. Controller =
 * mediator: penjagaan hak akses, pemetaan input → library, pembentukan respons.
 *
 * Logika ada di `app\library\Server` ({@see ServerPayload}, {@see ServerRegistration},
 * {@see ServerSyncRecorder}, {@see ServerPostSaveSync}, {@see ServerConnectionProbe},
 * {@see ServerResticAction}, {@see ServerDockerHostInput}/{@see ServerDockerHostResponses},
 * {@see ServerAgentUpdate}/{@see ServerAgentUpdateStatus}); validasi tetap milik
 * {@see ServerResolver}, penyimpanan {@see ServerStore}, agent {@see AgentClient}.
 *
 * Invarian: **non-admin ⇒ 404** (bukan 403); **otorisasi SEBELUM efek samping**;
 * server lokal hanya boleh dilihat; tanpa state lintas-request; token/PEM tidak
 * pernah masuk log, flash, atau payload. Seam pengujian (`currentUser()`,
 * `flash()`, `renderView()`, `agentClient()`, `pinMaterializer()`,
 * `dockerHostService()`, `agentDeployerForServer()`, `resticSync()`,
 * `agentSettingsSync()`) tidak berubah nama/signature.
 */
class ServerController
{
    private ?ServerStore $servers;
    private ?ServerResolver $resolver;
    private ?TlsPinMaterializer $pins;

    /**
     * Dependensi opsional = **seam pengujian** (pola `CreditController`);
     * `null` ⇒ dibangun bawaan per-request (tanpa memo lintas-request).
     */
    public function __construct(
        ?ServerStore $servers = null,
        ?ServerResolver $resolver = null,
        ?TlsPinMaterializer $pins = null,
    ) {
        $this->servers = $servers;
        $this->resolver = $resolver;
        $this->pins = $pins;
    }

    /** `GET /servers` — daftar server; payload `servers` tanpa token/PEM + `has_token`. */
    public function index(Request $request): Response
    {
        if (($denied = $this->guard($request)) !== null) {
            return $denied;
        }

        return $this->renderView('server/index', [
            'servers' => array_map([$this->payload(), 'publicServer'], $this->servers()->all()),
            'localId' => ServerStore::LOCAL_ID,
            'active' => 'servers',
        ]);
    }

    /** `GET /servers/create` — form server baru (`server=null`, `errors=[]`, `isEdit=false`). */
    public function createForm(Request $request): Response
    {
        if (($denied = $this->guard($request)) !== null) {
            return $denied;
        }

        return $this->renderView('server/form', $this->payload()->formVars(null, [], false));
    }

    /** `GET /servers/{id}` — form edit server (token dikosongkan + `has_token`). */
    public function editForm(Request $request, string $id): Response
    {
        $server = $this->managedServer($request, $id, false);
        if ($server instanceof Response) {
            return $server;
        }

        return $this->renderView('server/form', $this->payload()->formVars($server, [], true));
    }

    /**
     * `POST /servers` — tambah server agent. Sukses ⇒ redirect `/servers` +
     * flash; gagal validasi ⇒ 422 JSON (AJAX) atau form dirender ulang dengan
     * `errors` + input lama (tanpa input yang hilang).
     */
    public function store(Request $request): Response
    {
        if (($denied = $this->guard($request)) !== null) {
            return $denied;
        }

        $input = $this->payload()->serverInput($request);
        $created = $this->registration()->create($input);
        if (!$created['ok']) {
            return $this->invalidForm($request, $input, false, $created['error']);
        }

        $this->flash('success', sprintf(
            'Server "%s" ditambahkan. Jalankan Test connection untuk memeriksa koneksi agent.',
            $created['name']
        ));

        return redirect('/servers');
    }

    /**
     * `POST /servers/{id}` — perbarui server (agent: semua field; lokal: hanya
     * `domain`/`notes`/`rates`, lihat {@see ServerResolver::validateLocal()}).
     * Agent settings/restic yang dikirim langsung didorong ke agent; gagal dorong
     * = peringatan, bukan kegagalan simpan.
     */
    public function update(Request $request, string $id): Response
    {
        $server = $this->managedServer($request, $id, false);
        if ($server instanceof Response) {
            return $server;
        }

        $input = $this->payload()->serverInput($request);

        if (ServerResolver::isLocal($server)) {
            $local = $this->registration()->updateLocal($server, $input);
            if (!$local['ok']) {
                return $this->rejected($request, $local['error']);
            }

            $this->flash('success', 'Server lokal diperbarui.');

            return redirect('/servers/' . ServerStore::LOCAL_ID);
        }

        $saved = $this->registration()->update($id, $server, $input);
        if (!$saved['ok']) {
            return $this->invalidForm($request, $saved['input'], true, $saved['error'], $saved['has_token']);
        }

        $warning = (new ServerPostSaveSync($this->servers(), $this->recorder()))->apply(
            $id,
            $server,
            $saved['settings'],
            $saved['restic'],
            fn (array $doc, bool $allow): array => $this->agentSettingsSync($doc, $allow),
            fn (array $doc, array $config, string $action): array => $this->resticSync($doc, $config, $action)
        );

        $this->flash('success', sprintf('Server "%s" diperbarui.', $saved['name']) . $warning);

        return redirect('/servers');
    }

    /** `POST /servers/{id}/restic/test` — terapkan konfigurasi restic lalu probe repo. */
    public function resticTest(Request $request, string $id): Response
    {
        return $this->resticAction($request, $id, 'status');
    }

    /** `POST /servers/{id}/restic/init` — terapkan konfigurasi lalu `restic init` (idempoten). */
    public function resticInit(Request $request, string $id): Response
    {
        return $this->resticAction($request, $id, 'init');
    }

    /**
     * Aksi repo restic (uji/init) server agent: keputusan & bentuk JSON di
     * {@see ServerResticAction}; seam sinkronisasi tetap milik controller.
     */
    private function resticAction(Request $request, string $id, string $action): Response
    {
        $server = $this->managedServer($request, $id);
        if ($server instanceof Response) {
            return $server;
        }

        $restic = new ServerResticAction();
        $rejected = $restic->precheck($server);
        if ($rejected !== null) {
            return json($rejected[1])->withStatus($rejected[0]);
        }

        $result = $this->resticSync($server, $restic->config($server), $action);
        $this->recorder()->recordResticSync($id, $result);

        [$status, $body] = $restic->result($result, $this->servers()->find($id)['restic'] ?? $restic->config($server));

        return json($body)->withStatus($status);
    }

    /**
     * Dorong konfigurasi restic ke agent (seam uji: tanpa jaringan nyata).
     *
     * @param array<string,mixed> $server
     * @param array<string,mixed> $config
     * @return array{ok:bool,error:string,action:string,repository:string,snapshots:?int}
     */
    protected function resticSync(array $server, array $config, string $action = 'status'): array
    {
        return ServerResticConfig::sync($server, $config, $action);
    }

    /**
     * Dorong pengaturan runtime agent (seam uji: tanpa jaringan nyata).
     *
     * @param array<string,mixed> $server
     * @return array{ok:bool,error:string}
     */
    protected function agentSettingsSync(array $server, bool $allow): array
    {
        return AgentSettingsConfig::sync($server, $allow);
    }

    /**
     * `POST /servers/{id}/delete` — hapus server. Server lokal ditolak
     * (`ServerStore::delete()` melempar); berkas pin TLS yatim ikut dibersihkan.
     */
    public function delete(Request $request, string $id): Response
    {
        $server = $this->managedServer($request, $id, false);
        if ($server instanceof Response) {
            return $server;
        }

        try {
            $this->servers()->delete($id);
        } catch (RuntimeException $e) {
            return $this->rejected($request, $e->getMessage(), '/servers');
        }

        $pruned = $this->pinMaterializer()->prune(array_column($this->servers()->all(), 'id'));

        $this->flash('success', sprintf(
            'Server "%s" dihapus%s',
            (string) ($server['name'] ?? $id),
            $pruned > 0 ? '; berkas pin TLS-nya ikut dibersihkan.' : '.'
        ));

        return redirect('/servers');
    }

    /**
     * `POST /servers/{id}/test` — uji koneksi ke agent (JSON). Urutan, sanitasi
     * pesan, & bentuk respons: {@see ServerConnectionProbe}; klien agent dari
     * seam `agentClient()`, hasil observasi dicatat lewat recorder.
     */
    public function testConnection(Request $request, string $id): Response
    {
        $server = $this->managedServer($request, $id);
        if ($server instanceof Response) {
            return $server;
        }

        [$status, $body] = (new ServerConnectionProbe($this->payload(), $this->recorder()))->check(
            $server,
            $id,
            fn (array $candidate): AgentClient => $this->agentClient($candidate)
        );

        return json($body)->withStatus($status);
    }

    /**
     * `POST /servers/{id}/agent-update` — perbarui **agen** di server itu
     * (JSON, admin-only ⇒ 404). Penjagaan fail-fast (baris lokal, `mode`, gerbang
     * versi/kapabilitas `self_update`) & kontrak respons: {@see ServerAgentUpdate};
     * deployer dari seam `agentDeployerForServer()`.
     */
    public function agentUpdate(Request $request, string $id): Response
    {
        $server = $this->managedServer($request, $id);
        if ($server instanceof Response) {
            return $server;
        }

        [$status, $body] = (new ServerAgentUpdate())->start(
            $server,
            $id,
            $request->post('mode', 'update'),
            fn (array $candidate): ?AgentDeployer => $this->agentDeployerForServer($candidate)
        );

        return json($body)->withStatus($status);
    }

    /**
     * `GET /servers/{id}/agent-update/status?job=<jobId>[&offset=N]` — status job
     * **update agen** (JSON, admin-only ⇒ 404). Kontrak lengkap (200
     * `{code:0,data:…}`, 200 `unreachable` untuk galat transien, 400 untuk
     * input/galat deterministik) & sanitasi pesan: {@see ServerAgentUpdateStatus}.
     */
    public function agentUpdateStatus(Request $request, string $id): Response
    {
        $server = $this->managedServer($request, $id);
        if ($server instanceof Response) {
            return $server;
        }

        [$status, $body] = (new ServerAgentUpdateStatus())->handle(
            $server,
            $request->get('job', ''),
            $request->get('offset', '0'),
            fn (array $candidate): ?AgentDeployer => $this->agentDeployerForServer($candidate)
        );

        return json($body)->withStatus($status);
    }

    /**
     * `GET /servers/{id}/docker-host` — laporan pemeliharaan host Docker
     * `{code:0,data:{server_id,is_agent,report,status,pool_default}}` (JSON,
     * admin-only ⇒ 404). Server tak terjangkau **bukan** 4xx: laporan membawa
     * `error` tersanitasi.
     */
    public function dockerHost(Request $request, string $id): Response
    {
        $server = $this->managedServer($request, $id);
        if ($server instanceof Response) {
            return $server;
        }

        return json((new ServerDockerHostResponses())->report($this->dockerHostService($server), $id));
    }

    /**
     * `POST /servers/{id}/docker-host/prune` — hapus network compose yatim
     * (JSON, admin-only; CSRF global). Body `names` array (`names[]`) atau string
     * dipisah koma; maks 200 entri berpola nama network Docker, satu entri tidak
     * sah menolak seluruh permintaan. Kontrak: **200** `{code:0,data:{ok,removed,
     * skipped,error}}`; **400** `{code:400,msg,data}` bila `ok=false`.
     */
    public function dockerHostPrune(Request $request, string $id): Response
    {
        $server = $this->managedServer($request, $id);
        if ($server instanceof Response) {
            return $server;
        }

        $names = (new ServerDockerHostInput())->dockerHostPruneNames($request);
        if (is_string($names)) {
            return json(['code' => 400, 'msg' => $names])->withStatus(400);
        }

        [$status, $body] = (new ServerDockerHostResponses())->prune($this->dockerHostService($server)->prune($names));

        return json($body)->withStatus($status);
    }

    /**
     * `POST /servers/{id}/docker-host/pool` — perbesar pool alamat Docker memakai
     * config **server**. Klien hanya mengirim `confirm=RESTART` (tidak di-`trim`;
     * nilai pool tidak diterima dari body). Kontrak: **200**
     * `{code:0,data:{queued,operation_id},msg}`; **400** `{code:400,msg}`.
     */
    public function dockerHostPool(Request $request, string $id): Response
    {
        $server = $this->managedServer($request, $id);
        if ($server instanceof Response) {
            return $server;
        }

        $rawConfirm = (new ServerDockerHostInput())->dockerHostPayload($request)['confirm'] ?? null;
        $confirm = is_scalar($rawConfirm) ? (string) $rawConfirm : '';
        if ($confirm !== 'RESTART') {
            return json(['code' => 400, 'msg' => 'Konfirmasi wajib bernilai "RESTART".'])->withStatus(400);
        }

        [$status, $body] = (new ServerDockerHostResponses())->pool(
            $this->dockerHostService($server)->expand(),
            (string) ($server['name'] ?? $id)
        );

        return json($body)->withStatus($status);
    }

    /**
     * `GET /servers/{id}/docker-host/status` — status operasi pool terakhir
     * (JSON, admin-only ⇒ 404). Agent tak terjangkau dijawab **200**
     * `state=unreachable` (restart Docker memutus transport sesaat ⇒ UI polling);
     * status `failed` yang sah tetap membawa `error` aslinya.
     */
    public function dockerHostStatus(Request $request, string $id): Response
    {
        $server = $this->managedServer($request, $id);
        if ($server instanceof Response) {
            return $server;
        }

        return json((new ServerDockerHostResponses())->status($this->dockerHostService($server)));
    }

    /** `GET /api/servers` — daftar server untuk JS (JSON): `{code:0,data:[…]}` tanpa rahasia. */
    public function apiIndex(Request $request): Response
    {
        if (($denied = $this->guard($request)) !== null) {
            return $denied;
        }

        return json([
            'code' => 0,
            'data' => array_map([$this->payload(), 'publicServer'], $this->servers()->all()),
        ]);
    }

    // ==================================================================
    // Respons
    // ==================================================================

    /**
     * Penjagaan hak akses: **non-admin ⇒ 404** (bukan 403). `null` = boleh lanjut.
     */
    private function guard(Request $request): ?Response
    {
        try {
            ServerAccess::requireManageServers($this->currentUser());
        } catch (AppAccessDenied $e) {
            return $e->render($request) ?? response('', 404)->withStatus(404);
        }

        return null;
    }

    /**
     * Server yang boleh dikelola aksi ini (**otorisasi dulu, baru baca store**):
     * `Response` = 404 siap kirim, `array` = dokumen server. `$jsonNotFound`
     * memilih bentuk 404 JSON untuk API/JS.
     *
     * @return array<string,mixed>|Response
     */
    private function managedServer(Request $request, string $id, bool $jsonNotFound = true): array|Response
    {
        if (($denied = $this->guard($request)) !== null) {
            return $denied;
        }

        $server = $this->servers()->find($id);

        return $server ?? ($jsonNotFound
            ? json(['code' => 1, 'error' => 'Server tidak ditemukan.'])->withStatus(404)
            : $this->notFound($request));
    }

    /**
     * Form gagal validasi: JSON 422 untuk pemanggil AJAX, selain itu render ulang
     * form dengan pesan galat + input lama.
     *
     * @param array<string,mixed> $input
     */
    private function invalidForm(
        Request $request,
        array $input,
        bool $isEdit,
        string $message,
        ?bool $hasToken = null,
    ): Response {
        if ($request->expectsJson()) {
            return json(['code' => 1, 'error' => $message])->withStatus(422);
        }

        return $this->renderView('server/form', $this->payload()->formVars($input, [$message], $isEdit, $hasToken));
    }

    /**
     * Aksi yang sah secara hak akses tetapi tidak boleh dilakukan: flash error +
     * redirect (JSON 422 untuk AJAX). Tidak ada efek samping.
     */
    private function rejected(Request $request, string $message, ?string $redirectTo = null): Response
    {
        if ($request->expectsJson()) {
            return json(['code' => 1, 'error' => $message])->withStatus(422);
        }

        $this->flash('error', $message);

        return redirect($redirectTo ?? ('/servers/' . ServerStore::LOCAL_ID));
    }

    private function notFound(Request $request): Response
    {
        if ($request->expectsJson()) {
            return json(['code' => 1, 'error' => 'Server tidak ditemukan.'])->withStatus(404);
        }

        return response('', 404)->withStatus(404);
    }

    // ==================================================================
    // Seam uji & dependensi per-request
    // ==================================================================

    /** User yang sedang login (seam; default membaca session). */
    protected function currentUser(): ?array
    {
        return current_user();
    }

    /** Set flash message (seam; default memakai session). */
    protected function flash(string $type, string $message): void
    {
        flash_set($type, $message);
    }

    /**
     * Render view (seam uji: `view()` butuh konteks HTTP).
     *
     * @param array<string,mixed> $vars
     */
    protected function renderView(string $template, array $vars): Response
    {
        return view($template, $vars);
    }

    /** Klien agent (seam pengujian: handler Guzzle tiruan + cert di path temp). */
    protected function agentClient(array $server): AgentClient
    {
        return new AgentClient($server, null, AgentClient::DEFAULT_TIMEOUT, $this->pinMaterializer());
    }

    /**
     * Dispatcher pemeliharaan host Docker untuk satu dokumen server (seam uji).
     * Jalur lokal tidak menyentuh agent sama sekali.
     *
     * @param array<string,mixed> $server
     */
    protected function dockerHostService(array $server): DockerHostService
    {
        return new DockerHostService(
            $server,
            null,
            ServerResolver::isLocal($server) ? null : $this->agentClient($server)
        );
    }

    /**
     * Deployer agent untuk satu dokumen server (seam uji; pola sama dengan
     * `BackupControllerBase::agentDeployerForServer()`). `null` = server lokal.
     *
     * @param array<string,mixed> $server
     */
    protected function agentDeployerForServer(array $server): ?AgentDeployer
    {
        if (ServerResolver::isLocal($server)) {
            return null;
        }

        return AgentDeployer::forServer($server, $this->agentClient($server));
    }

    /** Materializer sertifikat pin (seam pengujian: direktori temp). */
    protected function pinMaterializer(): TlsPinMaterializer
    {
        return $this->pins ?? new TlsPinMaterializer();
    }

    private function servers(): ServerStore
    {
        return $this->servers ?? new ServerStore();
    }

    private function resolver(): ServerResolver
    {
        return $this->resolver ?? new ServerResolver($this->servers());
    }

    private function payload(): ServerPayload
    {
        return new ServerPayload($this->servers());
    }

    private function recorder(): ServerSyncRecorder
    {
        return new ServerSyncRecorder($this->servers(), $this->payload());
    }

    private function registration(): ServerRegistration
    {
        return new ServerRegistration($this->servers(), $this->resolver(), $this->payload());
    }
}
