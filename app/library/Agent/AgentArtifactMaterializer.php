<?php
declare(strict_types=1);

namespace app\library\Agent;

use app\library\Deploy\ComposeSource;
use app\library\Git\GitService;
use app\library\Support\ProcessRunner;
use app\library\Template\TemplateCatalog;
use InvalidArgumentException;
use RuntimeException;

/**
 * Materialisasi **artefak app** di sisi **agent** (misi `ms-f1-artifacts`,
 * plan §4.3/§5 F1) — dipanggil `AgentJobController` **sebelum** worker
 * (`cli/deploy.php`) di-spawn.
 *
 * Sebab: worker agent langsung membaca direktori app (`apps/<name>/`) dan
 * deploy key (`database/keys/`). Bila artefak itu belum ada, deploy gagal *di
 * tengah* dengan pesan yang tidak menjelaskan apa pun (`docker compose` tidak
 * menemukan file, `git clone` tidak menemukan kunci). Maka:
 *
 *  - file compose utama app `source` compose/template ditulis **sebelum** spawn;
 *  - **berkas override port** pilihan user (`docker-compose.override.yml` +
 *    `docker-compose.override.ports.yml`, misi F1 celah B) ditulis dari
 *    `artifacts.files` — control plane tidak menulis berkas itu di host-nya untuk
 *    app agent, jadi inilah satu-satunya jalur yang membuat pilihan host port
 *    user berlaku (agent tidak meregenerasi port dari metadata);
 *  - deploy key SSH ditulis `0600` di dalam direktori `0700`;
 *  - app ber-template di-materialisasi dari katalog template milik agent
 *    (`templates/<slug>/`) lewat jalur yang **sama** dengan control plane
 *    (`TemplateCatalog::materialize()`);
 *  - app **repo** (`source=repo`/`git`) di-**clone di agent** (`GitService`)
 *    memakai `repo_url`, `branch`, dan deploy key yang baru saja ditulis. Ini
 *    pekerjaan yang **tidak boleh** dilakukan control plane: checkout repo
 *    adalah aset host tempat container berjalan, dan `LocalDeployer::deploy()`
 *    di agent hanya `revParse` direktori yang sudah ada. Bila direktori app
 *    sudah berupa repo dengan remote yang **sama** ⇒ tidak clone ulang (deploy
 *    berikutnya memakai `git fetch`/`checkout` `LocalDeployer`); bila remote
 *    berbeda (atau direktori non-kosong tanpa `.git`) ⇒ **ditolak**, tidak
 *    ditimpa;
 *  - bentuk & tipe payload `artifacts` diverifikasi di sini
 *    ({@see self::validate()}) — kunci asing, nama berkas berbahaya, atau isi
 *    kosong ditolak, bukan ditulis.
 *
 * ## Path yang dipakai (bukan tebakan)
 * | Artefak | Path | Rujukan |
 * |---|---|---|
 * | direktori app | `{deploy.apps_path}/{name}` | `LocalDeployer::appDir()` (`DeployerFactory` menyuntik `deploy.apps_path`) |
 * | file compose | `…/{name}/<compose_files[0]>` | `ComposeSource::resolveMainFile()` |
 * | deploy key | `{deploy.database_path}/{ssh_key}` (fallback `{deploy.ssh_keys_path}/{name}`) | `LocalDeployer::appSshKeyPath()` — itulah pembaca di agent; mode dir `0700`/file `0600` sama seperti `SshKeyManager` |
 * | checkout repo (`source=git`) | `{deploy.apps_path}/{name}` (clone sementara `apps/.rames-clone-*` ⇒ `rename`) | pembaca: `LocalDeployer::deploy()`/`rebuild()` (`git -C <dir> rev-parse`/`pull`) |
 *
 * ## Siklus hidup artefak (jangan hanya menulis)
 *  - **saat app dihapus di control plane**, worker agent memanggil
 *    {@see self::forget()} (penanda `forget` di payload job `teardown`):
 *    direktori app + deploy key + managed env file dibuang, sama seperti
 *    `DeploymentController::delete()` di host lokal (cleanupDir + `SshKeyManager::remove()`
 *    + `EnvManager::remove()`). Tanpa ini nama app tetap "terpakai" oleh
 *    direktorinya dan app berikutnya dengan nama sama tidak bisa dibuat;
 *  - **direktori sisa app yang sudah dihapus** di server agent (instalasi lama /
 *    penghapusan yang gagal separuh) dibuang lebih dulu oleh
 *    {@see self::dropStaleDir()} — dipanggil `AgentJobController` **setelah**
 *    proyeksi menjamin tidak ada app lain yang memegang nama itu. Direktori
 *    milik app ini dan direktori **tanpa** penanda tidak pernah disentuh jalur
 *    itu.
 *
 * ## Fail-fast (dilarang menimpa diam-diam)
 *  - direktori app sudah ada dan **bukan** milik app ini (penanda
 *    {@see self::MARKER_FILE} berisi id app lain, atau direktori non-kosong
 *    tanpa penanda) ⇒ melempar, **tidak** menimpa — kecuali direktori itu
 *    terbukti sisa app yang sudah dihapus dan pemanggil sudah membuangnya lebih
 *    dulu lewat {@see self::dropStaleDir()} (keputusan ada di pemanggil, bukan
 *    di sini);
 *  - direktori app repo sudah ada, non-kosong, dan bukan clone git dari
 *    `repo_url` ⇒ melempar (tidak meng-clone di atas data orang lain);
 *  - clone repo gagal ⇒ melempar dengan pesan jelas, direktori sementara
 *    dibersihkan (direktori app tidak pernah terlihat setengah jadi);
 *  - app mode compose tanpa file compose (tidak dikirim job ini **dan** tidak
 *    ada di disk agent) ⇒ melempar sebelum menulis apa pun;
 *  - template tidak ada di checkout agent ⇒ melempar (jangan deploy setengah jadi).
 *
 * ## Idempoten
 * Job ulang hanya **menimpa** artefak dengan isi terbaru (tulis-lalu-rename
 * untuk kunci, `LOCK_EX` untuk berkas lain) dan **tidak pernah menghapus**
 * sesuatu. App tanpa artefak & **bukan** app repo tidak menyentuh disk sama
 * sekali; app repo hanya di-clone saat checkout-nya belum ada.
 *
 * ## Rahasia
 * Isi `ssh_key` **tidak pernah** masuk pesan galat ({@see self::sanitizeError()}),
 * rekaman job ({@see \app\library\Agent\AgentJobStore}), atau log. Yang ditulis
 * hanya ke berkas `0600`.
 *
 * Stateless & instansi (bukan statik murni) karena path di-override saat tes
 * (pola `EnvManager`/`TemplateCatalog`); dipanggil di dalam request `POST /jobs`,
 * bukan dari konstruktor kelas lain.
 *
 * ## Pembagian tanggung jawab (perilaku tidak berubah)
 * Kelas ini tetap **pintu masuk tunggal** (validasi payload + sanitasi galat +
 * urutan efek samping); pekerjaan berkas dipecah ke kolaborator satu direktori:
 *  - {@see AgentArtifactRepo} — clone/identitas repo (`git clone`, remote, URL,
 *    branch);
 *  - {@see AgentArtifactWriter} — tulis compose/berkas/template/deploy key +
 *    penanda kepemilikan direktori;
 *  - {@see AgentArtifactState} — `dropStaleDir()`, `appDirState()`, `forget()`;
 *  - {@see AgentArtifactPaths} — sumber tunggal path artefak (`apps/`,
 *    `database/`, `database/keys/`) + utilitas direktori.
 */
