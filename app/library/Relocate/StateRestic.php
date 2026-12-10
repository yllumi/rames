<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Support\ProcessRunner;
use app\library\Support\SigchldGuard;
use InvalidArgumentException;
use RuntimeException;

/**
 * Pembungkus restic untuk repo **state dashboard** (relokasi, Fase 1).
 *
 * Berbeda dari {@see \app\library\Backup\ResticRunner} (volume app, helper
 * container), restic di sini dijalankan **di dalam container dashboard**: proses
 * ini sudah melihat seluruh path state (`database/`, `.env`, `apps/`, …), jadi
 * tidak perlu helper.
 *
 * Aturan keras:
 *  - argv selalu **array** lewat {@see ProcessRunner} + {@see SigchldGuard}
 *    (tanpa string shell, tanpa injection);
 *  - passphrase **hanya** lewat `--password-file` (nilai tidak pernah di argv);
 *    kredensial S3 dibaca restic dari environment container;
 *  - repo yang memuat kredensial (`user:pass@host`) ditolak — §8h.8;
 *  - timeout dari config, tidak pernah tak terbatas.
 *
 * Instance menerima seam callable untuk uji:
 * `callable(array<int,string> $argv, int $timeout): array{exit:int,stdout:string,stderr:string}`.
 */
final class StateRestic
{
    /** Tag wajib setiap snapshot state — dasar retensi & filter. */
    public const TAG = 'rames-state';

    /** Pola id/ref snapshot yang boleh masuk argv. */
    public const SNAPSHOT_REF_PATTERN = '/^(latest|[0-9a-fA-F]{4,64})$/';

    /** Pola tag restic (sama dengan ResticRunner). */
    private const TAG_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/';

    /** Kunci retensi yang didukung (subset `restic forget`). */
    private const KEEP_KEYS = ['daily', 'weekly', 'monthly'];

    private const DEFAULT_TIMEOUT = 1800;

    private string $repository;

    private string $passwordFile;

    private int $timeout;

    /** @var callable(array<int,string>,int):array{exit:int,stdout:string,stderr:string} */
    private $runner;

    /**
     * @param callable(array<int,string>,int):array{exit:int,stdout:string,stderr:string}|null $runner
     */
    public function __construct(
        string $repository,
        string $passwordFile,
        int $timeout = self::DEFAULT_TIMEOUT,
        ?callable $runner = null
    ) {
        $this->repository = trim($repository);
        $this->passwordFile = trim($passwordFile);
        $this->timeout = $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT;
        $this->runner = $runner ?? self::defaultRunner(...);
    }

