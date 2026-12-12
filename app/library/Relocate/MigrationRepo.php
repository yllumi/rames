<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Backup\CredentialEnvFile;
use app\library\Backup\HelperImageResolver;
use app\library\Backup\ResticRunner;
use app\library\Docker\DockerClient;
use InvalidArgumentException;

/**
 * Repo restic **migrasi** (relokasi fase 4a) — terpisah dari repo volume
 * per-server (`RESTIC_REPOSITORY`, §8h) dan repo state dashboard
 * (`RESTIC_STATE_REPOSITORY`, §8m).
 *
 * Kelas ini hanya menyiapkan **spec** untuk `ResticRunner` (helper container):
 * repo, berkas passphrase, bind mount, timeout, image helper. Aturan keras:
 *
 *  - **tanpa secret di argv**: passphrase hanya lewat `--password-file`
 *    (`ResticRunner` men-mount berkasnya `:ro`); repo (non-secret) boleh ada di
 *    argv;
 *  - **kredensial S3 tidak pernah disalin** antar-server: server yang
 *    menjalankan restic memakai environment/berkasnya sendiri. Env-file
 *    per-run (0600) dibangun dari `config('deploy.aws_*')` server itu dan
 *    dihapus lewat `finally` (`withSpec()`);
 *  - image helper: `MIGRATION_IMAGE` → `VOLUME_BACKUP_IMAGE` → image container
 *    dashboard (resolusi fail-fast {@see HelperImageResolver}).
 *
 * Instance (bukan statik) karena spec bergantung pada config, Engine (image
 * dashboard) dan berkas sementara; seluruh dependensi dapat disuntikkan agar
 * teruji tanpa Docker.
 */
final class MigrationRepo
{
    /** Tag dasar setiap snapshot migrasi (sama untuk volume & berkas). */
    public const TAG = 'rames-migration';

    /** Bentuk id migrasi: 16 hex (dipakai tag restic & nama berkas rekaman). */
    public const ID_PATTERN = '/^[a-f0-9]{16}$/';

    /** Nilai `kind:` yang dikenal. */
    public const KIND_VOLUME = 'volume';
    public const KIND_FILES = 'files';

    private readonly string $repository;

    private readonly string $passwordFile;

    private readonly int $timeout;

    private readonly string $configuredImage;

    private readonly ?DockerClient $docker;

    private readonly ?HelperImageResolver $imageResolver;

    private readonly CredentialEnvFile $envFiles;

    /**
     * @param string|null               $repository  null = `RESTIC_MIGRATION_REPOSITORY`
     * @param string|null               $passwordFile null = `RESTIC_MIGRATION_PASSWORD_FILE`
     * @param int|null                  $timeout     null = `MIGRATION_TIMEOUT`
     * @param string|null               $image       null = `MIGRATION_IMAGE` lalu `VOLUME_BACKUP_IMAGE`
     * @param DockerClient|null         $docker      Engine untuk resolusi image dashboard
     * @param HelperImageResolver|null  $imageResolver seam uji
     * @param array<string,string>|null $credentialEnv override nilai env S3 (uji); null = config
     * @param string|null               $envDir      direktori env-file per-run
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
    ) {
        // Konfigurasi yang dikelola dashboard (berkas `secrets/agent-restic.env`)
        // MENANG atas env: env_file compose hanya dibaca saat container dibuat,
        // sedangkan berkas ini ditulis agent lewat `/system/restic-config` dan
        // dibaca ulang setiap operasi restic.
        $fileConfig = MigrationResticConfig::load();

        $this->repository = trim($repository ?? (
            $fileConfig['repository'] !== ''
                ? $fileConfig['repository']
                : (string) config('deploy.restic_migration_repository', '')
        ));
        $this->passwordFile = trim($passwordFile ?? (
            $fileConfig['password_file'] !== ''
                ? $fileConfig['password_file']
                : (string) config('deploy.restic_migration_password_file', '')
        ));
        $this->timeout = max(1, $timeout ?? (int) config('deploy.migration_timeout', 3600));
        $this->configuredImage = trim(
            $image ?? (string) (config('deploy.migration_image', '') ?: config('deploy.volume_backup_image', ''))
        );
        $this->docker = $docker;
        $this->imageResolver = $imageResolver;

        // Pasangan kunci S3 dari berkas dipakai hanya bila lengkap; pasangan
        // setengah jadi (hanya access/secret) lebih baik jatuh ke env server
        // daripada menghasilkan kredensial rusak yang membingungkan.
        if (
            $credentialEnv === null
            && $fileConfig['access_key_id'] !== ''
            && $fileConfig['secret_access_key'] !== ''
        ) {
            $credentialEnv = array_filter([
                'AWS_ACCESS_KEY_ID' => $fileConfig['access_key_id'],
                'AWS_SECRET_ACCESS_KEY' => $fileConfig['secret_access_key'],
                'AWS_DEFAULT_REGION' => $fileConfig['region'],
            ], static fn (string $value): bool => $value !== '');
        }

        $this->envFiles = new CredentialEnvFile(
            CredentialEnvFile::credentialsFromConfig($credentialEnv),
            $envDir,
            runtime_path('relocate')
        );
    }

    /** Repo & path passphrase terisi (belum tentu berkas passphrase ada). */
    public function configured(): bool
    {
        return $this->repository !== '' && $this->passwordFile !== '';
    }

