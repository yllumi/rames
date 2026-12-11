<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Backup\ResticRunner;
use app\library\Backup\VolumeStateGuard;
use app\library\Deploy\AppDirectory;
use app\library\Deploy\ComposeBinds;
use app\library\Deploy\ComposeSource;
use app\library\Support\ProcessRunner;
use Closure;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Migrasi **berkas direktori app** yang di-bind mount (relokasi fase 4a).
 *
 * Yang dipindahkan hanya path yang sudah dideklarasikan compose sebagai bind
 * (service `volumes:` atau named volume `driver_opts.device`) dan berada **di
 * dalam** direktori app (`AppDirectory::of()`). Path di luar direktori app
 * (absolut/user path), path `~`, atau source yang variabelnya tak dikenal
 * **ditolak fail-fast** dengan daftar path — tidak ada tebakan.
 *
 *  - `push()` di server sumber: backup `/data/<rel>` (bind
 *    `<appDir>:/data:ro`) dengan tag `kind:files` + `migration:<id>` +
 *    `app:<name>`. Pada mode bind, `.git/` dikecualikan (path enumerasi tidak
 *    menyertakannya; bila bind menunjuk direktori app itu sendiri,
 *    `--exclude .git` dipakai) karena target `migrate` hanya data bind.
 *  - `pull()` di server tujuan: restore snapshot `kind:files` dengan
 *    `--target / --include /data/<rel>` (**tanpa** `--delete`) sehingga
 *    hanya path yang sama yang tersentuh. Target **wajib `/`**: restic
 *    mereproduksi path absolut snapshot (`/data/<rel>`), dan karena `/data`
 *    adalah mount `<appDir>`, hasilnya kembali ke `<appDir>/<rel>`. Target
 *    `/data` akan menghasilkan `<appDir>/data/<rel>` (dobel) — jangan dipakai.
 *
 * **Mode direktori penuh (`$includeAppDir = true`)** — dipakai `localize` pada
 * host yang sama. Di sana root app **server agent** (`<apps_path agent>/<name>`)
 * dan root app **lokal** (`<apps_path dashboard>/<name>`) adalah dua direktori
 * berbeda; container dashboard hanya me-mount `${PWD}` (direktori instalasi
 * dashboard), jadi tidak bisa menyalin langsung dari direktori agent. Satu-
 * satunya jalur adalah snapshot restic lewat agent. Karena itu rencana berkas
 * mode ini adalah **seluruh direktori app** — satu path relatif `''`
 * (container path `/data`) — bukan daftar bind.
 *
 * Aturan `.git` pada mode direktori penuh **berbeda per jenis app**
 * ({@see ComposeSource::isCompose()}):
 *  - **App mode compose** (tanpa repo Git): `.git` tetap dikecualikan — tidak
 *    ada riwayat Git yang perlu ikut.
 *  - **App berbasis repo Git**: `.git` **ikut** di-snapshot (tanpa
 *    `--exclude .git`). Direktori tujuan yang berisi berkas tanpa `.git`
 *    ditolak `AgentArtifactMaterializer::ensureRepoClone()` sebagai "bukan
 *    clone git (tanpa remote)", dan `LocalDeployer::rebuild()` memanggil
 *    `git pull` yang butuh remote — jadi riwayat/remote wajib pindah.
 *    Biayanya snapshot membesar (riwayat `.git`), tetapi tanpa itu app tidak
 *    bisa di-rebuild/rollback di tujuan.
 *
 * Path di luar direktori app (`plan()['outside']`) tetap ditolak fail-fast.
 * Mode ini **tidak** boleh menghasilkan `status: skipped`: direktori app yang
 * tidak ada adalah galat (bukan alasan melewati berkas). Default `false`
 * mempertahankan perilaku `migrate` (hanya bind di dalam direktori app; app
 * tanpa bind dilewati).
 *
 * Kedua operasi menolak berjalan selama masih ada container project yang hidup
 * (`VolumeStateGuard`). Snapshot sumber read-only; data sumber tidak diubah.
 */
final class MigrationFiles
{
    private readonly ?string $appsPath;

    private readonly ?MigrationRepo $repo;