final class AgentArtifactMaterializer
{
    /** Nama file compose default bila payload tidak menyebutkannya. */
    public const DEFAULT_COMPOSE_NAME = ComposeSource::MAIN_FILES[0];

    /**
     * Penanda kepemilikan direktori app (ditulis materializer, bukan user).
     * Isinya `{app_id, name, updated_at}` — dipakai untuk menolak menimpa
     * direktori milik app lain dengan nama yang sama.
     */
    public const MARKER_FILE = '.rames-artifact.json';

    /** Mode berkas kunci privat & direktorinya (sama seperti `SshKeyManager`). */
    public const PRIVATE_KEY_MODE = 0600;
    public const PRIVATE_KEY_DIR_MODE = 0700;

    /** Plafon ukuran artefak (nilai sama dengan konstanta `ComposeSource`). */
    public const MAX_COMPOSE_BYTES = ComposeSource::MAX_FILE_BYTES;
    public const MAX_TOTAL_BYTES = ComposeSource::MAX_TOTAL_BYTES;
    public const MAX_FILES = 64;

    /** Bentuk slug template yang sah (sama dengan `TemplateCatalog::isValidSlug()`). */
    public const SLUG_PATTERN = '/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/';

    /**
     * Awalan direktori **sementara** hasil clone di `apps_path`
     * (`apps/.rames-clone-<name>-<acak>`) — di-`rename()` ke direktori app
     * setelah clone sukses, dibersihkan bila clone gagal.
     */
    public const CLONE_TMP_PREFIX = '.rames-clone-';

