<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Docker\AppContainers;
use app\library\Docker\AppPorts;
use app\library\Docker\DockerClient;
use app\library\Docker\DockerComposeRunner;
use app\library\Domain\AppDomains;
use app\library\Git\GitService;
use app\library\Nginx\NginxConfigGenerator;
use app\library\Nginx\NginxRoutes;
use app\library\Nginx\NginxUploadLimit;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Implementasi deployer lokal: eksekusi docker compose di mesin yang sama.
 *
 * App tanpa host port terpublish (mis. server database yang tidak di-publish ke
 * host) tidak di-proxy ke domain: prasyarat tulis Nginx dan penulisan vhost
 * dilewati, deploy tetap sukses (SPECS §7.2).
 */
class LocalDeployer implements DeployerInterface
{
    public function __construct(
        private readonly DockerComposeRunner $compose,
        private readonly DockerClient $dockerClient,
        private readonly NginxConfigGenerator $nginx,
        private readonly string $appsPath,
        private readonly EnvManager $env,
        private readonly NetworkManager $network,
    ) {
    }

    public function deploy(array $app, callable $logger): array
    {
        // App impor dikelola di terminal proyek aslinya: Rames tidak boleh
        // menjalankan compose (lihat ImportedApp).
        ImportedApp::assertManageable($app, 'Deploy');

        $project = $app['name'];
        $dir = $this->appDir($app);
        $files = $this->resolveComposeFiles($app, $dir);

        // fail-fast: cek prasyarat tulis Nginx SEBELUM build yang lama — hanya
        // untuk app yang port-nya akan di-proxy ke domain (lihat method).
        $this->ensureNginxPrecondition($app, $dir, $files);

        // Sinkronkan managed env file + override env + external networks lalu
        // HITUNG ULANG daftar file (override generated yang baru ditulis wajib
        // ikut terkirim ke `docker compose -f …`).
        $files = $this->syncManagedOverrides($app, $dir, $files);

        $logger('build', 'Menjalankan docker compose up -d --build ...');
        $this->upCompose($project, $app, $dir, $files, true, $logger);

        $logger('collect', 'Mengumpulkan info container ...');
        $app['containers'] = $this->getContainers($project);

        $this->writeNginxConfigStep($app, $logger);

        $app['status'] = 'running';
        $logger('done', 'Deploy selesai.');
        // App mode compose tidak punya commit Git — checkpoint diisi string kosong.
        $sha = ComposeSource::isCompose($app) ? '' : (new GitService())->revParse($dir);
        $app = $this->recordHistory($app, $sha, 'deploy', 'success');
        return $app;
    }

    public function rebuild(array $app, callable $logger): array
    {
        ImportedApp::assertManageable($app, 'Rebuild');

        // Mode compose (tanpa repo Git): tidak ada source untuk di-pull —
        // cukup ciptakan ulang container dari file compose & image yang ada.
        if (ComposeSource::isCompose($app)) {
            return $this->applyCompose($app, $logger, 'rebuild');
        }

        $project = $app['name'];
        $dir = $this->appDir($app);
        $files = $this->resolveComposeFiles($app, $dir);
        $this->ensureNginxPrecondition($app, $dir, $files);

        $branch = $app['branch'] ?? 'main';
        $git = new GitService();

        $logger('pull', 'git pull --ff-only ...');
        // Re-attach branch dulu bila HEAD detached (sisa rollback), agar pull valid.
        $git->ensureBranch($dir, $branch);
        $git->pull($dir, $branch, $this->appSshKeyPath($app));

        // Sinkronkan override terkelola lalu hitung ulang daftar file.
        $files = $this->syncManagedOverrides($app, $dir, $files);

        $logger('build', 'docker compose up -d --build ...');
        $this->upCompose($project, $app, $dir, $files, true, $logger);

        $app['containers'] = $this->getContainers($project);
        $this->writeNginxConfigStep($app, $logger);

        $app['status'] = 'running';
        $logger('done', 'Rebuild selesai.');
        $app = $this->recordHistory($app, $git->revParse($dir), 'rebuild', 'success');
        return $app;
    }

    public function rollback(array $app, string $ref, callable $logger): array
    {
        ImportedApp::assertManageable($app, 'Rollback');

        if (ComposeSource::isCompose($app)) {
            throw new RuntimeException('Rollback hanya tersedia untuk app yang dibuat dari repo Git.');
        }

        $project = $app['name'];
        $dir = $this->appDir($app);
        $files = $this->resolveComposeFiles($app, $dir);
        $this->ensureNginxPrecondition($app, $dir, $files);

        $git = new GitService();

        // Versi aktif saat ini — dijadikan target restore bila rollback gagal.
        $prevRef = $git->revParse($dir);
        if ($ref === $prevRef) {
            throw new RuntimeException('Ref yang dipilih sama dengan versi yang sedang aktif.');
        }

        $logger('rollback', "Mengembalikan source ke {$ref} ...");
        try {
            $git->fetchSha($dir, $ref, $this->appSshKeyPath($app));
            $git->checkout($dir, $ref);

            // Sinkronkan override terkelola lalu hitung ulang daftar file —
            // `$files` hasilnya juga dipakai jalur fallback restore di bawah.
            $files = $this->syncManagedOverrides($app, $dir, $files);

            $logger('build', 'docker compose up -d --build ...');
            $this->upCompose($project, $app, $dir, $files, true, $logger);

            $app['containers'] = $this->getContainers($project);
            $this->writeNginxConfigStep($app, $logger);

            $app['status'] = 'running';
            $logger('done', 'Rollback selesai.');
            return $this->recordHistory($app, $ref, 'rollback', 'success');
        } catch (\Throwable $e) {
            // Auto-fallback: kembali ke versi yang tadinya aktif (best-effort).
            $logger('restore', "Rollback gagal, mencoba kembali ke {$prevRef} ...");
            try {
                $git->checkout($dir, $prevRef);
                $this->upCompose($project, $app, $dir, $files, true, $logger);
                $app['containers'] = $this->getContainers($project);
                $this->writeNginxConfigStep($app, $logger);
                $app['status'] = 'running';
                $logger('restore', 'Restore ke versi sebelumnya berhasil.');
                return $this->recordHistory($app, $prevRef, 'rollback', 'restored', 'Rollback gagal (' . $e->getMessage() . '); dikembalikan ke versi sebelumnya.');
            } catch (\Throwable $restoreError) {
                $app['status'] = 'error';
                $logger('error', 'Rollback dan restore keduanya gagal: ' . $restoreError->getMessage());
                $this->recordHistory($app, $prevRef, 'rollback', 'error', 'Rollback & restore gagal: ' . $restoreError->getMessage());
                throw $e;
            }
        }
    }

