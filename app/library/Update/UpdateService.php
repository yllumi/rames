<?php
declare(strict_types=1);

namespace app\library\Update;

use app\library\Docker\DockerClient;
use app\library\Support\ProcessRunner;
use RuntimeException;

/**
 * Orkestrasi self-update dashboard (docs/SPECS.md §7.8 / docs/ARCHITECTURE.md §5.14).
 *
 * Masalah inti: proses yang menjalankan update adalah proses DI DALAM container
 * yang akan di-recreate oleh `docker compose up -d --build` — ia mematikan
 * dirinya sendiri di tengah pekerjaan (container lama di-stop lebih dulu,
 * sehingga kegagalan di jendela itu meninggalkan dashboard mati). Karena itu
 * update dijalankan oleh **helper container terpisah** (`docker run -d`, bukan
 * bagian compose project, lihat {@see UpdateHelperCommand}) yang tetap hidup saat
 * dashboard di-recreate — pola yang sama seperti `NginxReloader` (Docker socket
 * host).
 *
 * Helper berjalan sebagai **uid/gid pemilik direktori repo**: `git pull` sebagai
 * root meninggalkan berkas milik root di repo milik user host, dan git menolak
 * repo ber-owner lain (`detected dubious ownership`). Instalasi yang seluruhnya
 * root hanya lolos lewat opt-in eksplisit `UPDATE_ALLOW_ROOT=true` dengan
 * kepemilikan repo + `.git` yang konsisten. Semua aturan, pemeriksaan, dan pesan
 * galatnya ada di {@see UpdateOwnership}.
 *
 * Kebenaran compose yang WAJIB diteruskan ke helper — berkas compose container
 * ini (`COMPOSE_FILE`/`COMPOSE_PROJECT_NAME`; tanpa `-f` yang benar `docker
 * compose` me-recreate service yang salah di server agent), env interpolasi
 * compose, network non-internal milik project compose, dan skema `/healthz`
 * internal — dikelola {@see UpdateComposeContext}.
 */
final class UpdateService implements UpdateRunner
{
    /** Aksi yang didukung. */
    public const MODES = ['update', 'rollback'];

    /** Nama container helper (prefiks). */
    public const HELPER_PREFIX = 'rames-self-update-';

    /** Skrip helper (di repo, dieksekusi di dalam helper container). */
    public const HELPER_SCRIPT = 'cli/self-update.sh';

    /** Penulis status dari helper (PHP mandiri, tanpa dependensi aplikasi). */
    public const REPORT_SCRIPT = 'cli/update-report.php';

    private ProcessRunner $runner;
    private DockerClient $docker;

    /** Klaster konteks compose/network/health helper ({@see UpdateComposeContext}). */
    private readonly UpdateComposeContext $composeContext;

    /** Klaster kepemilikan berkas & uid/gid helper ({@see UpdateOwnership}). */
    private readonly UpdateOwnership $ownership;

    /**
     * @param string        $branchOverride branch paksa (UPDATE_BRANCH), '' = dari HEAD
     * @param Closure|null  $ownerStat      seam uji: `(string $path): array{0:int|false,1:int|false}`
     *                                      pengganti `fileowner()`/`filegroup()` direktori repo
     *                                      (default: stat sungguhan). Dipakai uji untuk
     *                                      mensimulasikan repo milik root / stat gagal tanpa
     *                                      bergantung pada uid proses uji. Seam yang sama dipanggil
     *                                      dengan `<root>/.git` saat memeriksa konsistensi
     *                                      kepemilikan root (UPDATE_ALLOW_ROOT).
     */
    public function __construct(
        private readonly RepoInfo $repo,
        private readonly UpdateState $state,
        ?DockerClient $docker = null,
        ?ProcessRunner $runner = null,
        private readonly string $branchOverride = '',
        private readonly ?\Closure $ownerStat = null,
    ) {
        $this->docker = $docker ?? new DockerClient((string) config('deploy.docker_socket', '/var/run/docker.sock'), 10);
        $this->runner = $runner ?? new ProcessRunner();
        $this->composeContext = new UpdateComposeContext($this->docker);
        $this->ownership = new UpdateOwnership($this->repo, $this->ownerStat);
    }

    public function state(): UpdateState
    {
        return $this->state;
    }

    public function repo(): RepoInfo
    {
        return $this->repo;
    }

    // ==================================================================
    // Ringkasan untuk UI
    // ==================================================================