    /** Timeout probe read-only `git remote get-url` (detik). */
    public const REMOTE_TIMEOUT = 30;

    private ?string $appsPath;
    private ?string $databasePath;
    private ?string $keysDir;
    private ?TemplateCatalog $catalog;
    private ?GitService $git;
    private ?ProcessRunner $runner;

    /**
     * @param string|null $appsPath     direktori app agent (default `deploy.apps_path`)
     * @param string|null $databasePath direktori data agent (default `deploy.database_path`)
     * @param string|null $keysDir      direktori deploy key (default `deploy.ssh_keys_path`)
     * @param TemplateCatalog|null $catalog katalog template agent (default `deploy.templates_path`)
     * @param GitService|null $git      seam uji: operasi git (default `new GitService()`)
     * @param ProcessRunner|null $runner seam uji: probe `git remote get-url` (default `new ProcessRunner()`)
     */
    public function __construct(
        ?string $appsPath = null,
        ?string $databasePath = null,
        ?string $keysDir = null,
        ?TemplateCatalog $catalog = null,
        ?GitService $git = null,
        ?ProcessRunner $runner = null,
    ) {
        $this->appsPath = $appsPath;
        $this->databasePath = $databasePath;
        $this->keysDir = $keysDir;
        $this->catalog = $catalog;
        $this->git = $git;
        $this->runner = $runner;
    }

    // ==================================================================
    // Validasi payload
    // ==================================================================

