<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Docker\AppContainers;
use app\library\Docker\AppPorts;
use app\library\Docker\DockerClient;
use app\library\Docker\DockerComposeRunner;
use app\library\Git\GitService;
use app\library\Nginx\NginxConfigGenerator;
use RuntimeException;

/**
 * Implementasi deployer lokal: eksekusi docker compose di mesin yang sama.
 *
 * App tanpa host port terpublish (mis. server database yang tidak di-publish ke
 * host) tidak di-proxy ke domain: prasyarat tulis Nginx dan penulisan vhost
 * dilewati, deploy tetap sukses (SPECS §7.2).
 *
 * Kelas ini adalah orkestrator: seluruh helper dipecah ke `LocalAppFiles`
 * (path/berkas), `LocalOverridesSync` (override terkelola),
 * `LocalComposeUp` (`compose up`), `LocalProjectTeardown` (down/sapuan),
 * `LocalStartStop` (app impor), dan `LocalNginxWriter` (config Nginx).
 */
class LocalDeployer implements DeployerInterface
{
    private readonly LocalAppFiles $appFiles;
    private readonly LocalOverridesSync $overrides;
    private readonly LocalProjectTeardown $projectTeardown;
    private readonly LocalComposeUp $composeUp;
    private readonly LocalStartStop $startStop;
    private readonly LocalNginxWriter $nginxWriter;

    public function __construct(
        private readonly DockerComposeRunner $compose,
        private readonly DockerClient $dockerClient,
        private readonly NginxConfigGenerator $nginx,
        private readonly string $appsPath,
        private readonly EnvManager $env,
        private readonly NetworkManager $network,
    ) {
        $this->appFiles = new LocalAppFiles($this->dockerClient, $this->env, $this->appsPath);
        $this->overrides = new LocalOverridesSync($this->env, $this->network, $this->appFiles);
        $this->projectTeardown = new LocalProjectTeardown($this->dockerClient, $this->compose, $this->appFiles);
        $this->composeUp = new LocalComposeUp($this->compose, $this->appFiles, $this->projectTeardown);
        $this->startStop = new LocalStartStop($this->dockerClient);
        $this->nginxWriter = new LocalNginxWriter($this->nginx, $this->appFiles);
    }

