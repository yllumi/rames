<?php
declare(strict_types=1);

namespace app\library\Update;

/**
 * Kepemilikan berkas & uid/gid helper self-update
 * (docs/SPECS.md §7.8 / docs/ARCHITECTURE.md §5.14).
 *
 * Helper update berjalan `--user <uid>:<gid>` = pemilik direktori repo supaya
 * berkas hasil `git pull`/build tetap milik user host (bukan root). Karena itu
 * seluruh pemeriksaan di sini menjawab satu pertanyaan: "bolehkah uid:gid
 * PEMILIK REPO menulis path ini?" — dihitung dari stat + bit mode, bukan
 * `is_writable()` yang selalu `true` bagi proses dashboard yang berjalan sebagai
 * root (CAP_DAC_OVERRIDE).
 *
 * Kelas ini juga memetakan sebab-sebab yang membuat uid:gid itu tidak bisa
 * dipakai: `fileowner()` gagal (path tidak ter-bind), pemilik root tanpa opt-in
 * `UPDATE_ALLOW_ROOT`, dan `.git` milik user lain (`detected dubious ownership`).
 *
 * Dipisah dari {@see UpdateService} agar orkestrasi tetap ringkas; signature,
 * perilaku, dan pesan galatnya identik. Seam uji `$ownerStat` (Closure)
 * diteruskan lewat konstruktor; metode statik murni tidak membaca `config()`.
 */
final class UpdateOwnership
{
    /**
     * @param \Closure|null $ownerStat seam uji: `(string $path): array{0:int|false,1:int|false}`
     *                      pengganti `fileowner()`/`filegroup()` direktori repo
     *                      (default: stat sungguhan). Dipakai uji untuk
     *                      mensimulasikan repo milik root / stat gagal tanpa
     *                      bergantung pada uid proses uji. Seam yang sama dipanggil
     *                      dengan `<root>/.git` saat memeriksa konsistensi
     *                      kepemilikan root (UPDATE_ALLOW_ROOT).
     */
    public function __construct(
        private readonly RepoInfo $repo,
        private readonly ?\Closure $ownerStat = null,
    ) {
    }

    /**
     * Pemilik direktori repo **mentah** (`false` = stat gagal). Dibedakan dari
     * `repoUid()`/`repoGid()` yang memetakan kegagalan ke 0, karena pesan galat
     * harus bisa membedakan "path tidak terbaca dari container" dari "pemiliknya
     * memang root".
     *
     * @return array{uid:int|false,gid:int|false}
     */
    public function repoOwnerStat(): array
    {
        if ($this->ownerStat !== null) {
            $stat = ($this->ownerStat)($this->repo->root());

            return [
                'uid' => $stat[0] ?? false,
                'gid' => $stat[1] ?? false,
            ];
        }

        return [
            'uid' => @fileowner($this->repo->root()),
            'gid' => @filegroup($this->repo->root()),
        ];
    }

    public function repoUid(): int
    {
        $uid = $this->repoOwnerStat()['uid'];

        return $uid === false ? 0 : (int) $uid;
    }

    public function repoGid(): int
    {
        $gid = $this->repoOwnerStat()['gid'];

        return $gid === false ? 0 : (int) $gid;
    }

    /**
     * `deploy.update_allow_root` (UPDATE_ALLOW_ROOT) — opt-in eksplisit untuk
     * instalasi yang seluruhnya dijalankan sebagai root. Default false: repo
     * milik root tetap ditolak seperti sebelumnya.
     */
    public function allowRootEnabled(): bool
    {
        // Pengaturan per agent yang dikelola dashboard MENANG atas env:
        // `secrets/agent-settings.env` dibaca ulang tiap preflight, sedangkan
        // env hanya terbaca saat container dibuat (butuh recreate).
        $fromSettings = \app\library\Agent\AgentRuntimeSettings::updateAllowRoot();
        if ($fromSettings !== null) {
            return $fromSettings;
        }

        return (bool) config('deploy.update_allow_root', false);
    }

    /**
     * Pemilik `<root>/.git` untuk pemeriksaan konsistensi kepemilikan root
     * (UPDATE_ALLOW_ROOT). Melewati seam `$ownerStat` bila ada (uji tidak boleh
     * bergantung uid nyata mesin), selain itu `fileowner()` sungguhan.
     */
    public function gitDirOwnerUid(): int|false
    {
        $path = rtrim($this->repo->root(), '/') . '/.git';
        if ($this->ownerStat !== null) {
            $stat = ($this->ownerStat)($path);

            return $stat[0] ?? false;
        }

        return @fileowner($path);
    }