    /**
     * Verifikasi **bentuk & tipe** payload `artifacts` lalu kembalikan bentuk
     * ternormalisasi (kunci selalu lengkap; `null` = tidak ada).
     *
     * Kontrak bentuk: {@see AgentArtifactPackager::KEYS}. Kunci asing ditolak
     * (bukan diabaikan) supaya kontrak lintas-sisi tidak melenceng diam-diam.
     *
     * @param array<string,mixed> $artifacts
     * @return array{compose:?string,compose_name:?string,template:?string,ssh_key:?string,files:array<string,string>}
     * @throws InvalidArgumentException bentuk/tipe tidak sesuai
     */
    public static function validate(array $artifacts): array
    {
        foreach (array_keys($artifacts) as $key) {
            if (!is_string($key) || !in_array($key, AgentArtifactPackager::KEYS, true)) {
                throw new InvalidArgumentException(
                    'Artefak job memuat kunci tak dikenal (`' . (is_scalar($key) ? (string) $key : gettype($key)) . '`).'
                );
            }
        }

        $normalized = [
            AgentArtifactPackager::KEY_COMPOSE => null,
            AgentArtifactPackager::KEY_COMPOSE_NAME => null,
            AgentArtifactPackager::KEY_TEMPLATE => null,
            AgentArtifactPackager::KEY_SSH_KEY => null,
            AgentArtifactPackager::KEY_FILES => [],
        ];

        foreach ([AgentArtifactPackager::KEY_COMPOSE, AgentArtifactPackager::KEY_COMPOSE_NAME, AgentArtifactPackager::KEY_TEMPLATE] as $key) {
            $value = $artifacts[$key] ?? null;
            if ($value === null) {
                continue;
            }
            if (!is_string($value)) {
                throw new InvalidArgumentException('Artefak `' . $key . '` harus string.');
            }
            $normalized[$key] = $value;
        }

        $sshKey = $artifacts[AgentArtifactPackager::KEY_SSH_KEY] ?? null;
        if ($sshKey !== null && !is_string($sshKey)) {
            throw new InvalidArgumentException('Artefak `ssh_key` harus string.');
        }
        $normalized[AgentArtifactPackager::KEY_SSH_KEY] = $sshKey === '' ? null : $sshKey;

        if (($normalized[AgentArtifactPackager::KEY_COMPOSE] ?? null) !== null
            && trim((string) $normalized[AgentArtifactPackager::KEY_COMPOSE]) === '') {
            throw new InvalidArgumentException('Artefak `compose` ada tapi isinya kosong.');
        }
        if ($normalized[AgentArtifactPackager::KEY_COMPOSE] !== null
            && strlen($normalized[AgentArtifactPackager::KEY_COMPOSE]) > self::MAX_COMPOSE_BYTES) {
            throw new InvalidArgumentException('Artefak `compose` terlalu besar.');
        }
        if ($normalized[AgentArtifactPackager::KEY_TEMPLATE] !== null) {
            $slug = trim($normalized[AgentArtifactPackager::KEY_TEMPLATE]);
            if (preg_match(self::SLUG_PATTERN, $slug) !== 1 || strlen($slug) > 63) {
                throw new InvalidArgumentException('Artefak `template` bukan slug template yang sah.');
            }
            $normalized[AgentArtifactPackager::KEY_TEMPLATE] = $slug;
        }
        if ($normalized[AgentArtifactPackager::KEY_COMPOSE_NAME] !== null) {
            $normalized[AgentArtifactPackager::KEY_COMPOSE_NAME] = AgentArtifactWriter::composeName((string) $normalized[AgentArtifactPackager::KEY_COMPOSE_NAME]);
            if ($normalized[AgentArtifactPackager::KEY_COMPOSE] === null) {
                throw new InvalidArgumentException('Artefak `compose_name` tanpa `compose` tidak ada gunanya.');
            }
        }

        $rawFiles = $artifacts[AgentArtifactPackager::KEY_FILES] ?? [];
        if (!is_array($rawFiles)) {
            throw new InvalidArgumentException('Artefak `files` harus map nama berkas ⇒ isi.');
        }
        $total = 0;
        $files = [];
        foreach ($rawFiles as $file => $content) {
            if (!is_string($file) || !is_string($content)) {
                throw new InvalidArgumentException('Artefak `files` harus map nama berkas ⇒ isi (string).');
            }
            if (count($files) >= self::MAX_FILES) {
                throw new InvalidArgumentException('Artefak `files` memuat terlalu banyak berkas.');
            }
            $safe = AgentArtifactWriter::safeName($file);
            if (str_starts_with(basename($safe), ComposeSource::GENERATED_PREFIX)
                && !in_array($safe, AgentArtifactPackager::PORT_OVERRIDE_FILES, true)) {
                throw new InvalidArgumentException('Berkas `' . $safe . '` dikelola sistem dan tidak boleh dikirim.');
            }
            if (ComposeSource::isMainFileName($safe)) {
                throw new InvalidArgumentException('Berkas `' . $safe . '` adalah file compose utama — kirim lewat `compose`.');
            }
            $total += strlen($content);
            if ($total > self::MAX_TOTAL_BYTES) {
                throw new InvalidArgumentException('Total artefak `files` terlalu besar.');
            }
            $files[$safe] = $content;
        }

        // Override port wajib **berpasangan** (dua lapis): reset tanpa ports akan
        // menghapus seluruh port bawaan repo tanpa menulis port final — jangan
        // pernah menulis keadaan setengah seperti itu.
        if ($files !== []) {
            $reset = array_key_exists(ComposeSource::RESET_OVERRIDE_FILE, $files);
            $ports = array_key_exists(ComposeSource::PORTS_OVERRIDE_FILE, $files);
            if ($reset !== $ports) {
                throw new InvalidArgumentException(
                    'Override port harus dikirim berpasangan (' . ComposeSource::RESET_OVERRIDE_FILE
                    . ' + ' . ComposeSource::PORTS_OVERRIDE_FILE . ').'
                );
            }
        }
        $normalized[AgentArtifactPackager::KEY_FILES] = $files;

        return $normalized;
    }

