<?php
declare(strict_types=1);

namespace app\library\Agent;

use app\library\Deploy\ComposeSource;
use app\library\Git\GitService;
use app\library\Support\ProcessRunner;
use RuntimeException;

/**
 * Checkout repo app (`source=repo`/`git`) **di server agent** — clone hanya
 * bila checkout belum ada; identitas repo (URL/branch/remote) adalah satu-
 * satunya dasar keputusan "ini repo yang sama".
 *
 * Clone adalah pekerjaan **host tempat container berjalan**, bukan control
 * plane: `LocalDeployer::deploy()` di agent hanya `revParse` direktori yang
 * sudah ada. Semua pesan galat mencetak URL repo lewat
 * {@see self::redactRepoUrl()} supaya userinfo (`user:pass@`) tidak pernah
 * tampil di UI/log.
 *
 * Stateless: path, `GitService`, dan `ProcessRunner` disuntik lewat konstruktor
 * (seam uji); tidak ada cache statik maupun state lintas-pemakaian.
 */
final class AgentArtifactRepo
{
    private ?GitService $git;
    private ?ProcessRunner $runner;

    /**
     * @param AgentArtifactPaths $paths  path app/key di server agent
     * @param GitService|null $git       seam uji: operasi git (default `new GitService()`)
     * @param ProcessRunner|null $runner seam uji: probe `git remote get-url` (default `new ProcessRunner()`)
     */
    public function __construct(
        private AgentArtifactPaths $paths,
        ?GitService $git = null,
        ?ProcessRunner $runner = null,
    ) {
        $this->git = $git;
        $this->runner = $runner;
    }

    /**
     * Pastikan direktori app berisi **checkout repo yang benar** di server ini.
     *
     * Aturan (plan §4.3/§5 F1 — clone adalah pekerjaan host, bukan control plane):
     *  - direktori belum ada / kosong ⇒ clone (`git clone --depth=1 --single-branch`
     *    lewat `GitService` agent) memakai `repo_url`, `branch`, dan deploy key
     *    yang baru ditulis; hasilnya di-`rename()` dari direktori sementara;
     *  - direktori sudah repo dengan remote **sama** ⇒ tidak clone ulang
     *    (deploy berikutnya memakai `git pull`/`checkout` `LocalDeployer`);
     *  - direktori sudah repo dengan remote **berbeda**, atau non-kosong tanpa
     *    `.git` ⇒ melempar (tidak meng-clone di atas data yang bukan milik app ini).
     *
     * Idempoten: clone kedua tidak menghapus/menimpa apa pun (tidak ada clone).
     *
     * **Higienitas kredensial**: semua pesan di sini mencetak URL repo lewat
     * {@see self::redactRepoUrl()} — userinfo (`user:pass@`, termasuk password yang
     * memuat `@`) tidak pernah tampil di pesan yang dibaca user/log; host & path
     * tetap ada supaya pesannya bisa didiagnosis.
     *
     * @param array<string,mixed> $app
     * @param string|null $sshKeyContent isi deploy key job ini (hanya untuk sanitasi pesan galat)
     * @throws RuntimeException clone gagal / direktori bentrok / direktori tak bisa dipasang
     */
    public function ensureRepoClone(array $app, string $repoUrl, ?string $sshKeyContent): void
    {
        $name = AgentArtifactMaterializer::appDirName($app);
        $dir = $this->paths->appDir($name);
        $remote = is_dir($dir) ? $this->remote($dir) : '';

        if ($remote !== '') {
            if (!self::sameRepoUrl($remote, $repoUrl)) {
                // Kedua URL masuk pesan yang bisa dibaca user ⇒ **wajib** lewat
                // `redactRepoUrl()`: userinfo (`user:pass@`) tidak pernah tampil,
                // host/path tetap ada supaya pesannya bisa didiagnosis.
                throw new RuntimeException(
                    'Direktori artefak app (' . $dir . ') sudah berisi repo lain ('
                    . self::redactRepoUrl($remote) . '), bukan "' . self::redactRepoUrl($repoUrl)
                    . '". Dibiarkan utuh — pindahkan/hapus direktori itu lebih dulu (penimpaan '
                    . 'diam-diam dilarang).'
                );
            }

            return;
        }

        if (is_dir($dir)) {
            if (!AgentArtifactPaths::isEmptyDir($dir)) {
                throw new RuntimeException(
                    'Direktori artefak app (' . $dir . ') sudah ada dan bukan clone git (tanpa remote `.git`). '
                    . 'Dibiarkan utuh supaya berkas di dalamnya tidak hilang — pindahkan/hapus manual lalu '
                    . 'deploy lagi.'
                );
            }
            if (!@rmdir($dir)) {
                throw new RuntimeException('Gagal menyiapkan direktori artefak app (' . $dir . ') untuk clone.');
            }
        }

        $parent = $this->paths->appsPath();
        if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new RuntimeException('Gagal membuat direktori artefak app (' . $parent . ').');
        }

        // Clone ke direktori sementara (satu filesystem ⇒ `rename()` atomik), baru
        // dipasang ke nama app: direktori app tidak pernah terlihat setengah jadi.
        $tmp = $parent . '/' . AgentArtifactMaterializer::CLONE_TMP_PREFIX . $name . '-' . bin2hex(random_bytes(4));

