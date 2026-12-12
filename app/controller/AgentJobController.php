<?php
declare(strict_types=1);

namespace app\controller;

use app\library\Agent\AgentAppProjection;
use app\library\Agent\AgentArtifactMaterializer;
use app\library\Agent\AgentJobOpsService;
use app\library\Agent\AgentJobPresenter;
use app\library\Agent\AgentJobRequestService;
use app\library\Agent\AgentJobStore;
use app\library\Backup\BackupJobRunner;
use app\library\Deploy\DeployCanceller;
use app\library\Deploy\DeployLog;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Storage\AppStore;
use app\library\Template\TemplatePullService;
use InvalidArgumentException;
use support\Request;
use Webman\Http\Response;

/**
 * Endpoint **job async** server agent (plan §4.1/§4.3, misi F1) — dipanggil
 * control plane, bukan UI:
 *
 * ```
 * POST /jobs              {op, app:{…}, ref?, actor_id?, preserve_volumes?, artifacts:{…}, domain?}
 *                         → {code:0, job_id, op, log_offset}
 * POST /jobs              {op: template_pull|self_update, target, …}   (op tingkat server, F4 lanjutan)
 *                         → {code:0, job_id, op, log_offset}
 * GET  /jobs/{id}                                        → {code:0, job:{…}}
 * GET  /jobs/{id}/log?offset=N                           → teks log (polling)
 * GET  /apps/{id}                                        → {code:0, app:{…}} | 404
 * GET  /apps/{id}/nginx                                  → {code:0, config} (F2)
 * GET  /apps/{id}/services                               → {code:0,data:{services,detected}} (batas resource)
 * POST /nginx/check                                      → {code:0, op:'nginx_check'} (F2)
 * POST /apps/check   {app:{id, name, repo_url?}}           → {code:0, op:'app_check', available, state, message} (F1 lanjutan)
 * GET  /backups/dump?volume=…&offset=N&limit=M           → potongan berkas .sql (F4 lanjutan)
 * ```
 *
 * **Controller = mediator** (plan §4.1). Logika dipindahkan ke library
 * `app\library\Agent\` — jangan menaruh aturan baru di sini:
 *
 *  - {@see AgentJobRequestService} — validasi payload `POST /jobs`, perakitan
 *    `jobPayload`, pencatatan job, materialisasi artefak, spawn worker, dan op
 *    **tingkat server** (`template_pull`/`self_update`/`restore_archived`/`parked_*`);
 *  - {@see AgentJobOpsService} — operasi non-job: `nginx` (render/check),
 *    `apps/check`, `apps/{id}/services`, `backups/*`;
 *  - {@see AgentJobPresenter} — bentuk respons (envelope galat, rekaman publik,
 *    offset log/query, sanitasi pesan);
 *  - {@see AgentAppProjection} / {@see DeployWorkerLauncher} — proyeksi app &
 *    spawn worker detached (`cli/deploy.php`).
 *
 * Op yang didukung = mode `cli/deploy.php` (satu sumber
 * {@see DeployWorkerLauncher::MODES}) dan dilaporkan apa adanya sebagai
 * `capabilities` di `GET /version` ({@see AgentController::version()}).
 * `log_offset` pada respons = ukuran berkas log deploy app saat job dibuat
 * ({@see DeployWorkerLauncher::logPath()}) — log per-app dipakai bersama
 * antar-job (plan §12 butir 5), jadi control plane **wajib** memakainya.
 * `GET /jobs/{id}/log` melayani log deploy app yang sama lewat
 * {@see AgentJobStore::readLog()} (plafon 256 KiB/panggilan, potong baris).
 *
 * Keamanan: route ini hanya terdaftar di mode agent (dan hanya bila
 * `AGENT_TOKEN` terisi) serta sudah dibungkus `AgentAuthMiddleware` (token +
 * timestamp + nonce + signature). Respons & rekaman job **tidak pernah** memuat
 * token, PEM, atau nilai `env` (payload job diredaksi `AgentJobStore`); pesan
 * galat tidak pernah menggemakan isi payload.
 *
 * Stateless: dependensi hanya seam uji (pola `ServerController`); `null` ⇒
 * dibangun bawaan per-request sehingga tidak ada state lintas-request pada
 * worker Webman persistent. Tanpa `session()`/`request()` di konstruktor.
 */
