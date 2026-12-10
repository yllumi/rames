<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Backup\ResticRunner;
use app\library\Backup\VolumeStateGuard;
use app\library\Docker\DockerClient;
use app\library\Support\ProcessRunner;
use Closure;
use RuntimeException;

/**
 * Migrasi **named volume** satu app antar-server (relokasi fase 4a).
 *
 * Alur:
 *  - `push()` di **server sumber**: enumerasi volume project compose
 *    (`com.docker.compose.project=<app.name>`) lewat Engine, tolak bila ada
 *    container berjalan (`VolumeStateGuard`), lalu backup `/data` (bind volume
 *    `:ro`) ke repo restic migrasi dengan tag:
 *    `rames-migration`, `migration:<id>`, `app:<name>`, `kind:volume`,
 *    `volume:<name>`. Mengembalikan daftar `{volume, snapshot}`.
 *  - `pull()` di **server tujuan**: cari snapshot `migration:<id>` + `kind:volume`,
 *    pastikan volume tujuan **sudah ada** (dibuat deploy target — kelas ini
 *    tidak pernah membuat volume), tolak bila project berjalan, lalu
 *    `restoreVolume()` (`--delete --include /data`, bind `:rw`).
 *
 * Data sumber **tidak pernah** dihapus/diubah: snapshot read-only dan restore
 * hanya menulis ke volume server tujuan. Tanpa secret di argv — passphrase
 * hanya lewat `--password-file` (`MigrationRepo`).
 */
final class MigrationVolumes
{
    private readonly ?DockerClient $docker;

    private readonly ?MigrationRepo $repo;

    private readonly ?VolumeStateGuard $guard;

    private readonly ?ProcessRunner $process;

    private readonly ?Closure $logger;

    /**
     * @param DockerClient|null      $docker  Engine server ini (seam uji)
     * @param MigrationRepo|null     $repo    repo restic migrasi server ini
     * @param VolumeStateGuard|null  $guard   penjaga container (seam uji)
     * @param ProcessRunner|null     $process runner argv helper (seam uji)
     * @param callable|null          $logger  callable(string $stage, string $message): void
     */
    public function __construct(
        ?DockerClient $docker = null,
        ?MigrationRepo $repo = null,
        ?VolumeStateGuard $guard = null,
        ?ProcessRunner $process = null,
        ?callable $logger = null,
    ) {
        $this->docker = $docker;
        $this->repo = $repo;
        $this->guard = $guard;
        $this->process = $process;
        $this->logger = $logger !== null ? Closure::fromCallable($logger) : null;
    }

    /**
     * Backup seluruh volume project app ke repo migrasi.
     *
     * @param array<string,mixed> $app
     * @return array<int,array{volume:string,snapshot:string}>
     * @throws RuntimeException project berjalan / restic gagal
     * @throws \InvalidArgumentException konfigurasi repo tidak sah
     */
    public function push(array $app, string $migrationId): array
    {
        $migrationId = MigrationRepo::assertMigrationId($migrationId);
        $project = self::projectOf($app);
        $repo = $this->repo();
        $repo->assertConfigured();
        $this->guard()->assertProjectStopped($project);

        $volumes = $this->projectVolumes($project);
        if ($volumes === []) {
            $this->log('migration', "Project {$project} tidak punya named volume — tidak ada data volume untuk dikirim.");

            return [];
        }

        $result = [];
        foreach ($volumes as $volume) {
            $this->guard()->assertStopped($volume);
            $tags = MigrationRepo::tags($migrationId, MigrationRepo::KIND_VOLUME, $project, $volume);
            $snapshot = $repo->withSpec(
                [ResticRunner::volumeBind($volume, 'ro')],
                false,
                function (array $spec) use ($volume, $tags): string {
                    $runner = new ResticRunner($this->process(), $spec);
                    $out = $runner->backup([ResticRunner::DATA_PATH], $tags, '');
                    $parsed = ResticRunner::parseSnapshotId($out['stdout'] . "\n" . $out['stderr']);
                    if ($parsed === null) {
                        throw new RuntimeException("restic backup volume \"{$volume}\" tidak mengembalikan id snapshot.");
                    }

                    return $parsed;
                }
            );

            $this->log('migration', "Volume {$volume} → snapshot {$snapshot}.");
            $result[] = ['volume' => $volume, 'snapshot' => $snapshot];
        }

        return $result;
    }