    /**
     * Data siap-pakai untuk panel di halaman /nginx.
     *
     * @param bool $withPreflight false = lewati pemeriksaan prasyarat (beberapa
     *             perintah git) — dipakai endpoint status yang dipoll saat update
     *             berjalan agar tidak membebani server tiap beberapa detik.
     * @return array<string,mixed>
     */
    public function panel(bool $withPreflight = true): array
    {
        $check = $this->state->check();
        $run = $this->state->run();
        $running = $this->state->isRunning($run);
        $stale = false;

        // Run yang tidak pernah dilaporkan helper (mis. helper mati mendadak)
        // ditutup di sini supaya UI tidak macet di status "sedang berjalan".
        if ($running && !$this->isHelperRunning((string) $run['id'])) {
            $this->state->finalize('error', 'Helper update berhenti tanpa melaporkan hasil — periksa log.', $this->ownership->repoUid(), $this->ownership->repoGid());
            $run = $this->state->run();
            $running = false;
            $stale = true;
        }

        $head = $check['head'] ?? null;
        if ($head === null && $this->repo->isRepo()) {
            $head = $this->repo->headCommit();
        }

        return [
            'enabled' => (bool) config('deploy.update_enabled', true),
            'check' => $check,
            'run' => $run,
            'running' => $running,
            'stale' => $stale,
            'head' => is_array($head) ? $head : null,
            'branch' => $check['branch'] !== '' ? $check['branch'] : (string) $this->repo->branch(),
            'logs' => $this->state->logs(10),
            'preflight' => $withPreflight ? $this->preflight() : null,
        ];
    }

    // ==================================================================
    // Preflight (tanpa efek samping)
    // ==================================================================