    /**
     * Pindah ke branch remote dan build di branch itu. Bila fetch/checkout/build
     * gagal, kembalikan branch+SHA checkout sebelumnya dan up versi tersebut
     * best-effort; metadata branch hanya diperbarui pada hasil sukses.
     */
    public function switchBranch(array $app, string $branch, callable $logger): array
    {
        ImportedApp::assertManageable($app, 'Pindah branch');
        if (!ComposeSource::isGit($app) || trim((string) ($app['repo_url'] ?? '')) === '') {
            throw new RuntimeException('Pindah branch hanya tersedia untuk app yang dibuat dari repo Git.');
        }
        $branch = GitService::validateBranchName($branch);

        $project = (string) $app['name'];
        $dir = $this->appDir($app);
        $files = $this->resolveComposeFiles($app, $dir);
        $this->ensureNginxPrecondition($app, $dir, $files);

        $git = new GitService();
        $previousSha = $git->revParse($dir);
        $previousBranch = $git->currentBranch($dir);
        $previousMetadataBranch = (string) ($app['branch'] ?? '');
        $managedOverrides = $this->captureUntrackedManagedOverrides($dir, $git);

        $logger('branch', 'Mengambil branch remote "' . $branch . '" ...');
        try {
            $this->removeManagedOverrides($dir, $managedOverrides);
            $git->switchBranch($dir, $branch, $this->appSshKeyPath($app));
            $this->restoreManagedOverrides($dir, $managedOverrides);

            $files = $this->syncManagedOverrides($app, $dir, $files);
            $logger('build', 'docker compose up -d --build ...');
            $this->upCompose($project, $app, $dir, $files, true, $logger);

            $app['containers'] = $this->getContainers($project);
            $this->writeNginxConfigStep($app, $logger);
            $app['status'] = 'running';
            $app['branch'] = $branch;
            $logger('done', 'Pindah branch dan deploy selesai.');
            return $this->recordHistory($app, $git->revParse($dir), 'switch_branch', 'success');
        } catch (\Throwable $operationError) {
            $failure = $operationError->getMessage();
            $this->logBranchSwitch($logger, 'restore', 'Pindah branch/deploy gagal: ' . $failure);

            try {
                $git->restoreCheckout($dir, $previousSha, $previousBranch);
                $this->restoreManagedOverrides($dir, $managedOverrides);
                $restoreFiles = $this->syncManagedOverrides($app, $dir, $files);
                $this->logBranchSwitch($logger, 'restore', 'Membangun ulang commit sebelumnya ' . $previousSha . ' ...');
                $this->upCompose($project, $app, $dir, $restoreFiles, true, $logger);

                $app['containers'] = $this->getContainers($project);
                $this->writeNginxConfigStep($app, $logger);
                $app['status'] = 'running';
            } catch (\Throwable $restoreError) {
                $logger('error', 'Restore branch/commit/deployment sebelumnya juga gagal: ' . $restoreError->getMessage());
                throw new RuntimeException(
                    'Pindah branch/deploy gagal: ' . $failure
                    . '; restore branch/commit/deployment sebelumnya juga gagal: ' . $restoreError->getMessage(),
                    0,
                    $operationError
                );
            }

            $this->logBranchSwitch(
                $logger,
                'restore',
                'Restore berhasil: branch metadata "' . $previousMetadataBranch
                . '", checkout ' . ($previousBranch ?? '(detached)') . '@' . $previousSha
                . ' dan deployment sebelumnya aktif kembali.'
            );
            throw new RuntimeException(
                'Pindah branch/deploy gagal: ' . $failure
                . '; branch dan commit sebelumnya dipulihkan dan deployment sebelumnya berhasil dibangun ulang.',
                0,
                $operationError
            );
        }
    }

    /**
     * Logging pemulihan bersifat non-fatal: callback log tidak boleh
     * menghalangi restore source/container setelah kegagalan build.
     */
    private function logBranchSwitch(callable $logger, string $stage, string $message): void
    {
        try {
            $logger($stage, $message);
        } catch (\Throwable) {
            // Proses restore lebih penting daripada callback logger.
        }
    }

    public function stop(array $app): void
    {
        // App impor: compose dijalankan dari terminal user, bukan Rames. Cukup
        // hentikan container lewat Engine API — tanpa menyentuh filesystem.
        if (ImportedApp::isImported($app)) {
            $this->stopImportedContainers((string) ($app['name'] ?? ''));

            return;
        }

        $dir = $this->appDir($app);
        $this->compose->stop($app['name'], $dir, $this->resolveComposeFiles($app, $dir), $this->appEnvFile($app));
    }

    public function ensureWritable(): void
    {
        $this->nginx->ensureWritable();
    }

    public function start(array $app): void
    {
        if (ImportedApp::isImported($app)) {
            $this->startImportedContainers((string) ($app['name'] ?? ''));

            return;
        }

        $dir = $this->appDir($app);
        $this->compose->start($app['name'], $dir, $this->resolveComposeFiles($app, $dir), $this->appEnvFile($app));
    }

    /**
     * Hentikan container project impor yang sedang berjalan (Engine API).
     * Container yang tidak `running` dilewati.
     *
     * Container sekali-jalan (`com.docker.compose.oneoff` = True/true) juga
     * dilewati: itu hasil `docker compose run` milik user, bukan service project.
     */
    private function stopImportedContainers(string $project): void
    {
        foreach ($this->dockerClient->listContainersForProject($project) as $container) {
            if (!is_array($container) || self::isOneOffContainer($container)) {
                continue;
            }
            if (strtolower((string) ($container['State'] ?? '')) !== 'running') {
                continue;
            }
            $id = $this->containerRef($container);
            if ($id !== '') {
                $this->dockerClient->stopContainer($id);
            }
        }
    }

    /**
     * Nyalakan seluruh container project impor (Engine API) — termasuk yang
     * sebelumnya berhenti. Container yang sudah berjalan tidak bermasalah
     * (Engine membalas 304, dianggap sukses oleh `startContainer()`).
     *
     * Container sekali-jalan dilewati (lihat `stopImportedContainers()`).
     */
    private function startImportedContainers(string $project): void
    {
        foreach ($this->dockerClient->listContainersForProject($project) as $container) {
            if (!is_array($container) || self::isOneOffContainer($container)) {
                continue;
            }
            $id = $this->containerRef($container);
            if ($id !== '') {
                $this->dockerClient->startContainer($id);
            }
        }
    }

    /**
     * Container hasil `docker compose run` (sekali-jalan) — tidak ikut stop/start.
     * Docker menulis label sebagai string `True`; terima juga `true` (defensif).
     */
    private static function isOneOffContainer(array $container): bool
    {
        $labels = is_array($container['Labels'] ?? null) ? $container['Labels'] : [];
        $value = strtolower(trim((string) ($labels['com.docker.compose.oneoff'] ?? '')));

        return $value === 'true';
    }

    /**
     * Id container dari baris Engine; fallback ke nama container (Engine API
     * menerima id maupun nama).
     */
    private function containerRef(array $container): string
    {
        $id = trim((string) ($container['Id'] ?? ''));
        if ($id !== '') {
            return $id;
        }

        $names = $container['Names'] ?? [];
        $first = is_array($names) ? ($names[0] ?? '') : '';

        return trim((string) $first, '/');
    }

    public function apply(array $app, callable $logger): array
    {
        ImportedApp::assertManageable($app, 'Apply compose');

        if (!ComposeSource::isCompose($app)) {
            throw new RuntimeException('Aksi apply hanya untuk app yang dibuat dari file compose (mode Compose).');
        }

        return $this->applyCompose($app, $logger, 'apply');
    }