class AgentJobController
{
    /**
     * Op yang didukung agent = mode `cli/deploy.php` (satu sumber:
     * {@see DeployWorkerLauncher::MODES}). Dipakai untuk validasi di sini **dan**
     * dilaporkan apa adanya sebagai `capabilities` di `GET /version`
     * ({@see AgentController::version()}) — jangan menyalin daftarnya.
     */
    public const OPS = DeployWorkerLauncher::MODES;

    /**
     * Field dokumen app yang boleh keluar dari agent (whitelist, bukan
     * blacklist): metadata non-rahasia + seluruh state eksekusi. `env` (nilai
     * rahasia app), `ssh_key`, token, dan PEM **tidak pernah** ikut.
     *
     * F2: field domain/SSL ditambahkan agar jalur SSL control plane bisa
     * menyalin **state eksekusi milik agent** (status/expiry sertifikat yang
     * benar-benar ada di server itu) — tetap bukan rahasia.
     */
    public const APP_FIELDS = [
        'id',
        'name',
        'server_id',
        'subdomain',
        'custom_domain',
        'custom_domains',
        'source',
        'repo_url',
        'branch',
        'compose_files',
        'limits',
        'primary_service',
        'primary_port',
        'container_prefix',
        'external_networks',
        'template',
        'status',
        'stage',
        'message',
        'error',
        'containers',
        'deploy_history',
        'ssl_status',
        'ssl_stage',
        'ssl_message',
        'ssl_error',
        'ssl_expires_at',
        'custom_ssl_status',
        'custom_ssl_stage',
        'custom_ssl_message',
        'custom_ssl_error',
        'custom_ssl_expires_at',
        'updated_at',
    ];

    /**
     * Op job yang **butuh** `domain` di payload (F2): penerbitan/pencabutan
     * sertifikat di server agent. Domain wajib supaya worker di agent tidak
     * pernah menebak-nebak domain mana yang dimaksud.
     */
    public const SSL_OPS = ['ssl_issue', 'ssl_revoke'];

    /**
     * Op **tingkat server** (F4 lanjutan): tidak terikat satu app, jadi payload
     * membawa `target` (bukan `app`) — slug template untuk `template_pull`,
     * `agent` untuk `self_update`, nama volume arsip untuk `restore_archived`,
     * dan **id entri domain parkir** untuk `parked_*`
     * ({@see DeployWorkerLauncher::SERVER_OPS}, satu sumber). Semuanya tetap op
     * job normal: dicatat di {@see AgentJobStore}, diluncurkan
     * {@see DeployWorkerLauncher}, dan log-nya dibaca `GET /jobs/{id}/log`
     * (kunci log = target).
     */
    public const SERVER_OPS = DeployWorkerLauncher::SERVER_OPS;

    /**
     * Op **domain parkir** (fase 5c) — subset {@see self::SERVER_OPS} yang
     * menulis/menghapus vhost & mengelola sertifikat domain parkir di server
     * ini ({@see DeployWorkerLauncher::PARKED_OPS}, satu sumber daftar).
     *
     * Kontrak payload-nya sempit & satu pintu di
     * {@see \app\library\Domain\ParkedJobPayload}: `target` = id entri
     * (`pd_` + 12 hex) dan metadata entri (domain/mode/redirect/HTML) — tanpa
     * path filesystem dan tanpa kredensial (agent membaca kredensial certbot
     * miliknya sendiri).
     */
    public const PARKED_OPS = DeployWorkerLauncher::PARKED_OPS;

    /**
     * Op domain parkir yang melaporkan hasil mesin (`result.expires_at` tanggal
     * kedaluwarsa sertifikat) — control plane mencatatnya ke store supaya UI
     * menampilkan tanggal sebenarnya dari server agent.
     */
    public const PARKED_RESULT_OPS = ['parked_ssl_issue'];

    /** Bentuk `target` yang boleh masuk argv/log (anti path traversal). */
    private const TARGET_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/';

    /**
     * Op tingkat server yang `target`-nya **nama volume** (bukan slug) — bentuknya
     * divalidasi aturan volume yang sama dengan jalur lokal, bukan
     * {@see self::TARGET_PATTERN} (batas panjang slug).
     */
    private const VOLUME_TARGET_OPS = ['restore_archived'];