    /**
     * GID socket Docker (agar helper bisa memakai `docker`/`docker compose`
     * dengan user non-root).
     */
    public function socketGid(): int
    {
        $socket = (string) config('deploy.docker_socket', '/var/run/docker.sock');
        $gid = @filegroup($socket);

        return $gid === false ? 0 : (int) $gid;
    }

    /**
     * Penyebab **git sendiri** menolak repo walau izin tulisnya cukup: `.git`
     * (gitdir) dimiliki uid lain daripada direktori repo, atau `.git` bukan
     * direktori. Murni `fileowner`/`filegroup`/`is_dir` — **tanpa** menjalankan
     * `git`, jadi murah dan bebas efek samping.
     *
     * Helper berjalan `--user <uid>:<gid>` = pemilik direktori repo
     * (SPECS §7.8 / ARCHITECTURE §5.14), sehingga git melihat gitdir milik user
     * lain dan berhenti dengan `fatal: detected dubious ownership in repository
     * at '<root>'` — pemeriksaan keamanan git yang **sengaja tidak** dilewati repo
     * ini (tidak ada `safe.directory` tambahan). Tanpa pemeriksaan ini update
     * sudah menyentuh repo lalu mati di tengah `git fetch` dengan pesan yang dulu
     * menyesatkan ("jaringan/DNS pada network …").
     *
     * Diuji empiris pada git image ini (2.49): `.git` milik uid lain tetap ditolak
     * walau gid-nya sama dengan gid helper dan bit setgid menyala (2775) — jadi
     * perbandingan **uid** sudah cukup. Bila suatu build git menerimanya, preflight
     * ini hanya fail-fast dengan jalan keluar `chown` (bukan penyebab kegagalan
     * baru); kalau toh lolos, klasifikasi galat di helper tetap mengenali
     * `dubious ownership`.
     *
     * @return string|null pesan galat siap pakai (path + owner yang ditemukan +
     *         owner repo + jalan keluar), atau null bila tidak ada masalah
     */
    public static function gitDirOwnershipError(string $root): ?string
    {
        $root = rtrim($root, '/');
        $gitDir = $root . '/.git';

        if (!file_exists($gitDir) && !is_link($gitDir)) {
            return null; // `.git` tidak ada → sudah ditangani pemeriksaan "bukan repo Git".
        }

        $gitUid = @fileowner($gitDir);
        $gitGid = @filegroup($gitDir);
        $repoUid = @fileowner($root);
        $repoGid = @filegroup($root);
        $repoOwner = self::ownerLabel($repoUid, $repoGid);
        $gitOwner = self::ownerLabel($gitUid, $gitGid);
        // Dipakai HANYA oleh cabang layout di bawah: `chown` baru berguna bila
        // pasangan kepemilikan benar-benar berbeda (uid DAN gid sama ⇒ `chown`
        // tidak mengubah apa pun, jadi jangan dicetak seolah wajib).
        $ownersDiffer = $gitUid !== $repoUid || $gitGid !== $repoGid;
        $fix = 'Perbaiki di host: sudo chown -R ' . $repoOwner . ' ' . $root;

        if (!is_dir($gitDir)) {
            $layout = '`.git` ada tetapi BUKAN direktori: ' . $gitDir . ' (ditemukan ' . $gitOwner
                . ', direktori repo ' . $repoOwner . ') — helper self-update membaca `.git/HEAD` langsung dan menjalankan '
                . '`git fetch` di dalam gitdir, sehingga layout berkas (worktree `gitdir:` / symlink rusak) tidak didukung. '
                . 'Perbaiki layoutnya: pakai layout repo normal (gitdir direktori di dalam repo — mis. `git clone`/`git init` '
                . 'ulang di tempat ini) atau jalankan update dari instalasi non-worktree.';

            return $ownersDiffer
                ? $layout . ' Kepemilikannya juga campur — samakan dulu: ' . $fix . '.'
                : $layout;
        }

        if ($gitUid === false || $repoUid === false || (int) $gitUid === (int) $repoUid) {
            return null;
        }

        return '`.git` dimiliki user lain: ' . $gitDir . ' dimiliki ' . $gitOwner . ', sedangkan direktori repo dimiliki '
            . $repoOwner . ' (uid:gid itulah yang dipakai helper) — helper berjalan sebagai pemilik direktori repo, dan git menolak '
            . 'repository milik user lain: "fatal: detected dubious ownership in repository at \'' . $root . '\'" '
            . '(repo ini sengaja tidak menambah `safe.directory`). ' . $fix . '.';
    }

