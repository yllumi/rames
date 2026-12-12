<?php
declare(strict_types=1);

namespace app\library\Backup;

use app\library\Support\ProcessRunner;

/**
 * Penyusun spec restic per-run sekaligus pemilik env-file kredensial S3 per-run.
 *
 * Diekstrak dari `VolumeBackupService` agar jalur backup, penghitung snapshot
 * katalog, dan `snapshotsFor()` memakai **satu** sumber kebenaran untuk override
 * spec, env-file kredensial (chmod 0600; selalu dihapus di `finally`), dan
 * resolusi image helper fail-fast. Instance per pemakaian — tanpa state
 * lintas-request.
 */
final class VolumeBackupResticSpec
{
    /**
     * @param array<string,mixed> $resticOverrides override spec `ResticRunner::normalizeSpec()`
     */
    public function __construct(
        private ProcessRunner $process,
        private CredentialEnvFile $envFiles,
        private HelperImageResolver $imageResolver,
        private array $resticOverrides,
    ) {
    }

    /**
     * Bersihkan sisa env-file kredensial dari run yang crash (best-effort).
     */
    public function sweepStale(): void
    {
        $this->envFiles->sweepStale();
    }

    /**
     * Runner restic untuk spec efektif (proses & spec terikat).
     *
     * @param array<string,mixed> $spec
     */
    public function createRunner(array $spec): ResticRunner
    {
        return new ResticRunner($this->process, $spec);
    }

    /**
     * Jalankan `$fn` dengan spec restic yang memakai env-file kredensial
     * **per-run**; env-file (chmod 0600) **selalu dihapus** lewat `finally`
     * (sukses, exception, maupun gagal tulis) sehingga kredensial S3 tidak
     * pernah bertahan di disk (PLAN §4.4/§7).
     *
     * @template T
     * @param array<int,string> $binds
     * @param callable(array<string,mixed>):T $fn
     * @return T
     */
    public function withResticSpec(array $binds, callable $fn): mixed
    {
        // Pemanggil yang menyuplai `env_file` sendiri mengelola kredensialnya
        // (override eksplisit dihormati) — jangan tulis env-file kedua.
        if (trim((string) ($this->resticOverrides['env_file'] ?? '')) !== '') {
            return $fn($this->buildResticSpec($binds, ''));
        }

        $this->envFiles->sweepStale();
        $envFile = $this->envFiles->create();
        try {
            return $fn($this->buildResticSpec($binds, $envFile));
        } finally {
            $this->envFiles->remove($envFile);
        }
    }

    /**
     * Susun spec restic efektif (override service + binds + env-file per-run +
     * resolusi image helper fail-fast).
     *
     * @param array<int,string> $binds
     * @return array<string,mixed>
     */
    public function buildResticSpec(array $binds, string $envFile): array
    {
        $spec = $this->resticOverrides;
        $spec['binds'] = $binds;
        // Env-file kredensial milik service hanya dipakai bila pemanggil tidak
        // menyuplai `env_file` sendiri (override eksplisit dihormati).
        if ((!isset($spec['env_file']) || (string) $spec['env_file'] === '') && $envFile !== '') {
            $spec['env_file'] = $envFile;
        }
        // Kontrak §4.3: `VOLUME_BACKUP_IMAGE` kosong ⇒ image container dashboard.
        // Resolusi fail-fast di sini agar semua jalur (backup/forget/snapshots)
        // memakai image yang sama — bukan menebak di dalam `docker run`.
        // `apply()` sekaligus mengisi `dns` dari `HostConfig.Dns` dashboard
        // (best-effort; override eksplisit dihormati) agar helper restic tetap
        // bisa me-resolve S3 meski resolv.conf host rusak.
        return $this->imageResolver->apply(ResticRunner::normalizeSpec($spec));
    }
}