    /** Bentuk domain yang boleh masuk payload (FQDN huruf kecil, tanpa skema/path/port). */
    private const DOMAIN_PATTERN = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/';

    /**
     * Bentuk id app yang boleh masuk payload preflight (`POST /apps/check`).
     * Pola yang sama dipakai {@see \app\library\Agent\AgentAppProjection::normalizeId()}
     * & {@see \app\library\Agent\AgentJobStore} — id dipakai sebagai nama berkas
     * (penanda direktori, rekaman job), jadi bentuknya dibatasi sebelum menyentuh
     * disk.
     */
    private const APP_ID_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/';

    /**
     * Plafon panjang `repo_url` di payload preflight. URL lebih panjang dari ini
     * bukan alamat repo yang wajar, dan nilainya hanya dipakai sebagai pembanding
     * remote (bukan path/I/O) — jadi diabaikan, bukan dijadikan alasan gagal.
     */
    private const MAX_REPO_URL_LENGTH = 2048;

    private const DOMAIN_MAX_LENGTH = 253;

    /**
     * Field payload job yang diteruskan ke rekaman job (whitelist ketat).
     *
     * Payload **tidak pernah** disalin apa adanya: hanya field di bawah yang
     * boleh masuk rekaman. Jadi kredensial (mis. `cloudflare_creds`, kunci S3,
     * passphrase restic, `MYSQL_PWD`) yang diselipkan klien tidak akan pernah
     * tersimpan di `runtime/agent-jobs/` — aturan "kredensial tidak ke
     * JSON/log/UI" ditegakkan di sini, bukan hanya mengandalkan redaksi kunci.
     *
     * F4: `volume`/`snapshot`/`trigger` (backup/restore/dump volume) ikut
     * diizinkan — semuanya nama/penanda, **bukan** kredensial: server agent
     * memakai konfigurasi & berkas kredensialnya sendiri.
     *
     * `backup_mode` (`snapshot`|`sync`) = mode retensi yang diputuskan control
     * plane untuk op `backup_run`; juga penanda, bukan kredensial.
     *
     * F4 lanjutan: `target` (slug template / `agent` / nama volume arsip),
     * `update_mode` (`update|rollback`), dan `control_plane_version` (versi
     * control plane pemanggil, dipakai gerbang kompatibilitas sisi agen) —
     * semuanya bukan kredensial. `target_name` = nama volume BARU pada
     * `restore_archived` (nama volume, bukan kredensial). Token/PEM tetap tidak
     * pernah masuk rekaman job.
     *
     * Fase 5c (domain parkir): `parked_mode`/`parked_redirect_to`/
     * `parked_redirect_code`/`parked_ssl_active`/`parked_html` — metadata entri
     * parkir yang dijalankan agent (konten halaman statis **bukan** kredensial;
     * nilainya divalidasi {@see \app\library\Domain\ParkedJobPayload} sebelum
     * dicatat).
     */
    private const PAYLOAD_FIELDS = ['ref', 'actor_id', 'preserve_volumes', 'domain', 'volume', 'snapshot', 'trigger', 'backup_mode', 'target', 'target_name', 'update_mode', 'control_plane_version', 'migration_id', 'include_files', 'include_volumes', 'include_app_dir', 'parked_mode', 'parked_redirect_to', 'parked_redirect_code', 'parked_ssl_active', 'parked_html'];

    /**
     * Op data F4 (plan §4.1): backup/restore/dump volume dijalankan di server
     * ini. Semua butuh `volume`; `restore` tambahan butuh `snapshot`.
     */
    public const DATA_OPS = ['backup_run', 'restore', 'db_dump'];

    /**
     * Op migrasi app fase 4a — app-scoped, payload sempit `migration_id` +
     * `include_files` + `include_volumes` + `include_app_dir`. Tidak butuh
     * `volume`/`snapshot` dan tidak boleh memicu materialisasi artefak compose
     * (direktori app sudah ada di server ini).
     */
    public const MIGRATION_OPS = ['migration_push', 'migration_pull'];


