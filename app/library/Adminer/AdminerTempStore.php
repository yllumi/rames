<?php
declare(strict_types=1);

namespace app\library\Adminer;

use Workerman\Timer;

/**
 * Berkas sementara respons proxy Adminer: direktori temp, penjadwalan
 * penghapusan, prune oportunistik, serta helper baca/buang/jar.
 *
 * Instance hanya membawa direktori temp (di-inject lewat konstruktor); tidak
 * ada state lintas-request. Method statik murni dipakai lintas kelas.
 */
final class AdminerTempStore
{
    private string $tempDir;

    public function __construct(string $tempDir)
    {
        $this->tempDir = $tempDir;
    }

    /**
     * Direktori temp efektif (setelah resolusi {@see AdminerTempDir::path()}).
     */
    public function tempDir(): string
    {
        return AdminerTempDir::path($this->tempDir);
    }

    /**
     * Jadwalkan penghapusan berkas sementara (Workerman membaca berkas setelah
     * handler kembali, jadi pembersihan tidak boleh sinkron).
     */
    public function scheduleCleanup(string $path, int $delaySeconds = 600): void
    {
        if ($path === '') {
            return;
        }
        try {
            Timer::add($delaySeconds, static function () use ($path): void {
                @unlink($path);
            }, [], false);
        } catch (\Throwable $e) {
            // Tanpa event loop (CLI/test): andalkan prune oportunistik.
        }
    }

    /**
     * Prune oportunistik berkas respons basi (backstop bila `Timer` tidak
     * tersedia — mis. proses CLI/test). Delegasi ke {@see AdminerTempDir::prune()}
     * yang idempoten & tidak pernah melempar.
     */
    public function pruneTempDir(): void
    {
        AdminerTempDir::prune($this->tempDir());
    }

    /**
     * Baca sebagian berkas body (dibatasi agar halaman login tidak pernah besar).
     */
    public static function readBody(string $path, int $maxBytes): string
    {
        if ($path === '' || !is_file($path)) {
            return '';
        }
        $data = @file_get_contents($path, false, null, 0, $maxBytes);

        return $data === false ? '' : $data;
    }

    public static function discard(string $path): void
    {
        if ($path !== '') {
            @unlink($path);
        }
    }

    /**
     * @param array<mixed> $jar
     * @return array<string,string>
     */
    public static function sanitizeJar(array $jar): array
    {
        $out = [];
        foreach ($jar as $name => $value) {
            $name = (string) $name;
            if ($name === '' || !is_scalar($value)) {
                continue;
            }
            $out[$name] = (string) $value;
        }

        return $out;
    }
}
