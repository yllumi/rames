<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Docker\AppPorts;
use app\library\Docker\DockerClient;
use Symfony\Component\Yaml\Yaml;

/**
 * Helper path & berkas untuk deployer lokal.
 *
 * Menyelesaikan direktori kerja app, daftar compose file siap pakai, path
 * managed env file / SSH key, host port primary (target `proxy_pass`), dan
 * daftar named volume project. Tanpa state lintas-pemakaian: seluruh data
 * datang dari parameter atau disk.
 */
final class LocalAppFiles
{
    public function __construct(
        private readonly DockerClient $dockerClient,
        private readonly EnvManager $env,
        private readonly string $appsPath,
    ) {
    }

    /**
     * Direktori kerja app — lewat {@see AppDirectory} agar app mode folder
     * project memakai folder milik user (deploy in-place), sedangkan app lain
     * tetap `apps_path/{name}` (perilaku lama).
     */
    public function appDir(array $app): string
    {
        return AppDirectory::of($app, $this->appsPath);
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
    public function resolveComposeFiles(array $app, string $dir): array
    {
        $files = $app['compose_files'] ?? ['docker-compose.yml'];
        if (is_dir($dir)) {
            $this->repairStaleOverrides($dir, $files, ComposeOverrides::forApp($app, $dir));
        }
        return ComposeSource::filterMissingGenerated($dir, $files);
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
     * Nama-nama named volume milik project compose (deteksi via Engine API).
     *
     * @return array<int,string>
     */
    public function volumeNamesForProject(string $project): array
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
    public function appEnvFile(array $app): ?string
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
    public function appSshKeyPath(array $app): ?string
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
    public function primaryHostPort(array $app): int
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