    /** Trigger run backup yang dikenal (selain itu → `manual`, bukan galat). */
    private const TRIGGERS = ['manual', 'schedule'];

    private ?BackupJobRunner $backup;

    private ?AgentJobStore $jobs;

    private ?DeployWorkerLauncher $launcher;

    private ?AgentAppProjection $projection;

    private ?AgentArtifactMaterializer $materializer;

    /**
     * Preflight tarik image template (seam uji; null ⇒ bawaan yang membaca
     * `deploy.templates_path` + `deploy.template_pull_run_dir` server ini).
     * Dipakai op tingkat server `template_pull` — jalur lokal `/nginx` memakai
     * kelas yang sama, jadi aturan preflight tidak digandakan.
     */
    private ?TemplatePullService $templatePull;

    /** Pembatalan job (seam uji; null ⇒ bawaan dengan proses/Engine nyata). */
    private ?DeployCanceller $canceller;

    public function __construct(
        ?AgentJobStore $jobs = null,
        ?DeployWorkerLauncher $launcher = null,
        ?AgentAppProjection $projection = null,
        ?AgentArtifactMaterializer $materializer = null,
        ?BackupJobRunner $backup = null,
        ?TemplatePullService $templatePull = null,
        ?DeployCanceller $canceller = null,
    ) {
        $this->jobs = $jobs;
        $this->launcher = $launcher;
        $this->projection = $projection;
        $this->materializer = $materializer;
        $this->backup = $backup;
        $this->templatePull = $templatePull;
        $this->canceller = $canceller;
    }

    /**
     * `POST /jobs` — terima job, proyeksikan app, materialisasi artefak,
     * luncurkan worker.
     *
     * Logika job ada di {@see AgentJobRequestService}; proyeksi app dilakukan di
     * sini karena urutannya berada **di antara** validasi payload dan pencatatan
     * job (efek samping tidak boleh berpindah urutan).
     */
    public function create(Request $request): Response
    {
        $payload = json_decode((string) $request->rawBody(), true);
        if (!is_array($payload)) {
            return $this->presenter()->error('Body request harus JSON objek yang valid.', 'invalid_json', 400);
        }

        $requests = $this->requests();
        $draft = $requests->prepare($payload);
        if ($draft instanceof Response) {
            // Op tingkat server (tanpa app): sudah dicatat & diluncurkan.
            return $draft;
        }

        // Proyeksi app — `custom_domain` (dan metadata lain) ditangani
        // `AgentAppProjection::METADATA`, bukan salinan manual di controller:
        // `projection()->upsert(` dijalankan sebelum job dicatat.
        try {
            $this->projection()->upsert($draft->app);
        } catch (InvalidArgumentException) {
            return $this->presenter()->error('Dokumen app tidak valid untuk diproyeksikan.', 'invalid_request', 400);
        } catch (\Throwable) {
            // Mis. nama app bentrok di store agent: jangan jatuhkan request
            // menjadi halaman galat HTML — API mesin selalu menjawab JSON.
            return $this->presenter()->error('Gagal memproyeksikan app di server agent.', 'projection_failed', 500);
        }

        return $requests->start($draft);
    }

    /**
     * `GET /jobs/{id}` — status job; id tak dikenal ⇒ 404.
     */
    public function show(Request $request, string $id): Response
    {
        $job = $this->jobs()->find($id);
        if ($job === null) {
            return $this->presenter()->error('Job tidak ditemukan.', 'not_found', 404);
        }

        return json(['code' => 0, 'job' => $this->presenter()->publicJob($job)]);
    }