    /**
     * Segarkan container app mode compose: `docker compose up -d` (tanpa build,
     * tanpa git) + collect container + tulis ulang config Nginx.
     */
    private function applyCompose(array $app, callable $logger, string $action): array
    {
        $project = $app['name'];
        $dir = $this->appDir($app);
        $files = $this->resolveComposeFiles($app, $dir);
        $this->ensureNginxPrecondition($app, $dir, $files);

        // Fail-fast: file compose wajib ada (kalau tidak, `up -d` akan mengeluh
        // dengan pesan docker yang tidak informatif untuk user).
        ComposeSource::requireMainFile($dir, $app);

        // Sinkronkan override terkelola lalu hitung ulang daftar file
        // (override env yang baru ditulis wajib ikut ke `up`).
        $files = $this->syncManagedOverrides($app, $dir, $files);

        // App folder project punya build context (folder user) → `up` wajib
        // membangun. App mode compose lain tetap tanpa build (image prebuilt).
        $build = AppDirectory::isFolder($app);
        $logger(
            'build',
            $build
                ? 'Membangun & menciptakan ulang container dari folder project ...'
                : 'Menciptakan ulang container dari image yang ada (tanpa build) ...'
        );
        $this->upCompose($project, $app, $dir, $files, $build, $logger);

        $app['containers'] = $this->getContainers($project);
        $this->writeNginxConfigStep($app, $logger);

        $app['status'] = 'running';
        $logger('done', $action === 'rebuild' ? 'Deploy ulang selesai.' : 'Perubahan compose diterapkan.');

        return $this->recordHistory($app, '', $action, 'success');
    }

    /**
     * Terapkan perubahan konfigurasi terkelola tanpa rebuild source:
     * tulis ulang managed env file + override env, external network, dan nama
     * container, lalu `docker compose up -d` (tanpa `--build`) — compose
     * menciptakan ulang hanya container yang konfigurasinya berubah.
     */
    public function applyEnv(array $app, callable $logger): array
    {
        ImportedApp::assertManageable($app, 'Terapkan environment');

        $project = $app['name'];
        $dir = $this->appDir($app);
        $files = $this->resolveComposeFiles($app, $dir);

        // Sinkronkan override terkelola lalu hitung ulang daftar file: di server
        // agent entri `docker-compose.override.env.yml` sudah ada di metadata
        // app, padahal berkasnya baru ditulis di sini — tanpa hitung ulang,
        // `filterMissingGenerated()` membuangnya dan `up` berjalan TANPA env.
        $files = $this->syncManagedOverrides($app, $dir, $files);

        $logger('build', 'Menciptakan ulang container dengan environment baru ...');
        $this->upCompose($project, $app, $dir, $files, false, $logger);

        $app['containers'] = $this->getContainers($project);
        $app['status'] = 'running';
        $logger('done', 'Environment diterapkan.');
        return $app;
    }

    /**
     * Terapkan **batas CPU/memori** dari metadata app tanpa rebuild source:
     * tulis/hapus `docker-compose.override.limits.yml` (satu-satunya override
     * yang disentuh — env/network/nama container tidak diubah) lalu `up -d`
     * tanpa build sehingga hanya container yang resource-nya berubah yang
     * diciptakan ulang.
     *
     * Daftar compose files **dihitung ulang** sesudah `ResourceLimits::sync()`:
     * di server agent entri `docker-compose.override.limits.yml` sudah ada di
     * metadata app padahal berkasnya baru ditulis di sini — tanpa hitung ulang,
     * `filterMissingGenerated()` membuangnya dan `up` berjalan tanpa batas baru.
     */
    public function applyLimits(array $app, callable $logger): array
    {
        ImportedApp::assertManageable($app, 'Terapkan batas resource');

        $project = (string) $app['name'];
        $dir = $this->appDir($app);
        $files = $this->resolveComposeFiles($app, $dir);

        ResourceLimits::sync($app, $dir, $files, ComposeOverrides::forApp($app, $dir));
        $files = $this->resolveComposeFiles($app, $dir);

        $logger('build', 'Menciptakan ulang container dengan batas CPU/memori baru ...');
        $this->upCompose($project, $app, $dir, $files, false, $logger);

        $app['containers'] = $this->getContainers($project);
        $app['status'] = 'running';
        $logger('done', 'Batas CPU/memori diterapkan.');

        return $app;
    }

    /**
     * Terapkan perubahan **port container** app (mapping host:container) tanpa
     * rebuild source: berkas override port sudah ditulis pemanggil lewat
     * {@see PortOverrides::persist()} / `PortOverrides::write()` — jadi di sini
     * hanya override lain (env/network/nama container/limits) yang disinkronkan,
     * lalu `up -d` tanpa build. Override port **tidak** ditulis ulang di sini:
     * `syncManagedOverrides()` tidak menyentuhnya dan menimpanya akan
     * menghapus pilihan user yang baru saja disimpan.
     *
     * **Host port tidak berubah** (target `proxy_pass` Nginx; unik se-host),
     * jadi config Nginx ditulis ulang secara **idempoten** — hasilnya sama
     * selama host port tetap, tetapi tetap ditulis agar konsisten bila data
     * container berubah (mis. mapping yang di-proxy berganti port container →
     * `primary_port`). Tanpa penulisan ini vhost bisa menunjuk host port lama
     * bila host port memang berubah lewat jalur lain (compose di-edit user).
     *
     * Tanpa `recordHistory()` — sama seperti `applyEnv()`/`applyLimits()`:
     * perubahan port bukan deploy baru, jadi tidak boleh menjadi kandidat rollback.
     */
    public function applyPorts(array $app, callable $logger): array
    {
        ImportedApp::assertManageable($app, 'Terapkan port');

        $project = (string) $app['name'];
        $dir = $this->appDir($app);
        $files = $this->resolveComposeFiles($app, $dir);
        $this->ensureNginxPrecondition($app, $dir, $files);

        // Sinkronkan override terkelola (env/network/nama/limits) lalu hitung
        // ulang daftar file: di server agent entri override env/limits sudah ada
        // di metadata app padahal berkasnya baru ditulis di sini.
        $files = $this->syncManagedOverrides($app, $dir, $files);

        $logger('build', 'Menciptakan ulang container dengan port baru ...');
        $this->upCompose($project, $app, $dir, $files, false, $logger);

        $app['containers'] = $this->getContainers($project);
        $this->writeNginxConfigStep($app, $logger);

        $app['status'] = 'running';
        $logger('done', 'Port container diterapkan.');

        return $app;
    }

