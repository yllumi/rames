<?php
declare(strict_types=1);

namespace app\library\Agent;

use app\library\Backup\BackupJobRunner;
use app\library\Backup\DumpStaging;
use app\library\Backup\VolumeStateGuard;
use app\library\Deploy\DeployerFactory;
use app\library\Deploy\ResourceLimits;
use app\library\Storage\AppStore;
use RuntimeException;
use support\Request;
use Webman\Http\Response;

/**
 * Operasi agent yang **bukan job** (read-only / preflight) — dipindahkan dari
 * `AgentJobController` supaya controller hanya mediator:
 *
 *  - `checkNginx()` / `checkApp()` — preflight prasyarat server agent
 *    (`POST /nginx/check`, `POST /apps/check`);
 *  - `renderNginx()` — config Nginx hasil perakitan server ini
 *    (`GET /apps/{id}/nginx`, tanpa menulis apa pun);
 *  - `services()` — daftar service + batas resource dari base compose server
 *    ini (`GET /apps/{id}/services`);
 *  - `backupVolumes()` / `backupSnapshots()` / `backupDump()` — bacaan
 *    backup/restic milik server ini (`GET /backups/*`).
 *
 * Semua memakai library yang sama dengan jalur lokal (tidak ada logika
 * ganda) dan tidak pernah menggemakan path host/kredensial. Stateless.
 */
final class AgentJobOpsService
{
    /** Selaras `AgentJobController::APP_ID_PATTERN`. */
    private const APP_ID_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/';

    /** Selaras `AgentJobController::MAX_REPO_URL_LENGTH`. */
    private const MAX_REPO_URL_LENGTH = 2048;

    /**
     * @param AgentJobPresenter          $presenter  penyusun respons & sanitasi pesan
     * @param BackupJobRunner|null       $backup     eksekutor backup server ini; null ⇒ bawaan
     * @param AgentAppProjection|null    $projection proyeksi app agent (sumber path `AppStore`); null ⇒ bawaan
     */
    public function __construct(
        private AgentArtifactMaterializer $materializer,
        private ?BackupJobRunner $backup,
        private ?AgentAppProjection $projection,
        private AgentJobPresenter $presenter,
    ) {
    }

    /**
     * `GET /apps/{id}/nginx` (F2) — config Nginx app **sebagaimana dirakit di
     * server ini** (library yang sama dengan worker deploy: `LocalDeployer` ⇒
     * `NginxConfigGenerator`), tanpa menulis apa pun ke disk.
     *
     * Perakitan di agent membuat path webroot/letsencrypt & domain efektif yang
     * dipakai adalah milik server ini (bukan control plane). App tak dikenal ⇒
     * 404; app tanpa vhost (tidak mem-publish port host) ⇒ 409 dengan pesan apa
     * adanya dari library.
     */
    public function renderNginx(string $id): Response
    {
        try {
            $app = $this->appStore()->find(trim($id));
        } catch (\Throwable) {
            return $this->presenter->error('Gagal membaca data app di server agent.', 'store_failed', 500);
        }

        if ($app === null) {
            return $this->presenter->error('App tidak ditemukan.', 'not_found', 404);
        }

        try {
            $config = DeployerFactory::createForApp($app)->renderNginxConfig($app);
        } catch (\Throwable $e) {
            return $this->presenter->error(
                $this->presenter->sanitizeMessage($e->getMessage()),
                'render_failed',
                409
            );
        }

        return json(['code' => 0, 'op' => 'nginx_render', 'config' => $config]);
    }