    /**
     * Sanitasi pesan galat materialisasi sebelum dikirim ke control plane /
     * ditulis ke rekaman job: isi deploy key & blok PEM dibuang, panjang dibatasi.
     *
     * @param array<string,mixed> $artifacts payload asli (belum tentu ternormalisasi)
     */
    public static function sanitizeError(string $message, array $artifacts): string
    {
        $key = $artifacts[AgentArtifactPackager::KEY_SSH_KEY] ?? null;
        if (is_string($key)) {
            foreach (array_unique([$key, trim($key)]) as $needle) {
                if ($needle !== '') {
                    $message = str_replace($needle, '[kunci deploy dihilangkan]', $message);
                }
            }
        }

        // Blok PEM apa pun (kunci lain yang kebetulan ikut terbaca) juga dibuang,
        // lalu spasi/newline dirapikan supaya tidak ada sisa baris rahasia.
        $message = (string) preg_replace('/-----BEGIN[^-]*-----.*?-----END[^-]*-----/s', '[isi rahasia dihilangkan]', $message);
        $message = trim((string) preg_replace('/\s+/', ' ', $message));
        if ($message === '') {
            $message = 'Materialisasi artefak app gagal (penyebab tidak dilaporkan).';
        }
        if (strlen($message) > 300) {
            $message = substr($message, 0, 297) . '...';
        }

        return $message;
    }

    // ==================================================================
    // Materialisasi
    // ==================================================================