    /**
     * Pemeriksaan sebelum update dijalankan — gagal cepat dengan pesan jelas,
     * bukan di tengah `git pull`/build.
     *
     * @return array{ok:bool,errors:array<int,string>,warnings:array<int,string>,context:array,branch:string,local_sha:?string,running:bool}
     */
    public function preflight(): array
    {
        $errors = [];
        $warnings = [];

        if (!(bool) config('deploy.update_enabled', true)) {
            $errors[] = 'Fitur update dinonaktifkan (UPDATE_ENABLED=false).';
        }

        $context = $this->selfContext();
        if (!$context['ok']) {
            $errors[] = (string) $context['error'];
        }

        if (!$this->repo->isRepo()) {
            $errors[] = 'Direktori dashboard bukan repo Git: ' . $this->repo->root();
        }

        foreach ([self::HELPER_SCRIPT, self::REPORT_SCRIPT] as $script) {
            if (!is_file($this->repo->root() . '/' . $script)) {
                $errors[] = 'Berkas helper tidak ditemukan: ' . $script;
            }
        }

        if ($this->repo->isRepo() && $this->repo->gitVersion() === null) {
            $errors[] = 'Binary `git` tidak tersedia di container dashboard.';
        }

        $branch = trim($this->branchOverride) !== '' ? trim($this->branchOverride) : (string) $this->repo->branch();
        if ($branch === '') {
            $errors[] = 'HEAD repo tidak berada di branch (detached) — set UPDATE_BRANCH bila memang memakai detached HEAD.';
        }

        $changes = $this->repo->trackedChanges();
        if ($changes !== []) {
            $listing = array_map(static fn (array $e): string => $e['code'] . ' ' . $e['path'], array_slice($changes, 0, 5));
            $errors[] = 'Repo punya perubahan yang belum di-commit (' . count($changes) . ' berkas): '
                . implode(', ', $listing) . (count($changes) > 5 ? ', …' : '')
                . ' — commit/stash dulu; update selalu ditolak bila repo kotor.';
        }

        $untracked = $this->repo->untrackedFiles();
        if ($untracked !== []) {
            $warnings[] = count($untracked) . ' berkas belum dilacak git (mis. '
                . implode(', ', array_slice($untracked, 0, 3)) . ') — dibiarkan apa adanya; `git pull` akan menolak sendiri bila bentrok.';
        }

        $run = $this->state->run();
        $running = $this->state->isRunning($run) && $this->isHelperRunning((string) $run['id']);
        if ($running) {
            $errors[] = 'Masih ada update yang berjalan (sejak ' . ($run['started_at'] ?? '?') . ').';
        }

        if (!is_writable($this->repo->root())) {
            // Catatan: pemeriksaan ini lemah — ia dievaluasi sebagai **root**
            // (container dashboard berjalan sebagai root, `is_writable()` hampir
            // selalu true). Yang menentukan adalah blok kepemilikan di bawah.
            $errors[] = 'Repo tidak bisa ditulis oleh dashboard: ' . $this->repo->root();
        }

        // 1) Repo yang OWNER-nya campur: git sendiri menolaknya walau izin tulis
        //    cukup (`detected dubious ownership`). Diperiksa lebih dulu karena
        //    pesannya berbeda dari "tidak bisa ditulis" — dan karena urutan cek
        //    ini murni `fileowner`/`filegroup` (tanpa menjalankan git).
        $gitDirError = UpdateOwnership::gitDirOwnershipError($this->repo->root());
        if ($gitDirError !== null) {
            $errors[] = $gitDirError;
        }

        // 2) Kepemilikan repo: helper berjalan `--user <uid>:<gid>` = **pemilik
        //    direktori repo** (SPECS §7.8 / ARCHITECTURE §5.14) supaya berkas hasil
        //    pull tidak jadi milik root. Konsekuensinya repo — termasuk `.git` —
        //    WAJIB bisa ditulis oleh uid:gid itu; kalau tidak, helper sudah menyentuh
        //    repo (fetch/merge) lalu gagal di tengah jalan. Kepemilikan campuran
        //    (mis. `.git` root-owned sisa `sudo git …`) adalah penyebab klasiknya.
        //    Bila pemilik direktori repo TIDAK bisa dipakai (stat gagal atau uid 0
        //    = root), itu ditolak lebih dulu dengan pesan yang menyebut sebab +
        //    jalan keluar — dulu kasus ini hanya muncul sebagai kegagalan job
        //    ("Tidak bisa menentukan pemilik direktori repo (uid)") di `start()`.
        //    uid 0 hanya diloloskan bila UPDATE_ALLOW_ROOT=true (opt-in eksplisit)
        //    DAN kepemilikan konsisten (repo + `.git` sama-sama root).
        $allowRoot = $this->ownership->allowRootEnabled();
        $owner = $this->ownership->repoOwnerStat();
        $repoUid = $owner['uid'] === false ? 0 : (int) $owner['uid'];
        $repoGid = $owner['gid'] === false ? 0 : (int) $owner['gid'];
        $ownerError = $this->repo->isRepo()
            ? UpdateOwnership::repoOwnerUnusableError(
                $this->repo->root(),
                $owner['uid'],
                $owner['gid'],
                $allowRoot,
                $allowRoot && $repoUid === 0 ? $this->ownership->gitDirOwnerUid() : null
            )
            : null;
        if ($ownerError !== null) {
            $errors[] = $ownerError;
        }

        // Cek izin tulis hanya relevan untuk helper NON-root: uid 0 boleh menulis
        // apa pun, jadi daftar "path yang tidak bisa ditulis" tidak bermakna.
        if ($this->repo->isRepo() && $ownerError === null && $repoUid > 0) {
            $offenders = UpdateOwnership::unwritableHelperPaths($this->repo->root(), $repoUid, $repoGid);
            if ($offenders !== []) {
                $errors[] = 'Repo tidak bisa ditulis oleh helper update (uid:gid '
                    . $repoUid . ':' . $repoGid . '): ' . implode(', ', $offenders)
                    . '. Helper self-update berjalan sebagai pemilik direktori repo, sehingga repo — termasuk `.git` — '
                    . 'wajib milik uid:gid itu (kepemilikan campuran, mis. `.git` milik root sisa `sudo git …`, '
                    . 'membuat `git fetch` gagal menulis object: "insufficient permission for adding an object to repository database"). '
                    . 'Perbaiki di host: sudo chown -R ' . $repoUid . ':' . $repoGid . ' ' . $this->repo->root();
            }
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
            'context' => $context,
            'branch' => $branch,
            'local_sha' => $this->repo->sha(),
            'running' => $running,
        ];
    }

    // ==================================================================
    // Menjalankan update
    // ==================================================================