    /**
     * `GET /apps/{id}/services` — nama service + batas CPU/memori yang sudah
     * tertulis di **base compose server ini**.
     *
     * Dipakai control plane untuk form "Batas resource" app yang artefaknya
     * hanya ada di server agent (control plane tidak punya salinan compose).
     * Read-only: tidak menulis apa pun, tanpa secret — hanya nama service dan
     * angka `cpus`/`memory_mb`.
     *
     * App tak dikenal ⇒ 404 envelope (agent lama yang belum punya endpoint ini
     * juga menjawab 404 ⇒ control plane menampilkan "perbarui agent"). Galat
     * **membaca** compose (checkout belum ada / base rusak) bukan kegagalan
     * server: dijawab 200 dengan `services: []` + `error` supaya UI menampilkan
     * peringatan, bukan halaman galat. Bila hanya **prefill** (`detect()`) yang
     * gagal, daftar service tetap dikirim (`detected: []` + `error`) sehingga
     * simpan batas tetap bisa dilakukan.
     *
     * Pesan galat tidak pernah memuat path host: path direktori app direlatifkan
     * (`apps/<name>`) dan sisa path absolut diganti pesan generik
     * ({@see self::servicesErrorMessage()}).
     */
    public function services(string $id): Response
    {
        try {
            $app = $this->appStore()->find(trim($id));
        } catch (\Throwable) {
            return $this->presenter->error('Gagal membaca data app di server agent.', 'store_failed', 500);
        }

        if ($app === null) {
            return $this->presenter->error('App tidak ditemukan.', 'not_found', 404);
        }

        $name = trim((string) ($app['name'] ?? ''));
        if ($name === '') {
            return $this->presenter->error('App tidak memiliki nama yang sah di server agent.', 'invalid_app', 500);
        }

        // Nama direktori divalidasi library yang sama dengan materialisasi
        // artefak (anti path traversal) — bukan sekadar `trim()`, karena nilai di
        // store bisa saja berasal dari payload job yang sudah usang.
        try {
            $dirName = AgentArtifactMaterializer::appDirName(['name' => $name]);
        } catch (RuntimeException) {
            return $this->presenter->error('App tidak memiliki nama yang sah di server agent.', 'invalid_app', 500);
        }

        $dir = (string) config('deploy.apps_path') . '/' . $dirName;
        $files = array_values(array_filter(
            array_map('strval', (array) ($app['compose_files'] ?? ['docker-compose.yml'])),
            static fn (string $file): bool => trim($file) !== ''
        ));
        if ($files === []) {
            $files = ['docker-compose.yml'];
        }

        try {
            $services = ResourceLimits::services($dir, $files);
        } catch (\Throwable $e) {
            return json(['code' => 0, 'data' => [
                'services' => [],
                'detected' => [],
                'error' => $this->servicesErrorMessage($e->getMessage(), $dir, $dirName),
            ]]);
        }

        // Prefill (nilai base compose) dihitung **terpisah**: daftar service yang
        // sudah terbaca tetap dikirim walau base compose sendiri tidak konsisten
        // untuk `detect()` (mis. nilai legacy/modern berbeda). Tanpa pemisahan
        // ini, form menampilkan "Daftar service tidak tersedia" dan **menolak
        // simpan** padahal daftar service valid — paritas dengan jalur lokal
        // (`AppArtifactControllerBase::limitsContext()`).
        $repo = [];
        $error = null;
        try {
            $detected = ResourceLimits::detect($dir, $files);
            foreach ($services as $service) {
                $repo[$service] = [
                    'cpus' => $detected[$service]['cpus'] ?? null,
                    'memory_mb' => $detected[$service]['memory_mb'] ?? null,
                ];
            }
        } catch (\Throwable $e) {
            $repo = [];
            $error = $this->servicesErrorMessage($e->getMessage(), $dir, $dirName);
        }

        $data = ['services' => $services, 'detected' => $repo];
        if ($error !== null) {
            $data['error'] = $error;
        }

        return json(['code' => 0, 'data' => $data]);
    }

    /**
     * `POST /nginx/check` (F2) — preflight prasyarat direktori Nginx server ini
     * (`NginxConfigGenerator::ensureWritable()` lewat deployer lokal), dipakai
     * `AgentDeployer::ensureWritable()`.
     *
     * Bukan job karena tidak ada app di kontrak `DeployerInterface::ensureWritable()`
     * dan operasinya read-only (≤30 s). Yang dikembalikan hanya status —
     * tidak ada path sensitif yang digemakan.
     */
    public function checkNginx(): Response
    {
        try {
            DeployerFactory::create()->ensureWritable();
        } catch (\Throwable $e) {
            return $this->presenter->error(
                $this->presenter->sanitizeMessage($e->getMessage()),
                'nginx_unwritable',
                500
            );
        }

        return json(['code' => 0, 'op' => 'nginx_check', 'ok' => true]);
    }