    /**
     * Tulis artefak job ke disk agent. Idempoten; dilarang menimpa direktori
     * app milik app lain (fail-fast).
     *
     * @param array<string,mixed> $app       dokumen app dari payload job
     * @param array<string,mixed> $artifacts payload `artifacts` (divalidasi di sini)
     * @throws InvalidArgumentException bentuk artefak tidak sah
     * @throws RuntimeException artefak tak bisa ditulis / bertentangan dengan keadaan disk
     */
    public function materialize(array $app, array $artifacts): void
    {
        $art = self::validate($artifacts);
        $name = self::appDirName($app);
        // Kolaborator dibangun di sini (bukan properti kelas): path, penulis
        // artefak, dan peng-clone repo tidak menyimpan state lintas-permintaan.
        $paths = $this->paths();
        $writer = $this->writer();
        $repo = $this->repo();
        // Direktori app dihitung **hanya bila diperlukan**: app non-repo tanpa
        // artefak tidak boleh menyentuh `apps_path`.
        $dir = null;

        $compose = $art[AgentArtifactPackager::KEY_COMPOSE];
        $slug = (string) $art[AgentArtifactPackager::KEY_TEMPLATE];
        $files = $art[AgentArtifactPackager::KEY_FILES];
        $sshKey = $art[AgentArtifactPackager::KEY_SSH_KEY];

        // Fail-fast SEBELUM efek samping apa pun: app mode compose wajib punya
        // file compose (dikirim job ini, atau sudah ada dari job sebelumnya),
        // dan template wajib ada di katalog template agent.
        if (ComposeSource::isCompose($app) && $compose === null && $slug === '') {
            $dir = $paths->appDir($name);
            $main = $writer->mainNameOf($app, $dir);
            if (!is_file($dir . '/' . $main)) {
                throw new RuntimeException(
                    'App mode compose "' . $name . '" tidak punya file compose "' . $main . '" di server agent ini '
                    . 'dan job tidak mengirimkannya. Jalankan ulang deploy dari dashboard (control plane mengirim '
                    . 'file compose) — materialisasi dihentikan supaya deploy tidak berjalan setengah jadi.'
                );
            }
        }
        $template = $slug !== '' ? $writer->resolveTemplate($slug) : null;

        // Isi compose divalidasi **sebelum** efek samping apa pun (kunci ditulis,
        // clone jalan): payload compose yang tidak sah tidak boleh meninggalkan
        // artefak setengah jadi di server agent.
        if ($compose !== null) {
            ComposeSource::assertDeployable($compose);
        }

        // App **repo**: checkout repo milik server INI (agent). Tanpa langkah ini
        // worker agent menjalankan `LocalDeployer` di direktori yang tidak ada.
        $repoUrl = AgentArtifactRepo::repoUrlOf($app);
        $repoDir = $repoUrl !== '' ? $paths->appDir($name) : null;

        // App non-repo tanpa artefak: tidak ada yang ditulis — jangan menyentuh disk.
        if ($repoUrl === '' && $compose === null && $template === null && $files === [] && $sshKey === null) {
            return;
        }

        // Deploy key ditulis LEBIH DULU: clone repo memakai kunci itu lewat
        // `GIT_SSH_COMMAND` (`LocalDeployer::appSshKeyPath()` = pembaca yang sama).
        if ($sshKey !== null) {
            $writer->writeKey($app, $sshKey);
        }

        if ($repoUrl !== '') {
            $repo->ensureRepoClone($app, $repoUrl, $sshKey);
        }

        if ($compose !== null || $template !== null || $files !== []) {
            $dir = $repoDir ?? $paths->appDir($name);
            if ($dir !== $repoDir) {
                // Direktori non-repo: kepemilikan ditegakkan penanda (perilaku lama).
                $writer->ensureOwnedDir($dir, $app);
            }
        }

        if ($compose !== null) {
            $writer->writeCompose($dir, $art[AgentArtifactPackager::KEY_COMPOSE_NAME], $compose);
        }
        if ($files !== []) {
            $writer->writeFiles($dir, $files);
        }
        if ($template !== null) {
            $writer->writeTemplate($dir, $template);
        }
    }

    /**
     * Tulis **hanya** secret artefak (deploy key) — dipakai op `adopt`
     * (fase 3 relokasi), yang tidak boleh menyentuh artefak/compose/repo yang
     * sudah berjalan di server ini.
     *
     * Direktori app **tidak** dibuat/disentuh, repo **tidak** di-clone, file
     * compose/override **tidak** ditulis: adopsi app lama hanya menyelaraskan
     * metadata + secret ke proyeksi agent. Kunci ditulis ke path yang sama
     * dengan {@see self::materialize()} (`LocalDeployer::appSshKeyPath()`),
     * mode `0600`, atomik (`rename()`).
     *
     * @param array<string,mixed> $app       dokumen app (dipakai untuk nama & path kunci)
     * @param array<string,mixed> $artifacts payload `artifacts` (divalidasi di sini)
     * @throws InvalidArgumentException bentuk artefak tidak sah
     * @throws RuntimeException kunci tak bisa ditulis
     */
    public function materializeSecrets(array $app, array $artifacts): void
    {
        $art = self::validate($artifacts);
        $sshKey = $art[AgentArtifactPackager::KEY_SSH_KEY];
        if ($sshKey === null) {
            return;
        }

        // Nama app wajib sah (segmen direktori/kunci) — diverifikasi sebelum
        // menulis apa pun, pola yang sama dengan `materialize()`.
        self::appDirName($app);
        $this->writer()->writeKey($app, $sshKey);
    }