    private readonly ?VolumeStateGuard $guard;

    private readonly ?ProcessRunner $process;

    private readonly ?Closure $logger;

    /**
     * @param string|null           $appsPath akar direktori app (null = `deploy.apps_path`)
     * @param MigrationRepo|null    $repo
     * @param VolumeStateGuard|null $guard
     * @param ProcessRunner|null    $process
     * @param callable|null         $logger callable(string $stage, string $message): void
     */
    public function __construct(
        ?string $appsPath = null,
        ?MigrationRepo $repo = null,
        ?VolumeStateGuard $guard = null,
        ?ProcessRunner $process = null,
        ?callable $logger = null,
    ) {
        $this->appsPath = $appsPath;
        $this->repo = $repo;
        $this->guard = $guard;
        $this->process = $process;
        $this->logger = $logger !== null ? Closure::fromCallable($logger) : null;
    }

    /**
     * Rencana path berkas: path relatif di dalam direktori app + daftar path
     * yang tidak bisa dipindahkan otomatis (di luar direktori app/tak dikenal).
     *
     * Tanpa I/O tulis, tanpa Engine — aman dipakai preflight `--dry-run`.
     *
     * @param array<string,mixed> $app
     * @return array{dir:string,paths:array<int,string>,outside:array<int,string>}
     */
    public function plan(array $app): array
    {
        $dir = rtrim(AppDirectory::of($app, $this->appsPath), '/');
        if ($dir === '' || $dir === '/') {
            return ['dir' => $dir, 'paths' => [], 'outside' => []];
        }

        $files = $this->composeFiles($app, $dir);
        $env = ['PWD' => $dir] + array_map('strval', (array) ($app['env'] ?? []));

        $paths = [];
        $outside = [];
        foreach (ComposeBinds::collect($dir, $files, $env) as $bind) {
            $path = rtrim((string) ($bind['path'] ?? ''), '/');
            $raw = trim((string) ($bind['raw'] ?? ''));
            if ($path === '' || !self::insideDir($dir, $path)) {
                if ($raw !== '') {
                    $outside[$raw] = $raw;
                }
                continue;
            }

            $rel = $path === $dir ? '' : substr($path, strlen($dir) + 1);
            if (str_contains($rel, '..') || str_starts_with($rel, '/')) {
                $outside[$raw !== '' ? $raw : $path] = $raw !== '' ? $raw : $path;
                continue;
            }

            $paths[$rel] = $rel;
        }

        // Source yang tidak bisa di-resolve `ComposeBinds` (variabel tak dikenal,
        // `~`) tidak boleh ditebak: laporkan sebagai path yang tidak didukung.
        foreach ($this->unresolvedSources($files, $env) as $raw) {
            $outside[$raw] = $raw;
        }

        $paths = array_values($paths);
        sort($paths, SORT_STRING);
        $outside = array_values($outside);

        return ['dir' => $dir, 'paths' => $paths, 'outside' => $outside];
    }

    /**
     * Gagal-fast bila ada path yang tidak bisa dipindahkan otomatis.
     *
     * @param array<string,mixed> $app
     * @throws RuntimeException daftar path disertakan (tidak menebak/menyentuh data)
     */
    public function assertMovable(array $app): void
    {
        $plan = $this->plan($app);
        if ($plan['outside'] === []) {
            return;
        }

        throw new RuntimeException(
            'Berkas app tidak bisa dipindahkan otomatis: ada path di luar direktori app atau source yang tidak bisa '
            . 'di-resolve — ' . implode(', ', $plan['outside'])
            . '. Pindahkan data itu manual, atau jalankan migrasi dengan --no-data.'
        );
    }