    /**
     * Instance dari config (`RESTIC_STATE_*`, `STATE_BACKUP_TIMEOUT`).
     *
     * @param callable(array<int,string>,int):array{exit:int,stdout:string,stderr:string}|null $runner
     */
    public static function fromConfig(?callable $runner = null): self
    {
        return new self(
            (string) config('deploy.restic_state_repository', ''),
            (string) config('deploy.restic_state_password_file', ''),
            (int) config('deploy.state_backup_timeout', self::DEFAULT_TIMEOUT),
            $runner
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

    /**
     * Repo & path password terisi (belum tentu valid).
     */
    public function configured(): bool
    {
        return $this->repository !== '' && $this->passwordFile !== '';
    }

    /**
     * Fail-fast sebelum efek samping/spawn.
     *
     * @throws RuntimeException pesan actionable tanpa menggemakan nilai env
     */
    public function assertConfigured(): void
    {
        if ($this->repository === '') {
            throw new RuntimeException(
                'Repo state restic belum dikonfigurasi: isi RESTIC_STATE_REPOSITORY (mis. s3:https://…/bucket/rames-state).'
            );
        }
        if ($this->passwordFile === '') {
            throw new RuntimeException(
                'Passphrase restic state belum dikonfigurasi: isi RESTIC_STATE_PASSWORD_FILE (berkas 0600).'
            );
        }
        self::assertRepository($this->repository);
        if (!is_file($this->passwordFile) || !is_readable($this->passwordFile)) {
            throw new RuntimeException('Berkas passphrase restic state tidak ditemukan/tidak terbaca: ' . $this->passwordFile . '.');
        }
    }

    /**
     * Repo sudah diinisialisasi (`restic cat config` exit 0).
     */
    public function exists(): bool
    {
        return $this->exec(self::catConfigArgv($this->repository, $this->passwordFile))['exit'] === 0;
    }

    /**
     * `restic init` idempoten — repo yang sudah ada menjadi no-op.
     */
    public function init(): void
    {
        if ($this->exists()) {
            return;
        }
        $result = $this->exec(self::initArgv($this->repository, $this->passwordFile));
        if ($result['exit'] === 0) {
            return;
        }
        if (preg_match('/already (exists|initialized)/i', $result['stderr'] . $result['stdout']) === 1) {
            return; // balapan dua proses init — repo sudah ada
        }
        throw new RuntimeException('restic init gagal: ' . self::cleanOutput($result));
    }

    /**
     * Backup direktori staging; kembalikan id snapshot dari keluaran `--json`.
     *
     * @param array<int,string> $tags tag tambahan (tag `rames-state` selalu ditambahkan)
     * @throws RuntimeException
     */
    public function backup(string $dir, array $tags = []): string
    {
        $result = $this->exec(self::backupArgv($this->repository, $this->passwordFile, $dir, $tags));
        if ($result['exit'] !== 0) {
            throw new RuntimeException('restic backup gagal: ' . self::cleanOutput($result));
        }
        $snapshot = self::parseSnapshotId($result['stdout']);
        if ($snapshot === null) {
            throw new RuntimeException('restic backup selesai tetapi snapshot id tidak ditemukan di keluaran.');
        }

        return $snapshot;
    }

    /**
     * Daftar snapshot state (`restic snapshots --json`, difilter tag `rames-state`).
     *
     * @return array<int,array<string,mixed>>
     */
    public function snapshots(): array
    {
        $result = $this->exec(self::snapshotsArgv($this->repository, $this->passwordFile));
        if ($result['exit'] !== 0) {
            throw new RuntimeException('restic snapshots gagal: ' . self::cleanOutput($result));
        }
        $data = json_decode($result['stdout'], true);
        if (!is_array($data)) {
            throw new RuntimeException('Keluaran `restic snapshots --json` tidak bisa dibaca.');
        }

        return array_values(array_filter($data, static fn (mixed $row): bool => is_array($row)));
    }

    /**
     * Ambil & validasi `manifest.json` dari snapshot.
     *
     * @return array<string,mixed>
     * @throws RuntimeException
     */
    public function dumpManifest(string $snapshot): array
    {
        $result = $this->exec(self::dumpArgv($this->repository, $this->passwordFile, $snapshot));
        if ($result['exit'] !== 0) {
            throw new RuntimeException('restic dump manifest gagal: ' . self::cleanOutput($result));
        }
        $manifest = json_decode($result['stdout'], true);
        if (!is_array($manifest)) {
            throw new RuntimeException('Manifest snapshot tidak bisa dibaca (JSON tidak valid).');
        }
        StateBundle::validateManifest($manifest);

        return $manifest;
    }

    /**
     * Restore snapshot ke direktori target (`restic restore <id> --target …`).
     *
     * Target wajib path absolut & sudah ada; isi target dibersihkan pemanggil
     * (restore fase 2 memakai staging 0700 di `sys_get_temp_dir()`).
     *
     * @throws RuntimeException
     */
    public function restore(string $snapshot, string $target): void
    {
        $result = $this->exec(self::restoreArgv($this->repository, $this->passwordFile, $snapshot, $target));
        if ($result['exit'] !== 0) {
            throw new RuntimeException('restic restore gagal: ' . self::cleanOutput($result));
        }
    }

    /**
     * Retensi `restic forget --prune --keep-* --tag rames-state`.
     *
     * @return array<string,mixed> ringkasan keluaran `--json` (atau `['output' => …]`)
     */
    public function applyRetention(int $daily, int $weekly, int $monthly): array
    {
        // Defense-in-depth: `forget --prune` tanpa `--keep-*` menghapus SEMUA
        // snapshot. StateBackup sudah fail-fast; guard ini menjaga pemanggil lain.
        if ($daily <= 0 && $weekly <= 0 && $monthly <= 0) {
            throw new InvalidArgumentException(
                'minimal satu STATE_BACKUP_KEEP_* harus > 0 (daily/weekly/monthly semuanya 0).'
            );
        }
        $result = $this->exec(self::retentionArgv($this->repository, $this->passwordFile, $daily, $weekly, $monthly));
        if ($result['exit'] !== 0) {
            throw new RuntimeException('restic forget gagal: ' . self::cleanOutput($result));
        }
        $decoded = json_decode($result['stdout'], true);

        return is_array($decoded) ? $decoded : ['output' => trim($result['stdout'])];
    }

    // ==================================================================
    // Pembentuk argv (statik murni — tanpa I/O)
    // ==================================================================

    /**
     * @return array<int,string>
     */
    public static function catConfigArgv(string $repository, string $passwordFile): array
    {
        return self::baseArgv($repository, $passwordFile, ['cat', 'config']);
    }

    /**
     * @return array<int,string>
     */
    public static function initArgv(string $repository, string $passwordFile): array
    {
        return self::baseArgv($repository, $passwordFile, ['init']);
    }

    /**
     * @param array<int,string> $tags
     * @return array<int,string>
     */
    public static function backupArgv(string $repository, string $passwordFile, string $dir, array $tags = []): array
    {
        if ($dir === '' || !str_starts_with($dir, '/') || str_contains($dir, "\0")) {
            throw new RuntimeException('Direktori backup state harus path absolut.');
        }
        $args = ['backup', $dir, '--json', '--tag', self::TAG];
        foreach ($tags as $tag) {
            $args[] = '--tag';
            $args[] = self::assertTag((string) $tag);
        }

        return self::baseArgv($repository, $passwordFile, $args);
    }

    /**
     * @return array<int,string>
     */
    public static function snapshotsArgv(string $repository, string $passwordFile): array
    {
        return self::baseArgv($repository, $passwordFile, ['snapshots', '--json', '--tag', self::TAG]);
    }

    /**
     * @return array<int,string>
     */
    public static function dumpArgv(string $repository, string $passwordFile, string $snapshot): array
    {
        if (preg_match(self::SNAPSHOT_REF_PATTERN, $snapshot) !== 1) {
            throw new RuntimeException('Id snapshot tidak valid: "' . $snapshot . '".');
        }

        return self::baseArgv($repository, $passwordFile, ['dump', $snapshot, StateBundle::MANIFEST_NAME]);
    }

    /**
     * @return array<int,string>
     */
    public static function restoreArgv(string $repository, string $passwordFile, string $snapshot, string $target): array
    {
        if (preg_match(self::SNAPSHOT_REF_PATTERN, $snapshot) !== 1) {
            throw new RuntimeException('Id snapshot tidak valid: "' . $snapshot . '".');
        }
        $target = rtrim($target, '/');
        if ($target === '' || !str_starts_with($target, '/') || str_contains($target, "\0")) {
            throw new RuntimeException('Target restore state harus path absolut.');
        }

        return self::baseArgv($repository, $passwordFile, ['restore', $snapshot, '--target', $target]);
    }

    /**
     * @return array<int,string>
     */
    public static function retentionArgv(string $repository, string $passwordFile, int $daily, int $weekly, int $monthly): array
    {
        $args = ['forget', '--prune'];
        foreach (['daily' => $daily, 'weekly' => $weekly, 'monthly' => $monthly] as $key => $value) {
            if (!in_array($key, self::KEEP_KEYS, true)) {
                continue; // tak mungkin; jaga daftar putih tetap eksplisit
            }
            if ($value > 0) {
                $args[] = '--keep-' . $key;
                $args[] = (string) $value;
            }
        }
        $args[] = '--tag';
        $args[] = self::TAG;
        $args[] = '--json';

        return self::baseArgv($repository, $passwordFile, $args);
    }

    /**
     * @param array<int,string> $resticArgs
     * @return array<int,string>
     */
    private static function baseArgv(string $repository, string $passwordFile, array $resticArgs): array
    {
        self::assertRepository($repository);
        if (trim($passwordFile) === '' || str_contains($passwordFile, "\0")) {
            throw new RuntimeException('Passphrase restic state belum dikonfigurasi (RESTIC_STATE_PASSWORD_FILE).');
        }
        $argv = ['restic', '--repo', $repository, '--password-file', $passwordFile];
        foreach ($resticArgs as $arg) {
            $argv[] = (string) $arg;
        }

        return $argv;
    }

    /**
     * Repo wajib tidak kosong dan tidak memuat kredensial userinfo.
     *
     * @throws RuntimeException
     */
    public static function assertRepository(string $repository): string
    {
        if (trim($repository) === '') {
            throw new RuntimeException('Repo state restic belum dikonfigurasi: isi RESTIC_STATE_REPOSITORY.');
        }
        // `s3:https://user:pass@host/bucket` tidak dikenali parse_url sebagai
        // userinfo (skema restic berlapis), jadi authority diperiksa manual.
        $marker = strpos($repository, '://');
        if ($marker !== false) {
            $start = $marker + 3;
            $slash = strpos($repository, '/', $start);
            $authority = $slash === false ? substr($repository, $start) : substr($repository, $start, $slash - $start);
            if (str_contains($authority, '@')) {
                throw new RuntimeException(
                    'RESTIC_STATE_REPOSITORY tidak boleh memuat kredensial (userinfo) — kredensial S3 dibaca dari environment container.'
                );
            }
        }

        return $repository;
    }

    /**
     * @throws RuntimeException
     */
    public static function assertTag(string $tag): string
    {
        if (preg_match(self::TAG_PATTERN, $tag) !== 1) {
            throw new RuntimeException('Tag restic tidak valid: "' . $tag . '".');
        }

        return $tag;
    }

    /**
     * Ambil snapshot id dari keluaran `restic backup --json`.
     */
    public static function parseSnapshotId(string $output): ?string
    {
        foreach (explode("\n", $output) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] !== '{') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (is_array($decoded) && is_string($decoded['snapshot_id'] ?? null)
                && preg_match('/^[0-9a-fA-F]{4,64}$/', $decoded['snapshot_id']) === 1) {
                return strtolower($decoded['snapshot_id']);
            }
        }
        if (preg_match('/snapshot ([0-9a-fA-F]{4,64}) saved/i', $output, $m) === 1) {
            return strtolower($m[1]);
        }

        return null;
    }