    /**
     * `POST /apps/check` (F1 lanjutan) — preflight **ketersediaan nama app**:
     * apakah direktori artefak `apps/<name>` di server ini bisa dipakai app yang
     * akan dibuat, dipakai `AgentDeployer::assertAppTargetAvailable()` dari
     * `CreateDeployController::createAndDeploy()` **sebelum** record app ditulis.
     *
     * Bukan job, dan memang tidak boleh jadi job: tidak ada proyeksi app
     * (app-nya belum ada di control plane), tidak ada worker untuk di-spawn, dan
     * tidak ada rekaman job yang perlu — endpoint ini **read-only** dan selesai
     * dalam satu pembacaan direktori ({@see AgentArtifactMaterializer::appDirState()}).
     * Menjadikannya job justru salah: control plane butuh jawabannya sebelum
     * membuat efek samping apa pun, bukan setelah.
     *
     * Payload sempit: `{app:{id,name}}` plus `repo_url` **opsional** (hanya bila
     * app ini app repo) — `name` dipakai menghitung direktori, `id` dipakai
     * membandingkan penanda kepemilikan, dan `repo_url` dipakai membandingkan
     * remote checkout yang sudah ada di server ini (metadata non-rahasia;
     * `env`/deploy key/token **tidak pernah** diminta maupun digemakan). Pesan
     * galat tidak pernah menggemakan isi payload (aturan yang sama dengan
     * `create()`), dan kegagalan tak terduga tetap dijawab JSON (bukan halaman HTML).
     */
    public function checkApp(Request $request): Response
    {
        $payload = json_decode((string) $request->rawBody(), true);
        if (!is_array($payload)) {
            return $this->presenter->error('Body request harus JSON objek yang valid.', 'invalid_json', 400);
        }

        $app = $payload['app'] ?? null;
        $appId = is_array($app) && is_scalar($app['id'] ?? null) ? trim((string) $app['id']) : '';
        $appName = is_array($app) && is_scalar($app['name'] ?? null) ? trim((string) $app['name']) : '';
        if (preg_match(self::APP_ID_PATTERN, $appId) !== 1 || $appName === '') {
            // Pesan sengaja tidak menggemakan nilai id/name yang dikirim klien.
            return $this->presenter->error('`app.id` dan `app.name` wajib diisi dengan bentuk yang sah.', 'invalid_request', 400);
        }

        // `repo_url` hanya dipakai library sebagai pembanding remote (read-only),
        // bukan I/O: nilai absurd diabaikan (bukan alasan menggagalkan create).
        $repoUrl = is_array($app) && is_scalar($app['repo_url'] ?? null) ? trim((string) $app['repo_url']) : '';
        if (strlen($repoUrl) > self::MAX_REPO_URL_LENGTH) {
            $repoUrl = '';
        }

        // Bentuk nama diperiksa lebih dulu (tanpa I/O): nama tak sah adalah
        // kesalahan pemanggil ⇒ 400, sedangkan kegagalan pembacaan direktori
        // (izin, config path) adalah kegagalan sisi agent ⇒ 500.
        try {
            AgentArtifactMaterializer::appDirName(['name' => $appName]);
        } catch (RuntimeException) {
            return $this->presenter->error('`app.name` tidak sah sebagai nama direktori di server ini.', 'invalid_request', 400);
        }

        $probe = ['id' => $appId, 'name' => $appName];
        if ($repoUrl !== '') {
            $probe['repo_url'] = $repoUrl;
        }

        try {
            $state = $this->materializer->appDirState($probe);
        } catch (\Throwable $e) {
            return $this->presenter->error(
                $this->presenter->sanitizeMessage($e->getMessage()),
                'app_check_failed',
                500
            );
        }

        return json([
            'code' => 0,
            'op' => 'app_check',
            'available' => $state['available'],
            'state' => $state['state'],
            'message' => $state['message'],
        ]);
    }