    /**
     * Backup berkas direktori app ke repo migrasi.
     *
     * `$includeAppDir = true` mem-backup **seluruh direktori app** (satu target
     * `/data`) alih-alih hanya bind yang dideklarasikan compose. Direktori app
     * yang tidak ada adalah galat — mode ini tidak pernah `skipped`.
     *
     * `.git` dikecualikan pada mode default (`migrate`, hanya data bind) dan
     * pada mode direktori penuh untuk app mode compose. Untuk app berbasis repo
     * Git pada mode direktori penuh, `.git` **tidak** dikecualikan agar remote
     * dan riwayat ikut pindah (`AgentArtifactMaterializer::ensureRepoClone()`
     * menolak direktori non-git; `LocalDeployer::rebuild()` butuh `git pull`).
     *
     * @param array<string,mixed> $app
     * @param bool                $includeAppDir true = snapshot seluruh direktori app (kebutuhan `localize`)
     * @return array{status:string,paths:array<int,string>,snapshot:?string}
     * @throws RuntimeException project berjalan / path tak didukung / direktori app hilang / restic gagal
     */
    public function push(array $app, string $migrationId, bool $includeAppDir = false): array
    {
        $migrationId = MigrationRepo::assertMigrationId($migrationId);
        $project = MigrationVolumes::projectOf($app);
        $plan = $this->plan($app);
        if ($plan['outside'] !== []) {
            $this->assertMovable($app);
        }

        $dir = $plan['dir'];
        if ($includeAppDir) {
            // Mode direktori penuh: target selalu '' (container path /data).
            self::assertAppDirResolvable($plan, 'berkas tidak bisa dikirim');
            $paths = [''];
        } else {
            if ($dir !== '' && $dir !== '/' && !is_dir($dir)) {
                throw new RuntimeException("Direktori app tidak ditemukan di server ini ({$dir}) — berkas tidak bisa dikirim.");
            }
            if ($plan['paths'] === []) {
                $this->log('migration', "App {$project} tidak punya bind di dalam direktori app — berkas dilewati.");

                return ['status' => 'skipped', 'paths' => [], 'snapshot' => null];
            }
            $paths = $plan['paths'];
        }

        $repo = $this->repo();
        $repo->assertConfigured();
        $this->guard()->assertProjectStopped($project);

        $targets = self::containerPaths($paths);
        $tags = MigrationRepo::tags($migrationId, MigrationRepo::KIND_FILES, $project);
        $excludes = self::backupExcludes($app, $includeAppDir);

        $snapshot = $repo->withSpec(
            [$dir . ':/data:ro'],
            false,
            function (array $spec) use ($targets, $tags, $excludes): string {
                $out = (new ResticRunner($this->process(), $spec))->backup($targets, $tags, '', $excludes);
                $parsed = ResticRunner::parseSnapshotId($out['stdout'] . "\n" . $out['stderr']);
                if ($parsed === null) {
                    throw new RuntimeException('restic backup berkas app tidak mengembalikan id snapshot.');
                }

                return $parsed;
            }
        );

        $this->log('migration', $includeAppDir
            ? 'Berkas app (seluruh direktori app) → snapshot ' . $snapshot . '.'
            : 'Berkas app (' . count($paths) . ' path) → snapshot ' . $snapshot . '.');

        return ['status' => 'ok', 'paths' => $paths, 'snapshot' => $snapshot];
    }