    // ==================================================================
    // Eksekusi
    // ==================================================================

    /**
     * @param array<int,string> $argv
     * @return array{exit:int,stdout:string,stderr:string}
     */
    private function exec(array $argv): array
    {
        $this->assertConfigured();
        $result = ($this->runner)($argv, $this->timeout);
        if (!is_array($result) || !array_key_exists('exit', $result)) {
            throw new RuntimeException('Runner restic mengembalikan hasil yang tidak valid.');
        }

        return [
            'exit' => (int) $result['exit'],
            'stdout' => (string) ($result['stdout'] ?? ''),
            'stderr' => (string) ($result['stderr'] ?? ''),
        ];
    }

    /**
     * Runner default: array argv + bypass_shell via ProcessRunner, SIGCHLD
     * dipulihkan lebih dulu (worker persistent bisa mewarisi SIG_IGN).
     *
     * @param array<int,string> $argv
     * @return array{exit:int,stdout:string,stderr:string}
     */
    private static function defaultRunner(array $argv, int $timeout): array
    {
        $result = SigchldGuard::withDefault(
            static fn (): array => (new ProcessRunner())->run($argv, null, $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT)
        );

        return [
            'exit' => (int) $result['code'],
            'stdout' => $result['stdout'],
            'stderr' => $result['timedOut'] ? 'timeout setelah ' . $timeout . ' detik' : $result['stderr'],
        ];
    }

    /**
     * Ringkas keluaran galat (tanpa NUL, maks 800 karakter).
     *
     * @param array{exit:int,stdout:string,stderr:string} $result
     */
    private static function cleanOutput(array $result): string
    {
        $message = trim($result['stderr'] !== '' ? $result['stderr'] : $result['stdout']);
        $message = str_replace("\0", '', $message);
        if ($message === '') {
            return 'exit code ' . $result['exit'];
        }

        return strlen($message) > 800 ? substr($message, 0, 800) . '…' : $message;
    }
}