    /**
     * Fail-fast sebelum efek samping: repo terisi, bentuknya sah, dan berkas
     * passphrase ada/terbaca. Pesan menyebut env yang harus diisi (actionable).
     *
     * @throws InvalidArgumentException konfigurasi belum lengkap/tidak sah
     */
    public function assertConfigured(): void
    {
        if ($this->repository === '') {
            throw new InvalidArgumentException(
                'Repo restic migrasi belum dikonfigurasi di server ini: isi RESTIC_MIGRATION_REPOSITORY '
                . '(mis. s3:https://…/bucket/rames-migration). Migrasi antar-server membutuhkan repo itu di '
                . 'server sumber DAN server tujuan.'
            );
        }
        if ($this->passwordFile === '') {
            throw new InvalidArgumentException(
                'Passphrase repo migrasi belum dikonfigurasi: isi RESTIC_MIGRATION_PASSWORD_FILE '
                . '(berkas 0600 di server ini).'
            );
        }

        self::assertRepository($this->repository);

        if (!is_file($this->passwordFile) || !is_readable($this->passwordFile)) {
            throw new InvalidArgumentException(
                'Berkas passphrase repo migrasi tidak ditemukan/tidak terbaca: ' . $this->passwordFile . '.'
            );
        }
    }

    public function passwordFile(): string
    {
        return $this->passwordFile;
    }

    public function repository(): string
    {
        return $this->repository;
    }

    public function timeout(): int
    {
        return $this->timeout;
    }