    /**
     * Restore berkas direktori app dari snapshot migrasi — hanya path yang
     * sama (mode bind) atau seluruh `/data` (mode direktori penuh), tanpa
     * `--delete`. Target tetap `/` pada kedua mode.
     *
     * @param array<string,mixed> $app
     * @param bool                $includeAppDir true = seluruh direktori app (kebutuhan `localize`)
     * @return array{status:string,paths:array<int,string>,snapshot:?string}
     * @throws RuntimeException tidak ada snapshot / project berjalan / direktori app hilang / restic gagal
     */
    public function pull(array $app, string $migrationId, bool $includeAppDir = false): array
    {
        $migrationId = MigrationRepo::assertMigrationId($migrationId);
        $project = MigrationVolumes::projectOf($app);
        $plan = $this->plan($app);
        if ($plan['outside'] !== []) {
            $this->assertMovable($app);
        }

        $dir = $plan['dir'];
        if ($includeAppDir) {
            self::assertAppDirResolvable($plan, 'berkas tidak bisa dipulihkan');
            $paths = [''];
        } else {
            if ($dir !== '' && $dir !== '/' && !is_dir($dir)) {
                throw new RuntimeException("Direktori app tidak ditemukan di server ini ({$dir}) — berkas tidak bisa dipulihkan.");
            }
            if ($plan['paths'] === []) {
                return ['status' => 'skipped', 'paths' => [], 'snapshot' => null];
            }
            $paths = $plan['paths'];
        }

        $repo = $this->repo();
        $repo->assertConfigured();
        $this->guard()->assertProjectStopped($project);

        $snapshots = $this->snapshots($migrationId);
        $snapshot = $snapshots === [] ? '' : (string) end($snapshots);
        if ($snapshot === '') {
            throw new RuntimeException(
                "Tidak ada snapshot berkas untuk migrasi {$migrationId} di repo migrasi — migrasi dibatalkan."
            );
        }

        $includes = self::containerPaths($paths);
        $repo->withSpec(
            [$dir . ':/data:rw'],
            true,
            function (array $spec) use ($snapshot, $includes): void {
                (new ResticRunner($this->process(), $spec))->restorePaths($snapshot, '/', $includes);
            }
        );

        $this->log('migration', $includeAppDir
            ? 'Berkas app (seluruh direktori app) dipulihkan dari snapshot ' . $snapshot . '.'
            : 'Berkas app (' . count($paths) . ' path) dipulihkan dari snapshot ' . $snapshot . '.');

        return ['status' => 'ok', 'paths' => $paths, 'snapshot' => $snapshot];
    }

    /**
     * Mode direktori penuh butuh root app yang pasti dan sudah ada. Tanpa root
     * yang jelas tidak ada yang bisa di-snapshot/dipulihkan — jangan menebak
     * dan jangan `skipped`.
     *
     * @param array{dir:string,paths:array<int,string>,outside:array<int,string>} $plan
     * @throws RuntimeException direktori app tidak diketahui/tidak ada
     */
    private static function assertAppDirResolvable(array $plan, string $consequence): void
    {
        $dir = $plan['dir'];
        if ($dir === '' || $dir === '/') {
            throw new RuntimeException(
                'Direktori app tidak diketahui — mode seluruh direktori app tidak bisa dipakai (' . $consequence . ').'
            );
        }
        if (!is_dir($dir)) {
            throw new RuntimeException(
                "Direktori app tidak ditemukan di server ini ({$dir}) — seluruh direktori app tidak bisa dipindahkan; {$consequence}."
            );
        }
    }

