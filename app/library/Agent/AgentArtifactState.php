<?php
declare(strict_types=1);

namespace app\library\Agent;

use app\library\Deploy\EnvManager;
use RuntimeException;

/**
 * Keadaan direktori artefak app di server agent: membuang sisa app yang sudah
 * dihapus, melaporkan keadaan direktori secara **read-only** (preflight create
 * app), dan membuang seluruh artefak app saat app dihapus di control plane.
 *
 * Keputusan "direktori ini milik siapa" selalu dari penanda kepemilikan
 * ({@see AgentArtifactMaterializer::MARKER_FILE}) atau dari identitas repo
 * (remote `origin`) — tidak pernah ditebak dari isi direktori. Data yang tidak
 * dikenali **tidak pernah** dihapus; pemanggil yang memutuskan
 * {@see self::dropStaleDir()} boleh berjalan.
 *
 * Stateless: path, repo, dan penulis artefak disuntik lewat konstruktor; tidak
 * ada cache statik maupun state lintas-pemakaian.
 */
final class AgentArtifactState
{
    public function __construct(
        private AgentArtifactPaths $paths,
        private AgentArtifactRepo $repo,
        private AgentArtifactWriter $writer,
    ) {
    }

    /**
     * Buang direktori artefak app bila penanda kepemilikannya milik **id app
     * lain** — `true` bila ada direktori yang dibuang.
     *
     * Dipanggil {@see AgentJobRequestService::start()} (jalur `POST /jobs` agen)
     * **sesudah** {@see AgentAppProjection::upsert()} dijalankan controller,
     * yang menjamin tidak ada app lain yang memegang nama itu di store agent
     * (baris basi bernama sama dibuang). Nama direktori app ditentukan oleh
     * nama app, sehingga direktori
     * `apps/<name>` yang penandanya milik id lain **bukan** milik app lain yang
     * sah di server ini: ia sisa app lama. Tanpa dibuang, materialisasi app ini
     * ditolak penanda kepemilikan ({@see AgentArtifactWriter::ensureOwnedDir()})
     * dan nama app itu tidak bisa dipakai lagi di server ini (GOTCHA §8 no. 35).
     *
     * Direktori milik app ini dan direktori **tanpa** penanda tidak disentuh:
     * yang pertama sudah benar, yang kedua adalah data tak dikenal — tetap
     * ditolak `ensureOwnedDir()`, bukan dihapus.
     *
     * @param array<string,mixed> $app
     * @return bool true bila direktori sisa dibuang
     * @throws RuntimeException direktori sisa tidak bisa dibuang (jangan lanjutkan dengan error yang menyesatkan)
     */
    public function dropStaleDir(array $app): bool
    {
        $dir = $this->paths->appDir(AgentArtifactMaterializer::appDirName($app));
        if (!is_dir($dir)) {
            return false;
        }

        $marker = $this->writer->readMarker($dir);
        $owner = is_array($marker) && is_scalar($marker['app_id'] ?? null) ? trim((string) $marker['app_id']) : '';
        if ($owner === '' || $owner === (string) ($app['id'] ?? '')) {
            return false;
        }

        AgentArtifactPaths::removeTree($dir);
        if (is_dir($dir)) {
            throw new RuntimeException(
                'Direktori artefak app (' . $dir . ') berisi artefak app lain dan tidak bisa dibuang otomatis. '
                . 'Bereskan direktori itu di server agent (izin/isi), lalu deploy ulang.'
            );
        }

        return true;
    }