        // Kunci dipakai hanya bila berkasnya benar-benar ada (path dibaca dari
        // metadata `ssh_key` — jalur yang sama dengan `LocalDeployer`). Metadata
        // itu sendiri tidak boleh menggagalkan clone: nilai tak sah ⇒ clone tanpa
        // kunci (git yang akan melaporkan masalah akses repo).
        try {
            $keyPath = $this->paths->keyPath($app);
        } catch (RuntimeException) {
            $keyPath = '';
        }

        try {
            $this->git()->clone($repoUrl, self::branchOf($app), $tmp, $keyPath !== '' && is_file($keyPath) ? $keyPath : null);
        } catch (\Throwable $e) {
            AgentArtifactPaths::removeTree($tmp);
            throw new RuntimeException(
                'Clone repo "' . self::redactRepoUrl($repoUrl) . '" gagal di server agent ini: '
                . AgentArtifactMaterializer::sanitizeError($e->getMessage(), [AgentArtifactPackager::KEY_SSH_KEY => $sshKeyContent])
                . ' Direktori sementara dibersihkan; perbaiki akses repo (deploy key di repo / cabang) lalu '
                . 'deploy ulang.',
                0,
                $e
            );
        }

        if (!@rename($tmp, $dir)) {
            AgentArtifactPaths::removeTree($tmp);
            throw new RuntimeException('Gagal memasang hasil clone repo ke direktori artefak app (' . $dir . ').');
        }
    }

    /**
     * URL remote `origin` direktori app — `''` bila direktori bukan repo git
     * (read-only, tanpa jaringan).
     */
    public function remote(string $dir): string
    {
        $result = $this->runner()->run(
            ['git', '-C', $dir, 'remote', 'get-url', 'origin'],
            null,
            AgentArtifactMaterializer::REMOTE_TIMEOUT
        );

        return $result['code'] === 0 ? trim((string) $result['stdout']) : '';
    }

    /**
     * Apakah dua URL repo menunjuk repo yang sama. Perbandingan **longgar tapi
     * aman**: tanpa pengaruh huruf besar/kecil, garis miring di ujung, dan akhiran
     * `.git` — bentuk yang biasa ditulis user (`…/repo` vs `…/repo.git`).
     */
    public static function sameRepoUrl(string $a, string $b): bool
    {
        $normalize = static function (string $url): string {
            $url = strtolower(trim($url));
            $url = rtrim($url, '/');
            if (str_ends_with($url, '.git')) {
                $url = substr($url, 0, -4);
            }

            return rtrim($url, '/');
        };

        return $normalize($a) === $normalize($b);
    }

    /**
     * URL repo app **bila app memang app repo** (`source=repo`/`git`, punya
     * `repo_url`, dan bukan app ber-template) — `''` untuk app compose/template.
     *
     * @param array<string,mixed> $app
     */
    public static function repoUrlOf(array $app): string
    {
        if (!ComposeSource::isGit($app) || AgentArtifactPackager::templateSlug($app) !== '') {
            return '';
        }

        return is_scalar($app['repo_url'] ?? null) ? trim((string) $app['repo_url']) : '';
    }

    /**
     * Branch yang dipakai clone: `branch` app, fallback `main` (sama dengan
     * default `LocalDeployer::rebuild()`).
     *
     * @param array<string,mixed> $app
     */
    public static function branchOf(array $app): string
    {
        $branch = is_scalar($app['branch'] ?? null) ? trim((string) $app['branch']) : '';

        return $branch !== '' ? $branch : 'main';
    }

    /**
     * URL repo **tanpa userinfo** (`user:password@`) untuk pesan yang bisa dibaca
     * user: URL repo private sering ditulis dengan kredensial di dalamnya, dan
     * pesan ini tampil di wizard/log. Sisanya dibiarkan apa adanya supaya pesannya
     * tetap bisa didiagnosis.
     *
     * Seluruh userinfo dibuang — **termasuk password yang memuat `@`**
     * (`https://user:p@ss@host/x.git`): pola `[^/]*@` (serakah, berhenti di `/`
     * pertama) memakan sampai `@` **terakhir** sebelum path. Pola `[^/@]*@` salah:
     * ia berhenti di `@` pertama sehingga menyisakan ekor password.
     *
     * URL scp-like (`git@host:org/repo.git`) tidak punya skema `://`, jadi tidak
     * punya userinfo berpassword — regex ini sengaja **tidak** menyentuhnya.
     */
    public static function redactRepoUrl(string $url): string
    {
        return (string) preg_replace('#^([a-z][a-z0-9+.-]*://)[^/]*@#i', '$1', $url);
    }

    /** Operasi git agent (`GitService` — array + `bypass_shell`, bebas injection). */
    private function git(): GitService
    {
        return $this->git ??= new GitService();
    }

    /** Runner proses untuk probe read-only (`SigchldGuard` ditangani `ProcessRunner`). */
    private function runner(): ProcessRunner
    {
        return $this->runner ??= new ProcessRunner();
    }
}