    /**
     * Id snapshot berkas untuk migrasi ini, urut kronologis (terbaru terakhir).
     *
     * @return array<int,string>
     */
    public function snapshots(string $migrationId): array
    {
        $migrationId = MigrationRepo::assertMigrationId($migrationId);

        $rows = $this->repo()->withSpec([], false, function (array $spec) use ($migrationId): array {
            return (new ResticRunner($this->process(), $spec))->snapshots(['migration:' . $migrationId]);
        });

        $ids = [];
        foreach ($rows as $row) {
            $tags = array_values(array_map('strval', (array) ($row['tags'] ?? [])));
            if (!in_array('kind:' . MigrationRepo::KIND_FILES, $tags, true)
                || !in_array('migration:' . $migrationId, $tags, true)) {
                continue;
            }
            $id = strtolower(trim((string) ($row['id'] ?? '')));
            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Path yang dikecualikan dari `restic backup`.
     *
     * Mode default (`migrate`) **selalu** mengecualikan `.git`: yang dipindahkan
     * hanya data bind, bukan riwayat repo. Mode direktori penuh (`localize`)
     * mengecualikan `.git` **hanya** untuk app mode compose
     * ({@see ComposeSource::isCompose()}); app berbasis repo Git wajib membawa
     * `.git` agar tujuan tetap clone sah dengan remote — `AgentArtifactMaterializer`
     * menolak direktori artefak tanpa remote dan `LocalDeployer::rebuild()`
     * membutuhkan `git pull`.
     *
     * @param array<string,mixed> $app
     * @return array<int,string>
     */
    private static function backupExcludes(array $app, bool $includeAppDir): array
    {
        if ($includeAppDir && !ComposeSource::isCompose($app)) {
            return [];
        }

        return ['.git'];
    }

    /**
     * Path di dalam helper (`/data` atau `/data/<rel>`).
     *
     * @param array<int,string> $paths path relatif ('' = direktori app itu sendiri)
     * @return array<int,string>
     */
    private static function containerPaths(array $paths): array
    {
        $out = [];
        foreach ($paths as $rel) {
            $rel = (string) $rel;
            $out[] = $rel === '' ? ResticRunner::DATA_PATH : ResticRunner::DATA_PATH . '/' . $rel;
        }

        return $out;
    }

    /**
     * File compose yang dibaca untuk enumerasi bind (urut compose).
     *
     * @param array<string,mixed> $app
     * @return array<int,string>
     */
    private function composeFiles(array $app, string $dir): array
    {
        $files = ComposeSource::orderFiles(array_values(array_map('strval', (array) ($app['compose_files'] ?? []))));
        if ($files !== []) {
            return $files;
        }

        try {
            return [ComposeSource::resolveMainFile($dir, $app)];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Source bind yang memuat variabel tak dikenal / `~` (tidak bisa dipastikan
     * letaknya). Deteksi ini hanya untuk **diagnostik fail-fast** — parser
     * utama tetap `ComposeBinds::collect()`.
     *
     * @param array<int,string>    $files
     * @param array<string,string> $env
     * @return array<int,string> raw source
     */
    private function unresolvedSources(array $files, array $env): array
    {
        $found = [];
        foreach ($files as $file) {
            $path = $file;
            if (!str_starts_with($path, '/')) {
                $path = ($env['PWD'] ?? '') . '/' . $path;
            }
            if (!is_file($path)) {
                continue;
            }
            try {
                $data = Yaml::parseFile($path, Yaml::PARSE_CUSTOM_TAGS);
            } catch (ParseException) {
                continue;
            }
            if (!is_array($data)) {
                continue;
            }
            $candidates = [];
            foreach ((array) ($data['volumes'] ?? []) as $definition) {
                if (is_array($definition) && is_string($definition['driver_opts']['device'] ?? null)) {
                    $candidates[] = $definition['driver_opts']['device'];
                }
            }
            foreach ((array) ($data['services'] ?? []) as $service) {
                foreach ((array) (is_array($service) ? ($service['volumes'] ?? []) : []) as $entry) {
                    if (is_string($entry) && str_contains($entry, ':')) {
                        $candidates[] = (string) explode(':', $entry)[0];
                    } elseif (is_array($entry) && (string) ($entry['type'] ?? '') === 'bind') {
                        $candidates[] = (string) ($entry['source'] ?? '');
                    }
                }
            }

            foreach ($candidates as $raw) {
                $raw = trim($raw);
                if ($raw === '') {
                    continue;
                }
                $resolved = self::substitute($raw, $env);
                if ($resolved === null || str_starts_with(trim($resolved), '~')) {
                    $found[$raw] = $raw;
                }
            }
        }

        return array_values($found);
    }

    /**
     * Substitusi `${VAR}`/`$VAR`; null bila masih ada variabel tak dikenal.
     *
     * @param array<string,string> $env
     */
    private static function substitute(string $value, array $env): ?string
    {
        $value = (string) preg_replace_callback(
            '/\$\{([A-Za-z_][A-Za-z0-9_]*)\}|\$([A-Za-z_][A-Za-z0-9_]*)/',
            static function (array $m) use ($env): string {
                $name = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
                return array_key_exists($name, $env) ? (string) $env[$name] : $m[0];
            },
            $value
        );

        return str_contains($value, '$') ? null : $value;
    }

    private static function insideDir(string $dir, string $path): bool
    {
        return $path === $dir || str_starts_with($path, $dir . '/');
    }

    /** @param string $stage */
    private function log(string $stage, string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($stage, $message);
        }
    }

    private function guard(): VolumeStateGuard
    {
        return $this->guard ?? new VolumeStateGuard();
    }

    private function repo(): MigrationRepo
    {
        return $this->repo ?? new MigrationRepo();
    }

    private function process(): ProcessRunner
    {
        return $this->process ?? new ProcessRunner();
    }
}