    /**
     * Keadaan direktori artefak `apps/<name>` **di server ini** — preflight
     * **read-only** untuk create app di control plane (`POST /apps/check`).
     *
     * Kenapa perlu: jalur materialisasi memang menolak direktori milik orang lain
     * ({@see AgentArtifactWriter::ensureOwnedDir()} /
     * {@see AgentArtifactRepo::ensureRepoClone()}), tetapi penolakan itu baru
     * terjadi **sesudah** record app dibuat di control plane — user melihatnya
     * sebagai "deploy gagal", bukan sebagai "nama app tidak bisa dipakai".
     * Preflight ini memindahkan penolakan itu ke depan, sebelum ada efek samping
     * apa pun.
     *
     * Keadaan **aman** bagi app ini (cermin keputusan jalur job):
     *  - `free`  — path belum ada / direktori kosong (sisa job yang gagal);
     *  - `owned` — penanda kepemilikannya milik **app ini** (deploy ulang app yang
     *              sama), **atau** direktori tanpa penanda yang berisi checkout git
     *              dengan remote origin **sama** dengan `repo_url` app
     *              (⟷ `ensureRepoClone()` menerimanya: remote sama ⇒ tidak clone
     *              ulang, deploy lanjut). Yang kedua hanya diperiksa bila payload
     *              membawa `repo_url`;
     *  - `stale` — penanda kepemilikannya milik **id app lain**: sisa app yang
     *              sudah dihapus di control plane ⇒ nanti dibuang
     *              {@see self::dropStaleDir()} saat job benar-benar datang
     *              (keputusan pembuangan tetap milik pemanggil jalur job).
     *
     * `blocked` = jalur job pasti menolaknya, jadi create harus berhenti lebih
     * dulu. Tiga sebab, semuanya **tidak pernah** dihapus otomatis Rames:
     *  1. path ada tetapi **bukan direktori** (berkas/symlink dangling) — `mkdir`
     *     di jalur job akan gagal;
     *  2. direktori non-kosong tanpa penanda kepemilikan yang **sah**, dan (bila
     *     `repo_url` dikirim) bukan checkout git ber-remote sama — cermin pesan
     *     `ensureRepoClone()` yang menyebut repo lain, atau data tak dikenal;
     *  3. penanda ada tetapi `app_id`-nya tidak terbaca (data tak dikenal).
     *
     * ## Probe remote (read-only, tanpa jaringan)
     * Perbandingan remote memakai {@see AgentArtifactRepo::remote()} yang sama
     * dengan jalur job (`git -C <dir> remote get-url origin`,
     * `AgentArtifactMaterializer::REMOTE_TIMEOUT`), dan **hanya** dijalankan bila:
     * direktori ada & non-kosong, **tanpa** penanda kepemilikan, `{dir}/.git`
     * ada (cek murah sebelum menyentuh proses), **dan** payload membawa
     * `repo_url` non-kosong. Tanpa salah satu syarat itu tidak ada proses yang
     * dijalankan sama sekali. `.git` yang berupa **berkas** (git worktree /
     * submodule) sengaja tidak diprobe: hasilnya `blocked` — fail-safe, karena
     * kepemilikannya tidak bisa dipastikan dengan murah.
     *
     * Tanpa mutasi apa pun: tidak ada `mkdir`/`unlink`/`rename`/penulisan penanda,
     * dan isi direktori (termasuk `mtime`) dibiarkan apa adanya (dibuktikan uji).
     *
     * @param array<string,mixed> $app minimal `{id,name}`; `repo_url` opsional
     *                                 (metadata non-rahasia — JANGAN kirim `env`,
     *                                 deploy key, atau token ke sini)
     * @return array{state:string,available:bool,message:string}
     * @throws RuntimeException nama app tidak sah (pemanggil menerjemahkannya jadi 400)
     */
    public function appDirState(array $app): array
    {
        $name = AgentArtifactMaterializer::appDirName($app);
        $dir = $this->paths->appDir($name);

        // (1) Path ada tetapi bukan direktori: berkas biasa atau symlink dangling.
        // `mkdir()` di jalur job akan gagal, jadi ini `blocked` — bukan `free`.
        if (!is_dir($dir) && (file_exists($dir) || is_link($dir))) {
            return [
                'state' => 'blocked',
                'available' => false,
                'message' => 'Di server ini sudah ada berkas bernama `apps/' . $name . '` (bukan direktori), '
                    . 'sehingga direktori artefak app tidak bisa dibuat. Rames tidak pernah menghapus data yang '
                    . 'tidak dikenalinya: pindahkan atau hapus berkas `apps/' . $name . '` secara manual di '
                    . 'server agent itu, lalu deploy ulang — atau pakai nama app lain.',
            ];
        }

        if (!is_dir($dir) || AgentArtifactPaths::isEmptyDir($dir)) {
            return ['state' => 'free', 'available' => true, 'message' => ''];
        }

        $marker = $this->writer->readMarker($dir);
        $owner = is_array($marker) && is_scalar($marker['app_id'] ?? null)
            ? trim((string) $marker['app_id'])
            : '';

        if ($marker !== null && $owner !== '') {
            return $owner === (string) ($app['id'] ?? '')
                ? ['state' => 'owned', 'available' => true, 'message' => '']
                : ['state' => 'stale', 'available' => true, 'message' => ''];
        }

        // (2) Direktori non-kosong tanpa penanda yang sah. Bila pemanggil mengirim
        // `repo_url`, keputusannya harus sama dengan `ensureRepoClone()`: checkout
        // git ber-remote **sama** diterima jalur job ⇒ bukan `blocked`.
        $repoUrl = is_scalar($app['repo_url'] ?? null) ? trim((string) $app['repo_url']) : '';
        if ($repoUrl !== '' && is_dir($dir . '/.git')) {
            $remote = $this->repo->remote($dir);
            if ($remote !== '' && AgentArtifactRepo::sameRepoUrl($remote, $repoUrl)) {
                return ['state' => 'owned', 'available' => true, 'message' => ''];
            }
            if ($remote !== '') {
                return [
                    'state' => 'blocked',
                    'available' => false,
                    'message' => 'Direktori `apps/' . $name . '` di server ini sudah berisi repo lain ('
                        . AgentArtifactRepo::redactRepoUrl($remote) . '), bukan "' . AgentArtifactRepo::redactRepoUrl($repoUrl)
                        . '". Rames tidak menimpa checkout orang lain '
                        . 'diam-diam: pindahkan atau hapus direktori `apps/' . $name . '` secara manual di '
                        . 'server agent itu, lalu deploy ulang — atau pakai nama app lain.',
                ];
            }
        }

        return [
            'state' => 'blocked',
            'available' => false,
            'message' => 'Direktori `apps/' . $name . '` di server ini sudah ada dan berisi data tanpa '
                . 'penanda kepemilikan Rames. Rames tidak pernah menghapus data yang tidak dikenalinya: '
                . 'pindahkan atau hapus direktori `apps/' . $name . '` secara manual di server agent itu, '
                . 'lalu deploy ulang — atau pakai nama app lain.',
        ];
    }