    /**
     * Spec `ResticRunner` untuk satu operasi (argv helper).
     *
     * @param array<int,string> $binds bind mount operation (volume/app dir)
     * @param bool              $write true = operasi menulis (restore): bind harus `:rw`;
     *                                 false = membaca (backup): bind harus `:ro`
     * @return array<string,mixed>
     * @throws InvalidArgumentException konfigurasi/bind tidak sah
     * @throws RuntimeException image helper tak dapat ditentukan
     */
    public function specFor(array $binds, bool $write): array
    {
        $this->assertConfigured();
        $this->assertBinds($binds, $write);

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
     * (0600) **bila** server ini punya kredensial dan pemanggil tidak memberi
     * `env_file` eksplisit. Env-file selalu dihapus di `finally`.
     *
     * @template T
     * @param array<int,string> $binds
     * @param callable(array<string,mixed>):T $fn
     * @return T
     */
    public function withSpec(array $binds, bool $write, callable $fn): mixed
    {
        $spec = $this->specFor($binds, $write);

        if ((string) ($spec['env_file'] ?? '') !== '' || !$this->envFiles->hasCredentials()) {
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

    /**
     * Id migrasi 16 hex — satu-satunya bentuk yang boleh menjadi tag/nama berkas.
     *
     * @throws InvalidArgumentException
     */
    public static function assertMigrationId(string $migrationId): string
    {
        $migrationId = trim($migrationId);
        if (preg_match(self::ID_PATTERN, $migrationId) !== 1) {
            throw new InvalidArgumentException('Id migrasi tidak valid (harus 16 karakter hex huruf kecil).');
        }

        return $migrationId;
    }

    /**
     * Tag snapshot satu operasi migrasi — `migration:<id>` membuat snapshot
     * unik per migrasi; `kind:` memisahkan volume vs berkas.
     *
     * @return array<int,string>
     */
    public static function tags(string $migrationId, string $kind, string $appName, string $volume = ''): array
    {
        $migrationId = self::assertMigrationId($migrationId);
        self::assertKind($kind);
        $appName = trim($appName);
        if ($appName === '') {
            throw new InvalidArgumentException('Nama app migrasi tidak boleh kosong.');
        }

        $tags = [self::TAG, 'migration:' . $migrationId, 'app:' . $appName, 'kind:' . $kind];
        if ($volume !== '') {
            $tags[] = 'volume:' . $volume;
        }

        // Bentuk tag yang sama dengan `ResticRunner::assertTag()` dipastikan di
        // sini agar kesalahan konfigurasi tidak baru muncul saat argv dibentuk.
        foreach ($tags as $tag) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/', $tag) !== 1) {
                throw new InvalidArgumentException('Tag migrasi tidak valid: "' . $tag . '".');
            }
        }

        return $tags;
    }

    /**
     * Repo tidak boleh memuat kredensial userinfo (`s3:https://user:pass@…`) —
     * pola yang sama dengan `StateRestic::assertRepository()`.
     *
     * @throws InvalidArgumentException
     */
    public static function assertRepository(string $repository): string
    {
        $repository = trim($repository);
        if ($repository === '') {
            throw new InvalidArgumentException('Repo restic migrasi kosong.');
        }
        // `s3:https://user:pass@host/bucket` tidak dikenali parse_url sebagai
        // userinfo (skema restic berlapis), jadi authority diperiksa manual —
        // pola yang sama dengan `StateRestic::assertRepository()`.
        $marker = strpos($repository, '://');
        if ($marker !== false) {
            $start = $marker + 3;
            $slash = strpos($repository, '/', $start);
            $authority = $slash === false ? substr($repository, $start) : substr($repository, $start, $slash - $start);
            if (str_contains($authority, '@')) {
                throw new InvalidArgumentException(
                    'RESTIC_MIGRATION_REPOSITORY tidak boleh memuat kredensial (userinfo) — kredensial S3 dibaca dari '
                    . 'environment server yang menjalankan restic.'
                );
            }
        }

        return $repository;
    }

    /**
     * Probe repo (jumlah snapshot) — dipakai tombol admin **Uji repo**.
     *
     * @return array{repository:string,snapshots:int}
     * @throws InvalidArgumentException konfigurasi repo/passphrase belum lengkap
     * @throws RuntimeException restic gagal (mis. repo belum di-`init`)
     */
    public function probe(): array
    {
        $snapshots = $this->withSpec([], false, static function (array $spec): array {
            return (new ResticRunner(null, $spec))->snapshots([]);
        });

        return ['repository' => $this->repository, 'snapshots' => count($snapshots)];
    }

    /**
     * Inisialisasi repo (`restic init`) — dipakai tombol admin
     * **Inisialisasi repo**. Tidak idempoten: repo yang sudah ada ditolak
     * restic dengan pesan jelas (pemanggil meneruskan pesan itu).
     *
     * @return array{repository:string,initialized:bool}
     * @throws InvalidArgumentException konfigurasi repo/passphrase belum lengkap
     * @throws RuntimeException restic gagal
     */
    public function initialize(): array
    {
        $this->withSpec([], false, static function (array $spec): void {
            (new ResticRunner(null, $spec))->init();
        });

        return ['repository' => $this->repository, 'initialized' => true];
    }

    private function resolver(): HelperImageResolver
    {
        return $this->imageResolver ?? new HelperImageResolver($this->docker, $this->configuredImage);
    }

    /**
     * @param array<int,string> $binds
     * @throws InvalidArgumentException
     */
    private function assertBinds(array $binds, bool $write): void
    {
        if ($binds === []) {
            // Operasi baca tanpa mount (mis. `restic snapshots`) sah. Operasi
            // tulis selalu butuh target mount `:rw`.
            if ($write) {
                throw new InvalidArgumentException('Operasi restic migrasi tulis butuh minimal satu bind mount :rw.');
            }

            return;
        }

        $expected = $write ? 'rw' : 'ro';
        $found = false;
        foreach ($binds as $bind) {
            $bind = (string) $bind;
            if (preg_match('/:(rw|ro)$/', $bind, $m) !== 1) {
                throw new InvalidArgumentException('Bind mount migrasi tidak valid (wajib berakhiran :ro/:rw): "' . $bind . '".');
            }
            if ($m[1] === $expected) {
                $found = true;
            }
        }

        if (!$found) {
            throw new InvalidArgumentException(
                'Bind mount migrasi tidak sesuai mode operasi (' . $expected . ') — tolak sebelum restic dijalankan.'
            );
        }
    }

    private static function assertKind(string $kind): void
    {
        if (!in_array($kind, [self::KIND_VOLUME, self::KIND_FILES], true)) {
            throw new InvalidArgumentException('Jenis snapshot migrasi tidak dikenal: "' . $kind . '".');
        }
    }
}
