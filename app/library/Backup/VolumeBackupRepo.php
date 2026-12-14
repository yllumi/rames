<?php
declare(strict_types=1);

namespace app\library\Backup;

use app\library\Docker\DockerClient;
use app\library\Support\ProcessRunner;
use InvalidArgumentException;
use RuntimeException;

/**
 * Repo restic **backup volume** per server agent (`RESTIC_REPOSITORY`).
 * Terpisah dari repo migrasi (`Relocate\MigrationRepo`) dan repo state
 * dashboard.
 *
 * Kelas ini hanya menyiapkan spec untuk `ResticRunner` (helper container):
 * repo, berkas passphrase, timeout, image helper. Aturan keras:
 *
 *  - tanpa secret di argv: passphrase lewat `--password-file` (di-mount `:ro`),
 *    kredensial S3 lewat env-file per-run (0600, dihapus di `finally`);
 *  - init/probe tidak butuh bind mount volume app;
 *  - image helper default mengikuti `HelperImageResolver` (image dashboard);
 *    DNS helper diambil dari resolver yang sama.
 *
 * Instance (bukan statik) karena spec bergantung pada config/berkas dan seluruh
 * dependensi dapat disuntikkan agar teruji tanpa Docker/restic nyata.
 */
class VolumeBackupRepo
{
    private readonly string $repository;

    private readonly string $passwordFile;

    private readonly int $timeout;

    private readonly string $configuredImage;

    private readonly ?DockerClient $docker;

    private readonly ?HelperImageResolver $imageResolver;

    private readonly CredentialEnvFile $envFiles;

    private readonly ?ProcessRunner $process;

    /**
     * @param string|null               $repository   null/'' = konfigurasi efektif berkas → config
     * @param string|null               $passwordFile null/'' = konfigurasi efektif berkas → config
     * @param int|null                  $timeout      null = `deploy.volume_backup_timeout`
     * @param string|null               $image        override image helper (null = config/dashboard)
     * @param DockerClient|null         $docker       Engine untuk resolusi image dashboard
     * @param HelperImageResolver|null  $imageResolver seam uji
     * @param array<string,string>|null $credentialEnv override env S3 (uji); null = efektif (berkas → config)
     * @param string|null               $envDir       direktori env-file per-run
     * @param ProcessRunner|null        $process      seam uji proses
     * @param ProcessRunner|null        $runner       alias seam uji proses
     */
    public function __construct(
        ?string $repository = null,
        ?string $passwordFile = null,
        ?int $timeout = null,
        ?string $image = null,
        ?DockerClient $docker = null,
        ?HelperImageResolver $imageResolver = null,
        ?array $credentialEnv = null,
        ?string $envDir = null,
        ?ProcessRunner $process = null,
        ?ProcessRunner $runner = null,
    ) {
        $effective = VolumeBackupResticConfig::effective();

        $this->repository = trim($repository ?? $effective['repository']);
        $this->passwordFile = trim($passwordFile ?? $effective['password_file']);
        $this->timeout = max(1, $timeout ?? (int) config('deploy.volume_backup_timeout', 3600));
        $this->configuredImage = trim(
            $image ?? (string) config('deploy.volume_backup_image', '')
        );
        $this->docker = $docker;
        $this->imageResolver = $imageResolver;
        $this->process = $process ?? $runner;

        $credentials = $credentialEnv ?? $effective['credentials'];
        $this->envFiles = new CredentialEnvFile(
            CredentialEnvFile::credentialsFromConfig($credentials),
            $envDir,
            runtime_path('backup')
        );
    }

    public function repository(): string
    {
        return $this->repository;
    }

    public function passwordFile(): string
    {
        return $this->passwordFile;
    }

    public function timeout(): int
    {
        return $this->timeout;
    }

    /** Repo & path passphrase terisi (belum tentu berkas passphrase ada). */
    public function configured(): bool
    {
        return $this->repository !== '' && $this->passwordFile !== '';
    }

