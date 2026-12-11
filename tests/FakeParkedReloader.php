<?php
declare(strict_types=1);

namespace Tests;

use app\library\Nginx\NginxReloader;

/**
 * Reloader Nginx palsu untuk uji worker op domain parkir (`parked_*`) —
 * TIDAK pernah menjalankan helper container/`docker`/Nginx host (diaktifkan
 * lewat env `RAMES_PARKED_RELOADER_CLASS`, pola sama dengan
 * `RAMES_SELF_UPDATE_CLASS`).
 *
 * Uji subproses `cli/deploy.php` memakai kelas ini supaya jalur **nyata**
 * `ParkedNginxOps::remove()` tetap dieksekusi (hapus config + berkas konten di
 * direktori temp) tanpa menyentuh host: hanya reload-nya yang diganti.
 *
 * Env:
 *  - `FAKE_PARKED_RELOAD_LOG`  : berkas JSON tempat setiap panggilan dicatat;
 *  - `FAKE_PARKED_RELOAD_FAIL` : pesan galat ⇒ `reload()` melaporkan gagal
 *                                (menguji jalur "config Nginx ditolak").
 */
final class FakeParkedReloader extends NginxReloader
{
    public function __construct()
    {
        // Sengaja tidak memanggil parent::__construct — reload() di-override;
        // konstruktor induk membaca config runtime & menyiapkan ProcessRunner.
    }

    public function reload(): array
    {
        $calls = $this->calls();
        $calls[] = ['reload' => true];
        $path = (string) (getenv('FAKE_PARKED_RELOAD_LOG') ?: '');
        if ($path !== '') {
            @file_put_contents($path, (string) json_encode($calls, JSON_PRETTY_PRINT), LOCK_EX);
        }

        $failure = trim((string) (getenv('FAKE_PARKED_RELOAD_FAIL') ?: ''));
        if ($failure !== '') {
            return ['ok' => false, 'message' => 'Config Nginx tidak valid.', 'error' => $failure, 'output' => $failure];
        }

        return ['ok' => true, 'message' => 'Reload Nginx berhasil (fake).', 'error' => null, 'output' => ''];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function calls(): array
    {
        $path = (string) (getenv('FAKE_PARKED_RELOAD_LOG') ?: '');
        if ($path === '' || !is_file($path)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }
}
