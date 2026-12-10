<?php
declare(strict_types=1);

/**
 * Konfigurasi dashboard deployer.
 *
 * Nilai dibaca dari environment (.env via phpdotenv). Semua kredensial/path
 * environment-dependent, tidak ada secret hard-coded (lihat copilot-instructions).
 */

// Env adminer boleh bernilai "0" (= nonaktif) — `?:` akan menelan nilai itu,
// jadi pembacaan dilakukan eksplisit di sini.
$adminerNetworkTtlEnv = getenv('ADMINER_NETWORK_TTL');

// Pembaca env untuk blok billing (docs/SPECS.md §7.12). Sama seperti di atas, `?:`
// menelan nilai "0" (falsy di PHP) sehingga flag/angka sah seperti 0 akan
// salah dianggap "tidak diset" — pembacaan dilakukan eksplisit di sini.
$billingBool = static function (string $name, bool $default): bool {
    $value = getenv($name);
    if ($value === false || trim($value) === '') {
        return $default;
    }
    return !in_array(strtolower(trim($value)), ['false', '0', 'no', 'off'], true);
};
$billingInt = static function (string $name, int $default): int {
    $value = getenv($name);
    return $value === false || trim($value) === '' ? $default : (int) $value;
};
$billingFloat = static function (string $name, float $default): float {
    $value = getenv($name);
    return $value === false || trim($value) === '' ? $default : (float) $value;
};

// Mode runtime (multi-server F0): satu kode & satu image, dua peran.
//   - `dashboard` (default) → control plane: UI, login, timer dashboard;
//   - `agent`               → server yang dikendalikan: hanya route diagnostik
//     (`/healthz`, `/version`), tanpa UI, tanpa timer dashboard.
// Dibaca eksplisit seperti blok billing di bawah: `?:` menelan nilai falsy, dan
// nilai tak dikenal harus jatuh ke default secara sadar. Nilai di luar daftar
// putih diperlakukan `dashboard` (peran paling lengkap; peran agent menuntut
// token yang eksplisit, lihat `agent_token`).
$ramesModeEnv = getenv('RAMES_MODE');
$ramesMode = is_string($ramesModeEnv) ? strtolower(trim($ramesModeEnv)) : '';
if (!in_array($ramesMode, ['dashboard', 'agent'], true)) {
    $ramesMode = 'dashboard';
}

// Root folder project yang boleh didaftarkan lewat mode "Folder project" di
// /apps/create (deploy in-place). `LOCAL_PROJECTS_ROOTS` (banyak root, dipisah
// `:` atau `,`) menang atas `LOCAL_PROJECTS_ROOT` (satu root). Kosong ⇒ fitur
// nonaktif (tab tidak tampil). Nilai wajib path absolut di host dan **wajib
// di-mount path-identik** ke container dashboard — path yang tidak terlihat dari
// container diperlakukan tidak ada (tanpa fallback ke path lain).
$localProjectRootsRaw = getenv('LOCAL_PROJECTS_ROOTS');
if (!is_string($localProjectRootsRaw) || trim($localProjectRootsRaw) === '') {
    $localProjectRootsRaw = getenv('LOCAL_PROJECTS_ROOT');
}
$localProjectRoots = [];
if (is_string($localProjectRootsRaw) && trim($localProjectRootsRaw) !== '') {
    foreach (preg_split('/[:,]/', $localProjectRootsRaw) ?: [] as $localProjectRoot) {
        $localProjectRoot = rtrim(str_replace('\\', '/', trim($localProjectRoot)), '/');
        if ($localProjectRoot === '' || $localProjectRoot === '/' || !str_starts_with($localProjectRoot, '/')) {
            continue;
        }
        $localProjectRoots[] = $localProjectRoot;
    }
    $localProjectRoots = array_values(array_unique($localProjectRoots));
}

// Lokasi basis data SQLite (fondasi migrasi JSON → SQLite). `database_path`
// tetap dipakai untuk keys/env/restic, jadi tidak diubah.
$sqliteDir = getenv('RAMES_DB_DIR') ?: (base_path() . '/database');
$sqliteFile = getenv('RAMES_DB_FILE') ?: ($sqliteDir . '/rames.sqlite');