    /**
     * Sebab **uid:gid pemilik direktori repo tidak bisa dipakai helper update**
     * (stat gagal atau pemiliknya root/uid 0) — `null` bila kepemilikannya wajar
     * (uid > 0, baik tertulis maupun tidak).
     *
     * Tiga sebab yang dulu memunculkan pesan yang sama di `start()`
     * ("Tidak bisa menentukan pemilik direktori repo (uid)") dibedakan di sini:
     *
     *  a. `fileowner()` gagal ⇒ direktori repo tidak terbaca dari dalam container
     *     (path tidak ada / bind-mount `${PWD}:${PWD}` hilang).
     *  b. pemilik = root (uid 0) dan dukungan root TIDAK di-opt-in ⇒ helper
     *     SENGAJA tidak dijalankan sebagai root (berkas hasil `git pull`/build akan
     *     jadi milik root dan repo milik user host rusak), jadi checkout hasil
     *     `sudo git clone`/`sudo ./agent/install.sh` tidak didukung — pesannya
     *     menyertakan perintah `chown` konkret + cara meng-opt-in root.
     *  c. pemilik = root dan `UPDATE_ALLOW_ROOT=true` ⇒ diloloskan HANYA bila
     *     kepemilikan konsisten (`.git` ada dan juga milik root). `.git` bukan
     *     milik root = kepemilikan campuran ⇒ ditolak dengan jalan keluar
     *     `sudo chown -R 0:0 <root>` (atau matikan opt-in).
     *
     * Aturan default **tidak dilonggarkan**: tanpa opt-in eksplisit, uid 0 tetap
     * ditolak. Statik-murni: tidak membaca `config()` — flag datang sebagai
     * parameter. `$gitUid` adalah seam uji (pemilik `.git`); `null` = `fileowner()`
     * sungguhan, sehingga uji tidak bergantung pada uid nyata mesin.
     *
     * @param int|false      $uid      hasil `fileowner()` direktori repo (false = stat gagal)
     * @param int|false      $gid      hasil `filegroup()` direktori repo
     * @param bool           $allowRoot UPDATE_ALLOW_ROOT (opt-in dukungan instalasi root)
     * @param int|false|null $gitUid   seam uji pemilik `<root>/.git` (null = stat sungguhan)
     * @return string|null pesan galat satu baris (path + sebab + jalan keluar)
     */
    public static function repoOwnerUnusableError(
        string $root,
        int|false $uid,
        int|false $gid,
        bool $allowRoot = false,
        int|false|null $gitUid = null,
    ): ?string {
        $root = rtrim($root, '/');
        if ($root === '') {
            $root = '/';
        }

        if ($uid === false) {
            return 'Direktori repo tidak bisa dibaca dari dalam container dashboard/agent: ' . $root
                . ' — `fileowner()` gagal, jadi pemilik direktori (uid:gid yang dipakai helper update) tidak bisa ditentukan '
                . 'dan update dibatalkan sebelum menyentuh repo. Pastikan path tersebut ada di host dan ter-bind ke container '
                . '(bind-mount `- ${PWD}:${PWD}` pada docker-compose.yml dashboard/agent), lalu deploy ulang dashboard.';
        }

        if ((int) $uid > 0) {
            return null;
        }

        if (!$allowRoot) {
            $fix = self::ownershipFixHint($root);

            return 'Direktori repo dimiliki root (uid:gid ' . self::ownerLabel($uid, $gid) . '): ' . $root
                . ' — self-update tidak dijalankan karena helper update berjalan `--user <uid>:<gid>` sebagai pemilik direktori repo; '
                . 'helper sebagai root akan meninggalkan berkas hasil `git pull`/build milik root di repo milik user host '
                . '(pull berikutnya dari SSH user itu gagal) — jadi checkout milik root memang tidak didukung. '
                . 'Perbaiki di host: sudo chown -R ' . $fix['owner'] . ' ' . $root
                . ($fix['concrete'] ? '' : ' (<uid>:<gid> = pemilik direktori induk repo, biasanya user yang menjalankan instalasi)')
                . ', lalu jalankan ulang update. Alternatif aman: ulangi instalasi sebagai user itu — sudo -u ' . $fix['user']
                . ' ./agent/install.sh … — jangan menjalankan helper sebagai root. '
                . 'Bila seluruh instalasi ini memang dijalankan sebagai root, set UPDATE_ALLOW_ROOT=true di environment '
                . '(dashboard: .env, agent: secrets/agent.env) lalu jalankan ulang update — dukungan root hanya aktif untuk '
                . 'repo yang kepemilikannya konsisten (direktori repo dan .git sama-sama root).';
        }

        // Opt-in root: loloskan hanya bila `.git` juga milik root (kepemilikan
        // konsisten). `.git` tidak ada = bukan repo Git ⇒ biarkan pemeriksaan
        // "bukan repo Git"/layout yang melaporkan sebabnya.
        $gitDir = $root . '/.git';
        if (!is_dir($gitDir) && !is_file($gitDir)) {
            return null;
        }

        $gitOwnerUid = $gitUid ?? @fileowner($gitDir);
        if ($gitOwnerUid === false || (int) $gitOwnerUid !== 0) {
            return 'Repo milik root tetapi ' . $gitDir . ' dimiliki uid '
                . ($gitOwnerUid === false ? '?' : (string) (int) $gitOwnerUid)
                . ' (kepemilikan campuran) — self-update dibatalkan; jalankan sudo chown -R 0:0 ' . $root
                . ' di host, atau matikan UPDATE_ALLOW_ROOT.';
        }

        return null;
    }