    /**
     * @param callable|null $logger opsional — callable(string $stage, string $message): void.
     *        Tidak ada di DeployerInterface (kontrak lama): dipakai test & pemanggil
     *        yang ingin menangkap peringatan non-fatal; tanpa logger, peringatan
     *        ditulis ke runtime/logs/deploy/teardown.log.
     */
    public function teardown(array $app, ?array $preserveVolumes = null, ?callable $logger = null): void
    {
        ImportedApp::assertManageable($app, 'Hapus app lewat compose');

        $project = $app['name'];
        $dir = $this->appDir($app);
        $files = $this->resolveComposeFiles($app, $dir);

        // Lepaskan container ASING (mis. dashboard `rames-webman`, helper
        // `rames-adminer`, helper backup) dari network project SEBELUM
        // `docker compose down`. `down` menghapus network project; selama masih
        // ada container di luar project yang menempel, Docker menolak dengan
        // "Resource is still in use" → network project tersisa yatim dan
        // pembersihan via Engine API pun gagal 403. Container milik project
        // sendiri TIDAK pernah dilepas (label compose project).
        $this->detachForeignContainers($project, $logger);

        // Hapus project lewat docker compose. Bila project TIDAK bisa dimuat
        // (mis. override stale mereferensikan service yang sudah tidak ada di
        // docker-compose.yml setelah git pull/rollback → "service X has neither
        // an image nor a build context specified"), `down` melempar exception;
        // lanjut ke pembersihan manual via Engine API di bawah.
        try {
            $this->compose->down($project, $dir, $files, $preserveVolumes === null, $this->appEnvFile($app));
        } catch (\Throwable $e) {
            // abaikan — teardownViaApi() menyelesaikan sisanya.
        }

        // Sapu bersih sisa container & network project via Engine API (termasuk
        // container orphan yang sudah tidak ada di config compose saat ini) dan
        // volume bila mode purge. Idempoten — hanya menghapus yang masih ada.
        $this->teardownViaApi($project, $preserveVolumes === null, $logger);

        if ($preserveVolumes !== null) {
            // Pertahankan volume terpilih: down tanpa -v, lalu hapus hanya volume
            // project yang TIDAK dipertahankan. Volume yang dipertahankan akan
            // dipakai ulang saat app dibuat ulang dengan nama sama (project = nama app).
            $remove = array_values(array_diff(
                $this->volumeNamesForProject($project),
                $preserveVolumes
            ));
            if ($remove !== []) {
                $this->compose->removeVolumes($remove);
            }
        }
        $this->removeNginxConfig($app);
    }

    /**
     * Daftar compose_files app yang siap dipakai `docker compose -f <file> ...`.
     *
     * Dua perbaikan diterapkan berurutan:
     *  1. repairStaleOverrides() — menyaring ISI override generated (override
     *     yang masih mereferensikan service yang sudah tidak ada di base).
     *  2. ComposeSource::filterMissingGenerated() — membuang ENTRI daftar yang
     *     berupa override generated namun file-nya sudah tidak ada di disk.
     *     Sebab: entri generated bisa tertinggal di apps.json saat file-nya sudah
     *     dihapus (mis. AppStore::update() gagal tepat setelah unlink()); bila
     *     diteruskan apa adanya, `docker compose -f <file-hilang>` gagal dengan
     *     "no such file or directory" dan seluruh deploy/stop/start app rusak.
     *     File NON-generated (base) tidak pernah dibuang → base yang hilang tetap
     *     muncul agar compose memberi error yang jelas (fail-fast).
     *
     * Karena semua jalur compose lewat method ini — `deploy`, `rebuild`,
     * `rollback`, `apply`, `applyEnv`, `applyLimits`, `applyPorts`, `stop`,
     * `start` — seluruhnya otomatis terlindungi dari override generated yang
     * hilang.
     *
     * @return array<int,string> tidak pernah kosong
     */
    private function resolveComposeFiles(array $app, string $dir): array
    {
        $files = $app['compose_files'] ?? ['docker-compose.yml'];
        if (is_dir($dir)) {
            $this->repairStaleOverrides($dir, $files, ComposeOverrides::forApp($app, $dir));
        }
        return ComposeSource::filterMissingGenerated($dir, $files);
    }

    /**
     * Simpan override managed yang belum dilacak Git agar checkout antar-branch
     * tidak menimpa atau membuang konfigurasi generated yang dimiliki Rames.
     *
     * @return array<string,array{contents:string,mode:int}>
     */
    private function captureUntrackedManagedOverrides(string $dir, GitService $git): array
    {
        $saved = [];
        foreach (glob(rtrim($dir, '/') . '/' . ComposeSource::GENERATED_PREFIX . '*') ?: [] as $path) {
            if (!is_file($path) || is_link($path)) {
                continue;
            }
            $name = basename($path);
            if ($git->isTracked($dir, $name)) {
                continue;
            }
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException('Gagal menyimpan override managed "' . $name . '" sebelum pindah branch.');
            }
            $mode = fileperms($path);
            $saved[$name] = ['contents' => $contents, 'mode' => $mode === false ? 0644 : ($mode & 0777)];
        }

