<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Storage\SqliteDatabase;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Rencana tulis restore (pemetaan path bundle → tujuan, gate `data/apps` &
 * Let's Encrypt, merge `.env`, potongan entri per kelompok) dan penggantian DB
 * atomik **paling akhir**.
 *
 * Murni perencanaan + satu operasi destruktif ({@see self::replaceDatabase()})
 * yang hanya dipanggil setelah seluruh validasi & safety snapshot selesai.
 */
final class StateRestorePlanner
{
    private StateRestoreApplier $applier;

    private string $databasePath;

    private string $parkedRoot;

    private string $brandingDir;

    private string $appsPath;

    private string $letsencryptPath;

    private string $basePath;

    private string $dotenvPath;

    private string $sqliteFile;

    public function __construct(
        StateRestoreApplier $applier,
        string $databasePath,
        string $parkedRoot,
        string $brandingDir,
        string $appsPath,
        string $letsencryptPath,
        string $basePath,
        string $dotenvPath,
        string $sqliteFile
    ) {
        $this->applier = $applier;
        $this->databasePath = $databasePath;
        $this->parkedRoot = $parkedRoot;
        $this->brandingDir = $brandingDir;
        $this->appsPath = $appsPath;
        $this->letsencryptPath = $letsencryptPath;
        $this->basePath = $basePath;
        $this->dotenvPath = $dotenvPath;
        $this->sqliteFile = $sqliteFile;
    }

    /**
     * Rencana penulisan: berkas mana ke mana, symlink, gates `data/apps` &
     * Let's Encrypt, plus validasi symlink sisi tujuan SEBELUM efek samping.
     *
     * @param array<string,mixed> $manifest
     * @return array{files:array<int,array{bundle:string,root:string,relative:string,type:string,target:string}>,apps:bool,letsencrypt:bool,warnings:array<int,string>}
     */
    public function buildPlan(string $root, array $manifest, bool $letsencrypt): array
    {
        $plan = [];
        $warnings = [];
        $hasApps = false;
        $hasLetsencrypt = false;
        $entries = is_array($manifest['files'] ?? null) ? $manifest['files'] : [];

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $relative = (string) ($entry['path'] ?? '');
            $type = (string) ($entry['type'] ?? 'file');

            if (str_starts_with($relative, 'etc/letsencrypt/')) {
                $hasLetsencrypt = true;
                if (!$letsencrypt) {
                    continue;
                }
            }
            if (str_starts_with($relative, 'data/apps/')) {
                $hasApps = true;
            }

            $destination = $this->destinationFor($relative, $letsencrypt);
            if ($destination === null) {
                continue;
            }
            $target = StateRestoreFiles::assertPlainPath($destination['root'], $destination['relative'], $type === 'symlink');
            $plan[] = [
                'bundle' => $relative,
                'root' => $destination['root'],
                'relative' => $destination['relative'],
                'type' => $type,
                'target' => $type === 'symlink' ? (string) ($entry['target'] ?? '') : '',
            ];
        }

        if ($hasLetsencrypt && !$letsencrypt) {
            $warnings[] = 'Let\'s Encrypt dilewati (--no-letsencrypt): sertifikat tidak disalin.';
        }
        if ($hasApps && !is_dir($this->appsPath)) {
            $warnings[] = 'Direktori app tujuan belum ada: ' . $this->appsPath . ' (akan dibuat).';
        }

        return [
            'files' => $plan,
            'apps' => $hasApps,
            'letsencrypt' => $hasLetsencrypt,
            'warnings' => $warnings,
        ];
    }

    /**
     * Pemetaan path bundle → lokasi konfigurasi tujuan.
     *
     * @return array{root:string,relative:string}|null
     */
    private function destinationFor(string $path, bool $letsencrypt): ?array
    {
        foreach ([
            'data/env/' => $this->databasePath . '/env',
            'data/keys/' => $this->databasePath . '/keys',
            'data/parked/' => $this->parkedRoot,
            'data/branding/' => $this->brandingDir,
            'data/apps/' => $this->appsPath,
        ] as $prefix => $root) {
            if (str_starts_with($path, $prefix)) {
                return ['root' => $root, 'relative' => substr($path, strlen($prefix))];
            }
        }
        if ($path === 'data/restic/password') {
            return ['root' => $this->databasePath . '/restic', 'relative' => 'password'];
        }
        if (str_starts_with($path, 'etc/letsencrypt/')) {
            return $letsencrypt
                ? ['root' => $this->letsencryptPath, 'relative' => substr($path, strlen('etc/letsencrypt/'))]
                : null;
        }

        return null;
    }

    /**
     * @return array{mode:string,added:array<int,string>,warnings:array<int,string>}
     */
    public function planDotenv(string $root, string $dotenv): array
    {
        $bundleEnv = $root . '/etc/dashboard.env';
        if (!is_file($bundleEnv)) {
            return ['mode' => $dotenv, 'added' => [], 'warnings' => []];
        }
        if ($dotenv === 'none') {
            return [
                'mode' => 'none',
                'added' => [],
                'warnings' => ['etc/dashboard.env di bundle dilewati (--dotenv=none).'],
            ];
        }

        // Berkas biasa tidak boleh menimpa symlink — validasi sebelum efek samping.
        foreach ([$this->dotenvPath, $this->basePath . '/.env.restored'] as $target) {
            if (is_link($target)) {
                throw new InvalidArgumentException(
                    'Tujuan ' . $target . ' adalah symlink — restore tidak menimpa symlink dengan berkas biasa.'
                );
            }
        }

        $existing = StateRestoreFiles::readDotenvKeys($this->dotenvPath);
        $values = StateRestoreFiles::parseDotenv((string) file_get_contents($bundleEnv));
        $added = [];
        foreach ($values as $key => $value) {
            if (!StateRestoreFiles::isSecretDotenvKey($key) || array_key_exists($key, $existing)) {
                continue;
            }
            $added[] = $key;
        }

        return ['mode' => 'merge', 'added' => $added, 'warnings' => []];
    }

    /**
     * Ganti DB secara atomik: tulis ke berkas temp di direktori yang sama,
     * chmod 0600, lalu `rename()`. Hanya setelah itu WAL/SHM lama dibuang.
     */
    public function replaceDatabase(string $source): string
    {
        $dir = dirname($this->sqliteFile);
        StateRestoreFiles::ensureDir($dir, 0750);
        StateRestoreFiles::assertWritable($dir, 'Direktori basis data tujuan');

        $tmp = $dir . '/.rames-restore-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $this->applier->copyFile($source, $tmp, 0600);
            // Tutup handle SQLite proses ini SEBELUM berkas diganti: penutupan
            // connection bisa melakukan checkpoint WAL ke path lama, dan sidecar
            // yang lahir setelah rename akan menempel ke DB baru.
            SqliteDatabase::reset();
            if (!@rename($tmp, $this->sqliteFile)) {
                @unlink($tmp);
                throw new RuntimeException('Gagal mengganti basis data tujuan dengan hasil restore: ' . $this->sqliteFile . '.');
            }
        } catch (Throwable $e) {
            @unlink($tmp);
            throw $e instanceof RuntimeException ? $e : new RuntimeException(StateRestoreFiles::cleanMessage($e), 0, $e);
        }

        // Sidecar WAL/SHM lama milik inode DB sebelumnya.
        @unlink($this->sqliteFile . '-wal');
        @unlink($this->sqliteFile . '-shm');

        return $this->sqliteFile;
    }

    /**
     * Pisahkan rencana menjadi entri data dan entri Let's Encrypt.
     *
     * @param array<int,array{bundle:string,root:string,relative:string,type:string,target:string}> $files
     * @return array<int,array{bundle:string,root:string,relative:string,type:string,target:string}>
     */
    public function planEntries(array $files, bool $letsencrypt): array
    {
        return array_values(array_filter(
            $files,
            static fn (array $entry): bool => str_starts_with($entry['bundle'], 'etc/letsencrypt/') === $letsencrypt
        ));
    }
}