    /**
     * Jalan keluar `chown` untuk repo milik root: `uid:gid` pemilik **direktori
     * induk** repo (yang biasanya milik user host, bukan root). Placeholder
     * `<uid>:<gid>`/`<user>` dipakai bila induknya tidak terbaca atau juga milik
     * root — lebih baik daripada mencetak angka yang salah.
     *
     * @return array{owner:string,user:string,concrete:bool}
     */
    private static function ownershipFixHint(string $root): array
    {
        $parent = dirname($root === '/' ? '/' : $root);
        $uid = @fileowner($parent);
        $gid = @filegroup($parent);

        if ($uid === false || $gid === false || (int) $uid <= 0) {
            return ['owner' => '<uid>:<gid>', 'user' => '<user>', 'concrete' => false];
        }

        $user = '<user>';
        if (function_exists('posix_getpwuid')) {
            $pw = @posix_getpwuid((int) $uid);
            if (is_array($pw) && isset($pw['name']) && (string) $pw['name'] !== '') {
                $user = (string) $pw['name'];
            }
        }

        return ['owner' => (int) $uid . ':' . (int) $gid, 'user' => $user, 'concrete' => true];
    }

    /**
     * Label `uid:gid` untuk pesan galat (`?` bila stat gagal).
     *
     * Dipakai juga oleh {@see UpdateService::start()} saat menyusun pesan galat
     * pembatalan (uid:gid helper tidak bisa ditentukan).
     */
    public static function ownerLabel(int|false $uid, int|false $gid): string
    {
        return ($uid === false ? '?' : (string) $uid) . ':' . ($gid === false ? '?' : (string) $gid);
    }