    /**
     * Fail-fast sebelum efek samping: repo terisi, bentuknya sah, dan berkas
     * passphrase ada/terbaca. Pesan menyebut `RESTIC_REPOSITORY` /
     * `RESTIC_PASSWORD_FILE` (actionable).
     *
     * @throws InvalidArgumentException konfigurasi belum lengkap/tidak sah
     */
    public function assertConfigured(): void
    {
        if ($this->repository === '') {
            throw new InvalidArgumentException(
                'Repo restic backup volume belum dikonfigurasi di server ini: isi RESTIC_REPOSITORY '
                . '(mis. s3:https://…/bucket/rames) atau atur dari control plane.'
            );
        }
        if ($this->passwordFile === '') {
            throw new InvalidArgumentException(
                'Passphrase backup volume belum dikonfigurasi: isi RESTIC_PASSWORD_FILE '
                . '(berkas 0600 di server ini).'
            );
        }

        self::assertRepository($this->repository);

        if (!is_file($this->passwordFile) || !is_readable($this->passwordFile)) {
            throw new InvalidArgumentException(
                'Berkas passphrase backup volume tidak ditemukan/tidak terbaca: ' . $this->passwordFile . '.'
            );
        }
    }

    /**
     * Probe repo (jumlah snapshot).
     *
     * @return array{repository:string,snapshots:int}
     * @throws InvalidArgumentException konfigurasi repo/passphrase belum lengkap
     * @throws RuntimeException restic gagal (mis. repo belum di-`init`)
     */
    public function probe(): array
    {
        $process = $this->process;
        $snapshots = $this->withSpec(static function (array $spec) use ($process): array {
            return (new ResticRunner($process, $spec))->snapshots([]);
        });

        return ['repository' => $this->repository, 'snapshots' => count($snapshots)];
    }

    /**
     * Inisialisasi repo (`restic init`).
     *
     * @return array{repository:string,initialized:bool}
     * @throws InvalidArgumentException konfigurasi repo/passphrase belum lengkap
     * @throws RuntimeException restic gagal
     */
    public function initialize(): array
    {
        $process = $this->process;
        $this->withSpec(static function (array $spec) use ($process): void {
            (new ResticRunner($process, $spec))->init();
        });

        return ['repository' => $this->repository, 'initialized' => true];
    }

    /**
     * Spec `ResticRunner` untuk satu operasi (tanpa bind untuk init/probe).
     *
     * @param array<int,string> $binds
     * @return array<string,mixed>
     */
    public function specFor(array $binds = []): array
    {
        $this->assertConfigured();

        $spec = ResticRunner::normalizeSpec([
            'repository' => $this->repository,
            'password_file' => $this->passwordFile,
            'binds' => array_values(array_map('strval', $binds)),
            'timeout' => $this->timeout,
            'image' => $this->configuredImage,
        ]);

        return $this->resolver()->apply($spec);
    }

    /**
     * Jalankan `$fn` dengan spec yang memuat env-file kredensial S3 per-run
     * (0600) bila server punya kredensial. Env-file selalu dihapus di `finally`.
     *
     * @template T
     * @param callable(array<string,mixed>):T $fn
     * @return T
     */
    private function withSpec(callable $fn): mixed
    {
        $spec = $this->specFor([]);

        if (!$this->envFiles->hasCredentials()) {
            return $fn($spec);
        }

        $this->envFiles->sweepStale();
        $envFile = $this->envFiles->create();
        if ($envFile === '') {
            return $fn($spec);
        }

        try {
            $spec['env_file'] = $envFile;

            return $fn($spec);
        } finally {
            $this->envFiles->remove($envFile);
        }
    }

    private function resolver(): HelperImageResolver
    {
        return $this->imageResolver ?? new HelperImageResolver($this->docker, $this->configuredImage);
    }

    /**
     * Repository tidak boleh memuat kredensial userinfo
     * (`s3:https://user:pass@…`).
     *
     * @throws InvalidArgumentException
     */
    public static function assertRepository(string $repository): string
    {
        $repository = trim($repository);
        if ($repository === '') {
            throw new InvalidArgumentException('RESTIC_REPOSITORY backup volume kosong.');
        }
        $marker = strpos($repository, '://');
        if ($marker !== false) {
            $start = $marker + 3;
            $slash = strpos($repository, '/', $start);
            $authority = $slash === false ? substr($repository, $start) : substr($repository, $start, $slash - $start);
            if (str_contains($authority, '@')) {
                throw new InvalidArgumentException(
                    'RESTIC_REPOSITORY tidak boleh memuat kredensial (userinfo) — kredensial S3 dibaca dari '
                    . 'environment server yang menjalankan restic.'
                );
            }
        }

        return $repository;
    }
}