    public function deploy(array $app, callable $logger): array
    {
        // App impor dikelola di terminal proyek aslinya: Rames tidak boleh
        // menjalankan compose (lihat ImportedApp).
        ImportedApp::assertManageable($app, 'Deploy');

        $project = $app['name'];
        $dir = $this->appFiles->appDir($app);
        $files = $this->appFiles->resolveComposeFiles($app, $dir);

        // fail-fast: cek prasyarat tulis Nginx SEBELUM build yang lama — hanya
        // untuk app yang port-nya akan di-proxy ke domain (lihat method).
        $this->nginxWriter->ensureNginxPrecondition($app, $dir, $files);

        // Sinkronkan managed env file + override env + external networks lalu
        // HITUNG ULANG daftar file (override generated yang baru ditulis wajib
        // ikut terkirim ke `docker compose -f …`).
        $files = $this->overrides->syncManagedOverrides($app, $dir, $files);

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
        $dir = $this->appFiles->appDir($app);
        $files = $this->appFiles->resolveComposeFiles($app, $dir);
        $this->nginxWriter->ensureNginxPrecondition($app, $dir, $files);

        $branch = $app['branch'] ?? 'main';
        $git = new GitService();

        $logger('pull', 'git pull --ff-only ...');
        // Re-attach branch dulu bila HEAD detached (sisa rollback), agar pull valid.
        $git->ensureBranch($dir, $branch);
        $git->pull($dir, $branch, $this->appFiles->appSshKeyPath($app));

        // Sinkronkan override terkelola lalu hitung ulang daftar file.
        $files = $this->overrides->syncManagedOverrides($app, $dir, $files);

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
        $dir = $this->appFiles->appDir($app);
        $files = $this->appFiles->resolveComposeFiles($app, $dir);
        $this->nginxWriter->ensureNginxPrecondition($app, $dir, $files);

        $git = new GitService();

        // Versi aktif saat ini — dijadikan target restore bila rollback gagal.
        $prevRef = $git->revParse($dir);
        if ($ref === $prevRef) {
            throw new RuntimeException('Ref yang dipilih sama dengan versi yang sedang aktif.');
        }

        $logger('rollback', "Mengembalikan source ke {$ref} ...");
        try {
            $git->fetchSha($dir, $ref, $this->appFiles->appSshKeyPath($app));
            $git->checkout($dir, $ref);

            // Sinkronkan override terkelola lalu hitung ulang daftar file —
            // `$files` hasilnya juga dipakai jalur fallback restore di bawah.
            $files = $this->overrides->syncManagedOverrides($app, $dir, $files);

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
        $dir = $this->appFiles->appDir($app);
        $files = $this->appFiles->resolveComposeFiles($app, $dir);
        $this->nginxWriter->ensureNginxPrecondition($app, $dir, $files);

        $git = new GitService();
        $previousSha = $git->revParse($dir);
        $previousBranch = $git->currentBranch($dir);
        $previousMetadataBranch = (string) ($app['branch'] ?? '');
        $managedOverrides = $this->overrides->captureUntrackedManagedOverrides($dir, $git);

        $logger('branch', 'Mengambil branch remote "' . $branch . '" ...');
        try {
            $this->overrides->removeManagedOverrides($dir, $managedOverrides);
            $git->switchBranch($dir, $branch, $this->appFiles->appSshKeyPath($app));
            $this->overrides->restoreManagedOverrides($dir, $managedOverrides);

            $files = $this->overrides->syncManagedOverrides($app, $dir, $files);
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
                $this->overrides->restoreManagedOverrides($dir, $managedOverrides);
                $restoreFiles = $this->overrides->syncManagedOverrides($app, $dir, $files);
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
            $this->startStop->stopImportedContainers((string) ($app['name'] ?? ''));

            return;
        }

        $dir = $this->appFiles->appDir($app);
        $this->compose->stop($app['name'], $dir, $this->appFiles->resolveComposeFiles($app, $dir), $this->appFiles->appEnvFile($app));
    }

    public function ensureWritable(): void
    {
        $this->nginx->ensureWritable();
    }

    public function start(array $app): void
    {
        if (ImportedApp::isImported($app)) {
            $this->startStop->startImportedContainers((string) ($app['name'] ?? ''));

            return;
        }

        $dir = $this->appFiles->appDir($app);
        $this->compose->start($app['name'], $dir, $this->appFiles->resolveComposeFiles($app, $dir), $this->appFiles->appEnvFile($app));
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
        $dir = $this->appFiles->appDir($app);
        $files = $this->appFiles->resolveComposeFiles($app, $dir);
        $this->nginxWriter->ensureNginxPrecondition($app, $dir, $files);

        // Fail-fast: file compose wajib ada (kalau tidak, `up -d` akan mengeluh
        // dengan pesan docker yang tidak informatif untuk user).
        ComposeSource::requireMainFile($dir, $app);

        // Sinkronkan override terkelola lalu hitung ulang daftar file
        // (override env yang baru ditulis wajib ikut ke `up`).
        $files = $this->overrides->syncManagedOverrides($app, $dir, $files);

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
        $dir = $this->appFiles->appDir($app);
        $files = $this->appFiles->resolveComposeFiles($app, $dir);

        // Sinkronkan override terkelola lalu hitung ulang daftar file: di server
        // agent entri `docker-compose.override.env.yml` sudah ada di metadata
        // app, padahal berkasnya baru ditulis di sini — tanpa hitung ulang,
        // `filterMissingGenerated()` membuangnya dan `up` berjalan TANPA env.
        $files = $this->overrides->syncManagedOverrides($app, $dir, $files);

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
        $dir = $this->appFiles->appDir($app);
        $files = $this->appFiles->resolveComposeFiles($app, $dir);

        ResourceLimits::sync($app, $dir, $files, ComposeOverrides::forApp($app, $dir));
        $files = $this->appFiles->resolveComposeFiles($app, $dir);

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
        $dir = $this->appFiles->appDir($app);
        $files = $this->appFiles->resolveComposeFiles($app, $dir);
        $this->nginxWriter->ensureNginxPrecondition($app, $dir, $files);

        // Sinkronkan override terkelola (env/network/nama/limits) lalu hitung
        // ulang daftar file: di server agent entri override env/limits sudah ada
        // di metadata app padahal berkasnya baru ditulis di sini.
        $files = $this->overrides->syncManagedOverrides($app, $dir, $files);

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
        $this->projectTeardown->teardown($app, $preserveVolumes, $logger);

        // Config Nginx baru dibuang setelah down + sapuan selesai (urutan efek
        // samping dipertahankan seperti sebelumnya).
        $this->removeNginxConfig($app);
    }

    /**
     * Siapkan source bind mount compose (lihat ComposeBinds) lalu jalankan
     * `docker compose up` — implementasi ada di {@see LocalComposeUp}.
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
        $this->composeUp->up($project, $app, $dir, $files, $build, $logger);
    }

    /**
     * Nama-nama named volume milik project compose (untuk modal delete).
     *
     * @return array<int,string>
     */
    public function getProjectVolumes(string $project): array
    {
        return $this->appFiles->volumeNamesForProject($project);
    }

    public function getContainers(string $project): array
    {
        // Bentuk container dipetakan di satu tempat (`AppContainers`) supaya app
        // impor & app terkelola tampil identik.
        return AppContainers::fromEngineRows($this->dockerClient->listContainersForProject($project));
    }

    public function renderNginxConfig(array $app): string
    {
        return $this->nginxWriter->renderNginxConfig($app);
    }

    public function writeNginxConfig(array $app): void
    {
        // Renderer diserahkan dari sini supaya override `renderNginxConfig()`
        // (dipakai test & subclass) tetap dihormati.
        $this->nginxWriter->writeNginxConfig($app, fn (array $a): string => $this->renderNginxConfig($a));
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

    public function removeNginxConfig(array $app): void
    {
        $this->nginxWriter->removeNginxConfig($app);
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
}