    /**
     * Spawn helper update (mode `update` atau `rollback`) — detached, request
     * langsung kembali dan progres dipantau lewat `GET /api/update/status`.
     *
     * @return array{id:string,container:string,mode:string,old_sha:?string,target_sha:?string,log:string}
     */
    public function start(string $mode, string $actor): array
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new RuntimeException('Mode update tidak dikenali: ' . $mode);
        }

        $preflight = $this->preflight();
        if (!$preflight['ok']) {
            throw new RuntimeException(implode(' ', $preflight['errors']));
        }

        $context = $preflight['context'];
        $oldSha = (string) ($preflight['local_sha'] ?? '');
        $targetSha = '';

        if ($mode === 'rollback') {
            // Rollback hanya tersedia tepat setelah UPDATE yang berhasil: targetnya
            // adalah versi yang digantikan update tersebut. Run yang gagal tidak
            // boleh jadi target (itu akan "me-rollback" ke versi yang sudah terbukti
            // tidak sehat).
            $previous = $this->state->run();
            $candidate = (string) ($previous['old_sha'] ?? '');
            if ($previous['result'] !== 'success' || $previous['mode'] !== 'update' || !self::isSha($candidate)) {
                throw new RuntimeException('Rollback hanya tersedia setelah update yang berhasil (versi sebelumnya tidak diketahui).');
            }
            $targetSha = $candidate;
        }

        // Sabuk pengaman terakhir (preflight sudah menolak lebih dulu dengan pesan
        // yang sama): pastikan TIDAK ADA efek samping sebelum uid:gid helper jelas.
        // uid 0 = root SAH hanya bila UPDATE_ALLOW_ROOT=true dan kepemilikan repo
        // konsisten (repo + `.git` sama-sama root) — helper lalu berjalan `--user 0:0`.
        $allowRoot = $this->ownership->allowRootEnabled();
        $owner = $this->ownership->repoOwnerStat();
        $uid = $owner['uid'] === false ? 0 : (int) $owner['uid'];
        $gid = $owner['gid'] === false ? 0 : (int) $owner['gid'];
        $ownerError = UpdateOwnership::repoOwnerUnusableError(
            $this->repo->root(),
            $owner['uid'],
            $owner['gid'],
            $allowRoot,
            $allowRoot && $uid === 0 ? $this->ownership->gitDirOwnerUid() : null
        );
        if ($uid <= 0 && ($ownerError !== null || !$allowRoot)) {
            throw new RuntimeException(
                $ownerError
                    ?? 'Tidak bisa menentukan pemilik direktori repo ' . $this->repo->root()
                        . ' (uid:gid ' . UpdateOwnership::ownerLabel($owner['uid'], $owner['gid'])
                        . ') — update dibatalkan agar kepemilikan berkas tidak rusak.'
            );
        }

        $id = date('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $logName = $id . '.log';
        $runDir = (string) config('deploy.update_run_dir', runtime_path('logs/update'));

        $this->state->prepareRunDir($uid, $gid);

        $plan = [
            'id' => $id,
            'mode' => $mode,
            'root' => $this->repo->root(),
            'branch' => (string) $preflight['branch'],
            'project' => (string) $context['project'],
            'service' => (string) $context['service'],
            // Berkas compose yang dipakai (diagnosis: tanpa `-f` yang benar helper
            // bisa me-recreate service template dashboard di server agent).
            'compose_files' => array_values((array) ($context['compose_files'] ?? [])),
            // Dicatat di plan supaya helper bisa menuliskannya ke log: kegagalan
            // jaringan (DNS/egress) tanpa jejak network hampir mustahil didiagnosis.
            'network' => (string) $context['network'],
            'dns' => array_values((array) $context['dns']),
            'old_sha' => $oldSha,
            'target_sha' => $targetSha,
            // Image dashboard saat ini (dipakai helper untuk `docker run --user 0`
            // saat memperbaiki kepemilikan `vendor/` yang dibuat bootstrap root).
            'image' => (string) ($context['image'] ?? ''),
            // `true` bila `vendor/` ada tetapi tidak bisa ditulis uid:gid helper
            // (mis. dibuat `composer install` di container dashboard yang berjalan
            // sebagai root). Helper akan chown lewat container root sebelum composer.
            'vendor_owner_repair' => UpdateOwnership::needsVendorOwnerRepair($this->repo->root(), $uid, $gid),
            'health_url' => (string) $this->composeContext->healthUrl($context),
            'health_timeout' => (int) config('deploy.update_health_timeout', 180),
            'rollback_timeout' => (int) config('deploy.update_rollback_timeout', 180),
            'run_dir' => rtrim($runDir, '/'),
            'log_file' => rtrim($runDir, '/') . '/' . $logName,
            'actor' => $actor,
        ];

        $planFile = rtrim($runDir, '/') . '/' . $id . '.plan.json';
        $this->writePlan($planFile, $plan);

        $this->state->startRun([
            'id' => $id,
            'mode' => $mode,
            'stage' => 'starting',
            'message' => 'Menjalankan helper update…',
            'result' => null,
            'error' => null,
            'started_at' => date('c'),
            'finished_at' => null,
            'old_sha' => $oldSha !== '' ? $oldSha : null,
            'target_sha' => $targetSha !== '' ? $targetSha : null,
            'actor' => $actor,
            'log' => $logName,
            'health_url' => $plan['health_url'],
            'rollback_from' => $mode === 'update' ? ($oldSha !== '' ? $oldSha : null) : null,
        ], $uid, $gid);

        $container = self::HELPER_PREFIX . $id;
        $command = self::buildHelperCommand([
            'image' => (string) ($context['image'] !== '' ? $context['image'] : config('deploy.update_image', '')),
            'container' => $container,
            'network' => (string) $context['network'],
            'dns' => (array) $context['dns'],
            'uid' => $uid,
            'gid' => $gid,
            'group_add' => $this->ownership->socketGid(),
            // Interpolasi compose yang efektif (AGENT_PORT_PUBLISH, NGINX_*, …)
            // + berkas compose container ini (COMPOSE_FILE/COMPOSE_PROJECT_NAME)
            // diteruskan sebagai env helper supaya recreate tidak kembali ke
            // default installer dan tidak memakai template compose yang salah.
            'env' => UpdateComposeContext::helperEnv($context),
            'root' => $this->repo->root(),
            'script' => $this->repo->root() . '/' . self::HELPER_SCRIPT,
            'report' => $this->repo->root() . '/' . self::REPORT_SCRIPT,
            'plan' => $planFile,
            'socket' => (string) config('deploy.docker_socket', '/var/run/docker.sock'),
            'docker_binary' => (string) config('deploy.docker_binary', 'docker'),
        ]);

        $result = $this->runner->run($command, null, 60);
        if ($result['code'] !== 0) {
            $message = trim($result['stderr'] !== '' ? $result['stderr'] : $result['stdout']);
            $this->state->finalize('error', 'Gagal menjalankan helper update: ' . ($message !== '' ? $message : 'tanpa pesan'), $uid, $gid);
            throw new RuntimeException('Gagal menjalankan helper update: ' . ($message !== '' ? $message : 'tanpa pesan'));
        }

        return [
            'id' => $id,
            'container' => $container,
            'mode' => $mode,
            'old_sha' => $oldSha !== '' ? $oldSha : null,
            'target_sha' => $targetSha !== '' ? $targetSha : null,
            'log' => $logName,
        ];
    }

    /**
     * Perintah `docker run` helper — delegasi tipis, satu sumber argv di
     * {@see UpdateHelperCommand::build()} (array, tanpa shell).
     *
     * @param array<string,mixed> $spec
     * @return array<int,string>
     */
    public static function buildHelperCommand(array $spec): array
    {
        return UpdateHelperCommand::build($spec);
    }

    // ==================================================================
    // Konteks container dashboard (untuk helper)
    // ==================================================================

    /**
     * Identitas container dashboard (dibaca dari Engine API saat container ini
     * meng-inspect dirinya sendiri) — dipakai helper untuk me-recreate dirinya
     * tanpa nama project/service yang di-hardcode.
     *
     * @return array{ok:bool,error:?string,id:string,name:string,image:string,project:string,service:string,network:string,dns:array<int,string>,env:array<string,string>,compose_files:array<int,string>}
     */
    public function selfContext(): array
    {
        $empty = [
            'ok' => false,
            'error' => null,
            'id' => '',
            'name' => '',
            'image' => '',
            'project' => '',
            'service' => '',
            'network' => '',
            'dns' => [],
            'env' => [],
            'compose_files' => [],
        ];

        $id = (string) (gethostname() ?: '');
        if ($id === '') {
            $id = (string) config('deploy.dashboard_container', 'rames-webman');
        }

        try {
            $inspect = $this->docker->inspectContainer($id);
        } catch (\Throwable $e) {
            $empty['error'] = 'Tidak bisa membaca identitas container dashboard dari Docker Engine: ' . $e->getMessage();

            return $empty;
        }

        $labels = is_array($inspect['Config']['Labels'] ?? null) ? $inspect['Config']['Labels'] : [];
        $networks = is_array($inspect['NetworkSettings']['Networks'] ?? null) ? $inspect['NetworkSettings']['Networks'] : [];
        $attached = array_values(array_map('strval', array_keys($networks)));
        $project = (string) ($labels['com.docker.compose.project'] ?? '');
        $composeFiles = UpdateComposeContext::resolveComposeFiles(
            (string) ($labels['com.docker.compose.project.config_files'] ?? ''),
            (string) ($labels['com.docker.compose.project.working_dir'] ?? ''),
            $this->repo->root(),
            $project
        );
        $network = UpdateComposeContext::chooseHelperNetwork($attached, $this->composeContext->internalNetworkFlags($attached), $project);

        $context = [
            'ok' => true,
            'error' => null,
            'id' => $id,
            'name' => ltrim((string) ($inspect['Name'] ?? ''), '/'),
            'image' => (string) ($inspect['Config']['Image'] ?? ''),
            'project' => $project,
            'service' => (string) ($labels['com.docker.compose.service'] ?? ''),
            'network' => $network,
            'dns' => array_values(array_filter(array_map('strval', (array) ($inspect['HostConfig']['Dns'] ?? [])))),
            // Nilai interpolasi compose yang saat ini efektif — diteruskan helper
            // sebagai `-e NAME=value` supaya recreate tidak kembali ke default
            // (lihat UpdateComposeContext::COMPOSE_ENV_ALLOWLIST).
            'env' => UpdateComposeContext::composeEnvFromInspect($inspect),
            // Berkas compose yang SAMA dengan yang dipakai container ini. Helper
            // WAJIB memakai daftar ini (`COMPOSE_FILE`): tanpa `-f`, `docker
            // compose` di `--project-directory` memilih `docker-compose.yml`
            // default — di server agent itu template DASHBOARD, sehingga helper
            // mengganti container agent (`rames-agent`) dengan container
            // dashboard (`rames-webman`) dan agent hilang.
            'compose_files' => $composeFiles,
        ];

        // Fail-fast paling awal: berkas compose yang salah/tidak ada bersifat
        // DESTRUKTIF (service yang di-recreate bukan milik instalasi ini).
        $composeError = UpdateComposeContext::composeFilesError($composeFiles);
        if ($composeError !== null) {
            $context['error'] = $composeError;
            $context['ok'] = false;

            return $context;
        }

        if ($context['image'] === '') {
            $context['image'] = (string) config('deploy.update_image', '');
        }
        if ($context['name'] === '') {
            $context['error'] = 'Nama container dashboard tidak terbaca dari Docker Engine.';
            $context['ok'] = false;

            return $context;
        }
        if ($context['project'] === '' || $context['service'] === '') {
            $context['error'] = 'Container dashboard tidak punya label compose (project/service) — update dari dashboard tidak didukung untuk instalasi ini.';
            $context['ok'] = false;

            return $context;
        }
        if ($context['network'] === '') {
            $context['error'] = $attached === []
                ? 'Container dashboard tidak terhubung ke network apa pun — helper tidak bisa menghubungi endpoint /healthz.'
                : 'Tidak ada network helper yang layak di antara network container dashboard (' . implode(', ', $attached) . '): '
                    . 'helper butuh network NON-internal milik project compose dashboard (biasanya '
                    . ($project !== '' ? $project . '_default' : '<project>_default') . '). '
                    . 'Network `internal: true` tidak punya akses keluar (`git fetch` gagal: "Could not resolve host"), '
                    . 'sedangkan network milik project lain tidak memuat container dashboard setelah recreate (health-check gagal).';
            $context['ok'] = false;

            return $context;
        }

        return $context;
    }

    // ==================================================================
    // Delegasi konteks compose (UpdateComposeContext)
    //
    // Badan metode di bawah ini DULU tinggal di kelas ini; kini dipindah ke
    // kelas klaster di namespace yang sama. Nama, signature, dan perilakunya
    // TIDAK berubah karena controller, worker, dan uji memanggilnya lewat FQCN
    // `UpdateService`.
    // ==================================================================

    /** @see UpdateComposeContext::resolveComposeFiles() */
    public static function resolveComposeFiles(string $labelFiles, string $workingDir, string $root, string $project): array
    {
        return UpdateComposeContext::resolveComposeFiles($labelFiles, $workingDir, $root, $project);
    }

    /** @see UpdateComposeContext::helperEnv() */
    public static function helperEnv(array $context): array
    {
        return UpdateComposeContext::helperEnv($context);
    }

    /** @see UpdateComposeContext::chooseHelperNetwork() */
    public static function chooseHelperNetwork(array $attached, array $internal, string $project): string
    {
        return UpdateComposeContext::chooseHelperNetwork($attached, $internal, $project);
    }

    /** @see UpdateComposeContext::healthUrl() */
    public function healthUrl(array $context): string
    {
        return $this->composeContext->healthUrl($context);
    }

    /**
     * ID container helper yang sedang hidup (untuk deteksi run yang macet).
     */
    public function isHelperRunning(string $runId): bool
    {
        if ($runId === '') {
            return false;
        }
        try {
            $containers = $this->docker->listContainers(['name' => [self::HELPER_PREFIX . $runId]]);
        } catch (\Throwable) {
            // Engine tidak terjangkau → anggap tidak ada helper; run akan
            // ditutup sebagai error oleh panel() (fail-safe, bukan macet).
            return false;
        }

        foreach ($containers as $container) {
            $names = array_map(static fn ($n): string => ltrim((string) $n, '/'), (array) ($container['Names'] ?? []));
            if (in_array(self::HELPER_PREFIX . $runId, $names, true)) {
                return true;
            }
        }

        return false;
    }

    // ==================================================================
    // Delegasi kepemilikan berkas (UpdateOwnership)
    //
    // Badan metode di bawah ini DULU tinggal di kelas ini; kini dipindah ke
    // kelas klaster di namespace yang sama. Nama, signature, dan perilakunya
    // TIDAK berubah (dipakai preflight, start(), serta uji kepemilikan).
    // ==================================================================

    /** @see UpdateOwnership::repoOwnerStat() */
    public function repoOwnerStat(): array
    {
        return $this->ownership->repoOwnerStat();
    }

    /** @see UpdateOwnership::repoUid() */
    public function repoUid(): int
    {
        return $this->ownership->repoUid();
    }

    /** @see UpdateOwnership::repoGid() */
    public function repoGid(): int
    {
        return $this->ownership->repoGid();
    }

    /** @see UpdateOwnership::socketGid() */
    public function socketGid(): int
    {
        return $this->ownership->socketGid();
    }

    /** @see UpdateOwnership::gitDirOwnershipError() */
    public static function gitDirOwnershipError(string $root): ?string
    {
        return UpdateOwnership::gitDirOwnershipError($root);
    }

    /** @see UpdateOwnership::repoOwnerUnusableError() */
    public static function repoOwnerUnusableError(
        string $root,
        int|false $uid,
        int|false $gid,
        bool $allowRoot = false,
        int|false|null $gitUid = null,
    ): ?string {
        return UpdateOwnership::repoOwnerUnusableError($root, $uid, $gid, $allowRoot, $gitUid);
    }

    /** @see UpdateOwnership::needsVendorOwnerRepair() */
    public static function needsVendorOwnerRepair(string $root, int $uid, int $gid): bool
    {
        return UpdateOwnership::needsVendorOwnerRepair($root, $uid, $gid);
    }

    /** @see UpdateOwnership::helperWritablePaths() */
    public static function helperWritablePaths(string $root): array
    {
        return UpdateOwnership::helperWritablePaths($root);
    }

    /** @see UpdateOwnership::unwritableHelperPaths() */
    public static function unwritableHelperPaths(string $root, int $uid, int $gid): array
    {
        return UpdateOwnership::unwritableHelperPaths($root, $uid, $gid);
    }

    /** @see UpdateOwnership::canUidWritePath() */
    public static function canUidWritePath(string $path, int $uid, int $gid): bool
    {
        return UpdateOwnership::canUidWritePath($path, $uid, $gid);
    }

    // ==================================================================
    // Util
    // ==================================================================

    public static function isSha(string $value): bool
    {
        return preg_match('/^[0-9a-f]{7,64}$/i', trim($value)) === 1;
    }

    /**
     * @param array<string,mixed> $plan
     */
    private function writePlan(string $path, array $plan): void
    {
        $json = json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('Gagal meng-encode rencana update.');
        }
        if (@file_put_contents($path, $json . "\n", LOCK_EX) === false) {
            throw new RuntimeException('Gagal menulis rencana update: ' . $path);
        }
        @chmod($path, 0644);
    }
}
