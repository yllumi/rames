# SPECS.md — Rames (Deploy Dashboard)

> **Status & cara membaca.** Dokumen ini adalah **sumber kebenaran kebutuhan produk** — apa yang harus benar, batas keamanan, dan keputusan yang mengikat — bukan catatan riwayat implementasi. `WAJIB`/`DILARANG`/`terbukti` bersifat normatif; **belum ada** berarti rencana yang belum boleh diklaim sebagai perilaku.
>
> Detail internal (kelas, signature, urutan langkah, jebakan) ada di `./ARCHITECTURE.md` dan `./ARCHITECTURE/**`. Daftar env lengkap: `../DETAILS.md#konfigurasi-env`; struktur direktori ringkas: `../DETAILS.md#struktur-direktori-ringkas`. Pemasangan: `../README.md` (dashboard) dan `../agent/README.md` (agent). Nomor section (`§6.1`, `§7.2b`, `§8j`, …) **dipertahankan** karena dirujuk kode, uji, dan dokumen lain; section yang tidak dirujuk boleh diringkas, nomornya tidak berubah.

## 1. Overview

Rames adalah dashboard deployment multi-server (mirip cPanel) untuk app berbasis Docker Compose. Ada dua peran runtime dari **kode & image yang sama**: **control plane** (`RAMES_MODE=dashboard`: UI, login, registry server, timer, billing) dan **agent** (`RAMES_MODE=agent`: eksekutor Docker/Nginx di server tempat app berjalan, tanpa UI). Server tempat dashboard berjalan adalah server **`local`** bawaan dan berperan **hanya sebagai control plane**: dashboard **tidak** men-deploy app. App baru wajib ditargetkan ke server `kind=agent`; scope `local` dipertahankan hanya untuk app lama yang bersifat **legacy read-only** (siklus hidup dasar) — kebijakan lengkap §7.14a. Instalasi baru karena itu membutuhkan minimal satu server agent sebelum app pertama dapat di-deploy.

Setiap app memiliki container, port host, vhost Nginx, domain/subdomain, status SSL, environment, batas resource, dan data backup. Operasi panjang (deploy/rebuild/rollback/backup) berjalan **asinkron** karena batas timeout HTTP 30 detik.

## 2. Goals (Phase 1)

Baseline produk yang sudah menjadi kontrak (bukan daftar status):

- Login multi-user dengan role global `admin`/`member`; app dimiliki user dan dapat dibagikan.
- Create app dari **tiga sumber**: clone repo Git, paste/upload compose, atau template galeri.
- Deteksi port compose, resolusi konflik dalam rentang port server, dan pemilihan port yang di-proxy ke domain.
- Inventaris container, rebuild/deploy ulang, stop/start, delete dua mode, rollback Git, dan deploy key untuk repo privat.
- Subdomain otomatis, custom domain, rute proxy terstruktur, dan config Nginx yang diregenerasi otomatis.
- SSL Let's Encrypt per domain dengan renewal otomatis di host.
- Environment terkelola (import `.env.example`, upload `.env`), batas CPU/RAM per service, file manager, terminal, log, dan Adminer.
- Monitoring ringkas per server, self-update dashboard, branding, dan tema terang/gelap.
- Backup volume app ke S3 (restic), backup basis data dashboard, dan billing kredit untuk member.
- Multi-server: registry, job async, pemilihan server, scope data per server.
- **Penempatan**: app hanya dijalankan di server `kind=agent`; dashboard = control plane dan scope `local` = legacy read-only (§7.14a).

Sisa pekerjaan aktif **hanya** di §12; section lain adalah aturan yang berlaku sekarang.

## 2a. Goals Multi-Server

- **Satu kode/image, dua peran runtime** (`dashboard|agent`); bukan fork, perbaikan bug berlaku di keduanya.
- **Satu domain dasar per server** (`servers.domain`): app memakai `{label}.{domain server}`; app `local` memakai `APP_DOMAIN` bila `servers.domain` kosong.
- **Registry server admin-only**; **pemilihan server** dapat diberikan per user (`server_select` + allowlist `server_ids`).
- **Job async**: deploy/rebuild/rollback/backup/op tingkat server berjalan sebagai job dengan `job_id` + log offset; control plane polling. Create app menyiapkan record lebih dulu, lalu deploy-nya menjadi job.
- **Preflight sebelum efek samping**: ketersediaan direktori app di agent diperiksa (`POST /apps/check`) sebagai saran; penegakan tetap di jalur job.
- **Keunikan per server** (bukan global): nama app, host port, nama container, project compose, subdomain, custom domain (utama & tambahan/alias).
- **TLS self-signed + pinning**: sertifikat agent menjadi trust anchor; fingerprint tidak cocok ⇒ gagal tegas, bukan `verify=false`.
- **Kepemilikan data disjoint**: metadata milik control plane; state eksekusi & job milik agent; billing/backup registry milik control plane (§7.14).
- **Op tingkat server**: tarik image template, self-update agen, restore arsip volume dijalankan di server yang benar.
- **Onboarding agent idempoten & satu sumber rahasia**: token, sertifikat TLS, dan bahan onboarding **hanya** dibuat `agent/install.sh`; bootstrap/otomasi (`install.agent.sh`, `ops/ansible/`) tidak pernah membuat atau mencetak rahasia sendiri dan **DILARANG** mengirim `--force` otomatis (§7.14).
- **Berkas onboarding machine-readable (opsional)**: `agent/install.sh --onboarding-file <path absolut>` menulis URL/token/fingerprint/domain/rentang port/versi + PEM ke berkas **0600** (format `KUNCI=nilai` + blok PEM, atomik) untuk dibaca control plane/Ansible. Blok stdout tidak berubah; berkas berisi rahasia ⇒ di luar repo dan dihapus setelah server terdaftar (§7.14).
- **Otomasi provisi adalah tooling ops, di luar image Rames**: `ops/ansible/` (role `rames_agent` + playbook provisi/verifikasi/upgrade) hanya **pembungkus** installer yang ada, tidak menambah dependensi runtime, tidak memuat collection pihak ketiga, dan tidak menggantikan installer.
- **Tanpa server agent**: dashboard tetap berjalan sebagai control plane (login, registry, billing, state, tampilan app **legacy**), tetapi **create/deploy app baru ditolak** — wizard menampilkan notice *Belum ada server agent* dan server menolak `server_id` kosong/`local` (§7.14a). App lama scope `local` tetap tampil sebagai legacy read-only.

## 3. Non-Goals (Phase 1)

Di luar cakupan saat ini (beberapa menjadi target §12): permission granular per-resource (model saat ini 4 role tetap, §7.7); auto-scaling/health-check cerdas, monitoring historis/alerting, dan log viewer SSE + buffer historis; refund/void top-up, rate limiting khusus top-up, rekonsiliasi billing berbasis riwayat Docker (`StartedAt`); snippet Nginx mentah (hanya rute terstruktur, §8.2a); Podman/rootless; cluster/HA control plane atau Kubernetes.

## 4. Tech Stack

| Komponen | Pilihan | Catatan |
|---|---|---|
| Backend | Webman (PHP 8.1+) | Worker persistent, `controller_reuse=false`; tanpa state properti controller |
| Container | Docker Engine + Compose v2 | Mutasi via CLI `docker compose`; baca state via Docker Engine API (Guzzle) |
| Reverse proxy | **Nginx native di host** | Bukan container; dashboard menulis config ke direktori ter-mount, host me-reload |
| Data | SQLite `rames.sqlite` di named volume `rames` | Dokumen JSON di kolom `data` + kolom turunan terindeks; `BEGIN IMMEDIATE` |
| Cache runtime | Berkas JSON `runtime/**` | Bukan sumber kebenaran; boleh dibangun ulang |
| YAML | `symfony/yaml` | Membaca/menulis compose & override |
| Test | PHPUnit 10 (`failOnWarning`, `failOnRisky`) | Warning menggagalkan build |

**Konvensi teknis & kualitas (WAJIB).** Semua file PHP memakai `declare(strict_types=1)`. View memakai template native dengan escape output (`e()`) dan token CSRF pada setiap form mutasi. **DILARANG** menambah framework frontend/CDN baru; aset produk dibundel lokal. Test proporsional dengan cakupan (Tingkat Verifikasi V1/V2/V3 — lihat `.github/copilot-instructions.md`): `composer test` penuh (PHPUnit 10, warning = gagal) wajib untuk perubahan logika/otorisasi/kontrak; perubahan **tampilan murni** cukup `php -l`, `node --check`, smoke render view, dan test view terkait. Smoke render view wajib untuk template yang berubah, dan uji Compose pada direktori temp dengan `docker compose … config --quiet` (jangan mencetak secret). Setelah mengubah kode/proses, reload worker (`php start.php reload`) agar kelas baru termuat pada worker persistent.

## 5. Arsitektur

Nginx **tidak** berjalan sebagai container. Dashboard container menulis file config ke direktori host yang di-mount; watcher host melakukan `nginx -t` lalu reload. Dashboard tidak butuh SSH/sudo ke host. Mount `/var/run/docker.sock` adalah risiko yang disengaja untuk instalasi single-admin dan alasan utama isolasi lewat agent.

### 5.1 Dua peran runtime

- Mode `agent` menggerbangi route/middleware/proses: route dashboard tidak didaftarkan, hanya route mesin dengan `AgentAuthMiddleware`. Tanpa `AGENT_TOKEN`, route agent tidak didaftarkan sama sekali (fail-closed ⇒ semua 404).
- Seluruh route agent wajib token, termasuk `GET /healthz` dan `GET /version`; tidak ada route publik di agent.
- Agent memakai library yang sama (`LocalDeployer`, `EnvManager`, `NginxConfigGenerator`, `cli/deploy.php`) sehingga tidak ada duplikasi logika deploy.
- Deployer ditentukan dokumen server pemilik app; `server_id` tak dikenal **melempar**, tidak pernah fallback ke server lokal.

### 5.2 Job async & materialisasi artefak

- `POST /jobs` membalas `job_id` + `log_offset`; worker detached menjalankan `cli/deploy.php`; control plane polling status/log.
- Artefak job (override port/compose/file pendukung) dirakit control plane dari metadata lalu diproyeksikan. `compose_content` dan `host_ports` adalah metadata **khusus control plane** (tidak diproyeksikan); agent menulis artefaknya sendiri dari payload.
- Metadata **push** (control plane → agent); state eksekusi **pull** (agent → control plane). Agent hilang/dipasang ulang ⇒ proyeksi dibangun ulang pada job berikutnya.
- Basis data agent adalah data turunan (tidak ikut backup DB dashboard); yang wajib bertahan di server app adalah volume app (§8h).

### 5.3 Titik gerbang kredit

Gerbang kredit (`BillingGate`) adalah **lapisan biaya**, bukan otorisasi. Setiap aksi yang membuat, menyalakan, atau menciptakan ulang container wajib melewatinya **setelah** otorisasi dan **sebelum** efek samping: create, start, deploy/rebuild, rollback, apply env/compose/network/names/limits, dan menyalakan backup berkala. Urutan: `AppAccess` (404 bila tidak berhak) → `BillingGate` (402/redirect bila saldo kurang) → efek samping. Aktor `admin` dan app milik `admin` **exempt**; yang dinilai adalah aktor `member` lalu penanggung biaya/owner bila berbeda.

## 6. Autentikasi

### 6.1 Sumber data

Store `auth` di SQLite (`auth_users`; dahulu `database/auth.json`), satu baris per user: `id`, `username`, `password_hash` (bcrypt `password_hash()`, bukan plaintext), `role`, `email` opsional, grant server, serta field 2FA opsional (`totp_secret`, `totp_enabled_at`, `totp_last_step`, `totp_recovery_codes` — §6.4).

- **Role global**: `admin` melihat semua app + mengelola user; `member` hanya app miliknya dan yang dibagikan. Dokumen lama tanpa `role`: user pertama admin, sisanya member (tanpa migrasi tulis).
- **Satu pintu otorisasi app**: `AppAccess` (`roleFor`, `can`, `require`, `visible`); tidak ada pengecekan `owner_id` yang ditulis ulang.
- **Role app**: `owner > operator > viewer`; admin global menang. **Ability** (minimum role): `view`, `logs` = viewer; `operate`, `deploy`, `stop`, `env`, `compose`, `network`, `domain`, `routes`, `ssl`, `terminal`, `files`, `database`, `backup` = operator; `restore`, `delete`, `sharing`, `migrate` = owner; `limits` = **admin-only**. `migrate` (memindahkan app antar-server agent, §8m.15) eksklusif owner supaya operator/viewer tidak bisa memindahkan app beserta datanya; penolakan tetap **404**.
- **Akses tidak sah = 404**, bukan 403. UI boleh menyembunyikan tombol; server tetap menolak.
- **Grant pemilihan server** (`server_select` + `server_ids`) disetel admin di `/users` lewat `POST /users/{id}/servers` (atomik). Grant hanya menambah pemilihan/visibilitas server — **bukan** ability app/backup, **bukan** metrik host server tanpa app terlihat. `server_ids` kosong = semua; `local` selalu boleh dipilih. Allowlist yang seluruhnya id tak dikenal ⇒ perubahan **ditolak** (tidak boleh melebar); id asing dicampur id valid ⇒ id asing dibuang; registry tak terbaca ⇒ fail-closed. Kelola registry tetap admin-only.
- **Self-service**: ganti password sendiri (minimal 6 karakter, verifikasi password lama), ubah email sendiri (prasyarat top-up Duitku), dan **2FA TOTP opt-in** (§6.4). Target selalu user sesi; `id`/`user_id` request diabaikan (anti-IDOR).
- `/users` admin-only: tambah/hapus user, ubah role, atur grant. Menghapus user mengalihkan app miliknya ke admin penghapus; admin terakhir tidak bisa dihapus/diturunkan.

### 6.2 Alur

1. `GET /login` → kirim username/password.
2. Verifikasi bcrypt terhadap store `auth`; gagal ⇒ pesan generik.
3. Sukses ⇒ session Webman; middleware auth menyinkronkan role terbaru dari store pada request berikutnya.
4. Semua route dashboard selain path publik eksak (`/`, `/login`, `/login/2fa`, `/healthz`, `/branding/logo`, callback pembayaran) dilindungi auth. `/login/2fa` publik karena langkah kedua login terjadi **sebelum** sesi `user` ada (§6.4).
5. Logout menghapus session.

### 6.3 Provisioning awal

- Entry pertama dibuat `php webman make:admin [username] [password]` (password kosong dibuat acak & dicetak sekali); user pertama otomatis admin.
- Jalur host memakai `host/create-admin.sh`, yang **menunggu readiness** `GET /healthz` dari dalam container sebelum `make:admin` (bootstrap compose bisa `running` sebelum vendor/skema siap).
- **Reset password (jalur darurat host)**: `php webman passwd:reset <username> [password]` (`app/command/ResetPassword`) mengganti `password_hash` user tanpa menghapus user/role/kepemilikan app. Tanpa argumen password: diminta dua kali secara tersembunyi (interaktif) atau di-generate acak & dicetak sekali (non-interaktif). Password minimal 6 karakter; username tak dikenal & store kosong = gagal (exit code non-nol). 2FA, API key, dan sesi login lama **tidak** diubah/diputus. Ini command host — **bukan** route HTTP, jangan diekspos sebagai endpoint/tombol UI.
- `php webman app:assign-owner` menugaskan app lama tanpa owner ke admin pertama (idempoten).

### 6.4 Verifikasi dua langkah (2FA TOTP)

**Status: diterapkan** — opt-in per user, dikelola sendiri dari halaman **Profil** (`/profile`).

- **Opt-in, bukan kewajiban.** 2FA nonaktif secara default dan tidak ada kebijakan global/admin yang memaksanya; user mengaktifkan/menonaktifkan sendiri. Status hanya diekspos sebagai boolean (`totp_enabled`) — secret TOTP dan hash kode pemulihan **tidak** ikut ke session/view di luar kartu setup.
- **Faktor kedua = TOTP** (RFC 6238, HMAC-SHA1, 6 digit, langkah 30 detik) dengan toleransi ±1 langkah untuk drift jam. Secret 160-bit base32; QR `otpauth://` dirender **lokal** sebagai SVG (tanpa layanan QR pihak ketiga — secret tidak boleh keluar server).
- **Aktivasi (setup)** di `/profile`: `POST /profile/2fa/setup` dengan **password saat ini** → server membuat secret baru dan menampilkan QR + teks secret selama **15 menit** → `POST /profile/2fa/enable` dengan kode dari authenticator mengaktifkan 2FA. Setup yang tidak dikonfirmasi kedaluwarsa sendiri; user yang sudah ber-2FA tidak bisa memulai setup ulang (harus nonaktifkan dulu).
- **Kode pemulihan**: 10 kode format `XXXX-XXXX` (alfabet tanpa karakter ambigu 0/O/1/I/L), disimpan sebagai hash bcrypt, **sekali pakai**, dan hanya dihabiskan pada alur login. Kode plaintext ditampilkan **sekali** setelah aktivasi/regenerasi untuk disimpan pengguna; sisa kode terlihat di `/profile`.
- **Alur login dua langkah**: (1) `POST /login` username+password; bila 2FA aktif sesi hanya memuat penanda *menunggu kode* — **tanpa** user login — lalu diarahkan ke `/login/2fa`; status 2FA tidak pernah dibocorkan sebelum password valid. (2) `POST /login/2fa` menerima kode TOTP **atau** kode pemulihan; sukses ⇒ sesi diperbarui, user login, redirect ke tujuan awal (hanya path internal).
- **Batas percobaan & kedaluwarsa**: maksimal **5** percobaan kode per sesi pending — percobaan ke-5 mengakhiri sesi pending sehingga user harus login ulang. Sesi pending kedaluwarsa **10 menit** sejak password benar; percobaan gagal tidak memperpanjangnya.
- **Password saat ini wajib** untuk setup, penonaktifan, dan pembuatan ulang kode pemulihan. Penonaktifan/pembuatan ulang juga menuntut kode TOTP **atau** kode pemulihan yang valid, tetapi **tidak** menghabiskan kode pemulihan (konsumsi hanya di alur login). Target selalu user sesi — id dari request diabaikan (anti-IDOR).
- **Anti-replay**: kode TOTP yang sudah diterima tidak bisa dipakai lagi (langkah waktu yang cocok harus lebih baru dari langkah terakhir yang diterima per user).
- **Tidak ada reset mandiri via email/UI** — Rames tidak punya SMTP/pengiriman email dan belum ada tombol "reset 2FA" di `/users`. **Jalur darurat host tersedia**: `php webman 2fa:reset <username>` (`app/command/ResetTwoFactor`, dijalankan operator host di container dashboard, §5.5b) menonaktifkan 2FA user — hanya field 2FA yang dihapus, **password dan role tidak berubah**; user yang memang tidak ber-2FA = no-op (sukses), username tak dikenal = gagal (exit code non-nol). Setelah reset, user login satu langkah lalu **wajib mengaktifkan ulang 2FA dari `/profile`**. Command ini **bukan** route HTTP — jangan mengeksposnya sebagai endpoint atau tombol UI.
- **2FA bukan pengganti rate limiting**: proteksi brute-force login §8f **masih belum diterapkan**, sedangkan 2FA hanya membatasi tebakan kode (5 percobaan) setelah password benar. Jangan mengekspos dashboard ke internet publik dengan alasan "sudah ada 2FA".

## 7. App Management

### 7.1 Sumber data

Store `apps` di SQLite (`apps_apps`; dahulu `database/apps.json`). Satu baris = satu app; dokumen JSON di kolom `data`, kolom turunan terindeks (`name`, `owner_id`, `status`, `source`, `subdomain`), urutan di `ord`.

Field yang mengikat: `name` (slug; nama project compose (`-p`), direktori `apps/{name}` — **kecuali** app folder legacy yang direktori kerjanya folder user, §7.2d —, subdomain default; unik **per server**); `server_id` (menentukan lokasi eksekusi; nilai kosong dinormalisasi ke `local` **hanya** untuk app lama/impor — create baru wajib id server `kind=agent`, §7.14a); `source` (`git|compose`; menentukan rebuild & rollback); `owner_id` + `members` (`viewer|operator|owner`); `subdomain` (**label** maks 63, bukan FQDN; kosong = nama app; nilai lama FQDN penuh dihormati); `repo_url`, `branch`, `local_path`, `auth_method` (`none|ssh`), `ssh_key`; `primary_service`/`primary_port` (port **container** yang di-proxy); `container_prefix`; `status`/`stage`/`message`/`error`/`containers[]` (termasuk `host_port`, `ports[]` tanpa duplikat dual-stack); `limits` (`service => {cpus, memory_mb}`; `null` = nilai compose repo); `env`, `compose_files`; `nginx_routes` (maks 20 `{path,target}`); `nginx_upload_limit_mb` (int MB 0..10240; `0`/absen = tanpa direktif = ikut default host, §8.2b); `host_ports` (rencana port, tidak diproyeksikan); `compose_content` (master compose app agent, tidak diproyeksikan); `custom_domain` + `custom_ssl_*` (domain **utama**); `custom_domains[]` (**domain tambahan/alias**, maks 20, entri `{domain, ssl_status, ssl_stage, ssl_message, ssl_error, ssl_expires_at, created_at}` — status SSL per domain, bukan SAN); `ssl_*` subdomain; `deploy_history`; `template` (penanda asal-usul, bukan re-sync).

**App tanpa port terpublish** (mis. server database) tidak dibuatkan vhost/subdomain; `primary` sengaja kosong, bukan template rusak.

**App hasil impor project compose eksternal** (§7.2c) memakai field tambahan: `origin: "imported"`, `imported_at`, `imported_by`, `compose_dir` (`working_dir` label Engine), `compose_paths` (config_files **absolut**), dan `compose_files` yang hanya berisi **basename** (metadata; bukan untuk I/O). Field lain mengikuti kontrak app compose: `source: "compose"`, `local_path` = `compose_dir`, `env: []`, `limits: null`, `container_prefix: null`.

**App mode folder project** (§7.2d — mode **ditarik**; field ini hanya dibaca untuk app legacy) memakai field tambahan: `origin: "folder"`, `local_path` **dan** `compose_dir` = path **absolut** folder project milik user (keduanya sama), `folder_registered_at` (ISO-8601 `date('c')`). Field lain mengikuti kontrak app compose: `source: "compose"` (tab Compose/Env/Network/Sumber Daya aktif; **tanpa** rollback & ganti branch), `auth_method: "none"`, `ssh_key: null`, `server_id` = server lokal. `compose_files` = base compose folder → `docker-compose.override.yml` milik user (bila ada, read-only) → entri generated berprefiks `.rames/`. Direktori kerja app **bukan** `apps/{name}`: semua pembaca direktori wajib lewat `AppDirectory::of()`.

### 7.2 Alur "Create App"

**Tiga mode** di `/apps/create` — urutan tab **Template**, **Clone repo Git** (default), **Compose (paste/upload)** — dan **semuanya wajib ditargetkan ke server `kind=agent`** (§7.14a). Template memakai `templates/<slug>/`; Git meng-clone repo ber-`docker-compose.yml`; Compose menerima file prebuilt tanpa repo. Mode **Folder project** ditarik (§7.2d). Bila registry belum punya server agent, wizard menampilkan notice **Belum ada server agent** dan submit dinonaktifkan; server tetap penolak akhir (UI hanya lapisan kedua).

**Pemilih server tujuan** ada di dalam setiap form masuk wizard dan hanya berisi server `kind=agent` (disaring di server, bukan tombol yang disembunyikan); selektor dirender bila user berhak (`ServerAccess::canSelectServer()`) **dan** ada >1 pilihan. Langkah konfirmasi meneruskan `server_id` lewat hidden input dan memvalidasi ulang fail-fast; `?server_id=` hanya preselect. User tanpa grant hanya melihat catatan read-only server agent terpilih (tanpa nama server asing). `server_id` kosong/`local`/non-agent ditolak `PlacementPolicy::assertAgentTarget()` — **tidak pernah** fallback ke server lokal.

**Batas resource saat create**: semua user login boleh mengisi slider CPU/RAM; member dibatasi `BILLING_MAX_CPUS`/`BILLING_MAX_MEMORY_MB`, admin memakai kapasitas host. Server tetap sumber kebenaran validasi.

**Alur Git/Compose**: validasi + otorisasi + gerbang kredit + preflight server → clone/materialisasi `apps/{name}` → parse compose → resolusi host port dalam rentang server & deteksi konflik per server → tentukan primary (kosong bila tanpa `ports:`) → cek keunikan nama/container/project/domain **di server itu** → tulis override port/nama/limits/env → simpan app → spawn worker deploy (async) → UI memantau `deploying → build → collect → nginx → running`. Kegagalan sebelum record dibuat membersihkan artefak (tanpa state setengah jadi).

### 7.2a Mode "Compose (paste / upload)"

- File compose + pendukung ditulis ke `apps/{name}` **tanpa repo Git**; `source: compose`, `repo_url`/`branch`/`auth_method` = `null`. `build:` ditolak.
- Tab Compose (operator+) menyimpan = validasi → regenerasi override port (port lama dipertahankan bila bebas, konflik digeser) → worker `apply`.
- **Rebuild/Deploy Ulang** = `docker compose up -d` **tanpa** `--build`; tidak ada `git pull`.
- **Rollback tidak tersedia** (tanpa checkpoint Git); `deploy_history` tetap dicatat dengan `sha` kosong.
- **Bind mount otomatis**: direktori source dibuat di dalam direktori app, kecuali `bind: {create_host_path: false}` (dihormati ⇒ deploy gagal bila path salah). Source berupa **file**, path di luar direktori app, dan `create_host_path:false` hanya dilaporkan + petunjuk pada error. `${PWD}` = direktori app; `${VAR}` dari managed env.

### 7.2b Mode "Template" (galeri app siap-pakai)

Template adalah aset repo (dikelola lewat git, bukan UI): `templates/<slug>/` berisi `template.yml`, `docker-compose.yml`, opsional `files/` dan `guide.md`. `guide.md` adalah **metadata katalog** (dirender aman ke HTML, tidak disalin ke app; gagal baca non-fatal).

**Aturan template** (ditegakkan `TemplateCatalog`, ditolak sebelum deploy): service **wajib** `image:` dan **DILARANG** `build:`; **DILARANG** `container_name`, `name:` level atas, dan `deploy.replicas`/`scale` > 1; `ports:` opsional (tanpa port ⇒ app tanpa vhost/subdomain); setiap `${VAR}` tanpa default wajib dideklarasikan di `env[]` (variabel sistem seperti `${PWD}` dikecualikan); file pendukung wajib relatif & aman (segmen `[A-Za-z0-9._-]+`, tanpa `..`) dan tidak boleh memakai nama override dashboard; template rusak **tetap tampil** dengan status/pesan error dan tombol deploy nonaktif; template pihak ketiga tanpa `guide.md` tetap dapat di-deploy.

**Nilai env** (`TemplateCatalog::resolveEnv()`): form → `default` → auto-generate (`generate: secret`, hex 48) → tolak bila `required`. Hasil ditulis ke managed env + override env + dokumen app.

**Alur deploy**: galeri → modal (Detail | Panduan) → form nama + env + batas resource + server → `POST /apps/create/template/{slug}` → materialisasi `apps/{name}` → jalur compose biasa (§7.2a). Request AJAX mengembalikan kegagalan validasi sebagai JSON `{code: 1, error: "…"}` agar UI menampilkan alasan yang dapat ditindaklanjuti; submit form biasa tetap merender ulang form seperti sebelumnya. Hasilnya app compose normal (stop/start/deploy ulang/domain/SSL/env/network/terminal/log/database), **tanpa rollback**.

### 7.2c Mode "Impor project compose yang sudah berjalan"

Memasukkan project `docker compose` yang **sudah dijalankan manual di host** menjadi app Rames tanpa deploy ulang. Halaman `GET /apps/import` hanya untuk **admin global** (non-admin ⇒ **404**); `POST /apps/import` menerima `project` + `primary` (`"<service>:<portContainer>"`).

**Kebijakan penempatan.** Impor **tetap ada** dan tetap scope `local`, tetapi berstatus **pemantauan (monitor/read-only)** — bukan target deploy. App impor tidak dapat di-deploy/rebuild, dan aksi tulis runtime (compose/env/limits/ports/domain/SSL) ditolak (§7.14a). Impor **tidak** memerlukan server agent dan tidak pernah menulis `server_id` selain `local`.

- **Batasan**: hanya project **berlabel compose** (`com.docker.compose.project`) di **server lokal**; container hasil `docker run` tanpa label compose **tidak terdeteksi**; project dashboard (`rames`, `rames-agent`) selalu dikecualikan. Discovery bersifat **read-only** — tidak memanggil CLI `docker compose` dan tidak memutasi Engine. Nama project harus lolos pola slug; nama yang sudah dipakai app lokal ditandai bentrok dan tidak bisa diimpor.
- **Perilaku impor**: discovery **diulang** di server (nilai POST tidak dipercaya) → validasi `primary` (fallback pilihan pertama; tanpa port ⇒ service/port kosong) → keunikan nama per server fail-fast → simpan record (field §7.1) dengan `containers[]` dari `AppContainers::fromEngineRows()`. **Nol efek samping**: tidak ada worker/deploy, override compose, managed env, limits, atau vhost Nginx yang dibuat; status `running`/`stopped` diambil dari container.
- **Aksi didukung**: detail & polling status, log container/deploy, terminal, file manager, database/Adminer, **baca status** domain & SSL, stop/start, delete. Aksi **tulis** domain/SSL app impor ditolak kebijakan penempatan (scope `local`, §7.14a).
- **Aksi ditolak** dengan pesan jelas (butuh `docker compose` atas direktori yang tidak dimiliki Rames): deploy/rebuild, rollback, editor compose, simpan/upload env, batas resource, external network, dan prefix nama container. `stop`/`start` memakai **Docker Engine API** dan menyaring container one-off (`com.docker.compose.oneoff`). Backup/restore volume app impor juga memakai Engine, bukan compose.
- **Delete = lepas record**: hapus config Nginx app (bila pernah dibuat lewat domain/SSL) + managed env, lalu hapus record. **Container, volume, dan berkas proyek TIDAK disentuh**; modal delete tidak menampilkan pilihan volume.

**Pemulihan network project yang masih dipakai container luar project.** Saat `docker compose up` (deploy/rebuild/apply) harus menciptakan ulang network project (definisinya berubah), Engine menolak bila masih ada container di luar project yang menempel — paling sering helper Adminer `rames-adminer` yang di-attach on-demand oleh `/database`. Dashboard melepas attachment container asing (tanpa menghentikan/menghapusnya; container milik project **tidak pernah** dilepas) lalu mengulang `up` **sekali** tanpa build (image percobaan pertama sudah siap). Bila ulangan tetap gagal, pesan error menunjuk halaman `/networks`. Helper Adminer di-attach ulang otomatis oleh request `/database` berikutnya.

### 7.2d Mode "Folder project" (DITARIK — legacy read-only)

**DITARIK (Fase 5a).** Mode "Folder project" tidak lagi tersedia: app baru hanya di-deploy di server `kind=agent`, sedangkan folder project hanya bermakna di host dashboard (§7.14a). `POST /apps/create/folder` (`CreateController::folderPreview()`) **menolak sebelum analisis/IO apa pun** — tanpa `LocalProjectFolder::inspect()`, `pending_app`, record, atau berkas yang ditulis — lalu flash kebijakan + redirect `/apps/create`; non-admin tetap **404** (dicek lebih dulu). URL lama `GET /apps/create?mode=folder` jatuh ke wizard Git; tab/form folder tidak pernah dirender.

**Yang masih ada (kompatibilitas, bukan janji fitur).** Env `LOCAL_PROJECTS_ROOT`/`LOCAL_PROJECTS_ROOTS`/`LOCAL_PROJECT_MAX_ENTRIES`, kelas `LocalProjectFolder`/`ComposeOverrides::forFolder()`, dan `GET /api/local-projects` (browse direktori read-only, admin-only) belum dihapus agar app folder lama tetap dapat dibaca. Penghapusannya masuk §12.

**App folder legacy.** Record lama (`origin: "folder"`) tetap tampil dan boleh **dibaca**: detail/status, logs, terminal, files, stop/start, backup/restore volume, database, dan delete. Aksi tulis runtime — deploy/rebuild, simpan compose, env, limits, ports, network, nama container, subdomain/custom domain/alias/rute/batas unggah, dan SSL — **ditolak** kebijakan penempatan (§7.14a). Data app (§7.1): `local_path` **dan** `compose_dir` = path absolut folder, `folder_registered_at`, `source: compose`, `server_id: local`; `compose_files` = base compose folder → `docker-compose.override.yml` milik user (bila ada, read-only) → entri generated berprefiks `.rames/`. Direktori kerja app **bukan** `apps/{name}`: semua pembaca direktori wajib lewat `AppDirectory::of()`.

**Delete = lepas record.** Hapus config Nginx app, managed env `database/env/{name}.env`, **isi** `.rames/` yang dihasilkan Rames (direktori dibuang bila kosong), lalu record. **Container & folder project TIDAK dihentikan/dihapus**; tidak ada `cleanupDir`, teardown, atau volume. Berkas milik user — termasuk berkas non-generated di `.rames/` — tidak disentuh. Konfirmasi slug tetap diwajibkan (§7.4).

**Bukti.** `tests/FolderCreateFlowTest.php` (endpoint ditolak tanpa efek samping, non-admin 404, tab tidak dirender), `tests/AppDirectoryTest.php`, `tests/ComposeOverridesTest.php`, `tests/FolderAppDeleteTest.php`.

### 7.3 Halaman Detail App

Menampilkan identitas app, server, subdomain/link, sumber (repo/compose), daftar port (badge `di-proxy` pada `primary_port`), container + status, badge role, dan aksi sesuai ability.

- App tanpa port: baris subdomain “tidak dipakai”; tab Domain & SSL menjelaskan domain/SSL tidak berlaku.
- Tab **Compose** (operator+), **Environment**, **Domain & SSL**, **Container** (termasuk kartu **External Networks**), **Sumber Daya** (read-only non-admin; batas resource + **Batas Unggah Nginx** + **Server & Migrasi** + **Hapus App**), **Akses** (owner+), **Riwayat Deployment** + Rollback.
- **Log container** (viewer+): modal, jumlah baris, auto-refresh; polling berhenti saat modal ditutup. **Log deploy** (viewer+): tahap worker + output build live, on-demand.
- **Batalkan build** (operator+): menghentikan worker + grup prosesnya dan memulihkan status; untuk app agent, job agent dibatalkan lebih dulu.
- **File manager** (operator+, §7.9) hanya untuk container berjalan.
- **App impor** (§7.2c): badge `diimpor`; tombol Deploy/Rebuild tidak dirender; tab **Compose/Environment** disembunyikan; kartu **Batas Sumber Daya** & **External Networks** tidak dirender (tab **Sumber Daya** hanya memuat **Batas Unggah Nginx** + **Server & Migrasi** + **Hapus App**); kartu **Port container** tidak dirender (§7.6d); `compose_dir`/`compose_paths` (path host) hanya dirender untuk **admin & owner**, role lain melihat keterangan "disembunyikan".
- **Domain non-publik untuk development** (`ALLOW_LOCAL_DOMAINS=true`, default `false`): custom domain utama & domain tambahan boleh memakai akhiran non-publik (`.local`, `.test`, `.internal`, `.lan`, `.home`, `.example`, `.invalid`, `.localhost`) — mis. `demo.dockerdeploy.local` — supaya development lokal tidak butuh domain publik. Validator tetap ketat (tanpa wildcard/skema/path/IP, label `[a-z0-9-]`). **SSL tidak tersedia** untuk domain tersebut (`SslIssuer::isPublicDomain()` tetap menolak; Let's Encrypt tidak bisa menerbitkannya) sehingga tombol/aksi SSL tidak berlaku — akses lewat HTTP. Domain publik tetap divalidasi seperti biasa.
- **App folder legacy** (§7.2d, mode ditarik): `local_path`/`compose_dir` hanya dirender untuk **admin & owner** — role lain (viewer/operator) melihat "disembunyikan"; tab Compose hanya mendaftar **berkas compose terdaftar** (base + `docker-compose.override.yml` milik user) dan bersifat **read-only**, entri `.rames/` generated disembunyikan, isi folder user tidak dijelajahi, dan tombol Rollback tidak ada (`source: compose`).
- **App legacy lokal** (scope `local`, §7.14a): badge **lokal (legacy)** + banner peringatan di detail; kontrol tulis **dinonaktifkan** (deploy/rebuild/rollback/ganti branch, compose, env, limits, ports, network, nama container, subdomain, custom domain/alias, rute proxy, batas unggah, SSL) — server tetap penolak akhir. Yang tersedia: detail/status, logs, terminal, file manager, database, backup/restore volume, stop/start, dan hapus.

### 7.4 Delete App

Dua mode: **pertahankan volume** (default; `docker compose down` tanpa `-v`, volume terpilih dapat dihapus terpisah, volume dipakai ulang bila app dibuat lagi dengan nama sama) dan **hapus total** (`down -v`, semua named/anonymous volume).

Urutan: lepaskan container asing dari network project (tanpa menghentikan/menghapus) → down sesuai mode → hapus config Nginx + reload → hapus direktori app → hapus record. Kegagalan pelepasan network dicatat sebagai peringatan, tidak menggagalkan delete. `/volumes` (admin) boleh mem-purge volume yatim; volume app aktif ditolak.

**App legacy scope `local`** boleh dihapus: mode worker `teardown` termasuk `LEGACY_ALLOWED_MODES` (§7.14a), sehingga delete adalah salah satu dari sedikit aksi tulis yang tetap diizinkan untuk app legacy.

Sebelum efek samping apa pun, `POST /apps/{id}/delete` mewajibkan `confirm_name` berupa string yang **persis sama** dengan slug app. Ketentuan ini berlaku pada penghapusan biasa maupun purge; otorisasi, CSRF, dan pilihan volume tetap berlaku.

**App impor project compose eksternal** (§7.2c) **tidak** memakai kedua mode di atas: delete hanya **melepas record** (config Nginx app + managed env dibuang); container, volume, dan berkas proyek tidak dihentikan/dihapus. Konfirmasi slug tetap diwajibkan sebelum pelepasan record.

**App folder legacy** (§7.2d, mode ditarik) juga **hanya dilepas record**-nya: config Nginx app, managed env `database/env/{name}.env`, isi `.rames/` yang dihasilkan Rames (direktori dibuang bila kosong), lalu record. **Container dan folder project TIDAK dihentikan/dihapus** — tidak ada `cleanupDir`, teardown, atau penghapusan volume. Konfirmasi slug tetap diwajibkan.

### 7.5 Rollback App ke Versi Sebelumnya

Hanya app **git**: `deploy_history` menyimpan checkpoint deploy sukses; rollback memakai commit sukses sebelumnya lalu rebuild. App **compose** tidak punya rollback/versi (pakai tab Compose + Deploy Ulang). Rollback melewati gerbang kredit dan otorisasi `deploy`; di server agent dijalankan sebagai job di server pemilik app, tidak pernah di control plane.

### 7.5a Ganti Branch dan Deploy

`POST /apps/{id}/branch` menerima field `branch` dan memerlukan ability `deploy`. Hanya app bersumber Git yang didukung, baik di server lokal maupun agent; app compose, template, dan impor tidak otomatis berpindah branch. Perpindahan berjalan asinkron sebagai worker `switch_branch`; metadata branch baru disimpan hanya setelah switch dan deploy berhasil. Di server agent, operasi berjalan sebagai job dan memerlukan agent dengan mode/capability worker yang kompatibel.

Worker mengambil branch lokal dan remote secara eksplisit dengan shallow fetch (`--depth=1`), lalu membangun ulang app. Override terkelola yang dihasilkan dashboard dan tidak dilacak Git tetap dipertahankan. Jika switch/deploy gagal, worker berupaya mengembalikan SHA sebelumnya beserta keadaan HEAD attached/detached yang persis, lalu membangun ulang versi sebelumnya. Kegagalan proses utama ditampilkan; jika pemulihan juga gagal, kedua error dilaporkan.

### 7.6 Environment Variables per App

- `env` di dokumen app. `EnvManager` menulis `{database_path}/env/{name}.env` (di luar repo, 0600) dan `docker-compose.override.env.yml` (entri **terakhir** `compose_files`).
- Nilai di-inject **literal** ke **setiap** service; validasi kunci `^[A-Za-z_][A-Za-z0-9_]*$`, tanpa duplikat, nilai tanpa baris baru/NUL, batas panjang/jumlah; pesan error hanya menyebut nama kunci.
- **Import `.env.example`** hanya mengisi kunci yang belum ada; tidak auto-recreate; user meninjau lalu **Simpan & Terapkan**.
- **Upload `.env`**: satu file, `merge` (default) atau `replace`; file kosong ditolak; validasi ketat (UTF-8, batas ukuran, karakter kontrol, kunci duplikat); **tidak auto-recreate** dan tidak melewati gerbang kredit. Simpan biasa (`POST /apps/{id}/env`) melakukan recreate + gerbang kredit.
- **Server agent**: simpan & upload env **berjalan** untuk app yang berjalan di server agent — simpan menerbitkan job `apply_env` (container diciptakan ulang di server itu, tanpa build) dan **control plane tidak menulis artefak app agent** (tidak ada `apps/<name>`/`database/env/*` di host ini; nilai env hanya ada di metadata app + job ter-token). Upload `.env` di app agent bersifat **review-only**: variabel masuk metadata, penerapan menunggu **Simpan & Terapkan**. **Import `.env.example` hanya untuk app yang checkout-nya ada di host ini** — untuk app server agent tombolnya tidak ditampilkan dan permintaan langsung ditolak dengan pesan yang menyebut tindakan pengganti (unggah `.env` atau isi manual).
- App agent yang belum pernah ter-materialisasi di servernya ⇒ job `apply_env` gagal (status `error`, env tetap tersimpan, pemulihan lewat **Rebuild**); tidak ada perubahan env yang diterapkan diam-diam di host lain.
- Saat create, kartu Environment membaca `.env.example` atau referensi `${VAR}` compose; variabel wajib ditandai; isian ikut ter-inject. Hanya `.env.example` yang dibaca, tidak pernah `.env` asli repo.
- Viewer tidak melihat nilai; operator+ boleh. Env dibersihkan saat app dihapus.
- **Tampilkan/sembunyikan semua nilai (UI)**: tombol global `#env-toggle-all` (label **Tampilkan semua** ↔ **Sembunyikan semua** + ikon mata/mata-tercoret, `aria-pressed`) menampilkan/menyembunyikan **semua** input nilai sekaligus; tombol ikon mata per baris tetap ada dan menyelaraskan label global; baris baru (`Tambah variabel`) mengikuti status. Perilaku **klien saja** — tanpa submit/fetch, tidak mengubah penyimpanan maupun masking server. Kartu yang sama di halaman konfirmasi create memakai tombol `#create-env-toggle-all` dengan perilaku identik. Dikunci `tests/DetailEnvTabViewTest.php` (10 test: gerbang import `.env.example` lokal/agent, escape nilai, status `$isBusy`, dan tombol global `#env-toggle-all` dirender tepat sekali di dalam `#env-form`) dan `tests/CreateEnvFormViewTest.php` (`#create-env-toggle-all`, label awal, penanda `data-env-row`).

### 7.6a Nama Container per App

`container_prefix` (`^[a-z0-9]([a-z0-9-]*[a-z0-9])?$`, maks 20) mengubah nama default menjadi `{prefix}-{service}`, ditulis ke `docker-compose.override.names.yml`. Keunikan nama container diperiksa **per server** sebelum simpan. Simpan = tulis override → recreate tanpa build → gerbang kredit. Kosong = nama default compose (tanpa migrasi).

### 7.6b Batas Resource (CPU & Memori) per Service

- `limits` per service `{cpus, memory_mb}`; `null`/absen = tidak diatur dashboard. Ditulis ke `docker-compose.override.limits.yml`.
- **Mengubah limit app yang sudah ada = admin-only** (ability `limits`). Di form create semua user login boleh memilih; member dibatasi `BILLING_MAX_*`, admin memakai kapasitas host. Nilai tetap divalidasi server.
- Service tanpa entri limits memakai default billing (`BILLING_DEFAULT_CPUS`/`BILLING_DEFAULT_MEMORY_MB`) agar tidak ada “tanpa limit = gratis”.
- **Keluarga field wajib meniru base compose** (legacy `cpus`/`mem_limit` vs modern `deploy.resources.limits`); mencampur nilai berbeda ditolak. Gaya dideteksi ulang setiap `sync()`.
- Mengosongkan seluruh batas menghapus override tanpa mem-parse base (tetap berhasil walau base rusak); menetapkan batas aktif fail-fast bila base tak terbaca.
- **Urutan kanonik `compose_files`** dimiliki `ComposeSource::orderFiles()`: base → `docker-compose.override.yml` → `.override.ports.yml` → `.override.names.yml` → `.override.limits.yml` → `.override.networks.yml` → `.override.env.yml` (env selalu terakhir agar menang).
- **App di server agent**: control plane tidak menyimpan base compose app remote, sehingga daftar service + nilai base dibaca dari server itu (`GET /apps/{id}/services`); `limits` disimpan sebagai **metadata** (tanpa berkas override di control plane) lalu diterapkan job `apply_limits` di agent (`up -d` tanpa build). Agent lama yang belum punya endpoint ⇒ simpan **ditolak** dengan pesan "Perbarui agent …", tab Sumber Daya memakai service dari metadata + peringatan (bukan galat halaman). Kontrak form/view sama dengan app lokal.
- Batasan: tanpa reservation; limit bukan kuota host; belum ada `!reset` untuk menghapus limit bawaan repo; `--compatibility` dilarang (merusak penamaan); nama service numerik murni belum didukung (fail-fast).

### 7.6c Entitlement Build `network.host` (BuildKit)

Build memakai BuildKit/buildx; build yang meminta jaringan host ditolak kecuali diizinkan eksplisit. Dua sisi disiapkan dashboard: **permintaan** lewat override transien `docker-compose.override.build.yml` (`build.entitlements: [network.host]` untuk service ber-`build:` yang belum mendeklarasikannya; file **tidak** masuk `compose_files`), dan **grant** lewat `docker compose build --print` → `docker buildx bake -f <definisi> --allow network.host` → `docker compose up -d` (tanpa `--build`). Build gagal ⇒ `up` tidak dijalankan; definisi sementara dibersihkan. Berlaku sama untuk server lokal & agent (build selalu di host pemilik app). Ini memulihkan perilaku legacy builder, bukan pelonggaran baru.

### 7.6d Port Container (port container diedit, host port tetap)

Kartu **Port container** di tab Container halaman detail app (`POST /apps/{id}/ports` → `ContainerController::savePorts`, ability `compose` = **operator+**, penolakan tetap **404** lewat `AppAccess`) memungkinkan operator mengubah **port container** (port di dalam container) tanpa mengubah **host port**.

- **Host port tetap**: host port adalah port yang dipublikasikan ke host dan menjadi target `proxy_pass` Nginx; nilainya unik per server dan **tidak boleh diubah user** (berisiko bentrok dengan app lain/reverse proxy). Yang diedit hanya port container per mapping `host:container`.
- **Input**: satu baris per entri `ports:` compose, `ports[<service>][<host>] = "<port container>"`. Nilai **kosong** = pertahankan port container lama. Baris dengan `host === null` (hanya `expose`) atau bentuk non-sederhana (port range, IP bind, sintaks panjang, tak terbaca) ditampilkan **read-only**.
- **UI collapsible**: kartu **Port container** dan **Nama container** di tab Container default **tertutup** dan dibuka lewat tombol **Edit Port** / **Edit Prefix** (Bootstrap `collapse`, tanpa JS baru); tombol **Tutup** menutup kembali. Tombol hanya tampil untuk pemegang ability yang sesuai (lapis kedua; server tetap sumber kebenaran).
- **`primary_port` ikut diperbarui**: bila mapping yang di-proxy Nginx berganti port container, `PortOverrides::persist()` (lokal) / `persistMetadata()` (agent) memperbarui `primary_port`. Config Nginx **tidak perlu ditulis ulang** karena host port (target `proxy_pass`) tidak berubah — jalur lokal tetap memanggil penulisan vhost idempoten, tetapi target proxy-nya sama.
- **Validasi fail-fast** (`PortOverrides::plan()`, sebelum efek samping): port container angka murni `1..65535`; **dua host berbeda boleh memakai port container yang sama** (mis. `8080:80` + `8081:80`); pasangan `(host, port container)` tidak boleh duplikat; baris tanpa host port tidak bisa diedit. **Penolakan host bentrok antar-app tidak berlaku lagi** karena host port tidak berubah (parameter `$usedPorts` dipertahankan untuk kompatibilitas, tetapi tidak menolak). App **impor** dan app berstatus `deploying` ditolak lebih dulu. App tanpa `ports:` menampilkan keterangan "tidak memublikasikan port".
- **Jalur lokal (sinkron)**: `PortOverrides::persist()` menulis **dua lapis** override — `docker-compose.override.yml` (`ports: !reset []` per service) dan `docker-compose.override.ports.yml` (daftar final `[host:]container[/proto]`) — lalu merapikan `compose_files` kanonik (§7.6b). `LocalDeployer::applyPorts()` menciptakan ulang container (`up -d` **tanpa build**) dan memanggil `writeNginxConfigStep()` (vhost idempoten; `proxy_pass` tetap ke host port yang sama). Tidak ada entri `deploy_history` (bukan deploy baru).
- **Jalur server agent (asinkron)**: control plane hanya menyimpan metadata `host_ports` (`[{service, container, host}]`, `protocol` hanya bila **bukan** tcp) + `compose_files`; worker `apply_ports` memaketkan artefak override port hasil regenerasi metadata sehingga agent menjalankan `up -d` tanpa build. Gate capability `apply_ports` dibaca dari dokumen server (capability kosong ⇒ keputusan di agent); agent lama tanpa op ini ⇒ pesan "perbarui agent". App agent tanpa baris host port ⇒ simpan ditolak dengan pesan jelas.
- **Protokol dipertahankan**: `tcp|udp|sctp` ikut dirender (`ComposeParser` membaca sufiks `/proto` pada sintaks pendek; metadata menyimpan `protocol` hanya non-tcp), karena lapis `!reset` membuang entri asli — port UDP yang kehilangan protokol akan berubah menjadi TCP.
- **Satu renderer**: `PortOverrides::render()` dipakai jalur lokal, create app (`AppArtifactControllerBase::writeOverride()`, §7.2) dan `AgentArtifactPackager::renderPortOverrides()` (delegasi) — tidak boleh ada renderer kedua.

### 7.7 Kepemilikan & Sharing App

- App dimiliki satu `owner_id`; `members` memberi role. Role efektif: admin > owner > operator > viewer > tanpa akses.
- Matriks ringkas: viewer = detail/log; operator = deploy/stop/env/compose/network/domain/routes/ssl/terminal/files/database/backup; owner = + restore/delete/sharing; admin = semua + `limits` + operasi global.
- **Satu pintu** `AppAccess`; penolakan **404**. Endpoint `/api/*` menerima JSON `{code:404}`, halaman menerima halaman 404. Tombol tersembunyi bukan pengaman.
- **Penyaringan resource global**: `/apps`, `/database`, `/domains`, `/volumes`, `/networks`, `/monitor` disaring ke app yang boleh diakses; baris parkir, volume yatim, container eksternal, dan operasi global hanya admin. Nilai env hanya untuk operator+.
- Transfer owner: owner baru menggantikan `owner_id`, owner lama tetap co-owner. Hapus user memindahkan app & memberships. App tanpa owner dimigrasikan idempoten (`OwnershipMigrator`/`app:assign-owner`).

### 7.8 Self-Update Dashboard

Panel di **Config → tab Update Rames** (`/nginx`), **admin-only** (non-admin 404). Preflight fail-fast: repo git & branch ada, `git` tersedia, helper ada, repo bersih, tidak ada update berjalan, **kepemilikan gitdir sehat**, dan repo dapat ditulis uid:gid helper. Helper menjalankan `git fetch` → checkout force branch → `merge --ff-only` → `composer install` bila perlu → `docker compose up -d --build --force-recreate <service>` → tunggu `/healthz` versi baru. Gagal ⇒ **rollback otomatis** ke SHA lama + rebuild + tunggu sehat. Gate kepemilikan dijalankan helper sebelum perintah git; kegagalan izin vs jaringan diklasifikasikan dan pesan menyertakan `uid:gid` + `chown`.

**Update agen tidak boleh me-recreate service lain.** Helper memakai **berkas compose container itu sendiri** (`COMPOSE_FILE` dari label `com.docker.compose.project.config_files`; fallback `<root>/docker-compose.agent.yml` untuk project `rames-agent`, selain itu `docker-compose.yml`) bersama `COMPOSE_PROJECT_NAME` — daftar berkas wajib ada & tidak kosong, jika tidak update ditolak **sebelum** helper dijalankan. Recreate meneruskan nilai interpolasi efektif (`AGENT_PORT_PUBLISH`, `NGINX_*`, `DOCKER_*`, `RAMES_DB_DIR`, `DNS_*`) sehingga port/wiring tidak kembali ke default; env rahasia (`AGENT_TOKEN`, `AGENT_TLS_*`, `ADMIN_*`, `APP_DOMAIN`, `PORT_RANGE_*`) tidak pernah diteruskan ke helper. Health check mengikuti protokol listener (HTTPS untuk mode agent, probe `curl -k` internal).

**Kepemilikan `vendor/` saat update.** Bootstrap container dashboard/agent berjalan sebagai root, sehingga `composer install` pertama meninggalkan `vendor/` milik root; helper update berjalan sebagai uid:gid pemilik repo dan tidak bisa menimpanya (`Could not delete …/vendor/…`). Composer yang berhenti di tengah uninstall paket dev meninggalkan vendor **rusak sebagian** (`autoload_files.php` menunjuk berkas yang sudah dihapus → container crash-loop `Failed opening required …/deep_copy.php`); rollback hanya mengembalikan kode. Penangkal: bootstrap mem-probe `php -r 'require vendor/autoload.php'` dan, bila gagal, `chown` lalu menjalankan `composer install` **sebagai pemilik repo** (`setpriv`); `UpdateService::needsVendorOwnerRepair()` + `plan.vendor_owner_repair`/`plan.image` membuat helper memperbaiki kepemilikan lewat `docker run --user 0:0 … chown -R` sebelum composer; helper juga memverifikasi autoload setelahnya. Pemulihan manual instalasi yang sudah crash-loop: jalankan ulang `composer install --no-dev --optimize-autoloader` sebagai pemilik repo (lihat ARCHITECTURE §5.14), lalu `docker compose up -d --force-recreate webman`. Update yang butuh dependensi baru tetap mensyaratkan egress Packagist dari helper.

**Autoload teroptimasi tidak boleh memindai data runtime.** `composer install --optimize-autoloader` dijalankan helper sebagai pemilik repo; prefix PSR-4 kosong (`"" => "./"`) membuat Composer memindai akar proyek termasuk `database/keys` dan `runtime/*` yang dimiliki root mode 0700 ⇒ `Failed to open directory: Permission denied` lalu update di-rollback. Karena itu namespace proyek dipetakan eksplisit (`app\`, `App\`, `app\View\Components\`, `support\`) tanpa prefix kosong, dan `tests/ComposerAutoloadScanTest` mengunci invarian tersebut.

UI memantau status + ekor log via polling; run yang ditinggalkan helper ditutup `error`. Cek pembaruan memakai `git ls-remote` (tidak menulis `.git`) dan cache; Cek Pembaruan untuk semua user, update/rollback admin-only. Update ditolak bila ada perubahan belum di-commit; rollback manual hanya tepat setelah update sukses. `GET /healthz` publik tanpa session, hanya `{ok, service, sha, branch, time}`. Self-update **agen** dari `/servers` (admin-only 404) memakai gerbang versi yang sama; hanya `RAMES_MODE=agent` yang boleh menerima op `self_update`.

**Instalasi yang seluruhnya dijalankan sebagai root**: default **menolak** repo milik root, karena helper update berjalan `--user <uid>:<gid>` sebagai pemilik direktori repo. Opt-in eksplisit `UPDATE_ALLOW_ROOT=true` mengizinkan helper berjalan `--user 0:0`. Di agent, nilai itu dapat dikelola dari dashboard (checkbox **Update agen** di `/servers/{id}` dan form provisioning) — agent menulis `secrets/agent-settings.env` (0600) yang **dibaca ulang setiap preflight**, jadi berlaku **tanpa recreate**; env `secrets/agent.env`/`.env` dashboard tetap didukung sebagai fallback (env dibaca saat container dibuat ⇒ recreate). Opt-in ini **hanya** berlaku bila direktori repo **dan** `.git` sama-sama milik root — kepemilikan campuran (`.git` uid lain) tetap ditolak dengan jalan keluar `sudo chown -R 0:0 <root>` atau mematikan opt-in. `preflight()` dan `start()` sama-sama fail-closed **sebelum** efek samping; tidak ada jalur yang memaksa uid > 0.

### 7.9 File Manager Container

Tujuan: jelajah, unggah multi-file, unduh, edit teks, buat file/folder, rename, pindah, hapus, ekstrak arsip — pada **container app yang berjalan**, bukan volume Docker langsung. Ability `files` = **operator+** (penolakan 404); tombol hanya untuk container `running`, endpoint tetap menolak (409 bila berhenti).

Kontrak **10 rute** (`list`, `read`, `download`, `write`, `mkdir`, `rename`, `move`, `delete`, `upload`, `extract`); pembuatan file baru memakai `write` (file belum ada) + probe `read`, tanpa rute tambahan. Batas: unggah/unduh **64 MiB per file**; edit teks **2 MiB** (413 di atasnya; biner/non-UTF-8 415); daftar maks 5000 entri; transfer byte via berkas temp (bukan memori PHP). Ekstrak hanya `.zip`/`.tar.gz`/`.tgz` di host dashboard dengan proteksi zip-slip. Path wajib absolut & dinormalisasi (`PathGuard`); nama entri tanpa `/` dan tidak diawali `-`; nama container dari request tidak dipercaya. Semua `docker exec` berjalan sebagai **root** agar tidak `permission denied` pada bind mount host (konsekuensi diterima; batas ability `files` + audit). Error tak terduga → 500 generik (detail ke log); parameter non-skalar → 400.

### 7.10 Database (Adminer via helper + proxy)

Hanya MySQL/MariaDB (deteksi container). `/database` menampilkan container DB milik app yang boleh diakses; container eksternal hanya admin; kolom server per baris.

Adminer berjalan sebagai **helper container** di network internal `rames-helpers` (**internal: true**), **tanpa port publik**; dashboard mem-proxy request dan tidak ada cookie Adminer di browser (jar di sesi server / header internal untuk agent). Batas proxy: timeout **≤30 detik** dan respons/body **64 MiB** (pelanggaran 413); tidak ada streaming inkremental — dump/import besar lewat backup volume (§8h) atau terminal.

Otorisasi **sebelum** efek samping; container dari request divalidasi milik app; app tanpa hak → **404**. App agent ⇒ proxy ke agent server pemilik container; tidak ada parameter `?server=`. Pengecualian CSRF **path-presisi** hanya untuk proxy Adminer (`#^/database/[^/]+/adminer(/|$)#`); route lain wajib token. HTML Adminer tidak disunting; prefix lewat `X-Forwarded-Prefix`. Sesi basi GET dipulihkan sekali; sesi basi mutasi → 409. Kredensial DB tidak pernah di argv; berkas temp respons 0700/0600 + TTL. Header `X-Forwarded-*` dari klien dibuang; path ter-encode `%2e`/`%2f`/`%5c` ditolak.

**Restart helper dari Config → tab Nginx.** Aksi **Restart Adminer** hanya untuk admin; `POST /nginx/adminer/restart` tetap wajib CSRF dan permintaan non-admin berakhir **404**. Aksi ini hanya me-restart container helper Adminer bawaan Rames (`rames-adminer`/nilai `ADMINER_CONTAINER`), bukan Docker daemon, dashboard, atau container lain. Jika helper belum ada, `AdminerHelper::restart()` menjalankan `ensureRunning()` untuk membuat dan menyiapkannya. Hasil ditampilkan sebagai flash lalu browser diarahkan kembali ke `/nginx?tab=nginx`.

### 7.11 Subdomain App (label terpisah dari nama)

`subdomain` menyimpan **label** (bukan FQDN): huruf kecil/angka/`-`, diawali & diakhiri alfanumerik, maks **63**. FQDN efektif = `{label}.{domain server}`; kosong = `{name}.{domain server}` (perilaku lama); nilai lama FQDN penuh tetap dihormati. Satu jalur resolusi `app_subdomain_of()` dipakai Nginx, controller, SSL, CLI. Ability `domain` = operator+; app tanpa hak → 404. Simpan/hapus menulis ulang config Nginx dan reload; konflik diperiksa **per server**, termasuk custom domain (utama & tambahan/alias) & domain parkir. App tanpa host port tidak punya vhost/subdomain; endpoint set menolak dengan pesan prasyarat.

**FQDN lama turunan server lain (pasca-migrasi).** Bila `server_id` app berpindah server, `subdomain` yang masih FQDN turunan domain server **sumber** dinormalkan menjadi label sehingga domain efektif mengikuti server tujuan (deteksi `SubdomainRebase::detect()`). Saat pindah server, **seluruh slot SSL direset** — subdomain, domain utama, dan setiap entri `custom_domains[]` (`*_status=disabled`, field status null, `needs_ssl`/`custom_needs_ssl=false`) — karena sertifikat Let's Encrypt bersifat **host-local** dan tidak ikut pindah; nama domain (`custom_domain`/`custom_domains[].domain`) **tidak** diubah. Vhost 443 dari status basi dibersihkan lagi oleh `SslStateGuard` di worker (§8.1). FQDN yang bukan turunan domain server mana pun tetap dihormati apa adanya. Normalisasi berjalan otomatis pada migrasi dan tersedia untuk record lama lewat `normalize-domains` (§8m.19); domain lama diarahkan ke domain baru sebagai Domain Parkir redirect 301 di server sumber — DNS lama wajib tetap menunjuk server sumber (GOTCHA 09 no. 106/107).

### 7.12 Kredit, Deposit & Penagihan Resource (role `member`)

**Siapa ditagih.** Hanya app milik owner `member`. Aktor `admin` dan app milik `admin` **bebas kredit**; bila aktor berbeda dari owner, penagihan mengikuti **owner app** (pesan 402 khusus bila saldo owner kurang).

**Saldo & kebijakan.** Saldo boleh **negatif** (float 2 desimal). `BILLING_PAYMENT_POLICY=stop` (default): saat penagihan periode menemukan saldo negatif, app owner dihentikan; policy lain = blokir. `adjust` negatif manual tidak langsung menghentikan app (auto-stop saat penutupan periode). Pengalihan app berjalan dari member (ditagih) ke admin (exempt) **menghentikan app** agar tidak ada pemakaian gratis; aturan sama saat user dihapus.

**Tarif.** Global `BILLING_RATE_CPU_PER_CORE_HOUR`, `BILLING_RATE_RAM_PER_GB_HOUR`, `BILLING_RATE_BACKUP_PER_GB_MONTH`, floor `BILLING_BACKUP_MIN_GB`. **Overlay per server** `rates {cpu,ram,backup}`: hanya nilai numerik > 0 yang dipakai, invalid dibuang; overlay hanya mengubah harga, **bukan** hak akses; plafon `BILLING_MAX_*` tetap global. Harga dihitung **saat tick** dari limits saat itu (bukan retroaktif); perubahan limits prorata. App tanpa limits memakai default billing (anti-lubang harga). Biaya backup = `GB_ditagih × tarif × (detik/detik_periode)`; `GB_ditagih = max(floor, Σ bytes snapshot)`; app tanpa snapshot tidak ditagih; volume yatim tidak punya owner member (diserap operator).

**Meteran.** Akrual **inkremental per tick** (`BILLING_SAMPLE_SECONDS`, default 300; 0 = tanpa timer), bukan hitung ulang. Syarat: app `running` **dan** container teramati hidup di **server pemilik app**; `running/paused/restarting` dihitung hidup, `created/exited/dead` tidak. Satu pembacaan per server per tick; galat satu server tidak menggagalkan server lain; token disanitasi dari log. Server tak terjangkau ⇒ **seluruh app server itu dilewati** pada tick itu (tanpa akrual, alasan dicatat); interval terlewat **tidak ditagih kemudian** (under-count, bukan over-charge). `usage` menyimpan snapshot `name`/`owner_id`/`server_id`; `period` = `YYYY-MM` (`Asia/Jakarta`); ledger dipangkas `BILLING_LEDGER_KEEP`.

**Gerbang kredit.** Lihat §5.3. Ditolak 402 JSON (AJAX) atau redirect + flash `/credits` (halaman). Gerbang **bukan** otorisasi.

**Top-up & deposit.** Deposit/adjust manual admin (batas `BILLING_ADMIN_DEPOSIT_MAX`). Top-up Duitku: order `pending → paid|failed|expired`, kurs dibekukan saat order dibuat, cap `BILLING_TOPUP_MAX_PENDING` (pengganti rate limiter). Webhook publik **eksak** `POST /payments/duitku/callback`, HMAC-SHA256 `hash_equals`, kecocokan amount, idempotensi, tanpa session, respons polos; URL wajib publik **https absolut** dengan path persis dan didaftarkan di dashboard Duitku (`ALLOW_HTTP` hanya uji lokal). `BILLING_DUITKU_API_KEY` tidak pernah di log/UI/JSON; diagnostik nonaktif hanya admin. Email user wajib untuk top-up (deposit manual tetap jalan). **Belum ada**: refund/void, rate limiting top-up, rekonsiliasi `StartedAt`. Input non-skalar ditolak (400/flash); deposit/charge admin-only (404); return hanya membaca order user login.

**Notifikasi kredit bulan depan (email).** Menjelang tutup periode, member yang saldo kreditnya tidak cukup untuk menutup pemakaian tertunggak **dan** proyeksi bulan berikutnya dikirimi email peringatan — ini **bukan** penagihan dan **bukan** pengaman otorisasi (gerbang tetap `BillingGate`, §5.3). Rumus `CreditForecast::forOwner()`: `pending` = Σ `credits_pending + backup_credits_pending` **semua** baris `usage` owner (semua periode); `next_month` = Σ hanya app **`running`** `hourly × 24 × daysIn(bulan depan) + backup_monthly` (app `stopped` tidak diproyeksikan); `required = pending + next_month`; email dikirim bila `saldo < required` dan `required > 0`. Penerima hanya role `member`; admin **exempt**. `BillingRunner::tick()` menjalankan langkah ini **setelah** penagihan, digerbang `BILLING_NOTICE_ENABLED` dan `BILLING_NOTICE_DAY` (default **25**, dijepit 1–28), sekali per periode `YYYY-MM` **bulan pengiriman**. Idempotensi/retry: record `notices` id `"{user_id}:{period}"`; status `sent` terminal, `failed`/`skipped` dicoba ulang maksimum **1× per hari**; catch-up tetap terjadi dalam bulan yang sama bila dashboard sempat mati. Audit ditulis di koleksi `notices` store `billing`. CLI manual: `php cli/billing.php notify [--force]` (`--force` melewati gate tanggal **dan** flag `BILLING_NOTICE_ENABLED`; tetap idempoten/retry harian). Env (`config/deploy.php`): `MAIL_HOST`, `MAIL_PORT` (587), `MAIL_USERNAME`, `MAIL_PASSWORD` (**rahasia** — jangan pernah di-log/tampil), `MAIL_ENCRYPTION` (`none|tls|ssl`; default `tls` = STARTTLS), `MAIL_FROM`, `MAIL_FROM_NAME`, `MAIL_TIMEOUT` (default 10, dijepit 1–30), dan `APP_URL` (basis tautan `/credits` di email; kosong = tanpa tautan). Tanpa `MAIL_HOST`/`MAIL_FROM` valid ⇒ status `skipped` (`mail_unconfigured`), **bukan** error; kegagalan email tidak pernah menggagalkan tick.

### 7.13 Tarik Image Template (tab Template halaman Config)

Jalur **eksplisit** menyegarkan image prebuilt template (tanpa ini `docker compose up` memakai tag lokal basi). Admin-only (404). Preflight: template ada & valid, punya image, tidak ada run berjalan. Worker detached menarik **semua** image; satu gagal tidak menghentikan yang lain tetapi run berakhir `error`. UI polling 2 detik + log; run yang ditinggalkan ditutup `error`. Pull **tidak** menyentuh app/container/`apps.json`; setelah pull, app perlu **Deploy Ulang** (UI mengingatkan). Menghapus template dari galeri juga mengeluarkan image-nya dari daftar pull; app lama tetap berjalan.

### 7.14 Registry Server & Scope per Server (multi-server)

**Registry.** `/servers` dan seluruh aksinya (tambah/ubah/hapus, token/PEM, Test connection) **admin-only** ⇒ non-admin **404**. Baris server memuat `id`, `name`, `kind` (`local|agent`), `base_url`, `token`, `tls_cert_pem`, `enabled`, `domain`, `port_range`, `notes`, `rates`, `status`, `agent_version`, `capabilities`, `last_seen_at`. Token/PEM adalah rahasia: tidak pernah ditampilkan ulang; form menyediakan perintah siap-salin. Baris `local` **mengunci identitas** (`name`, `kind`, `base_url`, `token`, `tls_cert_pem`, `enabled`, `port_range`); hanya `domain`, `notes`, `rates` dapat diubah. `port_range` lokal bersumber dari `.env`; rentang agent **boleh** sama dengan lokal (port host bersifat per server) — bila dua server berada di host yang sama, operator wajib memilih rentang berbeda (GOTCHA multi-server no. 70).

**Otorisasi dua kuasa.** Kelola registry = admin-only; pilih server = admin atau grant `server_select`. Grant tidak membuka registry, app/backup user lain, atau metrik host server tanpa app terlihat. `ServerAccess::visibleServers()`: admin semua; non-admin = union server yang menaungi app yang boleh dilihat **dan** server yang boleh dipilih karena grant; dipakai `/apps`, `/network`, `/volumes`, `/backups`, `/monitor`.

**Onboarding.** `install.agent.sh` (satu perintah, idempoten) menyiapkan paket dasar, clone ke `/opt/rames-agent` (default), dependensi host, lalu `agent/install.sh` yang membuat token + TLS self-signed dan mencetak blok onboarding. Bootstrap **tidak mencetak secret**. Direktori berpenanda dashboard (`.env`, `database/apps.json`, `apps/` berisi) **ditolak**; checkout Rames tanpa penanda dipakai ulang dengan peringatan. Blok yang sama dapat ditulis ke berkas **0600** (`--onboarding-file <path absolut>`, format `KUNCI=nilai` + blok PEM) untuk dibaca mesin; berkas itu memuat token ⇒ di luar repo, tidak di-commit, dihapus setelah Add Server. Provisi berulang boleh memakai tooling ops [`ops/ansible/`](../ops/ansible/README.md) yang **membungkus** kedua installer (bukan pengganti, tanpa dependensi runtime). Test connection memakai **pinning PEM** (bukan `verify=false`); fingerprint tidak cocok ⇒ gagal tegas. Sukses menyimpan `agent_version`/`capabilities`/`last_seen_at`.

**Port.** Agent `8443` **tidak boleh publik** — hanya allowlist ke IP control plane. Port 80/443 server app wajib terbuka untuk **semua** sumber (ACME HTTP-01).

**Job async & preflight.** `POST /jobs` (job_id + log_offset), polling status/log. `POST /apps/check` read-only sebelum record app dibuat; agent lama tanpa endpoint (404) dilewati; respons tak terbaca ⇒ fail-closed; direktori tanpa penanda kepemilikan tidak pernah dihapus otomatis.

**Keunikan per server**: nama app, host port, nama container, project compose, subdomain, custom domain (utama & tambahan/alias). Dua server boleh memakai nilai sama.

**Kepemilikan data**:

| Bidang | Kebenaran |
|---|---|
| Metadata app (owner, members, name, domain, env, compose_files, limits, routes, prefix, primary, server_id, …) | control plane; proyeksi agent ditimpa payload |
| `compose_content`, `host_ports` | control plane; tidak diproyeksikan |
| State eksekusi (`status`, `stage`, `containers`, `deploy_history`, `ssl_status`) | agent (hanya agent mengamati); control plane menyalin |
| Job registry | agent |
| Billing, registry/riwayat backup | control plane |

**Operasi runtime per server.** Log container, terminal, file manager, database/Adminer, volume, network, dan monitoring app agent dibaca/dijalankan di **server pemilik app** lewat agent; Engine host control plane tidak pernah dipakai sebagai pengganti. Agent hilang/dipasang ulang ⇒ proyeksi/artefak dibangun ulang pada job berikutnya; control plane hilang ⇒ agent tetap menyimpan proyeksi, tetapi regenerasi dari control plane adalah arah normal.

**App yatim** (baris server dihapus): seluruh operasi ditolak fail-fast (tanpa fallback lokal), halaman detail tetap terbuka agar kartu Hapus App di tab Sumber Daya dapat dijangkau. **Pengecualian**: `POST /apps/{id}/delete` tetap menuntaskan pembersihan lokal; teardown remote dilewati dan dilaporkan (harus dibersihkan manual di server itu). Teardown app agent membawa penanda `forget`: worker membuang proyeksi, direktori app, deploy key, dan managed env di server itu.

**Adopsi app lama — op agent `adopt` (relokasi fase 3).** `adopt` adalah op job `POST /jobs` dan anggota `DeployWorkerLauncher::MODES` ⇒ otomatis ikut `AgentJobController::OPS` **dan** `capabilities` (`GET /version`) — tidak ada op "senyap". Karena `adopt` ada di `capabilities`, agen yang menjalankan kode dengan op ini melaporkannya di `GET /version`; agen lama (kode sebelum op ini) tidak melaporkannya — karena itu claim bersifat fail-closed (lihat aturan claim di bawah). **Adopsi bukan deploy.** Worker hanya: (1) menulis proyeksi app di store agent (`AgentAppProjection::upsert()`); (2) menulis managed env app **hanya** bila payload memuat field `env` — nilainya diambil dari **metadata proyeksi**, bukan rekaman job (payload job agent diredaksi `AgentJobStore`, jadi env/deploy key tidak pernah tersimpan di sana); (3) menulis deploy key hanya bila `artifacts.ssh_key` dikirim (jalur controller menuliskannya sebelum spawn; worker agent memanggil dengan `artifacts = []` karena rekaman job tidak memuat secret); lalu (4) **mengamati Engine server itu**: container berlabel `com.docker.compose.project = <nama app>` → `containers[]` (bentuk sama dengan app lokal) + `host_ports` `{service,container,host,protocol?}` dari port yang benar-benar di-publish (entri duplikat publish dual-stack IPv4/IPv6 dibuang; `protocol` hanya ditulis untuk non-`tcp`). Adopsi **tidak** clone repo, **tidak** menjalankan `docker compose up/build/down`, **tidak** menghapus direktori/volume, dan **tidak** menulis vhost Nginx. Project tidak ditemukan (Engine terbaca, tidak ada container ber-label project itu) ⇒ `status='stopped'` + pesan jelas, adopsi tetap **sukses**. Engine tidak terbaca ⇒ `observed=false`: `containers`/`status`/`host_ports` dikembalikan `null` sehingga **state lama di store agent tidak dikosongkan** (detail teknis Engine hanya masuk log lokal agent — tidak pernah path host ke control plane). **Idempoten**: adopsi ulang menimpa metadata & menyegarkan observasi, tidak menggandakan app (proyeksi `upsert` per `app.id`). **Nama app divalidasi tiga lapis**: `AgentAdoption` menormalkan `id`/`name` → `AgentAppProjection::normalizeName()` (`^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$`) → `EnvManager::assertAppName()` sebelum membentuk `env/<name>.env`. Pola itu sengaja **lebih longgar** dari slug create app (app impor/legacy boleh berhuruf besar/`.`/`_`) tetapi menjamin nilai selalu aman sebagai **satu segmen nama berkas** (menolak `/`, `\`, NUL, karakter kontrol, spasi, `.`/`..`, >128 karakter). Nama tidak aman ⇒ `InvalidArgumentException` ⇒ **400** (`invalid_request`), bukan 500 dan tanpa menyentuh disk.

**Migrasi data app — op agent `migration_push`/`migration_pull` (relokasi fase 4a).** Keduanya **app-scoped**, anggota `DeployWorkerLauncher::MODES` ⇒ otomatis ikut `AgentJobController::OPS` **dan** `capabilities` (`GET /version`); migrasi memeriksa capability **fail-closed** dari registry (`servers.capabilities`, hasil Test connection) — agen lama/belum diuji ditolak, bukan ditebak. Payload job hanya `migration_id` (16 hex huruf kecil) + `include_files` (boolean) + `include_volumes` (boolean, **opsional**, default `true`) + `include_app_dir` (boolean, **opsional**, default `false`); **tanpa dokumen app/env di rekaman job** dan **tanpa kredensial** — agent memakai repo/passphrase miliknya sendiri (`secrets/agent-restic.env` yang ditulis dashboard, atau env fallback). `include_volumes=false` mematikan snapshot named volume sehingga hanya berkas yang dikirim — mode `migrate` memakai daftar bind di dalam direktori app, sedangkan `include_app_dir=true` (dipakai `localize` same-host §8m.17 **dan** `agentify` §8m.18) men-snapshot **seluruh direktori app** (`.git` dikecualikan **hanya** untuk app mode compose; app berbasis repo Git membawa `.git` — tanpanya `AgentArtifactRepo::ensureRepoClone()` menolak direktori dan `LocalDeployer::rebuild()` gagal `git pull`); mode `migrate` (bind-only) **selalu** `--exclude .git`; **agen lama** yang belum membaca flag itu tetap menjalankan perilaku lama (ikut snapshot volume / hanya bind) — hanya snapshot berlebih, tanpa penghapusan/data berubah, dan gate capability tetap fail-closed. `migration_push` (server sumber) mem-backup volume project + berkas (bind saja pada mode default, seluruh direktori app bila `include_app_dir=true`) ke repo migrasi; `migration_pull` (server tujuan) memulihkan snapshot ke volume/berkas yang **sudah dibuat deploy target** — ia **tidak** membuat volume/direktori, **tidak** clone/artefak/container/Nginx, dan menolak bila container project masih berjalan. Tag snapshot: `rames-migration`, `migration:<id>`, `app:<name>`, `kind:volume|files`, `volume:<name>`, sehingga migrasi terisolasi satu sama lain. Detail alur: §8m.15. **Konsolidasi same-host** (app agent di daemon yang sama dengan dashboard) memakai op yang sama dengan `include_volumes=false, include_app_dir=true`: `php cli/relocate.php localize --server=<id>` (§8m.17) — named volume tidak disentuh karena nama project compose tetap, sementara direktori app penuh dipindahkan lewat snapshot. Pada `localize`, hasil push/pull yang `skipped`/tanpa snapshot **tidak** dilanjutkan: `LocalizeService::assertFilesTransferred()` fail-fast dengan pesan "agent kemungkinan masih versi lama" (agen lama mengabaikan `include_app_dir`). Pada `agentify` kegagalan yang sama terjadi di **pull** — yaitu **setelah** `server_id` dipindah — sehingga `RelocationSupport::assertFilesTransferred()` memicu **rollback** ke `local` (§8m.18).

**Inventaris project compose server agent (`GET /inventory/apps`).** Route **agent-only** (didaftarkan hanya di mode `agent` dan hanya bila `AGENT_TOKEN` terisi, tertutup `AgentAuthMiddleware`: token + timestamp + nonce + signature) — **tanpa** sesi/CSRF, bukan UI. Respons `{code:0,data:{projects:[{project,working_dir,config_files,containers,state}],truncated}}`; sumbernya `ComposeDiscovery` (satu pemilik aturan penemuan & eksklusi: project tanpa compose dan project Rames sendiri — `rames`, `rames-agent` — tidak pernah muncul). Read-only: tidak memanggil `docker compose`, tidak menulis apa pun, tidak mengembalikan env/secret/token/PEM. Batas **200** project, sisanya ditandai `truncated`; gagal membaca Engine ⇒ **502** `{code:1,error:…,reason:'engine_failed'}` (pesan Engine tidak digemakan karena bisa memuat path host). `working_dir`/`config_files` adalah path **host** — sengaja ikut karena operator memakainya untuk mencocokkan project dengan record app, sehingga endpoint ini **hanya** untuk admin lewat CLI (`php cli/relocate.php inventory --server=<id> [--json]`); bukan untuk UI user.

**Claim app lokal ke server agent (`php cli/relocate.php claim --server=<id> [--app=<id>] [--dry-run]`).** Preflight **tanpa efek samping**: server ada, `kind=agent`, `enabled`, `base_url` sah; dukungan op `adopt` dibaca dari **registry** (`servers.capabilities`, hasil **Test connection**) — **fail-closed**: agen lama atau agen yang belum pernah Test connection tidak ditebak, claim ditolak dengan pesan "perbarui agen … lalu jalankan Test connection"; app `origin=folder`/`origin=imported` **tidak bisa** di-claim (`skipped` — artefaknya di host dashboard / project eksternal); app yang sudah berada di server lain ⇒ `skipped`. `--dry-run` **nol tulis store dan nol HTTP** (hanya menyusun rencana). Apply per app (atomik per app, app lain tetap diproses): set `server_id` → job `adopt` (dokumen app penuh; artefak **hanya** `ssh_key`) → tarik `GET /apps/{id}` (satu percobaan + satu tarik ulang) → terapkan **hanya state** (`status`/`stage`/`message`/`error`/`containers`/`deploy_history`/`ssl*`) dan `host_ports` **hanya bila belum ada** (diturunkan dari `containers[].ports`, karena `host_ports` tidak termasuk whitelist `APP_FIELDS`). **Dua jenis kegagalan diperlakukan berbeda**: (a) job `adopt` **gagal** ⇒ `server_id` **dikembalikan** ke nilai lama, app masuk `failed`; (b) job `done` tetapi pull state gagal (timeout/5xx/404) ⇒ `server_id` **dipertahankan** (proyeksi + env + key sudah tertulis di server target dan menunjuk server lama justru salah), `status='unknown'`, `stage='claimed'`, `message` berisi warning "state belum tersalin — jalankan Refresh/Test connection", app masuk **`claimed`** (bukan `failed`). Exit code: **1** = opsi/argumen tak dikenal atau kegagalan nyata (termasuk `claim` yang punya app `failed`); **2** = konfigurasi kurang/tidak sah (mis. `--server` wajib kosong, server tak ada/bukan agent/nonaktif, agen belum melaporkan `adopt`); **0** = sukses (termasuk `--dry-run`). App `skipped` **bukan** kegagalan.

**Tampilan hasil claim.** Halaman detail app menampilkan alert info (`alert-info`, ikon `message`) bila `!$isBusy && status !== 'error' && (status='unknown' || stage='claimed' || stage='restored') && message !== ''` — **judul mengikuti `stage`**: `stage='claimed'` ⇒ **Status belum tersalin**, `stage='restored'` ⇒ **Status perlu disegarkan**, selain itu (status `unknown` tanpa stage claimed/restored) ⇒ **Status belum diketahui**. Isi alert = `message` (di-`e()`); saat app busy (`deploying`) atau `status='error'` alert **tidak** dirender (error punya alert sendiri, busy memakai panel progres). Daftar app menampilkan badge `unknown` dengan `message` sebagai tooltip (`title`).

**Batasan fase 3.** Claim **belum punya UI** (CLI-only). `adopt` **tidak memindahkan data**: container lama tetap berjalan di server A; volume, direktori app, dan repo tidak disalin. Pemindahan app beserta data kini tersedia sebagai **fase 4a** lewat `php cli/relocate.php migrate` **maupun UI dashboard** (kartu Server & Migrasi di tab Sumber Daya, §8m.15) — hanya untuk app managed; finalize dan app `origin=folder`/`imported` **belum ada**. Ringkasan & runbook: §8m.14 dan `../DETAILS.md#jadikan-server-lama-a-agent-lalu-claim-app-nya`.

### 7.14a Kebijakan Penempatan App — Dashboard = Control Plane (Fase 5a)

**Aturan produk (mengikat).** Dashboard **tidak** men-deploy app. Seluruh app baru wajib dijalankan di server `kind=agent`; server `local` (host dashboard) hanya menyimpan app **legacy** yang bersifat **read-only + siklus hidup dasar** dan **bukan** target deploy. Satu sumber kebijakan: `app/library/Deploy/PlacementPolicy.php` — **DILARANG** menyalin daftar aksi/mode ke tempat lain.

| Aksi | Server `kind=agent` | Scope `local` (legacy) |
|---|---|---|
| Create app (Git/Compose/Template) | izin — **satu-satunya target** | **ditolak** (`assertAgentTarget()`) |
| Impor project compose eksternal (§7.2c) | — | izin, **monitor/read-only** (bukan target deploy) |
| `migrate` / relokasi | `--to=<server_id agent>` | `--to=local` **ditolak**; `localize` **dinonaktifkan** (§8m.17); arah `local` → agent = **`agentify`** (§8m.18) |
| Deploy, rebuild, rollback, ganti branch | izin | **DILARANG** — mode `deploy/rebuild/rollback/switch_branch/apply*` ditolak |
| Compose, env, limits, ports, network, nama container | izin | **DILARANG** (`apply*`) |
| Subdomain, domain utama/alias, rute proxy, batas unggah, SSL | izin | **DILARANG** (`nginx_write`, `ssl_issue`) |
| Detail/status, logs, terminal, file manager, database, backup/restore volume | izin | **izin** (baca) |
| Stop, start, hapus (teardown) | izin | **izin** |

**Mode worker legacy.** `PlacementPolicy::LEGACY_ALLOWED_MODES = ['stop','start','teardown']`; `LEGACY_FORBIDDEN_MODES` = mode `DeployWorkerLauncher::MODES` lainnya — termasuk empat op domain parkir `parked_*` (bukan aksi app; didaftarkan hanya agar invarian klasifikasi mode utuh) — union keduanya = seluruh **29 mode**; dijaga `tests/PlacementPolicyTest.php`.

> **Catatan penegakan env (WAJIB diketahui).** `apply_env` (Simpan & Terapkan) **ditolak** untuk app legacy. Namun `POST /apps/{id}/env/import` dan `/env/upload` **belum** memanggil `PlacementPolicy` — untuk app legacy keduanya masih menulis managed env + metadata (tanpa recreate) dan hanya **tombol UI** yang di-disable. Jangan mengandalkan UI sebagai pengaman; celah ini dilaporkan ke Rames Build.

**Penegakan berlapis.** (1) `DeploySpawner::spawn()` memeriksa kebijakan **sebelum** worker diluncurkan dan **sebelum** PID dicatat (app tidak ditemukan ⇒ lempar). (2) `AppBuildService` (rebuild ⇒ `AppBuildBlocked`) dan `BranchChangeService` (⇒ `BranchChangeBlocked`) menolak lebih dulu agar status tidak terlanjur `deploying`. (3) `AppControllerBase::placementBlocked()`/`spawnWorker()` mengubah exception menjadi flash + `false` (API: JSON galat). (4) Controller compose/env/limits/ports/rollback/container-network/container-name, `AppDomainService` (5 method domain), dan `SslActivationService` memanggil kebijakan sebelum efek samping. (5) `MigrationService` menolak target `local`; `cli/relocate.php localize` **exit 2**. (6) `CreateController::resolveCreateServer()` + `serverFormContext()` hanya menerima/menawarkan `kind=agent`; `CreateDeployController::createAndDeploy()` memeriksa ulang; `POST /apps/create/folder` ditolak di awal. (7) `cli/ssl.php`/`SslQueueWorker` menggagalkan job SSL legacy. UI hanya lapisan kedua: helper `app_is_legacy_local()`, banner detail, kontrol tulis `disabled`, badge **lokal (legacy)** di daftar, notice wizard *Belum ada server agent*, catatan di `/apps/import` dan `/servers`.

**Konsekuensi.** (a) Instalasi baru **wajib** menambah server agent sebelum app pertama; (b) wizard create hanya menawarkan agent; (c) mode folder ditarik (§7.2d); (d) impor project compose = **pemantauan**, bukan target deploy; (e) **memindahkan dashboard cukup memindahkan state** — app beserta container/volume tetap di server agent, sehingga backup/restore/reconcile state (§8m) adalah jalur resmi; (f) memindahkan app legacy `local` → agent dilakukan lewat **`agentify`** (§8m.18, host/daemon sama); app legacy yang tidak berada di host dashboard tetap harus lewat `migrate`/claim.

**DILARANG** menambahkan gate `PlacementPolicy` di `cli/deploy.php` (termasuk jalur `ssl_issue`): proyeksi app di store agent menormalkan `server_id` ke `local` (`AgentAppProjection`), sehingga gate itu akan memblokir **semua** deploy/SSL di agent. Gate `cli/ssl.php` yang ada hanya berjalan di control plane (antrean SSL), bukan di agent.

### 7.15 Halaman `/volumes` & `/apps` Sadar-Server

`/apps` menampilkan kolom Server (nama server agent tanpa badge `agent`; `lokal (legacy)` untuk host ini) + filter `?server=<id>`; pilihan filter hanya dari `ServerAccess::visibleServers()`. Grant server tidak memperluas baris app (tetap `AppAccess::visible()`). `/volumes` menampilkan baris dari setiap server yang boleh dilihat + kolom Server; volume agent dibaca per server sehingga volume yatim ikut tampil; `orphaned` diputuskan control plane dari `apps.json` server itu. Non-admin tidak menghubungi server agent tanpa app terlihat; admin selalu menghubungi semua server agent. Server tak terjangkau ⇒ pesan per server, halaman tetap tampil.

**Purge volume** admin-only; volume server agent ditolak **sebelum efek samping** (tidak ada salah atribusi); `purge_orphans` hanya Engine host lokal dan melaporkan yatim agent eksplisit. Baris agent `can_purge=false` dan `—` untuk driver/mountpoint/dibuat; kolom ukuran diisi dari Engine **server itu**. **Kontrak keamanan**: id server tak dikenal ≡ bukan milik user ⇒ **404** dengan respons sama, **tanpa** panggilan agent dan **tanpa** fallback lokal.

### 7.16 Branding — Nama & Logo Dashboard (tab Branding halaman Config)

Admin dapat mengganti nama brand (default `Rames`) dan logo (default `/logo-small.png`) tanpa mengubah kode. Nama: wajib setelah trim, 1–32 karakter, tanpa karakter kontrol. Logo: **PNG/JPEG/WebP**, maks 512 KiB, dimensi ≤4096 px; **SVG & GIF ditolak** (vektor XSS); jenis diverifikasi dari isi (`getimagesize`), bukan nama/MIME klien; unggahan opsional. Endpoint mutasi **admin-only ⇒ 404**, CSRF, selalu PRG + flash. `GET /branding/logo` publik **path eksak** (dibutuhkan login), sumber berkas hanya yang ditunjuk store, `nosniff` + ETag/304. Store `branding` (`branding_settings`); berkas logo di volume `rames` sehingga bertahan saat recreate, tetapi **tidak** ikut snapshot DB (§8i) — backup host/volume diperlukan. Helper `brand_name()`/`brand_logo_url()`/`brand_logo_is_custom()` fail-safe tanpa cache statik.

### 7.17 Tema Tampilan (mode gelap)

Mode `light`, `dark`, `system` (default `system`); nilai ter-resolve (`light|dark`) masuk `data-bs-theme`, `data-theme-mode` hanya untuk ikon. Disimpan **hanya** di `localStorage['rames.theme']` — **bukan** akun/server; tidak ada route/field/migrasi; preferensi per browser dan hilang bila data situs dibersihkan. Dua kontrol sinkron (tombol siklus di footer sidebar & radio di `/profile`), tab lain disinkronkan lewat event `storage`. **Anti-flash**: partial `theme-boot.php` di `<head>` sebelum stylesheet; `theme.js` menangani siklus, `matchMedia`, dan perubahan sistem.

### 7.18 Rekam Error (Error Log self-hosted)

Merekam error yang **tidak tertangani** di sisi user sebagai bahan bug fix, sepenuhnya self-hosted: tanpa SaaS, tanpa telemetri keluar, tanpa dependency baru. Tiga sumber: (a) error JS browser (`window.onerror`, `unhandledrejection`) dari `public/js/error-report.js` → `POST /api/errors`; (b) exception server 5xx dari `app/exception/Handler.php` → reporter server; (c) **fatal error PHP** (`E_ERROR`/OOM/parse/compile) lewat shutdown function `FatalErrorReporter` (bootstrap) → reporter server — karena fatal error tidak melewati `Handler` dan sebelumnya menyebabkan worker mati/Nginx 502 tanpa jejak di Error Log. Error yang sudah ditangani (validasi 4xx, flash, 419, `BusinessException`) **tidak** direkam; halaman login tidak memuat reporter (hanya user login); mode `agent` tidak mencatat.

**Pengelompokan & retensi.** Event dikelompokkan per **fingerprint** (normalisasi pesan + frame aplikasi teratas, fallback route) agar satu bug tidak menjadi ribuan baris. Grup menyimpan `status` (`open|resolved|ignored`), jumlah kejadian, sampel terbatas, waktu pertama/terakhir, route, status HTTP, app/server/user, dan jejak penyelesaian. Event baru pada grup `resolved` membuka kembali grup; grup `ignored` tetap diabaikan. Plafon: **20 sampel event/grup**, **5.000 event total**, retensi **30 hari** (dapat dikonfigurasi), prune oportunistik maksimal sekali per jam.

**Akses & privasi.** Halaman `/errors`, detail, API baca, ubah status, dan hapus **admin-only**; non-admin menerima **404** (bukan 403) dan badge nav hanya dihitung untuk admin. Laporan klien wajib login + CSRF (tanpa pengecualian middleware), body ≤16 KiB, kuota 20 laporan/menit/user. Sebelum disimpan, pesan/stack/context diredaksi: header otorisasi/cookie, blok kunci privat, URL ber-userinfo, pasangan kunci sensitif, dan pola token. Yang **tidak pernah** disimpan: IP, cookie, body request, nilai environment, atau `_token`; `app_id` hanya dipertahankan bila user berhak melihat app tersebut; user-agent dipotong 512 byte. Log mentah webman (`runtime/logs/webman.log`) tetap ditulis apa adanya oleh handler lama — redaksi hanya berlaku untuk salinan yang masuk DB.

**Control plane & fase 2.** Fitur berjalan di dashboard (control plane); server agent belum mengirim error-nya ke control plane. Belum ada tombol "Laporkan masalah" manual, notifikasi email/webhook, maupun uji HTTP hidup/JS browser di CI. Rincian alur dan batasan: §5.43, §8.

### 7.19 API Eksternal & Dokumentasi OpenAPI

API mesin untuk otomatisasi (CI/CD, tooling internal) di samping UI dashboard. Autentikasinya **API key per user** — bukan sesi/cookie, bukan token CSRF, dan **tidak ada token di env**. Setiap user login membuat/mencabut key-nya sendiri di halaman **Profil** (card *API key*); key **tidak punya hak sendiri** dan bertindak sebagai user pemiliknya, sehingga pemeriksaan hak app (`AppAccess`) dan gerbang kredit (`BillingGate`) berjalan sama seperti aksi user itu di UI. **Satu key aktif per user**: generate ulang menimpa hash lama (key lama langsung tidak berlaku), revoke mematikan API untuk user itu. Plaintext (`rmk_…`) hanya ditampilkan **sekali** saat dibuat (session sekali-tampil, pola kode pemulihan 2FA); store hanya menyimpan **SHA-256** + prefix tampilan + `created_at`/`last_used_at` (dicatat maksimal 1×/menit). Key tidak dikenal/format salah/sudah dicabut/user dihapus ⇒ **401 tanpa detail** (body identik, tanpa oracle). Tidak ada masa berlaku otomatis; pencabutan manual.

**Cakupan.** `POST /api/v1/apps/{slug}/build` — build ulang app berdasarkan **nama app (slug)** dengan perilaku identik tombol **Rebuild** dashboard (`docker compose build` + recreate, **tanpa** `git pull`; app impor ditolak; **app legacy scope `local` ditolak `422 build_rejected`** dengan pesan kebijakan §7.14a; app `deploying` ditolak 409). Respons **202** berarti worker detached sudah di-spawn (bukan build selesai); `GET /api/v1/apps/{slug}` menyajikan status untuk polling. Slug dinormalkan seperti form create (trim + lowercase, `[a-z0-9-]`, ≤63). Nama yang dipakai >1 app yang terlihat aktor (multi-server) ⇒ **409** (tidak ditebak). App tak ada **atau** tak boleh diakses ⇒ **404** yang identik. Payload app adalah **allowlist** (tanpa `env`, kunci repo/agent, kredensial).

**Domain app (custom domain, domain tambahan, status).** Aksi **tulis** domain pada app legacy scope `local` ditolak `422 validation_failed` dengan pesan kebijakan (service domain melaporkan `reason=placement_forbidden`) — pembacaan status tetap tersedia. `GET /api/v1/apps/{slug}/domains` (ability `view`) mengembalikan subdomain efektif, `custom_domain` utama, dan setiap `custom_domains[]` (alias) beserta status SSL per slot (`status`/`stage`/`message`/`expires_at`/`error_summary`) + `served` (app tanpa host port tidak dilayani Nginx). Mutasi memakai ability **`domain`** (operator+): `PUT /domain` (set/ganti domain utama, body `{"domain":...}`), `DELETE /domain` (hapus, idempoten), `POST /domains` (tambah alias, `target_host_port` opsional ⇒ `0` = primary service, maks 20), `PATCH /domains/{domain}` (ubah target proxy alias), `DELETE /domains/{domain}` (hapus satu alias), dan **`POST /domains/{domain}/ssl`** (ability `ssl`, ajukan aktivasi sertifikat Let's Encrypt untuk domain tertentu — masuk antrean global `ssl_jobs`, respons **202** `pending`; slot yang sudah `active`/`pending` ⇒ **200** `already:true` tanpa job baru; domain bukan milik app ⇒ **404 `domain_not_found`**; antrean gagal ⇒ **503 `ssl_queue_failed`**). Worker `cli/ssl.php` yang menulis config Nginx (blok ACME/443) + reload Nginx di server pemilik app + menjalankan certbot. Seluruh validasi, revoke sertifikat lama, penulisan config Nginx di server pemilik app, dan reload dijalankan **satu sumber** `AppDomainService` — controller dashboard (`DomainSettingsController`) & API hanya menerjemahkan hasil. Validasi gagal ⇒ **422 `validation_failed`** (tanpa efek samping); alias tak dikenal ⇒ **404 `alias_not_found`**; app tak ada / tak berhak ⇒ **404 `not_found`**. Kegagalan tulis/reload Nginx atau revoke **tidak** membatalkan data: respons tetap **200** dengan `applied:false`/`reloaded:false`/`warnings[]` (recovery: Rebuild). Respons sukses memuat `changed`/`applied`/`reloaded` sehingga klien tahu apakah tulis config & reload Nginx sudah dijalankan di proses API.

**Dokumentasi.** Panduan implementasi untuk aplikasi lain (manusia/AI) ada di [`docs/API.md`](./API.md) — turunan dari kontrak yang sama, memuat tabel `reason`, resep alur kerja, dan checklist integrasi. Halaman `/api-docs` + dokumen `GET /api-docs/openapi.json` dirender dari satu sumber `OpenApiSpec::build()` (OpenAPI 3.1) — daftar endpoint di `docs/API.md` **wajib** disamakan setiap kali `OpenApiSpec` berubah. Keduanya **wajib login** dashboard dan berada **di luar** prefix `/api/v1/**`; halaman mengarahkan user membuat key di `/profile`. Konten dipisah menjadi dua **tab** (`?tab=endpoint` default, `?tab=mcp`) supaya daftar endpoint dan panduan MCP tidak bercampur; kartu endpoint di dalam tab Endpoint bersifat **accordion** (default tertutup). Endpoint `/api/v1/**` tidak pernah menyentuh sesi sehingga `AuthMiddleware`/`CsrfMiddleware` melewati prefix itu — satu-satunya penjaga permukaan API adalah `ApiAuthMiddleware` (global, dipasang setelah Auth).

**MCP (Model Context Protocol).** Endpoint status app & build di atas juga tersedia sebagai *tool* MCP lewat server stdio di `tools/mcp/rames_mcp.py` (Python ≥3.9, pustaka standar saja — tanpa dependency baru): `rames_app_status` (`GET /api/v1/apps/{slug}`) dan `rames_build_app` (`POST /api/v1/apps/{slug}/build`). Server memakai **API key per user** yang sama (`RAMES_API_KEY`) dan bertindak sebagai pemilik key; tidak ada kredensial lain. Konfigurasi & salinan siap-tempel untuk VS Code/Claude Desktop ditampilkan di halaman `/api-docs` (bagian **MCP**) yang dirender dari extension `x-rames-mcp` pada `OpenApiSpec` — satu sumber, tidak diduplikasi di view.

**Belum ada (fase berikut).** Banyak key bernama per user (per integrasi) & scope ability, masa berlaku otomatis, rate limiting, audit log pemakaian key, endpoint create/rollback/stop & aktivasi SSL lewat API, dan pemilihan server pada resolusi slug (multi-server dengan nama sama). Rincian teknis: `docs/ARCHITECTURE/05-10-fitur-lain.md` §5.45 & `04-02-middleware.md`.

## 8. Reverse Proxy / Subdomain Routing

### 8.1 Domain dasar

Satu domain dasar per server (`servers.domain`). App memakai `{label}.{domain server}`; server `local` memakai `APP_DOMAIN` bila `servers.domain` kosong. DNS wildcard/record subdomain wajib mengarah ke server yang tepat. Setelah app pindah server, record `subdomain` berisi FQDN turunan server **sumber** dinormalkan menjadi label agar domain efektif mengikuti server tujuan; domain lama dilayani sebagai redirect 301 (Domain Parkir di server sumber) selama DNS-nya masih mengarah ke server sumber (§8m.19). **Sertifikat SSL host-local**: worker yang menulis vhost menonaktifkan slot `active` yang sertifikatnya tidak ada di host itu (`SslStateGuard`) supaya `nginx -t`/reload tidak gagal global — status di control plane bisa tertinggal `active` sampai diterbitkan ulang.

### 8.2 Template Nginx config

Satu app = satu berkas config di direktori host ter-mount; dashboard menulis atomik, host me-reload. **Serve block** (HTTP 80 & HTTPS 443) memuat header proxy (`Host`, `X-Real-IP`, `X-Forwarded-For`, `X-Forwarded-Proto`) dan penerusan WebSocket (`Upgrade`/`Connection`, `proxy_http_version 1.1`). **Redirect block** (subdomain → custom domain) dan blok ACME tidak memuat WebSocket. `location /.well-known/acme-challenge/` selalu dirender di blok 80 (termasuk blok redirect) untuk renewal. `listen 443 ssl` + redirect 80→HTTPS dirender bila SSL aktif; path cert per domain. Target `proxy_pass` = `127.0.0.1:{host_port primary}`. Bila app punya `nginx_upload_limit_mb > 0`, **serve block** (HTTP 80 & HTTPS 443, termasuk serve block domain tambahan/alias) memuat `client_max_body_size <n>m;` tepat setelah `server_name`; **redirect block**, blok 80→HTTPS, dan blok ACME **tidak** memuatnya (§8.2b).

### 8.2a Rute proxy tambahan per app

- `nginx_routes` = maks 20 rute **terstruktur** `{path, target}`; **DILARANG** snippet Nginx mentah (`include`/`server`/`listen`/`server_name` dari user).
- Validasi path: absolut, karakter terbatas, ≤200, bukan `/`, bukan `/.well-known`, tanpa duplikat, tanpa segmen `..`. Target: `http(s)://host[:port][/path]`, tanpa userinfo/query/fragment/`..`. Pesan error menyebut `Baris N:`.
- Dirender sebagai `location ^~ {path}` **setelah** `location /`, hanya di serve block (80 & 443), dan ikut setiap regenerasi (deploy/rebuild/rollback/SSL). Ability `routes` = operator+ ⇒ 404. App tanpa host port ditolak lebih dulu.
- **Semantik blok = mount subpath** (bukan pass-through path penuh): `proxy_pass {target}/` **melepas** prefix `path`, `proxy_redirect` (dua aturan: Location relatif `~^{target-path}(.*)$` **dan** Location absolut ke origin upstream `~^https?://{host}[:port]{target-path}(.*)$`) mengembalikan URL upstream ke prefix, `proxy_set_header X-Forwarded-Prefix {prefix}` memberi tahu upstream prefix-nya, `rewrite ^{prefix}/(.+)/$ $1 permanent` menormalkan garis miring akhir, `proxy_http_version 1.1` + `Upgrade $http_upgrade` + `Connection "upgrade"` meneruskan WebSocket, dan `proxy_connect/send/read_timeout 60s`. Contoh: `/dashboard/ http://localhost:30018` ⇒ `/dashboard/app.js` diteruskan sebagai `/app.js` dengan `X-Forwarded-Prefix: /dashboard`, dan `Location: /login` dari upstream ditulis ulang jadi `Location: /dashboard/login`. Alasan: tanpa ini aset & link absolut upstream (yang mengasumsikan dirinya di root `/`) keluar dari rute dan menunjuk ke app utama. **Perubahan perilaku**: rute lama yang dulu menerima path penuh kini menerima path tanpa prefix — upstream yang memang butuh prefix harus membacanya dari `X-Forwarded-Prefix`.
- **`Connection "upgrade"` literal, bukan `map`**: blok rute memakai pasangan `proxy_http_version 1.1` + `Upgrade $http_upgrade` + `Connection "upgrade"` yang sama dengan `location /` app. **DILARANG** merender `map $http_upgrade` dari berkas config app: setiap `map` mendaftarkan variabel baru di konteks `http`, dan pada host dengan config padat `nginx -t` gagal (`could not build variables_hash, you should increase variables_hash_bucket_size`) sehingga simpan rute di-rollback dan reload SELURUH host terblokir. Bila instalasi butuh varian `$connection_upgrade`, map-nya didefinisikan **sekali** di `nginx.conf` host — di luar kendali dashboard.
- **Transaksi Simpan & Terapkan + rollback**: snapshot rute lama → simpan → tulis config → `nginx -t` + reload. Gagal ⇒ pulihkan rute + config lama; host tidak di-reload. `applyRoutes()` tidak pernah melempar; konsumen **wajib** menampilkan `error`, bukan hanya `rolled_back`.
- **GOTCHA**: hostname target harus resolvable dari host Nginx; jangan menghapus blok ACME; guard hanya mencakup jalur rute (domain/SSL menulis config langsung); belum ada lock per-app (lost update mungkin); crash antara persist & reload dapat meninggalkan state/config tidak sinkron.

### 8.2b Batas unggah Nginx per app

- **Field**: `nginx_upload_limit_mb` (int) di dokumen app; rentang **0..10240** MB (`NginxUploadLimit::MAX_MB`). `0`/absen/`null` = **tidak ada direktif** → ikut default host (perilaku lama). Tanpa direktif, Nginx host memakai default **1 MB**, sehingga unggahan dari UI app (Chevereto, Ghost, dsb.) dibalas **413 sebelum** request mencapai container app — log app bersih (GOTCHA DETAILS "Unggahan dari dalam app dibalas 413").
- **Render**: `NginxConfigGenerator::render(int $hostPort, array $servers, array $routes = [], int $uploadLimitMb = 0)` menulis satu baris `client_max_body_size <n>m;` tepat setelah `server_name` **hanya di serve block** (HTTP 80 & HTTPS 443, termasuk serve block domain utama/alias). Redirect block (subdomain → custom domain), blok 80→HTTPS, dan blok ACME **tidak** memuat direktif (tidak mem-proxy ke app). Nilai `0` menghasilkan output **identik** dengan sebelum fitur ini. `LocalDeployer::renderNginxConfig()` meneruskan `NginxUploadLimit::fromApp($app)` (toleran data rusak → `0`).
- **Validasi**: `NginxUploadLimit::parse()` fail-fast — hanya digit (trim di pinggir), tolak negatif/pecahan/non-numerik/`> MAX_MB` (`InvalidArgumentException` berbahasa Indonesia); `directive()` mengembalikan `''` untuk `≤ 0` dan menolak nilai `> MAX_MB` (defence-in-depth; jalur produksi sudah dibatasi `parse()`/`fromApp()`). **DILARANG** menerima sintaks Nginx mentah dari user — user hanya mengirim angka.
- **Endpoint & otorisasi**: `POST /apps/{id}/upload-limit` (body `upload_limit_mb`, CSRF) — ability **`domain`** = operator+ (app tak berhak & app tak dikenal ⇒ **404**), app **tanpa host port** ditolak lebih dulu sebelum efek samping. Controller `DomainSettingsController::saveUploadLimit()` hanya mediator (flash + redirect `/apps/{id}`); orkestrasi di guard.
- **Transaksi + rollback**: `NginxConfigGuard::applyUploadLimit($appId, $limitMb)` mengikuti pola `applyRoutes()` — snapshot keberadaan field (sentinel `ABSENT` bila semula tidak ada) → simpan → tulis ulang config app → `nginx -t` + reload host; gagal ⇒ pulihkan state **dan** config lama (field yang semula absen dihapus lagi, bukan ditulis `0`). Tidak pernah melempar; selalu `{ok, reloaded, rolled_back, error}`. Nilai `0` tetap disimpan **eksplisit** agar dokumen app mencerminkan pilihan user.
- **UI**: kartu **Batas Unggah Nginx** di tab **Sumber Daya** (`app/view/app/partials/detail-upload-limit-card.php`), form hanya bila `$canDomain && $hasHostPort`; nilai 0/absen ditampilkan "mengikuti default host".
- **Agent**: `nginx_upload_limit_mb` termasuk **metadata** `AgentAppProjection::METADATA` (control plane menang), jadi vhost app agent memakai batas yang sama setelah agent memakai versi yang memahaminya — **agent lama mengabaikan** field ini sampai diperbarui (unggahan tetap terpotong default host di server itu).
- **GOTCHA — pewarisan direktif host.** Direktif `client_max_body_size` ditulis di **server block** vhost app, sehingga **mengalahkan** nilai `client_max_body_size` di konteks `http { … }` host (direktif Nginx diwarisi `http → server → location`, level yang lebih spesifik menang — bukan nilai terkecil). Yang tetap bisa memotong hanya direktif di level `location` yang lebih spesifik (mis. `location /upload` di config host di luar kendali dashboard). Nilai app juga harus **≥** batas unggah PHP aplikasi (mis. template Chevereto `512M`); periksa config efektif dengan `nginx -T` bila unggahan tetap `413`.
- **Test**: `tests/NginxUploadLimitTest.php`, `tests/NginxConfigGeneratorTest.php`, `tests/NginxConfigGuardTest.php`, `tests/AppDomainUploadLimitViewTest.php`, `tests/LocalDeployerAliasNginxTest.php`.

### 8.3 Mekanisme reload

Watcher host (systemd + `inotifywait`) memantau direktori config: `nginx -t && nginx -s reload`. Config invalid **memblokir reload seluruh host**; karena itu penulisan harus atomik dan alur transaksional wajib rollback. Watcher berjalan dengan sudoers terbatas untuk reload, bukan root penuh.

### 8.4 Reload dari dashboard (via Docker socket) — pelengkap/fallback watcher

Dashboard dapat memicu reload lewat helper yang memakai Docker socket di network namespace host (bukan `docker exec` ke container Nginx). Ini pelengkap watcher; dashboard tetap tidak mengeksekusi shell host.

## 8a. SSL Otomatis (Let's Encrypt)

Certbot dijalankan di **dashboard/agent** (root) oleh worker; dashboard tetap satu-satunya penulis config Nginx (blok 443 dirender sendiri). Status per slot: `disabled|pending|active|failed`. Slot SSL: **`ssl`** (subdomain), **`custom_ssl`** (domain utama), **`alias:<domain>`** (domain tambahan) — SSL diterbitkan **per domain**, bukan SAN. Bila `custom_domain` ada, app tampil sebagai baris **domain utama** (serve, slot `custom_ssl`), baris **subdomain** (redirect, slot `ssl`), dan **satu baris untuk setiap domain tambahan** (serve, slot `alias:<domain>`) — total **N baris** = 1 + jumlah alias + 1 (SPECS §8b). Challenge `http` (webroot HTTP-01, default) atau `dns-cloudflare`; `SSL_CA_SERVER=staging` untuk uji. Sukses ⇒ `active` + expiry + regenerate + reload; gagal ⇒ `failed` + pesan `Detail:` certbot (bukan hanya ringkasan stderr), app tetap HTTP. Renewal `certbot renew` 2×/hari via systemd timer host, reload hanya bila sertifikat benar-benar diperbarui.

**Antrean aktivasi (satu job pada satu waktu).** Permintaan SSL (app & domain parkir) tidak dijalankan langsung: ia masuk antrean global (tabel `ssl_jobs`) yang dieksekusi **satu per satu** lintas domain — sebab certbot memakai lock global dan Let's Encrypt punya rate limit. Permintaan ganda untuk domain/slot yang sama tidak menduplikasi job; baris domain menampilkan posisi antrean ("antrean #N dari M") selama status `pending`. Galat **transien** (lock, timeout, jaringan, 5xx) diulang otomatis maksimal 3 percobaan dengan jeda 30 dtk lalu 120 dtk; galat permanen (rate limit, `Invalid response`, DNS/NXDOMAIN, webroot, `ADMIN_EMAIL` belum diisi) langsung `failed` + pesan certbot. Antrean dijalankan proses timer **dashboard-only** — deploy pertama yang memuat proses baru ini membutuhkan **restart** dashboard, bukan reload. Riwayat job `done`/`failed` disimpan 7 hari.

**Prasyarat**: DNS mengarah ke server; port 80 & 443 terbuka **untuk semua sumber** (validasi HTTP-01 dari IP acak); `ADMIN_EMAIL` wajib di **setiap** server yang menerbitkan; `LETSENCRYPT_PATH` ter-mount; watcher Nginx aktif. Domain non-publik (`.local`, IP) tidak bisa di-SSL; app tanpa port terpublish tidak muncul di daftar domain. UI `/domains` memakai AJAX (`GET /api/domains/status`, `POST /api/ssl/{id}/enable`) + polling hanya saat ada `pending`, dijeda saat tab tidak terlihat; fallback form POST tetap ada. Ringkasan galat ≤80 karakter; teks penuh di modal Log (`textContent`). Webroot tak traversable ditolak sebelum certbot (hemat rate limit). **Vhost ditulis ulang & Nginx di-reload sebelum certbot** (blok `/.well-known/acme-challenge/` wajib dimuat dari webroot yang dipakai sekarang; reload gagal ⇒ penerbitan dibatalkan, bukan best-effort seperti `nginx_write`; app tanpa host port ⇒ peringatan, vhost tidak ditulis ulang, certbot tetap jalan), webroot **wajib terlihat di HOST** (preflight probe `docker run … echo PRESENT/MISSING` sebelum certbot), dan kegagalan `404` diberi hint tindakan (Deploy Ulang/`nginx_write`, pastikan webroot terlihat di host, `curl` kode status direktori challenge: `403` = `root` salah, `404` = `root` tidak ada).

## 8b. Custom Domain per App

**Dua lapis: domain utama + domain tambahan.** `custom_domain` (FQDN publik) tetap **domain utama** — subdomain bawaan **redirect 301** ke sana. Field baru **`custom_domains[]`** = daftar **domain tambahan/alias**, maks **20** entri (batas `AppDomains::MAX_ALIASES`), bentuk `{domain, target_host_port, ssl_status, ssl_stage, ssl_message, ssl_error, ssl_expires_at, created_at}`. Domain utama **dan setiap alias** melayani app **langsung** (serve block, **tanpa** redirect) — app merutekan tenant/site sendiri dari header `Host`. Alias mem-proxy ke **host port primary** app (default), atau ke **host port lain milik app yang sama** bila user memilihnya (**`target_host_port`** — mis. app multi-service: `app.example.org` → web, `api.example.org` → service API; `0`/kosong = primary service). Pilihan hanya boleh host port yang dipublikasikan app (`AppPorts::findHostPort()`); pilihan yang kemudian tidak lagi dipublikasikan (port dihapus/diubah) **jatuh kembali ke primary** saat config dirender — bukan `proxy_pass` ke port mati. Alias boleh ada tanpa domain utama (subdomain lalu tetap serve). Field: `custom_domain` + `custom_ssl_status/stage/message/error/expires_at`; status SSL alias tinggal di entrinya masing-masing (slot `alias:<domain>`), slot subdomain (`ssl_*`) tetap terpisah — **SSL per domain, bukan SAN**.

**Route & otorisasi.** `POST /apps/{id}/domains` (field `domain` + `target_host_port` opsional) menambah alias, `POST /apps/{id}/domains/target` (field `domain` + `target_host_port`, kosong = primary) mengubah tujuan proxy alias yang sudah ada, `POST /apps/{id}/domains/remove` (field `domain`) menghapusnya; ketiganya ability `domain` (tanpa hak ⇒ **404**) dan app tanpa host port ditolak lebih dulu. Tambah: FQDN valid (**publik** secara default; domain **non-publik** `.local`/`.test`/`.internal`/`.lan`/`.home`/`.example`/`.invalid`/`.localhost` hanya bila `ALLOW_LOCAL_DOMAINS=true` — opsi development, lihat §7.3), bukan subdomain/domain utama app itu sendiri, tidak duplikat, batas 20 belum tercapai (`AppDomains::assertAliasAddable()`), target host port (bila diisi) wajib dipublikasikan app (`AppDomains::assertAliasTargetPort()` — pesan menyebut daftar port yang tersedia), lalu **unik per server** terhadap subdomain efektif + `custom_domain` + **semua alias app lain** (termasuk bentrok dua arah dengan domain parkir). Hapus alias ⇒ revoke sertifikat **best-effort di server pemilik app** (`AppSslRevoker`; gagal revoke = peringatan, domain tetap dihapus) → config Nginx ditulis ulang + reload. `setDomain()` menolak domain yang sudah menjadi alias app itu sendiri (pesan: hapus dulu dari daftar domain tambahan) — lihat GOTCHA di ARCHITECTURE §5.6. Tambah/hapus alias memakai hint DNS yang sama (`DomainSettingsController::domainDnsHint()` — paragraf **Kewajiban UI** di bawah).

**Perilaku lama tetap.** Set/ganti `custom_domain` memvalidasi FQDN publik, bukan subdomain app itu sendiri, **unik per server** (termasuk subdomain/custom/parked), me-revoke cert lama best-effort; app lama tanpa field aman. Target redirect memakai `https` hanya bila SSL custom sudah `active`; sebelum itu `http`. Blok ACME dirender di setiap server block (termasuk redirect) sebelum `return 301`.

**Kewajiban UI — sebut target DNS (insiden nyata).** Setelah custom domain disimpan (dan sebelum SSL aktif), UI **wajib** menyebut **alamat publik server tempat app bernaung**, bukan sekadar "arahkan ke server": flash `setDomain()` berbunyi `<A|AAAA> record <domain> ke <alamat> (server <label>)`, dan tab Domain & SSL menampilkan alert/teks bantuan dengan alamat yang sama. Sumber tunggal: `ServerAddress::forApp()` (`app/library/Deploy/ServerAddress.php`) — urutan field registry `address` → `public_ip` → `ip`, lalu host `ServerResolver::baseUrl()`; `''` bila tak bisa dipastikan. Semua kandidat wajib **publik** (IP privat/loopback/link-local/reserved serta hostname `.local`/`.internal`/`.lan` ditolak); hostname publik dikembalikan **apa adanya** (alamat tidak harus IPv4). **DILARANG resolusi DNS di jalur render**: `gethostbyname()` pada `GET /apps/{id}` terukur ±4061 ms di instalasi tanpa `base_url` dan memblokir worker Webman persistent untuk **semua** request (termasuk viewer) — karena itu fallback A record subdomain app **dihapus**; alamat tak diketahui ⇒ arahan generik, bukan tebakan. Jenis record mengikuti `ServerAddress::recordType()` (`AAAA` untuk IPv6 termasuk `[2001:db8::1]`, `A` untuk IPv4/hostname); alamat tak diketahui ⇒ teks generik `A/AAAA`. **Batas**: token/PEM/`base_url` utuh/hostname internal **tidak pernah** ditampilkan (GOTCHA no. 25); `InfoController::detail()` hanya menghitung/mengirim `serverAddress` bila `app_can('domain', $app)` sehingga viewer menerima `''` (tanpa IP di HTML); alert target DNS tidak dirender bila SSL custom sudah `active`; label server disamakan — server **lokal** selalu `lokal`, agent `name` → fallback `id`. Field alamat server (`address`/`public_ip`/`ip`) **belum diekspos di UI `/servers`** (jalur masa depan); hari ini alamat biasanya berasal dari `base_url` server agent. Alasan: domain diarahkan ke IP server **dashboard** padahal app berjalan di server **agent** membuat Let's Encrypt HTTP-01 selalu `404` (lihat GOTCHA no. 28). Dikunci `tests/ServerAddressTest.php` + `tests/AppControllerServerAddressFlashTest.php`.

## 8c. Log Viewer Real-time per Container

Panel log di detail app: pilih container (dari `containers[]`), mode tail (default 200 baris) dan follow/auto-refresh. Implementasi saat ini polling `docker logs --tail/--since` (Engine API) dari endpoint auth; bisa dilihat sejak role **viewer**. Ada batas baris tampil + tombol clear (hanya buffer UI). **Belum ada** streaming SSE + buffer historis (§12).

## 8d. Monitoring Resource Container & Total VM

Halaman global `/monitor`: **kartu statistik host untuk server control plane dan tiap server agent** (CPU + load, memori, storage server, agregat container, uptime) + tabel container per **server**. Host dibaca dari `/proc` (`stat`, `meminfo`, `loadavg`, `uptime`, `cpuinfo`), storage `statvfs` pada `DISK_PATH`, dan total volume terpakai; nilai tak terbaca = **N/A**, bukan error. Container: `State`, `StartedAt`, `RestartCount`, health; CPU% dan memori (dikurangi page cache), pids; idle = 0%, data tak ada = N/A; stats diambil paralel. Data **tidak persisten**; kartu host server ini dipoll hanya selama halaman terbuka (dijeda saat tab tidak terlihat), sedangkan kartu host server agent & tabel per server diperbarui saat halaman dibuka/di-Refresh (agent tidak dipoll berkala agar jaringan tidak dibanjiri).

**Hak akses**: admin melihat semua container termasuk eksternal; non-admin hanya container app yang boleh diakses. Angka host server agent **tidak dikirim** bila user tidak melihat satu pun app di server itu (fail-closed; server tak dihubungi). Satu server mati ⇒ entri offline + error tersanitasi, halaman tetap 200. Batasan: deteksi dini, bukan monitoring historis/alerting (§12).

### 8d.1 Metrik per-App di Tab Info (CPU, Memori, Storage)

Tab **Info** di detail app (`/apps/{id}`) menunjukkan pemakaian **satu app** — pelengkap halaman `/monitor` (§8d) yang bersudut pandang host/server:

- **Kartu CPU & Memori**: nilai terkini + grafik **rolling 5 menit** (maks 60 titik × 5 detik). Grafik dirakit **di browser** dari snapshot berkala; server tidak menyimpan histori sehingga tidak ada tabel metrik baru dan grafik hilang saat halaman ditutup (§12). Polling berhenti saat tab disembunyikan dan saat halaman ditinggalkan — tanpa permintaan latar belakang.
- **Kartu Storage**: total ukuran app = **volume project** + **writable layer container** milik compose project app. **Image bersama tidak dihitung**; menambahkannya membuat "ukuran app" menyesatkan karena satu image dipakai banyak app. Ukuran yang tidak bisa dihitung Engine (nilai negatif) dilaporkan `N/A` dan **tidak** dijumlahkan.
- **Nilai jujur**: CPU/memori yang memang tak terbaca (app tanpa container, seluruh container berhenti) = **N/A**, bukan `0%` yang menyesatkan; jumlah container (`containers`/`running`) tetap dilaporkan sebagai angka.
- **Hak akses**: ability `view` (Viewer ke atas) — membaca metrik tidak mengubah apa pun. App tak dikenal atau user tanpa hak ⇒ **404** (bukan 403), konsisten dengan seluruh detail app.
- **Multi-server**: app di server agent diukur **di server itu** (statistik container + ukuran disk server itu, dengan penyaringan per app); agent versi lama yang belum mendukung ukuran disk ⇒ storage "—" + keterangan, bukan galat. Server app hilang/rusak ⇒ tab tetap terbuka dengan data kosong + pesan generik (bukan 500).
- **Batas**: tanpa histori tersimpan/alerting (§12); ukuran storage diperbarui jauh lebih jarang daripada CPU/memori karena biaya membacanya mahal (detail teknis di dokumentasi arsitektur).

## 8e. Search / Filter / Pagination Daftar App

`/apps` menerima `?name=`, `?domain=` (substring case-insensitive pada domain efektif/custom), `?owner=` (persis; **hanya admin**, diabaikan untuk non-admin), digabung AND dengan `?scope=` dan `?server=`. Filter berbasis query string (bisa dibagikan, back bekerja); tab mempertahankan filter; `counts` tab ikut menyempit. Satu pintu pencocokan `AppFilter` (statik, tanpa I/O/otorisasi); pengaman daftar tetap `AppAccess::visible()`. **Belum ada**: pagination (`SITES_PER_PAGE` belum dipakai) dan filter status/`?q=` bebas.

## 8f. Rate Limiting & Proteksi Brute-Force Login

**Status: belum diterapkan di kode.** Ini kebutuhan keamanan yang mengikat sebelum dashboard diekspos ke internet publik. Desain: catat login gagal per **IP + username** (fallback per IP); setelah `LOGIN_MAX_ATTEMPTS` (default 5) dalam jendela waktu, tolak `/login` POST selama `LOGIN_LOCKOUT_MINUTES` (default 15) dengan pesan generik. Cek lockout **sebelum** verifikasi; catat hasil setelah verifikasi; penyimpanan tidak memuat password. Jangan mengklaim proteksi ini ada sampai implementasi + uji tersedia.

## 8g. Backup Otomatis Data & Config

Skema lama salinan `.bak` per berkas untuk data domain **tidak berlaku**: data domain di SQLite dengan transaksi atomik dan backup berkala sendiri (§8i). Config Nginx diamankan lewat uji + rollback transaksional (`nginx -t` dulu), bukan salinan `nginx-status/backups/`. Env `BACKUP_ENABLED`/`BACKUP_RETENTION`/`BACKUP_PATH` sudah tidak ada. Cache runtime JSON tetap memakai salinan `.bak` (`JsonStore`), tetapi cache bukan sumber kebenaran. Backup DB dashboard memakai `DB_BACKUP_*` (§8i), **terpisah** dari backup volume (`VOLUME_BACKUP_*`/`RESTIC_*`/`AWS_*`, §8h).

## 8h. Backup Volume Harian ke S3 (restic)

Tujuan: backup **volume Docker milik app** ke object storage eksternal secara harian dengan restic (inkremental, dedup, enkripsi, retensi native), termasuk restore dari UI. Terpisah dari backup DB dashboard (§8i).

### 8h.1 Dua strategi konsistensi (keputusan D1)

**Strategi A — logical dump** untuk volume container DB hidup: dump ke staging `runtime/backup/staging/...`, lalu restic; restore = import dump ke container DB hidup, bukan menimpa volume. Container DB mati / dump dimatikan ⇒ fallback snapshot. **Strategi B — filesystem snapshot** untuk volume non-DB: harian `stop → snapshot → start`, serial per app; `VolumeStateGuard::assertStopped()` menolak snapshot bila masih ada container running yang me-mount volume (**tidak ada jalur paksa**); start ulang dijamin `finally`; policy `skip` mematikan snapshot otomatis (manual tetap bisa). Restore snapshot menimpa isi volume dan container wajib berhenti.

### 8h.2 Cakupan

Hanya **named volume** berlabel project compose; bind mount & anonymous volume di luar cakupan. Volume yatim tetap di-backup sampai retensi habis, tetapi hanya admin yang melihat/memulihkannya. Volume dashboard (`rames`, label `rames.role=dashboard-db`) **dikecualikan** dari target backup/restore/schedule dan `/volumes` (§8i.7) — snapshot `stop` akan mematikan proses yang menjalankan backup.

### 8h.3 Alur run

1. Ambil `run.lock` (`flock`) — run harian vs manual tidak tumpang tindih.
2. Enumerasi volume berlabel → petakan project → app, tandai `orphaned`.
3. Iterasi **serial per app**: pilih strategi A/B; B selalu start ulang di `finally`.
4. Retensi `restic forget --prune` **per volume** (tag `volume:<nama>`), **sadar-mode** (§8h.10): `snapshot` ⇒ `--keep-daily`/`--keep-weekly` (tanpa monthly); `sync` ⇒ `--keep-last 1`.
5. Tulis laporan status + log; staging dump **dipertahankan** untuk unduhan `.sql` (endpoint agent `GET /backups/dump`) dan dipangkas lewat retensi `VOLUME_BACKUP_DUMP_KEEP`/`VOLUME_BACKUP_DUMP_MAX_AGE_DAYS` (`DumpStaging::pruneFromConfig()`); bila dump/restic gagal, hanya direktori dump run gagal yang dihapus.

Kegagalan satu volume tidak menghentikan volume lain; status `ok`/`partial`/`failed`.

### 8h.4 Restore (sadar-strategi)

Strategi dibaca dari tag snapshot; absen ⇒ deteksi container DB. Dump → restore ke direktori sementara → import ke DB hidup. Snapshot → container berhenti → `restic restore --delete --include /data` → start ulang (tanpa `docker volume rm`). Fail-fast: validasi nama volume, id snapshot, keberadaan snapshot, dan kepemilikan **sebelum** efek samping. Restore arsip volume terhapus ke volume **baru**: §8h.11.

### 8h.5 Otorisasi

`backup` = operator; `restore` = owner (destruktif). Satu pintu `AppAccess`/`BackupAccess`; penolakan **404**. Seleksi berkala (`POST /backups/schedule`) dan mode retensi (`POST /backups/mode`) = ability `backup` (owner/operator); volume yatim admin-only; viewer/stranger ⇒ **404**. Refresh status (`POST /backups/refresh`) = **admin global** (non-admin 404). Gerbang kredit **hanya saat menyalakan** seleksi, menilai aktor lalu penanggung biaya/owner (402 bila kurang); mematikan bebas; backfill otomatis tidak digerbang. Respons status disanitasi daftar-putih; baris volume disaring `BackupAccess::visible()`.

### 8h.6 Penjadwalan & helper container

**Satu-satunya clock** = timer host (`volume-backup.timer`, 02:30 ±delay) → `host/backup.sh` → `cli/backup.php run`; agent **tidak** memasang timer. Run terjadwal memproses volume lokal dan **fan-out** volume agent bertanda `scheduled` sebagai job `backup_run` ke server pemiliknya; exit code mengikuti hasil nyata per volume/server. restic dijalankan di **helper container** yang me-mount volume `:ro` (bukan dashboard), memakai image dashboard/override, dan menerima DNS eksplisit dari container dashboard (agar S3 resolve saat resolv.conf host rusak). `GET /api/backups/status` = cache + **satu** panggilan Engine read-only untuk status container live (timeout 5 dtk; gagal ⇒ cache); snapshot/backup terakhir tetap cache sampai run/refresh. Pekerjaan berat di-spawn detached.

### 8h.7 Prasyarat deploy (WAJIB)

Image dashboard memuat binary `restic`; service dashboard mempertahankan blok `dns:` di compose; kredensial S3/restic tersedia di server yang menjalankan backup (env server/berkas 0600), bukan di payload; panduan in-app `/backups/guide` admin-only (404) merender Markdown repo secara fail-safe; proses timer baru perlu **restart** worker (bukan reload) saat pertama dipasang.

### 8h.8 Aturan kredensial (DILARANG)

**DILARANG** menaruh kredensial di `RESTIC_REPOSITORY` (masuk argv/`ps`); kredensial `AWS_*` hanya lewat env-file sementara **0600**, passphrase restic hanya lewat `--password-file` (mount `:ro`). **DILARANG** menaruh kredensial di store app/SQLite, log, respons JSON, rekaman job, atau argv. **DILARANG** mengutip nilai env-file (`--env-file` tidak mengupas kutip; tulis `KEY=VALUE` mentah). **DILARANG** menaruh password DB di argv — kirim lewat stdin (baris pertama; tanpa newline). **DILARANG** menyediakan jalur paksa snapshot saat container hidup.

### 8h.9 Risiko & trade-off

Downtime singkat harian pada volume non-DB (stop→snapshot→start); mitigasi jadwal jam sepi, serial per app, timeout stop, start dijamin. Biaya/ukuran S3 dikendalikan retensi + lifecycle policy. Biaya backup dibebankan ke member pemilik app (tarif + floor), dihitung dari bytes snapshot tersimpan; registry bisa tertinggal satu run. Volume yatim tidak ditagih (diserap operator). Penghitungan snapshot live memakai timeout pendek agar S3 lambat tidak mengunci UI.

### 8h.10 Seleksi berkala & mode retensi per volume, status cache

Seleksi di store `backup` koleksi `volumes`; **default OFF (opt-in)**. Volume yang sudah punya snapshot di-backfill `scheduled=true` (idempotent; entri eksplisit tidak ditimpa). Menyalakan seleksi memanggil gerbang kredit (saldo owner) dan mengembalikan 402 bila kurang; seleksi tidak berubah. Tiap baris UI membawa `can_schedule`, `backup_gb` (termasuk floor), `backup_credits_month`. **GOTCHA**: app tanpa snapshot ⇒ `required = 0`, sehingga gerbang belum menghalangi; biaya mengikuti snapshot nyata — jangan andalkan gerbang sebagai jaminan saldo app baru. Run terjadwal murni membaca seleksi (tanpa panggilan Engine/restic tambahan); status cache + `container_state` live; `archived[]` admin-only.

**Mode retensi per volume.** Setiap entri seleksi (`volumes`, ter-scope `server_id`) juga menyimpan `mode` (`snapshot` default | `sync`); entri/kunci absen ⇒ `snapshot`, dan `setScheduled()`/`backfill()` **merge** entri sehingga mode tidak hilang saat toggle Berkala diubah. Retensi: `snapshot` ⇒ `--keep-daily` (`VOLUME_BACKUP_KEEP_DAILY`, default 7) + `--keep-weekly` (`VOLUME_BACKUP_KEEP_WEEKLY`, default 4), **tanpa** monthly; `sync` ⇒ `--keep-last 1`. **Konsekuensi `sync`**: hanya snapshot terbaru dipertahankan, jadi snapshot lama dipangkas **pada run berikutnya** (bukan saat mode diubah) dan berkas yang dihapus dari volume ikut hilang dari snapshot setelah prune — **ireversibel** untuk versi lama. Upload tetap inkremental/dedup: run berikutnya hanya meng-upload chunk baru/berubah, bukan seluruh volume. `VOLUME_BACKUP_KEEP_MONTHLY`/`deploy.volume_backup_keep_monthly` **dihapus** (tidak dibaca lagi); `DB_BACKUP_KEEP_MONTHLY` (§8i, backup DB dashboard) **tidak berubah**.

Endpoint mode: `POST /backups/mode` (dashboard-only, CSRF, ability `backup`; form `_token, volume, mode, server_id?`) ⇒ `{code:0,data:{volume,server_id,mode}}`; volume/mode tak sah ⇒ **422**, target tak dikenal/tak berhak ⇒ **404**; **tanpa gerbang kredit** (mengubah mode tidak menyalakan backup). Baris `GET /api/backups/status` dan `POST /backups/refresh` memuat `mode` **segar** (sejajar `scheduled`, tidak di cache `BackupCatalog`). Jalur agent: control plane mengirim `backup_mode` pada job `backup_run` (bukan rahasia); agent menormalkan absen/invalid ⇒ `snapshot` dan meneruskannya sebagai override `VolumeBackupService::run(['modes'=>[$volume=>$mode]])` (menang atas store).

### 8h.11 Riwayat volume ter-backup (arsip) & restore ke volume baru

Store `backup` koleksi `registry` menyimpan riwayat volume yang **pernah** di-backup (project, app, strategi, snapshot, bytes, timestamps). Dicatat tiap volume `ok`; backfill untuk volume lama yang sudah punya snapshot (idempotent). Arsip **admin-only** (404). Restore selalu ke **volume baru** (volume lama tidak disentuh); nama target divalidasi. Unduh `.sql` hanya untuk arsip strategi dump dan baru tersedia setelah snapshot id tercatat. Sinkronisasi/prune mengikuti isi repo restic; entri yang snapshot-nya habis dipangkas.

### 8h.12 Backup / Restore / Dump per Server

Volume hidup di server tempat app berjalan; repo restic & kredensial S3 milik **server itu**. Control plane tidak menjalankan restic untuk volume agent dan tidak mengirim kredensial di payload job/rekaman; konfigurasi repo backup volume per server didorong lewat endpoint konfigurasi agent (paragraf **Konfigurasi repo backup volume per server** di bawah). Alur: controller (otorisasi ability) → worker control plane → `BackupDispatcher` memilih server → job agent (`backup_run|restore|db_dump`) → worker di server itu. **Payload job hanya penanda** (`volume`, `snapshot`, `trigger`) + metadata app tanpa kredensial; tidak ada kredensial di payload/rekaman job/log/argv. `VolumeStateGuard` tetap berlaku di server itu; otorisasi tidak berubah; penolakan 404/422 tanpa efek samping. Penolakan lintas server (server tak dikenal/nonaktif/bukan agent, volume tak ditemukan, atau app terdaftar di server lain) ⇒ batal, **tanpa fallback**. Nama volume ada di >1 server ⇒ `server_id` wajib (tidak ditebak). **Kontrak UI `/backups`**: setiap baris volume membawa `server_id` ternormalisasi (`local` untuk baris lokal, id agent untuk baris agent) dan identitas server tampil sebagai label di baris baru di bawah nama volume (lokal maupun agent) — `local` untuk server lokal, nama server agent (`server_name`, fallback `server_id`) — dengan label yang sama di tabel Arsip sehingga nama volume sama lintas server dapat dibedakan; tab Volume aktif menyediakan filter client-side nama volume (`#backup-filter-volume`) dan nama server/`local` atau id server (`#backup-filter-server`), substring case-insensitive, kombinasi AND, tombol `#backup-filter-clear`, bertahan saat polling, dan empty state `Tidak ada volume yang cocok dengan filter.` (filter hanya memengaruhi tampilan); setiap aksi baris (Backup sekarang, Snapshot, Restore, Detail error, aksi tab Arsip) mengirim `server_id` baris yang diklik via `data-server-id`/hidden input, query snapshot membawa `server_id`, dan cache/peta UI memakai kunci komposit server+volume. Server yang melaporkan capabilities tanpa op data ⇒ 422 tanpa spawn; agent lama yang tak mengenal op ⇒ 501. Restore arsip volume agent didukung sebagai job `restore_archived` di server itu; membaca snapshot arsip/unduh `.sql` arsip volume agent dari control plane ⇒ **422** (pakai `GET /api/backups/snapshots?server_id=` atau job `db_dump`).

**Konfigurasi repo backup volume per server (dashboard).** Terpisah penuh dari repo migrasi global (§8m.15). Diatur di **form detail server** (hanya edit server agent; server lokal & create tidak menampilkan panel `#server-backup-restic-panel`; `POST /servers` yang menyertakan field `backup_restic_*` ditolak **422** agar config belum terverifikasi tidak tersimpan), field `backup_restic_repository`, `backup_restic_region`, `backup_restic_access_key_id`, `backup_restic_s3_access_key`, `backup_restic_passphrase` (nama field/HTML tanpa kata `secret`; secret tidak pernah dirender). Disimpan di dokumen server pada key `backup_restic` (merge/normalisasi `ServerBackupResticConfig`; field kosong = pertahankan nilai tersimpan; tanpa checkbox `clear`). Saat Simpan form server, bila field `backup_restic_*` dikirim **dan konfigurasi berubah** (field kosong yang mempertahankan nilai tersimpan = tidak berubah ⇒ tanpa panggilan agent), control plane **sebelum** menulis dokumen server mendorong konfigurasi ke agent lewat `POST /system/volume-restic-config` (token agent): agent menulis `secrets/agent-volume-restic.env` (0600) + `database/restic/password` (0600), langsung `restic init` idempoten + `probe`; bila gagal berkas agent di-rollback dan **simpan server dibatalkan** (fail-fast, galat di form; dokumen server tidak berubah). Sukses mencatat `synced_at`/`sync_error=''`. Endpoint migrasi tetap `POST /system/restic-config` & `/system/restic-repo`; backup volume memakai route khusus `POST /system/volume-restic-config` & `/system/volume-restic-repo` (agent +2 route; agen lama menjawab 404 ⇒ perbarui agen; field `kind` lama tetap diterima untuk kompatibilitas). `VolumeBackupResticConfig::effective()` memprioritaskan berkas `secrets/agent-volume-restic.env` atas env (`RESTIC_REPOSITORY`/`RESTIC_PASSWORD_FILE`/`AWS_*`); env lama tetap fallback. `VolumeBackupService`/`VolumeRestoreService` memakai config efektif itu (override eksplisit pemanggil tetap menang). `ServerBackupResticConfig::sync()` memanggil `AgentDeployer::applyVolumeBackupRepo()`; `AgentDeployer::volumeBackupRepoAction()` tersedia untuk status/init manual.

**Visibilitas & ukuran volume agent**: `/volumes` mengukur setiap baris di **server tempat volume itu hidup** — lokal lewat `GET /system/df` host ini, agent lewat endpoint read-only `GET /system/volume-usage` server itu (`{name, project, size, ref_count, size_human}`; ukuran tak terbaca = `size:-1`/`"N/A"`, tidak dijumlahkan) — dan hanya mengirim nama volume milik project yang boleh diakses user. `/backups` menyegarkan baris volume agent **best-effort dengan TTL** dari server itu (`GET /backups/volumes`) saat status dipolling, jadi volume app agent terlihat dan bisa di-backup/dijadwalkan **tanpa** menuntut admin menekan *Segarkan status*; penulisan cache jalur lokal (run/refresh) **mempertahankan** baris agent. Baris agent membawa `last_run_at`/`last_ok`/`last_message` dari status run server itu, dan kolom yang masih kosong diisi riwayat sukses `BackupRegistry` (kolom **Backup terakhir** tidak lagi "belum pernah" padahal snapshot ada).

### 8h.13 Op Tingkat Server & Versi Agen

Tujuh op agent yang tidak terikat app (mode `cli/deploy.php`, `argv[1]` = target): `template_pull` (tarik image di server itu; preflight gagal ⇒ tanpa `docker pull`; non-admin 404), `self_update` target `agent` (hanya `RAMES_MODE=agent`; preflight gagal ⇒ fail-closed; versi control plane terlalu tua ditolak di agen), `restore_archived` (restore volume arsip ke volume baru di server itu; payload wajib `snapshot` + `target_name`; `VolumeStateGuard` berlaku), dan empat op domain parkir `parked_nginx_write|parked_nginx_remove|parked_ssl_issue|parked_ssl_revoke` (target = id entri `pd_`+12 hex; payload metadata entri tanpa path/kredensial; §8j.12).

**Gerbang versi & kapabilitas** (`AgentVersionGate`): `GET /version` mengembalikan `agent_version`, `capabilities`, `min_control_plane_version`. Capabilities diutamakan atas string versi. Op yang tidak ada di capabilities ⇒ `unsupported` (suruh perbarui agen + Test connection). Agen di bawah versi minimum ⇒ semua op ditolak; `min_control_plane_version` lebih baru dari dashboard ⇒ ditolak (termasuk self-update agen). Pesan galat hanya nama + id server, tanpa token/base_url. **Self-update agen** (`POST /servers/{id}/agent-update`) admin-only (404); gerbang kompatibilitas dulu, lalu job; UI menampilkan versi/kompatibilitas + tombol Perbarui agen.

**Status update agen WAJIB terlihat di UI, bukan hanya di log server.** Setelah job `self_update` dibuat, halaman `/servers` memantau `GET /servers/{id}/agent-update/status?job&offset` (admin-only ⇒ 404; GET read-only tanpa CSRF) dan menampilkan tahap + pesan galat job — termasuk penolakan preflight di agen (mis. repo agen masih punya perubahan belum di-commit) yang sebelumnya hanya ada di `runtime/logs/deploy/agent.log` server agen. Respons 200 membawa `{job_id,status,stage,message,error,finished_at,log,offset,reason?}`; `status ∈ pending|running|done|error|unreachable`. **Klasifikasi wajib**: `unreachable` (200) **hanya** untuk galat transien — transport, HTTP 5xx agen, atau rekaman job hilang setelah agen di-recreate (`data.reason` ∈ `unreachable|server_error|not_found`) — supaya UI tetap menunggu; galat **deterministik** (token/PEM kosong, unauthorized, TLS gagal, `unsupported`, `bad_response`) dijawab **400 `{code:400,msg,reason}`** dan polling berhenti (tidak disamarkan sebagai restart). **Batas pemantauan**: polling 2 detik, maksimum 90 percobaan (±3 menit) dan 5 kegagalan jaringan berturut-turut, berhenti pada `done`/`error`/400/404; reload halaman membuang pemantauan (job tetap berjalan di agen). `done` hanya berarti job selesai, verifikasi versi baru tetap lewat Test connection.

**Unduh dump & terminal**: `GET /backups/dump` (agent) mengirim potongan `.sql` dengan header offset/EOF (mode chunk lama) dan mendukung `?stream=1` untuk respons berkas penuh streaming (`X-Rames-Stream: file`, `X-Rames-File`, `X-Rames-Size`, `X-Rames-Eof: true`); dashboard mengunduh `.sql` lewat streaming chunked (`Transfer-Encoding: chunked`, `X-Accel-Buffering: no`) tanpa menahan dump di memori worker (mencegah OOM/502), menolak ukuran > `VOLUME_BACKUP_DUMP_DOWNLOAD_MAX_BYTES` sebelum streaming, dan menolak agen lama tanpa header stream dengan pesan perbarui agen. `POST /terminal/run` (agent) perintah satu-kali non-interaktif (≤600 dtk), tanpa sesi tertinggal; unduh `.sql` di dashboard memilih server lewat satu pintu (ability `backup`). **Retensi staging**: `VOLUME_BACKUP_DUMP_KEEP`, `_MAX_AGE_DAYS`, `_DOWNLOAD_MAX_BYTES`; dijalankan di sisi yang membuat dump, tidak pernah menghapus di luar root staging. **Batasan yang disengaja (bukan bug)**: purge volume agent belum ada (purge lokal-only, baris agent `can_purge=false`); baris volume agent hanya `{name, project, app_id, orphaned}` sehingga driver/mountpoint/dibuat `—` (**ukuran** kini diukur Engine server itu lewat `GET /system/volume-usage`); higienitas pesan galat worker/template pull/billing masih diketahui.

## 8i. Basis Data Dashboard (SQLite) & Backup Berkala

### 8i.1 Skema & penyimpanan

Satu berkas `rames.sqlite` di `<RAMES_DB_DIR>` (named volume `rames`, `/var/lib/rames`), memuat semua store logis; gitignored. Store → tabel: `apps.apps`, `auth.users`, `billing.{users,usage,orders}`, `backup.{volumes,registry}`, `servers.servers`, `parked.domains`, `branding.settings`, `restic_migration.settings` (tabel fisik `restic_migration_settings`; dokumen tunggal id `migration` untuk repo restic migrasi global, skema DB v8 — migrasi v8 memindahkan `servers.restic` lama ke dokumen global lalu menghapus key `restic` dari semua dokumen server); nama fisik `{store}_{koleksi}`. Kolom `id`, `ord`, `data` (dokumen JSON = sumber kebenaran), `updated_at`, + kolom turunan terindeks; field baru cukup di dokumen (tanpa migrasi kolom). PRAGMA `journal_mode=WAL`, `synchronous=NORMAL`, `foreign_keys=ON`, `busy_timeout=5000`; semua mutasi `BEGIN IMMEDIATE` (re-entrant per berkas). `SqliteStore` mempertahankan API `path/read/write/update`; pemakai tidak berubah.

### 8i.2 Cache runtime TETAP JSON

`runtime/update/check.json`, state jaringan Adminer, `runtime/backup/catalog.json`, `runtime/backup/status.json` + `runs/*.json`, dan `runtime/db-backup/state.json` tetap JSON (`JsonStore`). `database_path` (`keys/`, `env/`, `restic/password`) tidak berubah.

### 8i.3 Impor otomatis data lama + rollback

Sekali saat koneksi pertama (flag `legacy_imported_at`): `DB_IMPORT_LEGACY_JSON=true` ⇒ impor `database/{apps,auth,billing,backup}.json` ke store; store yang sudah berisi tidak ditimpa; berkas JSON lama tidak dihapus. Idempoten; `php cli/db.php import-json [--force]`; kegagalan impor tidak mematikan worker. Rollback: `php cli/db.php export-json [--dir=…]`.

### 8i.4 Backup berkala + retensi

Proses `db-backup` (tick 300 s): bila aktif, jam terlewati, dan belum ada run hari ini ⇒ `VACUUM INTO backup/rames-YYYYmmdd-HHMMSS.sqlite`. Mutex `flock` non-blocking: tumpang tindih dilewati (`busy`), bukan error. Retensi harian/pekan ISO/bulanan; snapshot terbaru selalu dipertahankan; nilai 0 = tingkat diabaikan; `pre-restore-*` tidak ikut retensi. Restore defensif **sebelum** efek samping: basename + di dalam direktori backup, `integrity_check`, tabel inti wajib ada, safety snapshot, ganti atomik, buang WAL/SHM lama, reset koneksi.

### 8i.5 UI & API (halaman `/backups`)

Kartu DB dashboard (admin-only): path/ukuran, snapshot terakhir, jumlah/total, retensi, status, error; tombol Backup sekarang/Prune; daftar snapshot + unduh + restore (wajib ketik `RESTORE`). Route `POST /backups/db/run|prune|restore`, `GET /backups/db/download` — semua admin-only 404.

### 8i.6 CLI

`php cli/db.php status | migrate | import-json [--force] | export-json [--dir=…] | integrity | backup [--reason=] | list | prune | restore <berkas> --yes`.

### 8i.7 Volume dashboard dikecualikan dari backup volume (§8h)

Volume `rames` berlabel `com.docker.compose.project` tetapi **bukan** volume app. `VolumeTargetMap::isDashboardVolume()` membuangnya dari target backup/restore/schedule dan `/volumes`/purge. Tanpa ini snapshot `stop` akan mematikan container dashboard (proses backup itu sendiri).

### 8i.8 Runbook deploy/upgrade (WAJIB)

1. **Recreate container** (`docker compose up -d --build`), bukan hanya restart/reload: env & mount volume baru berlaku saat recreate. `command:` menjalankan `migrate && import-json` **fail-fast** sebelum start.
2. Verifikasi `php cli/db.php status` dan `integrity` dari dalam container.
3. Restart worker saat proses `db-backup` baru pertama dipasang (`reload` tidak memuat proses baru).
4. Setelah restore snapshot: `php start.php reload` agar worker melepas handle PDO lama.
5. Rollback ke JSON: `export-json` lalu jalankan versi lama; restore snapshot DB membuat safety snapshot lebih dulu.

## 8j. Domain Parking (halaman /domains)

Tujuan: FQDN global di luar app — tanpa container/deploy — menyajikan halaman statis atau redirect lewat config Nginx sendiri. `www` adalah **entri terpisah**; `add_www` saat create membuat entri kedua dengan id/direktori sendiri.

### 8j.1 Kebijakan penempatan (Fase 5c)

**Wajib server agent.** Dashboard = control plane: registrasi/perubahan domain parkir wajib menunjuk server `kind=agent` (`server_id` dipilih di form create). `server_id` kosong, `local`, server non-agent, atau server yang sudah dihapus dari registry **ditolak fail-fast sebelum efek samping** — satu sumber `ParkedTargetPolicy` (pesan menyebut tindakan perbaikan, tanpa fallback ke host dashboard). Bila registry belum punya server agent, tombol Tambah Domain dinonaktifkan dan server tetap penolak akhir.

**Entri legacy read-only.** Domain parkir lama ber-`server_id='local'` **tetap tampil** (baca status & SSL) tetapi semua aksi **tulis** — ubah mode/konten, tulis/hapus vhost, terbitkan/perbarui/cabut sertifikat — ditolak kebijakan; **hapus record tetap boleh** (metadata saja, tanpa menyentuh runtime). Alasan: vhost & certbot hanya bermakna di host yang melayani DNS domain itu, sedangkan dashboard tidak lagi menulis Nginx/menjalankan certbot di host-nya sendiri.

**Bukan non-goal**: penempatan per-agent (kini wajib), SSL per entri parkir (§8j.6a), dan blok ACME di blok 80. **Tetap batasan**: tanpa wildcard (`*.contoh.com` ditolak); target redirect tanpa query/fragment (query & path permintaan asli dipertahankan via `$request_uri`).

### 8j.2 Data model

Store `parked` (tabel `parked_domains`), dokumen `{id, domain, mode, redirect_to, redirect_code, server_id:<id server agent>, created_by, timestamps, ssl_*}`. `id` wajib `pd_` + 12 hex karena masuk nama config/path di agent. `server_id` menentukan host pemilik satu-satunya; **tidak bisa dipindah** setelah entri dibuat (pindah server = daftar ulang). Keunikan domain case-insensitive **global** (lintas server, termasuk bentrok dua arah dengan app, §8j.5) ditegakkan di dalam transaksi tulis; daftar diurutkan domain.

Konten HTML **tidak** di SQLite. Ada **dua salinan** dengan peran berbeda: (a) salinan **control plane** di `{PARKED_ROOT}/{id}/index.html` (gitignored; sumber untuk form edit, ikut backup state §8m); (b) salinan **server agent** di `{PARKED_ROOT agent}/{id}/index.html` (dilayani Nginx server itu; path diturunkan agent dari konfigurasinya sendiri). Keduanya ditulis atomik oleh komponen masing-masing (`ParkedDomainContent`).

### 8j.3 Hak akses & route

`/domains` = satu halaman dua tab: **Semua Domain** (`?tab=all`) dan **Domain Parkir** (`?tab=parking`). Filter `?domain=` menyaring keduanya (substring case-insensitive) **setelah** otorisasi. `GET /domains` + `GET /api/domains/status` terbuka semua user login; baris app disaring `AppAccess::visible()` dengan `can_ssl`; baris parkir hanya admin; non-admin tidak pernah mendapat tab/aksi parkir.

CRUD parkir + aktivasi SSL parkir **admin-only ⇒ 404** dievaluasi sebelum membaca store. Endpoint: `GET /domains/create` + `POST /domains` (create wajib field `server_id` server agent), `GET/POST /domains/{id}`, `POST /domains/{id}/delete`, `POST /domains/parked/{id}/ssl`, `POST /api/domains/parked/{id}/enable`. `GET /ssl` = **302 → `/domains`**. Jalur SSL app: `POST /ssl/{id}/enable` (halaman) & `POST /api/ssl/{id}/enable` (AJAX, CSRF wajib); `GET /api/ssl/status` alias kompatibel baris app. Menu Domains tampil untuk user login; tombol/tab parkir hanya render admin (lapisan kedua, bukan pengaman).

### 8j.4 Validasi

**Domain**: trim/lowercase, buang titik akhir, ≤253, minimal 2 label, tiap label ≤63 pola DNS, TLD alfabet 2–63; tolak IP, localhost, wildcard, underscore, spasi, skema/path, `..`. **Mode**: hanya `html|redirect`. **HTML**: wajib non-kosong, ≤1 MiB; upload `html_file` menimpa textarea, ukuran diperiksa dua kali. **Target redirect**: wajib `http(s)://`, host FQDN publik/IPv4, port opsional 1–65535, path absolut opsional; tolak userinfo/query/fragment/spasi/kontrol/karakter pemecah quoting (kutip, backslash, `<`, `>`, `{`, `}`, `$`, `;`, backtick, `|`, `^`) dan `..` (termasuk `%2e%2e`); panjang ≤2048. **Kode redirect**: hanya 301/302; kosong = 301. Validasi **diulang saat render config** (pertahanan data store rusak).

### 8j.5 Keunikan dua arah

**Parkir → app**: tolak bila domain sama dengan FQDN efektif app, `custom_domain` app mana pun, salah satu **domain tambahan** app (`custom_domains[]`), atau entri parkir lain (`excludeId` saat edit). **App → parkir**: pembuatan subdomain/custom domain **dan penambahan domain tambahan** menolak FQDN yang sudah diparkir. Tanpa ini dua `server_name` identik akan ditulis ke Nginx di host yang sama. Keunikan sengaja **global lintas server** (registry control plane): satu domain juga tidak boleh diparkir di dua server agent sekaligus — DNS hanya boleh menunjuk satu host, dan dua record membuat status/SSL saling menyesatkan.

### 8j.6 Config Nginx

Satu entri = satu berkas `_parked_{id}.conf` + symlink enabled, ditulis atomik **di server agent** oleh worker `cli/deploy.php` mode `parked_nginx_write` (`ParkedNginxOps` → `ParkedNginxConfig`); path direktori Nginx & `PARKED_ROOT` berasal dari **konfigurasi agent itu**, bukan dari payload (tidak ada path dari pemanggil). Prefiks `_parked_` tidak mungkin bentrok (nama app tidak boleh berawalan `_`). Mode `html`: `listen 80` + `server_name` + `root {PARKED_ROOT}/{id}` + `index` + `try_files`; SSL aktif ⇒ blok 80 hanya ACME + redirect https, blok 443 menyajikan konten. Mode `redirect`: `return {301|302} {target}$request_uri`; SSL aktif ⇒ kode/target sama di 80 & 443 (tanpa redirect ganda). ACME `location ^~ /.well-known/acme-challenge/` hanya di blok 80. `root` wajib absolut, bebas spasi/kutip/`;`/`{}`/`#`/`\`/`$` dan tanpa `..`. Config app & parkir tidak saling menimpa. Reload Nginx dilakukan **di server agent**; `nginx -t` yang gagal ⇒ job `error` (tidak ditelan).

### 8j.6a SSL domain parkir (Let's Encrypt)

Status per entri `ssl_status/stage/message/error/expires_at` di dokumen JSON (tanpa migrasi). Aktivasi admin-only; validasi entri/domain publik. Entri **legacy `local` ditolak** dengan pesan kebijakan: lewat UI/`ParkedSslEnabler` tidak ada job dibuat (permintaan ditolak sebelum enqueue; status store tidak berubah), sedangkan worker `ParkedSslIssuer` yang menerima entri legacy (mis. job lama sudah mengantre) menandai `failed` + pesan kebijakan. Status `active`/`pending` ditolak sebagai info. Tulis `pending` + `queued` **sebelum** enqueue ke antrean SSL global (`ssl_jobs`, SPECS §8a); gagal enqueue ⇒ `failed` + Retry. Worker control plane (`cli/parked-ssl.php`, dijalankan antrean satu per satu) hanya **mengorkestrasi**: validasi ulang → job agent `parked_ssl_issue` → simpan `active` + `ssl_expires_at` dari `result.expires_at` rekaman job (bila ada). Certbot, tulis vhost 443, dan reload Nginx dijalankan **di server agent pemilik entri** (`ParkedNginxOps::issueSsl`); certbot dilewati bila cert domain sudah ada (idempoten, tombol Retry merekonsiliasi kegagalan tulis/reload tanpa memakan rate limit). Kredensial certbot (mis. Cloudflare) dibaca agent dari berkas miliknya — **tidak pernah** ada di payload.

Cert hilang saat status `active` ⇒ render **HTTP-only** (tidak menggagalkan `nginx -t` host agent); status tetap, pulihkan dengan worker/cert; tombol Retry UI hanya untuk `failed`. Gagal terbit ⇒ `failed`. Gagal tulis/reload **setelah** cert terbit di agent ⇒ tetap `failed` tetapi `ssl_expires_at` lama **dipertahankan** (tanggal dari agent lebih informatif daripada kosong). Rename/delete me-reset `ssl_*` dan me-revoke cert lama **di agent** best-effort; revoke hanya dikirim bila `ssl_status=active`, kegagalan revoke hanya peringatan. **WAJIB — revoke = cert-only**: agent hanya menjalankan certbot bila sertifikat domain ada; vhost `_parked_{id}.conf`, symlink, dan berkas konten **tidak** ditulis/dihapus, Nginx **tidak** di-reload, dan `ssl_status` **tidak** disentuh. Vhost hanya dikelola `ParkedNginxOps::write()`/`remove()`; urutan pemanggil menjamin keadaan vhost sudah benar sebelum revoke (`delete()`: vhost dihapus lebih dulu; rename: vhost domain baru sudah ditulis). Menulis ulang vhost di `revoke()` adalah regresi yang menghidupkan vhost basi / mengembalikan `server_name` lama (GOTCHA `09-gotcha-multiserver.md` no. 100). Entri legacy `local`: state SSL dibiarkan apa adanya saat record dihapus; sertifikat lama di host dashboard **tidak dicabut** (aksi SSL di host dashboard dilarang kebijakan) dan harus dibersihkan operator.

### 8j.7 Transaksi "uji dulu + rollback"

`create`: gerbang target agent (**sebelum** efek samping) → validasi + keunikan → simpan entri → tulis salinan konten (control plane) → kirim job `parked_nginx_write` (agent menulis vhost + konten + reload). Gagal di tahap mana pun setelah entri disimpan ⇒ hapus vhost yang sempat ditulis (**best-effort**, job `parked_nginx_remove`) → hapus salinan konten → hapus entri; `rolled_back=false` + `PERINGATAN: rollback gagal` bila pemulihan agent gagal. `update`: snapshot entri + konten → persist → tulis konten baru (mode html) → job `parked_nginx_write`; gagal ⇒ pulihkan entri/konten lama lalu tulis ulang vhost lama di agent **best-effort** (kegagalan tulis ulang = peringatan, bukan sukses palsu). `delete` entri agent: hapus vhost + konten **di agent lebih dulu** → hapus record + salinan konten lokal → revoke best-effort; gagal hapus vhost ⇒ record **dipertahankan** agar UI tidak berbohong. Revoke berjalan **setelah** vhost bersih dan bersifat **cert-only** — ia tidak boleh menulis ulang vhost, kalau tidak vhost basi hidup lagi dengan `root` ke direktori konten yang sudah hilang. `update` dengan **rename domain**: reset `ssl_*` → tulis konten → tulis vhost domain **baru** → baru revoke cert domain lama (cert-only ⇒ `server_name` baru tidak kembali ke domain lama). `delete` entri legacy `local`: **hanya** hapus record (vhost/cert host lama dibiarkan; `error` memuat catatan eksplisit). `add_www` = dua entri dengan dua job; kegagalan salah satu memicu rollback keduanya. `error` wajib ditampilkan bahkan saat `ok=true`. UI: validasi gagal ⇒ form 200 dengan input lama; AJAX menerima 422 `{code:1,error}`; sukses ⇒ flash + redirect memuat server tujuan.

### 8j.8 Prasyarat deploy (WAJIB)

DNS A/AAAA domain parkir mengarah ke **host server agent** pemilik entri (bukan ke host dashboard). Server agent harus **online** dan sudah pernah **Test connection** agar `capabilities` (termasuk op `parked_*`) tercatat di registry; agent tidak harus aktif saat registrasi, tetapi job yang dikirim ke agent offline akan gagal dan memicu rollback. Port **80/443** di host agent terbuka ke publik (HTTP-01 + penyajian). `PARKED_ROOT` **absolut dan sama persis di host agent** (Nginx host agent membaca `root`); path relatif ⇒ 404 senyap; `$` ditolak. Direktori `0755`, `index.html` `0644`, seluruh komponen path traversable user nginx host agent. Host agent meng-include `sites-enabled/*.conf`. SSL parkir memakai prasyarat §8a di **server agent** (`ADMIN_EMAIL` server itu, mount cert, webroot, port 80/443); domain non-publik ditolak sebelum job dikirim. Dashboard hanya menyimpan salinan konten untuk form edit — tidak ada Nginx/certbot di sana.

### 8j.9 Batasan backup (WAJIB dicatat)

Snapshot SQLite hanya memuat **metadata** parkir; **tidak ada** salinan konten yang ikut. Backup state dashboard (§8m) memuat salinan konten **control plane** (`database/parked/`), tetapi salinan yang **dilayani** berada di `{PARKED_ROOT}` **server agent** dan hanya ikut bila backup host/berkas server itu mencakupnya. Restore DB saja ⇒ entri kembali tetapi mode `html` 404 (di agent) tanpa peringatan; restore state dashboard **tidak** memulihkan berkas konten di agent. Pulihkan metadata + kedua salinan dari titik waktu yang sama, lalu jalankan ulang job `parked_nginx_write` (Edit + Simpan) atau tulis ulang vhost, lalu uji satu domain html. Mode `redirect` tidak terpengaruh.

### 8j.10 Kriteria uji

Cakupan minimum: validasi domain/redirect/ukuran/kode, keunikan dua arah dengan app & entri lain, transaksi create/update/delete + rollback (termasuk rollback job agent), render Nginx (html/redirect/SSL/ACME/fallback cert hilang/path berbahaya), payload job parkir (`ParkedJobPayload`: target `pd_`+12 hex, mode/redirect/`ssl_active` untuk op render vhost, `{target, domain}` untuk `TARGET_OPS`, HTML ≤1 MiB, tanpa path), eksekusi agent (`ParkedNginxOps`: tulis/hapus/reload, certbot idempoten, revoke cert-only), siklus hidup vhost dengan kelas **asli** + direktori temp (`tests/ParkedAgentVhostLifecycleTest.php`: delete tidak menghidupkan vhost, rename mempertahankan `server_name` baru; `tests/ParkedNginxOpsTest.php`: 3 tes revoke), gate penempatan (`ParkedTargetPolicy`: legacy read-only, hapus record tetap boleh, server tak dikenal), SSL parkir (pending sebelum enqueue, gagal enqueue, expiry dari `result.expires_at`, legacy ditolak enabler tanpa job; worker legacy ⇒ `failed`), guard admin-only 404, filter tanpa menambah baris tak berhak, route `GET /ssl` redirect, dan UI `/domains` (payload `servers`/`hasAgent`/`selectedServerId`/`readOnly`/`policyMessage`, baris `server_id`/`server_label`/`can_write`/`policy_note`).

### 8j.11 Future work

Penempatan per-agent **sudah ada** (Fase 5c, §8j.12). Sisa: notifikasi/validasi "agent siap" sebelum submit (saat ini agent non-online masih bisa dipilih dan kegagalan muncul saat job), artefak konten terpisah untuk `parked_html` (saat ini isi HTML ikut rekaman job agent), backup konten terintegrasi lintas host, SSL wildcard, alias `www` otomatis (masih entri terpisah), dan penyegaran `ssl_expires_at` setelah renewal — lihat §12.

### 8j.12 Penempatan per Server Agent (Fase 5c)

**Op agent.** Empat op baru masuk `DeployWorkerLauncher::PARKED_OPS` (⊂ `MODES` ⊂ `SERVER_OPS` ⇒ otomatis ikut `capabilities`). Target selalu **id entri** `pd_`+12 hex (bukan app); bentuk id divalidasi sebelum menyentuh disk karena dipakai agent sebagai nama berkas `_parked_{id}.conf`.

| Op | Payload job (penanda saja) | Eksekusi di server agent | Hasil (`GET /jobs/{id}`) |
|---|---|---|---|
| `parked_nginx_write` | `{domain, parked_mode, parked_redirect_to?, parked_redirect_code?, parked_ssl_active, parked_html?}` | `ParkedNginxOps::write()`: tulis konten (bila ada) → tulis vhost → reload Nginx host agent | `message` |
| `parked_nginx_remove` | `{target, domain}` — **tanpa** `parked_mode`/redirect/HTML | `ParkedNginxOps::remove()`: hapus vhost + konten → reload (idempoten) | `message`, `domain` |
| `parked_ssl_issue` | sama dengan write + `parked_html?`; `ssl_active=true` dipaksa kontrak | `ParkedNginxOps::issueSsl()`: certbot dilewati bila cert ada → tulis vhost 443 → reload | `message`, `expires_at` (bila terbaca) |
| `parked_ssl_revoke` | `{target, domain}` — **tanpa** `parked_mode`/redirect/HTML/`ssl_active` | `ParkedNginxOps::revoke()`: **cert-only** — certbot revoke bila sertifikat domain ada; vhost `_parked_{id}.conf`, symlink, dan konten **tidak** ditulis/dihapus, Nginx **tidak** di-reload, `ssl_status` **tidak** disentuh | `message` ("Sertifikat … dicabut; vhost domain parkir tidak diubah.") |

**Tanpa** path filesystem/kredensial di payload: agent menurunkan `PARKED_ROOT`, direktori Nginx, webroot, dan path Let's Encrypt dari konfigurasinya sendiri; kredensial certbot dibaca agent dari berkasnya. Kontrak satu pintu: `ParkedJobPayload` (dipakai `AgentJobController` untuk validasi 400 dan worker agent untuk memetakan payload terekam).

**Dua kontrak payload per op (WAJIB — jangan diseragamkan).** `ParkedJobPayload` punya dua pintu yang **tidak** saling menggantikan: (a) op yang **merender vhost** (`ENTRY_OPS` = `parked_nginx_write`/`parked_ssl_issue`, dipilih lewat `needsEntry()`) memakai `entry()` → dokumen entri penuh (`domain`, `parked_mode`, redirect, `parked_ssl_active`); (b) op **target-only** (`TARGET_OPS` = `parked_nginx_remove`/`parked_ssl_revoke`) memakai `targetOnly($op,$target,$payload)` → **hanya** `{target, domain}`, dengan `domain` tetap wajib karena divalidasi FQDN dan dipakai sebagai jejak operator. Satu daftar `TARGET_OPS` (bukan cek nama op tersebar) memastikan tidak ada op yang lolos ke jalur validasi yang salah: `entry()` **menolak** op target-only (bukan mengarang entri rekaan) dan `targetOnly()` menolak op render vhost. Alasan `parked_ssl_revoke` ada di `TARGET_OPS`: revoke **tidak merender apa pun** — vhost dihapus `parked_nginx_remove`, rename sudah menulis vhost domain baru — sehingga menuntut `parked_mode`/redirect hanya akan menggagalkan revoke. Target selalu `target` = id entri `pd_`+12 hex.

**`GET /jobs/{id}` memuat `domain` (aditif).** Untuk op parked, respons job menyertakan `domain` penanda dari rekaman job sehingga operator/control plane bisa mencocokkan job dengan vhost yang ditulis/dihapus tanpa membaca rekaman mentah. Field payload lain (redirect/HTML) tetap internal rekaman job.

**Guard agent-only di worker (WAJIB).** Di atas kebijakan control plane, `cli/deploy.php` menolak keempat op `parked_*` bila `config('deploy.mode') !== 'agent'`: job langsung berstatus **`error`** dan tidak ada vhost/certbot host dashboard yang disentuh. Jangan melemahkan guard ini saat menambah op parkir.

**Alur control plane.** `DomainController` (mediator) → `ParkedDomainManager`/`ParkedSslIssuer` → `AgentParkedOps` (`ParkedVhostOps`) → `AgentDeployer::runServerOp()` → `AgentJobRunner::serverOpJob()` (`POST /jobs`, polling) → agent `AgentJobController` → `DeployWorkerLauncher` → `cli/deploy.php` mode `parked_*` → `ParkedNginxOps`. UI `/domains` menerima payload `servers` (proyeksi `ServerResolver::option()`, hanya server `kind=agent`), `hasAgent`, `selectedServerId`, `readOnly`, `policyMessage`; tiap baris parkir membawa `server_id`, `server_label`, `can_write`, `policy_note`. Server tidak bisa dipindah setelah entri dibuat.

**Error yang terlihat operator.** (a) create/update entri legacy ⇒ pesan kebijakan "server lokal (legacy) … daftarkan ulang di server agent, atau hapus entrinya"; (b) server agent belum ada ⇒ tombol/ submit nonaktif + notice "Belum ada server agent" (form create), server tetap menolak; (c) server agent non-online/dinonaktif ⇒ flash peringatan di form + kegagalan job saat simpan; (d) payload tidak sah ⇒ **400** `invalid_request` di agent (pesan statis, tanpa menggemakan nilai); (e) agent lama ⇒ lihat risiko; (f) SSL entri legacy ⇒ tombol nonaktif; POST langsung ditolak enabler (flash/JSON, tanpa job, status tetap) dan worker yang telanjur mengantre menandai `failed` + pesan kebijakan, jadi Retry tidak menolong sampai didaftarkan ulang di agent.

**Catatan risiko (WAJIB diketahui operator).**

- **Agent versi lama**: bila `capabilities` **belum** dilaporkan (Test connection belum pernah sukses), gate tidak menolak di control plane dan job sampai ke agent; agent lama yang tidak mengenal op membalas **501** `unsupported` ⇒ `create`/`update` **rollback** (entri dibatalkan, vhost yang sempat ditulis dibersihkan best-effort). Bila `capabilities` **sudah** dilaporkan tanpa op `parked_*`, job **fail-fast sebelum HTTP** (`AgentVersionGate`) dengan pesan "perbarui agen".
- **Agent non-online masih bisa dipilih** di form (hanya peringatan); kegagalan baru muncul saat job dikirim.
- **`parked_html` ≤1 MiB ikut rekaman job agent** (bukan kredensial, tetapi isi halaman tersimpan di `runtime/agent-jobs/{id}.json`). Artefak konten terpisah = future work.
- **Hapus entri legacy tidak menghapus vhost/cert di host lama** (dashboard tidak lagi menulis Nginx); `error` memuat catatan, operator membersihkan manual.
- **Rollback update best-effort**: bila tulis ulang vhost lama di agent juga gagal, entri/konten lokal sudah dipulihkan tetapi vhost agent bisa tertinggal — pesan peringatan menyebut "periksa/terapkan ulang secara manual".
- **Revoke hanya dikirim bila `ssl_status=active`**; entri `failed`/`pending` yang record-nya dihapus tidak mengirim job revoke.
- **Salinan konten HTML entri agent disimpan di control plane** (untuk form edit). Menghapus berkas itu di control plane tidak menghapus salinan yang dilayani agent, dan sebaliknya.
- **Server agent dihapus dari registry** ⇒ aksi tulis **dan hapus record** entri agent ditolak fail-fast (`ParkedTargetPolicy::resolveTarget()` melempar; `delete()` mempertahankan record), sehingga entri parkir yatim tidak bisa dibersihkan lewat UI sampai server didaftarkan kembali. Hapus record **legacy `local`** tetap boleh.

## 8k. Provisioning Server Agent dari Dashboard (Ansible, opsi B)

Tujuan: admin dapat **menambah server agent tanpa keluar dashboard** dan tanpa menempel token/PEM. Admin mengisi target SSH + opsi agent; control plane menjalankan playbook `ops/ansible/` di **helper container one-shot** lalu **mendaftarkan server sendiri** setelah verifikasi agent lolos. Jalur manual **Add Server → Test connection** (§7.14) tetap ada — wajib untuk adopsi host yang sudah terpasang atau bila operator tidak ingin memberi dashboard akses SSH.

### 8k.1 Kebutuhan

- **Admin-only, 404 bukan 403**: `GET/POST /servers/provision`, `POST /servers/provision/keypair`, `GET /servers/provision/jobs`, `POST /servers/provision/jobs/delete`, `GET /servers/provision/status`, `POST /servers/provision/cancel`. Otorisasi dicek **sebelum** efek samping; mutasi POST kena CSRF global; route tidak didaftarkan di `RAMES_MODE=agent`.
- **Input allowlist**: `name` (slug unik per registry), `host`, `ssh_user`, `ssh_port`, `domain` (FQDN), `email`, `port_range_start < port_range_end`, `agent_port`, `bind` (port agent), `control_plane_ips`, `manage_firewall`, `allow_identity_change`, `playbook` ∈ `provision-agent|verify-agent`; opsi identitas `ip`/`ssl_challenge`/`ssl_ca_server` hanya metadata. Field asing diabaikan, **`force`/`--force` ditolak** — provisioning tidak boleh merotasi token/TLS. `control_plane_ips` **wajib** selama `manage_firewall` aktif (validasi menolak lebih awal, bukan kegagalan preflight setelah antre).
- **Status tetap terbaca setelah halaman ditutup/di-refresh**: job provisioning berjalan **sebelum** baris server ada, jadi selama proses server belum muncul di registry. Karena itu (i) `GET /servers/provision/jobs` menyajikan job terbaru (tanpa rahasia, `can_cancel` turunan status), (ii) halaman `/servers` menampilkan panel **Provisioning server** yang memantau endpoint itu (polling ≤3 dtk, jeda saat tab disembunyikan), (iii) `/servers/provision` merender tabel job terakhir dan melanjutkan pemantauan job aktif (`data-provision-active-job`) atau job dari `?job=<id>`. Menutup tab **tidak** menghentikan job.
- **Audit lewat job + log**: setiap upaya tercatat di `provision_jobs` (status `queued|running|done|error|cancelled`, `stage`, `message`, `error`) + log `runtime/logs/provision/<jobId>.log`; UI memantau status tiap 2 detik dan mengambil **potongan log berdasarkan offset**. Job adalah catatan historis: identitas (host/domain/playbook/rentang port) tidak bisa diubah setelah dibuat.
- **Satu kunci provisioning bersama, tanpa kunci privat di form**: control plane membuat **satu** pasangan `ed25519` `rames-agent-key` (`<ssh_keys_path>/provision/rames-agent-key`, direktori 0700, private 0600) lewat `POST /servers/provision/keypair` — idempoten, yang dikembalikan hanya `public_key` + `fingerprint` (+ `created`). Form **tidak** menerima `private_key`; operator menyalin **public key** ke `~/.ssh/authorized_keys` user SSH di server tujuan sebelum submit, dan `store()` menolak **422** bila pasangan belum ada. Private key tidak pernah keluar control plane (hanya di-mount read-only ke helper Ansible); token/PEM agent tidak pernah disimpan di `provision_jobs`, tidak masuk log (baris dipotong), dan tidak muncul di respons status; direktori kerja job yang memuat `onboarding.txt` **selalu** dibersihkan.
- **TOFU host-key pinning**: host key dipin saat job pertama (`ssh-keyscan` + fingerprint), lalu koneksi Ansible memakai `StrictHostKeyChecking=yes`. Kunci berbeda ⇒ job `error`, pin **tidak** diperbarui, server tidak terdaftar; menerima kunci baru = keputusan manual operator setelah membandingkan fingerprint.
- **Perubahan host key yang sah dapat diterima admin secara eksplisit**: `reset_host_key` (checkbox di form, admin-only + CSRF) menghapus pin lama untuk host:port itu sebelum job (`ServerSshKeyStore::forgetKnownHost()`), lalu host key dipin ulang (TOFU). Pesan galat memuat fingerprint kunci sekarang **dan** pin lama agar operator bisa membandingkannya dengan server tujuan; tanpa centang itu, pin tidak pernah ditimpa otomatis.
- **Riwayat job bisa dihapus — hanya yang terminal**: `POST /servers/provision/jobs/delete` (admin-only + CSRF) menerima `job=<id>` (satu) atau `scope=failed|done|finished` (gagal+dibatalkan / selesai / seluruh riwayat terminal). Baris `provision_jobs` **dan** berkas log worker-nya dihapus bersama, sehingga tidak ada log yatim di `runtime/logs/provision/`. Job aktif (`queued`/`running`) ditolak **409** — batalkan dulu lewat tombol Batal. Scope asing ⇒ **422**; id tak dikenal ⇒ **404**.
- **Auto-register dapat dimatikan** (`PROVISION_AUTO_REGISTER`): bila aktif dan playbook `provision-agent` sukses, server didaftarkan lewat jalur validasi yang sama dengan Add Server (`ServerResolver::validate()`); verifikasi `GET /version` gagal ⇒ baris server **dihapus lagi** dan job `error` (pesan diredaksi).
- **Ansible tetap tooling ops di luar image**: image dashboard tidak memuat Ansible; helper memakai image terpisah (`ANSIBLE_IMAGE`) yang **wajib dipin** di produksi, dan control plane butuh egress registry + SSH ke server tujuan. Playbook tetap `ops/ansible/` yang sama dengan §5.21a — tidak ada role kedua.

### 8k.2 Keamanan (mengikat)

- Non-admin tidak boleh mengetahui keberadaan fitur ini (404 di ketujuh route, termasuk `keypair`, `jobs`, & hapus riwayat) dan tidak boleh memicu spawn/penulisan kunci.
- `provision_jobs` **DILARANG** mendapat kolom token/PEM/private key; backup DB tidak boleh memuat rahasia agent.
- `--force` **DILARANG** dikirim dari otomasi mana pun (dashboard, Ansible, skrip); rotasi rahasia adalah tindakan sadar yang menuntut onboarding ulang.
- Verifikasi koneksi agent memakai **pinning PEM**, bukan `verify=false`; galat tidak boleh menggema token/PEM.
- Helper container diberi hak minimum: mount playbook/kunci/`known_hosts` `:ro`, jobdir `:rw`, tanpa shell (argv array), label job untuk pembatalan.

### 8k.3 Kriteria uji

Validasi payload (termasuk `force` ditolak, bind/port/email/playbook), guard 404 tanpa efek samping untuk ketujuh route (termasuk `jobList` & `deleteJobs`), `keypair` idempoten (kunci lama tidak diregenerasi) + respons tanpa private key, `store()` menolak 422 saat kunci bersama belum ada, status job tak dikenal 404 + cancel id asing 422, migrasi skema v6 idempoten & **tanpa kolom rahasia**, argv helper (label, mount `<keysDir>/provision/rames-agent-key` → `/ssh/id`, `StrictHostKeyChecking=yes`), TOFU pin idempoten vs perubahan kunci, register sukses + rollback baris saat verifikasi gagal, dan render view (field lengkap, panel public key + fingerprint, tanpa `private_key`).

### 8k.4 Future work

UI kelola/hapus pin host dan **rotasi kunci provisioning bersama** (ganti pasangan + perbarui `authorized_keys` di semua VM; sampai saat itu kunci `rames-agent-key` dipakai ulang), antrean paralel terbatas per host, retry otomatis job yang gagal transien, inventori banyak host dalam satu job, dan dukungan image registry internal dengan digest.

## 8l. Pemeliharaan Docker Host (Pool Alamat & Network Yatim)

**Masalah & gejala.** Setiap app Rames memakai satu network compose. Bila `daemon.json` host **tidak** menyetel `default-address-pools`, Docker memakai pool bawaan Engine (`DockerHostMaintenance::ENGINE_DEFAULT_POOLS`): `172.16.0.0/12` size 16 ⇒ 16 network + `192.168.0.0/16` size 20 ⇒ 16 network = **32 network**. `172.17.0.0/16` berada di dalam range pertama tetapi dipakai bridge default `docker0`, sehingga tidak tersedia untuk network baru. Setelah 32 subnet itu habis, `docker compose up` app baru gagal dengan `Network … failed to create … all predefined address pools have been fully subnetted`. Ini kondisi **host**, bukan bug compose app — penangkalnya ada di panel **Pemeliharaan Docker host** pada halaman **edit server** `/servers/{id}` (server lokal maupun agent; hanya dirender saat edit karena butuh id server). Markup placeholder di `app/view/server/form.php`, perilaku di `public/js/server.js` (`initDockerHostPanel()`).

**Pengukuran pool: efektif vs target.** Laporan host (`report()`) mengukur **pool efektif** — pool yang benar-benar dipakai Docker saat ini — bukan pool target Rames. Bila `daemon.json` menyetel `default-address-pools` (tidak kosong), pool itulah yang diukur (`report().pool.source = "daemon"`); bila tidak, pool bawaan Engine di atas yang diukur (`source = "engine"`). Pool **target** (config `docker_pool_base`/`docker_pool_size`, bawaan `[{base:"10.64.0.0/10", size:24}]` = 16384 subnet /24) hanya dipasang oleh aksi (b) dan baru berlaku **setelah** restart; di `report()` pool target hanya menjadi pembanding warning tumpang tindih, tidak pernah dipakai mengukur. Konsekuensi yang mengikat: pada host yang belum disetel, panel menampilkan `used / 32` (dan badge **habis** bila ke-32 slot terpakai), **bukan** 16384 — angka besar itu baru muncul di laporan setelah pool target terpasang. Kunci `source` ikut dikirim di JSON laporan (dipakai untuk debug/pembedaan konteks), tidak dirender sebagai baris panel.

**Semantik warning.** Saat pool efektif berasal dari Engine, laporan memuat peringatan `daemon.json belum menyetel default-address-pools; Docker memakai pool bawaan (32 network).` — termasuk bila `daemon.json` **tidak ada** (berdampingan dengan warning `daemon.json tidak ditemukan`). Bila `daemon.json` **ada tetapi tidak valid**, warning itu **ditekan**; yang muncul hanya `daemon.json tidak valid: <sebab>` (pool tetap diukur terhadap pool bawaan Engine). Peringatan **tumpang tindih** sengaja hanya membandingkan subnet network yang ada terhadap pool **target** (`10.64.0.0/10`) — pool efektif tidak dipakai di sini, karena pada host tanpa `daemon.json` network `172.x`/`192.168.x` memang berada di pool bawaan Engine dan akan memicu peringatan palsu. Tumpang tindih berarti memasang pool target berpotensi ditolak/mengacak alokasi Docker.

**Dua aksi.** (a) **Bersihkan network yatim** — tanpa restart Docker; (b) **Perbesar pool alamat + restart Docker** — kapasitas bertambah permanen, tetapi seluruh container di server itu restart.

**Endpoint & otorisasi (admin-only).**

| Aksi | Endpoint dashboard | Endpoint agent (`RAMES_MODE=agent`) |
|---|---|---|
| Laporan host | `GET /servers/{id}/docker-host` ⇒ `{code:0,data:{server_id,is_agent,report,status,pool_default}}` | `GET /system/docker-host` ⇒ `{code:0,data:{report,status}}` |
| Hapus network | `POST /servers/{id}/docker-host/prune` body `names[]` | `POST /system/docker-host/prune` body `{names:[…]}` |
| Perbesar pool | `POST /servers/{id}/docker-host/pool` body `confirm=RESTART` | `POST /system/docker-host/pool` body `{confirm:"RESTART"}` |
| Status operasi | `GET /servers/{id}/docker-host/status` | `GET /system/docker-host/status` |

- Otorisasi **sebelum** efek samping: `ServerAccess::requireManageServers()` ⇒ non-admin **404** (route tetap tidak dikenal); POST wajib **CSRF** global.
- **Input whitelist**: `names[]` 1..200 nama, pola `^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$` (entri tidak sah = tolak seluruh permintaan, bukan lewatkan sebagian); `confirm` harus **persis** `RESTART`. **Base/size pool tidak pernah dari body** — dibaca dari config server (`docker_pool_base`/`docker_pool_size`).

**Aksi (a) — aturan network prunable.** Sebuah network hanya boleh dihapus bila: **0 container** **DAN** berlabel `com.docker.compose.network` **DAN** bukan `bridge|host|none` **DAN** bukan network `external` yang dirujuk app mana pun di server itu. Server hanya menghapus irisan himpunan itu dari laporan terbarunya — nama lain masuk `skipped`, dan bila Engine tak terjangkau tidak ada yang dihapus (`ok=false`). Network buatan compose akan **dibuat ulang saat app di-Deploy Ulang**; network app yang masih berjalan tidak disentuh.

**Aksi (b) — pool default & transaksi.** Pool **target** yang dipasang `[{base:"10.64.0.0/10", size:24}]` (16384 subnet /24) dari config; base berada di luar `192.168.0.0/16` sehingga tidak menabrak LAN umum dan blok `10.x` yang dipakai operator (mis. `10.213.7.0/24`). Pool ini hanya berlaku untuk network **baru** setelah Docker restart; sampai saat itu laporan host tetap mengukur pool efektif (lihat di atas). Alur: baca `daemon.json` host (helper read-only) → validasi bentuk (`DockerHostMaintenance::validateDaemon()`) → **backup** `daemon.json.backup` (plus penanda `.backup.absent` bila semula tidak ada) → tulis via helper privileged `-v /:/host:rw` → **`dockerd --validate`** di helper (gagal ⇒ backup dipulihkan, unit tidak dijadwalkan) → `systemd-run --no-block --unit=rames-docker-pool-<opid>` menjalankan skrip restart **di host** → `systemctl restart docker` → tunggu `docker info` (timeout `docker_host_restart_timeout`, default 120 dtk). Gagal/timeout ⇒ backup dipulihkan, Docker direstart lagi, status `failed` + penanda `restored`. `daemon.json` **tak terbaca** ⇒ operasi dibatalkan (kunci lain tidak boleh tertimpa); `daemon.json` **rusak** ⇒ ditolak sebelum menulis.

**Status & polling.** Skrip restart menulis status JSON **atomik** (tmp + `mv`) ke `runtime/docker-host/local.json` (atau `docker_host_status_dir`): `state` `idle|running|ok|failed` + `step`/`message`/`error`/`restored`/`operation_id`. UI memantau `GET …/status` tiap ±3 detik selama `running` (jeda saat tab tersembunyi, berhenti pada `ok`/`failed`). Server agent yang putus saat restart dijawab **200 `state=unreachable`** (bukan 4xx) agar UI terus polling; status `failed` yang sah diteruskan apa adanya beserta `error`.

**Anti double-run.** Operasi `running` yang belum **stale** (>1 jam = stale, mis. helper mati sebelum menulis status akhir) ditolak sebelum menyentuh host; blok tulis payload + helper penulis dilindungi `flock <statusDir>/pool.lock` `LOCK_NB` (satu penulis per host).

**Perilaku agent.** Control plane meneruskan ke `GET|POST /system/docker-host*` lewat `DockerHostService`; pesan agent disanitasi (`AgentError::sanitizeForServer()` — tanpa token/alamat/PEM). Config pool yang dipakai adalah config **server agent itu** (ia yang menjalankan helper). Agent **lama** yang belum punya route ini menjawab 404 ⇒ panel menampilkan galat `Endpoint/job tidak ada di agent (HTTP 404)`; perbarui agent sebelum memakai fitur ini.

**GOTCHA (mengikat).** **Restart Docker = semua container di server itu restart — termasuk dashboard/agent — dan koneksi ke server terputus sesaat.** Jangan menjalankan aksi ini di tengah deploy; jangan menjanjikan `live-restore` sebagai penawar (ia tidak menolong bila daemon mati/gagal hidup kembali, dan tidak menyelamatkan request yang sedang berjalan). Pool baru hanya berlaku untuk network **BARU**: network lama tetap memakai subnet lamanya sampai app di-Deploy Ulang. Host tanpa `systemd-run` ⇒ aksi perbesar pool **ditolak sebelum menulis apa pun** (pesan menyuruh memperbesar manual di server); aksi prune **tetap jalan** karena tidak butuh restart.

## 8m. Relokasi Dashboard & Backup State

Tujuan **relokasi**: menyimpan salinan **state dashboard** (basis data SQLite, env app, deploy key, domain parkir, branding, `.env`, sertifikat) ke **repo restic terpisah** di object storage, sehingga state tetap dapat dipulihkan bila server dashboard hilang — tanpa bergantung pada volume app (§8h) atau snapshot DB lokal (§8i); lalu **memulihkannya** ke server dashboard baru. Alur teknis: `ARCHITECTURE/05-06-monitoring-update-backup.md` §5.15a (backup), §5.15b (restore) & §5.15c (reconcile status pasca-restore); runbook: `../DETAILS.md#backup-state-dashboard-ke-s3-relokasi` dan `../DETAILS.md#restore-dashboard-ke-server-baru-relokasi`.

### 8m.1 Ruang lingkup & non-goals

- **Fase 1 — backup (sudah ada)**: `cli/relocate.php init|backup|inspect`, bundle state + manifest, retensi restic, status run, timer host harian.
- **Fase 2 — restore (sudah ada)**: `cli/relocate.php restore` di server tujuan, dijalankan **manual saat container dashboard berhenti** — preflight fail-fast, verifikasi manifest/sha256/`integrity_check`, safety snapshot DB, urutan apply (DB diganti paling akhir), re-identitas server `local`, reset state app. Rincian §8m.13.
- **Fase 3 — server lama sebagai agent + claim app (sudah ada)**: server lama (A) didaftarkan sebagai server `kind=agent` (Add Server → Test connection), `cli/relocate.php inventory` membaca project compose yang masih berjalan di sana (read-only), lalu `cli/relocate.php claim --server=<id>` memindahkan **record** app lokal ke server itu tanpa men-deploy ulang (op agent `adopt`). Container/volume app **tidak** dipindahkan. Ringkas: §8m.14; perilaku mengikat: §7.14; runbook: `../DETAILS.md#jadikan-server-lama-a-agent-lalu-claim-app-nya`.
- **Fase 4a — migrasi satu app beserta data (sudah ada: CLI + UI dashboard)**: `php cli/relocate.php migrate --app=<id> --to=<server_id>` memindahkan **satu** app managed (`origin` bukan `folder`/`imported`) + volume project + berkas bind di dalam direktori app antar-server, lewat **repo restic migrasi ketiga** (`RESTIC_MIGRATION_REPOSITORY`) yang terpisah dari repo volume app (§8h) dan repo state dashboard (§8m). Padanan UI: detail app → tab **Sumber Daya** → kartu **Server & Migrasi** → **Pindahkan server** (`POST /apps/{id}/migrate`, ability `migrate` = owner/admin), preflight sinkron lalu worker detached `cli/relocate.php migrate`, progres dipantau `GET /api/apps/{id}/migration/status` (ability `view`). Alur, rollback, lock, tag, dan batasannya ada di **§8m.15**; alur teknis: `ARCHITECTURE/05-09-multiserver-operasional.md` §5.48; runbook: `../DETAILS.md#memindahkan-app-antar-server-beserta-data`.
- **Fase 4b — konsolidasi app agent → `local` pada host yang sama (DINONAKTIFKAN, Fase 5a)**: `php cli/relocate.php localize` kini **selalu exit 2** dengan pesan kebijakan — dashboard tidak lagi menjadi target deploy (arah resmi: `agentify`, **sudah ada**, §8m.18). Kelas `LocalizeService` dan perilaku teknisnya (bukti same-host, push seluruh direktori app, remap backup) tetap ada sebagai referensi dan masih diuji, tetapi **bukan** jalur operasional; rincian historis di **§8m.17**; alur teknis: `ARCHITECTURE/05-09-multiserver-operasional.md` §5.49.
- **Fase 5b — agentify app legacy `local` → server agent (sudah ada, CLI)**: `php cli/relocate.php agentify --app=<id> [--server=<id>]` memindahkan app legacy pada **host/daemon yang sama** ke server `kind=agent` — **tanpa** memindahkan/menghapus named volume (dipakai ulang project compose agent), berkas lewat repo migrasi (`include_app_dir=true`). Alur, rollback, bukti same-host, dan batasannya di **§8m.18**; alur teknis: `ARCHITECTURE/05-09-multiserver-operasional.md` §5.51; runbook: `../DETAILS.md#memindahkan-app-legacy-lokal-ke-server-agent-agentify`.
- **Penyegaran status pasca-restore (sudah ada, CLI)**: `php cli/relocate.php reconcile` menyegarkan **state turunan** app (`status`, `containers`, `host_ports` bila kosong, state SSL) dari server pemiliknya — server agent lewat `GET /apps/{id}` **tanpa job**, server lokal lewat Docker Engine (`listContainersForProject`). Read-only terhadap container: tanpa job tulis, tanpa `compose`, tanpa start/stop/remove. Ini **bukan** pengganti `claim`/`migrate` dan bukan verifikasi end-to-end. Rincian: **§8m.16**; alur teknis: `ARCHITECTURE/05-06-monitoring-update-backup.md` §5.15c.
- **Belum ada — DILARANG didokumentasikan/dijanjikan sebagai tersedia**: **finalize/penghapusan sumber otomatis** setelah migrasi sukses (teardown sumber tetap manual), **retry otomatis** migrasi yang gagal, **UI agentify**, migrasi app `origin=folder`/`origin=imported`, migrasi lintas host lewat satu perintah, UI relokasi lain (claim, inventory, reconcile, agentify masih CLI-only). **UI migrasi antar-agent sudah ada** (§8m.15) — jangan lagi mendaftarkannya sebagai belum tersedia. Restore **tidak** menulis/mengaktifkan vhost Nginx dan **tidak** men-deploy ulang app — itu langkah manual lanjutan (§8m.13). **Verifikasi restore end-to-end** (deploy ulang, vhost, SSL) juga tetap manual; yang otomatis hanyalah **penyegaran status app** lewat `reconcile` (§8m.16).
- Backup state **bukan** pengganti backup volume app (§8h): volume app (named volume per app) tetap tanggung jawab §8h; backup state hanya menyalin state **dashboard** di server tempat CLI berjalan dan **tidak fan-out** ke server agent.

### 8m.2 Repo terpisah & aturan passphrase

- `RESTIC_STATE_REPOSITORY` **WAJIB berbeda** dari `RESTIC_REPOSITORY` (repo volume app, §8h). Alasannya: state harus dapat dipulihkan walau volume app/server hilang, retensi & umur snapshot berbeda, dan passphrase-nya pun berbeda.
- Passphrase repo state hanya lewat **berkas**: `RESTIC_STATE_PASSWORD_FILE` (default `database/restic/state-password`, mode 0600, gitignored). Nilainya **tidak pernah** masuk argv/log/manifest. Repo yang memuat kredensial userinfo (`s3:https://user:pass@…`) **ditolak**; kredensial S3 dibaca restic dari environment container dashboard.
- **WAJIB**: salinan passphrase repo state disimpan **di luar server** (password manager/off-site). Tanpa passphrase itu, snapshot state tidak bisa dibuka — backup menjadi tidak berguna saat server hilang.
- **Repo migrasi ketiga**: migrasi app antar-server (§8m.15) memakai `RESTIC_MIGRATION_REPOSITORY` + passphrase `RESTIC_MIGRATION_PASSWORD_FILE` (default `database/restic/migration-password`, 0600) — **terpisah** dari kedua repo di atas. Passphrase-nya **wajib sama/dapat diakses setiap server** yang ikut migrasi (dashboard + agent sumber/target), karena snapshot ditulis di satu host dan dibaca di host lain; nilainya **DILARANG** masuk payload job/log. Repo migrasi kini **global**: satu konfigurasi untuk semua server agent di halaman **Config → Restic & S3** (store `restic_migration`, §8m.15) dan didorong ke setiap agent sebagai `secrets/agent-restic.env` (presedensinya di atas env, tanpa recreate).
- restic dijalankan **di dalam container dashboard** (bukan helper container seperti §8h) karena proses itu sudah melihat seluruh path state; prasyarat image memuat binary `restic` sama seperti §8h.7.

### 8m.3 Isi bundle

Bundle dibangun di direktori staging baru (mode 0700) per run dan dihapus di `finally`:

| Path di bundle | Sumber | Syarat |
|---|---|---|
| `db/rames.sqlite` | basis data dashboard, disalin konsisten via `VACUUM INTO` | bila berkas SQLite ada |
| `data/env/**` | `database/env/` (env app) | **selalu** (berisi secret; tidak ada flag untuk mematikannya) |
| `data/keys/**` | `database/keys/` (deploy key SSH) | bila ada |
| `data/parked/**` | `database/parked/` (konten domain parkir) | bila ada |
| `data/branding/**` | `BRANDING_DIR` (logo brand) | bila ada |
| `data/restic/password` | passphrase repo volume app (§8h) | bila ada |
| `data/apps/**` | `apps/` (project app hasil clone) | **opsional**: `--with-apps` atau `STATE_BACKUP_INCLUDE_APPS=true` |
| `etc/dashboard.env` | `.env` dashboard | opsional (`--no-dotenv` / `STATE_BACKUP_INCLUDE_DOTENV=false`) |
| `etc/letsencrypt/**` | `LETSENCRYPT_PATH` | opsional (`--no-letsencrypt` / `STATE_BACKUP_INCLUDE_LETSENCRYPT=false`) |
| `manifest.json` | dibangun `StateBundle` | selalu |

Di dalam tree yang disalin, segmen `.git`, `runtime`, `nginx-status`, `vendor` serta berkas `*.sqlite(-wal|-shm)` **dikecualikan** (state turunan/berat). Karena bundle memuat env app, private key, dan passphrase repo volume, **repo state tetap berenkripsi restic** dan akses ke bucket-nya harus diperlakukan sama sensitifnya dengan server itu sendiri.

### 8m.4 Manifest (tanpa rahasia)

`manifest.json` memuat: `bundle_version` (1), `created_at`, `hostname`, `app_domain`, `git_ref`, `git_commit`, `schema_version` (versi migrasi SQLite), `includes[]`, `counts{apps,users,servers,parked}` (bisa `null` bila DB tidak ada/tak terbaca — disertai `warnings[]`; bila berkas DB tidak ada, berkas **tidak** dibuat hanya untuk menghitung), daftar `servers[{id,kind,name,domain}]`, daftar `apps[{id,name,server_id}]`, `warnings[]`, dan `files[]` (`{path,bytes,sha256}` untuk berkas, `{path,type:"symlink",target}` untuk symlink).

- **DILARANG** memuat token agent, PEM/kunci, password hash, nilai env, atau isi berkas rahasia — manifest hanya metadata. Path di `warnings[]` bersifat **bundle-relative** (mis. `etc/letsencrypt/live/...`), bukan path host.
- `validateManifest()` dipakai `inspect` **dan** `restore` (fase 2, §8m.13): versi bundle, bentuk field, tipe `counts`, serta penolakan kunci terlarang.

### 8m.5 CLI & exit code

```bash
php cli/relocate.php backup [--with-apps] [--no-dotenv] [--no-letsencrypt] [--dry-run]
php cli/relocate.php init
php cli/relocate.php inspect [--snapshot=<id|latest>]
php cli/relocate.php restore [--snapshot=<id|latest>] [--force] [--no-letsencrypt] [--dotenv=none|merge] [--dry-run]
php cli/relocate.php reconcile [--server=<id|local>] [--app=<id>] [--all] [--dry-run]
php cli/relocate.php localize --server=<id> [--app=<id>] [--dry-run]   # DINONAKTIFKAN: selalu exit 2
```

`backup`/`init`/`inspect`/`reconcile` dijalankan di dalam container dashboard yang hidup, mis. `docker exec rames-webman php cli/relocate.php backup`. **`restore` sebaliknya**: dijalankan di server **tujuan** saat container dashboard **berhenti** (§8m.13).

| Kondisi | Exit | Perilaku |
|---|---|---|
| Sukses (`backup`/`init`/`inspect`/`restore`, termasuk `--dry-run` restore) | **0** | — |
| `backup` dilewati: repo belum dikonfigurasi (`not_configured`), fitur dimatikan (`disabled`), atau run lain masih berjalan (`busy`) | **0** | Mencetak pesan **SKIP** ke stdout; aman untuk timer (bukan kegagalan). Bila dapat ditulis, `status.json` mencatat `last_status=skipped` + `last_skip_reason` (best-effort) |
| Argumen/opsi tidak dikenal (usage) | **1** | Usage ke stderr |
| Kegagalan nyata: restic gagal/timeout, snapshot id tak terbaca, manifest snapshot rusak, lock tak bisa dibuat, salin state gagal | **1** | Pesan `Gagal: …` ke stderr; bila run sudah dimulai, `status.json` mencatat `error` |
| Konfigurasi tidak valid: semua `STATE_BACKUP_KEEP_*` = 0; `init`/`inspect` saat repo state belum dikonfigurasi | **2** | Pesan tanpa menggemakan nilai rahasia |

- Exit code `restore` punya pemetaan sendiri (semua **preflight** = **2**, kegagalan saat menerapkan = **1**, `--dry-run` sukses = **0**) — tabelnya di §8m.13. Pesan preflight memakai prefiks `Konfigurasi tidak valid: …` walau sebabnya bukan kesalahan konfigurasi (mis. worker masih hidup) — itu perilaku CLI saat ini, bukan penanda jenis galat.
- Exit code **`migrate`** juga punya pemetaan sendiri (**0** sukses/`--dry-run`; **1** lock dipegang/kegagalan nyata; **2** konfigurasi kurang/tidak sah) — rinciannya di §8m.15. Jangan menyamakan "Migrasi ditolak" (sibuk, exit 1) dengan konfigurasi salah (exit 2).
- Exit code **`reconcile`**: **0** sukses (termasuk `--dry-run`), **1** bila ringkasan memuat `failed` (app lain tetap diproses), **2** tanpa sasaran (`--server`/`--app`/`--all`) atau server tak dikenal — rincian §8m.16.
- Exit code **`localize`**: **selalu 2** dengan pesan "dinonaktifkan" (Fase 5a — dashboard bukan target deploy) — rincian §8m.17. Nilai **0/1** hanya relevan untuk pemanggilan langsung `LocalizeService` di tes (perilaku historis).

- `init` idempoten (`restic cat config` sukses ⇒ no-op) dan mencetak repo + jumlah snapshot. `init`/`inspect` yang lolos pemeriksaan "terkonfigurasi" tetapi menemukan berkas passphrase tidak ada/tak terbaca berhenti sebagai kegagalan nyata (exit **1**, pesan menyebut `RESTIC_STATE_PASSWORD_FILE`).
- `inspect` tanpa `--snapshot` mendaftar snapshot (id pendek, waktu, host, tag); dengan `--snapshot=<id|latest>` mencetak ringkasan manifest + daftar berkas (≤20 baris pertama).
- `--dry-run` **sepenuhnya read-only**: staging di direktori temp, **tanpa** restic, tanpa lock, tanpa menulis `status.json`, dan **tidak** menuntut repo terkonfigurasi. Validasi retensi tetap dijalankan lebih dulu (semua `KEEP_*` = 0 ⇒ exit 2). `--with-apps`/`--no-dotenv`/`--no-letsencrypt` hanya berlaku untuk `backup`.

### 8m.6 Konfigurasi

| Env | Default | Keterangan |
|---|---|---|
| `RESTIC_STATE_REPOSITORY` | — | Repo restic **terpisah** untuk state; kosong ⇒ `backup` skip, `init`/`inspect` exit 2 |
| `RESTIC_STATE_PASSWORD_FILE` | `<proyek>/database/restic/state-password` | Berkas passphrase repo state (0600); salinan wajib di luar server |
| `STATE_BACKUP_ENABLED` | `true` | `false` ⇒ `backup` skip (timer tetap berjalan) |
| `STATE_BACKUP_DIR` | `<proyek>/runtime/state-backup` | Direktori staging, `run.lock`, `status.json` (backup), dan `restore-status.json` (restore) |
| `STATE_BACKUP_KEEP_DAILY` / `_WEEKLY` / `_MONTHLY` | `7` / `4` / `3` | Retensi `restic forget --prune` (tag `rames-state`); minimal satu > 0 |
| `STATE_BACKUP_TIMEOUT` | `1800` | Timeout satu run restic di container (detik) — lihat GOTCHA §8m.8 |
| `STATE_BACKUP_INCLUDE_DOTENV` | `true` | Hanya mengatur `.env` dashboard (`etc/dashboard.env`); env app selalu ikut |
| `STATE_BACKUP_INCLUDE_LETSENCRYPT` | `true` | Ikutkan `LETSENCRYPT_PATH` |
| `STATE_BACKUP_INCLUDE_APPS` | `false` | Ikutkan isi `apps/` (setara `--with-apps`) |
| `LETSENCRYPT_PATH` | `/etc/letsencrypt` | Path sertifikat yang disalin ke `etc/letsencrypt/**` |

Retensi: snapshot state diberi tag `rames-state` + `host:<hostname>` + `bundle:v1`; `forget --prune` hanya menyentuh tag `rames-state`. Kegagalan retensi **tidak** membuang snapshot yang baru dibuat — dilaporkan sebagai `retention_error`.

### 8m.7 Status & lock

- `runtime/state-backup/status.json` (via `JsonStore`, tanpa rahasia) menyimpan `last_run_at`, `last_status` (`ok`/`error`/`skipped`), `last_snapshot`, `last_bytes`, `last_duration_ms`, `last_files`, `last_retention_error`, `last_error`, `last_skip_reason`, serta riwayat `runs[]` (**20** run terakhir).
- `runtime/state-backup/run.lock` dipegang `flock(LOCK_EX|LOCK_NB)`; bila run lain berjalan, run ini **skip `busy`** (bukan error).

### 8m.8 Timer host

- `state-backup.timer` → `state-backup.service` (`Type=oneshot`) → `/usr/local/bin/rames-state-backup.sh` → `docker exec <container> php cli/relocate.php backup`.
- Jadwal harian **03:15** (`RandomizedDelaySec=300`, `Persistent=true`) — sengaja digeser dari `volume-backup.timer` (02:30, §8h.6) agar dua job restic tidak bertumpuk.
- Env host `/etc/rames/state-backup.env`: `STATE_BACKUP_HOST_CONTAINER`, `DOCKER`, `STATE_BACKUP_TIMEOUT`. Installer (`install_state_backup_timer()`) **tidak menimpa** berkas ini bila sudah ada — penyesuaian operator dipertahankan saat upgrade. **DILARANG** menyimpan kredensial S3/passphrase di berkas env host ini.
- Wrapper menolak `docker exec` bila container dashboard tidak berjalan (exit 1, pesan jelas), dan mencatat pesan khusus saat `timeout` memutus run (rc 124).

> **GOTCHA — `STATE_BACKUP_TIMEOUT` punya DUA konteks.** `STATE_BACKUP_TIMEOUT` di `.env` = batas internal CLI/restic di container (default **1800** detik); `STATE_BACKUP_TIMEOUT` di `/etc/rames/state-backup.env` = batas `timeout` wrapper host (default **2100** detik). **Gejala** bila nilai wrapper ≤ nilai CLI: `docker exec` diputus sebelum CLI melaporkan timeout sendiri, log berakhir rc 124, `status.json` tidak diperbarui. **Penangkal**: wrapper selalu **lebih besar** dari nilai CLI; bila menaikkan nilai CLI, naikkan juga `/etc/rames/state-backup.env`.

### 8m.9 Keamanan

- Passphrase hanya via `--password-file`; status/CLI **tidak mencetak** nilai env, passphrase, token, atau isi berkas state.
- Manifest tanpa rahasia; warning memakai path bundle-relative (tidak membocorkan path host).
- Staging 0700; berkas yang ditulis eksplisit rahasia memakai 0600 (`etc/dashboard.env`, `data/restic/password`); izin world-accessible dari sumber tidak diwariskan (dipaksa 0640).
- **DILARANG** menyimpan satu-satunya salinan passphrase repo state hanya di server yang di-backup; **DILARANG** memakai repo volume app (§8h) sebagai `RESTIC_STATE_REPOSITORY`.

### 8m.10 Symlink (khususnya Let's Encrypt)

Symlink **relatif** yang targetnya tetap di dalam root yang disalin dibuat ulang identik (target sama), sehingga layout certbot `live/<domain>/fullchain.pem → ../../archive/<domain>/…` tetap utuh dan dapat dipulihkan. Symlink **absolut** atau yang keluar root **dilewati** dan dicatat sebagai warning (path bundle-relative). Isi symlink tidak pernah diikuti (menghindari loop/escape).

### 8m.11 Keterbatasan yang disengaja

- **Migrasi fase 4a sudah ada sebagai CLI + UI dashboard** (§8m.15), konsolidasi same-host fase 4b ada sebagai referensi tetapi **CLI-nya dinonaktifkan** (exit 2, §8m.17), dan **agentify** fase 5b sudah ada sebagai CLI (§8m.18), sementara **finalize dan UI `agentify` belum**: penghapusan sumber otomatis, UI agentify, migrasi app `origin=folder`/`origin=imported`, dan retry otomatis tidak tersedia. **Claim** (§8m.14) tetap hanya mendaftarkan app yang **sudah berjalan** ke record server agent — tanpa memindahkan container/volume/artefak. `inspect` hanya membaca, `restore` (§8m.13) hanya memulihkan state di server tempat ia dijalankan, dan `reconcile` (§8m.16) hanya **membaca state** server pemilik app.
- **`localize` dinonaktifkan** (exit 2, §8m.17): dashboard tidak lagi menjadi target deploy. Arah resmi memindahkan app legacy `local` → server agent adalah **`agentify`** (§8m.18, hanya host/daemon yang sama); untuk app antar-agent gunakan `migrate` (§8m.15).
- **`reconcile` bukan pengganti claim/migrate dan bukan verifikasi end-to-end.** Ia tidak menulis vhost Nginx, tidak men-deploy ulang, dan tidak mengubah metadata control plane (nama, `server_id`, env, SSH key, subdomain, custom domain, owner). App lokal yang sebenarnya berjalan di server lain (belum di-claim) akan tampil `stopped` setelah reconcile karena Engine dashboard tidak menemukan container project app itu; app agent tanpa proyeksi (404) menjadi `status=unknown`, `stage=unreconciled`.
- `restore` **tidak** menulis/mengaktifkan vhost Nginx dan **tidak** men-deploy ulang app: host port & container belum ada di server baru, jadi vhost dibuat saat deploy ulang (WAJIB manual, §8m.13).
- `apps/` hanya ikut bila diminta saat **backup** (`--with-apps`/`STATE_BACKUP_INCLUDE_APPS=true`) dan `.git/` di dalamnya dikecualikan — volume/data app tetap di §8h.
- State yang disalin adalah state **dashboard lokal**; app di server agent tidak termasuk (backup volume agent tetap §8h.12).
- Cache runtime (`runtime/**`) tidak ikut (turunan, dapat dibangun ulang); snapshot SQLite adalah VACUUM INTO, bukan salinan WAL mentah.
- Timer host hanya dipasang installer di server dashboard; agent tidak memasang timer state.

### 8m.12 Kriteria uji

`tests/StateBackupTest.php` (staging + status tanpa rahasia, staging dihapus saat restic gagal, skip `busy`/`not_configured`, dry-run tanpa restic/status, `--with-apps` mengecualikan `.git`/`runtime`, `--no-dotenv` tetap menyalin env app, retensi semua 0 fail-fast, DB tak ada ⇒ `counts` null tanpa membuat berkas), `tests/StateBundleTest.php` (manifest tanpa rahasia + `files[]`, symlink relatif tercatat & escape jadi warning, `counts` null sah, ref git, versi/field rusak ditolak, `assertSafeRelativePath`/`safeJoin`/allowlist restore, sha256), `tests/StateResticArgvTest.php` (argv `--password-file` tanpa rahasia, retensi memetakan `--keep-*` & membuang 0, semua-0 ditolak sebelum spawn, fail-fast konfigurasi, repo ber-userinfo ditolak, parse snapshot id + timeout config, `init` idempoten, validasi ref snapshot/manifest), dan `tests/InstallShStateBackupTimerTest.php` (bash -n skrip host, isi unit service/timer, pemanggilan `install_state_backup_timer()` tepat sekali + env host tidak ditimpa). Kriteria uji **restore** (fase 2) ada di §8m.13.

### 8m.13 Restore (Fase 2)

`StateRestore` memulihkan bundle state dari repo **state** ke server dashboard **baru**, lalu **mengganti basis data dashboard** dengan isi bundle. Kelas: `app/library/Relocate/StateRestore.php`; CLI: `cli/relocate.php restore`; alur teknis: `ARCHITECTURE/05-06-monitoring-update-backup.md` §5.15b; runbook: `../DETAILS.md#restore-dashboard-ke-server-baru-relokasi`.

**Prasyarat menjalankan.** Container dashboard tujuan **berhenti** — proses yang memegang handle DB lama tidak boleh hidup (`runtime/webman.pid` yang menunjuk proses hidup ⇒ restore ditolak dengan pesan `docker compose stop webman`). Contoh aman (satu container sekali pakai, tanpa dependency service lain):

```bash
docker compose stop webman
docker compose run --rm --no-deps webman php cli/relocate.php restore --snapshot=latest
docker compose start webman
```

**Opsi CLI**

| Opsi | Default | Arti |
|---|---|---|
| `--snapshot=<id\|latest>` | `latest` | Id penuh/awalan id snapshot state, atau `latest` (snapshot terbaru) |
| `--force` | mati | Izinkan menimpa: (a) DB tujuan yang sudah berisi, (b) berkas rahasia tujuan yang isinya berbeda, (c) direktori Let's Encrypt / `apps/` tujuan yang tidak kosong — dengan **safety snapshot** & `.bak` lebih dulu |
| `--no-letsencrypt` | ikut | Jangan salin `etc/letsencrypt/**` (gate isi direktori tujuan juga dilewati) |
| `--dotenv=none\|merge` | `merge` | `merge` = tambahkan kunci rahasia yang belum ada; `none` = lewati `etc/dashboard.env` sepenuhnya |
| `--dry-run` | mati | Berhenti setelah preflight + verifikasi bundle: cetak rencana, **tanpa** menulis berkas maupun status |

Opsi khusus backup (`--with-apps`, `--no-dotenv`) tetap diterima parser global tetapi **tidak berefek** pada `restore`.

**Exit code**

| Kondisi | Exit |
|---|---|
| Sukses — termasuk `--dry-run` yang lolos preflight | **0** |
| Usage: subcommand/opsi tidak dikenal | **1** |
| Kegagalan saat **menerapkan**: `restic restore` gagal/timeout, bundle ambigu, safety snapshot tidak bisa dibuat (backup DB lain berjalan), salin berkas/symlink gagal, ganti DB gagal | **1** (pesan `Gagal: …`) |
| **Preflight/konfigurasi** — mode agent, repo/passphrase belum dikonfigurasi, snapshot tidak ditemukan, worker hidup, DB tujuan berisi tanpa `--force`, direktori DB/Let's Encrypt tidak writable, manifest/`bundle_version`/`schema_version`/sha256/`integrity_check` gagal, Let's Encrypt atau `apps/` tujuan tidak kosong tanpa `--force`, nilai `--dotenv` tak dikenal, tujuan berupa symlink | **2** (pesan berprefiks `Konfigurasi tidak valid: …`) |

**Preflight (fail-fast, tanpa efek samping, urut)**

1. **Mode agent ditolak** — restore hanya di kontrol plane (`RAMES_MODE=dashboard`).
2. **Repo & passphrase state** wajib terkonfigurasi (`RESTIC_STATE_REPOSITORY`, `RESTIC_STATE_PASSWORD_FILE`). Kegagalan pada langkah 1–2 **tidak** menulis `restore-status.json` (direktori status tidak dibuat).
3. **Snapshot** diresolusi (`latest` atau awalan id → id penuh; repo tanpa snapshot ⇒ tolak).
4. **Worker dashboard mati** (`runtime/webman.pid` hidup ⇒ tolak; pid kosong/mati diabaikan).
5. **DB tujuan berisi** (tabel inti `apps_apps`/`auth_users`/`billing_users` punya baris) tanpa `--force` ⇒ tolak.
6. **Writability** direktori basis data tujuan (+ direktori Let's Encrypt tujuan bila ada & `--letsencrypt`).
7. **Unduh bundle** ke staging 0700 di direktori temp (`rames-restore-<waktu>-<hex>`, selalu dihapus di `finally`), lalu cari root bundle (lihat di bawah).
8. **Manifest**: `validateManifest()` (bentuk field, `bundle_version`) + `schema_version` **tidak boleh lebih baru** dari `SchemaMigrations::LATEST` (bila lebih baru: perbarui dashboard lewat self-update lalu ulangi).
9. **sha256 tiap berkas** dan bentuk symlink (target relatif, tetap di dalam root; path di luar allowlist `db|data|etc` ditolak).
10. **`PRAGMA integrity_check`** pada `db/rames.sqlite` bundle, dibuka **read-only** (tidak membuat berkas/migrasi).
11. **Gate Let's Encrypt**: bila bundle memuat `etc/letsencrypt/**` dan `--letsencrypt`, direktori tujuan wajib ada; **tidak kosong tanpa `--force` ⇒ tolak**.
12. **Gate `data/apps`**: bila bundle memuat `data/apps/**` dan `apps/` tujuan tidak kosong tanpa `--force` ⇒ tolak.
13. **Rencana `.env`**: tujuan `.env`/`.env.restored` berupa symlink ⇒ tolak.

`--dry-run` berhenti di sini: mencetak snapshot, isi manifest ringkas (`schema_version`, host, domain), jumlah berkas/byte, apakah Let's Encrypt ikut, kunci `.env` yang **akan** ditambahkan, dan direktori safety snapshot yang akan dipakai — **tanpa** safety snapshot, tanpa menulis berkas, dan **tanpa** `restore-status.json`.

**Urutan apply (penting, jangan diubah)**

1. **Safety snapshot DB** (`DbBackup::run('pre-relocate-restore')` → `deploy.db_backup_dir`, default `<direktori SQLite>/backup`) — hanya bila `--force` **dan** berkas DB tujuan sudah ada, dan selalu **sebelum** apa pun ditimpa. Bila backup DB lain sedang berjalan (skip `busy`) ⇒ restore dibatalkan.
2. **Salin data**: `data/env/**` → `database/env/`, `data/keys/**` → `database/keys/`, `data/parked/**`, `data/branding/**`, `data/restic/password`, `data/apps/**`.
3. **Merge `.env`** (lihat tabel semantik di bawah).
4. **Let's Encrypt** (`etc/letsencrypt/**`, termasuk symlink `live/`).
5. **Ganti basis data atomik — PALING AKHIR**: salin ke berkas temp di direktori yang sama (0600), `SqliteDatabase::reset()`, `rename()`, lalu buang `rames.sqlite-wal`/`-shm` lama.
6. **Re-identitas server `local`** (butuh DB baru).
7. **Reset state turunan app** (butuh DB baru).
8. **Bersihkan cache runtime** yang menunjuk host lama.
9. **Tulis status** + warning (termasuk peringatan vhost belum ditulis).

Konsekuensi yang disengaja: kegagalan menyalin berkas (langkah 2–4) **tidak** merusak DB lama; DB baru tidak pernah tertinggal bersama data lama.

**Berkas terlindungi (tidak pernah ditimpa tanpa `--force`)**

| Path bundle | Tujuan di server baru | Tanpa `--force` | Dengan `--force` |
|---|---|---|---|
| `data/restic/password` | `database/restic/password` (passphrase repo **volume** server tujuan) | target dipertahankan; versi bundle ditulis `password.restored` (0600) + warning | `password.bak` (0600) lalu timpa |
| `data/env/**` | `database/env/**` | target dipertahankan; `<nama>.restored` (0600) + warning | `<nama>.bak` (0600) lalu timpa |
| `data/keys/**` | `database/keys/**` | idem | idem |

- Isi **identik** ⇒ **no-op** (tidak ada `.restored`/`.bak`, tanpa warning).
- Nama `.bak`/`.restored` **tetap** (bukan `.bak.<hex>`) supaya restore berulang tidak menumpuk salinan. `<nama>.bak` menyimpan salinan **pra-restore terakhir** — `--force` berikutnya **menimpanya** (bukan riwayat); jangan mengandalkannya sebagai arsip. Berkas `.restored`/`.bak` **tidak** ikut dipakai runtime — hanya untuk ditinjau operator.
- **Branding** (`data/branding/**`) **ditimpa** versi bundle; bila isinya berbeda, warning dicatat.
- Nama berkas passphrase repo volume `password` sengaja **dilindungi**: bila tertimpa passphrase server baru, backup volume yang dibuat server itu tidak akan bisa dibuka lagi (GOTCHA §5.15b).

**Semantik `--dotenv`**

- `merge` (default): hanya kunci rahasia dari `etc/dashboard.env` yang **belum ada** di `.env` tujuan yang ditambahkan. Allowlist persis: `SESSION_SECRET`, `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `RESTIC_REPOSITORY`, `RESTIC_PASSWORD_FILE`, `CLOUDFLARE_CREDS`, ditambah prefiks `DUITKUG_`, `DUITKU_`, `SMTP_`. Kunci lain — termasuk `APP_DOMAIN`, `APP_PORT`, `PORT_RANGE_*`, `RAMES_*`, dan semua kunci path/identitas server baru — **tidak pernah** ditimpa (kunci yang sudah ada juga tidak).
- Setiap mode `merge` (bila bundle memuat `etc/dashboard.env`) **selalu** menulis `<base>/.env.restored` (0600) berisi hasil merge lengkap untuk ditinjau operator; nilai rahasia tidak pernah dicetak ke stdout/log.
- `none`: `etc/dashboard.env` dilewati seluruhnya; `.env` tujuan tidak disentuh dan `.env.restored` **tidak** dibuat.

**Re-identitas server `local`** (baris `servers` id `local`)

- `name` ← hostname server baru (`gethostname()`).
- `domain` ← `APP_DOMAIN` dari `.env` server baru (fallback `deploy.app_domain`).
- `port_range` ← `PORT_RANGE_START`/`PORT_RANGE_END` (fallback `deploy.port_range`).
- `id` dan `kind` **tidak** berubah; baris server **agent** (termasuk token/PEM) ikut apa adanya dari DB bundle. Bila snapshot tidak punya baris `local`, baris itu dibuat ulang (`ServerStore::local()`).

**Reset state app** (semua app hasil restore)

- `status=unknown`, `stage=restored`, `message` penanda, `containers=[]`, `host_ports` **dihapus** (dialokasikan ulang saat deploy), status SSL dibersihkan (`ssl_status=unknown`; `ssl_stage`/`ssl_message`/`ssl_error`/`ssl_expires_at` dihapus).
- `deploy_history` **dipertahankan** + entri baru `action='restore'` dengan `status='info'` (bukan deploy aktif — tidak dianggap versi aktif oleh `resolveActiveSha()`); `sha` hanya konteks riwayat dari `git_commit` bundle.
- `server_id`, nama, subdomain, dan metadata domain **tidak** berubah.

**Vhost Nginx tidak ditulis.** Restore tidak membuat/mengaktifkan config vhost: `containers`/`host_ports` sengaja kosong sehingga `proxy_pass 127.0.0.1:<port>` akan menunjuk port yang salah. Bila ada app lokal ber-`primary_port > 0`, warning dicatat; **vhost dibuat saat deploy ulang**.

**Cache runtime** yang dibersihkan (best-effort, hanya isinya): `agent-tls`, `agent-jobs`, `terminal`, `adminer-helper`, `adminer-proxy`, `files-transfer`, `sessions`. **TIDAK** disentuh: `runtime/backup`, `runtime/db-backup`, `runtime/state-backup`.

**Bundle root yang diterima** (hasil `restic restore --target <staging>`), **berurutan**:

1. `manifest.json` **tepat di root target** — dipakai langsung, tanpa heuristik.
2. Kandidat yang cocok **pola turunan `STATE_BACKUP_DIR`** yang dikonfigurasi (path relatif terhadap `base_path` bila di bawahnya): tepat satu ⇒ dipakai; lebih dari satu ⇒ **`Bundle hasil restore ambigu`** (exit **1**).
3. Fallback **pola umum** `…/staging/<14 digit>(-<hex 4–16>)?/manifest.json`: tepat satu ⇒ dipakai; lebih dari satu ⇒ **ambigu** (exit **1**).
4. Selain itu ⇒ error "tidak memuat manifest yang sah".

Kandidat di luar kedua pola **tidak pernah** dipilih. Batas yang disengaja: `manifest.json` "decoy" **tunggal** di path umum tetap diterima bila tidak ada kandidat turunan — snapshot tidak memberi info pembeda, jadi menolaknya akan memblokir bundle yang sah. Kedalaman pencarian dibatasi 12 level.

**Status**

- `STATE_BACKUP_DIR/restore-status.json` (default `runtime/state-backup/restore-status.json`, via `JsonStore`, **tanpa rahasia**).
  - Sukses (`status:'ok'`): `at`, `snapshot`, `bundle_created_at`, `bundle_hostname`, `bundle_app_domain`, `schema_version`, `files`, `bytes`, `counts`, `apps_reset`, `letsencrypt`, `dotenv`, `dotenv_added[]`, `safety_snapshot` (path atau `null`), `server{name,domain,port_range}`, `warnings[]`, `duration_ms`, `error:null`.
  - Gagal (`status:'error'`): `at`, `snapshot`, `error` (pesan tersanitasi), `safety_snapshot`, `updated_at` — agar restore setengah jadi tidak hilang tanpa jejak.
- `--dry-run` **tidak** menulis status. Penulisan status bersifat **best-effort/telemetri, bukan bagian transaksi**: bila direktori status tidak writable, restore **tetap berjalan** dan kegagalan itu hanya berarti **tidak ada jejak** status (tidak membatalkan/menggagalkan restore).
- Hanya **satu** status terakhir yang disimpan: status `error` **menimpa** status sukses sebelumnya (tidak ada riwayat `last_success` terpisah).

**Langkah lanjutan setelah restore (manual, kecuali penyegaran status)**

1. `docker compose start webman` (reload Nginx terjadi saat container start), lalu login memakai user dari DB bundle.
2. **Segarkan status app** — sekarang **otomatis tersedia** lewat CLI (§8m.16): `php cli/relocate.php reconcile --server=local --dry-run` lalu tanpa `--dry-run`; untuk app agent pakai `--server=<idAgent>`. Status/Domain di `/apps` terisi lagi **tanpa** job deploy/stop/start. App agent yang proyeksinya hilang tetap `unknown`/`unreconciled` (warning, bukan gagal) sampai di-claim/di-deploy.
3. **Deploy ulang** tiap app lokal agar container/host port dialokasikan dan vhost Nginx ditulis.
4. SSL: terbitkan ulang (HTTP-01 setelah DNS mengarah ke server baru) atau pakai sertifikat yang ikut di bundle (`etc/letsencrypt/**`).
5. Daftarkan server lama (A) sebagai **agent** di registry lalu **claim** app-nya — **sudah ada** (fase 3, §8m.14); container lama tetap berjalan di server A dan **tidak** dipindahkan. Pemindahan app beserta data tersedia terpisah sebagai **fase 4a** (`php cli/relocate.php migrate` atau UI kartu Server & Migrasi, §8m.15) untuk app managed; finalize belum ada.

**Kriteria uji (§8m.13)**

`tests/StateRestoreTest.php`: dry-run membangun rencana tanpa menulis apa pun; DB tujuan berisi ditolak tanpa `--force`; `--force` membuat safety snapshot (`last_reason=pre-relocate-restore`) **sebelum** DB diganti; sha256 tidak cocok & DB bundle rusak membatalkan sebelum DB ditimpa; worker hidup ⇒ tolak; symlink escape/path traversal di manifest ditolak; symlink relatif dibuat ulang identik & restore berulang idempoten; berkas biasa di posisi symlink ditolak sebelum menulis; `--no-letsencrypt` tidak menyentuh direktori sertifikat; mode berkas rahasia 0600; `.env` hanya menambah kunci rahasia yang belum ada & `--dotenv=none` melewati; re-identitas `local` dari config baru; reset app (status/stage/`containers`/`host_ports`/SSL) dengan riwayat+server+domain tetap dan entri `restore` **bukan** deploy aktif; status tanpa rahasia; cache runtime dibersihkan sementara `backup`/`db-backup` aman; snapshot tak dikenal/invalid & `--dotenv` invalid ditolak sebelum spawn; passphrase repo volume tujuan dipertahankan (+`password.restored`) atau di-`.bak` dengan `--force`; kolisi env/keys tidak ditimpa tanpa `--force` dan isi identik = no-op; direktori Let's Encrypt tidak kosong ditolak lalu diganti + warning dengan `--force`; kegagalan salin meninggalkan DB lama utuh + status `error`; decoy manifest diabaikan; kandidat ganda ditolak ambigu; `STATE_BACKUP_DIR` kustom dikenali; kegagalan preflight menulis status `error` kecuali pada `--dry-run`; kegagalan konfigurasi repo tidak membuat direktori status.

### 8m.14 Claim Server Lama & Inventaris App (Fase 3)

Setelah restore (§8m.13), dashboard hidup di server **C** sementara server **A** (dulu dashboard) masih menjalankan container app-nya. Fase 3 menyelaraskan **record** app: A didaftarkan sebagai server `kind=agent`, lalu app lokal di-*claim* ke A — **tanpa** deploy ulang, tanpa memindahkan container/volume/artefak. Perilaku mengikat (op `adopt`, route inventaris, validasi nama tiga lapis, dua jalur kegagalan, exit code, tampilan UI) ada di **§7.14**; bagian ini hanya ringkasan alur + cara memakainya. Alur teknis: `ARCHITECTURE/05-09-multiserver-operasional.md` §5.47; runbook: `../DETAILS.md#jadikan-server-lama-a-agent-lalu-claim-app-nya`.

**Perintah**

```bash
# read-only: project compose yang masih berjalan di server A (path host; admin/CLI)
php cli/relocate.php inventory --server=<idA> [--json]

# rencana tanpa tulis/HTTP
php cli/relocate.php claim --server=<idA> --dry-run

# klaim semua app lokal, atau satu app
php cli/relocate.php claim --server=<idA> [--app=<idApp>]
```

**Prasyarat**: server A sudah **Add Server → Test connection** (capabilitas `adopt` dibaca dari **registry**, bukan ditebak) dan app yang di-claim **bukan** `origin=folder`/`origin=imported`.

**Ringkasan keluaran** `claim`: `claimed[]`, `skipped[]`, `failed[]`, `dry_run`. `claimed` berisi `{app,name,server_id,status,containers,message,warning}` — `warning` terisi bila job `adopt` sukses tetapi state belum tersalin (app tetap `claimed`, `status='unknown'`, `stage='claimed'`).

**Kriteria uji (§8m.14)**

`tests/AgentAdoptionTest.php` (proyeksi + managed env dari metadata, deploy key hanya bila dikirim, observasi `containers`/`host_ports` + dedupe dual-stack, project tidak ada ⇒ `stopped`, Engine mati ⇒ `observed=false` & state lama dipertahankan, idempoten, nama tak aman ditolak), `tests/AgentInventoryTest.php` (bentuk respons, eksklusi project Rames, plafon/`truncated`, Engine gagal ⇒ 502, tanpa env/secret), `tests/ClaimServiceTest.php` (preflight server/folder/imported/server lain, dry-run tanpa tulis/HTTP, revert `server_id` hanya saat job gagal, jalur `claimed+warning` tanpa revert, `host_ports` hanya bila kosong, ringkasan tanpa secret), `tests/CliDeployAdoptTest.php` (subproses worker `adopt`: tanpa `docker compose`, state `null` tidak mengosongkan store), `tests/CliRelocateClaimTest.php` (exit code 1/2, `inventory` non-agent ⇒ exit 2, ringkasan CLI), dan `tests/AgentModeTest.php` (route `GET /inventory/apps` terdaftar di mode agent, tidak ada di dashboard).

### 8m.15 Migrasi App antar-Server (Fase 4a)

Memindahkan **satu** app managed beserta datanya ke server lain: record app (control plane), **volume project**, dan **berkas bind di dalam direktori app**. Container **tidak** disalin — target membuat container baru lewat deploy; container/berkas sumber tidak diubah. Alur teknis: `ARCHITECTURE/05-09-multiserver-operasional.md` §5.48; runbook: `../DETAILS.md#memindahkan-app-antar-server-beserta-data`.

**CLI**

```bash
php cli/relocate.php migrate --app=<id> --to=<server_id> \
  [--no-data] [--dry-run] [--keep-target-on-failure] [--migration-id=<16hex>]
```

- `--to=<server_id>` = server `kind=agent` tujuan (antar-agent). **`--to=local` ditolak** `InvalidArgumentException` ⇒ CLI **exit 2** sebelum menyentuh store/HTTP: dashboard tidak lagi menjadi target deploy. App legacy `local` pada host/daemon yang sama dipindahkan dengan **`agentify`** (§8m.18), bukan `migrate`.
- `--no-data` melewati push/pull data; app sumber **tetap dihentikan** agar tidak berjalan ganda, dan rollback men-start-nya kembali.
- `--dry-run` berhenti setelah preflight: **tanpa** lock, **tanpa** rekaman, **tanpa** efek samping; status ringkasan `planned`.
- `--keep-target-on-failure` membiarkan target ter-deploy saat rollback (default: target di-teardown).
- `--migration-id=<16 hex>` (dipakai **launcher UI**, bukan operator): memakai id yang sudah dialokasikan `MigrationLauncher` sehingga rekaman `queued` dipertahankan (`created_at` + langkah awal) dan UI bisa memantau sejak sebelum worker mulai. Bila service gagal **sebelum** menulis rekaman (preflight/lock), `cli/relocate.php` menutup rekaman `queued` menjadi `error` supaya polling tidak menggantung.

**UI dashboard (relokasi fase 4a).** Detail app → tab **Sumber Daya** → kartu **Server & Migrasi** (partial `app/view/app/partials/detail-migration-card.php`) menampilkan server saat ini dan tombol **Pindahkan server** (modal `detail-modal-migrate.php`). Hanya `migrate` (owner/admin) yang menerima daftar target; `viewer`/`operator` tidak melihat tombol dan endpoint tetap menolak **404**.

- `POST /apps/{id}/migrate` — form/JSON `target_server_id`, `include_data` (default `1`; `0`/`false`/`off`/`no` = tanpa data). Ability `migrate`. Preflight **sinkron** (`MigrationService::migrate(['dry_run' => true])`) lalu spawn worker detached; sukses JSON `{code:0, migration_id, status, from, to, warnings}`. Galat: **422** preflight/konfigurasi (`InvalidArgumentException`), **409** app/migrasi sedang berjalan (`MigrationBusyException`, `{busy:true}`), **500** worker gagal di-spawn (rekaman ditutup `error`).
- `GET /api/apps/{id}/migration/status` — ability `view` (polling). Bentuk: `{code:0, migration:<rekaman terbaru|null>, app:{id,name,server_id,server_name,status,stage,message}}`. Pesan/detail disanitasi `AgentError::sanitizeForServer()` untuk **server sumber dan tujuan** (server bisa sudah berganti setelah switch).
- Target hanya server `kind=agent` aktif selain sumber, dengan capability `migration_pull` (fail-closed); alamat target untuk panduan DNS diambil lewat `ServerAddress`. App `origin=imported` dan app legacy `local` diblokir di kartu (legacy diarahkan ke `agentify`), bukan ditolak setelah submit.
- Polling `detail-migration-scripts.php`: tiap **3 detik**, berhenti saat tab `document.hidden`, dibersihkan pada `pagehide`, dan berhenti setelah maksimum ±600 tick (30 menit) dengan pesan "muat ulang halaman". Setelah status terminal (`done`/`error`) halaman dimuat ulang agar rekaman final dirender server.
- Setelah `done`, kartu menampilkan panduan **manual**: arahkan DNS (subdomain/custom domain/alias) ke alamat server tujuan, terbitkan ulang SSL (sertifikat tidak disalin), **sumber tidak dihapus** (teardown manual), dan catatan backup (riwayat dipindah ke server baru, tetapi repo restic **backup volume** server tujuan — dikonfigurasi per server di detail server, §8h.12 — harus dapat membaca snapshot lama; repo migrasi global sendiri sama untuk semua agent).

**Repo migrasi (ketiga).** `RESTIC_MIGRATION_REPOSITORY` + `RESTIC_MIGRATION_PASSWORD_FILE` (default `database/restic/migration-password`, 0600, gitignored), `MIGRATION_TIMEOUT` (default `3600` detik), `MIGRATION_IMAGE` (kosong ⇒ `VOLUME_BACKUP_IMAGE` ⇒ image container dashboard). Repo **terpisah** dari `RESTIC_REPOSITORY` (volume per-server, §8h.12) dan `RESTIC_STATE_REPOSITORY` (state dashboard). Passphrase **wajib sama/dapat diakses setiap server** yang ikut migrasi (dashboard + agent sumber/target) dan disimpan di luar server; ia **DILARANG** masuk payload job/log/manifest — hanya `--password-file`. Kredensial S3 tidak pernah disalin ke payload job: server yang menjalankan restic memakai environment/berkasnya sendiri (berkas `secrets/agent-restic.env` yang didorong dashboard dari konfigurasi global). Repo global disimpan di halaman **Config → Restic & S3**; saat disimpan dashboard menjalankan `restic init` idempoten + probe di semua server agent, jadi proses migrasi sendiri tidak menjalankan `init`.

**Konfigurasi restic migrasi global (dashboard).** Repo/region/kredensial S3/passphrase repo migrasi dikelola **satu tempat untuk semua server agent** dari halaman **Config → tab Restic & S3** (`/nginx?tab=restic`, partial `app/view/nginx/partials/tab-restic.php`), bukan per server dan bukan dengan menyunting `secrets/agent.env` + recreate. Konfigurasi disimpan di store SQLite `restic_migration` (tabel fisik `restic_migration_settings`, dokumen id `migration`, skema DB v8; `MigrationResticStore`) dengan field `repository`, `region`, `access_key_id`, `secret_access_key`, `passphrase`, `updated_at`, `synced_at`, `sync_error`; secret diperlakukan seperti token agent — **tidak pernah** dirender/di-JSON/di-log (UI hanya menerima `has_*` + sidik jari 8 hex lewat `MigrationResticConfig::publicView()`). Route `POST /nginx/restic` (`NginxController::saveRestic`, admin-only ⇒ **404** non-admin, CSRF) memvalidasi/merge lewat `ServerResticConfig`, menyimpan global, lalu mendorong konfigurasi + menjalankan `init` (idempoten + probe) ke **semua server agent** via `ServerResticConfig::sync(..., 'init')` (`POST /system/restic-config` lalu `POST /system/restic-repo` `action=init`; agent menulis `secrets/agent-restic.env` 0600 + `database/restic/migration-password` 0600). Kegagalan per server dilaporkan di flash/JSON `results`; konfigurasi global tetap tersimpan dan `synced_at`/`sync_error` dicatat (`MigrationResticStore::recordApply()`). Tanpa server agent: konfigurasi tersimpan saja (`results=[]`). Field nama form: `restic_repository`, `restic_region`, `restic_access_key_id`, `restic_s3_access_key`, `restic_passphrase`, `restic_clear`; field rahasia kosong = pertahankan nilai tersimpan, `restic_clear=1` = hapus konfigurasi global. `MigrationRepo` **memprioritaskan berkas** di atas env (`config('deploy.restic_migration_repository')`/`RESTIC_MIGRATION_*`), sehingga perubahan berlaku **tanpa recreate container**; env `secrets/agent.env` tetap didukung sebagai fallback. Route per-server `/servers/{id}/restic/test|init`, panel `#server-restic-panel`, dan `public/js/server-restic.js` sudah **dihapus**; field restic di form `/servers/provision` juga dihapus — worker provisioning (`cli/provision.php`) mendorong konfigurasi global `MigrationResticStore::get()` ke agent yang baru terdaftar via `ServerResticConfig::sync(..., 'init')` (tanpa berkas temp `runtime/provision/restic-*.env`). **Repo migrasi wajib SAMA untuk semua server yang ikut migrasi** (sumber & target) dan disimpan hanya di dokumen global; menyimpan di Config sekaligus meng-`init` repo di semua agent. Probe status repo migrasi memakai endpoint agent yang sama (`POST /system/restic-config` & `/system/restic-repo`, di balik token agent); action `init` kini juga melakukan probe dan mengembalikan `snapshots`.

**Op agent & payload.** `migration_push` (server sumber) dan `migration_pull` (server tujuan) adalah anggota `DeployWorkerLauncher::MODES` ⇒ otomatis masuk `AgentJobController::OPS` dan `capabilities` (`GET /version`). Payload job sempit: `{migration_id: <16 hex>, include_files: bool, include_volumes?: bool, include_app_dir?: bool}` (`include_volumes` opsional, default `true`; `include_app_dir` opsional, default `false` — `true` = cakupan **seluruh direktori app** untuk `localize`, §8m.17); **tanpa dokumen app/env** dan **tanpa kredensial**. `AgentJobController` menolak `include_app_dir` non-boolean dengan **400 `invalid_request`** **sebelum** job dibuat/spawn. Job migrasi tidak clone repo, tidak menulis artefak app (compose/direktori), dan tidak menyentuh container/Nginx — proyeksi metadata app di store agent tetap diperbarui controller seperti op lain. Di agent, konfigurasi repo migrasi kini **dikelola dashboard** (berkas `secrets/agent-restic.env` 0600, berlaku tanpa recreate — lihat paragraf konfigurasi di atas); env `secrets/agent.env` di **wilayah preserved** tetap didukung sebagai fallback dan menuntut container **di-recreate** — `restart` tidak cukup karena `env_file` dibaca saat create.

**Tag snapshot.** Setiap snapshot membawa `rames-migration`, `migration:<id>`, `app:<name>`, `kind:volume|files`, dan `volume:<name>` (khusus volume). `migration:<id>` mengisolasi snapshot antar-migrasi; pull mencari snapshot berdasarkan tag itu, bukan hanya nama app.

**Alur `MigrationService::migrate`** (semua langkah dicatat `MigrationLog`):

1. **Preflight fail-fast** (tanpa efek samping): app ada; **target `local` ditolak** (dashboard bukan target deploy); `origin` managed (`folder`/`imported` ditolak); sumber ≠ target; server sumber/target dikenal & `enabled`; capability `migration_push` (sumber agent) / `migration_pull` (target agent) **fail-closed** dari registry; repo migrasi terkonfigurasi di control plane; target tidak bentrok nama/**domain baru**/host port/prefix container (bila `subdomain` masih FQDN turunan server sumber, bentrok diperiksa atas label hasil rebase + domain server target — §8m.19); bila data ikut, bind sumber lokal di luar direktori app ditolak. `--dry-run` berhenti di sini.
2. Catat rekaman `running`, ambil **lock per app**, snapshot state sumber untuk rollback. Bila `migration_id` diberikan launcher UI, rekaman `queued` yang sudah ada **diperbarui** (bukan diganti) sehingga `created_at` + langkah awal tetap terlihat di polling.
3. **Stop** app di sumber.
4. **Push** data dari sumber (volume `:ro`, berkas `<appDir>:/data:ro`) ke repo migrasi.
5. **Switch** `server_id` (atomik): `status=unknown`, `stage=migration`, `containers=[]`, `error=null`, `host_ports` dihapus. Bila `subdomain` masih FQDN turunan domain server sumber, nilai itu **dinormalkan menjadi label**; **seluruh slot SSL direset** (subdomain, domain utama, tiap alias — sertifikat tidak ikut pindah), sedangkan nama domain (`custom_domain`/`custom_domains[].domain`) tidak diubah (§8m.19).
6. **Deploy** di target — volume project dibuat **kosong**; artefak/compose dibuat di server target.
7. Bila data: **stop target → pull** (restore volume `:rw`, berkas) **→ start target**.
8. Tarik state eksekusi target.
9. **Remap riwayat/seleksi backup** volume yang benar-benar dipindahkan dari scope server sumber → server tujuan (`BackupSelection::remapBetweenServers`, `BackupRegistry::remapBetweenServers`). Kegagalan remap **tidak** menggagalkan migrasi — dilaporkan sebagai `warnings[]`. `include_data=false` **tidak** remap dan menambahkan warning "riwayat backup tetap di server sumber".
10. **Handover domain lama** (best-effort, hanya server sumber `kind=agent`): hapus vhost app lama di server sumber, lalu daftarkan FQDN lama sebagai Domain Parkir redirect 301 ke domain baru. Kegagalan = `warnings[]`, bukan kegagalan migrasi; rollback tidak membuat redirect (§8m.19).
11. Tandai rekaman + ringkasan `done`.

**Rollback.** Kegagalan **sebelum** switch: app sumber di-start kembali, tanpa teardown (tidak ada perubahan record). Kegagalan **setelah** switch: `server_id` dikembalikan, field state sumber + **`host_ports` kustom** dipulihkan dari snapshot internal, app sumber di-start, state ditarik ulang bila sumber agent, lalu target di-teardown kecuali `--keep-target-on-failure`. Record tetap `status=error` dengan `rolled_back=true` (tidak ada status `rolled_back` terpisah); CLI mencetak "gagal & di-rollback". Snapshot/data sumber **tidak pernah** dihapus — rollback hanya membaca repo. Bila switch sempat menormalkan `subdomain` dan/atau mereset slot SSL, rollback memulihkan FQDN lama + **seluruh** status slot (`ssl_*`, `custom_ssl_*`, `custom_domains[]`, `needs_ssl`/`custom_needs_ssl`) dari snapshot (`STATE_FIELDS`) dan **tidak** membuat redirect/vhost parkir.

**Lock & exit code.** Lock per app: `runtime/relocate/migrations/.lock.<appId>` (`flock` `LOCK_EX|LOCK_NB`, non-blocking). App `status=deploying` atau `stage=migration` ditolak sebagai sibuk. Pemetaan CLI: **0** = sukses/`--dry-run`; **1** = lock dipegang proses lain (pesan "Migrasi ditolak") atau kegagalan migrasi nyata; **2** = konfigurasi kurang/tidak sah (`--app`/`--to` kosong, preflight `InvalidArgumentException`, direktori/berkas lock tidak bisa disiapkan — masalah I/O/konfigurasi, bukan "app sibuk").

**Kebenaran path — WAJIB `--target /`.** Bind direktori app di helper adalah `<appDir>:/data`, sehingga snapshot berkas berisi path absolut `/data/<rel>` atau `/data` (mode direktori penuh). Restore **wajib** `--target /` agar hasilnya kembali ke `<appDir>/<rel>`. `--target /data` menghasilkan `<appDir>/data/<rel>` (dobel) dan **DILARANG**. Volume memakai `restoreVolume` (`--target / --delete --include /data`); berkas memakai `restorePaths` (`--target /`, include path yang sama, **tanpa** `--delete`) supaya path lain di direktori app tidak tersentuh — mode direktori penuh (`include_app_dir=true`) juga **tetap tanpa** `--delete` sehingga berkas lokal di luar snapshot tidak dihapus. `.git` dikecualikan pada mode `migrate` (bind-only) dan pada mode direktori penuh **hanya untuk app mode compose**; app berbasis repo Git **wajib membawa `.git`** (tanpa itu `AgentArtifactRepo::ensureRepoClone()` menolak direktori tujuan dan `LocalDeployer::rebuild()` gagal `git pull`). Mode direktori penuh **memuat** `node_modules`/`.next`/`vendor` bila ada (dampak ukuran snapshot & waktu push/pull — lihat §8m.17).

**Penolakan preflight (tanpa efek samping).** Target `local` (dashboard bukan target deploy — arah `local` → agent adalah `agentify`, §8m.18); `origin=folder`/`imported`; sumber = target; server tak dikenal/nonaktif/`base_url` cacat; capability tidak dilaporkan (perbarui agen lalu Test connection); repo migrasi server sumber belum dikonfigurasi (khusus sumber `local`, repo dashboard; agent memeriksanya saat job berjalan); nama app/domain/custom domain/host port/prefix container bentrok di target; bind absolut/`~`/variabel tak dikenal di luar direktori app — daftar path disebutkan, kecuali migrasi dijalankan `--no-data`. Opsi `allow_outside_binds` **tidak didukung** (ditolak eksplisit); data di luar direktori app harus dipindahkan manual atau gunakan `--no-data`. Sumber agent memeriksa bind luar saat job `migration_push` berjalan (dry-run hanya memberi warning).

**Status & rekaman.** `runtime/relocate/migrations/<id>.json` (via `JsonStore`, atomik + `flock`) memuat `migration_id`, `status` (`queued|running|done|error`), `app_id`, `name`, `from`, `to`, `include_data`, `keep_target_on_failure`, `created_at`, `started_at`, `steps[]`, `snapshots{volumes,files}`, `warnings[]`, `error`, `rolled_back`, `finished_at`; `<id>.log` mencatat satu baris per langkah (`[waktu] [stage] pesan`). Status `queued` hanya ditulis launcher UI sebelum worker mulai; CLI langsung menulis `running`. `MigrationLog::latestForApp()` mengembalikan rekaman terbaru satu app untuk polling. **Tanpa secret**: tidak ada passphrase/token/nilai env/isi snapshot.

**Belum ada.** Finalize/penghapusan sumber otomatis (teardown sumber manual), migrasi app `origin=folder`/`imported`, **retry otomatis** migrasi gagal, dan penyalinan container/Nginx/sertifikat. UI migrasi antar-agent **sudah ada** (kartu Server & Migrasi); **UI `agentify` belum ada** (CLI-only). Jangan menjanjikan salah satunya.

**Kriteria uji (§8m.15)**

`tests/MigrationServiceTest.php` (alur sukses stop→push→switch→deploy→pull→state; `--no-data`; rollback sebelum switch dan setelah switch + `server_id`/state/`host_ports` pulih; `--keep-target-on-failure`; folder/imported & server sama ditolak tanpa efek samping; repo belum dikonfigurasi & target tanpa capability ditolak; app `deploying`/`stage=migration` sibuk; lock konkuren, kegagalan setup/open lock = `InvalidArgumentException` bukan busy, lock dilepas saat sukses/gagal; dry-run tanpa lock/tulis; id unik), `tests/MigrationResticArgvTest.php` (push volume `:ro` + tag lengkap tanpa secret argv, tolak project berjalan sebelum restic, pull volume `--delete --include /data` hanya ke volume yang sudah ada, rencana berkas menolak bind luar/variabel tak dikenal, push berkas hanya path dalam + exclude `.git`, pull berkas tanpa `--delete` dan target `/` menghasilkan path app-relatif, mode direktori penuh: `push(..., true)` = satu target `/data`, app **mode compose** ⇒ `--exclude .git`, app **repo Git** ⇒ tanpa `--exclude` (`.git` ikut; `testFilesWholeAppDirectoryModeKeepsGitForRepoApp`), `pull(..., true)` tetap `--target /` + `--include /data` tanpa `--delete`, direktori app hilang ⇒ `RuntimeException` bukan `skipped`, mode default tanpa bind tetap `skipped`, tag unik & bentuk id divalidasi), `tests/MigrationAgentJobTest.php` (job push/pull diterima tanpa materialisasi artefak, `migration_id` salah/hilang ⇒ 400 tanpa job/spawn, `include_files`/`include_volumes`/`include_app_dir` non-boolean ⇒ 400, payload lama tanpa `include_app_dir` = `false`), `tests/MigrationEnvWiringTest.php` (empat key compose/.env.example, repo migrasi tidak dialiaskan ke repo volume/state, passphrase tidak dicontohkan bernilai, agent README menyebut wilayah operator + recreate), `tests/MigrationLauncherTest.php` (`targets()` mengecualikan sumber/`local`/nonaktif & melaporkan capability, `status()` menurunkan langkah terakhir + sanitasi dua server, sumber legacy `local` ditolak, migrasi `queued` menolak start kedua, preflight gagal tanpa rekaman/spawn, argv spawn (`--migration-id`, `--no-data`) + rekaman `queued`, spawn gagal ⇒ rekaman `error`), `tests/MigrationControllerTest.php` (ability `migrate` + rekaman `queued`, preflight ⇒ **422**, busy ⇒ **409**, status polling untuk `viewer`), `tests/MigrationServiceTest.php::testSuccessfulMigrationRemapsBackupScopesToTarget` (remap seleksi + riwayat backup ke server tujuan), `tests/BackupSelectionTest.php`/`tests/BackupRegistryTest.php` (`remapBetweenServers` hanya volume milik app, menolak scope `local`/sama). **Konfigurasi restic migrasi global & backup volume per server**: `tests/MigrationResticConfigTest.php` (normalisasi menolak kredensial/karakter kontrol, round-trip berkas 0600, `publicView()` tanpa secret, presedensi berkas atas env), `tests/MigrationResticStoreTest.php` (dokumen tunggal `migration`, `recordApply`/`reset`), `tests/ServerResticConfigTest.php` (field rahasia kosong dipertahankan, `restic_clear`, validasi repo, `sync()` default `init` & menolak server lokal tanpa jaringan), `tests/NginxResticControllerTest.php` (`POST /nginx/restic`: non-admin 404, simpan + dorong ke semua agent + redirect `?tab=restic`, galat per server ⇒ warning/`sync_error`, tanpa agent ⇒ simpan saja, JSON + clear, validasi 422), `tests/SchemaMigrationsV8Test.php` (tabel `restic_migration_settings`, idempoten, migrasi `servers.restic` → global + hapus key lama, dokumen global ada tidak ditimpa), `tests/ResticTabViewTest.php` (form global + ringkasan aman + escape + tab hanya bila ada di daftar), `tests/ServerBackupResticConfigTest.php` (field `backup_restic_*` tanpa `secret` lowercase, pertahankan nilai kosong, `publicView()` tanpa secret, `sync()` menolak lokal/belum lengkap), `tests/VolumeBackupResticConfigTest.php` (env-file round-trip 0600, `effective()` berkas di atas env + fallback, probe/init helper, rollback env-file saat gagal, service backup/restore memakai config berkas), `tests/AgentResticControllerTest.php` (tulis berkas tanpa membocorkan nilai, passphrase wajib saat pertama, aksi tak dikenal, endpoint volume `POST /system/volume-restic-config`/`/system/volume-restic-repo` menulis `secrets/agent-volume-restic.env` + rollback berkas saat init/probe gagal), `tests/ServerControllerTest.php` (simpan/push/clear/422; backup restic per server fail-fast + `synced_at`/`sync_error`), `tests/ProvisionInputTest.php`/`tests/ProvisionViewTest.php` (tanpa field restic di `/servers/provision`), `tests/ServerViewTest.php` (panel `#server-backup-restic-panel` hanya edit agent, tanpa nilai secret), `tests/AgentModeTest.php` (agent +2 route volume `/system/volume-restic-config` & `/system/volume-restic-repo`; dashboard net −1: `POST /nginx/restic` tanpa route restic per-server).

### 8m.16 Reconcile status app (pasca-restore)

`StateRestoreStatus::resetApps()` (§8m.13) sengaja mengosongkan state turunan seluruh app (`status=unknown`, `containers=[]`, `host_ports` dihapus, status SSL dibersihkan) karena dashboard baru tidak bisa membuktikan apa pun tentang host baru. Akibatnya `/apps` menampilkan semua app **Unknown** — termasuk kolom **Domain**, yang dibaca `AppPorts::hasHostPort()` dari `containers[].ports` — sampai ada job deploy/stop/start yang memicu penarikan state. `reconcile` menutup celah itu dengan pembacaan **read-only**: kelas `app\library\Relocate\ReconcileService`, CLI `cli/relocate.php reconcile`, alur teknis `ARCHITECTURE/05-06-monitoring-update-backup.md` §5.15c, runbook `../DETAILS.md#restore-dashboard-ke-server-baru-relokasi`.

**CLI**

```bash
php cli/relocate.php reconcile [--server=<id|local>] [--app=<id>] [--all] [--dry-run]
```

**WAJIB salah satu sasaran**: `--server` (id server agent atau `local`), `--app`, atau `--all`. Kombinasi `--server` + `--app` hanya sah bila app memang milik server itu (selain itu `failed` tanpa efek samping). `--dry-run` menghitung rencana (termasuk `skipped`) tanpa menulis apa pun — **nol tulis**, `updated_at` tidak berubah.

| Kondisi | Exit | Perilaku |
|---|---|---|
| Sukses, termasuk `--dry-run` dan `--all` tanpa app | **0** | Ringkasan dicetak (`sasaran`, `reconciled`, `unchanged`, `skipped`, baris per app) |
| Ada app `failed` | **1** | App lain tetap diproses; baris `failed:` ke stderr |
| Tanpa sasaran, atau `--server` tak dikenal / `kind` tak dikenal | **2** | Fail-fast **sebelum** satu app dibaca/ditulis (CLI memetakan `InvalidArgumentException`) |
| Opsi tidak dikenal | **1** | Usage ke stderr (aturan umum CLI, §8m.5) |

**Invarian read-only.** Tanpa job/HTTP tulis, tanpa `docker compose`, tanpa start/stop/remove container. Agent hanya dibaca lewat `GET /apps/{id}` (tanpa job, `AgentDeployer::appState()` → `AgentJobRunner::pullApp()`); server lokal hanya lewat Engine (`LocalDeployer::getContainers()` → `listContainersForProject()`). Pemilihan deployer tetap satu pintu `DeployerFactory::createFor()`.

**Jalur server agent** — salin **hanya state** dari proyeksi:

| Disalin (`AgentAppProjection::EXECUTION` + `ClaimService::SSL_FIELDS`) | **Tidak pernah** disalin (metadata control plane) |
|---|---|
| `status`, `stage`, `message`, `error`, `containers`, `deploy_history`, `ssl_status`, `ssl_stage`, `ssl_message`, `ssl_error`, `ssl_expires_at`, `custom_ssl_*` (bila ada di dokumen agent) | `name`, `server_id`, `env`, `ssh_key`, `subdomain`, `custom_domain`, `custom_domains`, `owner_id`, `origin`, `host_ports` (kecuali kosong — lihat di bawah) |

- **Proyeksi tidak ada** (agent menjawab 404 ⇒ `appState()` = `[]`, atau app belum pernah di-claim): app ditandai `status='unknown'`, `stage='unreconciled'`, `message` = "Proyeksi app tidak ditemukan di server agent — jalankan claim/adopt.", `error=null`, `containers=[]`; dicatat di `warnings[]`. Field lain (`deploy_history`, state SSL) **dibiarkan** apa adanya. Ini **warning, bukan `failed`** — app tetap sah di control plane (bisa saja memang belum diproyeksikan), dan exit tetap **0**.
- **Agent tak terjangkau / galat lain** (5xx, timeout, konfigurasi server cacat): app **tidak diubah sama sekali** dan masuk `failed` (pesan disanitasi `AgentError::sanitizeForServer()`); app berikutnya tetap diproses — satu server mati tidak menggagalkan seluruh run.

**Jalur server lokal** — baca container project app dari Engine: `containers` = hasil `getContainers($name)`; `status='running'` bila ada container berstatus `running`, selain itu `stopped` (termasuk project tanpa container); `stage=''`, `message=''`, `error=null`. **State SSL lokal tidak diubah** — status sertifikat tidak dapat diverifikasi tanpa membaca config Nginx/cert, dan menebaknya lebih buruk daripada membiarkannya. App tanpa nama ⇒ `failed` (nama project tidak bisa ditentukan).

**`host_ports` hanya bila kosong.** Di kedua jalur, `host_ports` (bentuk kanonik `{service,container,host}` + `protocol` untuk non-tcp) diisi dari `containers[].ports` **hanya bila field itu tidak ada/kosong**; duplikat dual-stack (IPv4 + IPv6 untuk pasangan port sama) dibuang dan urutan hasil deterministik (host → container → service). Rencana port yang sudah ada (hasil edit user/claim sebelumnya) **tidak pernah ditimpa** — `reconcile` bukan jalur perubahan port.

**Guard app sibuk (WAJIB).** App `status=deploying` atau `stage=migration` **dilewati sepenuhnya** — tidak dibaca dari server, tidak ditulis — dan dicatat di `skipped[{app,name,reason:'busy'}]` + `warnings[]`; **bukan** `failed` (exit tetap 0). Alasannya: menulis `status`/`stage`/`message` dari observasi container pada app yang sedang sibuk akan **menghapus penanda sibuk** sehingga deploy/migrasi kedua bisa lolos. `--dry-run` juga melaporkan `skipped`. Predikat sibuk sama dengan guard `MigrationService` (§8m.15).

**Ringkasan.** `{reconciled:int, unchanged:int, skipped[{app,name,reason}], failed[{app,name,error}], warnings[string], dry_run:bool, results[{app,name,server_id,status,changed,warning,skipped?,reason?}]}`. `reconciled` = app yang (akan) ditulis, `unchanged` = state sudah sama (idempoten: field yang nilainya sama tidak ditulis sehingga `updated_at` tidak tersentuh), `skipped` = app sibuk, `failed` = app yang tidak bisa dibaca/ditulis.

**Efek UI.** Kolom **Status** dan **Domain** di `/apps` kembali terisi karena `app/view/app/index.php` memakai `AppPorts::hasHostPort()` yang membaca `containers[].ports`; app tanpa port publish tetap "tanpa domain". Detail app menampilkan alert `alert-info` berisi `message` (untuk `stage=unreconciled` judulnya **Status belum diketahui**). **Subdomain/`custom_domain` tidak berubah** — reconcile tidak menyentuh metadata maupun vhost Nginx.

**Kapan dipakai — dan kapan bukan.**

| Pakai `reconcile` | Jangan pakai `reconcile` |
|---|---|
| Setelah `restore` (§8m.13): semua app `unknown`/`restored` | Sebagai pengganti **claim** app di server lama (§8m.14) — app lokal yang sebenarnya berjalan di server lain akan tampil `stopped` sampai di-claim |
| Setelah **agent di-reinstall** (store agent kosong ⇒ semua proyeksi hilang) | Sebagai pengganti **migrate** app beserta data (§8m.15) |
| Saat status dashboard **basi** (container diubah di luar dashboard, server sempat mati) | Untuk menerbitkan SSL, menulis vhost, atau men-deploy ulang app |

> **GOTCHA — `reconcile` tidak memproyeksikan app ke agent.** Bila agent menjawab 404, yang ditulis hanya penanda `unreconciled` + `host_ports` **tetap kosong** (tidak ada `containers`). Memicu job app-scoped (mis. simpan domain/subdomain — hanya bila app sudah punya host port — atau **Deploy Ulang**) membuat `AgentJobController` mem-`upsert` proyeksi app di agent; setelah itu `reconcile` lagi akan menyalin state sebenarnya. Untuk app yang belum pernah ada di agent, jalur yang benar tetap **claim/adopt** (§8m.14).

> **DILARANG** menjalankan `reconcile` pada app `deploying`/`stage=migration` dengan harapan "menyegarkan sementara" — guard busy sengaja melewatinya; jalankan setelah pekerjaan selesai.

**Kriteria uji (§8m.16)**

`tests/ReconcileServiceTest.php`: agent menyalin hanya EXECUTION + state SSL sambil mempertahankan metadata control plane dan mengisi `host_ports` (dedupe duplikat) hanya bila kosong; proyeksi 404 ⇒ `unknown`/`unreconciled` + warning tanpa `failed` dan tanpa mengosongkan `deploy_history`/SSL; galat agent menandai satu app `failed` (pesan tersanitasi) sementara app lain lanjut; `host_ports` eksisting tidak ditimpa dan container tanpa port publish membuat domain tersembunyi; lokal `running`/`stopped` (project kosong) + `host_ports`; Engine gagal ⇒ `failed`, app tidak berubah; subdomain/`custom_domain`/`host_ports` lama dipertahankan; `--dry-run` menghitung rencana tanpa menulis; filter `--server`/`--app`/`--all` (filter server lokal tidak menghubungi agent, sasaran tidak cocok ⇒ `failed` tanpa HTTP); app/server tak dikenal; guard busy (deploying & `stage=migration`) dilewati termasuk pada `--dry-run`, penanda sibuk utuh, app lain tetap direkonsiliasi; idempoten (run kedua `unchanged`); CLI: usage menyebut `reconcile`, tanpa sasaran/server tak dikenal ⇒ exit 2, `--all` tanpa app ⇒ 0, `--app` tak dikenal ⇒ 1.

### 8m.17 Konsolidasi app agent → local (DINONAKTIFKAN — referensi historis)

> **DINONAKTIFKAN (Fase 5a).** Kebijakan produk ditetapkan: dashboard = control plane, app hanya dijalankan di server `kind=agent`, scope `local` = **legacy read-only** (§7.14a). Karena itu `php cli/relocate.php localize` **selalu exit 2** dengan pesan *"localize dinonaktifkan: dashboard tidak lagi menjadi target deploy; gunakan server agent (agentify menyusul)"* — tidak ada server/store/HTTP yang disentuh. Arah resmi memindahkan app legacy `local` → agent adalah **`agentify`** (§8m.18, pengganti fitur ini). Isi bagian ini mendokumentasikan implementasi `LocalizeService` yang masih ada dan masih diuji sebagai **referensi**, **bukan** prosedur yang boleh dijalankan operator. Runbook lama di `../DETAILS.md` juga ditandai dinonaktifkan.

**Tujuan (historis).** Mengubah app milik server `kind=agent` yang menjalankan Docker **daemon yang sama** dengan dashboard menjadi app `local` (setara app baru dashboard) — tanpa memindahkan named volume. Nama project compose (`<nama app>`) tidak berubah, sehingga volume `com.docker.compose.project=<nama app>` yang sudah ada otomatis dipakai ulang deploy lokal; snapshot `kind:files` memuat **seluruh direktori app** (app mode compose: `.git` dikecualikan; app repo Git: `.git` **ikut**), bukan hanya daftar bind. Kelas: `app/library/Relocate/LocalizeService.php`; CLI: `cli/relocate.php localize`; alur teknis: `ARCHITECTURE/05-09-multiserver-operasional.md` §5.49; runbook: `../DETAILS.md#konsolidasi-app-dari-agent-ke-local-host-yang-sama`.

**Kapan dipakai — dan kapan bukan (historis).**

| Pakai `localize` | Jangan pakai `localize` |
|---|---|
| — **tidak ada lagi** kondisi yang sah: CLI menolak semua pemanggilan (exit 2) | Semua kondisi. App di host/daemon berbeda → `migrate` (§8m.15); app legacy `local` → `agentify` (§8m.18) |

**CLI**

```bash
php cli/relocate.php localize --server=<id> [--app=<id>] [--dry-run]
```

Perilaku di bawah adalah **implementasi historis** `LocalizeService::localize()` bila dipanggil langsung (tes); jalur CLI-nya sudah ditutup.

| Kondisi | Exit | Perilaku |
|---|---|---|
| **Setiap pemanggilan CLI `localize` (kebijakan Fase 5a)** | **2** | Pesan *"localize dinonaktifkan …"* ke stderr; tidak ada app/store/HTTP yang disentuh |
| (historis) Sukses, termasuk `--dry-run` | **0** | Ringkasan `localized`/`skipped`/`warnings` dicetak |
| (historis) Ada app `failed` (termasuk yang sudah di-rollback) | **1** | App lain tetap diproses; baris `failed:` ke stderr + catatan rollback |
| (historis) Tanpa `--server`, server tak dikenal/bukan agent/nonaktif, `--server=local`, capability `migration_push` belum dilaporkan, repo migrasi belum dikonfigurasi, atau setup lock gagal | **2** | Fail-fast sebelum satu app disentuh |
| (historis) Opsi tidak dikenal | **1** | Usage ke stderr (aturan umum CLI, §8m.5) |

**Prasyarat (historis — WAJIB bila fitur diaktifkan kembali).**

- **Satu host/daemon**: dashboard dan agent berbagi Docker Engine. Bukti formal di bawah; tanpa bukti, app ditolak.
- Server ada, `kind=agent`, `enabled`, `base_url` sah; capability `migration_push` terbaca dari **registry** (`servers.capabilities`, hasil Test connection) — fail-closed, bukan ditebak dari versi. Op `migration_push`/`migration_pull` juga wajib ada di `DeployWorkerLauncher::MODES` kode control plane (kesalahan implementasi ⇒ gagal tegas).
- Repo migrasi server **sumber/tujuan** terkonfigurasi (konfigurasi global **Config → Restic & S3** → berkas `secrets/agent-restic.env` di tiap agent, atau env fallback wilayah operator server itu) — bila tidak terkonfigurasi, push/pull gagal dan rollback dijalankan. Repo di `.env` dashboard hanya wajib bila **sumber = `local`** (control plane yang menjalankan restic); pada migrasi agent → agent, `.env` dashboard yang kosong **tidak** memblokir (`assertConfigured()` hanya dipanggil untuk sumber lokal).
- App **managed** (`origin` bukan `folder`/`imported`), milik server yang diminta, dan **tidak sibuk** (`status=deploying` atau `stage=migration|localizing`).
- Tidak ada bentrok di scope `local`: nama app, domain (subdomain/utama/alias), dan prefix container. Host port **tidak** diperiksa di preflight — port dialokasikan ulang dari rentang server `local`.
- Tidak ada bind di luar direktori app. Pemeriksaan ini dilakukan `MigrationFiles::assertMovable()` **saat push** (bukan preflight `--dry-run`): path absolut/`~`/variabel tak dikenal menggagalkan push **sebelum** switch ⇒ app agent di-start kembali, record utuh (bukan rollback data). Berlaku juga pada mode direktori penuh.
- **Agent mendukung `include_app_dir` (WAJIB diperbarui)**: `localize` mengirim `include_app_dir=true` pada `migration_push` (seluruh direktori app). Field ini **belum punya gate kapabilitas/versi** — Test connection hanya membuktikan op `migration_push` ada di `capabilities`. Agent lama mengabaikannya dan menjalankan mode bind-only: app tanpa `volumes:` (mis. `build: .`) menghasilkan `files.status=skipped`/snapshot kosong; `LocalizeService::assertFilesTransferred()` **fail-fast** tepat setelah push dengan pesan **"Agent &lt;id&gt; melewati pengiriman berkas app (status: skipped) — agent kemungkinan masih versi lama (belum mendukung include_app_dir). Perbarui kode agent di server itu lalu ulangi localize."** ⇒ app agent di-start kembali, record `error`, **tanpa** switch/pull/deploy. Perbarui agent lalu jalankan **Test connection** sebelum `localize`; **jangan menormalkan `skipped`** sebagai hasil wajar.

**Cakupan berkas (WAJIB dipahami).** Pada host yang sama pun root app **agent** (`<apps_path agent>/<name>`) ≠ root app **lokal** (`<apps_path dashboard>/<name>`), dan container dashboard hanya me-mount `${PWD}` (direktori instalasi dashboard) — jadi menyalin langsung dari direktori agent tidak mungkin. Snapshot restic lewat agent adalah satu-satunya jalur, dan daftar bind saja tidak cukup karena compose app bisa **tidak punya `volumes:`** (build context Next.js `build: .`). Karena itu push **dan** pull memakai mode direktori penuh: satu target `/data` (container path); app mode compose: `.git` dikecualikan, app repo Git: `.git` **ikut** (snapshot bertambah sebesar riwayat `.git`), sedangkan `node_modules`/`.next`/`vendor` **ikut** bila ada (dampak ukuran snapshot & waktu push/pull — pertimbangkan pemangkasan artefak build sebelum `localize` bila repo migrasi sempit). Pull memakai `restorePaths($snapshot, '/', ['/data'])` **tanpa** `--delete`; direktori app yang tidak ada/`dir` tak diketahui adalah **galat** (bukan `skipped`).

> **DILARANG — membuang `.git` direktori app repo, atau mengandalkan restore untuk membersihkan direktori tujuan.** App berbasis repo Git **wajib** membawa `.git` saat dipindahkan antar-scope: `AgentArtifactRepo::ensureRepoClone()` menolak direktori yang bukan clone git (HTTP 500 "sudah ada dan bukan clone git (tanpa remote `.git`)") dan `LocalDeployer::rebuild()` menjalankan `git pull`. Sebelum perbaikan `MigrationFiles::backupExcludes()`, `localize` app repo ikut kehilangan `.git` — rebuild app `renkeu` di agent A gagal sampai `.git` dipulihkan manual. **Penangkal**: jangan menambah `--exclude .git` untuk app repo (biaya yang diterima: snapshot bertambah sebesar riwayat `.git`); bila direktori tujuan sudah berisi clone/sisa lama, restore **tanpa** `--delete` **tidak** membersihkannya (mis. `.git/index.lock` basi bisa menggagalkan `git pull`) — bersihkan manual atau arsipkan direktori sebelum migrasi; verifikasi `git -C <appDir> remote -v` menunjuk `repo_url` setelah pull.

**Bukti same-host (historis — WAJIB diimplementasi, sebelum efek samping).**

| Bukti | Sumber lokal (Engine host ini) | Sumber agent | Gagal ⇒ |
|---|---|---|---|
| Nama container project | `DockerClient::listContainersForProject(<nama app>)` (nama container dari `Names[0]`) | `GET /apps/{id}` → `containers[].container_name` proyeksi agent | Tidak ada container project lokal, state agent kosong tanpa nama container, atau **himpunan nama berbeda** ⇒ app `failed`, **tanpa** stop/push/switch/tulis rekaman |
| Nama volume project | `DockerClient::listVolumesForProject(<nama app>)` (label `com.docker.compose.project`) | `GET /volumes?project=<nama app>` (`AgentDeployer::getProjectVolumes()`) | Daftar volume berbeda (termasuk kosong vs ada) ⇒ app `failed`, tanpa efek samping |

Galat **konektivitas** (Engine lokal tak terbaca, agent tak terjangkau) dilempar sebagai kegagalan tersendiri dengan pesan yang menyebut sumbernya (agent disanitasi `AgentError::sanitizeForServer()`) dan app masuk `failed` — **tidak** disamarkan sebagai "bukan host/daemon yang sama". Pesan mismatch hanya dipakai untuk perbedaan nama container/volume.

**Alur apply (berurutan per app; downtime terjadwal sejak langkah 1 sampai deploy lokal selesai).**

| # | Langkah | Detail | Gagal ⇒ |
|---|---|---|---|
| 1 | Stop app di agent | job agent `stop` | Belum ada perubahan record ⇒ app di-start kembali bila stop sudah berhasil |
| 2 | `migration_push` **files-only + seluruh direktori app** | `include_volumes=false, include_files=true, include_app_dir=true` → snapshot `migration:<id>` berisi `/data` (seluruh direktori app; app compose: `.git` dikecualikan; app repo Git: `.git` ikut). Direktori app hilang/tak diketahui ⇒ galat (tidak pernah `skipped`). Hasil `skipped`/snapshot kosong ⇒ `assertFilesTransferred()` fail-fast (agent lama) | Sebelum switch: start agent, record `error` (`rolled_back=false`), tanpa switch |
| 3 | Switch ke `local` (atomik, satu `AppStore::update`) | `server_id=local`, `status=unknown`, `stage=localizing`, `containers=[]`, `host_ports` dihapus; metadata (`subdomain`, `custom_domain(s)`, `primary_*`, `container_prefix`, SSL, `limits`, `env`, `repo_url`) **dipertahankan** | Sesudah switch: rollback penuh |
| 4 | Hapus container sumber | Engine lokal: stop bila `running` + `removeContainer(force=true, removeVolumes=false)`. **Volume & network tidak pernah dihapus** | Rollback |
| 5 | Siapkan direktori app lokal + pull berkas | `AppDirectory::of()` dibuat bila belum ada; `migration_pull` files-only + `include_app_dir=true` (`--target /`, `--include /data`, **tanpa** `--delete`); hasil `skipped`/snapshot kosong ⇒ `assertFilesTransferred()` fail-fast | Rollback (direktori tidak dihapus) |
| 6 | Alokasi host port dari rentang `local` + tulis override | Port lama dipertahankan bila masih di rentang & bebas; selain itu `PortManager::suggestPort()`. `PortOverrides` menulis override, `compose_files` + `host_ports` diperbarui, dokumen deploy memakai container sintetis agar vhost ditulis dengan port baru | Rollback |
| 7 | Deploy lokal | `LocalDeployer` via `DeployerFactory` — vhost Nginx ditulis ulang | Rollback |
| 8 | Verifikasi + tarik state lokal | Container wajib `running` (selain itu galat); `localState()` membaca Engine (`containers`, `status`), lalu `syncHostPorts()` | Rollback |
| 9 | Remap entri backup | Kunci `{serverId}::{volume}` → `{volume}` hanya untuk volume app ini (lihat di bawah) | **Warning**, bukan rollback |

**`host_ports` vs kenyataan.** Setelah deploy, `syncHostPorts()` membandingkan metadata `host_ports` rencana dengan port yang **benar-benar dipublikasikan** container (`containers[].ports`). Perbandingan **toleran protokol** karena `AppContainers::fromEngineRows()` tidak membawa tipe port: pasangan `service|container|host` yang sama ⇒ tidak ada warning dan entri rencana (lengkap dengan `protocol`, mis. UDP) dipertahankan. Bila host benar-benar berbeda, metadata **mengikuti kenyataan** (protokol rencana dipertahankan) dan operator menerima warning bahwa vhost Nginx mungkin perlu ditulis ulang/reload. Rencana port juga punya jalur fallback: bila direktori app belum ada di host dashboard (mis. `--dry-run`) atau compose tidak memuat port, rencana disusun dari metadata `host_ports`/`containers[].ports` state agent **dengan warning**.

**Rollback.**

| Titik gagal | Perilaku |
|---|---|
| Sebelum switch (stop/push) | App agent di-`start` kembali; **tidak ada** perubahan record, rekaman tetap ditulis `status=error` + `rolled_back=false` |
| Setelah switch (container/port/pull/deploy/verifikasi) | `server_id` kembali ke agent + field state (`status`, `stage`, `message`, `error`, `containers`, `deploy_history`, SSL) dan `host_ports` asli dipulihkan, `stage=localizing_rollback`; container lokal dihapus **tanpa volume**; agent di-`deploy` lalu di-`start`; state agent ditarik kembali. Bila state belum tersalin: `status=unknown` + warning. App **tidak** dibiarkan mati |
| Direktori app lokal | **Tidak dihapus** saat rollback — pada host yang sama path itu kemungkinan berisi data bind app agent; menghapusnya justru kehilangan data |

**Remap backup.** `BackupSelection::remapToLocal($serverId, $volumes)` dan `BackupRegistry::remapToLocal($serverId, $volumes, $appId, $appName)` memindahkan kunci `{serverId}::{volume}` → `{volume}` **hanya** untuk volume app ini (hasil bukti same-host). Kunci tujuan yang **sudah ada tidak ditimpa** (`skipped`, `reason=target_exists`) agar jadwal/mode/riwayat di scope `local` tidak hilang; registry juga menolak entri ber-`app_id`/`app_name` berbeda (`app_mismatch`). Entri server/app lain tidak dibaca-tulis. Kegagalan remap menjadi **warning** — data app sudah aman, jangan rollback hanya karena metadata jadwal.

**Lock & idempotensi.** Lock per app `runtime/relocate/migrations/.lock.<appId>` (direktori yang sama dengan migrasi, `flock LOCK_EX|LOCK_NB`): dipegang proses lain ⇒ app `skipped`; setup direktori/berkas lock gagal ⇒ `InvalidArgumentException` ⇒ CLI **exit 2** (konfigurasi, bukan "sibuk"). Lock selalu dilepas di `finally`. `--dry-run` tidak mengambil lock dan tidak menulis apa pun. Run kedua setelah sukses tidak menemukan app di server agent lagi (record sudah `local`) sehingga tidak ada efek ganda. Rekaman: `runtime/relocate/localize/<runId>.json` + `.log` (tanpa secret; hanya nama app/container/volume dan nomor port).

**Batasan.**

- **Agen lama & `include_app_dir` (WAJIB diperhatikan)**: field `include_app_dir` **tidak punya gate kapabilitas/versi** (gate lama hanya memastikan op `migration_push` ada). Agent lama mengabaikannya (payload tetap sah karena opsional, default `false`) dan menjalankan mode bind-only. `LocalizeService::assertFilesTransferred()` memeriksa hasil push **dan** pull setelah masing-masing langkah: `status=skipped` atau `snapshot` kosong ⇒ `RuntimeException` dengan pesan **"Agent &lt;id&gt; melewati pengiriman/pemulihan berkas app … agent kemungkinan masih versi lama (belum mendukung include_app_dir) …"**. Gagal di push ⇒ app agent di-start kembali, record `error`, `rolled_back=false` (belum switch); gagal di pull ⇒ rollback penuh. Penangkal: perbarui agent + Test connection sebelum `localize`, dan uji pada satu app lebih dulu. Jangan menormalkan `skipped`/snapshot kosong sebagai hasil wajar.
- **Agen lama & `include_volumes`**: agen yang belum mengenal `include_volumes` tetap menjalankan perilaku lama (ikut snapshot named volume) meski control plane mengirim `false`. Ini **hanya snapshot berlebih** di repo migrasi — tidak ada penghapusan volume, tidak ada data berubah, dan `localize` sisi lokal tetap tidak memanggil `MigrationVolumes`. **Belum ada gate versi khusus** untuk flag ini; gate lama (capability `migration_push` fail-closed) tetap berlaku.
- **`localize` bukan pengganti `migrate` lintas host** (§8m.15): bukti same-host gagal ⇒ tidak ada jalur paksa/flag bypass. Data volume pada host berbeda harus disalin lewat repo migrasi.
- App `origin=folder`/`origin=imported` **tidak** bisa dilokalkan; bind di luar direktori app menggagalkan push (lihat prasyarat).
- **UI localize & finalize belum ada**: pembersihan proyeksi/artefak di sisi agent setelah app menjadi `local` tetap manual (mis. hapus proyeksi app di agent bila agent itu akan dipensiunkan).
- **`RAMES_RUNTIME_PATH`** hanya override **path runtime** (default `base_path/runtime`; dibaca `config/app.php` → `app.runtime_path`). Nilainya dipakai tes agar worker tidak menulis `runtime/` nyata — **DILARANG** dijadikan setelan produksi umum; ia tidak mengubah path data/DB/apps.

**Kriteria uji (§8m.17)**

`tests/LocalizeServiceTest.php`: bukti same-host menolak nama container/volume berbeda tanpa efek samping (tanpa HTTP, tanpa tulis rekaman, `server_id` utuh); galat Engine dilaporkan sebagai konektivitas (bukan mismatch); alur sukses mempertahankan metadata + `ssl_*`/`limits`/`env`, memakai volume lama (setiap remove `no-volumes`), urutan stop→push→hapus container→pull→deploy→state, port lokal dialokasikan dari rentang `local` + override ditulis; **app compose `build: .` tanpa `volumes:` dilokalkan dengan mode seluruh direktori app** (push & pull `include_app_dir=true`, `include_volumes=false`, base compose ada di direktori lokal setelah pull); **push `skipped`/snapshot kosong (agent lama) ⇒ fail-fast setelah push** — pesan memuat `include_app_dir`/`versi lama`/`status: skipped`, app agent di-start kembali, `rolled_back=false`, tanpa switch/pull; **pull `skipped` ⇒ fail-fast setelah pull + rollback** sebelum alokasi port/deploy; `syncHostPorts` menyesuaikan metadata + warning vhost, toleran UDP, fallback rencana port dari state agent (direktori belum ada / compose tanpa port) dengan warning; gagal push sebelum switch ⇒ start agent & record utuh; gagal deploy setelah switch ⇒ rollback `server_id`/state/agent deploy+start, container lokal dibersihkan dua kali tanpa volume; remap backup tidak menimpa target, menghormati `app_mismatch`, dan tidak menyentuh entri app/server lain; guard sibuk (`deploying`, `stage=migration`, `stage=localizing`, folder/imported) ⇒ `skipped` tanpa I/O; lock konkuren ⇒ `skipped`, setup lock gagal ⇒ `InvalidArgumentException`; `--dry-run` nol tulis/nol hapus; lock dilepas setelah sukses/gagal.
`tests/LocalizeWorkerIncludeVolumesTest.php` (subproses worker nyata dengan kelas probe): `include_volumes=false` ⇒ `MigrationVolumes` **tidak dipanggil** dan `result.volumes=[]`; flag absen ⇒ default `true`; `include_files=false` tetap melewati berkas; `RAMES_RUNTIME_PATH` mengarahkan log deploy ke temp.
`tests/CliRelocateClaimTest.php`: usage memuat `localize --server=`, **setiap** pemanggilan `localize` ⇒ exit 2 dengan pesan "dinonaktifkan" (tanpa server/server tak dikenal/`--server=local`), app `failed` ⇒ exit 1, `--dry-run` tanpa app ⇒ exit 0 (perilaku historis `LocalizeService` tetap diuji `tests/LocalizeServiceTest.php`).
`tests/MigrationAgentJobTest.php`: validasi payload `migration_id`/`include_files`/`include_volumes`/`include_app_dir` (non-boolean ⇒ 400 sebelum job/spawn; payload lama tanpa field ⇒ `false`).

### 8m.18 Agentify — pindahkan app legacy `local` → server agent (Fase 5b)

**Tujuan.** Memindahkan **satu** app legacy scope `local` (sisa instalasi lama, §7.14a) ke server `kind=agent` yang menunjuk **host/Docker daemon yang sama**, beserta berkas direktori app-nya. Ini kebalikan `localize` (§8m.17, dinonaktifkan) dan **pengganti resminya**. Named volume **tidak dipindahkan dan tidak pernah dihapus**: nama project compose (`<nama app>`) tidak berubah, sehingga volume `com.docker.compose.project=<nama app>` di daemon yang sama dipakai ulang deploy agent. Yang dikirim lewat repo migrasi adalah **seluruh direktori app** (`include_app_dir=true`) karena root app agent (`<apps_path agent>/<name>`) ≠ root app lokal (`<apps_path dashboard>/<name>`) meski host/daemon sama. Downtime terjadwal: sejak stop lokal sampai deploy agent selesai. Kelas: `app/library/Relocate/AgentifyService.php` + helper bersama `RelocationSupport` (§4.3); CLI: `cli/relocate.php agentify`; alur teknis: `ARCHITECTURE/05-09-multiserver-operasional.md` §5.51; runbook: `../DETAILS.md#memindahkan-app-legacy-lokal-ke-server-agent-agentify`.

**CLI**

```bash
php cli/relocate.php agentify --app=<id> [--server=<id>] [--dry-run]
```

- `--app=<id>` **wajib**; tanpa itu ⇒ exit 2.
- `--server=<id>` **opsional**: tanpa flag, server agent diturunkan dari **bukti same-host**; tepat satu kandidat dipakai otomatis, lebih dari satu ⇒ wajib `--server=<id>`. Bila diisi, nilainya divalidasi silang dengan bukti (harus cocok).
- `--dry-run` berhenti setelah preflight + rencana port: **tanpa** lock, rekaman, tulis, atau hapus.

| Kondisi | Exit | Perilaku |
|---|---|---|
| Sukses, `--dry-run`, atau app `skipped` (sibuk/lock dipegang) | **0** | ringkasan `agentified`/`skipped`/`failed`/`warnings`; `skipped` bukan kegagalan |
| Ada app `failed` (termasuk yang sudah di-rollback atau galat konektivitas Engine/agent) | **1** | baris `failed:` + catatan rollback ke stderr |
| Konfigurasi/preflight tidak sah: app tidak ada, bukan app legacy `local`, `origin=folder`/`imported`, tidak ada kandidat server agent, **bukti same-host tidak cocok**, >1 kandidat tanpa `--server`, `--server=local`/non-agent/nonaktif, capability `migration_pull` belum dilaporkan, repo migrasi belum dikonfigurasi, rencana port tak bisa dialokasikan, bind di luar direktori app, setup **lock** gagal (I/O) | **2** | fail-fast **sebelum** satu efek samping; pesan actionable tanpa secret |
| Opsi tidak dikenal | **1** | usage ke stderr (aturan umum CLI, §8m.5) |

**Prasyarat (WAJIB).**

- **Dashboard & agent versi commit ini.** Op `migration_push`/`migration_pull` wajib ada di `DeployWorkerLauncher::MODES` (kesalahan implementasi ⇒ gagal tegas) dan `AgentVersionGate::check($server, 'migration_pull')` harus lolos.
- **Capability `migration_pull` terbaca dari registry** (`servers.capabilities`, hasil **Test connection**) — fail-closed; capabilities kosong/lama ⇒ exit 2 dengan pesan "perbarui agen lalu Test connection". **DILARANG** menebak dari nomor versi.
- **Agent mendukung `include_app_dir`.** `agentify` mengirim `include_app_dir=true` pada `migration_pull` **setelah** `server_id` dipindah; agen lama mengabaikannya ⇒ hasil pull `skipped`/snapshot kosong ⇒ `RelocationSupport::assertFilesTransferred()` fail-fast ⇒ **rollback penuh** (bukan "snapshot kecil"). Perbarui agen + Test connection lebih dulu; *gate kapabilitas khusus `include_app_dir` belum ada* (§12).
- **Repo migrasi ketiga terkonfigurasi** di server **sumber dan tujuan** (konfigurasi global **Config → Restic & S3** → `secrets/agent-restic.env` di tiap agent, atau env fallback wilayah operator server itu) dan **sama** untuk keduanya; passphrase wajib identik. Repo `.env` dashboard hanya wajib bila sumber = `local` (`MigrationRepo::assertConfigured()` hanya dipanggil untuk sumber lokal).
- App **legacy lokal**: `PlacementPolicy::isLegacyLocal()` benar (`server_id` kosong/`local`) dan `origin` bukan `folder`/`imported`.
- App **tidak sibuk**: `status=deploying` atau `stage=migration|localizing|agentifying` ⇒ `skipped` (bukan `failed`).
- **Tidak ada bind di luar direktori app** — diperiksa `MigrationFiles::assertMovable()` **di preflight** (berlaku juga pada `--dry-run`), bukan saat push.
- Nama app, domain (subdomain/utama/alias), dan prefix container **tidak bentrok** di scope server agent. Host port **tidak** diperiksa di preflight: dialokasikan ulang dari rentang port server agent.
- App lokal memang berjalan sebagai project compose di **Engine host ini** (ada container) — app legacy yang container-nya sudah hilang harus di-`reconcile` lebih dulu.

**Bukti same-host (gerbang WAJIB, sebelum efek samping — juga pada `--dry-run`).**

| Bukti | Sumber Engine lokal (host ini) | Sumber server agent | Tidak terbukti ⇒ |
|---|---|---|---|
| Nama container project | `DockerClient::listContainersForProject(<nama app>)` (`Names[0]`) | `containers[].container_name` di state app | himpunan nama berbeda ⇒ **exit 2** (sarankan `reconcile`); tanpa container ⇒ **exit 2** |
| Nama volume project | `DockerClient::listVolumesForProject(<nama app>)` | `AgentDeployer::getProjectVolumes(<nama app>)` (`GET /volumes?project=`) | daftar berbeda (termasuk kosong vs ada) ⇒ **exit 2** |

Galat **konektivitas** (Engine lokal tak terbaca, agent tak terjangkau) dilempar sebagai galat tersendiri yang menyebut sumbernya (pesan agent disanitasi `AgentError::sanitizeForServer()`) ⇒ **exit 1** — **tidak** disamarkan sebagai "bukan host/daemon yang sama".

**Alur apply (urutan aktual; semua langkah dicatat di rekaman run).**

| # | Langkah | Detail | Gagal ⇒ |
|---|---|---|---|
| 1 | Stop app lokal | `LocalMigrationSide::stop()` (deployer lokal) | start lokal kembali, tanpa switch (`rolled_back=false`) |
| 2 | `migration_push` **direktori penuh** | `include_app_dir=true`, `include_volumes=false` → snapshot `migration:<id>` `kind:files`; app repo Git membawa `.git`, app mode compose `.git` dikecualikan; `node_modules`/`.next`/`vendor` ikut. Hasil `skipped`/snapshot kosong ⇒ `assertFilesTransferred()` fail-fast | start lokal kembali, tanpa switch |
| 3 | Switch `server_id` → agent (atomik, satu `AppStore::update`) | `status=unknown`, `stage=agentifying`, `message`, `error=null`, `containers=[]`, `host_ports` dihapus; metadata (`container_prefix`, `primary_*`, subdomain/custom domain, SSL, `limits`, `env`, `repo_url`) dipertahankan | rollback penuh |
| 4 | Hapus container project lokal | `RelocationSupport::removeProjectContainers()`: stop bila `running` lalu `removeContainer(force=true, removeVolumes=false)`, **tanpa** hapus network | rollback |
| 5 | Alokasi host port rentang agent | rencana port dihitung ulang **di dalam lock** dari dokumen app **sebelum** switch; port terpakai scope server diambil dari `AppPorts::usedOn(AppStore::all(), $serverId)`; port lama dipertahankan bila masih di rentang & bebas; pasangan `service+container` (tcp+udp) berbagi satu host port; `writeAgentPorts()` menulis `compose_files` gaya agent + `host_ports` (override port dibangkitkan **agent**, bukan control plane) | rollback |
| 6 | `migration_pull` di agent | `include_app_dir=true`, `include_volumes=false` → direktori app agent (`--target /`, tanpa `--delete`); hasil `skipped`/kosong ⇒ `assertFilesTransferred()` fail-fast (pesan menyebut agen lama/`include_app_dir`) | rollback |
| 7 | Deploy agent | `AgentDeployer` (vhost/SSL ditulis di host agent) lalu state eksekusi diterapkan | rollback |
| 8 | Verifikasi + sinkron `host_ports` | wajib `status=running` (selain itu galat); `RelocationSupport::syncHostPorts()` membandingkan metadata dengan port yang **benar-benar** dipublikasikan — toleran protokol (UDP dipertahankan), host berbeda ⇒ metadata mengikuti kenyataan + **warning** vhost mungkin perlu ditulis ulang | rollback |
| 9 | Remap backup + reconcile state | kunci `{volume}` → `{serverId}::{volume}` lalu field state diterapkan dari dokumen terbaru | **warning**, bukan rollback |

**Rollback.**

| Titik gagal | Perilaku |
|---|---|
| Sebelum switch (stop/push) | app lokal di-`start` kembali; record utuh; rekaman `status=error`, `rolled_back=false` |
| Setelah switch (container/port/pull/deploy/verifikasi) | `server_id=local`; field state + `host_ports` asli dipulihkan dari snapshot internal; `compose_files` lama dikembalikan; `stage=agentifying_rollback`; container agent dibersihkan **tanpa volume**; deploy + start lokal; state lokal ditarik (fallback: baca Engine). Bila state belum tersalin ⇒ `status=unknown` + warning |
| Container agent saat rollback | `AgentDeployer::teardown()` dengan daftar volume project **saat ini** sebagai `preserve_volumes` (bukan `-v`); daftar volume tak terbaca ⇒ teardown **tidak** dijalankan (lebih aman meninggalkan container daripada menebak) — bersihkan manual **tanpa** menghapus volume |
| Direktori app lokal | **tidak** dihapus — pada host yang sama ia bisa memuat data bind app |

**Remap backup.** `BackupSelection::remapToServer($serverId, $volumes)` dan `BackupRegistry::remapToServer($serverId, $volumes, $appId, $appName)` memindahkan entri `{volume}` → `{serverId}::{volume}` hanya untuk volume app ini (hasil bukti same-host). Kunci tujuan yang **sudah ada tidak ditimpa** (`target_exists`), entri ber-`app_id`/`app_name` berbeda dilewati (`app_mismatch`), entri server/app lain tidak dibaca-tulis. Kegagalan remap = **warning** (data app sudah aman; jangan rollback hanya karena metadata jadwal).

**Lock & rekaman.** Lock per app `runtime/relocate/migrations/.lock.<appId>` — **direktori lock yang sama** dengan `migrate`/`localize` sehingga satu app tidak bisa diproses dua alur sekaligus. Lock dipegang ⇒ `skipped`; setup direktori/berkas lock gagal ⇒ `InvalidArgumentException` ⇒ exit 2. Rekaman `runtime/relocate/agentify/<runId>.json` + `.log` (atomik, best-effort) memuat `from/to`, `status` (`running|done|error`; `planned` hanya di ringkasan `--dry-run`, rekaman tidak ditulis), `steps[]`, `proof{containers,volumes}`, `plan.ports`, `snapshots`, `warnings[]`, `error`, `rolled_back`, `finished_at` — **tanpa secret** (hanya nama app/container/volume dan nomor port).

**Batasan & risiko (WAJIB dibaca sebelum menjalankan).**

- **Snapshot besar**: seluruh direktori app ikut (app repo Git **termasuk `.git`**; `node_modules`/`.next`/`vendor` ikut). Perhitungkan ruang repo migrasi + waktu push/pull sebagai bagian downtime. **DILARANG** membuang `.git` untuk "menghemat" (deploy/rebuild agent menolak direktori tanpa remote `.git`, GOTCHA no. 91).
- **Agen lama tanpa `include_app_dir`**: pull `skipped` terjadi **setelah** switch ⇒ rollback penuh (app lokal di-deploy+start ulang, container agent dibersihkan tanpa volume). Perbarui agen + Test connection sebelum mencoba.
- **Sertifikat SSL tidak dipindahkan.** Pada host yang sama berkas certbot host sudah ada dan vhost ditulis agent, tetapi penulisan vhost memakai `host_ports` **baru** (rentang port server agent ≠ rentang lokal) — periksa/reload Nginx agent dan uji HTTPS secara manual setelah agentify.
- **Preflight ketersediaan direktori app agent (`POST /apps/check`) tidak dipanggil** oleh `agentify`; direktori stale di root app agent baru terdeteksi saat `migration_pull`/deploy (gagal ⇒ rollback). Bersihkan/arsipkan direktori target lebih dulu bila app dengan nama sama pernah ada di agent.
- **Alokasi port antar-app mengandalkan lock per app**, bukan lock global: dua `agentify` app berbeda yang berjalan bersamaan dapat menghitung port dari snapshot `apps` yang sama. Jalankan agentify **berurutan** (satu app per waktu) untuk menghindari bentrok host port.
- App `origin=folder`/`origin=imported` tidak bisa di-agentify; UI agentify & finalize/pembersihan artefak lokal **belum ada** (CLI-only). `localize` tetap dinonaktifkan (§8m.17).

**Kriteria uji (§8m.18)**

`tests/AgentifyServiceTest.php`: alur sukses memindahkan **seluruh direktori** tanpa volume, `include_app_dir=true`/`include_volumes=false` pada push & pull, urutan stop→push→switch→hapus container→port→pull→deploy→state, port dialokasikan dari rentang server agent, metadata dipertahankan (`testSuccessfulAgentifyMovesFullDirectoryWithoutVolumesAndAllocatesAgentPort`); bind di luar direktori app ditolak sebelum stop (`testBindOutsideAppDirectoryIsRejectedBeforeStoppingAnything`); app non-legacy ditolak tanpa I/O (`testNonLegacyAppIsRejectedWithoutAnyIo`); himpunan volume berbeda ⇒ mismatch host/daemon (`testDifferentVolumeSetIsRejectedAsHostDaemonMismatch`), galat konektivitas agent & Engine dilaporkan terpisah (`testAgentConnectivityErrorIsReportedAsConnectivityNotMismatch`, `testEngineConnectivityErrorIsReportedSeparately`); deploy agent gagal ⇒ rollback ke `local` + container agent dibersihkan tanpa volume (`testAgentDeployFailureRollsBackToLocalAndCleansAgentWithoutVolume`); pull `skipped` (agen lama) ⇒ fail-fast + rollback (`testPullSkippedByOldAgentFailsFastAndRollsBack`); `host_ports` diselaraskan dari container nyata + warning (`testHostPortsAreReconciledFromActualAgentContainersWithWarning`); `--dry-run` nol tulis/hapus (`testDryRunDoesNotWriteOrDeleteAnything`); app sibuk ⇒ `skipped` tanpa I/O (`testBusyAppIsSkippedWithoutIo`); setup lock gagal = konfigurasi, lock konkuren = `skipped` (`testLockSetupFailureIsConfigurationError`, `testPerAppLockRejectsConcurrentAgentifyAsSkipped`); remap backup tidak menimpa target agent (`testBackupRemapDoesNotOverwriteAgentTargets`). `tests/CliRelocateClaimTest.php`: usage memuat `agentify --app=<id>`, `agentify` tanpa `--app` ⇒ exit 2, app tak dikenal ⇒ exit 2.

### 8m.19 Normalisasi Domain Pasca-Migrasi (`normalize-domains`)

**Tujuan.** App yang sudah dipindah server tidak boleh tetap memakai FQDN turunan domain server **sumber** (domain efektif tidak berpindah), dan FQDN lama tidak boleh menjadi 404 tanpa pengalihan. Fitur ini menormalkan record lama + menata vhost + menyiapkan redirect.

**Aturan produk.**

- `subdomain` yang masih FQDN turunan domain server **sumber** dinormalkan menjadi **label**; domain efektif mengikuti server tempat app sekarang. `custom_domain`/`custom_domains[]` **tidak** pernah diubah (domain milik user).
- **Normalisasi record** (`normalize-domains`) mereset slot SSL **subdomain** (`ssl_status=disabled`, field `ssl_*` null, `needs_ssl=false`) karena sertifikat lama terikat FQDN lama; slot custom/alias tidak disentuh perintah ini. **Migrasi** mereset **seluruh** slot SSL (subdomain, domain utama, tiap alias) karena sertifikat host-local tidak ikut pindah. User menerbitkan ulang dari tab Domain & SSL.
- FQDN yang **bukan** turunan domain server mana pun (termasuk domain khusus user) **tetap dihormati** — tidak ada tebakan.
- Vhost ditulis di server app **saat ini**; vhost app lama di server **sumber** dihapus **hanya** bila sumber `kind=agent` (agar tidak ada dua `server_name`). Sumber `local` tidak didukung: host dashboard tidak disentuh dan operator mendapat peringatan.
- **Guard host-local**: worker `cli/deploy.php` menjalankan `SslStateGuard` **sebelum** menulis vhost — slot `active` yang sertifikatnya tidak ada di host itu dinonaktifkan (domain tetap) + warning ke log/`stage=ssl`. Guard hanya berlaku untuk app ber-`server_id=local` (host worker); worker control plane melewati app server agent agar metadata SSL (`custom_domains[]`) tidak ditimpa `disabled` ke agent. Vhost yang ditulis worker server agent dijamin bersih; jalur lokal yang memanggil `LocalDeployer::writeNginxConfig()` **langsung** (mis. `DomainRepairService` di host dashboard) tidak melewati guard.
- FQDN lama didaftarkan sebagai **Domain Parkir** mode `redirect` **301** ke domain baru di server sumber. Skema tujuan `https` bila SSL custom domain utama `active` **atau** SSL subdomain lama `active`; selain itu `http`. Sertifikat entri parkir diterbitkan best-effort hanya bila SSL subdomain lama aktif — kegagalan SSL = peringatan, redirect tetap dibuat.
- **Semua kegagalan pasca-sukses migrasi = warning**, bukan kegagalan migrasi. Migrasi yang gagal/rollback tidak membuat redirect dan mengembalikan `subdomain`/SSL lama.
- **Wajib DNS**: redirect hanya bekerja bila domain lama masih mengarah ke server sumber. Bila DNS sudah dipindah, hapus/abaikan entri parkir dan andalkan DNS baru.
- **Idempoten**: menjalankan ulang tidak mengubah apa pun (record sudah berlabel ⇒ tidak terdeteksi); entri parkir yang sudah ada dilaporkan, tidak ditulis ulang.

**CLI (data lama / perbaikan manual)**

```bash
php cli/relocate.php normalize-domains [--app=<id>] [--dry-run] [--no-redirect] [--rewrite-vhosts]
```

- Tanpa `--app` = semua app; `--dry-run` hanya mencetak rencana per app (aksi normalisasi, tulis vhost, hapus vhost, redirect) tanpa menulis apa pun.
- `--no-redirect` melewati pembuatan Domain Parkir (mis. redirect ditangani infrastruktur lain).
- `--rewrite-vhosts` menulis ulang vhost **semua app target** (atau hanya `--app`) walau tidak ada rebase — jalur pemulihan setelah restore/migrasi lama: pada server agent tulisan itu memicu `SslStateGuard` sehingga blok 443 basi dibersihkan dan reload Nginx yang tadinya gagal total pulih. Best-effort (gagal ⇒ warning "jalankan Deploy Ulang"); `--dry-run` hanya merencanakan.
- **Exit code**: `0` = selesai/tidak ada record; `1` = opsi/argumen tidak sah atau kegagalan nyata; `2` = `--app` menunjuk app yang tidak ada (kesalahan konfigurasi).
- Ringkasan memuat daftar rencana/hasil per app + `warnings[]`; tidak memuat token/secret.

**Batasan.** Record dengan FQDN turunan server lain yang **domain dasarnya sama** (domain efektif tidak berubah) sengaja dilewati untuk normalisasi/redirect (vhost tetap ditulis ulang bila `--rewrite-vhosts`); tidak ada penghapusan DNS otomatis, tidak ada redirect untuk sumber `local`, dan CLI tidak men-deploy ulang app (bila vhost gagal ditulis, jalankan Deploy Ulang/Rebuild). Status SSL di control plane untuk domain utama/alias bisa tertinggal `active` sampai diterbitkan ulang (proyeksi agent: metadata control plane menang), tetapi vhost **agent** tetap aman karena guard menegakkan per job; jaminan guard **tidak** berlaku untuk jalur lokal yang menulis vhost langsung di host dashboard.

Alur teknis: `ARCHITECTURE/05-03-domain-ssl-subdomain.md` §5.6d, `ARCHITECTURE/05-09-multiserver-operasional.md` §5.48a, `ARCHITECTURE/05-08-multiserver-core.md` §5.53.

**Kriteria uji (§8m.19)**

`tests/SubdomainRebaseTest.php` (sufiks terpanjang, label/FQDN asing dihormati, prefix tak sah, fallback domain lokal `APP_DOMAIN`), `tests/DomainRepairServiceTest.php` (normalisasi + vhost + redirect, dry-run tanpa efek samping, idempoten, `--no-redirect`, kegagalan tulis vhost = warning, domain dasar sama dilewati, app tak dikenal), `tests/OldDomainRedirectorTest.php` (https/http, SSL gagal = warning, sudah terparkir tidak melempar), `tests/MigrationServiceTest.php` (`testSuccessfulMigrationRebasesSubdomainFqdnToLabel`, `testRedirectorReceivesOldAndNewEffectiveDomainsAfterRemovingSourceVhost`, `testFailedMigrationRollsBackSubdomainAndSkipsRedirect`, reset semua slot SSL saat switch + rollback memulihkannya), `tests/SslStateGuardTest.php` (slot aktif tanpa sertifikat dinonaktifkan + warning, cert ada ⇒ tidak disentuh, domain utama & alias, `custom_needs_ssl` dimatikan, idempoten, app tanpa SSL, issuer seam), `tests/DomainRepairServiceTest.php` (`--rewrite-vhosts`: app tanpa rebase, semua app, dry-run, gagal ⇒ warning).

## 9. Environment Variables (`.env`)

Daftar lengkap, default, dan komentar ada di **`../DETAILS.md#konfigurasi-env`**; jangan menduplikasi tabel di sini. Yang mengikat: **namespace terpisah dan DILARANG dicampur** — `VOLUME_BACKUP_*`/`RESTIC_*`/`AWS_*` (volume app) vs `DB_BACKUP_*`/`RAMES_DB_*` (SQLite dashboard) vs `RESTIC_STATE_*`/`STATE_BACKUP_*` (backup **state dashboard**/relokasi, §8m — `RESTIC_STATE_PASSWORD_FILE` berbeda dari `RESTIC_PASSWORD_FILE`) vs `RESTIC_MIGRATION_*`/`MIGRATION_*` (migrasi app antar-server fase 4a, §8m.15 — repo/passphrase **ketiga**) vs `BACKUP_*` (usang). **Rahasia tidak pernah di repo/log/UI**: `AGENT_TOKEN`, `BILLING_DUITKU_API_KEY`, kredensial S3, passphrase restic; token/PEM agent tidak ditampilkan ulang. Agent membaca env-nya sendiri (`secrets/agent.env`, 0600); control plane tidak mengirim kredensial lewat **payload job** — pengecualian sempit: konfigurasi restic migrasi per server dikirim lewat endpoint agent ter-token `POST /system/restic-config` dan ditulis ke `secrets/agent-restic.env` (§8m.15). `ADMIN_EMAIL` wajib di **setiap** server yang menerbitkan sertifikat. `APP_DOMAIN`/`PORT_RANGE_*` adalah sumber kebenaran server `local`; `servers.domain`/`port_range` untuk server agent. Perubahan env butuh **recreate** container (bukan restart) karena dibaca saat start; berkas `secrets/agent-restic.env` yang ditulis dashboard **tidak** (dibaca ulang setiap operasi restic). `RAMES_MODE=dashboard|agent`; tanpa `AGENT_TOKEN` di mode agent, route agent tidak didaftarkan (fail-closed).

## 10. Struktur Direktori

Struktur rinci ada di `./ARCHITECTURE.md` dan `../DETAILS.md#struktur-direktori-ringkas`. Invarian: data domain hanya di SQLite dalam named volume `rames`; berkas JSON lama hanya bukti impor (tidak dihapus). `database/keys/`, `database/env/`, `database/restic/password` tetap berkas terpisah dengan izin ketat. `apps/{name}` = artefak app (compose + override), bukan sumber kebenaran metadata. `runtime/**` = cache/status/log/transfer (boleh dibangun ulang, tidak ikut backup DB). `templates/<slug>/` = aset repo katalog; `database/parked/` = konten parkir (di luar snapshot DB). Unit systemd & script host (`host/`) dikelola installer; agent tidak memasang timer backup.

## 11. Security Considerations

- **Password** bcrypt; tidak pernah plaintext di store/log/UI. Session Webman; **CSRF wajib untuk semua mutasi** (pengecualian hanya callback pembayaran & proxy Adminer, keduanya path-presisi).
- **Otorisasi sebelum efek samping**; akses tidak sah = **404**; satu pintu `AppAccess`/`BackupAccess`/`ServerAccess`; tombol tersembunyi bukan pengaman.
- **DILARANG command shell string**: semua proses eksternal array + `bypass_shell` (`ProcessRunner`). Command yang exit code-nya dibaca wajib lewat `SigchldGuard`.
- **Spawn worker**: gunakan `DetachedWorker` (`pcntl_fork` + `pcntl_exec`, tanpa shell) karena `proc_open` + `proc_close` memblokir request sampai worker selesai. `proc_open` hanya untuk proses yang memang ditunggu.
- **SQL** hanya lewat `SqliteStore`/klien internal dengan parameter binding; tidak ada string SQL dari input.
- **Path traversal**: semua path dinormalisasi (`PathGuard`, `realpath`); nama entri bebas `/` dan awalan `-`; id parkir regex ketat; ekstrak arsip anti zip-slip.
- **Secret**: tidak ada di repo, log, UI, payload job, argv, atau respons JSON; berkas kredensial 0600; respons/temp Adminer 0600. **Satu pengecualian disengaja**: secret TOTP setup 2FA tampil sekali di kartu setup `/profile` (dan kode pemulihan plaintext sekali setelah aktivasi/regenerasi) karena user harus memindainya — di luar itu rahasia 2FA tidak pernah dirender (§6.4).
- **File manager** berjalan `docker exec -u 0` (konsekuensi diterima; batas ability `files` + audit); hanya container berjalan; bukan akses volume langsung.
- **Nginx**: dashboard hanya menulis direktori config terbatas; config invalid memblokir reload host ⇒ alur transaksional + rollback wajib; Nginx mentah dari user dilarang.
- **Domain parking**: konten HTML tepercaya admin; CRUD/SSL admin-only; validasi ulang saat render; id aman sebelum filesystem. Aksi tulis (vhost, konten, certbot) **hanya** di server agent lewat job `parked_*` — payload hanya penanda (tanpa path filesystem/kredensial), agent menurunkan path & kredensial dari konfigurasinya sendiri. Entri legacy `local` read-only; dashboard tidak lagi menulis Nginx/menjalankan certbot untuk domain parkir.
- **Callback publik**: HMAC-SHA256 + amount + idempotensi; tanpa data sensitif di respons; API key disanitasi.
- **Multi-server**: TLS pinning (bukan `verify=false`); token tidak ditampilkan ulang; port 8443 hanya untuk control plane; grant server tidak membuka data user lain; id server tak dikenal ≡ bukan milik user.
- **Penempatan**: `PlacementPolicy` satu sumber; penolakan terjadi **sebelum** efek samping (spawner/controller/library), UI `disabled` hanya lapisan kedua; proyeksi agent ber-`server_id=local` **DILARANG** digerbangi di worker `cli/deploy.php` (§7.14a).
- **Billing**: gerbang kredit bukan otorisasi; admin exempt; transfer app ke admin menghentikan app agar tidak ada pemakaian gratis.
- **Rate-limit login**: belum diterapkan (§8f); jangan mengekspos dashboard ke internet publik tanpa itu.
- **Log/UI**: jangan mencetak environment worker/proses; sanitasi galat agent sebelum ditulis.

## 12. Future Work

Sisa pekerjaan **aktual** (yang sudah selesai tidak dicantumkan):

- **Gateway Docker generik `/docker/*`** di agent — saat ini operasi per-resource memakai route khusus.
- **Gate kapabilitas `include_app_dir` / `include_volumes`** — `agentify` (§8m.18) dan `localize` (§8m.17) mengirim field itu, tetapi `AgentVersionGate`/`GET /version` belum melaporkannya sebagai capability: agen lama hanya terdeteksi **setelah** job berjalan (pull `skipped` ⇒ fail-fast + rollback pada `agentify`). Gate eksplisit akan memindahkan kegagalan itu ke preflight. **Sudah selesai (bukan sisa)**: `agentify` (§8m.18) — pemindahan app legacy `local` → server agent beserta direktori app pada host/daemon yang sama, pengganti `localize` yang dinonaktifkan.
- **Finalize migrasi app antar-server (relokasi fase 4a)** — pemindahan app + data **sudah ada** lewat `php cli/relocate.php migrate` maupun UI kartu Server & Migrasi (§8m.15); yang belum: penghapusan/teardown **sumber** otomatis setelah verifikasi, migrasi app `origin=folder`/`origin=imported`, dan retry otomatis. `claim` (§8m.14) tetap hanya menyelaraskan **record** app yang sudah berjalan. **Gate kapabilitas/versi `include_volumes`/`include_app_dir` belum ada** (relevan bila `localize` diaktifkan kembali): agen lama tetap ikut snapshot volume meski diminta files-only (hanya snapshot berlebih) dan agen lama mengabaikan `include_app_dir` (snapshot bukan seluruh direktori app).
- **Pemisahan tegas proyeksi agent vs app legacy `local` di worker** — proyeksi app di agent menormalkan `server_id` ke `local`, sehingga gate `PlacementPolicy` **tidak boleh** dipasang di `cli/deploy.php` (§7.14a). Sebelum gate semacam itu ditambahkan, worker butuh penanda eksplisit (mis. `origin`/mode runtime) yang membedakan proyeksi agent dari legacy lokal.
- **Pembersihan sisa mode Folder project** — `?mode=folder`, `GET /api/local-projects`, dan env `LOCAL_PROJECTS_*` masih ada untuk kompatibilitas app legacy; endpoint/route/allowlist itu perlu dihapus setelah tidak ada app folder lama yang perlu dibaca (§7.2d).
- **Purge volume server agent** — belum ada op/job; `purge_orphans` lokal-only, baris agent `can_purge=false`.
- **Field volume agent** (driver/mountpoint/dibuat) — kontrak `GET /backups/volumes` masih `{name, project, app_id, orphaned}`; ukuran volume dibaca lewat endpoint terpisah `GET /system/volume-usage`.
- **Higienitas pesan galat worker** — `apps.error`/log deploy, `log_tail` template pull, dan log billing `AppStopper` masih bisa memuat galat agent mentah.
- **Snippet Nginx mentah per app (Lapis B)** dan **lock per-app** untuk penyimpanan rute bersamaan; guard rollback belum mencakup jalur tulis config langsung (domain/SSL).
- **Monitoring historis/alerting** dan **log viewer SSE + buffer historis**.
- **Billing**: refund/void top-up, rate limiting khusus top-up, rekonsiliasi berbasis riwayat Docker `StartedAt` untuk menutup under-count saat dashboard mati.
- **Rootless Podman** sebagai pengganti Docker socket.
- **Domain parking**: penempatan per server agent (Fase 5c) **sudah ada** — sisa: notifikasi/validasi "agent siap" sebelum submit (agent non-online masih bisa dipilih), artefak konten terpisah untuk `parked_html` agar isi halaman tidak ikut rekaman job, backup konten terintegrasi lintas host, SSL wildcard, alias `www` otomatis, dan penyegaran `ssl_expires_at` setelah renewal. Detail §8j.11/§8j.12.
- **Permission granular per-resource** (di luar 4 role tetap).
- **Rate limiting login** (§8f) dan **pagination daftar app** (`SITES_PER_PAGE`) — belum diimplementasikan, bukan fitur yang sudah ada.