return [
    // ---------------------------------------------------------------------
    // Mode runtime & identitas agent (multi-server F0, plan §10.1)
    // ---------------------------------------------------------------------
    // `dashboard` (default) | `agent`. Dinormalkan di atas.
    'mode' => $ramesMode,

    // Token bearer yang dipakai control plane untuk memanggil agent
    // (`Authorization: Bearer <token>`; penegakannya misi Auth & Security).
    // RAHASIA: hanya dari .env, jangan pernah di-log/ditampilkan. Kosong ⇒
    // route agent TIDAK didaftarkan sama sekali (fail-closed, config/route.php).
    'agent_token' => getenv('AGENT_TOKEN') ?: '',

    // Alamat bind HTTP agent (HTTPS self-signed + pinning fingerprint di sisi
    // control plane; allowlist IP lewat firewall, bukan UI). Dipakai worker
    // agent sebagai alamat listen (`config/process.php`, dengan TLS) — bentuk
    // `IP:PORT` tanpa skema, mis. `0.0.0.0:8443`; skema `http(s)://` boleh
    // ditulis dan akan dinormalkan.
    'agent_bind' => getenv('AGENT_BIND') ?: '0.0.0.0:8443',

    // TLS agent (keputusan 6): TLS diterminasi DI PROSES AGENT SENDIRI, bukan
    // oleh Nginx host (kalau Nginx host yang jadi terminator, objek yang di-pin
    // di control plane berubah jadi sertifikat Nginx host, bukan sertifikat agent).
    // Path absolut ke sertifikat & private key (self-signed, dibuat
    // `agent/install.sh`). WAJIB ada & terbaca di mode agent: `config/process.php`
    // menolak start tanpa TLS (fail-fast) — tidak ada mode "tanpa TLS".
    // Nilai contoh (dibuat installer, 0600): '<repo>/secrets/agent/tls.crt'.
    'agent_tls_cert' => getenv('AGENT_TLS_CERT') ?: '',
    'agent_tls_key' => getenv('AGENT_TLS_KEY') ?: '',

    // Domain dasar; subdomain app = {name}.{app_domain}
    'app_domain' => getenv('APP_DOMAIN') ?: 'example.com',

    // Izinkan **domain non-publik** (`.local`, `.test`, `.internal`, …) sebagai
    // custom domain utama & domain tambahan app — khusus lingkungan development
    // (mis. `demo.dockerdeploy.local`). Default nonaktif: produksi hanya menerima
    // FQDN publik. SSL/HTTPS TIDAK pernah tersedia untuk domain non-publik
    // (`SslIssuer::isPublicDomain()` tetap menolak), jadi aktifkan hanya di host
    // yang memang dilayani lewat HTTP/resolver lokal.
    'allow_local_domains' => $billingBool('ALLOW_LOCAL_DOMAINS', false),

    // Port akses dashboard dari luar (informasional)
    'app_port' => (int) (getenv('APP_PORT') ?: 8000),

    // Rentang host port yang diizinkan untuk container app
    'port_range' => [
        'start' => (int) (getenv('PORT_RANGE_START') ?: 30000),
        'end' => (int) (getenv('PORT_RANGE_END') ?: 30999),
    ],

    // Direktori hasil clone tiap app
    'apps_path' => getenv('APPS_PATH') ?: (base_path() . '/apps'),

    // Direktori config Nginx host yang di-mount ke container dashboard
    'nginx_conf_path' => getenv('NGINX_CONF_PATH') ?: '/etc/nginx/sites-available',
    'nginx_enabled_path' => getenv('NGINX_ENABLED_PATH') ?: '/etc/nginx/sites-enabled',

    // File status reload terakhir yang ditulis watcher di host
    'nginx_reload_status_file' => getenv('NGINX_RELOAD_STATUS_FILE') ?: (base_path() . '/nginx-status/last-reload.json'),

    // Reload nginx HOST dari dashboard (via helper container pada Docker socket).
    // Helper me-chroot ke root host (--privileged --pid host) sehingga memakai
    // binary/config/user nginx host yang persis.
    'nginx_http_conf' => getenv('NGINX_HTTP_CONF') ?: '/etc/nginx/nginx.conf',
    'nginx_bin' => getenv('NGINX_BIN') ?: '/usr/sbin/nginx',
    'nginx_reload_image' => getenv('NGINX_RELOAD_IMAGE') ?: 'alpine',

    // Direktori data non-DB: SSH key app (`keys/`), managed env (`env/`),
    // passphrase restic (`restic/`) — data domain kini di SQLite (`sqlite_*`).
    'database_path' => getenv('DATABASE_PATH') ?: (base_path() . '/database'),

    // ---- Basis data SQLite (fondasi migrasi JSON → SQLite) ----
    // Direktori & berkas .sqlite. `database_path` JANGAN diubah (dipakai
    // keys/env/restic); lokasi SQLite punya knob sendiri.
    'sqlite_dir' => $sqliteDir,
    'sqlite_file' => $sqliteFile,
    // Direktori berkas logo brand (rebranding). Kosong ⇒ ikut volume DB
    // (`{sqlite_dir}/branding`) agar bertahan saat update dashboard.
    'branding_dir' => getenv('BRANDING_DIR') ?: (dirname($sqliteFile) . '/branding'),
    // Backup berkala basis data SQLite.
    'db_backup_dir' => getenv('RAMES_DB_BACKUP_DIR') ?: (dirname($sqliteFile) . '/backup'),
    'db_backup_enabled' => $billingBool('DB_BACKUP_ENABLED', true),
    'db_backup_hour' => $billingInt('DB_BACKUP_HOUR', 3),
    'db_backup_keep_daily' => $billingInt('DB_BACKUP_KEEP_DAILY', 7),
    'db_backup_keep_weekly' => $billingInt('DB_BACKUP_KEEP_WEEKLY', 4),
    'db_backup_keep_monthly' => $billingInt('DB_BACKUP_KEEP_MONTHLY', 3),
    // Impor sekali dari berkas JSON lama saat basis data SQLite baru dibuat.
    'db_import_legacy_json' => $billingBool('DB_IMPORT_LEGACY_JSON', true),

    // Direktori pasangan kunci SSH (deploy key per app) + known_hosts
    'ssh_keys_path' => getenv('SSH_KEYS_PATH') ?: (base_path() . '/database/keys'),
    'git_known_hosts' => getenv('GIT_KNOWN_HOSTS') ?: (base_path() . '/database/keys/known_hosts'),

    // Email admin untuk penerimaan syarat & notifikasi Let's Encrypt
    'admin_email' => getenv('ADMIN_EMAIL') ?: '',

    // SSL otomatis Let's Encrypt (docs/SPECS.md §8a)
    'ssl_challenge' => getenv('SSL_CHALLENGE') ?: 'http',        // http | dns-cloudflare
    'ssl_ca_server' => getenv('SSL_CA_SERVER') ?: 'production',  // production | staging
    'ssl_webroot' => getenv('SSL_WEBROOT') ?: (base_path() . '/webroot'),
    'letsencrypt_path' => getenv('LETSENCRYPT_PATH') ?: '/etc/letsencrypt',

    // Akar berkas halaman **domain parking** (`{parked_root}/{id}/index.html`).
    // Nginx HOST membacanya lewat direktif `root` di config `_parked_*.conf`,
    // jadi path ini WAJIB sama di host & container — letakkan di bawah `${PWD}`
    // (bind mount) agar terlihat identik. Isi HTML dikelola `ParkedDomainContent`.
    'parked_root' => getenv('PARKED_ROOT') ?: (base_path() . '/database/parked'),
    // Direktori kerja & log debug certbot. Bisa diarahkan ke path lain (mis.
    // `${PWD}/runtime/logs/letsencrypt`) supaya log diagnosa challenge tidak
    // hilang saat container di-recreate; nilai tak masuk akal (kosong, relatif,
    // ber-NUL) dinormalkan `SslIssuer` ke default di bawah.
    'certbot_work_dir' => getenv('CERTBOT_WORK_DIR') ?: '/var/lib/letsencrypt',
    'certbot_logs_dir' => getenv('CERTBOT_LOGS_DIR') ?: '/var/log/letsencrypt',
    'cloudflare_creds' => getenv('CLOUDFLARE_CREDS') ?: '',

    // ---- Antrean aktivasi SSL (docs/SPECS.md §8a) ----
    // Certbot memakai lock global + Let's Encrypt punya rate limit, jadi
    // penerbitan dijalankan satu per satu lewat tabel `ssl_jobs` (migrasi v5).
    // Nilai dibaca eksplisit (pola blok billing): `?:` menelan `0` yang sah.
    //  - timeout       : batas satu proses worker SSL (detik; 0 = tanpa batas)
    //  - stale_seconds : job `running` lebih tua dari ini dianggap macet
    //  - max_attempts  : percobaan otomatis maksimum (retry hanya utk error
    //                    transien; rate limit/validasi langsung gagal)
    //  - backoff       : jeda (detik) setelah percobaan ke-1, ke-2, dst.
    //  - prune_days    : retensi job `done`/`failed`
    'ssl_queue_timeout' => $billingInt('SSL_QUEUE_TIMEOUT', 900),
    'ssl_queue_stale_seconds' => $billingInt('SSL_QUEUE_STALE_SECONDS', 900),
    'ssl_queue_max_attempts' => $billingInt('SSL_QUEUE_MAX_ATTEMPTS', 3),
    'ssl_queue_backoff' => [30, 120],
    'ssl_queue_prune_days' => $billingInt('SSL_QUEUE_PRUNE_DAYS', 7),

    // Socket Docker Engine
    'docker_socket' => getenv('DOCKER_SOCKET') ?: '/var/run/docker.sock',
    'docker_binary' => getenv('DOCKER_BINARY') ?: 'docker',

    // ---- Pemeliharaan host Docker (pool alamat & daemon.json) ----
    // Helper container privileged yang memasang `/etc/docker/daemon.json` host
    // dan menjadwalkan restart Docker lewat `systemd-run` (DockerHostRunner).
    // Kosong ⇒ ikut image helper reload Nginx (satu image, biasanya `alpine`).
    'docker_host_helper_image' => getenv('DOCKER_HOST_HELPER_IMAGE') ?: '',
    // Batas tunggu `docker info` setelah `systemctl restart docker` (detik).
    'docker_host_restart_timeout' => (int) (getenv('DOCKER_HOST_RESTART_TIMEOUT') ?: 120),
    // Pool alamat Docker yang dipasang saat memperbesar pool (default Engine).
    // Nilai hanya dari config server — tidak pernah dari body request.
    'docker_pool_base' => getenv('DOCKER_POOL_BASE') ?: '10.64.0.0/10',
    'docker_pool_size' => (int) (getenv('DOCKER_POOL_SIZE') ?: 24),
    // Direktori status & payload operasi pool; kosong ⇒ runtime_path('docker-host').
    'docker_host_status_dir' => getenv('DOCKER_HOST_STATUS_DIR') ?: '',

    // Monitoring resource container & VM (SPECS §8d).
    // Path pseudo-filesystem host untuk metrik VM. Di dalam container, `/proc`
    // SUDAH menampilkan nilai host (Docker tidak men-namespace-kan stat/meminfo);
    // arahkan ke mount host eksplisit bila host memakai lxcfs (nilai /proc jadi
    // ter-scope container) sehingga "total VM" tetap benar.
    'host_proc_path' => getenv('HOST_PROC_PATH') ?: '/proc',
    // Path yang filesystem-nya dilaporkan sebagai "storage server" di /monitor.
    // WAJIB path yang merupakan bind mount host (default: direktori repo yang
    // di-mount `${PWD}:${PWD}`) — `statvfs` pada path itu melaporkan filesystem
    // host, bukan overlay container. Arahkan ke titik mount lain (mis. data
    // disk terpisah) bila app/volume disimpan di filesystem berbeda.
    'disk_path' => getenv('DISK_PATH') ?: base_path(),
    // Timeout satu siklus pengambilan stats (semua container diambil paralel)
    'monitor_stats_timeout' => (int) (getenv('MONITOR_STATS_TIMEOUT') ?: 20),
    // Interval polling metrik host di halaman /monitor (milidetik, 0 = matikan).
    // Hanya membaca /proc (file lokal) sehingga 5–10 detik tetap ringan; tabel
    // container tetap dimuat ulang manual lewat tombol Refresh.
    'monitor_poll_ms' => (int) (getenv('MONITOR_POLL_MS') ?: 7000),

    // Terminal container (docker exec interaktif & one-shot run command)
    'terminal_script_bin' => getenv('TERMINAL_SCRIPT_BIN') ?: 'script',   // PTY wrapper (util-linux)
    'terminal_run_timeout' => (int) (getenv('TERMINAL_RUN_TIMEOUT') ?: 120),   // detik, run command one-shot
    'terminal_session_ttl' => (int) (getenv('TERMINAL_SESSION_TTL') ?: 3600),  // detik, umur maks sesi interaktif
    // Sesi tanpa klien/aktivitas (mis. browser ditutup tanpa POST /close) dibuang
    // setelah ini — sesi yang sedang di-stream SSE terus menandai aktivitas.
    'terminal_idle_timeout' => (int) (getenv('TERMINAL_IDLE_TIMEOUT') ?: 900),  // detik, idle maks sesi interaktif
    'terminal_max_sessions' => (int) (getenv('TERMINAL_MAX_SESSIONS') ?: 20),  // batas sesi aktif serentak

    // File manager container (jelajah, unggah, unduh, edit teks, ekstrak arsip).
    'files_timeout' => (int) (getenv('FILES_TIMEOUT') ?: 120),                  // detik, perintah singkat di dalam container
    'files_transfer_timeout' => (int) (getenv('FILES_TRANSFER_TIMEOUT') ?: 600), // detik, docker cp & ekstraksi arsip

    'dashboard_container' => getenv('HOSTNAME') ?: getenv('DASHBOARD_CONTAINER') ?: 'rames-webman',
    // Timeout dump/restore logis (dipakai DbDump pada fitur backup/restore volume).
    'db_import_timeout' => (int) (getenv('DB_IMPORT_TIMEOUT') ?: 600),    // detik, timeout restore

    // Timeout (detik) untuk operasi docker compose / git yang panjang
    'deploy_timeout' => (int) (getenv('DEPLOY_TIMEOUT') ?: 600),

    // Create app mode "compose" (paste/upload docker-compose.yml tanpa repo Git).
    // Batas ukuran file unggahan — app mode ini hanya berisi compose + file
    // pendukung kecil (bind mount config), bukan source aplikasi.
    'compose_upload_max_file_bytes' => (int) (getenv('COMPOSE_UPLOAD_MAX_FILE_BYTES') ?: 1048576),   // 1 MB per file
    'compose_upload_max_total_bytes' => (int) (getenv('COMPOSE_UPLOAD_MAX_TOTAL_BYTES') ?: 4194304), // 4 MB total

    // Batas ukuran file `.env` yang di-upload di tab Environment (256 KiB —
    // file env hanya berisi pasangan KEY=VALUE, bukan berkas besar).
    'env_upload_max_bytes' => (int) (getenv('ENV_UPLOAD_MAX_BYTES') ?: 262144),

    // Create app mode "folder project" (deploy in-place folder milik user).
    // Allowlist root (lihat parsing di atas); kosong = fitur nonaktif. Folder di
    // dalam root ini diinspeksi read-only; berkas override dashboard ditulis ke
    // `<folder>/.rames/` sehingga isi folder user tidak pernah ditimpa.
    'local_project_roots' => $localProjectRoots,
    // Batas jumlah entri per listing modal browser (300 default) agar respons
    // endpoint browse tetap kecil walau folder berisi ribuan direktori.
    'local_project_max_entries' => (int) (getenv('LOCAL_PROJECT_MAX_ENTRIES') ?: 300),

    // Galeri template app siap-pakai (docs/SPECS.md §7.2b). Satu template = satu
    // direktori di bawah path ini: `template.yml` (metadata + deklarasi env),
    // `docker-compose.yml` (image prebuilt, tanpa `build:`), `files/` (file
    // pendukung opsional yang di-bind mount). Dikelola lewat repo (bukan UI).
    'templates_path' => getenv('TEMPLATES_PATH') ?: (base_path() . '/templates'),

    // ---------------------------------------------------------------------
    // Backup volume ke S3 via restic (PLAN_VOLUME_BACKUP.md / docs/SPECS.md §8h)
    // ---------------------------------------------------------------------
    // Namespace env: VOLUME_BACKUP_*/RESTIC_*/AWS_* — JANGAN pakai BACKUP_*
    // (§8g: backup database/*.json + config Nginx, terpisah — jangan digabung).
    // Kredensial S3 via .env → environment: compose; passphrase restic di FILE
    // `database/restic/password` (chmod 0600, gitignored) lewat --password-file.
    // TIDAK ADA secret hard-coded di sini.
    'volume_backup_enabled' => (getenv('VOLUME_BACKUP_ENABLED') ?: 'true') !== 'false', // false = matikan fitur
    // Strategi B (snapshot filesystem): `stop` = volume non-DB dibackup harian via
    // stop→snapshot→start; `skip` = hanya manual.
    'volume_backup_snapshot_policy' => getenv('VOLUME_BACKUP_SNAPSHOT_POLICY') ?: 'stop',
    // Guard: tolak snapshot bila ada container running yang me-mount volume.
    'volume_backup_require_stopped' => (getenv('VOLUME_BACKUP_REQUIRE_STOPPED') ?: 'true') !== 'false',
    'volume_backup_stop_timeout' => (int) (getenv('VOLUME_BACKUP_STOP_TIMEOUT') ?: 120),   // detik, tunggu container berhenti
    'volume_backup_dump_timeout' => (int) (getenv('VOLUME_BACKUP_DUMP_TIMEOUT') ?: 600),   // detik, timeout mysqldump/pg_dump
    // Retensi staging dump logis (server yang menjalankan dump): jumlah dump
    // terbaru per project yang dipertahankan + umur maksimum (hari) di luar itu.
    'volume_backup_dump_keep' => (int) (getenv('VOLUME_BACKUP_DUMP_KEEP') ?: 5),
    'volume_backup_dump_max_age_days' => (int) (getenv('VOLUME_BACKUP_DUMP_MAX_AGE_DAYS') ?: 7),
    // Batas ukuran satu unduhan hasil `db_dump` server agent (byte) — satu
    // respons tidak boleh menahan data tanpa batas.
    'volume_backup_dump_download_max_bytes' => (int) (getenv('VOLUME_BACKUP_DUMP_DOWNLOAD_MAX_BYTES') ?: 134217728),
    // Strategi A: dump logis untuk container DB (dijalankan selagi container hidup).
    'volume_backup_db_dump_enabled' => (getenv('VOLUME_BACKUP_DB_DUMP_ENABLED') ?: 'true') !== 'false',
    'volume_backup_timeout' => (int) (getenv('VOLUME_BACKUP_TIMEOUT') ?: 3600),            // detik, timeout satu run restic
    'volume_backup_image' => getenv('VOLUME_BACKUP_IMAGE') ?: '',                          // kosong = image container dashboard
    // Retensi restic `forget --prune` per volume, **per mode** (lihat
    // `BackupSelection::MODE_*`): mode `snapshot` memakai `--keep-daily` +
    // `--keep-weekly` di bawah; mode `sync` memakai `--keep-last 1` (tanpa
    // versioning harian/pekanan). Tidak ada `--keep-monthly`.
    'volume_backup_keep_daily' => (int) (getenv('VOLUME_BACKUP_KEEP_DAILY') ?: 7),         // restic forget --keep-daily (mode snapshot)
    'volume_backup_keep_weekly' => (int) (getenv('VOLUME_BACKUP_KEEP_WEEKLY') ?: 4),       // restic forget --keep-weekly (mode snapshot)
    'restic_repository' => getenv('RESTIC_REPOSITORY') ?: '',                              // mis. s3:https://s3.amazonaws.com/<bucket>/rames
    'restic_password_file' => getenv('RESTIC_PASSWORD_FILE') ?: (base_path() . '/database/restic/password'),
    'aws_access_key_id' => getenv('AWS_ACCESS_KEY_ID') ?: '',
    'aws_secret_access_key' => getenv('AWS_SECRET_ACCESS_KEY') ?: '',
    'aws_default_region' => getenv('AWS_DEFAULT_REGION') ?: '',

    // ---------------------------------------------------------------------
    // Backup state dashboard untuk relokasi (repo restic TERPISAH)
    // ---------------------------------------------------------------------
    // Repo ini HANYA memuat bundle state dashboard (snapshot SQLite, keys, env,
    // dsb) — terpisah dari repo volume app (§8h). restic dijalankan DI DALAM
    // container dashboard karena proses ini sudah melihat semua path state.
    // Passphrase via FILE (--password-file); kredensial S3 dari environment.
    'restic_state_repository' => getenv('RESTIC_STATE_REPOSITORY') ?: '',
    'restic_state_password_file' => getenv('RESTIC_STATE_PASSWORD_FILE') ?: (base_path() . '/database/restic/state-password'),
    'state_backup_enabled' => $billingBool('STATE_BACKUP_ENABLED', true),
    'state_backup_dir' => getenv('STATE_BACKUP_DIR') ?: (base_path() . '/runtime/state-backup'),
    // Retensi mengikuti default backup DB/volume (7/4/3). Minimal satu > 0 —
    // `restic forget --prune` tanpa `--keep-*` menghapus SEMUA snapshot.
    'state_backup_keep_daily' => $billingInt('STATE_BACKUP_KEEP_DAILY', 7),
    'state_backup_keep_weekly' => $billingInt('STATE_BACKUP_KEEP_WEEKLY', 4),
    'state_backup_keep_monthly' => $billingInt('STATE_BACKUP_KEEP_MONTHLY', 3),
    'state_backup_timeout' => $billingInt('STATE_BACKUP_TIMEOUT', 1800),   // detik, timeout satu run restic
    // Hanya `etc/dashboard.env` (`.env` dashboard). Env app (`data/env/**`)
    // SELALU ikut karena bagian metadata wajib — tidak ada flag untuk itu.
    'state_backup_include_dotenv' => $billingBool('STATE_BACKUP_INCLUDE_DOTENV', true),
    'state_backup_include_letsencrypt' => $billingBool('STATE_BACKUP_INCLUDE_LETSENCRYPT', true),
    'state_backup_include_apps' => $billingBool('STATE_BACKUP_INCLUDE_APPS', false),
    'state_backup_letsencrypt_path' => getenv('LETSENCRYPT_PATH') ?: '/etc/letsencrypt',

    // ---------------------------------------------------------------------
    // Migrasi app antar-server (relokasi fase 4a) — repo restic KETIGA
    // ---------------------------------------------------------------------
    // Dipakai untuk memindahkan volume + berkas bind direktori app SATU app
    // antara dua server (agent↔agent, agent↔lokal). Terpisah dari repo volume
    // per-server (`RESTIC_REPOSITORY`, §8h) dan repo state dashboard
    // (`RESTIC_STATE_REPOSITORY`, §8m): retensi & umur snapshot berbeda, dan
    // snapshot migrasi boleh dibersihkan setelah migrasi selesai.
    // Kosong = fitur nonaktif (migrasi ditolak dengan pesan actionable).
    // Passphrase hanya lewat FILE (--password-file); kredensial S3 dibaca dari
    // environment server yang menjalankan restic — tidak pernah disalin.
    'restic_migration_repository' => getenv('RESTIC_MIGRATION_REPOSITORY') ?: '',
    'restic_migration_password_file' => getenv('RESTIC_MIGRATION_PASSWORD_FILE') ?: (base_path() . '/database/restic/migration-password'),
    'migration_timeout' => (int) (getenv('MIGRATION_TIMEOUT') ?: 3600),   // detik, timeout satu run restic
    'migration_image' => getenv('MIGRATION_IMAGE') ?: '',                  // kosong = volume_backup_image lalu image dashboard

    // ---------------------------------------------------------------------
    // Self-update dashboard (docs/SPECS.md §7.8 / docs/ARCHITECTURE.md §5.14)
    // ---------------------------------------------------------------------
    // Update dijalankan oleh HELPER CONTAINER detached di luar lifecycle
    // container dashboard — proses yang menjalankan update akan mematikan
    // dirinya sendiri saat `docker compose up -d` me-recreate dashboard.
    'update_enabled' => (getenv('UPDATE_ENABLED') ?: 'true') !== 'false',      // false = sembunyikan seluruh fitur
    'update_path' => getenv('UPDATE_PATH') ?: base_path(),                     // direktori repo dashboard (host path)
    'update_branch' => getenv('UPDATE_BRANCH') ?: '',                          // kosong = branch aktif repo
    'update_check_interval' => (int) (getenv('UPDATE_CHECK_INTERVAL') ?: 1800), // detik, cek berkala (0 = mati)
    'update_health_timeout' => (int) (getenv('UPDATE_HEALTH_TIMEOUT') ?: 180),  // detik, tunggu versi BARU sehat
    'update_rollback_timeout' => (int) (getenv('UPDATE_ROLLBACK_TIMEOUT') ?: 180), // detik, tunggu versi LAMA pulih
    'update_image' => getenv('UPDATE_IMAGE') ?: '',                            // kosong = image container dashboard
    'update_check_file' => getenv('UPDATE_CHECK_FILE') ?: (base_path() . '/runtime/update/check.json'),
    'update_run_dir' => getenv('UPDATE_RUN_DIR') ?: (base_path() . '/runtime/logs/update'),
    // Opt-in EKSPLISIT untuk instalasi yang seluruhnya dijalankan sebagai root
    // (mis. server agent yang di-login sebagai root). Default false = repo milik
    // root tetap ditolak; bila true, self-update hanya diloloskan untuk repo yang
    // kepemilikannya KONSISTEN (direktori repo dan `.git` sama-sama milik root).
    'update_allow_root' => (getenv('UPDATE_ALLOW_ROOT') ?: 'false') !== 'false',

    // ---------------------------------------------------------------------
    // Tarik image template (docs/SPECS.md §7.13 / halaman /nginx tab Template)
    // ---------------------------------------------------------------------
    // Template memakai image prebuilt (yllumi/fpm8.4-nginx, mysql:8.4, …);
    // `docker compose up -d` default `--pull missing` TIDAK menarik ulang tag
    // yang sudah ada di lokal, jadi tombol `docker pull` per template perlu
    // jalur sendiri: worker `cli/pull.php` menarik tiap image satu per satu.
    // Status/log run disimpan di direktori terpisah dari self-update.
    'template_pull_run_dir' => getenv('TEMPLATE_PULL_RUN_DIR') ?: (base_path() . '/runtime/logs/template-pull'),
    'template_pull_timeout' => (int) (getenv('TEMPLATE_PULL_TIMEOUT') ?: 1800), // detik PER image

    // ---------------------------------------------------------------------
    // Adminer sebagai mesin halaman /database (fitur D1)
    // ---------------------------------------------------------------------
    // Helper Adminer standalone (tanpa port publik) + reverse proxy HTTP dari
    // dashboard. Dashboard TIDAK PERNAH require/mengeksekusi adminer.php.
    // Peran AdminerHelper: jalankan `docker run -d --name <adminer_container>`
    // pada network internal `adminer_network`, dan attach dashboard + helper ke
    // network app target supaya helper bisa menjangkau container DB lewat DNS.
    'adminer_image' => getenv('ADMINER_IMAGE') ?: 'adminer:6',
    'adminer_container' => getenv('ADMINER_CONTAINER') ?: 'rames-adminer',
    // Network internal (internal: true): Adminer tanpa auth tidak boleh terlihat
    // container lain; kebutuhan helper hanya dashboard + network app target.
    'adminer_network' => getenv('ADMINER_NETWORK') ?: 'rames-helpers',
    // Worker `php -S` di helper (image adminer memakai php -S pada port 8080).
    'adminer_workers' => (int) (getenv('ADMINER_WORKERS') ?: 8),
    // Batas umur attach helper ke network app target (detik). Helper hanya perlu
    // berada di network app saat melayani halaman /database; attach yang idle
    // melebihi TTL dilepas oportunistik dari ensureRunning() supaya permukaan
    // jaringan (egress + Adminer tanpa auth terlihat container lain di network
    // non-internal) tidak menumpuk. 0 = nonaktif (tanpa prune). Network helper
    // (`adminer_network`) TIDAK PERNAH dilepas. Catatan waktu disimpan tanpa
    // kredensial apa pun di runtime/adminer-helper/networks.json.
    'adminer_network_ttl' => max(0, (int) ($adminerNetworkTtlEnv !== false && $adminerNetworkTtlEnv !== ''
        ? $adminerNetworkTtlEnv
        : 1800)),
    // Timeout klien HTTP proxy ke helper — aturan repo: TIDAK BOLEH > 30 detik.
    // Nilai env di-cap di bawah agar konfigurasi tidak bisa melanggarnya.
    'adminer_proxy_timeout' => min(30, max(1, (int) (getenv('ADMINER_PROXY_TIMEOUT') ?: 30))),
    // Batas ukuran respons proxy (byte, default 64 MiB). Dump/import besar harus
    // lewat fitur Volume/backup atau Terminal — bukan diakali lewat proxy.
    'adminer_proxy_max_bytes' => max(1024, (int) (getenv('ADMINER_PROXY_MAX_BYTES') ?: 67108864)),
    // Basis prefix URL publik halaman Adminer (per container: <base>/<container>/adminer).
    'adminer_prefix_base' => getenv('ADMINER_PREFIX_BASE') ?: '/database',

    // ---------------------------------------------------------------------
    // Kredit, deposit & penagihan resource (docs/SPECS.md §7.12)
    // ---------------------------------------------------------------------
    // false = fitur mati total (tanpa meteran & tanpa gerbang kredit).
    'billing_enabled' => $billingBool('BILLING_ENABLED', true),
    // Tarif kredit: per core-jam CPU & per GB-jam RAM. Kurs top-up default 1:1
    // (Rp1 = 1 kredit) sehingga angka di sini = rupiah per jam.
    'billing_rate_cpu_per_core_hour' => $billingFloat('BILLING_RATE_CPU_PER_CORE_HOUR', 100.0),
    'billing_rate_ram_per_gb_hour' => $billingFloat('BILLING_RATE_RAM_PER_GB_HOUR', 20.0),
    // Biaya backup volume snapshot: kredit per GB **per bulan** (akrual per tick
    // bersama CPU/RAM; basis GB = bytes snapshot terakhir di BackupRegistry).
    'billing_rate_backup_per_gb_month' => $billingFloat('BILLING_RATE_BACKUP_PER_GB_MONTH', 1000.0),
    // Floor minimum GB yang ditagih per app (0 = tanpa floor; app bersnapshot
    // tetap ditagih minimal sebesar ini walau total snapshotnya < 1 GB).
    'billing_backup_min_gb' => $billingFloat('BILLING_BACKUP_MIN_GB', 1.0),
    // Service tanpa entri `limits` dianggap memakai nilai default ini supaya
    // app tanpa limit tidak gratis (harga tetap terkalkulasi).
    'billing_default_cpus' => $billingFloat('BILLING_DEFAULT_CPUS', 0.5),
    'billing_default_memory_mb' => $billingInt('BILLING_DEFAULT_MEMORY_MB', 512),
    // Deposit minimum = estimasi biaya N hari (0 = cukup saldo >= 0).
    'billing_min_deposit_days' => $billingInt('BILLING_MIN_DEPOSIT_DAYS', 30),
    // Resolusi meteran = interval tick proses billing (detik; 0 = tanpa timer).
    'billing_sample_seconds' => $billingInt('BILLING_SAMPLE_SECONDS', 300),
    // Tanggal penagihan otomatis (1 = awal bulan berikutnya).
    'billing_invoice_day' => $billingInt('BILLING_INVOICE_DAY', 1),
    // Kebijakan saldo negatif: 'stop' = hentikan semua app owner (default);
    // nilai selain 'stop' diperlakukan 'block' (hanya blokir aksi berikutnya).
    'billing_payment_policy' => getenv('BILLING_PAYMENT_POLICY') ?: 'stop',
    // Plafon CPU/RAM yang boleh dipilih owner saat create app.
    'billing_max_cpus' => $billingFloat('BILLING_MAX_CPUS', 4.0),
    'billing_max_memory_mb' => $billingInt('BILLING_MAX_MEMORY_MB', 8192),
    // Batas jumlah entri ledger terakhir per user (0 / negatif = tanpa batas).
    'billing_ledger_keep' => $billingInt('BILLING_LEDGER_KEEP', 200),

    // ---- Notifikasi saldo kredit tidak cukup (email) ----
    // Diperiksa `BillingRunner::tick()` pada/setelah tanggal ini (dijepit 1..28
    // oleh `CreditNotifier`) dan sekali per periode `YYYY-MM` (bulan kirim).
    'billing_notice_enabled' => $billingBool('BILLING_NOTICE_ENABLED', true),
    'billing_notice_day' => $billingInt('BILLING_NOTICE_DAY', 25),
    // Basis URL publik untuk tautan `/credits` di email (kosong = tanpa tautan).
    'app_url' => rtrim(getenv('APP_URL') ?: '', '/'),
    // Transport email (symfony/mailer). Tanpa `MAIL_HOST` notifikasi berstatus
    // `skipped` + log (fitur lain tetap jalan).
    'mail_host' => getenv('MAIL_HOST') ?: '',
    'mail_port' => $billingInt('MAIL_PORT', 587),
    'mail_username' => getenv('MAIL_USERNAME') ?: '',
    // RAHASIA: jangan pernah di-log/tampilkan.
    'mail_password' => getenv('MAIL_PASSWORD') ?: '',
    // none | tls (STARTTLS) | ssl (TLS implisit); nilai lain jatuh ke tls.
    'mail_encryption' => strtolower(trim(getenv('MAIL_ENCRYPTION') ?: 'tls')),
    'mail_from' => getenv('MAIL_FROM') ?: '',
    'mail_from_name' => getenv('MAIL_FROM_NAME') ?: '',
    // Timeout koneksi SMTP (detik) — DI-CAP ≤30 sesuai larangan repo #7.
    'mail_timeout' => min(30, max(1, $billingInt('MAIL_TIMEOUT', 10))),

    // Direktori log billing (meteran/auto-stop/callback & CLI). Kosong =
    // `runtime/logs/billing`. Dipakai juga sebagai seam pengujian.
    'billing_log_path' => getenv('BILLING_LOG_PATH') ?: '',
    // Batas nominal satu deposit/adjust manual admin (kredit).
    'billing_admin_deposit_max' => $billingFloat('BILLING_ADMIN_DEPOSIT_MAX', 10000000.0),

    // ---- Top-up mandiri member via Duitku (docs/SPECS.md §5.7) ----
    'billing_topup_enabled' => $billingBool('BILLING_TOPUP_ENABLED', false),
    // Kurs 1:1 (Rp1 = 1 kredit) — sejalan dengan tarif pemakaian di atas.
    'billing_topup_idr_per_credit' => $billingFloat('BILLING_TOPUP_IDR_PER_CREDIT', 1.0),
    'billing_topup_min_idr' => $billingInt('BILLING_TOPUP_MIN_IDR', 10000),
    'billing_topup_max_idr' => $billingInt('BILLING_TOPUP_MAX_IDR', 5000000),
    // 0 = field expiryPeriod TIDAK dikirim (pakai default kanal Duitku).
    'billing_topup_expiry_minutes' => $billingInt('BILLING_TOPUP_EXPIRY_MINUTES', 0),
    // Cap order pending sebagai pengganti rate limiter (Phase 1 belum ada).
    'billing_topup_max_pending' => $billingInt('BILLING_TOPUP_MAX_PENDING', 3),
    // sandbox | production → memilih base URL Duitku di klien top-up.
    'billing_duitku_mode' => getenv('BILLING_DUITKU_MODE') ?: 'sandbox',
    'billing_duitku_merchant_code' => getenv('BILLING_DUITKU_MERCHANT_CODE') ?: '',
    // RAHASIA: HMAC-SHA256 key — hanya dari .env, jangan pernah di-log/tampilkan.
    'billing_duitku_api_key' => getenv('BILLING_DUITKU_API_KEY') ?: '',
    'billing_duitku_callback_url' => getenv('BILLING_DUITKU_CALLBACK_URL') ?: '',
    'billing_duitku_return_url' => getenv('BILLING_DUITKU_RETURN_URL') ?: '',
    // Cache daftar metode pembayaran (detik; Duitku tidak memberi panduan cache).
    'billing_duitku_method_ttl' => $billingInt('BILLING_DUITKU_METHOD_TTL', 3600),

    // Izinkan callback URL berskema `http://` — HANYA untuk pengujian lokal
    // (Duitku tetap tidak bisa menjangkau `localhost`, status order bisa
    // diselesaikan lewat tombol "Cek status" → transactionStatus). Default
    // **false**: produksi wajib https.
    'billing_duitku_allow_http' => $billingBool('BILLING_DUITKU_ALLOW_HTTP', false),

    // Allowlist kanal (fallback bila daftar metode online gagal).
    'billing_duitku_methods' => getenv('BILLING_DUITKU_METHODS')
        ?: 'BC,BT,I1,M2,VA,B1,DM,BV,BR,NC,A1,AG,S1,FT,IR,OV,DA,SA,LF,LA,SP,NQ,SQ',
    // Timeout HTTP ke Duitku (detik) — DI-CAP ≤30 sesuai larangan repo #7.
    'billing_duitku_timeout' => min(30, max(1, $billingInt('BILLING_DUITKU_TIMEOUT', 15))),
    // Jeda minimum cek transactionStatus per order (hindari hit-rate block ±1 jam).
    'billing_duitku_status_min_interval' => $billingInt('BILLING_DUITKU_STATUS_MIN_INTERVAL', 900),
    // Floor throttle saat pemicu user (`force`: return handler/tombol "Cek status")
    // menembus jeda di atas (detik). Dijaga ≥1 oleh TopUpService agar throttle
    // tidak pernah hilang total.
    'billing_duitku_forced_min_interval' => $billingInt('BILLING_DUITKU_FORCED_MIN_INTERVAL', 15),
    'billing_duitku_status_max_per_tick' => $billingInt('BILLING_DUITKU_STATUS_MAX_PER_TICK', 20),

    // ---------------------------------------------------------------------
    // Provisioning server agent via Ansible (opsi B: Ansible → control plane)
    // ---------------------------------------------------------------------
    // Playbook dijalankan helper container `docker run --rm` (image dipisah dari
    // image dashboard), bukan instalasi Ansible di host. Image/tag bisa dinaikkan
    // tanpa rebuild dashboard.
    'ansible_image' => getenv('ANSIBLE_IMAGE') ?: 'alpine/ansible:latest',
    // Timeout SATU run `ansible-playbook` (detik). Provisioning pertama bisa
    // lama (tarik image, pasang dependensi) — 30 menit bawaan.
    'ansible_timeout' => $billingInt('ANSIBLE_TIMEOUT', 1800),
    // Direktori kerja per job (inventory/extra_vars/onboarding). Dibersihkan
    // worker di blok `finally`; berisi data RAHASIA saat job berjalan.
    'provision_work_dir' => getenv('PROVISION_WORK_DIR') ?: (base_path() . '/runtime/provision'),
    // Log worker provisioning per job (dibaca UI lewat offset byte).
    'provision_log_dir' => getenv('PROVISION_LOG_DIR') ?: (base_path() . '/runtime/logs/provision'),
    // Job `running` yang lebih tua dari ini dianggap mati (worker hilang) dan
    // ditandai error saat worker berikutnya start.
    'provision_stale_seconds' => $billingInt('PROVISION_STALE_SECONDS', 3600),
    // Daftarkan server otomatis setelah playbook `provision-agent` sukses dan
    // berkas onboarding tersedia (verifikasi `GET /version` tetap wajib).
    'provision_auto_register' => $billingBool('PROVISION_AUTO_REGISTER', true),
    // known_hosts untuk SSH provisioning. Default = berkas yang sama dengan
    // `git_known_hosts` (satu daftar host tepercaya); dipisah bila operator
    // ingin isolasi penuh antar-alur.
    'provision_known_hosts' => getenv('PROVISION_KNOWN_HOSTS') ?: (base_path() . '/database/keys/known_hosts'),
];