    /**
     * Nama direktori app di `apps_path` — **satu sumber** batas jalurnya (dipakai
     * juga {@see AgentArtifactPackager::appDirName()}).
     *
     * Nama app wajib satu segmen aman: tolak kosong, absolut, `..`, maupun
     * subdirektori (pola `ComposeSource::sanitizeName()` + larangan `/`).
     *
     * @param array<string,mixed> $app
     * @throws RuntimeException nama app tidak sah
     */
    public static function appDirName(array $app): string
    {
        $name = is_scalar($app['name'] ?? null) ? trim((string) $app['name']) : '';
        if ($name === '' || str_contains(str_replace('\\', '/', $name), '/')) {
            throw new RuntimeException('App tanpa `name` yang sah tidak bisa di-materialisasi di server agent.');
        }

        return ComposeSource::sanitizeName($name);
    }

    // ==================================================================
    // Direktori app (delegasi ke `AgentArtifactState`)
    // ==================================================================

    /**
     * Buang direktori artefak app bila penanda kepemilikannya milik **id app
     * lain** — `true` bila ada direktori yang dibuang.
     *
     * Dipanggil {@see AgentJobRequestService::start()} sesudah proyeksi
     * menjamin tidak ada app lain yang memegang nama itu. Aturan lengkap
     * (penanda, direktori tanpa penanda, gagal buang) ada di
     * {@see AgentArtifactState::dropStaleDir()}.
     *
     * @param array<string,mixed> $app
     * @return bool true bila direktori sisa dibuang
     * @throws RuntimeException direktori sisa tidak bisa dibuang
     */
    public function dropStaleDir(array $app): bool
    {
        return $this->state()->dropStaleDir($app);
    }

    /**
     * Keadaan direktori artefak `apps/<name>` **di server ini** — preflight
     * **read-only** untuk create app di control plane (`POST /apps/check`).
     * Aturan lengkap ada di {@see AgentArtifactState::appDirState()}.
     *
     * @param array<string,mixed> $app minimal `{id,name}`; `repo_url` opsional
     * @return array{state:string,available:bool,message:string}
     * @throws RuntimeException nama app tidak sah (pemanggil menerjemahkannya jadi 400)
     */
    public function appDirState(array $app): array
    {
        return $this->state()->appDirState($app);
    }

    /**
     * Buang **seluruh** artefak app di server ini: direktori app (termasuk
     * penanda), deploy key (`+ .pub`), dan managed env file app.
     *
     * Dipakai worker agent saat app dihapus di control plane (penanda `forget`
     * di payload job `teardown`). Rincian ada di
     * {@see AgentArtifactState::forget()}.
     *
     * @param array<string,mixed> $app
     * @throws RuntimeException direktori app tidak bisa dibuang
     */
    public function forget(array $app): void
    {
        $this->state()->forget($app);
    }

    // ==================================================================
    // Kolaborator (dibangun per pemakaian — tanpa state lintas-request)
    // ==================================================================

    /** Path artefak app di server agent (`apps_path`, `database_path`, `ssh_keys_path`). */
    private function paths(): AgentArtifactPaths
    {
        return new AgentArtifactPaths($this->appsPath, $this->databasePath, $this->keysDir);
    }

    /** Penulis artefak (compose/berkas/template/deploy key/penanda kepemilikan). */
    private function writer(): AgentArtifactWriter
    {
        return new AgentArtifactWriter($this->paths(), $this->catalog());
    }

    /** Checkout repo app di server ini (`git clone` + identitas remote). */
    private function repo(): AgentArtifactRepo
    {
        return new AgentArtifactRepo($this->paths(), $this->git(), $this->runner());
    }

    /** Keadaan direktori artefak (drop stale / preflight / forget). */
    private function state(): AgentArtifactState
    {
        return new AgentArtifactState($this->paths(), $this->repo(), $this->writer());
    }

    /** Katalog template agent (config `deploy.templates_path`). */
    private function catalog(): TemplateCatalog
    {
        return $this->catalog ??= new TemplateCatalog();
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