    /**
     * Buang **seluruh** artefak app di server ini: direktori app (termasuk
     * penanda), deploy key (`+ .pub`), dan managed env file app.
     *
     * Dipakai saat app **dihapus di control plane** — worker agent memanggilnya
     * bersama {@see \app\library\Agent\AgentAppProjection::forget()} (penanda
     * `forget` di payload job `teardown`). Langkah ini **wajib**: tanpa membuang
     * direktori, nama app tetap "terpakai" di server ini dan create berikutnya
     * dengan nama sama ditolak penanda kepemilikan (GOTCHA §8 no. 35).
     *
     * Cermin dari pembersihan jalur lokal (`DeploymentController::delete()`:
     * `cleanupDir()` + `SshKeyManager::remove()` + `EnvManager::remove()`) —
     * sengaja memakai path yang sama dengan penulisnya
     * ({@see AgentArtifactPaths::keyPath()}, `{database_path}/env`), bukan path
     * yang ditebak.
     *
     * Idempoten: apa pun yang tidak ada dilewati. Gagal membuang direktori ⇒
     * melempar (pemanggil mencatatnya sebagai peringatan, tidak menggagalkan
     * penghapusan app yang sudah ter-teardown); kegagalan kunci/env bersifat
     * best-effort seperti jalur lokal.
     *
     * @param array<string,mixed> $app
     * @throws RuntimeException direktori app tidak bisa dibuang
     */
    public function forget(array $app): void
    {
        $name = AgentArtifactMaterializer::appDirName($app);

        $dir = $this->paths->appDir($name);
        if (is_dir($dir)) {
            AgentArtifactPaths::removeTree($dir);
            if (is_dir($dir)) {
                throw new RuntimeException('Gagal menghapus direktori artefak app (' . $dir . ').');
            }
        }

        // Deploy key: path yang sama dengan penulisnya. Metadata `ssh_key` tak
        // sah ⇒ tidak ada yang dibuang (bukan alasan menggagalkan pembersihan).
        $key = '';
        try {
            $key = $this->paths->keyPath($app);
        } catch (RuntimeException) {
            $key = '';
        }
        foreach ($key !== '' ? [$key, $key . '.pub'] : [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        // Managed env file app (`{database_path}/env/<name>.env`, mode 0600).
        try {
            (new EnvManager($this->paths->databasePath() . '/env'))->remove($name);
        } catch (\Throwable) {
            // Direktori env tidak bisa ditentukan: pembersihan ini hygiene,
            // bukan syarat sahnya penghapusan app.
        }
    }
}
