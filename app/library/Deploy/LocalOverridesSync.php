<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Git\GitService;
use RuntimeException;

/**
 * Sinkronisasi override compose terkelola Rames (env, network, nama container,
 * batas resource) dan pemindahan sementara override yang belum dilacak Git saat
 * pindah branch.
 *
 * Tanpa state lintas-pemakaian: seluruh data datang dari parameter/disk.
 */
final class LocalOverridesSync
{
    public function __construct(
        private readonly EnvManager $env,
        private readonly NetworkManager $network,
        private readonly LocalAppFiles $files,
    ) {
    }

    /**
     * Simpan override managed yang belum dilacak Git agar checkout antar-branch
     * tidak menimpa atau membuang konfigurasi generated yang dimiliki Rames.
     *
     * @return array<string,array{contents:string,mode:int}>
     */
    public function captureUntrackedManagedOverrides(string $dir, GitService $git): array
    {
        $saved = [];
        foreach (glob(rtrim($dir, '/') . '/' . ComposeSource::GENERATED_PREFIX . '*') ?: [] as $path) {
            if (!is_file($path) || is_link($path)) {
                continue;
            }
            $name = basename($path);
            if ($git->isTracked($dir, $name)) {
                continue;
            }
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException('Gagal menyimpan override managed "' . $name . '" sebelum pindah branch.');
            }
            $mode = fileperms($path);
            $saved[$name] = ['contents' => $contents, 'mode' => $mode === false ? 0644 : ($mode & 0777)];
        }

        return $saved;
    }

    /**
     * Pindahkan snapshot override sebelum checkout agar file target branch tidak
     * dapat menimpa data managed. Snapshot selalu dipasang kembali di jalur sukses
     * maupun pemulihan.
     *
     * @param array<string,array{contents:string,mode:int}> $saved
     */
    public function removeManagedOverrides(string $dir, array $saved): void
    {
        foreach (array_keys($saved) as $name) {
            $path = rtrim($dir, '/') . '/' . $name;
            if (is_file($path) && !unlink($path)) {
                $this->restoreManagedOverrides($dir, $saved);
                throw new RuntimeException('Gagal memindahkan override managed "' . $name . '" sebelum pindah branch.');
            }
        }
    }

    /**
     * Pulihkan isi override managed yang dipindahkan untuk checkout. Tulis atomik
     * agar worker terputus di tengah tidak meninggalkan file parsial.
     *
     * @param array<string,array{contents:string,mode:int}> $saved
     */
    public function restoreManagedOverrides(string $dir, array $saved): void
    {
        foreach ($saved as $name => $entry) {
            $path = rtrim($dir, '/') . '/' . $name;
            $temp = tempnam(rtrim($dir, '/'), '.rames-branch-override-');
            if ($temp === false) {
                throw new RuntimeException('Gagal memulihkan override managed "' . $name . '".');
            }
            @chmod($temp, 0600);
            $handle = @fopen($temp, 'wb');
            if ($handle === false) {
                @unlink($temp);
                throw new RuntimeException('Gagal memulihkan override managed "' . $name . '".');
            }
            $contents = $entry['contents'];
            $offset = 0;
            $length = strlen($contents);
            while ($offset < $length) {
                $written = fwrite($handle, substr($contents, $offset));
                if ($written === false || $written === 0) {
                    fclose($handle);
                    @unlink($temp);
                    throw new RuntimeException('Gagal memulihkan override managed "' . $name . '".');
                }
                $offset += $written;
            }
            fflush($handle);
            fclose($handle);
            @chmod($temp, $entry['mode']);
            if (!@rename($temp, $path)) {
                @unlink($temp);
                throw new RuntimeException('Gagal memasang kembali override managed "' . $name . '".');
            }
        }
    }

    /**
     * Sinkronkan seluruh override terkelola (env, jaringan, nama container,
     * batas resource) ke disk, lalu **hitung ulang** daftar compose files.
     *
     * Gejala yang ditangkal: di server agent, `apply_env` pertama berjalan
     * TANPA env (nilai env tidak sampai ke container sampai apply berikutnya),
     * dan saat env dikosongkan `up` justru menerima entri file yang sudah
     * dihapus.
     *
     * Sebab: `LocalAppFiles::resolveComposeFiles()` membuang entri override
     * generated yang berkasnya **belum ada**
     * (`ComposeSource::filterMissingGenerated()`), sedangkan berkas
     * `docker-compose.override.env.yml` baru ditulis oleh `EnvManager::sync()`
     * di langkah sinkronisasi — jadi daftar yang dihitung sebelum sync tidak
     * pernah memuatnya. Sebaliknya, saat env dikosongkan `EnvManager::sync()`
     * menghapus berkasnya tetapi entri di daftar lama masih ada.
     *
     * Penangkal: hitung ulang daftar file SESUDAH semua sync (idempoten —
     * `resolveComposeFiles()` hanya menyaring isi/entri yang tidak valid).
     *
     * @param array<string,mixed> $app
     * @param array<int,string>   $files daftar file hasil `resolveComposeFiles()` sebelum sync
     * @return array<int,string> daftar file yang benar-benar ada setelah sync
     */
    public function syncManagedOverrides(array $app, string $dir, array $files): array
    {
        // Layout berkas override: app folder project menulis ke `<folder>/.rames/`
        // (folder user tidak boleh dikotori berkas baru di root-nya), app lain
        // tetap di direktori app seperti sebelumnya.
        $overrides = ComposeOverrides::forApp($app, $dir);

        // Sinkronkan managed env file + override env + external networks
        // (idempoten, aman bila kosong)
        $this->env->sync($app, $dir, $files, $overrides);
        $this->network->sync($app, $dir, $files, $overrides);
        ContainerNames::sync($app, $dir, $files, $overrides);
        ResourceLimits::sync($app, $dir, $files, $overrides);

        return $this->files->resolveComposeFiles($app, $dir);
    }
}