    /**
     * `GET /jobs/{id}/log?offset=N` — potongan log (maks 256 KiB, dipotong di
     * batas baris) + `X-Rames-Offset` = offset lanjutan. Klien polling memakai
     * header itu (bukan panjang body) sebagai `offset` panggilan berikutnya.
     */
    public function log(Request $request, string $id): Response
    {
        $job = $this->jobs()->find($id);
        if ($job === null) {
            return $this->presenter()->error('Job tidak ditemukan.', 'not_found', 404);
        }

        $offset = $this->presenter()->offsetOf($request);
        $appId = is_scalar($job['app_id'] ?? null) ? trim((string) $job['app_id']) : '';

        // Log job = log deploy app (satu berkas yang ditulis worker). Store
        // pembaca diarahkan ke direktori log worker ({@see DeployWorkerLauncher::logDir()}),
        // jadi yang dibaca adalah `{appId}.log` — bukan berkas per-job.
        $text = $appId === '' ? '' : $this->logReader()->readLog($appId, $offset);
        $next = $offset + strlen($text);

        return response($text, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Rames-Offset' => (string) $next,
        ]);
    }

    /**
     * `POST /jobs/{id}/cancel` — hentikan job yang masih `pending|running`.
     *
     * Worker job di server ini adalah pemimpin sesi (`pcntl_setsid`), sehingga
     * `DeployCanceller` mematikan **grup proses** — `docker compose`/build yang
     * sedang berjalan ikut berhenti, bukan hanya ditinggal. Job yang sudah
     * `done`/`error` ditolak (409) supaya rekaman final tidak ditimpa.
     *
     * Untuk job yang terikat app, status proyeksi app juga dipulihkan
     * (`running`/`stopped`) supaya tidak tertahan `deploying` di server ini.
     * Op tingkat server (target bukan app) cukup mematikan worker.
     */
    public function cancel(Request $request, string $id): Response
    {
        $job = $this->jobs()->find($id);
        if ($job === null) {
            return $this->presenter()->error('Job tidak ditemukan.', 'not_found', 404);
        }

        $status = strtolower(trim((string) ($job['status'] ?? '')));
        if (!in_array($status, ['pending', 'running'], true)) {
            return $this->presenter()->error('Job sudah selesai dan tidak dapat dibatalkan.', 'not_running', 409);
        }

        $target = is_scalar($job['app_id'] ?? null) ? trim((string) $job['app_id']) : '';
        $pid = (int) ($job['worker_pid'] ?? 0);

        $app = null;
        if ($target !== '') {
            try {
                $app = $this->appStore()->find($target);
            } catch (\Throwable) {
                $app = null;
            }
        }

        try {
            if ($app !== null) {
                $result = $this->canceller()->cancelApp($app, null, 'control plane');
            } else {
                $terminated = $this->canceller()->terminate($target, $pid);
                $result = [
                    'killed' => $terminated['killed'],
                    'running' => $terminated['running'],
                    'warnings' => [],
                ];
            }
        } catch (\Throwable $e) {
            return $this->presenter()->error('Gagal membatalkan job: ' . $e->getMessage(), 'cancel_failed', 500);
        }

        $this->jobs()->update($id, static function (array &$record): void {
            $record['status'] = 'error';
            $record['stage'] = 'cancelled';
            $record['message'] = 'Job dibatalkan.';
            $record['error'] = 'Job dibatalkan.';
            $record['finished_at'] = date('c');
            unset($record['worker_pid']);
        });

        if ($result['running'] !== []) {
            return $this->presenter()->error(
                'Job dibatalkan, tetapi sebagian proses masih hidup (PID ' . implode(', ', $result['running']) . ').',
                'cancel_partial',
                500
            );
        }

        return json(['code' => 0, 'killed' => (int) $result['killed'], 'message' => 'Job dibatalkan.']);
    }

    /**
     * `GET /apps/{id}` — dokumen proyeksi app (whitelist {@see self::APP_FIELDS}).
     *
     * Dipakai control plane setelah job untuk menarik **state eksekusi**
     * (plan §4.3, sisi pull). App tak dikenal ⇒ 404. Rahasia app (`env`,
     * deploy key) tidak pernah ikut: field dipilih dari whitelist, bukan
     * disalin lalu dihapus.
     */
    public function showApp(Request $request, string $id): Response
    {
        try {
            $app = $this->appStore()->find(trim($id));
        } catch (\Throwable) {
            // Basis data agent tidak terbaca: API mesin selalu menjawab JSON.
            return $this->presenter()->error('Gagal membaca data app di server agent.', 'store_failed', 500);
        }

        if ($app === null) {
            return $this->presenter()->error('App tidak ditemukan.', 'not_found', 404);
        }

        return json(['code' => 0, 'app' => $this->presenter()->publicApp($app)]);
    }

    /**
     * `GET /apps/{id}/nginx` (F2) — config Nginx hasil perakitan server ini
     * (tanpa menulis apa pun) — lihat {@see AgentJobOpsService::renderNginx()}.
     */
    public function renderNginx(Request $request, string $id): Response
    {
        return $this->ops()->renderNginx($id);
    }

    /**
     * `GET /apps/{id}/services` — service + batas resource base compose server
     * ini — lihat {@see AgentJobOpsService::services()}.
     */
    public function services(Request $request, string $id): Response
    {
        return $this->ops()->services($id);
    }

    /**
     * `POST /nginx/check` (F2) — preflight direktori Nginx server ini — lihat
     * {@see AgentJobOpsService::checkNginx()}.
     */
    public function checkNginx(Request $request): Response
    {
        return $this->ops()->checkNginx();
    }

    /**
     * `POST /apps/check` — preflight ketersediaan nama app di server ini
     * (read-only, bukan job) — lihat {@see AgentJobOpsService::checkApp()}.
     */
    public function checkApp(Request $request): Response
    {
        return $this->ops()->checkApp($request);
    }

    /**
     * `GET /backups/volumes` — ringkasan volume backup server ini — lihat
     * {@see AgentJobOpsService::backupVolumes()}.
     */
    public function backupVolumes(Request $request): Response
    {
        return $this->ops()->backupVolumes();
    }

    /**
     * `GET /backups/snapshots?volume=…` — snapshot restic sebuah volume — lihat
     * {@see AgentJobOpsService::backupSnapshots()}.
     */
    public function backupSnapshots(Request $request): Response
    {
        return $this->ops()->backupSnapshots($request);
    }

    /**
     * `GET /backups/dump?volume=…&offset=N&limit=M` — unduh bertahap berkas
     * `.sql` staging server ini — lihat {@see AgentJobOpsService::backupDump()}.
     */
    public function backupDump(Request $request): Response
    {
        return $this->ops()->backupDump($request);
    }

    // ==================================================================
    // Seam (null ⇒ bawaan) & penyusun layanan per-request
    // ==================================================================

    private function jobs(): AgentJobStore
    {
        return $this->jobs ??= new AgentJobStore();
    }

    private function launcher(): DeployWorkerLauncher
    {
        return $this->launcher ??= new DeployWorkerLauncher();
    }

    private function canceller(): DeployCanceller
    {
        // Log pembatalan ditulis ke direktori log worker agent (seam `logDir`
        // launcher), bukan default `runtime/logs/deploy` — menjaga uji tidak
        // menyentuh runtime nyata saat launcher diarahkan ke temp.
        return $this->canceller ??= new DeployCanceller(
            store: new AppStore($this->projection()->path()),
            log: new DeployLog($this->launcher()->logDir())
        );
    }

    private function projection(): AgentAppProjection
    {
        return $this->projection ??= new AgentAppProjection();
    }

    private function materializer(): AgentArtifactMaterializer
    {
        return $this->materializer ??= new AgentArtifactMaterializer();
    }

    /** Pembaca log deploy (diarahkan ke direktori log worker — lihat {@see self::log()}). */
    private function logReader(): AgentJobStore
    {
        return new AgentJobStore($this->launcher()->logDir());
    }

    /** Store app milik agent (proyeksi) — path mengikuti seam yang disuntikkan. */
    private function appStore(): AppStore
    {
        return new AppStore($this->projection()->path());
    }

    /** Penyusun respons (envelope galat, rekaman publik, offset) — satu implementasi. */
    private function presenter(): AgentJobPresenter
    {
        // Whitelist `GET /apps/{id}` diteruskan dari konstanta controller supaya
        // daftar field tetap satu sumber.
        return new AgentJobPresenter($this->launcher, self::APP_FIELDS);
    }

    /** Logika pembuatan job (`POST /jobs`) — validasi, payload, spawn. */
    private function requests(): AgentJobRequestService
    {
        return new AgentJobRequestService(
            $this->jobs(),
            $this->launcher(),
            $this->materializer(),
            $this->templatePull,
            $this->presenter(),
        );
    }

    /** Operasi non-job agent (nginx/apps/backups). */
    private function ops(): AgentJobOpsService
    {
        return new AgentJobOpsService(
            $this->materializer(),
            $this->backup,
            $this->projection,
            $this->presenter(),
        );
    }
}