    /**
     * `GET /backups/volumes` (F4) — baris ringkasan volume backup **server ini**
     * (target + strategi + state container + jumlah snapshot), dibaca dari daemon
     * & repo restic server ini (`BackupJobRunner::volumeRows()` ⇒ library yang
     * sama dengan jalur lokal).
     *
     * Control plane memakainya untuk menampilkan volume yang hidup di server
     * agent tanpa menyentuh Engine control plane. Bacaan murni: **tanpa** menulis
     * cache/registry (riwayat & seleksi adalah milik control plane, plan §4.3) dan
     * **tanpa** kredensial di respons (baris hanya metadata volume).
     */
    public function backupVolumes(): Response
    {
        try {
            $rows = $this->backupRunner()->volumeRows();
        } catch (\Throwable $e) {
            return $this->presenter->error(
                $this->presenter->sanitizeMessage($e->getMessage()),
                'backup_list_failed',
                500
            );
        }

        return json(['code' => 0, 'op' => 'backup_volumes', 'data' => [
            'volumes' => $rows,
            'status' => new \stdClass(),
        ]]);
    }

    /**
     * `GET /backups/snapshots?volume=…` (F4) — daftar snapshot restic sebuah
     * volume **di server ini** (repo restic & kredensial milik server ini).
     *
     * Nama volume divalidasi lebih dulu (`VolumeStateGuard`) — nama dari klien
     * tidak pernah dipercaya. Volume tanpa snapshot ⇒ daftar kosong (bukan galat).
     */
    public function backupSnapshots(Request $request): Response
    {
        $volume = trim((string) $request->get('volume', ''));
        try {
            VolumeStateGuard::assertVolumeName($volume);
        } catch (\Throwable) {
            return $this->presenter->error('Nama volume tidak valid.', 'invalid_request', 400);
        }

        try {
            $snapshots = $this->backupRunner()->snapshotsFor($volume);
        } catch (\Throwable $e) {
            return $this->presenter->error(
                $this->presenter->sanitizeMessage($e->getMessage()),
                'backup_snapshots_failed',
                500
            );
        }

        return json(['code' => 0, 'op' => 'backup_snapshots', 'data' => [
            'volume' => $volume,
            'snapshots' => $snapshots,
        ]]);
    }