    /**
     * Apakah `vendor/` perlu diperbaiki kepemilikannya sebelum `composer install`.
     *
     * `composer install` di helper berjalan sebagai **uid:gid pemilik repo**,
     * sedangkan bootstrap container dashboard berjalan sebagai **root** dan
     * membuat `vendor/` milik root pada instalasi baru. Akibatnya update pertama
     * yang menyentuh `composer.*` gagal di tengah jalan ("Could not delete
     * .../vendor/..." / "Permission denied"). Helper memperbaikinya dengan
     * `docker run --user 0 … chown -R`.
     *
     * `false` bila: uid helper sudah root, `vendor/` belum ada (composer membuat
     * sendiri sebagai helper), atau direktori memang bisa ditulis uid:gid itu.
     */
    public static function needsVendorOwnerRepair(string $root, int $uid, int $gid): bool
    {
        if ($uid === 0) {
            return false;
        }

        $vendor = rtrim($root, '/') . '/vendor';
        if (!is_dir($vendor)) {
            return false;
        }

        $paths = [$vendor];
        if (is_dir($vendor . '/composer')) {
            $paths[] = $vendor . '/composer';
        }

        foreach ($paths as $path) {
            if (!self::canUidWritePath($path, $uid, $gid)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Path yang WAJIB bisa ditulis oleh helper update (uid/gid pemilik repo).
     *
     * `$root` = worktree (`git checkout`/`merge` menulis berkas di sini),
     * `$root/.git` = indeks/HEAD (`index.lock`, `refs`), `$root/.git/objects` =
     * tempat `git fetch` menulis object baru, `$root/.git/refs` = tempat ref
     * remote ditulis.
     *
     * @return array<int,string>
     */
    public static function helperWritablePaths(string $root): array
    {
        $root = rtrim($root, '/');

        return [
            $root,
            $root . '/.git',
            $root . '/.git/objects',
            $root . '/.git/refs',
        ];
    }

    /**
     * Path helper yang TIDAK bisa ditulis uid/gid pemilik repo, lengkap dengan mode
     * oktalnya supaya pesan galat bisa langsung ditindaklanjuti. Kosong = aman.
     *
     * @return array<int,string> mis. ["/srv/rames/.git (mode 0755)"]
     */
    public static function unwritableHelperPaths(string $root, int $uid, int $gid): array
    {
        $offenders = [];
        foreach (self::helperWritablePaths($root) as $path) {
            if (self::canUidWritePath($path, $uid, $gid)) {
                continue;
            }
            $perms = @fileperms($path);
            $offenders[] = $path . ($perms === false ? ' (tidak ada)' : ' (mode ' . sprintf('%04o', $perms & 0777) . ')');
        }

        return $offenders;
    }

    /**
     * Bolehkah uid/gid ini menulis path tersebut? Dihitung dari **stat**
     * (owner/group/other + bit mode) — bukan `is_writable()`.
     *
     * Kenapa bukan `is_writable()`: preflight berjalan di container dashboard yang
     * berjalan sebagai **root**, dan bagi root `is_writable()` hampir selalu `true`
     * (CAP_DAC_OVERRIDE) — justru itu yang membuat bug kepemilikan lolos preflight.
     * Helper self-update **tidak** berjalan sebagai root: ia dijalankan
     * `--user <uid>:<gid>` = pemilik direktori repo (`repoUid()`/`repoGid()`,
     * SPECS §7.8 / ARCHITECTURE §5.14). Jadi pertanyaan yang benar adalah persis
     * "bolehkah uid:gid ITU menulis path ini?", dan jawabannya hanya bisa dibaca
     * dari kepemilikan + mode berkas.
     *
     * uid 0 dikecualikan: root menembus bit mode (selama bukan mount read-only),
     * jadi repo milik root tetap boleh di-update oleh helper root.
     *
     * Untuk **direktori**, bit `w` saja tidak cukup: `git fetch` membuat
     * subdirektori (`objects/xx`) dan berkas baru di dalamnya, jadi butuh `w` dan
     * `x` (traverse). Untuk berkas biasa, `w` sudah cukup.
     *
     * Path di ATAS `$root` sengaja tidak diperiksa: bind mount `${PWD}:${PWD}`
     * membuat direktori induk di dalam helper berasal dari image, bukan dari host,
     * sehingga memeriksanya justru menyesatkan.
     *
     * **Batas (disengaja):** ini pemeriksaan DAC murni. ACL POSIX, SELinux/AppArmor,
     * mount read-only, dan `chattr +i` **tidak** terlihat di sini — ACL yang
     * memberi izin tanpa bit mode bisa ditolak lebih awal (fail-fast), sedangkan
     * mount read-only/immutable bisa lolos dan baru gagal di helper (pesannya
     * terkalsifikasi sebagai kepemilikan/izin, bukan jaringan).
     *
     * @param string $path berkas/direktori yang diperiksa
     */
    public static function canUidWritePath(string $path, int $uid, int $gid): bool
    {
        if ($uid === 0) {
            return true;
        }

        $stat = @stat($path);
        if ($stat === false) {
            // Tidak ada (atau symlink rusak) → tidak bisa ditulis; git pasti gagal.
            return false;
        }

        $mode = (int) $stat['mode'];
        if ($uid === (int) $stat['uid']) {
            $bits = ($mode >> 6) & 07;
        } elseif ($gid === (int) $stat['gid']) {
            $bits = ($mode >> 3) & 07;
        } else {
            $bits = $mode & 07;
        }

        if (($bits & 02) === 0) {
            return false;
        }

        // Direktori: menulis entri baru juga butuh bit `x`.
        if (($mode & 0040000) !== 0) {
            return ($bits & 01) !== 0;
        }

        return true;
    }
}