    /**
     * Restore volume server tujuan dari snapshot migrasi. Volume tujuan wajib
     * sudah ada (dibuat deploy target) — tidak ada pembuatan volume di sini.
     *
     * @param array<string,mixed> $app
     * @return array<int,array{volume:string,snapshot:string}>
     * @throws RuntimeException volume tujuan hilang / project berjalan / restic gagal
     * @throws \InvalidArgumentException konfigurasi repo tidak sah
     */
    public function pull(array $app, string $migrationId): array
    {
        $migrationId = MigrationRepo::assertMigrationId($migrationId);
        $project = self::projectOf($app);
        $repo = $this->repo();
        $repo->assertConfigured();
        $this->guard()->assertProjectStopped($project);

        $snapshots = $this->snapshots($migrationId, MigrationRepo::KIND_VOLUME);
        if ($snapshots === []) {
            // Project tanpa named volume memang tidak punya snapshot (push
            // mengembalikan daftar kosong). Bila target punya volume tapi tidak
            // ada snapshot, itu kehilangan data — jangan diamkan.
            if ($this->projectVolumes($project) === []) {
                $this->log('migration', "Project {$project} tidak punya named volume — tidak ada data volume untuk dipulihkan.");

                return [];
            }

            throw new RuntimeException(
                "Tidak ada snapshot volume untuk migrasi {$migrationId} di repo migrasi — migrasi dibatalkan."
            );
        }

        $existing = array_fill_keys($this->projectVolumes($project), true);
        $missing = [];
        foreach ($snapshots as $volume => $snapshot) {
            if (!isset($existing[$volume])) {
                $missing[] = $volume . ' (snapshot ' . $snapshot . ')';
            }
        }
        if ($missing !== []) {
            throw new RuntimeException(
                "Volume tujuan belum ada di server ini: " . implode(', ', $missing)
                . '. Deploy app di server tujuan lebih dulu agar volume project dibuat (migrasi tidak pernah membuat volume).'
            );
        }

        $result = [];
        foreach ($snapshots as $volume => $snapshot) {
            $this->guard()->assertStopped($volume);
            $repo->withSpec(
                [ResticRunner::volumeBind($volume, 'rw')],
                true,
                function (array $spec) use ($snapshot): void {
                    (new ResticRunner($this->process(), $spec))->restoreVolume($snapshot);
                }
            );

            $this->log('migration', "Volume {$volume} dipulihkan dari snapshot {$snapshot}.");
            $result[] = ['volume' => $volume, 'snapshot' => $snapshot];
        }

        return $result;
    }

    /**
     * Daftar snapshot migrasi untuk satu jenis, dipetakan `volume:<nama>` →
     * id snapshot (snapshot terbaru menang bila ada duplikat).
     *
     * @return array<string,string>
     */
    public function snapshots(string $migrationId, string $kind): array
    {
        $migrationId = MigrationRepo::assertMigrationId($migrationId);
        $kind = $kind === MigrationRepo::KIND_FILES ? MigrationRepo::KIND_FILES : MigrationRepo::KIND_VOLUME;

        $rows = $this->repo()->withSpec([], false, function (array $spec) use ($migrationId, $kind): array {
            return (new ResticRunner($this->process(), $spec))->snapshots(['migration:' . $migrationId]);
        });

        $map = [];
        foreach ($rows as $row) {
            $tags = array_values(array_filter(
                array_map('strval', (array) ($row['tags'] ?? [])),
                static fn (string $tag): bool => $tag !== ''
            ));
            if (!in_array('kind:' . $kind, $tags, true) || !in_array('migration:' . $migrationId, $tags, true)) {
                continue;
            }

            $id = strtolower(trim((string) ($row['id'] ?? '')));
            if ($id === '') {
                continue;
            }

            if ($kind === MigrationRepo::KIND_VOLUME) {
                $volume = self::tagValue($tags, 'volume:');
                if ($volume !== '') {
                    $map[$volume] = $id;
                }
                continue;
            }

            $map[$id] = $id;
        }

        return $map;
    }

    /**
     * Nama project app (divalidasi sebelum masuk filter Engine/argv).
     *
     * @param array<string,mixed> $app
     * @throws RuntimeException
     */
    public static function projectOf(array $app): string
    {
        $project = trim((string) ($app['name'] ?? ''));
        VolumeStateGuard::assertProjectName($project);
        if ($project === '') {
            throw new RuntimeException('Nama app kosong — migrasi volume dibatalkan.');
        }

        return $project;
    }

    /**
     * Nama volume project di Engine server ini (urut stabil).
     *
     * @return array<int,string>
     */
    private function projectVolumes(string $project): array
    {
        $names = [];
        foreach ($this->docker()->listVolumesForProject($project) as $row) {
            $name = is_array($row) ? trim((string) ($row['Name'] ?? '')) : '';
            if ($name === '') {
                continue;
            }
            VolumeStateGuard::assertVolumeName($name);
            $names[$name] = $name;
        }

        $names = array_values($names);
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * @param array<int,string> $tags
     */
    private static function tagValue(array $tags, string $prefix): string
    {
        foreach ($tags as $tag) {
            if (str_starts_with($tag, $prefix)) {
                $value = substr($tag, strlen($prefix));
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }

    /** @param string $stage */
    private function log(string $stage, string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($stage, $message);
        }
    }

    private function docker(): DockerClient
    {
        return $this->docker ?? new DockerClient((string) config('deploy.docker_socket', '/var/run/docker.sock'), 30);
    }

    private function guard(): VolumeStateGuard
    {
        return $this->guard ?? new VolumeStateGuard($this->docker());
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