    /**
     * `GET /backups/dump?volume=…&offset=N&limit=M` (F4 lanjutan) — unduh
     * **bertahap** berkas `.sql` hasil `db_dump` terakhir sebuah volume **di
     * server ini** (staging server ini).
     *
     * Bentuk respons **bukan JSON**: body = potongan berkas apa adanya (dibatasi
     * `limit`, plafon `DumpStaging::MAX_READ_BYTES`) dengan header
     * `X-Rames-File`/`X-Rames-Offset`/`X-Rames-Size`/`X-Rames-Eof` — kontrolnya
     * offset, jadi control plane dapat meneruskan isi berkas ke pengguna tanpa
     * satu respons raksasa (≤30 s per panggilan HTTP, aturan repo).
     *
     * Otorisasi sudah ditegakkan control plane (`BackupAccess`) sebelum
     * memanggil; nama volume dari klien tetap divalidasi di sini
     * (`VolumeStateGuard`) dan berkas selalu di-resolve dari staging server ini
     * (bukan path dari klien).
     */
    public function backupDump(Request $request): Response
    {
        $volume = trim((string) $request->get('volume', ''));
        try {
            VolumeStateGuard::assertVolumeName($volume);
        } catch (\Throwable) {
            return $this->presenter->error('Nama volume tidak valid.', 'invalid_request', 400);
        }

        if (self::queryTruthy($request, 'stream')) {
            try {
                $file = $this->backupRunner()->dumpFile($volume);
            } catch (\Throwable $e) {
                // Belum ada dump/berkas tidak sah ⇒ 404 (bukan 500): control
                // plane membedakan "belum pernah dump" dari "dump gagal dibaca".
                return $this->presenter->error(
                    $this->presenter->sanitizeMessage($e->getMessage()),
                    'backup_dump_failed',
                    404
                );
            }

            $path = (string) ($file['path'] ?? '');
            if ($path === '' || !is_file($path)) {
                return $this->presenter->error(
                    'Berkas dump tidak ditemukan di server ini.',
                    'backup_dump_failed',
                    404
                );
            }

            $name = (string) ($file['name'] ?? '');
            if ($name === '') {
                $name = basename($path);
            }
            $size = (int) (@filesize($path) ?: (int) ($file['bytes'] ?? 0));

            // `response()->download()` → `Response::withFile()`: Workerman
            // mengalirkan berkas dari disk (sendfile/chunked), bukan dibaca ke
            // string PHP. Header X-Rames-* menandai ini respons file utuh agar
            // control plane lama tidak menyervernya sebagai potongan chunk.
            $response = response()->download($path, $name);
            $response->header('Content-Type', 'application/sql; charset=utf-8');
            $response->header('Cache-Control', 'no-store');
            $response->header('X-Rames-File', $name);
            $response->header('X-Rames-Size', (string) $size);
            $response->header('X-Rames-Stream', 'file');
            $response->header('X-Rames-Eof', 'true');
            $response->header('X-Content-Type-Options', 'nosniff');

            return $response;
        }

        $offset = max(0, $this->presenter->intQuery($request, 'offset'));
        $limit = $this->presenter->intQuery($request, 'limit', DumpStaging::MAX_READ_BYTES);
        $limit = max(1, min($limit, DumpStaging::MAX_READ_BYTES));

        try {
            $chunk = $this->backupRunner()->dumpChunk($volume, $offset, $limit);
        } catch (\Throwable $e) {
            // Belum ada dump untuk volume itu ⇒ 404 (bukan 500): control plane
            // membedakan "belum pernah dump" dari "dump gagal dibaca".
            return $this->presenter->error(
                $this->presenter->sanitizeMessage($e->getMessage()),
                'backup_dump_failed',
                404
            );
        }

        $next = (int) $chunk['offset'] + strlen((string) $chunk['data']);

        return response((string) $chunk['data'], 200, [
            'Content-Type' => 'application/sql; charset=utf-8',
            'X-Rames-File' => (string) $chunk['name'],
            'X-Rames-Offset' => (string) $next,
            'X-Rames-Size' => (string) $chunk['size'],
            'X-Rames-Eof' => $chunk['eof'] ? 'true' : 'false',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Pesan galat endpoint `services` yang **bebas path host**: runtime compose
     * menyertakan path absolut direktori app agent (`Base compose tidak ditemukan:
     * /srv/rames/apps/demo/docker-compose.yml`). Endpoint agent tidak pernah
     * mengirim path host mana pun, jadi path direktori app diganti bentuk relatif
     * (`apps/<name>`) dan — bila masih ada path absolut — pesan diganti generik.
     *
     * `sanitizeMessage()` tetap dipakai (trim + potong) untuk sisanya.
     */
    private function servicesErrorMessage(string $message, string $dir, string $name): string
    {
        $message = str_replace($dir, 'apps/' . $name, $message);
        $message = $this->presenter->sanitizeMessage($message);

        // Sisa path absolut (host agent): jangan pernah diteruskan ke control
        // plane/UI — ganti pesan generik yang tetap informatif.
        if (preg_match('~(?<![\w.:-])/(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+~', $message) === 1) {
            return 'Base compose app tidak ditemukan di server agent';
        }

        return $message;
    }

    /** Store app milik agent (proyeksi) — path mengikuti seam yang disuntikkan. */
    private function appStore(): AppStore
    {
        return new AppStore($this->projection()->path());
    }

    /** Eksekutor backup/restore/dump server ini (seam uji; null ⇒ bawaan). */
    private function backupRunner(): BackupJobRunner
    {
        return $this->backup ?? new BackupJobRunner();
    }

    /** Proyeksi app agent (seam uji; null ⇒ bawaan). */
    private function projection(): AgentAppProjection
    {
        return $this->projection ?? new AgentAppProjection();
    }

    /** Query boolean longgar untuk mode streaming (`1`/`true`/`yes`/`on`). */
    private static function queryTruthy(Request $request, string $key): bool
    {
        $raw = $request->get($key);
        if (is_bool($raw)) {
            return $raw;
        }
        if (!is_scalar($raw)) {
            return false;
        }

        return in_array(strtolower(trim((string) $raw)), ['1', 'true', 'yes', 'on'], true);
    }
}