        return $saved;
    }

    /**
     * Pindahkan snapshot override sebelum checkout agar file target branch tidak
     * dapat menimpa data managed. Snapshot selalu dipasang kembali di jalur sukses
     * maupun pemulihan.
     *
     * @param array<string,array{contents:string,mode:int}> $saved
     */
    private function removeManagedOverrides(string $dir, array $saved): void
    {
        foreach (array_keys($saved) as $name) {
            $path = rtrim($dir, '/') . '/' . $name;
            if (is_file($path) && !unlink($path)) {
                $this->restoreManagedOverrides($dir, $saved);
                throw new RuntimeException('Gagal memindahkan override managed "' . $name . '" sebelum pindah branch.');
            }
        }
    }

    /**
     * Pulihkan isi override managed yang dipindahkan untuk checkout. Tulis atomik
     * agar worker terputus di tengah tidak meninggalkan file parsial.
     *
     * @param array<string,array{contents:string,mode:int}> $saved
     */
    private function restoreManagedOverrides(string $dir, array $saved): void
    {
        foreach ($saved as $name => $entry) {
            $path = rtrim($dir, '/') . '/' . $name;
            $temp = tempnam(rtrim($dir, '/'), '.rames-branch-override-');
            if ($temp === false) {
                throw new RuntimeException('Gagal memulihkan override managed "' . $name . '".');
            }
            @chmod($temp, 0600);
            $handle = @fopen($temp, 'wb');
            if ($handle === false) {
                @unlink($temp);
                throw new RuntimeException('Gagal memulihkan override managed "' . $name . '".');
            }
            $contents = $entry['contents'];
            $offset = 0;
            $length = strlen($contents);
            while ($offset < $length) {
                $written = fwrite($handle, substr($contents, $offset));
                if ($written === false || $written === 0) {
                    fclose($handle);
                    @unlink($temp);
                    throw new RuntimeException('Gagal memulihkan override managed "' . $name . '".');
                }
                $offset += $written;
            }
            fflush($handle);
            fclose($handle);
            @chmod($temp, $entry['mode']);
            if (!@rename($temp, $path)) {
                @unlink($temp);
                throw new RuntimeException('Gagal memasang kembali override managed "' . $name . '".');
            }
        }
    }

    /**
     * Sinkronkan seluruh override terkelola (env, jaringan, nama container,
     * batas resource) ke disk, lalu **hitung ulang** daftar compose files.
     *
     * Gejala yang ditangkal: di server agent, `apply_env` pertama berjalan
     * TANPA env (nilai env tidak sampai ke container sampai apply berikutnya),
     * dan saat env dikosongkan `up` justru menerima entri file yang sudah
     * dihapus.
     *
     * Sebab: `resolveComposeFiles()` membuang entri override generated yang
     * berkasnya **belum ada** (`ComposeSource::filterMissingGenerated()`),
     * sedangkan berkas `docker-compose.override.env.yml` baru ditulis oleh
     * `EnvManager::sync()` di langkah sinkronisasi — jadi daftar yang dihitung
     * sebelum sync tidak pernah memuatnya. Sebaliknya, saat env dikosongkan
     * `EnvManager::sync()` menghapus berkasnya tetapi entri di daftar lama
     * masih ada.
     *
     * Penangkal: hitung ulang daftar file SESUDAH semua sync (idempoten —
     * `resolveComposeFiles()` hanya menyaring isi/entri yang tidak valid).
     *
     * @param array<string,mixed> $app
     * @param array<int,string>   $files daftar file hasil `resolveComposeFiles()` sebelum sync
     * @return array<int,string> daftar file yang benar-benar ada setelah sync
     */
    private function syncManagedOverrides(array $app, string $dir, array $files): array
    {
        // Layout berkas override: app folder project menulis ke `<folder>/.rames/`
        // (folder user tidak boleh dikotori berkas baru di root-nya), app lain
        // tetap di direktori app seperti sebelumnya.
        $overrides = ComposeOverrides::forApp($app, $dir);

        // Sinkronkan managed env file + override env + external networks
        // (idempoten, aman bila kosong)
        $this->env->sync($app, $dir, $files, $overrides);
        $this->network->sync($app, $dir, $files, $overrides);
        ContainerNames::sync($app, $dir, $files, $overrides);
        ResourceLimits::sync($app, $dir, $files, $overrides);

        return $this->resolveComposeFiles($app, $dir);
    }

    /**
     * Perbaiki override file yang stale: mereferensikan service yang sudah
     * tidak ada di base docker-compose.yml (terjadi saat repo berubah lewat
     * git pull/rollback). Compose menolak project bila override berisi service
     * tanpa image/build ("service X has neither an image nor a build context
     * specified: invalid compose project").
     *
     * Hanya menyaring isi file (service tak valid dibuang); file TIDAK pernah
     * dihapus sehingga daftar compose_files tetap valid.
     *
     * **Hanya berkas milik layout override Rames** (`$overrides->owns()`).
     * App folder project mendaftarkan `docker-compose.override.yml` milik user
     * sebagai file compose; namanya sama dengan berkas reset dashboard, jadi
     * tanpa filter kepemilikan berkas itu akan DITULIS ULANG di sini (berkas
     * user tidak boleh disentuh — plan folder-project).
     *
     * @param array<int,string> $files
     */
    private function repairStaleOverrides(string $dir, array $files, ComposeOverrides $overrides): void
    {
        // `.rames` symlink (atau hilang) ⇒ tidak ada berkas Rames yang boleh
        // disentuh; jangan pernah menulis menembus symlink.
        if ($overrides->prefix() !== '' && $overrides->existingOutDir() === '') {
            return;
        }

        // base compose = file pertama yang bukan override (mis. docker-compose.yml).
        // Bandingkan **basename** agar entri berprefiks `.rames/` (app folder
        // project) juga dikenali sebagai override generated.
        $baseFile = null;
        foreach ($files as $f) {
            if (!str_starts_with(self::basename((string) $f), ComposeSource::GENERATED_PREFIX)) {
                $baseFile = $f;
                break;
            }
        }
        if ($baseFile === null || !is_file($dir . '/' . $baseFile)) {
            return;
        }
        try {
            $base = Yaml::parseFile($dir . '/' . $baseFile, Yaml::PARSE_CUSTOM_TAGS);
        } catch (\Throwable) {
            return;
        }
        $valid = array_keys(is_array($base['services'] ?? null) ? $base['services'] : []);
        if ($valid === []) {
            return;
        }

        foreach ($files as $f) {
            // Berkas user (mis. `docker-compose.override.yml` milik folder
            // project) tidak pernah ditulis Rames.
            if (!$overrides->owns((string) $f)) {
                continue;
            }
            $path = $dir . '/' . $f;
            if (!is_file($path)) {
                continue;
            }
            try {
                $data = Yaml::parseFile($path, Yaml::PARSE_CUSTOM_TAGS);
            } catch (\Throwable) {
                continue;
            }
            $svc = $data['services'] ?? [];
            if (!is_array($svc)) {
                continue;
            }
            $filtered = array_intersect_key($svc, array_flip($valid));
            if ($filtered === $svc) {
                continue; // tidak ada service stale
            }
            $data['services'] = $filtered;
            @file_put_contents($path, Yaml::dump($data, 4, 2), LOCK_EX);
        }
    }

    /**
     * Siapkan source bind mount compose (lihat ComposeBinds) lalu jalankan
     * `docker compose up`.
     *
     * Direktori bind yang belum ada (mis. `./data` atau `${PWD}/.hermes`) dibuat
     * otomatis di direktori app — tanpa ini daemon gagal dengan pesan
     * "failed to populate volume: ... no such file or directory".
     *
     * Bila `up` gagal karena network project masih dipakai container di luar
     * project (helper Adminer/dashboard/helper backup), attachment itu dilepas
     * ({@see detachForeignContainers()}) dan `up` diulang sekali tanpa build.
     *
     * @param array<int,string> $files
     */
    private function upCompose(
        string $project,
        array $app,
        string $dir,
        array $files,
        bool $build,
        ?callable $logger = null
    ): void {
        $env = ['PWD' => $dir] + array_map('strval', is_array($app['env'] ?? null) ? $app['env'] : []);
        $binds = ComposeBinds::ensure($dir, $files, $env);

        // BuildKit menolak build yang meminta network host (`build.network: host`
        // atau `RUN --network=host`) tanpa entitlement eksplisit — Compose tidak
        // punya flag `--allow`, jadi entitlement ditulis ke override generated
        // tepat sebelum build. Legacy builder dulu mengizinkannya diam-diam.
        $overrides = ComposeOverrides::forApp($app, $dir);
        if ($build && BuildEntitlements::sync($dir, $files, $overrides)) {
            $files = BuildEntitlements::withOverride($files, $overrides);
        }

        foreach ($binds['created'] as $path) {
            if ($logger !== null) {
                $logger('volume', 'Membuat direktori bind mount: ' . $path);
            }
        }

        // Output `docker compose` dialirkan baris demi baris ke logger stage
        // `output` (worker menuliskannya mentah ke log deploy tanpa menulis ulang
        // apps.json per baris) supaya build yang lama bisa dipantau dari modal
        // log. Baris yang belum lengkap ditahan sampai newline berikutnya.
        $buffer = '';
        $onOutput = null;
        if ($logger !== null) {
            $onOutput = static function (string $chunk) use (&$buffer, $logger): void {
                $buffer .= str_replace(["\r\n", "\r"], ["\n", "\n"], $chunk);
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $logger('output', substr($buffer, 0, $pos + 1));
                    $buffer = substr($buffer, $pos + 1);
                }
                // Baris progress sangat panjang tanpa newline: jangan tahan memori.
                if (strlen($buffer) > 8192) {
                    $logger('output', $buffer . "\n");
                    $buffer = '';
                }
            };
        }

        try {
            $this->compose->up($project, $dir, $files, $build, $this->appEnvFile($app), $onOutput);
        } catch (\Throwable $e) {
            if (!self::isNetworkInUseError($e->getMessage())) {
                throw new RuntimeException($e->getMessage() . ComposeBinds::missingHint($binds['missing']), 0, $e);
            }

            // `up` menciptakan ulang network project bila definisinya berubah.
            // Selama masih ada container di luar project yang menempel (mis.
            // helper `rames-adminer` yang di-attach on-demand oleh `/database`),
            // Engine menolak ("has active endpoints") dan deploy/rebuild gagal.
            // Lepas attachment container asing lalu ulangi SEKALI tanpa build —
            // image dari percobaan pertama sudah siap.
            $this->teardownLog(
                'PERINGATAN: docker compose gagal karena network project masih dipakai container di luar project '
                . '— attachment container asing dilepas lalu compose diulang sekali: ' . $e->getMessage(),
                $logger
            );
            $this->detachForeignContainers($project, $logger);

            try {
                $this->compose->up($project, $dir, $files, false, $this->appEnvFile($app), $onOutput);
            } catch (\Throwable $retry) {
                throw new RuntimeException(
                    $retry->getMessage() . ComposeBinds::missingHint($binds['missing'])
                    . ' (network project masih dipakai container di luar project; '
                    . 'lepaskan lewat halaman /networks lalu jalankan ulang deploy.)',
                    0,
                    $retry
                );
            }
        } finally {
            if ($logger !== null && $buffer !== '') {
                $logger('output', $buffer . "\n");
                $buffer = '';
            }
        }
    }

    /**
     * Apakah error compose berarti network project gagal dihapus/diciptakan
     * ulang karena masih dipakai container di luar project.
     *
     * Pesan daemon bervariasi antar versi: "has active endpoints" (network rm
     * saat recreate), "is still in use"/"Resource is still in use" (down).
     */
    private static function isNetworkInUseError(string $message): bool
    {
        foreach (['has active endpoints', 'is still in use', 'network is in use'] as $needle) {
            if (stripos($message, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Teardown manual project via Docker Engine API (tanpa compose file).
     * Dipakai sebagai fallback saat compose project tidak bisa dimuat, dan
     * sebagai sapuan pembersih sisa container orphan setelah down.
     */
    private function teardownViaApi(string $project, bool $removeVolumes, ?callable $logger = null): void
    {
        // 1) Stop & hapus semua container project.
        foreach ($this->dockerClient->listContainersForProject($project) as $c) {
            $id = (string) ($c['Id'] ?? '');
            if ($id === '') {
                continue;
            }
            if (($c['State'] ?? '') === 'running') {
                $this->dockerClient->stopContainer($id);
            }
            $this->dockerClient->removeContainer($id, true);
        }

        // 2) Lepaskan container asing yang masih menempel di network project
        //    (detach diulang di sini karena jalur fallback ini juga dipakai saat
        //    `docker compose down` gagal sebelum sempat membersihkan network),
        //    lalu hapus network project.
        $this->detachForeignContainers($project, $logger);

        try {
            $networks = $this->dockerClient->listNetworksForProject($project);
        } catch (\Throwable $e) {
            $networks = [];
            $this->teardownLog(
                "PERINGATAN: daftar network project \"{$project}\" tidak dapat dibaca: " . $e->getMessage(),
                $logger
            );
        }

        foreach ($networks as $n) {
            $id = (string) ($n['Id'] ?? ($n['Name'] ?? ''));
            $name = (string) ($n['Name'] ?? $id);
            if ($id === '') {
                continue;
            }
            try {
                $this->dockerClient->removeNetwork($id);
            } catch (\Throwable $e) {
                // Docker menolak (mis. 403 "Resource is still in use") selama
                // masih ada container menempel. Penghapusan app TIDAK dibatalkan
                // — `DeploymentController` menandai exception sebagai "Gagal menghapus"
                // dan tidak menghapus record app — tetapi kegagalan ini TIDAK
                // boleh diam: catat peringatan jelas + sisa yang perlu dibereskan
                // manual, tanpa mengklaim network sudah terhapus.
                $this->teardownLog(
                    "PERINGATAN: network \"{$name}\" ({$id}) GAGAL dihapus dan masih tersisa: " . $e->getMessage()
                    . ' — kemungkinan masih ada container di luar project yang menempel; '
                    . 'periksa/putuskan di halaman /networks lalu hapus network-nya.',
                    $logger
                );
            }
        }

        // 3) Hapus volume project (hanya mode purge — preserve dikelola pemanggil).
        if ($removeVolumes) {
            $names = $this->volumeNamesForProject($project);
            if ($names !== []) {
                $this->compose->removeVolumes($names);
            }
        }
    }

    /**
     * Lepaskan container yang BUKAN milik project dari seluruh network milik
     * project — tanpa menghentikan atau menghapus container tersebut.
     *
     * Latar: network hanya bisa dihapus bila tidak ada container yang menempel.
     * Container tetap dari luar project (dashboard `rames-webman`, helper
     * Adminer `rames-adminer`, helper backup, dsb.) membuat
     * `docker compose down` gagal ("Resource is still in use") dan penghapusan
     * network via Engine API mengembalikan 403, sehingga teardown app gagal dan
     * menyisakan network yatim. Melepas attachment container asing TIDAK
     * menghentikan/menghapus container itu (dashboard tetap hidup).
     *
     * Batas & keamanan:
     *  - Hanya network milik project (`com.docker.compose.project=<project>`)
     *    yang diperiksa; network app lain & network eksternal `external: true`
     *    (dipakai bersama) tidak pernah disentuh.
     *  - Container milik project TIDAK pernah dilepas — dicek lewat filter label
     *    yang sama (`listContainersForProject`) dan diverifikasi ulang lewat
     *    `inspectContainer`. Bila daftar container project tidak terbaca, method
     *    ini berhenti tanpa melepas apa pun (konservatif: lebih baik network
     *    gagal dihapus daripada memutus container milik project sendiri).
     *  - Idempoten & toleran error: 404/403/409 dsb. dicatat sebagai peringatan
     *    dan tidak menggagalkan teardown.
     */
    private function detachForeignContainers(string $project, ?callable $logger = null): void
    {
        // Daftar network milik project. Gagal baca → jangan menebak.
        try {
            $networks = $this->dockerClient->listNetworksForProject($project);
        } catch (\Throwable $e) {
            $this->teardownLog(
                "PERINGATAN: daftar network project \"{$project}\" tidak dapat dibaca: " . $e->getMessage(),
                $logger
            );
            return;
        }
        if ($networks === []) {
            return;
        }

        // Daftar container milik project (filter label yang sama dengan network).
        try {
            $own = [];
            foreach ($this->dockerClient->listContainersForProject($project) as $c) {
                $id = (string) ($c['Id'] ?? '');
                if ($id !== '') {
                    $own[$id] = true;
                }
            }
        } catch (\Throwable $e) {
            $this->teardownLog(
                "PERINGATAN: daftar container project \"{$project}\" tidak dapat dibaca — "
                . 'attachment tidak dilepas agar container project tidak terputus: ' . $e->getMessage(),
                $logger
            );
            return;
        }

        foreach ($networks as $network) {
            $networkId = (string) ($network['Id'] ?? ($network['Name'] ?? ''));
            $networkName = (string) ($network['Name'] ?? $networkId);
            if ($networkId === '') {
                continue;
            }

            try {
                $detail = $this->dockerClient->inspectNetwork($networkId);
            } catch (\Throwable $e) {
                // Tidak tahu siapa yang menempel → jangan menebak; biarkan langkah
                // penghapusan network melaporkan kegagalannya sendiri.
                $this->teardownLog(
                    "PERINGATAN: network \"{$networkName}\" tidak dapat di-inspect: " . $e->getMessage(),
                    $logger
                );
                continue;
            }

            $attached = $detail['Containers'] ?? [];
            foreach (is_array($attached) ? $attached : [] as $key => $endpoint) {
                $endpoint = is_array($endpoint) ? $endpoint : [];
                $containerId = is_string($key) && $key !== ''
                    ? $key
                    : (string) ($endpoint['ContainerID'] ?? '');
                if ($containerId === '' || isset($own[$containerId]) || $this->isProjectContainer($containerId, $project)) {
                    continue;
                }

                $name = ltrim((string) ($endpoint['Name'] ?? ''), '/');
                try {
                    $this->dockerClient->disconnectContainerFromNetwork($networkId, $containerId, false);
                    $this->teardownLog(
                        "Container asing \"{$name}\" ({$containerId}) dilepas dari network \"{$networkName}\" "
                        . 'agar network project dapat dihapus (container tidak dihentikan/dihapus).',
                        $logger
                    );
                } catch (\Throwable $e) {
                    // 404/403/409 dsb. — jangan gagalkan teardown; bila network
                    // tetap gagal dihapus, kegagalan itu dicatat di langkah 2.
                    $this->teardownLog(
                        "PERINGATAN: gagal melepas container asing \"{$name}\" ({$containerId}) "
                        . "dari network \"{$networkName}\": " . $e->getMessage(),
                        $logger
                    );
                }
            }
        }
    }

    /**
     * True bila container membawa label compose project milik $project.
     *
     * Lapis pertahanan kedua sebelum melepas attachment. Container yang tidak
     * bisa di-inspect (sudah hilang) dianggap BUKAN milik project — pemanggil
     * sudah menyaring lewat filter label `listContainersForProject`, dan
     * disconnect sendiri toleran 404.
     */
    private function isProjectContainer(string $containerId, string $project): bool
    {
        try {
            $inspect = $this->dockerClient->inspectContainer($containerId);
        } catch (\Throwable $e) {
            return false;
        }
        $labels = $inspect['Config']['Labels'] ?? [];
        return is_array($labels) && (string) ($labels['com.docker.compose.project'] ?? '') === $project;
    }

    /**
     * Catat pesan teardown non-fatal.
     *
     * Teardown dipanggil sinkron dari request HTTP (tanpa logger) maupun dari
     * worker async (dengan logger). Peringatan sisa resource TIDAK boleh
     * menggagalkan penghapusan app: `DeploymentController` menandai exception sebagai
     * "Gagal menghapus" dan membatalkan penghapusan record app — app yang
     * container-nya sudah dibersihkan akan tertinggal setengah mati. Karena itu
     * kegagalan pembersihan network dicatat (dengan prefix "PERINGATAN:") ke
     * runtime/logs/deploy/teardown.log agar operator bisa membereskannya manual.
     */
    private function teardownLog(string $message, ?callable $logger = null): void
    {
        if ($logger !== null) {
            $logger('teardown', $message);
            return;
        }

        try {
            $dir = runtime_path('logs/deploy');
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents(
                $dir . '/teardown.log',
                '[' . date('c') . '] ' . $message . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        } catch (\Throwable $e) {
            // Tanpa bootstrap Webman (mis. skrip CLI polos) runtime_path() bisa
            // melempar; logging bersifat best-effort — jangan gagalkan teardown.
        }
    }

    /**
     * Nama-nama named volume milik project compose (untuk modal delete).
     *
     * @return array<int,string>
     */
    public function getProjectVolumes(string $project): array
    {
        return $this->volumeNamesForProject($project);
    }

    public function getContainers(string $project): array
    {
        // Bentuk container dipetakan di satu tempat (`AppContainers`) supaya app
        // impor & app terkelola tampil identik.
        return AppContainers::fromEngineRows($this->dockerClient->listContainersForProject($project));
    }

    public function renderNginxConfig(array $app): string
    {
        $hostPort = $this->primaryHostPort($app);

        // Rute proxy tambahan (apps.json: nginx_routes). all() toleran data
        // rusak → [] sehingga data lama/rusak tidak menggagalkan deploy.
        $routes = NginxRoutes::all($app);

        // Batas unggah Nginx per app (apps.json: nginx_upload_limit_mb);
        // fromApp() toleran data rusak → 0 = tanpa direktif (default host).
        return $this->nginx->render(
            $hostPort,
            $this->domainServerBlocks($app),
            $routes,
            NginxUploadLimit::fromApp($app)
        );
    }

    /**
     * Server block domain app, dalam urutan render:
     *  1. **subdomain** — melayani app bila app tidak punya `custom_domain`
     *     (perilaku default), selain itu redirect 301 ke custom domain utama;
     *  2. **custom domain utama** — melayani app (hanya bila ada);
     *  3. **domain tambahan** (`apps.json.custom_domains[]`) — satu serve block
     *     per alias, mem-proxy ke host port primary app (bukan redirect) atau ke
     *     host port lain yang dipilih user untuk alias itu
     *     (`target_host_port`, mis. service kedua app), dengan status SSL
     *     sendiri: blok `listen 443 ssl` dirender hanya bila status slot
     *     `alias:<domain>` bernilai `active`, sehingga generator memakai path
     *     cert `/etc/letsencrypt/live/<alias>/`.
     *
     * Pilihan target alias yang sudah tidak dipublikasikan app (port dihapus
     * setelah alias dibuat) otomatis kembali ke host port primary —
     * {@see AppDomains::aliasTargetPort()} yang memutuskan, bukan deployer.
     *
     * Keberadaan alias **tidak** mengubah blok subdomain/domain utama (target
     * redirect tetap domain utama). Alias yang kebetulan sama dengan subdomain
     * atau domain utama (data rusak hasil sunting manual) dilewati: server_name
     * ganda membuat nginx memakai blok pertama & menulis warning saat reload.
     *
     * @param array<string,mixed> $app
     * @return array<int,array{server_name:string,ssl?:bool,redirect_to?:string,port?:int}>
     */
    private function domainServerBlocks(array $app): array
    {
        // Subdomain efektif (field `subdomain` app bila ada, selain itu `name`).
        $subdomain = app_subdomain_of($app);
        $customDomain = (string) ($app['custom_domain'] ?? '');
        $servers = [];

        if ($customDomain === '') {
            // Tanpa custom domain: subdomain melayani app (perilaku default).
            $servers[] = ['server_name' => $subdomain, 'ssl' => ($app['ssl_status'] ?? null) === 'active'];
        } else {
            // Dengan custom domain: subdomain redirect (301) ke custom domain,
            // custom domain melayani app. Redirect pakai https bila SSL custom
            // aktif, selain itu http agar tidak memutus akses sebelum cert
            // terpasang. Subdomain redirect ikut di-SSL-kan bila SSL subdomain
            // (`ssl_status`) aktif — user bisa memilih SSL untuk subdomain dan
            // custom domain sekaligus. Bila belum aktif, redirect tetap HTTP
            // (lihat generator).
            $customSsl = ($app['custom_ssl_status'] ?? null) === 'active';
            $target = ($customSsl ? 'https://' : 'http://') . $customDomain;
            $subdomainSsl = ($app['ssl_status'] ?? null) === 'active';

            $servers[] = ['server_name' => $subdomain, 'redirect_to' => $target, 'ssl' => $subdomainSsl];
            $servers[] = ['server_name' => $customDomain, 'ssl' => $customSsl];
        }

        $taken = [AppDomains::normalizeDomain($subdomain)];
        if ($customDomain !== '') {
            $taken[] = AppDomains::normalizeDomain($customDomain);
        }

        foreach (AppDomains::aliases($app) as $alias) {
            // aliases() sudah menormalkan/menyaring domain tidak valid.
            $domain = (string) ($alias['domain'] ?? '');
            if ($domain === '' || in_array($domain, $taken, true)) {
                continue;
            }
            $taken[] = $domain;

            $block = [
                'server_name' => $domain,
                'ssl' => AppDomains::status($app, AppDomains::ALIAS_SLOT_PREFIX . $domain)['ssl_status'] === 'active',
            ];
            // Target per-domain (host port service lain app yang sama); 0 =
            // primary, yaitu perilaku default alias.
            $target = AppDomains::aliasTargetPort($app, $domain);
            if ($target > 0) {
                $block['port'] = $target;
            }
            $servers[] = $block;
        }

        return $servers;
    }

    public function writeNginxConfig(array $app): void
    {
        // App tanpa host port terpublish (mis. service database yang sengaja
        // tidak di-publish ke host) tidak punya target `proxy_pass`: tidak
        // dibuatkan vhost/subdomain. Config lama dibuang supaya tidak
        // menyisakan vhost yang menunjuk port mati — deploy TIDAK gagal karena
        // kondisi ini (SPECS §7.2).
        if (!AppPorts::hasHostPort($app)) {
            $this->removeNginxConfig($app);
            return;
        }

        $this->nginx->write($app['name'], $this->renderNginxConfig($app));
    }

    /**
     * Langkah pipeline "nginx": tulis config hanya bila app punya host port.
     * Pesan log dibuat jujur supaya user tahu subdomain memang dilewati.
     */
    private function writeNginxConfigStep(array $app, callable $logger): void
    {
        if (AppPorts::hasHostPort($app)) {
            $logger('nginx', 'Menulis config Nginx ...');
        } else {
            $logger('nginx', 'Tidak ada host port terpublish — app tidak di-proxy ke domain (vhost/subdomain dilewati).');
        }

        $this->writeNginxConfig($app);
    }

    /**
     * Prasyarat tulis direktori Nginx (fail-fast) — hanya bila app ini memang
     * akan punya port yang di-proxy: dari container yang sudah ada
     * (`AppPorts::hasHostPort`) atau dari deklarasi `ports:` compose (deploy
     * pertama, sebelum container ada). App tanpa port tidak menyentuh direktori
     * Nginx sama sekali, sehingga direktori Nginx yang tidak tersedia / tidak
     * writable tidak menggagalkan deploy-nya.
     *
     * @param array<int,string> $files
     */
    private function ensureNginxPrecondition(array $app, string $dir, array $files): void
    {
        if (AppPorts::hasHostPort($app) || ComposeSource::declaresPorts($dir, $files)) {
            $this->nginx->ensureWritable();
        }
    }

    public function removeNginxConfig(array $app): void
    {
        $this->nginx->remove($app['name']);
    }

    /**
     * Tambahkan entri ke deploy_history app (dipertahankan max 20 entri).
     * Entry dengan status sukses/restored menjadi kandidat rollback.
     *
     * @return array app yang sudah diperbarui (deploy_history ditambah)
     */
    private function recordHistory(array $app, string $sha, string $action, string $status, string $message = ''): array
    {
        $history = $app['deploy_history'] ?? [];
        $history[] = [
            'sha' => $sha,
            'short' => substr($sha, 0, 7),
            'action' => $action,
            'status' => $status,
            'message' => $message,
            'created_at' => date('c'),
        ];
        $app['deploy_history'] = array_slice($history, -20);
        return $app;
    }

    /**
     * Direktori kerja app — lewat {@see AppDirectory} agar app mode folder
     * project memakai folder milik user (deploy in-place), sedangkan app lain
     * tetap `apps_path/{name}` (perilaku lama).
     */
    private function appDir(array $app): string
    {
        return AppDirectory::of($app, $this->appsPath);
    }

    /**
     * Nama-nama named volume milik project compose (deteksi via Engine API).
     *
     * @return array<int,string>
     */
    private function volumeNamesForProject(string $project): array
    {
        $volumes = $this->dockerClient->listVolumesForProject($project);
        return array_values(array_filter(array_map(
            static fn (array $v): string => (string) ($v['Name'] ?? ''),
            $volumes
        ), static fn (string $name): bool => $name !== ''));
    }

    /**
     * Path managed env file app bila app punya env vars (file sudah ditulis),
     * atau null. Dipakai sebagai argumen `--env-file` docker compose.
     */
    private function appEnvFile(array $app): ?string
    {
        if (empty($app['env'])) {
            return null;
        }
        $path = $this->env->managedPath((string) $app['name']);
        return is_file($path) ? $path : null;
    }

    /**
     * Path private key SSH deploy key app, atau null untuk repo publik.
     * App menyimpan path relatif (mis. "keys/{name}") terhadap database_path.
     */
    private function appSshKeyPath(array $app): ?string
    {
        if (($app['auth_method'] ?? 'none') !== 'ssh') {
            return null;
        }
        $key = (string) ($app['ssh_key'] ?? '');
        if ($key === '') {
            return null;
        }
        $path = (string) config('deploy.database_path') . '/' . $key;
        return is_file($path) ? $path : null;
    }

    /**
     * Host port yang dipakai config Nginx (`proxy_pass`) — lihat AppPorts
     * (menghormati `primary_port` yang dipilih user, fallback port pertama).
     */
    private function primaryHostPort(array $app): int
    {
        return AppPorts::primaryHostPort($app);
    }

    /**
     * Basename path gaya compose (pemisah selalu `/`).
     */
    private static function basename(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $pos = strrpos($name, '/');

        return $pos === false ? $name : substr($name, $pos + 1);
    }
}
