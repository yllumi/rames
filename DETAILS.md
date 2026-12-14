<p align="center">
  <img src="https://image.web.id/images/logo-rames.png" alt="Rames Logo" width="140">
</p>

# Rames — Detail Lengkap

> Dokumen ini memuat **seluruh detail** Rames: instalasi manual langkah demi langkah, konfigurasi `.env`, multi-server, backup, keamanan, dan troubleshooting. Untuk ringkasan cepat, lihat [`README.md`](./README.md).

**Rames** — dashboard manajemen deployment berbasis Docker (mirip cPanel sederhana) untuk mengelola **app** yang di-deploy dari repo Git berisi `docker-compose.yml`. Dibangun dengan **Webman (PHP 8.1+)** dan berjalan di dalam **container Docker**; reverse proxy memakai **Nginx native di host**.

> Spesifikasi kebutuhan: [`docs/SPECS.md`](./docs/SPECS.md) · Struktur & cara kerja: [`docs/ARCHITECTURE.md`](./docs/ARCHITECTURE.md)

## Fitur

- **Autentikasi** — login/logout berbasis session, password bcrypt, multi-user dengan role global (admin/member) + kepemilikan & sharing app per user (viewer/operator/owner; SPECS §7.7). Setiap user dapat **mengubah password sendiri** di halaman **Profil** (`/profile`): wajib memasukkan password saat ini dan password baru minimal 6 karakter. Bila password (termasuk admin) hilang, jalur darurat host: `php webman passwd:reset <username>` (`docker exec -it rames-webman php webman passwd:reset admin`) — hanya hash password yang diganti (SPECS §6.3). Setiap user juga dapat **mengaktifkan verifikasi dua langkah (2FA TOTP)** dari halaman yang sama — opt-in, memakai aplikasi authenticator, dilengkapi 10 kode pemulihan sekali pakai; jalur darurat host `php webman 2fa:reset <username>` (SPECS §6.4).
- **Manage Users** — tambah/hapus user, ganti password user lain dari `/users` (password sendiri lewat halaman **Profil**).
- **App Management** — buat app dari URL repo Git, alokasi host port (dapat dipilih saat konfirmasi create) dengan deteksi konflik & saran otomatis; setelah app jadi, yang dapat diedit dari dashboard adalah **port container** (host port tetap, §5.12b). Daftar `/apps` punya **filter Nama / Domain / Owner** lewat query string (filter **Owner** admin-only); filter digabung AND dengan tab scope (`Semua`/`Milik Saya`/`Dibagikan`) & filter server (SPECS §8e); semua kontrol filter berada dalam **satu toolbar** di bawah tab scope, sedangkan aksi utama **Create App** tetap di header.
- **Deploy otomatis** — clone repo → parse `docker-compose.yml` → tulis override port → `docker compose up -d --build` → kumpulkan info container → generate config Nginx.
- **Background worker** — deploy/rebuild berjalan async (proses terpisah) dengan status yang bisa di-*poll* dari UI.
- **Reverse proxy** — tiap app otomatis mendapat subdomain `{name}.{APP_DOMAIN}`; subdomain bisa **diganti** (label sendiri, terpisah dari nama app) lewat tab **Domain & SSL** (SPECS §7.11).
- **Custom domain & domain tambahan** — app bisa diberi **satu domain utama** (subdomain bawaan redirect 301 ke sana) plus **maks 20 domain tambahan/alias** yang melayani app **langsung** (tanpa redirect; app memilih tenant dari header `Host`). SSL terbit **per domain**, bukan SAN.
- **Domains & SSL** — satu halaman **`/domains`** dengan dua tab: **Semua Domain** (tabel domain app + domain parkir beserta status & aksi SSL) dan **Domain Parkir** (CRUD). Halaman terbuka untuk **semua user login** (baris app disaring kepemilikan; baris parkir + seluruh aksi kelola/SSL parkir **admin-only** ⇒ 404). Domain parkir menyajikan **halaman statis** (mode `html`, berkas `{PARKED_ROOT}/{id}/index.html` **di server agent**) atau **redirect** 301/302 (path & query dipertahankan), dengan `www` sebagai entri terpisah + opsi **tambah www**. Sejak **Fase 5c**, domain parkir **wajib dipasang di server agent** pilihan operator (dashboard = control plane: vhost Nginx, berkas halaman, dan certbot dijalankan di server itu); entri lama `server_id='local'` bersifat **read-only** (hanya hapus record). SSL Let's Encrypt berlaku untuk domain app **maupun parkir**, dan `PARKED_ROOT` harus absolut di **host agent** agar Nginx host itu bisa membaca berkasnya (SPECS §8j, ARCHITECTURE §5.38/§5.38a/§5.52, runbook [Memasang domain parkir di server agent](#memasang-domain-parkir-di-server-agent)).
- **SSL otomatis (Let's Encrypt)** — aktifkan SSL **per domain** lewat `/domains` (tab **Semua Domain**): subdomain app, custom domain (bila di-set, app tampil **satu baris per domain** — domain utama `serve`, tiap domain tambahan `serve` berlabel `(domain tambahan)`, subdomain `redirect` — dengan SSL per slot), dan domain parkir. Certbot dijalankan di dashboard, blok `listen 443 ssl` di-render sendiri; klik **Aktifkan SSL** berjalan **tanpa reload halaman** (baris diperbarui via polling JSON selama `pending`, fallback tanpa JS tetap bekerja). `GET /ssl` dialihkan **302 → `/domains`** (SPECS §8a, ARCHITECTURE §5.36).
- **Reload Nginx dari dashboard** — tombol "Reload Nginx" + auto-reload setelah set custom domain, deploy/rebuild, dan aktivasi SSL (via Docker socket).
- **Branding (rebranding dashboard)** — halaman **Config** kini bertab (**Update Rames** | **Nginx** | **Template** | **Branding**); admin dapat mengganti **nama brand** (1–32 karakter) dan **logo** dashboard di tab **Branding**, atau menekan **Kembalikan ke default** (nama `Rames` + logo bawaan). Logo: PNG/JPEG/WebP maks **512 KB** (SVG/GIF ditolak); perubahan langsung berlaku di brand sidebar, judul tab browser, dan halaman **login**. Data tersimpan di SQLite (`branding_settings`) + berkas logo di direktori DB (named volume `rames`), sehingga ikut bertahan saat update dashboard (SPECS §7.16).
- **Container management** — daftar container per app, aksi Rebuild / Stop / Start / Delete.
- **Metrik per-app (tab Info)** — detail app menampilkan CPU & memori (grafik rolling **5 menit** yang dirakit di browser + nilai used/limit/%) serta **total storage app** (volume project + writable layer container; image bersama tidak dihitung) — diperbarui otomatis selama halaman terbuka, tanpa histori tersimpan; app di server agent diukur di server itu (SPECS §8d.1, ARCHITECTURE §5.13a).
- **Database manager (Adminer)** — halaman `/database` membuka **Adminer** yang disajikan helper internal Rames **tanpa port publik** (di balik login + hak akses app, ability `database` = operator ke atas): daftar container MySQL/MariaDB, tombol **Kelola →**, kredensial terisi otomatis bila terdeteksi (kalau tidak, form login Adminer muncul dengan Server ter-prefill). Dump/import besar diarahkan ke **Volume/backup** atau tab **Terminal** (proxy dibatasi ≤30 detik & ukuran respons; SPECS §7.10).
- **File manager container** — jelajah berkas, unggah multi-berkas, unduh, edit teks, buat berkas baru, buat folder, rename, pindah, hapus, dan ekstrak `.zip`/`.tar.gz` **di dalam container app** dari dashboard (tab **Container**, tombol `Files` + ikon folder; ability `files` = operator ke atas, hanya untuk container yang berjalan; operasi berjalan sebagai root di dalam container; SPECS §7.9). Untuk app di **server agent**, seluruh operasi dijalankan **di server itu** (Docker Engine host control plane tidak disentuh); transfer berkas streaming dengan plafon **64 MiB** (ARCHITECTURE §5.29).
- **Backup volume harian ke S3 (restic)** — volume Docker milik app di-backup harian ke object storage (S3) via **restic** (inkremental + dedup + enkripsi + retensi per volume: mode **Snapshot** menyimpan versi harian/pekanan, mode **Sync** hanya 1 snapshot terbaru): container database didump logis (tanpa downtime), volume lain di-snapshot (stop → snapshot → start). Restore dari UI di halaman `/backups` (SPECS §8h). Volume yang sudah dihapus (app dihapus total) tetap dapat dipulihkan dari tab **Arsip** (admin) — restore ke volume baru atau unduh dump `.sql`. Penyimpanan snapshot **berbayar kredit** (per GB/bulan, minimum 1 GB per app; lihat **Biaya backup** di bagian backup).
- **Batas resource per service** — admin menetapkan batas maksimum CPU & memori tiap service app (hard limit per service, ditulis ke override compose); user lain melihat nilainya read-only. Saat **create**, semua user login dapat memilihnya lewat **penggeser** (slider) dalam plafon — owner/member dibatasi plafon billing, admin tanpa plafon (kapasitas host).
- **Kredit, deposit & penagihan resource (role member)** — app milik user `member` ditagih pemakaian CPU/RAM per jam dari **saldo kredit** — plus **biaya penyimpanan snapshot backup** (default 1.000 kredit/GB/bulan — dapat di-override per server, minimum 1 GB per app, diakru hanya saat container app terbukti hidup **di server app**; SPECS §7.12): meteran per tick, tagihan otomatis awal periode berikutnya, dan saldo negatif ⇒ app owner **dihentikan otomatis** (kebijakan `stop`). Kredit diisi **deposit manual admin** (halaman `/credits`) atau **top-up mandiri via Duitku** (inquiry → redirect → callback tervalidasi HMAC-SHA256; dibuka lewat **modal** di halaman Kredit; kanal pembayaran ditampilkan **terkelompok per jenis** — Virtual Account/E-Wallet/QRIS/Retail, urutan kanonik dari server). Form email notifikasi kini di halaman **Profil** (`/profile`). Admin **bebas kredit penuh** (aktor admin **tidak pernah** diblokir gerbang) dan **app milik admin bebas kredit** — tidak diakru, tidak ditagih, dan tidak dibatasi plafon CPU/RAM untuk siapa pun; app yang di-*share* tetap ditagih ke **owner**; owner/member memilih CPU/RAM saat create dalam plafon admin (plafon hanya ditegakkan untuk member). Gerbang kredit mengecualikan aktor exempt (admin) & pemilik exempt (app milik admin) lebih dulu, lalu menilai aktor `member` (wajib bersaldo) dan owner/pembayar bila berbeda — aturan yang sama juga ditegakkan di worker deploy async (identitas aktor diteruskan ke proses worker; urutan penilaian **aktor → pembayar/owner** dengan pengecualian exempt yang sama — admin/app milik admin — jadi controller & worker tidak berbeda putusan, sedangkan pemanggil lama tanpa aktor membuat worker menilai **hanya owner**); sehingga **member tanpa saldo tetap diblokir** untuk app miliknya, dan operator member tetap diblokir bila owner member kekurangan saldo. App berjalan yang dialihkan ke pemilik bebas tagihan (admin) **dihentikan otomatis** — termasuk saat user pemilik dihapus (app-nya dialihkan ke admin) — agar tidak ada pemakaian gratis; admin tetap bisa menyalakannya kembali (app itu **tetap** diakru & akan dihentikan lagi bila kebijakan `stop` berlaku, jadi bukan jalur gratis). Bila billing/top-up dimatikan, deposit manual tetap berfungsi; bila top-up belum aktif (mis. kredensial belum diisi), **admin** melihat alasannya di halaman Kredit (SPECS §7.12).
- **Multi-server (control plane + agent)** — dashboard bisa mengendalikan server tambahan: kode & image sama, peran runtime dibedakan `RAMES_MODE`; server agent = eksekutor tanpa UI di port TLS sendiri (`8443`, self-signed + pinning fingerprint), deploy dikirim sebagai job async (polling status & log). Halaman **Servers** (admin-only) untuk Add Server + Test connection; keunikan nama/port/container/subdomain **per server**; app lama tetap di server `local`. Per app di server agent, **Nginx/SSL** (F2), **log & terminal** (F3a), **file manager** (F3b), **monitoring resource** (F3c), **database/Adminer + network & volume project** (F3d), dan **backup/restore/dump volume** (F4a) semuanya dijalankan **di server itu** — host control plane tidak pernah mengeksekusi resource server lain. **Metering & tagihan** (F4b) juga sadar-server: akrual menuntut bukti container hidup **di server pemilik app** (`UsageProbe`; server `local` ⇒ Engine host, server agent ⇒ `GET /monitor/containers` server itu, **satu pembacaan per server per tick**), dan server yang tak terjangkau ⇒ app-nya **dilewati** + alasannya dicatat (interval terlewat tidak ditagih kemudian — tanpa akrual ganda). UI: `/monitor` menampilkan kartu **per server** (daftar server disaring di server: non-admin hanya server yang menaungi app miliknya — grant pemilihan server **tidak** membuka metrik host tanpa app terlihat), filter/pemilih server di `/apps`, `/networks`, `/volumes`, `/backups` untuk **admin atau member pemegang grant** ([Member yang boleh memilih server](#member-yang-boleh-memilih-server)), kolom **Server** di `/database`, badge **server** di detail app. **Tarif per server** dapat di-override pada baris registry ([Tarif khusus server](#tarif-khusus-server)). Backup/restore volume app server agent berjalan sebagai job di server itu dengan kredensial S3/restic **milik server itu** (riwayat di control plane ter-scope `server_id`). Op **tingkat server** juga dijalankan di sana: tarik image template per server, **Perbarui agen** dari `/servers` (gerbang versi/kapabilitas), dan **restore arsip volume**; hasil `db_dump` diunduh **bertahap** dari server itu. Lihat [Menambah server kedua](#menambah-server-kedua) (SPECS §2a/§7.10/§7.14/§8d/§8h.12/§8h.13).
- **Data per server (F4 sebagian)** — backup/restore/dump volume app server agent dijalankan **di server itu** (job agent) dengan kredensial S3/restic milik server itu; riwayat backup di control plane ter-scope `server_id` sehingga dua server boleh punya volume bernama sama. **Metering & tagihan per server (F4b)** juga mendarat: akrual menuntut **bukti container hidup di server app** (`UsageProbe`), server tak terjangkau ⇒ dilewati + dicatat (tanpa akrual ganda), baris `usage` menyimpan `server_id` (SPECS §7.12). Jadwal backup terjadwal kini **fan-out per server** dari timer control plane (satu clock; agent tidak punya timer) dengan exit code `cli/backup.php run` per volume/server, dan hasil dump agent diunduh bertahap + dibatasi retensinya. Sisa: **purge/penghapusan volume server agent** belum punya op di agent (purge tetap lokal-only & dilaporkan eksplisit), baris volume agent menampilkan `—` untuk driver/mountpoint/dibuat (ukuran kini diukur Engine server itu), dan risiko higienitas pesan galat worker/log (SPECS §8h.13).
- **Keamanan dasar** — CSRF token, eksekusi command bebas injection (`array` + `bypass_shell`), validasi input ketat, data domain di SQLite (transaksi atomik), cache JSON dengan file locking (`flock`).
- **Basis data dashboard (SQLite) + backup berkala** — app/user/billing/seleksi+riwayat volume disimpan di satu berkas SQLite (`rames.sqlite`) dalam named volume **`rames`** (tidak hilang saat `git clean`/update). Snapshot `VACUUM INTO` harian + retensi, impor otomatis **sekali** dari `database/*.json` lama, dan restore dari UI/CLI (kartu **Database dashboard (SQLite)** di `/backups`, admin). Lihat [Basis data dashboard (SQLite)](#basis-data-dashboard-sqlite) (SPECS §8i).
- **Rekam error** — error JS yang tidak tertangani dan exception server 5xx direkam ke SQLite dashboard, dikelompokkan per fingerprint, dengan halaman `/errors` (admin-only) untuk triage status/hapus. Tanpa SaaS; rahasia diredaksi sebelum disimpan. Lihat [Rekam Error](docs/ARCHITECTURE/05-10-fitur-lain.md#543-rekam-error-error-klien--exception-server-5xx) (SPECS §7.18).

## Tech Stack

| Komponen | Pilihan |
|---|---|
| Backend | Webman (PHP 8.1+) — HTTP server non-blocking |
| Container runtime | Docker + Docker Compose |
| Reverse proxy | Nginx native di host (dashboard hanya menulis file config) |
| Storage | **SQLite** (`rames.sqlite` di named volume `rames`) untuk data domain; **JSON + `flock`** untuk cache runtime |
| Parsing YAML | `symfony/yaml` |
| Docker Engine API | `guzzlehttp/guzzle` (hand-rolled via unix socket) |
| Environment | `vlucas/phpdotenv` |

## Prasyarat (Host)

- **Sistem operasi:** installer otomatis mendukung **Ubuntu 22.04/24.04** (utama) dan **Debian** (fallback), arsitektur `x86_64`/`aarch64`. Bila Docker Engine + Compose v2, Nginx, atau certbot belum terpasang, installer memasangnya otomatis.
- Docker Engine + Docker Compose plugin **v2.6+** (memakai tag YAML `!reset`) — daemon harus punya **BuildKit** (Docker Engine 23+), karena image dashboard sudah menyertakan plugin `docker-cli-buildx` dan `docker compose build` memakainya; tanpa buildx, Dockerfile app yang memakai `RUN --mount=…` gagal (`the --mount option requires BuildKit`)
- Nginx terinstall, direktori `sites-available/` & `sites-enabled/` ada
- DNS wildcard `*.{APP_DOMAIN}` diarahkan ke IP server (prasyarat; bukan tanggung jawab dashboard)
- Port 80/443 host terbuka untuk traffic app
- (Disarankan) daemon Docker mengizinkan `--privileged` — dipakai fitur "Reload Nginx dari dashboard"
- **Repo dashboard dimiliki uid yang sama dengan pemilik direktori repo** — panel self-update (menu **Config → Update Rames**) menjalankan helper-nya sebagai pemilik direktori repo, sehingga seluruh repo termasuk `.git` wajib bisa ditulis uid:gid itu. **Jangan** menjalankan `sudo git …` (mis. `sudo git pull`) di repo ini: berkas di `.git` jadi milik root dan update dari UI gagal dengan `insufficient permission for adding an object to repository database .git/objects`. Instalasi yang **seluruhnya** dijalankan sebagai root harus meng-opt-in `UPDATE_ALLOW_ROOT=true` (+ `.git` juga milik root) — lihat baris env `UPDATE_ALLOW_ROOT` di bawah.

## Instalasi & Menjalankan

Panduan langkah demi langkah. Langkah manual di bawah dijalankan dari direktori project (folder berisi `docker-compose.yml`), dan pastikan [Prasyarat](#prasyarat-host) sudah terpenuhi.

### Instalasi otomatis (disarankan)

Cara utama: **installer satu perintah**. Bootstrap [`install.sh`](./install.sh) di root repo menyiapkan paket dasar, meng-clone Rames, lalu menyerahkan seluruh instalasi host ke [`host/install.sh`](./host/install.sh):

```bash
curl -fsSL https://raw.githubusercontent.com/yllumi/rames/main/install.sh -o /tmp/rames-install.sh \
  && sudo bash /tmp/rames-install.sh
```

Bentuk pipe juga didukung. Prompt tetap berjalan karena installer membuka terminal di fd 3 (`/dev/tty`, diekspor sebagai `RAMES_PROMPT_FD`) — saat pipe, stdin berisi skrip, bukan keyboard:

```bash
curl -fsSL https://raw.githubusercontent.com/yllumi/rames/main/install.sh | sudo bash
```

> **Dua bootstrap, dua peran.** `install.sh` = **dashboard** (clone default `/opt/rames`); `install.agent.sh` = **server agent** (clone default `/opt/rames-agent`) — lihat [Menambah server kedua](#menambah-server-kedua).

Yang dikerjakan installer:

1. Cek distro & arsitektur, lalu pasang paket dasar (`curl`, `git`, `gnupg`, `lsb-release`, `openssl`, …).
2. Clone `--depth=1` ke `/opt/rames` (ubah dengan `--dir`; branch/tag dengan `--ref`). Bila dijalankan dari dalam checkout Rames tanpa `--dir`, checkout itu yang dipakai; bila `/opt/rames` sudah berisi Rames, dipakai ulang **tanpa** reset/checkout sehingga perubahan lokal tidak hilang.
3. Pasang dependensi host: `nginx`, `inotify-tools`, `certbot` + `python3-certbot-dns-cloudflare`, serta **Docker Engine + Compose v2** dari repo resmi Docker (fallback paket distro), lalu `systemctl enable --now docker`/`nginx` dan menunggu `docker info` siap.
4. Wizard `.env`, `docker compose up -d --build`, user admin pertama (`host/create-admin.sh`), watcher reload Nginx, timer renewal certbot, dan timer backup volume.
5. Cetak ringkasan: URL dashboard, path instalasi, perintah update, dan pengingat DNS `${APP_DOMAIN}` + `*.${APP_DOMAIN}`.

Nilai yang ditanyakan wizard:

| Pertanyaan | Default | Catatan |
|---|---|---|
| `APP_DOMAIN` | — (wajib) | Domain dasar huruf kecil, mis. `example.com` |
| `ADMIN_EMAIL` | `admin@<domain>` | Email untuk Let's Encrypt |
| `APP_PORT` | `8000` | Port dashboard; 80/443 dan port di dalam rentang app ditolak |
| `PORT_RANGE_START` / `PORT_RANGE_END` | `30000` / `30999` | Rentang host port untuk container app |
| Username admin | `admin` | Password dibuat acak oleh `host/create-admin.sh` dan dicetak **sekali** |
| Konfigurasi lanjutan (`y/N`) | `N` | `SSL_CHALLENGE`, `CLOUDFLARE_CREDS`, `BILLING_ENABLED`, `RESTIC_REPOSITORY`, `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`/`AWS_DEFAULT_REGION` |

`SESSION_SECRET` **tidak** ditanyakan wizard: dibuat acak secara default (`openssl rand -hex 32`; `--session-secret` hanya untuk otomasi tepercaya, `change-me` ditolak) dan tidak pernah dicetak/di-log. `.env` ditulis dengan permission **0600**. Rerun bersifat idempoten — `.env` yang sudah ada selalu dipertahankan; hanya `SESSION_SECRET` kosong/`change-me` yang dirotasi.

Contoh **non-interaktif** (cocok untuk provisioning otomatis; wajib `--domain`):

```bash
curl -fsSL https://raw.githubusercontent.com/yllumi/rames/main/install.sh -o /tmp/rames-install.sh
sudo bash /tmp/rames-install.sh --non-interactive --domain example.com --email admin@example.com
```

Opsi bootstrap: `--dir <path>` (default `/opt/rames`), `--ref <branch|tag>` (default `main`), `--repo <url>`, `--non-interactive`, `--no-deps` (lewati instalasi paket), `--help`. Flag env (`--port`, `--port-range-start/end`, `--admin-user`, `--ssl-challenge`, `--cloudflare-creds`, `--billing`, `--restic-repository`, `--aws-*`) diteruskan ke `host/install.sh`; lihat `sudo bash /tmp/rames-install.sh --help`.

Bila memakai installer, **Langkah 1–3 di bawah tidak perlu dijalankan manual** (`.env`, build, dan `make:admin` sudah ditangani; kredensial admin dicetak di akhir instalasi). Langkah manual berikut disediakan sebagai alternatif/pengecekan.

#### Alternatif: dari checkout yang sudah ada

Dari repo yang sudah di-clone, jalankan installer host langsung:

```bash
sudo ./host/install.sh --domain example.com --email admin@example.com
```

Idempoten — aman dijalankan ulang dan `.env` yang ada dipertahankan. Update instalasi: `git -C <dir> pull && sudo <dir>/host/install.sh --no-deps`; installer mencetak perintah yang tepat (memakai `sudo git` bila direktori milik root seperti clone default `/opt/rames`, tanpa `sudo` bila checkout milik user). Jangan mencampur `sudo git` dengan repo milik user lain. Opsi lengkap: `./host/install.sh --help` (mis. `--no-deps`, `--non-interactive`, `--port-range-start`, `--ssl-challenge`).

> Provisioning user admin dipisah ke [`host/create-admin.sh`](./host/create-admin.sh) — script itu **menunggu dashboard benar-benar siap** sebelum memanggil `php webman make:admin`. Container sudah berstatus `running` sejak detik pertama bootstrap compose (`composer install` bila `vendor/autoload.php` belum ada → `php cli/db.php migrate` → `import-json` → `start.php start`), sehingga `docker exec rames-webman php webman make:admin` yang dijalankan terlalu cepat gagal dengan `Failed to open stream: … vendor/autoload.php`. Script ini memprobe `GET /healthz` dari dalam container (tanda vendor siap + migrasi DB selesai + server listening) lalu membuat admin, dengan exit code jujur + potongan log container bila gagal. Jalankan manual kapan saja:
>
> ```bash
> sudo ./host/create-admin.sh [username] [password]   # password kosong ⇒ di-generate acak
> ```

### Langkah 1 — Siapkan environment (`.env`)

```bash
cp .env.example .env
```

Edit file `.env`. Minimal ubah 3 nilai berikut:

| Variabel | Contoh | Keterangan |
|---|---|---|
| `APP_DOMAIN` | `example.com` | Domain dasar; app `{name}` otomatis dapat subdomain `{name}.{APP_DOMAIN}` |
| `SESSION_SECRET` | `(nilai acak)` | Secret session — **jangan biarkan `change-me`** |
| `ADMIN_EMAIL` | `admin@example.com` | Email untuk penerbitan SSL Let's Encrypt |

Boleh disesuaikan juga: `APP_PORT` (port dashboard di host, default `8000`), `PORT_RANGE_START`/`PORT_RANGE_END`, `NGINX_CONF_PATH`/`NGINX_ENABLED_PATH`, serta opsi SSL (`SSL_CHALLENGE`, `SSL_CA_SERVER`, `LETSENCRYPT_PATH`). Daftar lengkap: [Konfigurasi (.env)](#konfigurasi-env).

### Langkah 2 — Build & jalankan container

```bash
docker compose up -d --build
```

Periksa container **`rames-webman`** berjalan (status `Up`):

```bash
docker compose ps
```

> `docker compose up` membuat **named volume `rames`** (nama nyata di host: `rames`) yang di-mount ke `/var/lib/rames` → basis data SQLite dashboard + snapshot backup-nya. Sebelum server start, `command:` compose menjalankan `composer install` (bila `vendor/autoload.php` belum ada) lalu `php cli/db.php migrate && php cli/db.php import-json` (migrasi skema + impor **sekali** `database/*.json` lama bila ada). Semuanya **fail-fast**: bila gagal, kontainer berhenti (`exit` non-zero) dan server **tidak** start — dan selama rantai itu berjalan container sudah berstatus `running` (jadi jangan menganggap dashboard siap sebelum `GET /healthz` balas 200). Lihat [Basis data dashboard (SQLite)](#basis-data-dashboard-sqlite).

### Langkah 3 — Buat user admin pertama (cukup sekali)

Cara paling aman — script host yang menunggu bootstrap container selesai dulu:

```bash
sudo ./host/create-admin.sh          # username default 'admin', password acak
```

Ekuivalen manualnya (pastikan server sudah melayani request — `GET /healthz` balas 200 — sebelum menjalankannya; bootstrap compose `composer install` + `php cli/db.php migrate` harus sudah selesai):

```bash
docker exec -it rames-webman php webman make:admin
```

Perintah ini mencetak **username** (default `admin`) dan **password acak**. Simpan keduanya — dipakai untuk login. (Opsional: tentukan sendiri, mis. `sudo ./host/create-admin.sh admin passwordku` atau `docker exec -it rames-webman php webman make:admin admin passwordku`.)

### Lupa password (admin maupun user lain)

Jalankan di host, di container dashboard — **bukan** lewat UI:

```bash
docker exec -it rames-webman php webman passwd:reset admin
```

Password baru diminta **dua kali** (input tersembunyi). Untuk otomatisasi/CI (tanpa TTY) password acak di-generate dan dicetak **sekali**; atau berikan password sebagai argumen (terlihat di `ps` selama perintah berjalan):

```bash
docker exec rames-webman php webman passwd:reset admin 'PasswordBaru123'
```

Hanya hash password yang diganti — role, kepemilikan app, 2FA, dan API key tetap. Bila 2FA aktif, siapkan authenticator/kode pemulihan saat login (atau `php webman 2fa:reset <username>`). Sesi login lama tidak diputus otomatis.

### Langkah 4 — Buka dashboard & login

- Buka `http://localhost:{APP_PORT}` (contoh: `http://localhost:8000`).
- Login dengan kredensial dari Langkah 3.

### Langkah 5 — Tambahkan server agent, lalu deploy app pertama

**Prasyarat kebijakan (WAJIB).** Dashboard = **control plane** dan tidak men-deploy app; app baru hanya dibuat di server `kind=agent` (SPECS §7.14a). Sebelum create, daftarkan minimal satu server agent (lihat [Menambah server kedua](#menambah-server-kedua) / [Instalasi agent-only](#instalasi-agent-only-dashboard-tanpa-app-lokal)).

1. Buka **Servers → Add Server** (atau **Provision Server**), isi token/PEM dari blok onboarding agent, lalu **Test connection** sampai `online` dan capability `deploy` terbaca.
2. Klik **+ Create App**, pilih **server agent** di pemilih server, isi **nama** (slug), **URL repo Git** (repo harus berisi `docker-compose.yml`), dan **branch**.
3. Ikuti wizard: dashboard mendeteksi service & port, tampilkan halaman konfirmasi → klik submit.
4. Deploy berjalan di background **di server agent**; status app berubah `deploying → running`.
5. Config Nginx ditulis dan **nginx di server agent di-reload otomatis** (lihat [Reload Nginx host](#reload-nginx-host-dari-dashboard)).

Bila registry belum punya server agent, wizard menampilkan notice **Belum ada server agent** dan submit dinonaktifkan — server tetap penolak akhir (`server_id` kosong/`local` ditolak). Buka `http://{app}.{domainserver}` di browser; arahkan DNS subdomain ke **host agent** (untuk pengujian lokal: [Pengujian Lokal](#pengujian-lokal-subdomain)).

### Instalasi agent-only (dashboard tanpa app lokal)

Instalasi baru **wajib** memiliki setidaknya satu server agent; tidak ada lagi "deploy app di dashboard" (SPECS §7.14a). Ringkas:

1. **Dashboard** cukup menjadi control plane: Docker Engine + Compose (dipasang installer) dan reverse proxy/Nginx untuk UI. Rentang port app (`PORT_RANGE_*`) hanya relevan untuk **app legacy** lama; instalasi baru tidak memakainya untuk app baru.
2. **Agent** sebaiknya di host terpisah: arahkan wildcard DNS `*.<domain app>` ke host itu, lalu jalankan [`install.agent.sh`](./install.agent.sh) (rincian di [Menambah server kedua](#menambah-server-kedua)). Pada **host yang sama**, pakai direktori terpisah (`--dir /opt/rames-agent`, default) dan rentang port agent yang berbeda bila daemon-nya sama.
3. Dashboard → **Servers → Add Server → Test connection**; pastikan baris ber-`kind=agent`, `online`, dan capability `deploy`/`ssl_issue` terbaca.
4. **Create app** hanya menawarkan server agent. Impor project compose (`/apps/import`) tetap ada, tetapi hanya **memantau** project yang sudah berjalan di host dashboard.
5. **App legacy lokal** (dari instalasi lama) tampil dengan badge `lokal (legacy)` dan **read-only**: lihat/stop/start/logs/terminal/files/backup/delete. Aksi tulis ditolak; pemindahan ke server agent dilakukan **`agentify`** — hanya bila agent berada di host/daemon yang sama (lihat [Memindahkan app legacy lokal ke server agent](#memindahkan-app-legacy-lokal-ke-server-agent-agentify), SPECS §8m.18). **JANGAN** memakai `localize` (exit 2) atau `migrate --to=local` (ditolak).
6. **Memindahkan dashboard** nanti hanya memindahkan **state** (backup → restore → reconcile); container/volume app tetap di server agent.

### Langkah 6 — (Opsional) Custom domain & SSL

1. Buka halaman detail app → kartu **Custom Domain** → isi domain (mis. `app.example.org`) → **Set**. Kartu lalu menyebut target DNS: arahkan **record A/AAAA** domain ke **alamat publik server tempat app berjalan** — untuk app di server agent, **bukan** IP server dashboard (kalau salah, Let's Encrypt HTTP-01 akan `404`). Alamat dibaca dari registry server (**tanpa resolusi DNS**, tanpa tebakan); bila tak bisa dipastikan, UI menampilkan arahan generik `A/AAAA` + tautan **Servers** (`/servers`, admin), dan alert disembunyikan bila SSL sudah aktif.
2. Buka halaman **Domains** (`/domains`, tab **Semua Domain**). Bila custom domain di-set, app tampil sebagai **beberapa baris** (domain utama + satu baris per domain tambahan + subdomain redirect) — masing-masing bisa di-SSL-kan sendiri. Klik **Aktifkan SSL** untuk menerbitkan sertifikat Let's Encrypt (prasyarat: DNS domain mengarah ke server ini, port 80 publik terbuka, `ADMIN_EMAIL` terisi). Klik ini berjalan **tanpa reload halaman** — baris tabel diperbarui di tempat dan status `pending` di-*poll* via JSON hingga selesai; tombol tetap berupa `<form>` biasa sehingga **fallback tanpa JS** tetap bekerja. Domain parkir (admin) juga bisa di-SSL-kan dari tabel yang sama — prasyarat DNS/`ADMIN_EMAIL` mengikuti **server agent** pemilik entri (lihat [Memasang domain parkir di server agent](#memasang-domain-parkir-di-server-agent)). Untuk app yang berjalan di **server agent**, penerbitan dijalankan **di server itu** dan `ADMIN_EMAIL` diambil dari `secrets/agent.env` server itu — bukan `.env` dashboard ([detail](./agent/README.md#prasyarat-ssl-sertifikat-app-di-server-ini)).
3. **Domain tambahan (alias)** — di kartu **Domain Tambahan** (tab **Domain & SSL**) isi FQDN lalu **Tambah** (maks **20** per app; alias boleh ada tanpa domain utama, dan app melayaninya langsung tanpa redirect). Arahkan **record A/AAAA** domain itu ke alamat publik server **yang sama** (flash menyebut alamatnya), lalu klik **Aktifkan SSL** pada baris alias di kartu itu atau di `/domains` — sertifikat diterbitkan **per domain**, bukan SAN. Menghapus alias me-revoke sertifikatnya (best-effort) lalu menulis ulang config Nginx + reload.

### Reload Nginx host (dari dashboard)

Dashboard menulis config Nginx lalu me-reload nginx host secara **otomatis** setelah: set/hapus custom domain, deploy/rebuild, dan aktivasi SSL. Ada juga tombol **Reload Nginx** (ikon refresh) di halaman detail app untuk reload manual. Halaman operasional host **`/nginx`** (menu **Config**, termasuk panel self-update) bersifat **admin-only**: menu tidak tampil untuk member, dan akses langsung ke `/nginx` ditolak **404**.

> Reload memakai helper container `--pid host --privileged` via Docker socket (butuh daemon Docker yang mengizinkan `--privileged`). Bila mekanisme ini tidak tersedia, pasang watcher host (SPECS §8.3) atau reload manual: `sudo systemctl reload nginx`.

### Mengubah kode dashboard (setelah edit)

Perubahan **kelas PHP** dashboard (`app/controller/**`, `app/library/**`, `app/model/**`, `config/*.php`) **WAJIB** disusul reload worker — worker Webman bersifat *persistent* dan memegang kelas lama di memori:

```bash
docker exec rames-webman php start.php reload
```

- Perubahan **view** (`app/view/**`) dan **CSS/JS statis** (`public/**`) umumnya **langsung** berlaku (di-include/di-serve per request); cukup **hard refresh** browser (`Ctrl+Shift+R`).
- **WAJIB**: bila mengubah `public/js/app-terminal.js` atau `public/js/app-files.js`, naikkan query `?v=N` di `app/view/app/partials/detail-scripts.php` — `?v=` adalah satu-satunya cache-buster untuk kedua berkas itu; tanpa menaikkannya browser bisa tetap memakai JS lama.
- **Jangan** `docker compose up -d --build` hanya untuk memuat ulang kode — rebuild hanya bila `Dockerfile`/dependency berubah. Alternatif restart penuh: `docker compose restart rames-webman` (koneksi terputus sesaat).
- Verifikasi cepat opsional: `docker exec rames-webman php vendor/bin/phpunit`.
- **Jangan** menjalankan `git` dengan `sudo` di repo dashboard (mis. `sudo git pull`): berkas di `.git` menjadi milik root sedangkan helper self-update berjalan sebagai pemilik direktori repo ⇒ update dari UI gagal menulis object (`insufficient permission for adding an object to repository database .git/objects`). Bila itu sudah terjadi: `sudo chown -R <uid>:<gid> <root>/.git` (uid:gid = pemilik direktori repo; tertulis di pesan galat panel update).

### Backup Volume ke S3 (restic)

Halaman **`/backups`** mem-backup volume Docker milik app ke S3 **harian** via restic (timer host `volume-backup.timer`, 02:30). **Prasyarat & langkah:**

1. **Rebuild image dashboard** — fitur ini butuh binary `restic` di dalam image; pada instalasi lama **wajib** rebuild dulu:
   ```bash
   docker compose up -d --build
   docker exec rames-webman restic version   # bukti restic tersedia
   ```
2. **Isi kredensial** di `.env` (dashboard lokal/fallback): `RESTIC_REPOSITORY` (mis. `s3:https://s3.amazonaws.com/<bucket>/rames`), `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`. Untuk **server agent**, isi repo backup volume dari panel *Backup volume* di detail server (disimpan ke `secrets/agent-volume-restic.env` + `database/restic/password`, dicek + di-`init` saat simpan, tanpa recreate).
3. **Siapkan passphrase restic** (file, bukan env): tulis passphrase ke `database/restic/password` lalu `chmod 0600 database/restic/password`.
4. **Pasang timer host** (bila belum): `sudo ./host/install.sh` memasang `volume-backup.{service,timer}`; jalankan backup pertama dari halaman `/backups` (tombol **Backup sekarang**).

> Panduan langkah demi langkah ini juga tersedia **di dalam UI**: buka **`/backups/guide`** (tombol **Panduan setup** di halaman `/backups`; **khusus admin**) — dashboard merender `host/restic-setup.md`, termasuk prasyarat, izin bucket S3, file passphrase, `restic init`, timer host, dan troubleshooting.

> Fitur ini **terpisah** dari backup basis data dashboard (SQLite `rames.sqlite` di named volume `rames`, SPECS §8g/§8i) — jangan mencampur konfigurasinya (`VOLUME_BACKUP_*`/`RESTIC_*` vs `DB_BACKUP_*`).

**Status live vs cache.** Tabel di `/backups` dimuat dari **cache** ringkasan; satu-satunya kolom yang dihitung **live** tiap poll adalah **Status container** — lewat **satu** panggilan Engine read-only `GET /containers/json?all=1` (timeout 5 dtk). Bila Engine tak terjangkau/timeout, kolom itu jatuh ke nilai cache (halaman tetap jalan, tanpa error). Kolom **Snapshot**/**Backup terakhir** tetap cache: baru akurat setelah run backup selesai atau setelah menekan **Segarkan status** (khusus admin; footer menampilkan waktu `cached_at`). Pemilik app (dan operator yang diberi akses) dapat memilih volume mana yang ikut backup **harian** lewat kolom **Berkala** — toggle hanya muncul bila server menandai `can_schedule` (ability `backup`; viewer tidak bisa). Default-nya **OFF** (opt-in): volume yang **belum pernah dibackup** nonaktif — aktifkan togglenya agar ikut backup harian; volume yang **sudah pernah dibackup** otomatis diaktifkan (backfill). Pilihannya tersimpan di store `backup` basis data SQLite dashboard (tabel `backup_volumes`, SPECS §8i). Mematikan **Berkala** hanya melewati run **harian** — tombol **Backup sekarang** tetap mem-backup volume tersebut. Catatan: menekan **Segarkan status** (admin) juga menjalankan backfill ini, sehingga volume ber-snapshot langsung aktif tanpa dicentang manual.

**Mode retensi per volume.** Kolom **Mode** di `/backups` memilih kebijakan retensi tiap volume: **Snapshot** (default) menyimpan versi harian + pekanan (`VOLUME_BACKUP_KEEP_DAILY`/`_WEEKLY`, default `7`/`4`) sehingga versi lama bisa direstore; **Sync** hanya menyimpan **1 snapshot terbaru** (`--keep-last 1`) — cocok untuk volume uploads besar, tetapi berkas yang dihapus dari volume ikut hilang dari snapshot dan versi lama tidak bisa dipulihkan. Mengubah mode **tidak** langsung memangkas: prune terjadi pada run backup berikutnya. Upload tetap inkremental/dedup (hanya chunk baru/berubah yang di-upload). Pilihan ini **tidak** menyalakan backup dan **tidak** menagih kredit tambahan; tersimpan pada entri seleksi volume yang sama (tabel `backup_volumes`). `VOLUME_BACKUP_KEEP_MONTHLY` tidak dipakai untuk backup volume (bulanan hanya milik backup DB dashboard).

**Biaya backup.** Penyimpanan snapshot ditagihkan ke pemilik app: **1.000 kredit (Rp1.000) per GB/bulan** (`BILLING_RATE_BACKUP_PER_GB_MONTH`), **minimum 1 GB per app** (`BILLING_BACKUP_MIN_GB`; `0` = tanpa floor). Tarif dapat di-override **per server** pada baris registry ([Tarif khusus server](#tarif-khusus-server)); baris tanpa override memakai tarif global. Biaya diakru **hanya saat container app terbukti hidup di server tempat app itu berjalan** (bukti per server — bukan sekadar `status` di dashboard; SPECS §7.12) dan ditagih bersama pemakaian CPU/RAM (kolom **Backup (GB)**/**Kredit backup** di `/credits`; halaman `/backups` menampilkan tarif & minimum). Dasar biaya adalah **total snapshot tersimpan** milik app — termasuk hasil backup **manual** — jadi mematikan **Berkala** tidak menghapus biaya snapshot yang sudah ada. Menyalakan **Berkala** memerlukan saldo: gerbang kredit hanya di titik menyalakan dan menilai **aktor lalu pemilik app** (operator ber-saldo cukup tetap ditolak bila pemilik app kekurangan saldo; saldo kurang ⇒ HTTP **402** dengan pesan menyebut pemilik). Catatan jujur: karena `required` dihitung dari GB snapshot **tersimpan**, app yang belum pernah di-backup (`0` GB) memiliki `required` 0 sehingga gerbang belum menghalangi pada penyalaan pertama — biaya baru muncul setelah snapshot pertama terbentuk.

**Arsip volume (admin).** Snapshot restic tetap ada di S3 walau app beserta volumenya sudah dihapus. Tab **Arsip** di `/backups` (**khusus admin**) menampilkan riwayat volume yang pernah ter-backup dan memungkinkan **Lihat snapshot**, **Restore ke volume baru…** (volume Docker **baru** dibuat — volume lama tidak disentuh), atau **Unduh SQL** untuk volume yang di-backup sebagai dump DB. Riwayat volume yang snapshot-nya sudah habis otomatis dipangkas; pemangkasan **tidak** dijalankan saat repo tak terbaca/kosong, demi keamanan riwayat. Volume yang sudah punya snapshot **sebelum** fitur arsip aktif pun otomatis masuk riwayat (backfill saat **Segarkan status**/akhir run).

**Restore manual darurat (SSH).** Bila UI tidak bisa dipakai, worker CLI yang sama dapat dijalankan langsung di container dashboard. Restore **destruktif** (isi volume ditimpa; container app dihentikan sementara lalu dinyalakan kembali):

```bash
# Lihat snapshot dari UI (/backups → modal snapshot) atau riwayat: runtime/backup/runs/*.json
# Backup satu volume secara manual:
docker exec rames-webman php cli/backup.php run <nama-volume> manual

# Restore satu volume dari snapshot (appId `-` untuk volume yatim):
docker exec rames-webman php cli/backup.php restore <appId|-> <nama-volume> <snapshot-id>

# Restore volume ARSIP (sudah dihapus) ke volume BARU (admin; SPECS §8h.11):
docker exec rames-webman php cli/backup.php restore-archived <nama-volume> <snapshot-id> <nama-volume-baru>
```

Worker memvalidasi ulang kepemilikan volume terhadap store `apps` (basis data SQLite dashboard) sebelum restore (volume milik app lain ditolak). Log: `runtime/logs/backup/{project}.log` + `runtime/backup/status.json`.

> Catatan: backup **volume app** ini **terpisah** dari backup **basis data dashboard** (SQLite) di bawah — jangan mencampur konfigurasi (`VOLUME_BACKUP_*`/`RESTIC_*` vs `DB_BACKUP_*`).

### Basis data dashboard (SQLite)

Data dashboard (app, user, kredit/billing, seleksi + riwayat volume) disimpan di **satu berkas SQLite** `rames.sqlite` di dalam named volume **`rames`** (di container: `/var/lib/rames`), bukan lagi di `database/*.json`. Named volume memastikan data **tidak hilang** saat `git clean`/update kode. Berkas JSON lama di `database/` **tidak dihapus**; isinya diimpor **sekali** ke SQLite saat start pertama.

Kartu **Database dashboard (SQLite)** di halaman **`/backups`** (**khusus admin**) menampilkan path & ukuran DB, snapshot terakhir, retensi, status terjadwal, dan tombol **Backup sekarang** / **Prune sekarang**, serta daftar snapshot dengan aksi **Unduh** & **Restore** (ketik `RESTORE` untuk konfirmasi).

- **Backup berkala**: proses `db-backup` membuat snapshot `VACUUM INTO` harian (jam `DB_BACKUP_HOUR`, default `03:00`) + retensi harian/pekanan/bulanan. Backing/restore diserialkan mutex — bila ada backup lain berjalan, run ini **dilewati** (`busy`), bukan gagal.
- **Proses `db-backup` = proses baru**: saat pertama kali di-deploy (mis. setelah upgrade), **restart** kontainer — `docker exec rames-webman php start.php restart -d` (reload saja tidak menambah proses baru).

**Backup/restore manual (SSH):**

```bash
# Status DB (berkas, migrasi, jumlah baris, backup terakhir) + cek integritas:
docker exec rames-webman php cli/db.php status
docker exec rames-webman php cli/db.php integrity

# Buat snapshot manual / jalankan retensi / daftar snapshot:
docker exec rames-webman php cli/db.php backup --reason=manual
docker exec rames-webman php cli/db.php prune
docker exec rames-webman php cli/db.php list

# Pulihkan DB dari snapshot (menimpa DB aktif; safety snapshot dibuat lebih dulu):
docker exec rames-webman php cli/db.php restore rames-YYYYmmdd-HHMMSS.sqlite --yes
```

> **WAJIB — setelah restore, reload worker.** Worker Webman yang masih hidup memegang koneksi PDO ke **inode lama**; tanpa reload, worker bisa tetap membaca DB lama. Jalankan:
> ```bash
> docker exec rames-webman php start.php reload
> ```
> Tombol **Restore** di UI hanya menampilkan peringatan ini — ia **tidak** me-reload otomatis (proses yang merestore adalah worker itu sendiri).

**Rollback ke JSON (bila perlu).** Bila harus kembali ke format JSON lama, ekspor seluruh store SQLite ke `database/*.json`:

```bash
docker exec rames-webman php cli/db.php export-json            # ke direktori database default
docker exec rames-webman php cli/db.php export-json --dir=/tmp # ke direktori lain
```

> **Upgrade/recreate kontainer.** Untuk memuat perubahan env (`RAMES_DB_*`, `DB_BACKUP_*`) & named volume, jalankan `docker compose up -d --build` (recreate). Impor JSON lama hanya berjalan **sekali** (flag `kv.legacy_imported_at`); `docker exec rames-webman php cli/db.php import-json` bisa dipaksa dengan `--force`.

### Backup state dashboard ke S3 (relokasi)

Fase 1 **relokasi dashboard** (SPECS §8m, alur §5.15a): menyalin **state dashboard** — SQLite `rames.sqlite`, env app, deploy key, konten domain parkir, branding, passphrase repo volume, `.env`, sertifikat — ke **repo restic terpisah** dari repo volume app. Pemulihannya (fase 2) ada di [Restore dashboard ke server baru (relokasi)](#restore-dashboard-ke-server-baru-relokasi).

1. **Siapkan repo & passphrase di luar server.** Buat bucket/prefix terpisah (mis. `s3:…/<bucket>/rames-state`) dan passphrase baru:
   ```bash
   openssl rand -base64 32   # simpan di password manager / off-site
   ```
   **WAJIB** menyimpan salinan passphrase di luar server — tanpa passphrase ini snapshot state tidak bisa dibuka saat server hilang.
2. **Tulis passphrase ke berkas** yang terlihat container (izin ketat; folder gitignored):
   ```bash
   mkdir -p database/restic && chmod 700 database/restic
   # tulis passphrase (mis. dari password manager) ke berkas berikut
   chmod 600 database/restic/state-password
   ```
   Bisa juga memakai path lain lewat `RESTIC_STATE_PASSWORD_FILE`.
3. **Isi `.env`** lalu **recreate** container (env dibaca saat container dibuat):
   ```dotenv
   RESTIC_STATE_REPOSITORY=s3:https://s3.amazonaws.com/<BUCKET>/rames-state
   # RESTIC_STATE_PASSWORD_FILE biarkan kosong → database/restic/state-password
   ```
   Kredensial S3 (`AWS_*`) memakai nilai yang sama dengan backup volume. **Jangan** menyamakan `RESTIC_STATE_REPOSITORY` dengan `RESTIC_REPOSITORY`.
   ```bash
   docker compose up -d
   ```
4. **Inisialisasi repo state** (sekali; idempoten):
   ```bash
   docker exec rames-webman php cli/relocate.php init
   ```
   Repo belum dikonfigurasi ⇒ perintah ini **exit 2** dengan pesan yang menyebut env yang harus diisi.
5. **Uji tanpa menyentuh S3** (read-only, staging di direktori temp):
   ```bash
   docker exec rames-webman php cli/relocate.php backup --dry-run
   ```
   Dry-run mencetak jumlah berkas/byte + manifest (tanpa rahasia); ia **tidak** memvalidasi kredensial S3, jadi bukan bukti jalur nyata.
6. **Backup sungguhan & periksa hasilnya:**
   ```bash
   docker exec rames-webman php cli/relocate.php backup
   docker exec rames-webman php cli/relocate.php inspect                 # daftar snapshot
   docker exec rames-webman php cli/relocate.php inspect --snapshot=latest
   ```
   Opsi `backup`: `--with-apps` (ikutkan isi `apps/`, `.git/` dikecualikan), `--no-dotenv`, `--no-letsencrypt`. Exit **0** juga saat SKIP (repo kosong/`STATE_BACKUP_ENABLED=false`/run lain berjalan) — aman untuk timer; exit **1** = kegagalan nyata; **2** = konfigurasi tidak valid (mis. semua `STATE_BACKUP_KEEP_*` = 0).
7. **Timer harian** dipasang `sudo ./host/install.sh` (`state-backup.timer`, **03:15**, `RandomizedDelaySec=300`, `Persistent=true`):
   ```bash
   systemctl list-timers | grep state-backup
   journalctl -u state-backup.service -n 100 --no-pager
   ```
   Status run terakhir + riwayat 20 run: `runtime/state-backup/status.json` (lock: `run.lock`).
8. **Mengubah nilai wrapper** (mis. menaikkan timeout) di `/etc/rames/state-backup.env`:
   ```ini
   STATE_BACKUP_HOST_CONTAINER=rames-webman
   DOCKER=docker
   STATE_BACKUP_TIMEOUT=2100
   ```
   Berkas ini **tidak ditimpa** installer pada rerun/upgrade. **GOTCHA**: `STATE_BACKUP_TIMEOUT` punya dua konteks — nilai `.env` (container, default `1800`) adalah batas internal CLI, nilai env host (default `2100`) adalah `timeout` pembungkus `docker exec`. Wrapper **wajib lebih besar**; bila menaikkan yang satu, naikkan yang lain (kalau tidak, run berakhir rc 124 dan `status.json` tidak diperbarui). Service membaca berkas env saat start, jadi run berikutnya memakai nilai baru.
9. **Restore**: tersedia — lihat [Restore dashboard ke server baru (relokasi)](#restore-dashboard-ke-server-baru-relokasi). Restore dijalankan **manual** saat container dashboard berhenti; setelah dashboard hidup, app server lama diambil alih lewat [Jadikan server lama (A) agent lalu claim app-nya](#jadikan-server-lama-a-agent-lalu-claim-app-nya). Pemindahan app beserta data tersedia terpisah lewat [Memindahkan app antar-server (beserta data)](#memindahkan-app-antar-server-beserta-data); `inspect` bukan prosedur pemulihan.

> Backup state **tidak** menggantikan backup volume app ([Backup Volume ke S3 (restic)](#backup-volume-ke-s3-restic)) maupun snapshot DB lokal ([Basis data dashboard (SQLite)](#basis-data-dashboard-sqlite)); bundle hanya memuat state dashboard dan **tidak** memuat named volume app.

### Restore dashboard ke server baru (relokasi)

Fase 2 relokasi (SPECS §8m.13, alur §5.15b): memulihkan **state dashboard** dari repo state ke server dashboard **baru** (server C) dan mengganti `rames.sqlite` dengan isi bundle. Dijalankan **manual** ketika container dashboard **berhenti** — bukan timer, bukan UI. Restore **tidak** memindahkan container/volume app, tidak men-deploy ulang app, dan tidak mendaftarkan server lama sebagai agent; claim dan migrasi app adalah prosedur terpisah ([claim](#jadikan-server-lama-a-agent-lalu-claim-app-nya), [migrate](#memindahkan-app-antar-server-beserta-data)).

Perilaku yang perlu diketahui sebelum mulai:

- **Container dashboard wajib mati.** Bila `runtime/webman.pid` menunjuk proses hidup, restore **ditolak** (`docker compose stop webman`). Dashboard offline selama proses.
- **DB tujuan berisi ditolak** tanpa `--force` — untuk server baru, mulai dari instalasi bersih (jangan login/create app dulu).
- **Berkas rahasia tujuan dilindungi**: `database/restic/password` (passphrase repo **volume** server C), `database/env/*.env`, `database/keys/*` tidak ditimpa tanpa `--force`; versi bundle ditulis `<nama>.restored` (0600) + warning. Isi identik ⇒ tidak ada perubahan.
- **Vhost Nginx tidak ditulis** saat restore — vhost baru dibuat saat **deploy ulang** app.
- **Semua app kembali `unknown`/`restored`** karena state turunan sengaja dikosongkan. Status/Domain di `/apps` baru terisi setelah langkah **10. Segarkan status app** di bawah (`reconcile`) atau setelah deploy ulang.
- **Sesi login dibersihkan** (cache `runtime/sessions`), jadi semua user harus login ulang setelah restore.

**1. Pasang Rames di server C (bersih).** Ikuti [Instalasi & Menjalankan](#instalasi--menjalankan) (`sudo ./install.sh`) — **jangan** membuat user/app dulu. Versi kode C harus **≥** versi bundle: `schema_version` bundle yang lebih baru dari kode ditolak (perbarui dashboard lewat self-update lalu ulangi).

**2. Siapkan akses repo state + passphrase repo STATE (bukan repo volume).**
```bash
mkdir -p database/restic && chmod 700 database/restic
# tulis passphrase repo STATE (dari password manager/off-site) ke berkas berikut
chmod 600 database/restic/state-password
```
```dotenv
RESTIC_STATE_REPOSITORY=s3:https://s3.amazonaws.com/<BUCKET>/rames-state
# RESTIC_STATE_PASSWORD_FILE biarkan kosong → database/restic/state-password
```
Kredensial S3 (`AWS_*`) mengikuti nilai server C. **JANGAN** menyamakan `RESTIC_STATE_REPOSITORY` dengan `RESTIC_REPOSITORY`. Recreate sekali agar env masuk container (`docker compose up -d`), lalu lanjut ke langkah berikut.

**3. Pastikan snapshot terlihat dari server C** (opsional, sebelum stop):
```bash
docker exec rames-webman php cli/relocate.php inspect --snapshot=latest
```

**4. Hentikan container dashboard.**
```bash
docker compose stop webman
```

**5. Dry-run (aman — tanpa menulis apa pun, tanpa status).**
```bash
docker compose run --rm --no-deps webman php cli/relocate.php restore --snapshot=latest --dry-run
```
Keluarannya: snapshot, isi bundle (waktu/host/domain), `schema_version`, jumlah berkas/byte, apakah Let's Encrypt ikut, kunci `.env` yang **akan** ditambahkan, dan direktori safety snapshot yang akan dipakai. Exit **0** = rencana terbentuk. Dry-run tetap **mengunduh** bundle dan **juga menuntut worker mati**, tetapi tidak menulis berkas maupun `restore-status.json`.

**6. Jalankan restore sungguhan.**
```bash
docker compose run --rm --no-deps webman php cli/relocate.php restore --snapshot=latest
```
Varian opsi:
- `--force` — impor menimpa DB tujuan yang sudah berisi, berkas rahasia yang isinya berbeda, dan/atau direktori Let's Encrypt/`apps/` yang tidak kosong. **Safety snapshot DB** (`deploy.db_backup_dir`, default `<direktori SQLite>/backup`; reason `pre-relocate-restore`) dibuat **sebelum** apa pun ditimpa, dan berkas yang ditimpa disalin ke `<nama>.bak` (0600) — `.bak` hanya menyimpan salinan **pra-restore terakhir**: `--force` berikutnya menimpanya, jadi jangan mengandalkannya sebagai arsip.
- `--no-letsencrypt` — jangan salin sertifikat dari bundle (mis. akan menerbitkan ulang setelah DNS diarahkan).
- `--dotenv=none` — jangan sentuh `.env` (tanpa `.env.restored`); default `merge` hanya menambahkan kunci rahasia allowlist yang belum ada (`SESSION_SECRET`, `AWS_*` spesifik, `RESTIC_REPOSITORY`/`RESTIC_PASSWORD_FILE`, `CLOUDFLARE_CREDS`, prefiks `DUITKUG_`/`DUITKU_`/`SMTP_`) — `APP_DOMAIN`, `PORT_RANGE_*`, `RAMES_*`, dan kunci path tidak pernah ditimpa.

Exit code: **0** sukses · **1** usage atau kegagalan saat menerapkan (restic gagal, bundle ambigu, safety snapshot `busy`, salin/ganti DB gagal) · **2** preflight (worker hidup, DB tujuan berisi tanpa `--force`, manifest/sha256/`integrity_check` gagal, `schema_version` terlalu baru, direktori Let's Encrypt/`apps` tidak kosong, dsb.).

**7. Periksa hasil sebelum menyalakan dashboard.**
```bash
cat runtime/state-backup/restore-status.json          # bila ada — status ok|error, snapshot, safety_snapshot, warnings
ls -l .env.restored                                   # hasil merge .env (0600) — tinjau sebelum dipakai
ls -l database/restic/                               # password.restored / password.bak bila bentrok
ls -l database/env/ | grep -E 'restored|\.bak'       # env app yang bentrok
```
`status:"error"` berisi `snapshot`, `error` (tanpa rahasia), dan `safety_snapshot`; **DB lama tetap utuh** karena penggantian DB dilakukan paling akhir. Status bersifat **best-effort**: bila direktori `runtime/state-backup/` tidak writable, restore tetap berjalan tetapi **tidak** meninggalkan jejak status — periksa keluaran CLI dan berkas hasil (`.restored`/`.bak`) sebagai gantinya. Hanya **satu** status terakhir disimpan, jadi status sukses sebelumnya ikut tertimpa oleh `error`. Perbaiki sebabnya (baca pesan), lalu ulangi langkah 5–6.

> **GOTCHA — jangan biarkan passphrase repo volume server C tertimpa.** `database/restic/password` adalah passphrase repo **volume** server C (backup §8h yang dibuat di sana). Bila passphrase bundle berbeda, restore **mempertahankan** berkas target dan menulis `password.restored`. Bila Anda memakai `--force`, salinan lama ada di `password.bak` (0600) — hanya salinan **terakhir** (restore `--force` berikutnya menimpanya). **JANGAN** menghapus `password.bak` sebelum yakin passphrase mana yang dipakai repo volume server C — passphrase yang salah membuat backup volume tidak bisa dibuka.

**8. Nyalakan dashboard.**
```bash
docker compose start webman
```
Login dengan user dari DB bundle (sesi lama sudah dibersihkan). Reload Nginx terjadi saat container start.

**9. Verifikasi state.**
- Baris server `local` (halaman `/servers`) menampilkan **hostname**, `APP_DOMAIN`, dan `PORT_RANGE_*` **server C** (bukan server A).
- Daftar app kembali lengkap; status tiap app `unknown`/stage `restored` (sebelum langkah 10) dan riwayat deploy memuat satu entri **restore** (`status: info`, bukan deploy aktif) — vhost belum ada, app belum berjalan.
- `runtime/state-backup/status.json` (backup) tetap ada; cache runtime lama (`agent-tls`, `agent-jobs`, `terminal`, `adminer-*`, `files-transfer`, `sessions`) sudah dibersihkan.

**10. Segarkan status app — `reconcile` (tanpa job/deploy).**
```bash
# rencana: hitung perubahan, TANPA menulis apa pun
docker exec rames-webman php cli/relocate.php reconcile --server=local --dry-run

# terapkan (app di host dashboard)
docker exec rames-webman php cli/relocate.php reconcile --server=local

# app di server agent (ulangi per server agent yang punya app)
docker exec rames-webman php cli/relocate.php reconcile --server=<idAgent>
```
`reconcile` membaca keadaan server pemilik app — agent lewat `GET /apps/{id}` **tanpa job**, server lokal lewat Docker Engine — lalu menulis **hanya** state (`status`, `stage`, `message`, `error`, `containers`, `deploy_history`, state SSL app agent) dan `host_ports` **hanya bila kosong**. App lokal: `running` bila ada container berjalan (selain itu `stopped`), `stage`/`message`/`error` dibersihkan, **status SSL tidak disentuh** (tidak bisa diverifikasi tanpa membaca config Nginx). Read-only terhadap container (tanpa `compose`, tanpa start/stop/remove), idempoten (`unchanged` bila sudah sama, `updated_at` tidak berubah), dan **tidak** mengubah nama, `server_id`, env, SSH key, subdomain, atau domain. Karena kolom Domain di `/apps` dibaca dari `containers[].ports`, kolom itu terisi lagi setelah reconcile. Exit: **0** sukses (termasuk `--dry-run`) · **1** ada `failed` · **2** tanpa sasaran/server tak dikenal. Rincian: SPECS §8m.16, ARCHITECTURE §5.15c.

| Gejala di keluaran | Arti | Tindakan |
|---|---|---|
| `warning: <app>: Proyeksi app tidak ditemukan di server agent — jalankan claim/adopt.` | app menunjuk server agent tetapi agent tidak punya proyeksinya (404) ⇒ `status=unknown`, `stage=unreconciled` (bukan `failed`) | picu job app-scoped agar proyeksi ditulis ulang: **simpan domain/subdomain** (app harus sudah punya host port) atau **Deploy Ulang**, lalu `reconcile` lagi; app yang memang belum pernah ada di agent ⇒ **claim/adopt** ([Jadikan server lama (A) agent lalu claim app-nya](#jadikan-server-lama-a-agent-lalu-claim-app-nya)) |
| `failed: <app> — Gagal menarik proyeksi app dari server agent: …` | agent tak terjangkau / token atau PEM salah; app **tidak** diubah | **Servers → Test connection**, perbaiki penyebabnya, ulangi reconcile |
| `skipped: <app> [<server>] — busy` | app `status=deploying` atau `stage=migration` — sengaja dilewati agar penanda sibuk tidak terhapus | tunggu deploy/migrasi selesai, jalankan lagi |
| semua baris `unchanged` | state sudah sinkron | tidak ada tindakan |

> **GOTCHA — app lokal yang sebenarnya berjalan di server lain tampil `stopped`.** `--server=local` hanya membaca Engine host dashboard; container app yang masih hidup di server lama (A) tidak terlihat di sana. Itu bukan kegagalan reconcile — selesaikan lewat **claim** (record dipindah ke agent A, state ditarik dari A) sebelum mengharapkan status `running`.

**11. Deploy ulang app lokal.** Buka tiap app → **Deploy Ulang** agar container dibuat, host port dialokasikan, dan **vhost Nginx ditulis**. App di server agent tetap perlu server agent itu hidup (state app ikut, tapi containernya di server lain).

**12. SSL.** Terbitkan ulang setelah DNS mengarah ke server C (HTTP-01), atau pakai sertifikat yang ikut bundle (`--no-letsencrypt` tidak dipakai). Pastikan `ADMIN_EMAIL` server C terisi.

**13. Server lama (A) sebagai agent + claim app — sudah ada** (fase 3): lihat [Jadikan server lama (A) agent lalu claim app-nya](#jadikan-server-lama-a-agent-lalu-claim-app-nya). Ini **bukan** bagian restore dan **bukan** migrasi: container lama tetap berjalan di A. Untuk memindahkan app + data, lihat [Memindahkan app antar-server (beserta data)](#memindahkan-app-antar-server-beserta-data).

> **GOTCHA — `STATE_BACKUP_DIR` kustom mengubah letak `manifest.json` di snapshot.** `restic restore` mempertahankan path absolut snapshot, jadi bundle bisa muncul di `…/<state_backup_dir>/staging/<timestamp>/manifest.json` — bukan hanya `runtime/state-backup/...`. Restore menerima pola umum `…/staging/<14 digit>(-hex)?/manifest.json` **dan** turunan `STATE_BACKUP_DIR` yang dikonfigurasi, sehingga nilai kustom tetap dikenali; `manifest.json` di luar pola itu **tidak pernah** dipilih. Bila satu snapshot memuat **dua** kandidat sah (sisa staging run yang gagal), restore menolak dengan pesan **"ambigu"** (exit 1) — jangan menebak: pakai snapshot yang hanya memuat satu bundle, atau periksa isi snapshot dengan `restic ls` sebelum memilih.

> **DILARANG** menjalankan restore saat dashboard hidup, menjalankannya dari timer, atau menyalin `rames.sqlite` manual dari bundle ke `database/` (tanpa safety snapshot, tanpa reset state app, tanpa membuang `-wal`/`-shm` lama).

### Jadikan server lama (A) agent lalu claim app-nya

Fase 3 relokasi (SPECS §8m.14, alur §5.47): dashboard sudah pulih di server **C** (setelah [Restore dashboard ke server baru (relokasi)](#restore-dashboard-ke-server-baru-relokasi)), sedangkan **container app** yang dulu dikelola dashboard **masih berjalan di server A**. Langkah ini menyelaraskan **record** app di C dengan keadaan nyata di A: A didaftarkan sebagai server `kind=agent`, lalu app lokal di-**claim** ke A.

Yang dilakukan claim — dan yang **tidak**:

- **Ya**: menulis proyeksi app + managed env (+ deploy key) di agent A, mengamati container yang sudah berjalan (**op `adopt`**), memindahkan record app di C ke `server_id` A, lalu menyalin **state** (`status`/`containers`/`deploy_history`/SSL) dari A ke C.
- **Tidak**: clone repo, `docker compose up/down`, memindahkan volume/data, menghapus direktori, atau menulis vhost Nginx. Claim **bukan** migrasi — bila server A dan dashboard C berada di **host/daemon yang sama**, gunakan [Konsolidasi app dari agent ke local](#konsolidasi-app-dari-agent-ke-local-host-yang-sama) (volume tidak disalin); untuk host berbeda gunakan [Memindahkan app antar-server (beserta data)](#memindahkan-app-antar-server-beserta-data).

**1. Pasang agent di A (direktori terpisah dari dashboard lama).**
```bash
curl -fsSL https://raw.githubusercontent.com/yllumi/rames/main/install.agent.sh -o /tmp/rames-install-agent.sh \
  && sudo bash /tmp/rames-install-agent.sh --dir /opt/rames-agent --domain agent-a.example.com --email ops@example.com
```
Installer ini menghasilkan `secrets/agent.env` (token + TLS self-signed) dan mencetak **blok onboarding** (URL, token, fingerprint, PEM) — itu yang dipakai di langkah 3. **Installer menolak direktori dashboard lama** (punya `.env`/`database/apps.json`/`apps/` berisi), jadi jangan mengarahkan `--dir` ke direktori dashboard A.

**2. Hentikan dashboard lama di A — JANGAN hapus volume `rames`.**
```bash
cd /opt/rames          # direktori dashboard LAMA di A
docker compose stop webman
```
> **DILARANG** menjalankan `docker compose down -v` atau menghapus named volume `rames` di A. Volume itu memuat basis data/state dashboard lama dan — yang lebih penting di langkah ini — **container app yang di-claim tetap berjalan**; claim tidak memindahkan apa pun, jadi A tetap host app sampai Anda memutuskan lain. Berkas `.env`/DB lama juga berguna sebagai pembanding bila ada yang perlu ditinjau.

**3. Daftarkan A sebagai server agent di C.** Login admin di dashboard C → **Servers → Add Server**: isi nama, URL `https://<ip-A>:8443`, token, dan **PEM** dari blok onboarding, plus domain server & rentang port. Klik **Test connection**.

> **WAJIB — Test connection setelah memasang/memperbarui agent.** Dukungan op `adopt` dibaca dari **registry** (`servers.capabilities`, hasil Test connection), bukan ditebak dari versi. Baris server yang belum pernah diuji akan ditolak claim dengan pesan "agen belum melaporkan dukungan op `adopt`".

**4. (Opsional) Lihat project compose yang masih berjalan di A.** Read-only, dari CLI dashboard C:
```bash
docker exec rames-webman php cli/relocate.php inventory --server=<idA>
docker exec rames-webman php cli/relocate.php inventory --server=<idA> --json
```
Keluarannya: `project`, `state`, `containers`, dan `working_dir` (path **host** A) — dipakai untuk mencocokkan project compose dengan record app. Project Rames sendiri (`rames`, `rames-agent`) tidak pernah muncul; daftar dipotong di 200 project dan ditandai `truncated`. Perintah ini **hanya** untuk admin (path host tidak diekspos ke UI). Exit **2** = server tak ada/bukan agent/tidak terjangkau.

**5. Dry-run claim (tidak menulis apa pun, tidak memanggil HTTP).**
```bash
docker exec rames-webman php cli/relocate.php claim --server=<idA> --dry-run
```
Ringkasannya menyebut app mana yang akan di-claim dan mana yang **di-skip**. App `origin=folder` (folder project host) dan `origin=imported` (project compose eksternal) **tidak bisa** di-claim; app yang sudah menunjuk server lain juga di-skip.

**6. Jalankan claim.**
```bash
# semua app yang masih lokal (server_id=local)
docker exec rames-webman php cli/relocate.php claim --server=<idA>

# atau satu app
docker exec rames-webman php cli/relocate.php claim --server=<idA> --app=<idApp>
```
Setiap app diproses satu per satu: `server_id` diset → job `adopt` dikirim ke A → state ditarik dari A. Keluaran CLI: baris `claimed:`, `skipped:`, dan `failed:`.

> **GOTCHA — claim TANPA `--app` memproses SEMUA app lokal di C.** Bila di C sudah ada app baru yang benar-benar berjalan **di C** (dibuat setelah restore), app itu ikut dipindahkan record-nya ke A dan muncul sebagai `stopped` di sana (project-nya tidak ada di A). Pakai `--app=<idApp>` untuk daftar yang spesifik, atau periksa `claim --dry-run` (yang justru menampilkan rencana seluruh app) sebelum menjalankannya. Claim juga **tidak** memverifikasi bahwa project app benar-benar ada di A: project tidak ditemukan ⇒ app tetap diadopsi dengan `status='stopped'` (adopt bukan deploy).

- **Job `adopt` gagal** ⇒ `server_id` dikembalikan seperti semula dan app dilaporkan `failed` (exit **1**). Perbaiki sebabnya (mis. agent mati/Engine tak terbaca) lalu ulangi.
- **Job sukses tetapi state belum tersalin** ⇒ app tetap **`claimed`**, `status='unknown'`, `stage='claimed'`, dan CLI mencetak baris `warning:`. **Jangan** mengulang claim hanya karena warning ini — cukup **Refresh/Test connection** di halaman Servers agar state tersegarkan.
- `skipped` **bukan** kegagalan (exit tetap 0).

**7. Periksa hasil di dashboard C.**
- Detail app: status/container/riwayat deploy mengikuti A. Bila muncul alert `alert-info` berikon pesan, judulnya mengikuti `stage`: **Status belum tersalin** (`stage='claimed'` — jalur "job sukses tetapi state belum tersalin" pada langkah 6) atau **Status belum diketahui** (`status='unknown'` tanpa stage) — jalankan Refresh/Test connection di halaman Servers; alert hilang setelah state tersalin.
- Daftar `/apps`: badge `unknown` menyimpan pesan yang sama di tooltip.
- Kolom **Server** pada baris app menunjuk server A (badge `agent`).

**8. Setelah claim.** Container app tetap berjalan di A; semua operasi lanjutan (Deploy Ulang, stop/start, SSL, log, terminal, backup volume) dieksekusi **di A** lewat agent. Vhost Nginx lama di host A tetap dipakai apa adanya — claim tidak menulis vhost; bila vhost belum ada/salah, **Deploy Ulang** app di A yang menuliskannya.

> **GOTCHA — claim bukan migrasi dan bukan backup.** `adopt` tidak menyalin volume/artefak app: mematikan atau menghapus volume/project app di A akan menghilangkan app-nya walau record di C terlihat sehat. Backup volume app tetap mengikuti [Backup Volume ke S3 (restic)](#backup-volume-ke-s3-restic) (per server), dan backup **state** dashboard tetap terpisah ([Backup state dashboard ke S3 (relokasi)](#backup-state-dashboard-ke-s3-relokasi)).

> **DILARANG** mengandalkan `claim` untuk memindahkan app ke server lain, memakainya pada app `origin=folder`/`origin=imported`, atau menjalankannya tanpa **Test connection** pada baris server A (capability `adopt` fail-closed).

### Memindahkan app antar-server (beserta data)

Fase 4a relokasi (SPECS §8m.15, alur §5.48): memindahkan **satu** app managed — record di control plane, **volume project**, dan **berkas bind di dalam direktori app** — dari server sumber ke server target. Container **tidak** disalin: target men-deploy ulang (membuat container, volume kosong, dan vhost Nginx baru). Migrasi **tidak** menghapus apa pun di sumber (finalize belum ada). Tersedia lewat **UI dashboard** (detail app → tab **Info** → kartu **Server & Migrasi** → **Pindahkan server**; owner/admin saja) maupun **CLI** — keduanya memakai `MigrationLauncher`/`MigrationService` yang sama dan menulis rekaman di `runtime/relocate/migrations/`.

> **Bila sumber dan target berada di host/daemon yang sama**, jangan pakai `migrate` untuk app **legacy `local`**: `localize` sudah **dinonaktifkan** (exit 2, dashboard bukan target deploy) dan jalurnya kini **`agentify`** — lihat [Memindahkan app legacy lokal ke server agent](#memindahkan-app-legacy-lokal-ke-server-agent-agentify) (SPECS §8m.18). Untuk app yang sudah di server agent, tetap gunakan `migrate` antar-agent.

**Yang dipindahkan / tidak**

| Data | Ikut? | Keterangan |
|---|---|---|
| Record app (`apps`) | ya | `server_id` dipindah; status distel `unknown`/`stage=migration`, container/`host_ports` direset (dipulihkan saat rollback) |
| Named volume project | ya | snapshot restic `kind:volume`; dipulihkan ke volume **yang dibuat deploy target** |
| Berkas bind di dalam direktori app | ya | snapshot `kind:files` (mode `migrate` bind-only); `.git` dikecualikan |
| Container, image, compose, vhost Nginx | tidak | dibuat ulang oleh **deploy target** |
| Bind di luar direktori app, `~`, variabel tak dikenal | tidak | preflight **menolak** dengan daftar path; pindahkan manual atau pakai `--no-data` |
| Data sumber | tetap | sumber hanya dibaca (`:ro`); tidak ada `down -v`/`volume rm` |

**1. Siapkan repo migrasi + passphrase — lewat dashboard (disarankan).**
Repo migrasi adalah repo restic **ketiga**, terpisah dari repo volume app (`RESTIC_REPOSITORY`) dan repo state (`RESTIC_STATE_REPOSITORY`). Simpan **satu** passphrase yang sama untuk semua server (password manager). **Repo migrasi kini global — satu repo untuk semua server agent** (sumber **dan** target), disimpan di store SQLite `restic_migration` (dokumen global id `migration`); jangan memakai path per-server seperti `…/<nama-server>-migration`.

1. Buka **Config → tab Restic & S3** (`/nginx?tab=restic`, admin-only) — **bukan** form server.
2. Isi **Repository** (bentuk backend, mis. `s3:https://<endpoint>/<bucket>/rames/migration` — bukan URL http(s) polos dan tanpa kredensial di URL), **Region S3** (opsional), **Access key ID**, **Secret access key**, dan **Passphrase repo** (passphrase yang sama untuk semua server).
3. Simpan. Nilai rahasia tidak pernah dirender kembali — field hanya menampilkan penanda "tersimpan" (ringkasan publik memakai `has_*` + sidik jari 8 hex, tanpa nilai). Simpan mendorong konfigurasi ke **semua server agent** lewat `POST /system/restic-config` dan menjalankan `restic init` idempoten + probe di tiap agent: berhasil semua ⇒ pesan "Diterapkan ke N server agent"; sebagian gagal ⇒ pesan peringatan berisi server + galat (`results`), tetapi konfigurasi global **tetap tersimpan** (`synced_at`/`sync_error` tercatat) — ulangi simpan setelah agent hidup. Tanpa server agent, konfigurasi tersimpan saja.
4. Centang **Hapus konfigurasi repo migrasi global** (`restic_clear=1`) lalu simpan untuk menghapus konfigurasi global. Berkas di agent tidak dihapus sampai ditimpa konfigurasi lain.

Menyimpan Config **tidak** membutuhkan recreate container: agent menulis `secrets/agent-restic.env` (0600) + berkas passphrase `database/restic/migration-password` (0600), dan operasi restic berikutnya membaca berkas itu lebih dulu daripada env. Route per-server lama (`/servers/{id}/restic/test|init`) dan panel Restic & S3 di form server sudah dihapus.

> **Form provisioning.** `/servers/provision` **tidak** lagi punya field restic. Worker `cli/provision.php` mendorong konfigurasi global `MigrationResticStore::get()` ke agent yang baru terdaftar via `ServerResticConfig::sync(..., 'init')` setelah registrasi (tanpa berkas sementara). Kegagalan push hanya menjadi peringatan pada status job (provisioning tetap sukses).

> **Terpisah — repo backup volume per server agent.** Atur di **Servers → detail server agent** (`/servers/{id}`), panel **Backup volume — Restic & S3** (hanya edit server agent; server lokal & create tidak menampilkan). Saat disimpan **bila konfigurasi backup berubah** (field kosong = pertahankan nilai tersimpan ⇒ tidak berubah, tanpa panggilan agent), dashboard mengecek kredensial + meng-`init` repo di agent **sebelum** menulis server (fail-fast: gagal ⇒ berkas agent di-rollback dan simpan server dibatalkan). Agent menulis `secrets/agent-volume-restic.env` (0600) + `database/restic/password` (0600), dan `VolumeBackupResticConfig::effective()` memprioritaskannya di atas env `RESTIC_REPOSITORY`/`RESTIC_PASSWORD_FILE`/`AWS_*` (env lama tetap fallback).

**2. (Fallback) set env di dashboard dan agent, lalu recreate.**
Dashboard tetap butuh repo migrasi untuk sisi lokal `.env`:
```dotenv
RESTIC_MIGRATION_REPOSITORY=s3:https://<endpoint>/<bucket>/rames-migration
RESTIC_MIGRATION_PASSWORD_FILE=            # kosong = <proyek>/database/restic/migration-password
MIGRATION_TIMEOUT=3600
MIGRATION_IMAGE=
```
Agent sumber & target — **hanya bila tidak memakai form dashboard**: tambahkan kunci yang sama di **wilayah operator** `secrets/agent.env` (baris setelah `# rames-installer:preserved`), lalu recreate:
```bash
cd /opt/rames-agent
./agent/install.sh            # idempoten: memperbarui kunci terkelola, mempertahankan wilayah operator
docker compose -f docker-compose.agent.yml -p rames-agent up -d --force-recreate
```
`restart` **tidak cukup** — `env_file` dibaca saat container dibuat, jadi menulis `secrets/agent.env` tanpa recreate **tidak** mengubah nilai yang dipakai agent. Untuk dashboard: `docker compose up -d` setelah mengubah `.env`.

> **WAJIB — Test connection ulang.** Capability `migration_push`/`migration_pull` dibaca dari **registry** (`servers.capabilities`, hasil Test connection), bukan ditebak dari versi. Agent yang baru diperbarui/di-recreate tetapi belum diuji akan ditolak migrasi.

> **GOTCHA — env vs berkas.** Jangan "memperbaiki" konfigurasi restic dengan menulis `secrets/agent.env` manual lalu berharap nilainya berlaku — env hanya dibaca saat container **dibuat**. Jalur yang berlaku tanpa recreate adalah **Config → Restic & S3** untuk repo migrasi global (`secrets/agent-restic.env`) dan **detail server** untuk repo backup volume (`secrets/agent-volume-restic.env`). Bila tetap memakai env, recreate lalu Test connection.

**Bila dua galat ini muncul saat migrasi:**

| Gejala | Sebab | Perbaikan |
|---|---|---|
| Agent menjawab **"repository does not exist"** | repo baru belum di-`init` (Config belum disimpan ulang sejak repo dibuat, atau agent belum terjangkau saat simpan) | Buka **Config → Restic & S3**, simpan ulang (init+probe berjalan di semua agent) atau `restic init` manual di agent itu; periksa `results`/`sync_error` |
| Agent menjawab **"Repo restic migrasi belum dikonfigurasi"** | agent belum menerima konfigurasi: `secrets/agent-restic.env` belum ada dan env fallback belum di-recreate | Buka **Config → Restic & S3** (repository + passphrase), simpan (didorong ke semua agent; init+probe); periksa `sync_error` bila agent sedang tidak terjangkau |

**3. Cek prasyarat app.**
- **Target wajib server `kind=agent`**: `--to=local` **ditolak** (exit 2) — dashboard bukan target deploy (SPECS §7.14a). App legacy `local` pada host/daemon yang sama dipindahkan dengan **`agentify`**, bukan `migrate` (lihat [Memindahkan app legacy lokal ke server agent](#memindahkan-app-legacy-lokal-ke-server-agent-agentify)).
- App **managed** (bukan `origin=folder`/`imported`); server sumber dan target **aktif**; sumber ≠ target.
- Target belum memakai nama app, subdomain/custom domain, host port, atau prefix container yang sama.
- Target punya ruang disk yang cukup untuk data (volume + berkas).
- Tidak ada deploy/migrasi lain pada app itu (`status=deploying`/`stage=migration` ditolak).

**4. Dry-run (tidak menulis apa pun).**
```bash
docker exec rames-webman php cli/relocate.php migrate --app=<idApp> --to=<server_id> --dry-run
```
Status `planned` dan tanpa lock/rekaman. Bila sumber adalah agent, bind luar direktori app baru diperiksa saat job `migration_push` berjalan (dry-run hanya memberi warning).

**5. Jalankan migrasi — lewat UI (disarankan) atau CLI.**

**5a. UI dashboard.** Hanya **owner app atau admin global** (ability `migrate`) yang melihat tombol; operator/viewer tidak (server tetap menolak **404**).

1. Buka detail app → tab **Info** → kartu **Server & Migrasi** (menampilkan server saat ini).
2. Tekan **Pindahkan server**. Tombol nonaktif dengan alasan bila: app hasil impor (`origin=imported`), app legacy `local` (pakai `agentify`), tidak ada server agent lain, atau target belum melaporkan capability `migration_pull` (perbarui agen di server tujuan lalu **Test connection** di `/servers`).
3. Pilih **server tujuan** dan tentukan **sertakan data** (default ya). Tanpa data = app sumber tetap dihentikan sementara agar tidak berjalan ganda.
4. Kirim. Preflight berjalan sinkron (galat **422** tampil di modal), app/migrasi yang sedang berjalan ditolak **409**, worker gagal dijalankan **500** — semuanya tanpa perubahan pada app.
5. Progres dipantau otomatis (polling 3 detik; berhenti saat tab tidak aktif): `queued → stop → push → switch → deploy → stop-target → pull → start-target → state → backup → done` (atau `error`). Halaman dimuat ulang saat status terminal.
6. Setelah `done`, kartu menampilkan panduan **manual** (DNS, SSL, teardown sumber, backup) — lanjutkan ke langkah 6–10 di bawah.

**5b. CLI.**
```bash
docker exec rames-webman php cli/relocate.php migrate --app=<idApp> --to=<server_id>
```
Opsi lain: `--no-data` (lewati push/pull; app sumber tetap dihentikan agar tidak dobel) dan `--keep-target-on-failure` (target dibiarkan ter-deploy saat rollback).

Urutan internal: preflight → stop sumber → push data → pindah `server_id` → deploy target (volume kosong) → stop target → pull data → start target → tarik state → **remap riwayat backup** → `done`.

**6. Verifikasi sebelum menyentuh sumber.**
- CLI mencetak `status: done`, daftar volume + snapshot, dan status berkas (`ok`/`skipped`).
- Dashboard: app menunjuk server target; container `running`; log deploy target bersih.
- Uji HTTP app dari target (DNS belum dipindah: pakai `curl -H 'Host: <domain>' http://<ip-target>/` atau hosts file).
- Cek data: file hasil upload, isi database, dan volume (`docker volume ls` di target) — bandingkan dengan sumber.
- Cek `runtime/relocate/migrations/<id>.json` dan `.log` bila ada langkah yang perlu ditinjau.

**Bila gagal.** Kegagalan **sebelum** switch: app sumber di-start kembali, tanpa teardown. Kegagalan **setelah** switch: migrasi **rollback** — `server_id` kembali, state + `host_ports` sumber dipulihkan, app sumber di-start, dan target di-teardown (kecuali `--keep-target-on-failure`). Record `status=error` + `rolled_back=true`; CLI mencetak “gagal & di-rollback”. Exit code: **2** = konfigurasi (preflight/opsi/lock tidak bisa disiapkan), **1** = lock dipegang (“Migrasi ditolak”) atau kegagalan migrasi nyata.

**7. DNS cutover.**
Setelah app di target terbukti sehat, arahkan DNS ke IP target (kartu migrasi berstatus `done` menampilkan daftar subdomain/custom domain/alias app dan `to_address` server tujuan — pakai daftar itu agar tidak ada domain yang terlewat):
- record subdomain app (`<name>.<APP_DOMAIN>`) dan setiap `custom_domain`/domain tambahan/alias;
- turunkan TTL **sebelum** cutover (mis. 300 detik) agar perubahan cepat menyebar dan rollback DNS mudah;
- jangan mengubah DNS sebelum verifikasi — bila migrasi gagal dan rollback, DNS yang sudah pindah akan menunjuk server yang salah.

**8. Sertifikat SSL.**
Migrasi **tidak** memindahkan/menerbitkan sertifikat (UI juga menampilkan pengingat ini setelah migrasi selesai). Pilihan:
- **Terbitkan ulang HTTP-01 setelah DNS mengarah ke target** (port 80 target terbuka untuk semua sumber), lewat tab SSL app di dashboard target; atau
- **Salin `/etc/letsencrypt`** dari sumber ke target (termasuk `archive/` + `live/`, izin & symlink) sebelum/saat cutover, lalu reload Nginx target. Pastikan `ADMIN_EMAIL` server target terisi.
Migrasi **tidak** memakai DNS-01 Cloudflare API; bila challenge DNS diinginkan, itu konfigurasi SSL manual terpisah di server target.

**9. Backup — riwayat dipindah, snapshot tidak.**
Setelah migrasi sukses, dashboard memindahkan **metadata** seleksi + riwayat backup volume yang benar-benar dipindahkan ke scope server tujuan (`BackupSelection::remapBetweenServers()`/`BackupRegistry::remapBetweenServers()`), sehingga tab Backup app menunjuk server baru. Kegagalan remap **tidak** menggagalkan migrasi — tercatat sebagai **warning** di rekaman; `--no-data` tidak meremap (warning).

Yang **tidak** ikut: snapshot lama tetap berada di repo restic **server sumber** (`RESTIC_REPOSITORY` server itu). Restore dari server tujuan hanya berhasil bila repo restic server tujuan dapat membaca snapshot tersebut.

- Bila server tujuan memakai **repo/bucket/zone yang sama** (atau prefix yang mencakup snapshot lama), restore lama bisa langsung dipakai.
- Bila **tidak**, jalankan **Backup sekarang** dari tab Backup app setelah app stabil untuk membuat baseline baru di repo target; snapshot lama tetap dapat dipulihkan dari server sumber selama data sumber belum dihapus.
- Jangan menghapus data sumber sebelum baseline target ada.

**10. Teardown sumber — MANUAL.**
Finalize/penghapusan sumber otomatis **belum ada**. Setelah verifikasi data + DNS + SSL + baseline backup stabil:
1. (Opsional) buat backup terakhir volume sumber.
2. `docker compose stop` / `down` **tanpa `-v`** di sumber; hapus vhost Nginx app di sumber.
3. Baru setelah yakin, hapus volume/data sumber secara manual.

> **DILARANG** menghapus volume/direktori sumber sebelum verifikasi target selesai — migrasi hanya membaca sumber, jadi sumber adalah salinan terakhir bila target bermasalah. Juga **DILARANG** memakai `docker compose down -v` sebagai langkah “bersih-bersih” otomatis.

> **GOTCHA — path berkas dobel.** Bila memulihkan manual dengan restic, ingat snapshot berkas menyimpan `/data/<rel>` (bind `<appDir>:/data`). Restore **wajib** `--target /`; `--target /data` menghasilkan `<appDir>/data/<rel>`.

### Konsolidasi app dari agent ke local (host yang sama)

> **DINONAKTIFKAN (Fase 5a).** `php cli/relocate.php localize` kini **selalu exit 2** (*"localize dinonaktifkan: dashboard tidak lagi menjadi target deploy; gunakan server agent (agentify menyusul)"*) — tidak ada store/HTTP yang disentuh. Dashboard adalah **control plane** dan app hanya dijalankan di server `kind=agent` (SPECS §7.14a); arah resmi memindahkan app legacy `local` → agent adalah **`agentify`** — lihat [Memindahkan app legacy lokal ke server agent](#memindahkan-app-legacy-lokal-ke-server-agent-agentify) (SPECS §8m.18). Prosedur di bawah disimpan sebagai **referensi historis implementasi**, **bukan** langkah yang boleh dijalankan.

Fitur `localize` (SPECS §8m.17, alur §5.49): mengubah app milik server **agent** yang berjalan di **Docker daemon yang sama** dengan dashboard menjadi app `local` — setara app baru dashboard. Named volume **tidak dipindahkan**: nama project compose tidak berubah, sehingga volume lama otomatis dipakai deploy lokal. Berkas yang dipindahkan adalah **seluruh direktori app** (`include_app_dir=true`; app mode compose: `.git` dikecualikan; app repo Git: `.git` **ikut** — wajib untuk deploy/rebuild; `node_modules`/`.next`/`vendor` ikut) — bukan hanya daftar bind, karena root app agent berbeda dari root app lokal meski host/daemon sama. Downtime terjadwal; volume **tidak pernah** dihapus.

**Kapan dipakai — tidak lagi.** Tidak ada kondisi sah: CLI menolak semua pemanggilan (exit 2). Setelah restore dashboard, app yang berjalan di server lama tetap di **server agent** (claim menyelaraskan record); **jangan** mencoba menyatukannya ke `local`. Langkah 0–5 di bawah hanya referensi historis implementasi.

**Prasyarat (WAJIB).**

- Dashboard dan agent berbagi Docker Engine. `localize` membuktikannya lewat (a) nama container project lokal == `containers[].container_name` state agent, dan (b) nama volume project lokal == `GET /volumes?project=` agent. Tidak terbukti ⇒ app ditolak **tanpa efek samping**.
- Server agent aktif (`enabled`), `base_url` sah, dan **Test connection** sudah dijalankan setelah upgrade terakhir — dukungan op `migration_push`/`migration_pull` dibaca dari capability registry (`migration_push`), bukan ditebak.
- **Versi agent mendukung `include_app_dir` (WAJIB).** `localize` mengirim `include_app_dir=true` pada push (seluruh direktori app). Field ini **belum punya gate kapabilitas/versi** — Test connection hanya membuktikan op `migration_push` ada. Agent lama mengabaikannya dan menjalankan mode bind-only; hasilnya `files.status=skipped`/snapshot kosong dan `LocalizeService::assertFilesTransferred()` **fail-fast tepat setelah push** dengan pesan **"Agent &lt;id&gt; melewati pengiriman berkas app (status: skipped) — agent kemungkinan masih versi lama (belum mendukung include_app_dir)…"** — app agent di-start kembali, tidak ada switch/pull/deploy. Perbarui agent + jalankan **Test connection**, lalu uji satu app dulu. **Jangan menormalkan `skipped`** sebagai hasil wajar.
- Repo migrasi dashboard terkonfigurasi (`RESTIC_MIGRATION_REPOSITORY` + passphrase, lihat [migrate](#memindahkan-app-antar-server-beserta-data) langkah 1–2) dan agent memakai konfigurasi repo migrasi miliknya (dari Config global → `secrets/agent-restic.env`, atau env fallback).
- **Ukuran snapshot**: seluruh direktori app ikut (app repo Git **termasuk `.git`**; app mode compose `.git` dikecualikan; `node_modules`/`.next`/`vendor` **ikut**). Pastikan ruang repo migrasi & waktu push/pull memadai — pertimbangkan membersihkan artefak build sebelum menjalankan `localize` pada app besar.
- **`.git` app repo DILARANG dibuang.** `AgentArtifactMaterializer::ensureRepoClone()` menolak direktori tanpa remote `.git` (HTTP 500 "sudah ada dan bukan clone git") dan `LocalDeployer::rebuild()` menjalankan `git pull`; menghapus `.git` membuat deploy/rebuild berikutnya gagal. Direktori tujuan yang masih berisi clone/sisa lama **tidak** dibersihkan restore tanpa `--delete` (mis. `.git/index.lock` basi) — bersihkan manual atau arsipkan direktori sebelum migrasi, lalu verifikasi `git -C <appDir> remote -v` menunjuk `repo_url`.
- App managed (`origin` bukan `folder`/`imported`), tidak sibuk (`status=deploying`, `stage=migration|localizing`), dan tidak bentrok nama app/domain/prefix container di scope `local`.
- Tidak ada bind di luar direktori app — diperiksa saat push (berlaku juga pada mode direktori penuh); bila ada, push gagal **sebelum** switch dan app agent di-start kembali.

**0. Setelah memperbarui agent (sekali per server).** Recreate/upgrade agent, lalu jalankan **Test connection** di halaman server supaya capability `migration_push`/`migration_pull` terbaca ulang. Belum ada penanda `include_app_dir` di `capabilities`, jadi bukti praktisnya adalah hasil langkah 2: push harus `status=ok` dengan `paths=[""]` dan `snapshot` terisi; bila agent masih lama, `localize` berhenti dengan pesan **"agent kemungkinan masih versi lama …"** (lihat prasyarat).

**1. Dry-run (bukti same-host + rencana port, tanpa tulis/hapus).**

```bash
docker exec rames-webman php cli/relocate.php localize --server=<server_id> --dry-run
# satu app saja:
docker exec rames-webman php cli/relocate.php localize --server=<server_id> --app=<idApp> --dry-run
```

Periksa keluaran: daftar `container` dan `volume` yang dibuktikan sama, rencana port (`host→container`), dan warning (mis. rencana port memakai state agent karena direktori app belum ada). Dry-run **tidak** menulis store, tidak menulis rekaman, dan tidak menghapus apa pun.

**2. Jalankan konsolidasi.**

```bash
docker exec rames-webman php cli/relocate.php localize --server=<server_id>
```

Urutan internal: stop app di agent → `migration_push` **files-only + seluruh direktori app** (`include_volumes=false, include_app_dir=true`) → pindah `server_id=local` (`status=unknown`, `stage=localizing`, `containers=[]`, `host_ports` dihapus; metadata domain/SSL/env/limits/prefix dipertahankan) → hapus container sumber **tanpa volume** → pull berkas (`include_app_dir=true`: `--target /`, `--include /data`, tanpa `--delete`) ke direktori app lokal → alokasi host port dari rentang server `local` + tulis override → deploy lokal (vhost baru) → verifikasi `running` + tarik state → remap entri backup ke scope `local`.

Exit code: **0** sukses/`--dry-run` (app `skipped` bukan kegagalan), **1** bila ada app `failed` (termasuk yang sudah di-rollback), **2** untuk masalah konfigurasi (tanpa `--server`, server tak dikenal/bukan agent/`local`, capability belum dilaporkan, repo migrasi belum dikonfigurasi, setup lock gagal).

**3. Verifikasi per app (sebelum lanjut ke app berikutnya bila ragu).**

- CLI mencetak `status: done`, container, dan port (`41100→80`); warning `host_ports disesuaikan …` berarti vhost mungkin perlu ditulis ulang/reload.
- Dashboard: app berstatus `running`, server **Lokal**, domain/SSL masih sama seperti sebelumnya.
- Uji data: isi database/unggahan app (volume lama), berkas direktori app (`apps/<nama>/…` — `docker-compose.yml`/base compose **wajib ada** setelah pull; `.git` tidak ikut), dan log deploy lokal. Bandingkan daftar berkas dengan direktori app di server agent bila perlu.
- Uji HTTP: `curl -H 'Host: <domain>' http://127.0.0.1:<host_port>/` (DNS belum berubah) atau buka domain setelah DNS mengarah ke host ini.
- Backup: entri seleksi/riwayat volume app kini memakai kunci scope `local` (nama volume tanpa prefiks `{serverId}::`). Bila ada warning `target_exists`/`app_mismatch`, entri lama **tidak** ditimpa — tinjau manual di `/backups`.
- Rekaman: `runtime/relocate/localize/<runId>.json` + `.log`.

**4. Bila gagal.** Kegagalan **saat push** (termasuk fail-fast `skipped`/snapshot kosong dari agent lama): app agent di-start kembali, record `error` tanpa switch (`rolled_back=false`). Kegagalan **sebelum** switch lainnya: app agent di-start kembali, record utuh. Kegagalan **setelah** switch (termasuk fail-fast pull `skipped`): rollback — `server_id` kembali, state + `host_ports` asli dipulihkan, container lokal dihapus **tanpa volume**, agent di-deploy + di-start, state agent ditarik. Direktori app lokal **tidak** dihapus (pada host yang sama ia bisa berisi data bind app agent).

**5. Setelah semua app dilokalkan.** Proyeksi/artefak app di sisi agent tidak dibersihkan otomatis (finalize belum ada), dan repo migrasi mungkin memuat snapshot berkas sisa. Bila agent akan dipensiunkan, bersihkan proyeksi/artefaknya secara manual — **jangan** menghapus volume project di host itu sampai app `local` terbukti sehat dan backup terbaru ada.

> **DILARANG** menjalankan `docker compose down -v` atau `docker volume rm` pada project app kapan pun selama/setelah `localize`. Volume itu **bukan** salinan — ia satu-satunya data app dan dipakai ulang project lokal. Snapshot migrasi `localize` hanya berisi **berkas direktori app** (`include_app_dir=true`), **bukan** isi named volume.

### Memindahkan app legacy lokal ke server agent (agentify)

Fase 5b (SPECS §8m.18, alur §5.51): memindahkan **satu app legacy** yang masih berjalan di host dashboard (scope `local`, sisa instalasi lama) ke server `kind=agent` yang menunjuk **Docker daemon yang sama**. Ini **pengganti `localize`** (dinonaktifkan, exit 2) dan satu-satunya jalur resmi "menaikkan" app legacy ke agent. Downtime terjadwal: app lokal dihentikan, container agent dibuat ulang, lalu diverifikasi.

**Apa yang dipindah / tidak**

| Data | Ikut? | Keterangan |
|---|---|---|
| Record app (`apps`) | ya | `server_id` pindah ke agent; state turunan direset (`status=unknown`, `stage=agentifying`, `containers=[]`, `host_ports` dihapus), metadata (domain, SSL, env, limits, prefix, `repo_url`) dipertahankan |
| Direktori app (seluruh isi) | ya | `migration_push`/`migration_pull` dengan `include_app_dir=true` lewat repo migrasi; app repo Git **membawa `.git`**, app mode compose `.git` dikecualikan; `node_modules`/`.next`/`vendor` ikut |
| **Named volume project** | **tidak** | Nama project compose tidak berubah dan daemon-nya sama, sehingga project agent memakai volume yang **sudah ada**. **Tidak pernah dihapus/dipindah** |
| Container lokal | dihapus | `force`, `removeVolumes=false`, **tanpa** menghapus network |
| Host port | dialokasikan ulang | dari rentang port server agent (`PORT_RANGE_*` server itu); vhost agent memakai port baru |
| Sertifikat SSL | **tidak** | Pada host yang sama berkas certbot host biasanya sudah ada, tetapi verifikasi + reload Nginx agent tetap **manual** |

**Prasyarat (WAJIB).**

- **Dashboard dan agent berjalan kode versi commit ini** — op `migration_pull` harus ada di worker deploy agent; agen lama tanpa dukungan `include_app_dir` mengabaikan field itu dan **gagal saat pull** (lihat langkah 4).
- Server agent sudah terdaftar di **Servers**, `kind=agent`, `enabled`, dan **Test connection** dijalankan **setelah** upgrade terakhir. Capability `migration_pull` dibaca dari registry (`servers.capabilities`) — fail-closed; capabilities kosong ⇒ `agentify` berhenti dengan exit 2.
- **Repo migrasi terkonfigurasi di dashboard dan di agent**: `RESTIC_MIGRATION_REPOSITORY` + berkas passphrase (dashboard: `.env` + `database/restic/migration-password` atau `RESTIC_MIGRATION_PASSWORD_FILE`; agent: konfigurasi global **Config → Restic & S3** yang menulis `secrets/agent-restic.env`, atau fallback wilayah operator `secrets/agent.env` + recreate). **Passphrase wajib identik** — snapshot ditulis di sisi lokal dan dibaca di agent. Cara menyiapkan repo/passphrase: lihat [Memindahkan app antar-server](#memindahkan-app-antar-server-beserta-data) langkah 1–2 (repo ketiga yang sama).
- **Agent mendukung `include_app_dir`.** Belum ada gate kapabilitasnya: buktinya adalah hasil langkah 2 (`pull` sukses, direktori app agent terisi). Bila agen masih lama, agentify **rollback** (lihat langkah 4).
- App **legacy lokal**: tampil dengan badge `lokal (legacy)`, container-nya masih berjalan di host ini (Engine dashboard melihat project compose-nya). App legacy yang container-nya sudah hilang ⇒ jalankan `reconcile` lebih dulu.
- App **tidak sibuk** (`status=deploying`, `stage=migration|localizing|agentifying` ⇒ `skipped`), tidak ada **bind di luar direktori app**, dan tidak ada bentrok nama app/domain/prefix container di server agent.
- **Jadwalkan downtime** dan jalankan **satu app per waktu** — alokasi host port antar-app hanya dijaga lock per app, jadi agentify paralel bisa memperebutkan port yang sama.

**1. Dry-run (bukti same-host + rencana port, tanpa tulis/hapus).**

```bash
docker exec rames-webman php cli/relocate.php agentify --app=<idApp> --dry-run
# bila ada lebih dari satu kandidat agent di host/daemon yang sama, sebutkan targetnya:
docker exec rames-webman php cli/relocate.php agentify --app=<idApp> --server=<server_id> --dry-run
```

Periksa: daftar `container` dan `volume` yang dibuktikan sama (nama container Engine host == state app, daftar volume lokal == daftar volume agent), rencana `host→container` port dari rentang server agent, dan warning (mis. rencana port memakai metadata karena compose tidak memuat port). **Tanpa `--server`**, target diturunkan dari bukti: tidak ada kandidat/lebih dari satu ⇒ exit 2. Dry-run tidak mengambil lock, tidak menulis rekaman, dan tidak menghapus apa pun.

**2. Jalankan agentify untuk satu app.**

```bash
docker exec rames-webman php cli/relocate.php agentify --app=<idApp> [--server=<server_id>]
```

Urutan internal: stop app lokal → push **direktori penuh** (`include_volumes=false`) → pindah `server_id` ke agent → hapus container project lokal (volume dipertahankan) → alokasi host port rentang agent + tulis `compose_files`/`host_ports` → pull direktori penuh di agent → deploy agent → verifikasi `running` + penyelarasan `host_ports` → remap entri backup `{volume}` → `{serverId}::{volume}`.

Exit code: **0** sukses/`--dry-run`/`skipped`; **1** ada app `failed` (termasuk galat konektivitas Engine/agent dan kegagalan yang sudah di-rollback); **2** konfigurasi/preflight (app bukan legacy, origin folder/imported, bukti same-host tidak cocok, capability belum dilaporkan, repo migrasi belum dikonfigurasi, bind luar, setup lock gagal).

**3. Verifikasi.**

- CLI mencetak `agentified: <nama> [<server_id>] — running` dan daftar port; warning `host_ports disesuaikan …` berarti vhost mungkin perlu ditulis ulang/reload.
- Dashboard: app menunjuk server agent, `status=running`, container terlihat di tab detail; halaman `/apps` menampilkan server agent (bukan badge lokal).
- **Data**: buka app dan periksa isi database/unggahan — data hidup di **named volume yang sama**, jadi isinya harus identik dengan sebelum pemindahan.
- **Direktori app di agent**: `docker compose`/base compose ada di `<apps_path agent>/<name>`; untuk app repo Git pastikan `.git` ada (`git -C <appDir> remote -v` menunjuk `repo_url`).
- **URL/SSL**: uji `curl -H 'Host: <domain>' http://<ip-agent>:<host_port>/`, lalu uji HTTPS. Sertifikat **tidak** dipindah dan host port berubah ⇒ periksa vhost agent + reload Nginx agent, dan terbitkan ulang lewat tab SSL app bila perlu.
- **Backup**: entri seleksi/riwayat volume kini memakai kunci scope agent (`{serverId}::{volume}`); jalankan **Backup sekarang** lalu pastikan snapshot baru muncul. Bila ada warning `target_exists`/`app_mismatch`, entri lama tidak ditimpa — tinjau manual di `/backups`.
- Rekaman run: `runtime/relocate/agentify/<runId>.json` dan `.log` (tanpa secret).

**4. Bila gagal / rollback.** Kegagalan **sebelum** switch (stop/push) ⇒ app lokal di-start kembali, record utuh (`rolled_back=false`). Kegagalan **setelah** switch (termasuk agen lama yang mengabaikan `include_app_dir` sehingga pull `skipped`) ⇒ rollback: `server_id` kembali `local`, state + `host_ports` + `compose_files` lama dipulihkan, `stage=agentifying_rollback`, container agent dibersihkan **tanpa volume**, app di-deploy + di-start lokal, state lokal ditarik. Bila CLI menyebut container agent tidak bisa dibersihkan otomatis, hapus container-nya manual (`docker rm -f <container>`) — **jangan** pakai `-v`.

**5. Setelah app jalan di agent.**

- Ulangi per app; verifikasi app pertama sebelum lanjut.
- Proyeksi/artefak lama di sisi lokal (direktori app di `<apps_path dashboard>/<name>`, vhost lokal) **tidak** dibersihkan otomatis (finalize belum ada). Arsipkan/hapus manual **setelah** app di agent terbukti sehat dan backup terbaru ada.
- **Catatan volume:** named volume tidak dipindahkan karena daemon-nya sama — jangan "memigrasikan" volume dengan `docker volume rm`/`docker compose down -v`; itu menghapus satu-satunya salinan data.

> **DILARANG** menjalankan `docker compose down -v` atau `docker volume rm` pada project app kapan pun selama/setelah `agentify` — termasuk saat "membersihkan" container yang tersisa dari rollback. Snapshot agentify hanya berisi **berkas direktori app**, bukan isi named volume.

> **WAJIB** memakai `agentify` (bukan `migrate`) untuk app legacy `local` di host/daemon yang sama: `migrate` menyalin volume lewat repo migrasi (lambat, butuh ruang dua kali) dan `--to=local` memang ditolak; sedangkan `localize` sudah dinonaktifkan.

### Memindahkan direktori app hasil `claim`/`adopt` ke root agent (host yang sama)

App yang **sudah ter-claim** ke agent tidak bisa memakai `agentify` (itu hanya untuk app `server_id=local`). Bila direktorinya masih tertinggal di root control plane lama (mis. `/opt/rames/apps/<app>`) sementara agent memakai root-nya sendiri (mis. `/opt/rames-agent/apps/<app>`), agent akan menolak `start`/`deploy`/`rebuild`:

- `app repo Git`: *"Direktori artefak app (…) sudah ada dan bukan clone git (tanpa remote `.git`)"* — pemeriksaan `git -C <dir> remote get-url origin` berjalan **di dalam container agent**, jadi kepemilikan direktori wajib sama dengan user container.
- `app compose`: *"…tidak punya file compose … di server agent ini"* atau *"…bukan milik app ini (tanpa penanda kepemilikan)"* — agent menolak direktori non-kosong **tanpa** penanda `.rames-artifact.json`.

> **GOTCHA** klasifikasi repo: `git -C <dir> remote get-url origin` menelusuri direktori induk, sedangkan root control plane lama biasanya berada **di dalam** repo Rames — semua direktori app akan tampak "repo". Skrip ini mensyaratkan `<dir>/.git` ada **dan** `git rev-parse --show-toplevel` menunjuk direktori itu sendiri.

Skrip host (jalankan **sebagai root di host agent**, default dry-run):

```bash
sudo ./host/migrate-claimed-apps.sh --from /opt/rames/apps --apps "cpjunior bitoko"   # rencana
sudo ./host/migrate-claimed-apps.sh --from /opt/rames/apps --apps "cpjunior bitoko" --apply
```

Perilaku: cadangan `.tgz` per app → direktori tujuan yang sudah ada diarsipkan (`.bak-<timestamp>`, tidak dihapus) → **repo**: `rsync -aHAX` termasuk `.git` + `chown` ke user container + verifikasi `git remote get-url origin` di dalam container; **compose**: tanpa rsync (biarkan agent membuat direktori + penanda saat **Deploy Ulang**), salinan data bind dilakukan setelah deploy sukses. `--all` memproses semua isi `--from`; `--owner UID:GID` menimpa deteksi otomatis.

> **DILARANG** menyamakan kepemilikan direktori app dengan owner direktori `apps` (user host) — patokannya user **container agent** (`docker exec rames-agent id -u`). `git config --global --add safe.directory` hanya tambalan sementara dan hilang saat container dibuat ulang.

Setelah semua app terbukti Running di agent, baru arsipkan root lama (`mv /opt/rames/apps /opt/rames/apps.bak-<tanggal>`) — jangan hapus, dan jangan menyentuh named volume.

### Menyatukan repo restic ke satu zone/prefix

Tujuan: seluruh snapshot (volume app per server, state dashboard, migrasi) berada di **satu bucket/zone** dengan **prefix terpisah**, sehingga kredensial & kebijakan retensi mudah dikelola setelah beberapa agent dikonsolidasikan.

**Skema path yang dipakai Rames.** Repo **volume** & **state** dibaca dari env **server tempat worker berjalan**, bukan dari registry (pada server agent, repo backup volume dapat diatur dari detail server → `secrets/agent-volume-restic.env` yang menang atas env); repo **migrasi** global diatur sekali di **Config → Restic & S3** (`secrets/agent-restic.env` di semua agent, menang atas env) dengan env sebagai fallback (§ SPECS §8m.15):

| Jenis snapshot | Env (server yang menjalankannya) | Contoh repo |
|---|---|---|
| Volume app | `RESTIC_REPOSITORY` + `RESTIC_PASSWORD_FILE` (`config/deploy.php` → `restic_repository`) — **per server** (agent: bisa dari detail server → `secrets/agent-volume-restic.env`) | `s3:https://<endpoint>/<bucket>/rames/volumes/local`, `…/rames/volumes/agent-a` |
| State dashboard | `RESTIC_STATE_REPOSITORY` + `RESTIC_STATE_PASSWORD_FILE` (dashboard saja) | `s3:https://<endpoint>/<bucket>/rames/state` |
| Migrasi app | `RESTIC_MIGRATION_REPOSITORY` + `RESTIC_MIGRATION_PASSWORD_FILE` — dashboard: `.env`; agent: **Config → Restic & S3** (`secrets/agent-restic.env`) **atau** env fallback | `s3:https://<endpoint>/<bucket>/rames/migration` |

Ketiganya **wajib berbeda** dan boleh berbagi bucket selama prefix berbeda. Repo volume **tidak** di-prefix otomatis oleh Rames — prefix per server ditulis operator di env server itu.

1. **Pilih satu zone/endpoint + satu set kredensial.** Semua server memakai endpoint, region, dan kredensial S3 yang sama (satu set `AWS_*` per server). Passphrase restic tetap **per repo** dan disimpan di luar server.
2. **Tentukan prefix** sesuai tabel di atas (mis. `rames/volumes/<nama-server>`, `rames/state`, `rames/migration`). Jangan memakai prefix yang sama untuk dua server — riwayat volume akan tercampur dan registry control plane tidak bisa membedakannya dengan benar.
3. **`init` repo baru** dari mesin operator (atau helper container) **sebelum** mengarahkan server:
   ```bash
   restic -r s3:https://<endpoint>/<bucket>/rames/volumes/local --password-file /path/password init
   restic -r s3:https://<endpoint>/<bucket>/rames/state          --password-file /path/state-password init
   restic -r s3:https://<endpoint>/<bucket>/rames/migration      --password-file /path/migration-password init
   ```
   `cli/relocate.php init` hanya untuk repo **state**.
4. **Set env di tiap server lalu recreate** (bukan restart — env dibaca saat container dibuat). Dashboard: `.env` + `docker compose up -d`. Agent: untuk repo **volume** bisa lewat panel **Backup volume** di detail server (berkas `secrets/agent-volume-restic.env`, init+probe saat simpan, tanpa recreate) atau env wilayah operator `secrets/agent.env` + `docker compose -f docker-compose.agent.yml -p rames-agent up -d --force-recreate`; untuk repo **migrasi** cukup sekali di **Config → Restic & S3** (berkas `secrets/agent-restic.env` di semua agent, tanpa recreate — SPECS §8m.15).
5. **Verifikasi** sebelum menghapus konfigurasi lama: `restic snapshots` pada tiap repo, lalu tombol **Segarkan status** di `/backups` (admin) dan `docker exec rames-webman php cli/relocate.php inspect --snapshot=latest` untuk repo state.

**Catatan `restic copy` lintas zone.** `restic copy` membaca **dua** repo dalam satu proses dengan satu set kredensial lingkungan; bila zone/endpoint berbeda, satu set `AWS_*` tidak bisa menunjuk dua endpoint sekaligus — jadi **tidak ada jalur langsung** memindahkan riwayat antar zone. Snapshot lama **tetap di repo lama** dan hanya bisa dibaca selama repo itu masih dikonfigurasi (atau diakses manual dari mesin yang punya kredensialnya). Praktisnya: pertahankan repo lama (read-only) sampai retensi habis, atau pulihkan snapshot lama secara manual ke volume lalu backup ulang ke repo baru. **Jangan** menghapus repo lama sebelum ada salinan yang terverifikasi.

**Urutan yang disarankan.**

1. Siapkan repo/prefix baru + env di semua server, uji `restic snapshots`.
2. Migrasikan **antar-agent** memakai `php cli/relocate.php migrate` (target wajib server agent) dan verifikasi menyeluruh: `status=running`, data volume, URL/SSL, serta backup (jalankan **Backup sekarang** dan lihat snapshot baru di repo server itu).
3. Ulangi per app/per server; verifikasi app pertama dari tiap server sebelum lanjut.
4. Setelah semua app sehat: pensiunkan server/agent lama (proyeksi/artefak manual) dan tetapkan retensi repo lama.

> **DILARANG** memakai `localize` sebagai bagian konsolidasi repo: CLI-nya dinonaktifkan (exit 2) dan scope `local` bukan target deploy. App legacy yang masih `local` dipindahkan dengan `agentify` bila agent berada di host/daemon yang sama (lihat [Memindahkan app legacy lokal ke server agent](#memindahkan-app-legacy-lokal-ke-server-agent-agentify)).

> **DILARANG** menghapus volume project, `docker compose down -v`, atau `docker volume rm` selama konsolidasi. **DILARANG** menghapus repo restic lama sebelum snapshot baru terverifikasi dan retensi selesai. Kredensial/passphrase tetap di luar server dan tidak pernah masuk log/argv.

### Pengujian Lokal (subdomain)

`/etc/hosts` **tidak mendukung wildcard**. Untuk membuka `{app}.{APP_DOMAIN}` di browser:

- **Opsional cepat** — tambahkan entry eksplisit per app di `/etc/hosts`:
  ```
  127.0.0.1 helloworld.dockerdeploy.local
  ```
- **Wildcard otomatis** — pasang `dnsmasq` dengan `address=/{APP_DOMAIN}/127.0.0.1` (lihat `docs/ARCHITECTURE.md`/catatan pengujian).

## Menambah server kedua

Dashboard dapat mengendalikan **server tambahan** (multi-server): dashboard berperan **control plane**, server tambahan berperan **agent** — kode & image **sama**, dibedakan mode runtime (`RAMES_MODE=agent`; agent tidak punya UI). Server tempat dashboard berjalan **tidak lagi** menjadi target deploy: baris `local` hanya menampung app **legacy** yang read-only (lihat [Instalasi agent-only](#instalasi-agent-only-dashboard-tanpa-app-lokal)).

1. **Di server baru** — siapkan wildcard DNS `*.<APP_DOMAIN>` mengarah ke server itu, lalu jalankan **installer satu perintah** [`install.agent.sh`](./install.agent.sh). Bootstrap ini memasang paket dasar + dependensi host (Docker Engine + Compose v2, Nginx, certbot), meng-clone Rames ke `/opt/rames-agent`, meminta domain/email (hanya bila belum ada), lalu menyerahkan instalasi ke `agent/install.sh`:

   ```bash
   curl -fsSL https://raw.githubusercontent.com/yllumi/rames/main/install.agent.sh -o /tmp/rames-install-agent.sh \
     && sudo bash /tmp/rames-install-agent.sh --domain agent.example.com --email ops@example.com

   # bentuk pipe (prompt tetap jalan lewat /dev/tty):
   curl -fsSL https://raw.githubusercontent.com/yllumi/rames/main/install.agent.sh \
     | sudo bash -s -- --domain agent.example.com --email ops@example.com
   ```

   Dependensi host dipasang lewat `host/install.sh --deps-only` yang berhenti **sebelum** wizard `.env`, preflight, `docker compose up`, dan unit systemd — aman dijalankan di host yang sudah menjalankan dashboard. Opsi bootstrap: `--dir <path>` (default `/opt/rames-agent`), `--ref <branch|tag>` (default `main`), `--repo <url>`, `--no-deps` (lewati paket dasar + dependensi host; `agent/install.sh` hanya memeriksa prasyarat), `--help`. Flag agent diteruskan utuh & berurutan ke `agent/install.sh`: `--domain`, `--email`, `--ip`, `--bind`, `--port-range <start> <end>`, `--ssl-challenge`, `--ssl-ca-server`, `--cloudflare-creds`, `--onboarding-file`, `--force` — lihat `sudo bash /tmp/rames-install-agent.sh --help`.

   > **Penting — agent menolak direktori instalasi dashboard.** Direktori yang sudah terpasang sebagai **dashboard** Rames (punya `.env`, `database/apps.json`, atau `apps/` berisi) **ditolak** (`die`), karena agent tidak boleh menimpa dashboard hidup. Pada host yang sama dengan dashboard, pakai `--dir` lain (default `/opt/rames-agent` sudah terpisah dari `/opt/rames`). Checkout Rames agent yang sudah ada (`secrets/agent.env`) dipakai ulang tanpa reset; rerun idempoten — domain/email tidak ditanyakan lagi bila `APP_DOMAIN` sudah tercatat.

   Alternatif untuk checkout yang sudah ada atau opsi lanjutan:

   ```bash
   git clone <repo> /srv/rames-agent && cd /srv/rames-agent
   ./agent/install.sh --domain domain2.com --port-range 30000 30999
   ```

   Installer `agent/install.sh` membuat `secrets/agent.env` (0600, token acak) + **sertifikat TLS self-signed**, menjalankan `docker compose -f docker-compose.agent.yml -p rames-agent up -d --build`, lalu mencetak **blok onboarding**: URL, token, fingerprint SHA-256, PEM sertifikat, dan versi agent. Bootstrap `install.agent.sh` sendiri tidak mencetak secret apa pun — satu-satunya sumber blok onboarding tetap `agent/install.sh`.

   Tambahkan juga **`ADMIN_EMAIL`** ke `secrets/agent.env` **server itu** — lewat opsi installer `--email <email>` — lalu recreate container agent (env dibaca saat create). Job `ssl_issue` dijalankan **di server agent** memakai env server itu, jadi tanpa `ADMIN_EMAIL` penerbitan SSL di sana selalu gagal ([rincian](./agent/README.md#prasyarat-ssl-sertifikat-app-di-server-ini)).

   **Alternatif — Ansible (opsional, untuk banyak server / adopsi host lama).** [`ops/ansible/`](./ops/ansible/README.md) membungkus langkah yang sama secara idempoten di **control node operator** (bukan di image Rames): role `rames_agent` memanggil `host/install.sh --deps-only` lalu `agent/install.sh` (**tanpa** `--force`), menambah aturan `ufw` yang belum ada, memverifikasi `GET /version`, dan — bila diminta `rames_agent_onboarding_out` — menyalin berkas onboarding `0600` dari `--onboarding-file`. Playbook: `provision-agent.yml`, `verify-agent.yml` (read-only), `upgrade-agents.yml` (`serial: 1`). Langkah **Add Server → Test connection** tetap manual. Prasyarat, kontrak variabel, runbook adopsi, dan larangan: [`ops/ansible/README.md`](./ops/ansible/README.md).

   > **Peringatan dampak ke host produksi.** `agent/install.sh` berakhir dengan `docker compose … up -d --build` ⇒ container **agent** di-recreate (**20–90 detik** tanpa dashboard untuk server itu; job deploy/SSL yang sedang berjalan ikut terputus dan harus diulang). Reload Nginx (dari agent) hanya memutus koneksi in-flight (**detik**), dan `host/install.sh --deps-only` tidak me-restart Nginx paksa — tetapi `apt-get` upgrade paket bisa memicu restart service. Container **app** milik user **TIDAK** mati: project compose-nya berbeda (`app-*`) dan agent hanya mengendalikannya lewat Docker API. Jalankan di luar jam deploy. **DILARANG** mengirim `--force` otomatis (merotasi token + sertifikat ⇒ server harus di-onboard ulang) dan **DILARANG** `ufw enable`/`ufw --force` dari otomasi (bisa memutus SSH operator).

2. **Batasi port agent** (default `8443`) hanya untuk IP control plane (`ufw`/`iptables`) — port ini adalah pintu eksekusi Docker di server itu, jangan pernah dibuka ke publik.

3. **Di dashboard (admin)**: menu **Servers → Add Server** → isi name, URL (`https://<ip>:8443`), token, **PEM** (paste dari blok onboarding), domain server, dan rentang port → **Test connection**. Dashboard menghitung fingerprint sendiri dari PEM; tidak cocok ⇒ gagal tegas dan server tidak disimpan.

4. **Deploy app ke server itu**: `/apps/create` → pilih **Server** di dropdown (admin, **atau** member yang diberi grant pemilihan server — lihat [Member yang boleh memilih server](#member-yang-boleh-memilih-server)). Keunikan nama app/port/container/subdomain diperiksa **per server**.

5. **Kelola resource server itu dari dashboard**: `Nginx`/domains/SSL, log & terminal, file manager, monitoring, **database/Adminer**, **network & volume project**, dan **backup/restore/dump volume** app di server itu semuanya dieksekusi **di server target** — host control plane tidak menyentuh daemon/restic server lain. Halaman sadar-server (`/apps`, `/network`, `/volumes`, `/backups`) hanya menawarkan server yang boleh dilihat user: admin melihat semua; member tanpa grant hanya server yang menaungi app yang boleh ia akses (di luar itu **404**); member pemegang grant mendapat server yang boleh ia pilih ([Member yang boleh memilih server](#member-yang-boleh-memilih-server)). `/monitor` hanya menampilkan kartu server yang menaungi app yang boleh ia lihat. **Kelola registry server tetap admin-only.** Backup volume terjadwal ikut **fan-out per server** dari timer control plane (satu clock; agent tidak punya timer) — lihat `docs/SPECS.md` §8h.12.

Selengkapnya (opsi installer, rotasi token/sertifikat dengan `--force`, firewall, operasi harian): [`agent/README.md`](./agent/README.md). Alur internal: `docs/ARCHITECTURE.md` §5.21–§5.26 + §5.41 (bootstrap agent), `docs/SPECS.md` §2a/§7.14/§12.

### Provision server dari dashboard

Admin bisa memasang agent di server tujuan **langsung dari dashboard** (opsi B: Ansible dijalankan control plane). Server mendaftar sendiri setelah verifikasi agent lolos — token/PEM tidak perlu disalin manual.

1. Buka **Servers → Provision Server** (atau `/servers/provision`). Halaman `/servers` dan tombol ini **admin-only**; non-admin yang membuka URL provisioning mendapat **404** (bukan 403).
2. **Buat kunci provisioning (sekali)** di panel **Kunci SSH provisioning — `rames-agent-key`**: klik **Buat kunci** (idempoten — kunci yang sudah ada tidak diganti), lalu **Salin public key**. Pasang public key itu di server tujuan: baris baru di `~/.ssh/authorized_keys` user SSH, atau field **SSH key** saat membuat VM. Fingerprint `SHA256:…` ditampilkan untuk dicocokkan dengan `ssh-keygen -lf ~/.ssh/authorized_keys` di VM. Kunci privat tetap di control plane (`database/keys/provision/rames-agent-key`, **0600**, di luar basis data) dan **tidak pernah** dikirim ke browser; form **tidak** meminta kunci privat.
3. Isi form: **nama server** (slug unik; juga nama host inventori), **host/IP** target SSH, **user SSH** + port, **domain** server (FQDN) + **email** (Let's Encrypt), rentang port app (boleh sama dengan server lain — port host per server; bedakan hanya bila satu host),port agent, `bind`, **IP control plane** (wajib selama `manage_firewall` aktif — dipakai `ufw allow from … to any port 8443`; kosongkan hanya bila centang firewall dilepas), dan playbook (`provision-agent` = pasang; `verify-agent` = verifikasi read-only). Opsi `force` **tidak ada** — rotasi token/TLS tetap tindakan manual.
4. Kirim. Dashboard membuat job lalu menjalankan worker di latar belakang; bila kunci bersama belum dibuat, submit ditolak **422** dengan arahan membuat kunci lebih dulu. Riwayat job bisa dibersihkan: tombol hapus per baris (job gagal/selesai/dibatalkan) serta tombol massal **Hapus yang gagal**, **Hapus yang selesai**, dan **Hapus semua riwayat** — baris job dan berkas log worker dihapus bersama, dan job yang masih berjalan tidak bisa dihapus (batalkan dulu). Panel status memantau tiap **2 detik** dan menampilkan tahap + potongan log; tombol **Batal** menghentikan helper container. Menutup/merefresh tab **tidak** menghentikan job: halaman ini merender tabel **job terakhir** dan otomatis melanjutkan pemantauan job yang masih berjalan, dan halaman **`/servers`** menampilkan panel **Provisioning server** (job terbaru + tautan *Pantau/Lihat log*) sehingga status tetap terbaca dari daftar server — server hasil provisioning baru muncul di tabel server setelah tahap `register` selesai.
5. Bila sukses **dan auto-register aktif** (`PROVISION_AUTO_REGISTER=true`, playbook `provision-agent`), server otomatis muncul di `/servers` dan siap dipakai untuk deploy app. Dengan `PROVISION_AUTO_REGISTER=false` atau playbook `verify-agent`, agent hanya diverifikasi — daftarkan lewat **Add Server** bila perlu. Bila job gagal, status `error` + pesan; log lengkap ada di panel status (`runtime/logs/provision/<jobId>.log`).

**Prasyarat.**

- **Public key `rames-agent-key` sudah terpasang** di `~/.ssh/authorized_keys` user SSH di server tujuan (user yang bisa `become`/sudo), dan **port SSH terbuka dari control plane**.
- **Egress control plane** ke registry image untuk menarik image helper Ansible (`ANSIBLE_IMAGE`, default `alpine/ansible:latest`) dan akses SSH ke server tujuan.
- **Host key server bisa dibaca** dari control plane (`ssh-keyscan`); host key dipin **TOFU** saat job pertama — bandingkan fingerprint `SHA256:…` di log dengan server tujuan.
- Image helper **wajib dipin** di produksi: set `ANSIBLE_IMAGE` ke tag/digest eksplisit di `.env` (jangan `latest`). Variabel lain: `ANSIBLE_TIMEOUT` (default 1800 dtk), `PROVISION_AUTO_REGISTER` (default `true`), `PROVISION_STALE_SECONDS` (default 3600), `PROVISION_KNOWN_HOSTS`.

**Yang tetap manual** (tidak dikerjakan job): membuat VPS/host, **DNS wildcard** `*.<APP_DOMAIN>` ke IP server itu, membuka port **80/443** publik di firewall cloud, dan memutuskan apakah host key baru sah bila fingerprint berubah. Port agent `8443` tetap **hanya** untuk IP control plane.

**Troubleshooting singkat.**

- **Job `error`** — buka panel status di halaman Provision lalu baca log; pesan galat job sudah menyebut tahap (`preflight`/`hostkey`/`run`/`register`). Log lengkap: `runtime/logs/provision/<jobId>.log` di control plane.
- **`Permission denied (publickey)` di tahap `run`** — public key `rames-agent-key` belum terpasang di VM itu (kunci “siap” di dashboard hanya berarti pasangan kunci ada di control plane). Salin public key dari panel ke `~/.ssh/authorized_keys` user SSH (atau field **SSH key** saat membuat VM), cocokkan fingerprint, lalu ulangi job — lihat `docs/ARCHITECTURE/09-gotcha-multiserver.md` GOTCHA no. 66.
- **Helper gagal jalan / image tidak ada** — cek di control plane: `docker images | grep ansible`; bila kosong, `docker pull <ANSIBLE_IMAGE>` (butuh egress/DNS) atau pin tag yang tersedia di registry internal.
- **“host key server berubah — verifikasi manual”** — bandingkan fingerprint di log dengan server tujuan. Bila pergantian sah (reinstall), hapus pin lama (slot = nama server, lihat `docs/ARCHITECTURE/09-gotcha-multiserver.md` GOTCHA no. 60) lalu ulangi job. Jangan mematikan `StrictHostKeyChecking`.
- **`No ED25519 host key is known for <ip>` / `Host key verification failed`** — pin lama berbentuk `[host]:22`. Submit ulang job: pin dinormalkan otomatis (GOTCHA no. 67). Bila masih gagal, periksa `grep -c ']:22' database/keys/known_hosts` (harus 0) dan `ssh-keygen -F <ip>` dari control plane.
- **`… tumpang tindih dengan rentang server lokal` saat register** — versi lama menolak rentang bawaan agent (30000–30999, sama dengan dashboard). Sudah dilonggarkan (GOTCHA no. 70): cukup jalankan ulang job.
- **`nilai inventory berbeda dengan secrets/agent.env`** — identitas server (domain/rentang/bind) berubah setelah instalasi. Samakan nilai dengan yang terpasang, atau centang **Izinkan perubahan identitas server** bila perubahan itu memang disengaja.
- **`host key server berubah — verifikasi manual`** — pin TOFU berbeda dari kunci server sekarang. Pesan galat memuat fingerprint baru vs pin lama; bandingkan dengan `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` di server tujuan. Bila sah (VM dipasang ulang), centang **Percayai host key baru** di form lalu submit — pin lama dihapus dan dipin ulang (GOTCHA no. 68).
- **`Status code was 401 and not [200]` di tahap `verify`** — request verifikasi tidak memuat `X-Rames-Timestamp`/`X-Rames-Nonce` (agent menolak Bearer saja). Sudah diperbaiki di role & installer (GOTCHA no. 69); cukup perbarui checkout dashboard lalu jalankan ulang job.
- **Playbook sukses tapi server tidak terdaftar** — job berhenti di tahap `register` (verifikasi `GET /version` gagal; baris server otomatis dihapus). Pastikan port agent `8443` terbuka dari control plane dan `ADMIN_EMAIL`/domain server benar.
- **Job tampak “macet” `running`** — worker bisa mati (host reboot/recreate); job akan ditandai `error` saat worker provisioning **berikutnya** start bila umurnya melewati `PROVISION_STALE_SECONDS`. Ulangi job; worker berikutnya yang membersihkan antrean.
- **Nama server ditolak** — nama harus unik di registry dan menjadi nama host inventori; pilih nama lain atau perbarui server yang sudah ada.

Rincian internal (route, guard, tahap worker, skenario gagal): `docs/ARCHITECTURE/05-09-multiserver-operasional.md` §5.21b; kebutuhan produk: `docs/SPECS.md` §8k. Jalur Ansible manual (tanpa dashboard): `docs/ARCHITECTURE/05-09-multiserver-operasional.md` §5.21a dan [`ops/ansible/README.md`](./ops/ansible/README.md).

### Member yang boleh memilih server

Wizard create **hanya menawarkan server `kind=agent`** — tanpa grant, member melihat catatan read-only server agent terpilih (atau notice *Belum ada server agent*). Server `local` tidak pernah menjadi target create (dashboard = control plane, SPECS §7.14a). **Kelola registry** (`/servers`: tambah/ubah/hapus, token/PEM, Test connection) tetap **admin-only** (non-admin → 404). Admin dapat memberi **grant pemilihan server per user**:

1. Buka **Manage Users** (`/users`) → tombol **Edit** pada baris user (admin-only) → bagian **Akses server** (form terpisah `POST /users/{id}/servers`).
2. Centang **Boleh memilih server** (`server_select=1`) lalu centang server yang diizinkan (`server_ids[]`), lalu simpan (**`POST /users/{id}/servers`**).
3. **Allowlist kosong = semua server** (server `local` selalu ikut). Bila grant dicentang tetapi semua id yang dikirim ternyata tidak dikenal registry, perubahan **ditolak** (allowlist rusak tidak boleh melebar jadi "semua server"). Mematikan centang **Boleh memilih server** mencabut grant sekaligus mengosongkan allowlist (saat centang mati, input `server_ids[]` di-disable sehingga tidak ikut terkirim).
4. Pemegang grant memilih server di wizard create (form Git/Compose/Template + langkah konfirmasi) dan mendapat filter/pemilih server di `/apps`, `/network`, `/volumes`, `/backups`. `/monitor` tidak punya pemilih server: ia hanya menampilkan metrik host server yang menaungi minimal satu app yang boleh dilihat user. Daftar server satu pintu `ServerAccess`; server di luar jangkauan tetap **404**.

Yang **tidak** berubah: grant tidak membuka app/backup user lain (baris tetap disaring `AppAccess`/`BackupAccess`), tidak menambah ability app apa pun, dan **tidak** mengirim metrik host server yang belum menaungi app user tersebut. Detail: `docs/SPECS.md` §6.1/§7.14, `docs/ARCHITECTURE.md` §5.26.

### Tarif khusus server

Tarif billing default global (`.env`: `BILLING_RATE_CPU_PER_CORE_HOUR`, `BILLING_RATE_RAM_PER_GB_HOUR`, `BILLING_RATE_BACKUP_PER_GB_MONTH`). Baris registry server boleh **meng-override** tarif untuk app yang berjalan di server itu:

1. **Servers** → **Ubah** pada baris server → isi **CPU** (`rate_cpu`, kredit/core/jam), **RAM** (`rate_ram`, kredit/GB/jam), dan/atau **Backup** (`rate_backup`, kredit/GB/bulan) → simpan. Field kosong = tetap memakai tarif global; **mengosongkan semuanya = hapus override**. Baris `local` boleh diubah tarifnya (identitasnya tetap terkunci).
2. Hanya angka **> 0** yang disimpan; `0`, negatif, atau nilai rusak diabaikan sehingga key itu jatuh ke tarif global.
3. **Plafon resource tetap global** (`BILLING_MAX_CPUS`/`BILLING_MAX_MEMORY_MB`) — tarif server tidak menaikkan plafon.
4. Tarif dipakai **saat meteran berjalan (tick)**: meteran CPU/RAM, akrual backup, estimasi deposit saat create/start, dan tampilan biaya backup di `/backups` memakai tarif server tempat app berjalan. Mengubah tarif tidak menghitung ulang tagihan yang sudah terakru (tanpa retroaktif). Detail: `docs/SPECS.md` §7.12, `docs/ARCHITECTURE.md` §5.18.

### Memasang domain parkir di server agent

Sejak **Fase 5c**, domain parkir (FQDN tanpa app: halaman statis atau redirect) dipasang di **server agent** pilihan operator. Dashboard hanya menyimpan metadata + salinan konten untuk form edit; vhost `_parked_{id}.conf`, berkas halaman, certbot, dan reload Nginx dijalankan **di server agent**. **DILARANG** menulis vhost/menjalankan certbot domain parkir di host dashboard — entri lama `server_id='local'` bersifat read-only (ARCHITECTURE §5.38a/§5.52, SPECS §8j.12).

**Prasyarat**

1. **Server agent terpasang & terdaftar** (menu **Servers → Add Server**, atau provisioning §Provision server dari dashboard). Instalasi agent: [Memasang agent](agent/README.md).
2. **Test connection sukses** di halaman **Servers** — langkah ini yang mengirim `capabilities` (termasuk op `parked_*`) ke registry. Tanpa itu, dashboard tidak bisa fail-fast dan agent lama akan membalas `501 unsupported` saat job (entri otomatis di-rollback). Setelah memperbarui kode agent, **wajib** Test connection lagi.
3. **DNS**: A/AAAA domain parkir mengarah ke **host server agent** (bukan host dashboard). Wildcard tidak didukung — daftarkan tiap FQDN (termasuk `www.` sebagai entri terpisah bila perlu).
4. **Port 80/443 host agent terbuka** ke publik (HTTP-01 + penyajian). Untuk SSL, `ADMIN_EMAIL` harus terisi di `secrets/agent.env` **server itu** lalu container agent di-recreate (env dibaca saat create).
5. **`PARKED_ROOT` agent** absolut (default `{checkout agent}/database/parked`, dapat dioverride env `PARKED_ROOT` di `secrets/agent.env` server itu) dan **sama persis** dengan yang dibaca Nginx host agent; direktori dapat ditraversir user Nginx. Host agent meng-include `sites-enabled/*.conf`.

**Langkah**

1. Buka **`/domains` → tab Domain Parkir → + Tambah Domain**. Tombol nonaktif + notice *Belum ada server agent* bila registry belum punya server `kind=agent`.
2. Pilih **Server tujuan** (hanya server agent; server **tidak bisa dipindah** setelah domain dibuat — pindah = daftar ulang). Isi domain, mode (`html` + isi/unggah HTML, atau `redirect` + target 301/302), dan opsi tambah `www`. Simpan.
3. Dashboard menjalankan berurutan: validasi & keunikan → simpan entri + salinan konten → job agent `parked_nginx_write` (agent menulis vhost + konten + reload). Flash sukses menyebut **nama server** tujuan.
4. **Verifikasi di host agent** (bukan dashboard):
   ```bash
   # di server agent
   ls -l /etc/nginx/sites-enabled/ | grep _parked_
   curl -I http://<domain-parkir>/          # 200 (html) atau 301/302 (redirect)
   sudo nginx -t                            # config host agent valid
   ```
   Untuk mode `html`, berkas ada di `{PARKED_ROOT}/{id}/index.html` server agent.
5. **Aktifkan SSL** dari tab **Semua Domain** (admin). Status `pending` → antrean SSL → job agent `parked_ssl_issue`; setelah `active`, tanggal kedaluwarsa diambil dari hasil job agent. Verifikasi:
   ```bash
   curl -I https://<domain-parkir>/
   sudo certbot certificates | grep -A2 <domain-parkir>
   ```

**Kegagalan & rollback**

- **Gagal simpan** (agent offline, capabilities tidak mendukung, payload ditolak) ⇒ entri **tidak** tertinggal: vhost yang sempat ditulis dihapus best-effort, salinan konten & record dibatalkan. Baca pesan flash; bila muncul `PERINGATAN: rollback gagal`, periksa `_parked_*.conf` di agent secara manual.
- **Agent lama / belum Test connection** ⇒ `501 unsupported` (atau fail-fast "perbarui agen" bila capabilities sudah dilaporkan tanpa op). Perbarui agent → Test connection → ulangi simpan.
- **`nginx -t` agent menolak config** ⇒ job `error`; perbaiki penyebab di agent (path `PARKED_ROOT`, izin, konflik `server_name`) lalu simpan ulang entri dari dashboard.
- **SSL `failed`** ⇒ tombol Retry; bila sertifikat sudah terbit tetapi tulis/reload gagal, `ssl_expires_at` lama dipertahankan. Jangan menerbitkan ulang berulang (rate limit Let's Encrypt).
- **Rollback update best-effort**: bila pemulihan vhost lama di agent juga gagal, entri lokal sudah dipulihkan; terapkan ulang lewat **Simpan Perubahan** dan periksa vhost agent.

**Menghapus entri di server agent**

Hapus lewat tombol **Hapus** di tab **Domain Parkir** (admin). Urutan dashboard: hapus vhost + berkas konten **di agent dulu** (job `parked_nginx_remove`, payload `{target, domain}` — tanpa mode/redirect/HTML) → hapus record + salinan konten control plane → revoke sertifikat best-effort (job `parked_ssl_revoke`, payload `{target, domain}` — **cert-only**: vhost yang sudah dihapus tidak ditulis ulang, Nginx tidak di-reload). Gagal hapus vhost ⇒ record **dipertahankan** agar UI tidak berbohong: perbaiki penyebab di agent lalu ulangi. Verifikasi:

1. Job `parked_nginx_remove` untuk entri itu berstatus **`done`** (bukan `error`); rekaman job & respons `GET /jobs/{id}` agent memuat `domain` entri tersebut sehingga mudah dicocokkan dengan vhost yang dihapus.
2. Di **host agent**, vhost dan konten benar-benar hilang:
   ```bash
   ls -l /etc/nginx/sites-available/ /etc/nginx/sites-enabled/ | grep _parked_<id>   # harus kosong
   ls -d <PARKED_ROOT>/<id>                                                          # harus "No such file"
   sudo nginx -t                                                                     # host tetap valid
   ```
3. Job `error` dengan pesan "mode entri parkir wajib …" pada op **hapus** = tanda worker agent masih memakai kode lama (kontrak payload lama). Lihat catatan reload di bawah; record tetap ada dan aman diulang setelah agent diperbaiki.
4. **Revoke tidak menghidupkan vhost**: setelah job `parked_ssl_revoke` selesai, `ls -l /etc/nginx/sites-enabled/ | grep _parked_<id>` **tetap kosong** dan `grep -rF '<domain>' /etc/nginx/sites-enabled/` tidak menemukan `server_name` domain itu. Revoke adalah operasi **cert-only** — `ParkedNginxOps::revoke()` hanya menjalankan certbot bila sertifikat ada; vhost/symlink/konten tidak ditulis dan Nginx tidak di-reload. Bila vhost **muncul kembali**, agent masih memakai kode revoke lama yang menulis ulang vhost: reload worker agent (blok di bawah) lalu ulangi penghapusan record.

**Mengganti domain (rename) entri**

Edit entri lalu ubah domainnya (**Simpan Perubahan**). Urutan dashboard: reset `ssl_*` → tulis salinan konten → job `parked_nginx_write` dengan domain **baru** → **baru** job `parked_ssl_revoke` untuk cert domain lama (best-effort, hanya bila `ssl_status` sebelumnya `active`). Revoke **cert-only** — ia tidak menulis ulang vhost; kalau sampai menulis, `server_name` kembali ke domain lama (GOTCHA no. 100). Verifikasi di **host agent**:

```bash
ls -l /etc/nginx/sites-available/ /etc/nginx/sites-enabled/ | grep _parked_<id>   # hanya berkas id entri itu
grep -F 'server_name' /etc/nginx/sites-available/_parked_<id>.conf               # HANYA domain baru
sudo nginx -t
curl -I http://<domain-baru>/                                                    # 200/301/302 sesuai mode
curl -I http://<domain-lama>/                                                    # tidak lagi dilayani entri ini
sudo certbot certificates | grep -A2 <domain-lama>                               # kosong bila revoke sukses
```

Domain lama **tidak boleh** kembali muncul di `server_name` setelah job `parked_ssl_revoke`. Bila muncul: agent memakai kode revoke lama (reload worker agent di bawah) atau job revoke gagal (cek rekaman job; kegagalan revoke hanya peringatan — perubahan domain tetap tersimpan). Rename **tidak** memindahkan entri ke server lain; domain tetap di host agent yang sama.

> **WAJIB — reload worker agent bila kode agent berubah tanpa recreate container.** Proses Webman agent (container `rames-agent`) memegang `AgentJobController`/`ParkedJobPayload` di memori, sedangkan worker job (`cli/deploy.php`) selalu proses baru. Setelah `git pull` manual di host agent (tanpa recreate): `docker exec rames-agent php start.php reload`, lalu jalankan **Test connection** di `/servers` (capabilities ikut diperbarui). **Perbarui agen** dari `/servers` sudah menjalankan `docker compose … up -d --build --force-recreate` sehingga proses baru otomatis — tetap ikuti dengan Test connection. Tanpa langkah ini agent bisa memakai kontrak payload/validasi lama walau berkasnya sudah baru (ARCHITECTURE §5.52, GOTCHA no. 99–100). Khusus `parked_ssl_revoke`: agent lama masih memakai kontrak "revoke = dokumen entri + tulis ulang vhost", sehingga setelah delete/rename vhost bisa hidup lagi atau `server_name` kembali ke domain lama — reload wajib sebelum mengulang.

**Pembersihan entri legacy `local`**

Entri lama ber-`server_id='local'` (dibuat sebelum Fase 5c) tetap tampil, ditandai **read-only**: Edit/SSL nonaktif dan `policy_note` menjelaskan alasannya. Yang bisa dilakukan:

1. **Daftarkan ulang** domain yang masih dipakai sebagai entri baru di server agent (DNS sudah harus mengarah ke host itu), lalu hapus entri legacy-nya.
2. **Hapus record legacy** lewat tombol Hapus. **GOTCHA**: yang dihapus hanya record; vhost Nginx + sertifikat di **host dashboard lama tidak ikut dihapus**. Bersihkan manual di host itu:
   ```bash
   sudo rm -f /etc/nginx/sites-enabled/_parked_<id>.conf /etc/nginx/sites-available/_parked_<id>.conf
   sudo rm -rf <PARKED_ROOT-host-dashboard>/<id>
   sudo certbot delete --cert-name <domain>   # hanya bila sertifikat memang tidak dipakai lagi
   sudo nginx -t && sudo systemctl reload nginx
   ```
3. Backup: metadata ada di SQLite; konten memiliki **dua salinan** (control plane `database/parked/` untuk form edit dan `{PARKED_ROOT}` agent untuk penyajian). Pulihkan keduanya dari titik waktu yang sama, lalu simpan ulang entri agar vhost agent ditulis ulang.

## Konfigurasi (.env)

**API eksternal tidak memakai env.** Setiap user membuat/mencabut API key sendiri di
`/profile` (card **API key**); key bertindak sebagai user tersebut (otorisasi app &
kredit mengikuti). Plaintext hanya tampil sekali, server menyimpan hash-nya. Tidak ada
token admin global — dokumentasi `/api-docs` wajib login.

| Variabel | Default | Keterangan |
|---|---|---|
| `APP_DOMAIN` | `example.com` | Domain dasar; app dapat subdomain `{name}.{APP_DOMAIN}` |
| `APP_PORT` | `8000` | Port akses dashboard (host) |
| `SESSION_SECRET` | `change-me` | Secret session — **wajib ganti** |
| `PORT_RANGE_START` / `PORT_RANGE_END` | `30000` / `30999` | Rentang host port untuk container app |
| `RAMES_MODE` | `dashboard` | Peran runtime: `dashboard` (control plane) atau `agent` (server yang dikendalikan, tanpa UI; lihat [Menambah server kedua](#menambah-server-kedua)) |
| `UPDATE_ALLOW_ROOT` | `false` | Opt-in **eksplisit** self-update untuk instalasi yang seluruhnya berjalan sebagai root (SPECS §7.8, ARCHITECTURE §5.14). Default `false` ⇒ repo milik root **ditolak** (helper update berjalan `--user <uid>:<gid>` sebagai pemilik direktori repo). Untuk **agent**, cara termudah adalah checkbox **Update agen** di `/servers/{id}` (atau form provisioning): agent menulis `secrets/agent-settings.env` 0600 yang dibaca ulang tiap preflight ⇒ berlaku **tanpa recreate**. Alternatif env (`.env` dashboard / `secrets/agent.env` agent) tetap didukung; env hanya dibaca saat container dibuat ⇒ **recreate** (`docker compose up -d`) agar berlaku. Hanya meloloskan repo yang kepemilikannya **konsisten** (`<root>` dan `.git` sama-sama root); `.git` milik uid lain ⇒ tetap ditolak sampai `sudo chown -R 0:0 <root>` |
| `AGENT_TOKEN` | (kosong) | Bearer token control plane → agent (**rahasia**, dibuat `agent/install.sh`). Kosong di mode agent ⇒ seluruh route agent tidak didaftarkan (fail-closed) |
| `AGENT_BIND` | `0.0.0.0:8443` | Alamat listen agent (HTTPS self-signed; TLS diterminasi di proses agent) — **wajib bentuk `IP:PORT`**: nilai tanpa `:` (mis. `0.0.0.0/` atau `https://0.0.0.0`) membuat container agent gagal start (runtime menuntut `:`); skema `http(s)://` **dan garis miring penutup (`/`) berulang** ditoleransi runtime (keduanya dibuang saat parsing — nilai tetap ditulis apa adanya) tetapi sebaiknya dirapikan |
| `AGENT_TLS_CERT` / `AGENT_TLS_KEY` | (kosong) | Path sertifikat & private key TLS agent — **wajib** di mode agent (start ditolak tanpa TLS) |
| `NGINX_CONF_PATH` / `NGINX_ENABLED_PATH` | `/etc/nginx/sites-available` / `sites-enabled` | Direktori config Nginx host (di-mount ke container) |
| `NGINX_RELOAD_STATUS_FILE` | `{proyek}/nginx-status/last-reload.json` | Status reload yang ditulis watcher host / dashboard |
| `NGINX_HTTP_CONF` | `/etc/nginx/nginx.conf` | Config utama nginx host (dipakai helper reload) |
| `NGINX_BIN` | `/usr/sbin/nginx` | Binary nginx host (dipakai helper reload) |
| `NGINX_RELOAD_IMAGE` | `alpine` | Image helper reload nginx (cukup `sh` + `chroot`) |
| `DOCKER_SOCKET` | `/var/run/docker.sock` | Socket Docker Engine |
| `DEPLOY_TIMEOUT` | `600` | Timeout operasi docker compose (detik) |
| `FILES_TIMEOUT` | `120` | Timeout perintah singkat file manager di dalam container (detik; SPECS §7.9) |
| `FILES_TRANSFER_TIMEOUT` | `600` | Timeout `docker cp` & ekstraksi arsip file manager (detik; SPECS §7.9) |
| `ADMINER_IMAGE` | `adminer:6` | Image helper Adminer untuk halaman `/database` (SPECS §7.10) |
| `ADMINER_CONTAINER` | `rames-adminer` | Nama container helper Adminer |
| `ADMINER_NETWORK` | `rames-helpers` | Network internal (tanpa port publik) yang dipakai dashboard + helper |
| `ADMINER_NETWORK_TTL` | `1800` | Umur attach helper ke network app (detik); idle ≥ TTL dilepas oportunistik, `0` = nonaktif. Network helper tak pernah dilepas (SPECS §7.10) |
| `ADMINER_WORKERS` | `8` | Worker `php -S` di helper (`PHP_CLI_SERVER_WORKERS`) |
| `ADMINER_PROXY_TIMEOUT` | `30` | Timeout HTTP proxy ke helper (detik; di-cap ≤30) |
| `ADMINER_PROXY_MAX_BYTES` | `67108864` | Batas ukuran respons/body proxy Adminer (byte, 64 MiB) |
| `ADMINER_PREFIX_BASE` | `/database` | Basis prefix URL publik Adminer per container |
| `DB_IMPORT_TIMEOUT` | `600` | Timeout restore dump logis (`DbDump`) pada Volume/backup (detik; SPECS §8h) — bukan halaman `/database` |
| `RAMES_DB_DIR` | `/var/lib/rames` | Direktori basis data SQLite dashboard (isi *named volume* `rames`; SPECS §8i) |
| `RAMES_DB_FILE` | (kosong) | Berkas SQLite eksplisit (kosong = `<RAMES_DB_DIR>/rames.sqlite`) |
| `RAMES_DB_BACKUP_DIR` | `/var/lib/rames/backup` | Direktori snapshot backup DB |
| `BRANDING_DIR` | `<RAMES_DB_DIR>/branding` | Direktori berkas logo brand hasil rebranding (Config → tab Branding; SPECS §7.16). **Tidak** ikut snapshot backup DB |
| `DB_BACKUP_ENABLED` | `true` | Aktifkan backup DB terjadwal (snapshot `VACUUM INTO` + retensi) |
| `DB_BACKUP_HOUR` | `3` | Jam snapshot harian (0–23, waktu container) |
| `DB_BACKUP_KEEP_DAILY` / `_WEEKLY` / `_MONTHLY` | `7` / `4` / `3` | Retensi snapshot harian/pekanan/bulanan (`0` = tingkat diabaikan; hanya snapshot terbaru dipertahankan bila semua `0`) |
| `DB_IMPORT_LEGACY_JSON` | `true` | Impor **sekali** `database/*.json` lama ke SQLite saat koneksi pertama |
| `DNS_1` / `DNS_2` | `8.8.8.8` / `1.1.1.1` | DNS untuk container (diperlukan jika resolv.conf host bermasalah) |
| `ADMIN_EMAIL` | — | Email untuk SSL Let's Encrypt (wajib saat mengaktifkan SSL). Untuk app di **server agent**, nilai ini dibaca dari `secrets/agent.env` **server itu** (bukan `.env` dashboard) — lihat [Menambah server kedua](#menambah-server-kedua) |
| `LOCAL_PROJECTS_ROOT` | (kosong) | **Legacy/kompatibilitas** — mode **Folder project** sudah **ditarik** (SPECS §7.2d); nilai hanya dibaca agar app folder lama tetap dapat ditelusuri (read-only), **bukan** untuk create. Bila diisi, path wajib absolut dan di-mount path-identik (warisan perilaku lama). Tidak direkomendasikan untuk instalasi baru |
| `LOCAL_PROJECTS_ROOTS` | (kosong) | **Legacy/kompatibilitas** — beberapa root dipisah `:`/`,`, menggantikan `LOCAL_PROJECTS_ROOT`. Hanya relevan untuk membaca app folder lama; tab/form create tidak ada |
| `LOCAL_PROJECT_MAX_ENTRIES` | `300` | **Legacy/kompatibilitas** — batas entri listing `GET /api/local-projects` (browse read-only); lebih dari itu `truncated: true` |
| `ALLOW_LOCAL_DOMAINS` | `false` | DEVELOPMENT: izinkan **domain non-publik** (`.local`, `.test`, `.internal`, `.lan`, `.home`, `.example`, `.invalid`, `.localhost`) sebagai custom domain utama & domain tambahan app — mis. `demo.dockerdeploy.local` (SPECS §7.3). Default `false` (hanya FQDN publik). SSL/HTTPS **tidak** tersedia untuk domain non-publik; validator tetap menolak wildcard/skema/path/IP. Perlu recreate container (env compose) |
| `SSL_CHALLENGE` | `http` | Mode challenge: `http` (webroot) atau `dns-cloudflare` |
| `SSL_CA_SERVER` | `production` | CA Let's Encrypt: `production` / `staging` (staging untuk uji) |
| `SSL_WEBROOT` | `{proyek}/webroot` | Webroot HTTP-01 challenge — harus traversable/terbaca user nginx host **dan** berada di path yang di-mount ke container (lihat `docs/ARCHITECTURE.md` §8 GOTCHA no. 28) |
| `LETSENCRYPT_PATH` | `/etc/letsencrypt` | Direktori sertifikat (di-mount dari host); juga sumber `etc/letsencrypt/**` pada backup state (SPECS §8m) |
| `CLOUDFLARE_CREDS` | — | File kredensial DNS Cloudflare (saat `SSL_CHALLENGE=dns-cloudflare`) |
| `CERTBOT_WORK_DIR` / `CERTBOT_LOGS_DIR` | `/var/lib/letsencrypt` / `/var/log/letsencrypt` | Direktori kerja & log debug certbot. Arahkan `CERTBOT_LOGS_DIR` ke path yang di-bind (mis. `{proyek}/runtime/logs/letsencrypt`) agar log diagnosa challenge tidak hilang saat container di-recreate; nilai tak masuk akal (kosong/relatif/ber-NUL) dinormalkan ke default. Ubah env ⇒ **recreate** container (`docker compose … up -d`), bukan `restart` |
| `SSL_QUEUE_TIMEOUT` | `900` | Batas waktu satu worker SSL (`cli/ssl.php`/`cli/parked-ssl.php`) yang dijalankan antrean (detik; `0` = tanpa batas) |
| `SSL_QUEUE_STALE_SECONDS` | `900` | Job `running` yang lebih tua dari ini dianggap macet ⇒ `failed` sebelum klaim berikutnya |
| `SSL_QUEUE_MAX_ATTEMPTS` | `3` | Maksimum percobaan untuk galat **transien** (backoff tetap 30 dtk lalu 120 dtk) |
| `SSL_QUEUE_PRUNE_DAYS` | `7` | Retensi job `done`/`failed` di tabel `ssl_jobs` (hari) |
| `VOLUME_BACKUP_ENABLED` | `true` | Aktifkan backup volume harian ke S3 (SPECS §8h) |
| `VOLUME_BACKUP_DB_DUMP_ENABLED` | `true` | Strategi A: dump logis untuk container DB (container tetap hidup) |
| `VOLUME_BACKUP_SNAPSHOT_POLICY` | `stop` | `stop` = volume non-DB di-backup harian via stop→snapshot→start; `skip` = manual saja |
| `VOLUME_BACKUP_REQUIRE_STOPPED` | `true` | Tolak snapshot bila masih ada container berjalan yang memakai volume |
| `VOLUME_BACKUP_STOP_TIMEOUT` / `VOLUME_BACKUP_DUMP_TIMEOUT` / `VOLUME_BACKUP_TIMEOUT` | `120` / `600` / `3600` | Timeout (detik): tunggu container berhenti / dump / satu run restic |
| `VOLUME_BACKUP_IMAGE` | (kosong) | Image helper restic (kosong = image container dashboard) |
| `VOLUME_BACKUP_KEEP_DAILY` / `_WEEKLY` | `7` / `4` | Retensi `restic forget` untuk volume bermode **`snapshot`** (harian + pekanan; tanpa bulanan). Mode `sync` mengabaikan nilai ini dan memakai `--keep-last 1`. `VOLUME_BACKUP_KEEP_MONTHLY` **tidak ada** (bulanan hanya `DB_BACKUP_KEEP_MONTHLY`, backup DB dashboard) |
| `RESTIC_REPOSITORY` | — | Repo restic, mis. `s3:https://s3.amazonaws.com/<bucket>/rames` — **tanpa** kredensial di dalamnya. Di server agent, nilai dari panel **Backup volume** di detail server (`secrets/agent-volume-restic.env`) menang atas env ini |
| `RESTIC_PASSWORD_FILE` | `{proyek}/database/restic/password` | File passphrase restic (chmod `0600`, gitignored) |
| `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` / `AWS_DEFAULT_REGION` | — | Kredensial S3 (diteruskan ke helper restic via `--env-file`, bukan argv) |
| `RESTIC_STATE_REPOSITORY` | — | Repo restic **terpisah** untuk state dashboard (relokasi fase 1, SPECS §8m) — **jangan** disamakan dengan `RESTIC_REPOSITORY`. Kosong ⇒ `cli/relocate.php backup` mencetak SKIP (exit 0); `init`/`inspect` exit 2 |
| `RESTIC_STATE_PASSWORD_FILE` | `{proyek}/database/restic/state-password` | Berkas passphrase repo **state** (chmod `0600`, beda dari `RESTIC_PASSWORD_FILE`). **Salinan wajib disimpan di luar server** — tanpa itu snapshot state tidak bisa dibuka |
| `STATE_BACKUP_ENABLED` | `true` | `false` ⇒ run backup state dilewati (SKIP, timer tetap berjalan) |
| `STATE_BACKUP_DIR` | `{proyek}/runtime/state-backup` | Direktori staging, `run.lock`, `status.json` (backup state), dan `restore-status.json` (restore) |
| `STATE_BACKUP_KEEP_DAILY` / `_WEEKLY` / `_MONTHLY` | `7` / `4` / `3` | Retensi `restic forget --prune` (tag `rames-state`); minimal satu > 0 (semua `0` ⇒ exit 2) |
| `STATE_BACKUP_TIMEOUT` | `1800` | Timeout satu run restic state di container (detik). **GOTCHA**: wrapper host memakai nilai sendiri di `/etc/rames/state-backup.env` (default `2100`) — naikkan **keduanya** |
| `STATE_BACKUP_INCLUDE_DOTENV` | `true` | Sertakan `.env` dashboard (`etc/dashboard.env`); env app (`data/env/**`) **selalu** ikut |
| `STATE_BACKUP_INCLUDE_LETSENCRYPT` | `true` | Sertakan `LETSENCRYPT_PATH` (folder `live/` berisi private key) |
| `STATE_BACKUP_INCLUDE_APPS` | `false` | Sertakan isi `apps/` (kode hasil clone; `.git/` dikecualikan) — setara `--with-apps` |
| `RESTIC_MIGRATION_REPOSITORY` | — | Repo restic **ketiga** untuk migrasi app antar-server (relokasi fase 4a, SPECS §8m.15) — **jangan** disamakan dengan `RESTIC_REPOSITORY`/`RESTIC_STATE_REPOSITORY`. Kosong ⇒ `cli/relocate.php migrate` menolak (exit 2). Repo global diatur di **Config → Restic & S3** (menyimpan = init+probe semua agent); CLI migrasi sendiri tidak punya subcommand `init`. Di agent, nilai dari konfigurasi global (`secrets/agent-restic.env`) menang atas env ini |
| `RESTIC_MIGRATION_PASSWORD_FILE` | `{proyek}/database/restic/migration-password` | Berkas passphrase repo migrasi (chmod `0600`, gitignored). **Wajib sama/dapat diakses setiap server** yang ikut migrasi (dashboard + agent sumber/target); salinan induk di luar server. Isinya **DILARANG** masuk payload job/log |
| `MIGRATION_TIMEOUT` | `3600` | Timeout satu operasi restic migrasi (detik) |
| `MIGRATION_IMAGE` | (kosong) | Image helper restic migrasi; kosong = `VOLUME_BACKUP_IMAGE` lalu image container dashboard |
| `BILLING_ENABLED` | `true` | Aktifkan meteran & gerbang kredit (SPECS §7.12) |
| `BILLING_RATE_CPU_PER_CORE_HOUR` / `BILLING_RATE_RAM_PER_GB_HOUR` | `100` / `20` | Tarif kredit per core-jam CPU / GB-jam RAM (= rupiah per jam pada kurs 1:1); **default global** — baris server di `/servers` dapat meng-override per server ([Tarif khusus server](#tarif-khusus-server)) |
| `BILLING_RATE_BACKUP_PER_GB_MONTH` / `BILLING_BACKUP_MIN_GB` | `1000` / `1` | Biaya snapshot backup: kredit/GB/bulan + floor GB **per app** (`0` = tanpa floor; app tanpa snapshot tidak ditagih); tarif backup dapat di-override per server baris registry |
| `BILLING_DEFAULT_CPUS` / `BILLING_DEFAULT_MEMORY_MB` | `0.5` / `512` | Basis limit service tanpa entri `limits` (anti-lubang harga) |
| `BILLING_MIN_DEPOSIT_DAYS` | `30` | Deposit minimum = estimasi biaya N hari (`0` = cukup saldo ≥ 0) |
| `BILLING_SAMPLE_SECONDS` | `300` | Resolusi meteran = interval tick proses billing (detik; `0` = tanpa timer) |
| `BILLING_INVOICE_DAY` | `1` | Tanggal penagihan periode (dijepit 1–28; catch-up bila dashboard sempat mati) |
| `BILLING_PAYMENT_POLICY` | `stop` | `stop` = saldo negatif → hentikan app owner; selain `stop` = `block` |
| `BILLING_MAX_CPUS` / `BILLING_MAX_MEMORY_MB` | `4` / `8192` | Plafon CPU/RAM yang boleh dipilih owner saat create |
| `BILLING_LEDGER_KEEP` | `200` | Jumlah entri ledger terakhir per user (`0`/negatif = tanpa batas) |
| `BILLING_LOG_PATH` | (kosong) | Direktori log billing (kosong = `runtime/logs/billing`) |
| `BILLING_ADMIN_DEPOSIT_MAX` | `10000000` | Batas nominal satu deposit/adjust manual admin (kredit) |
| `BILLING_TOPUP_ENABLED` | `false` | Aktifkan top-up mandiri via Duitku (butuh kredensial merchant di bawah) |
| `BILLING_TOPUP_IDR_PER_CREDIT` | `1` | Kurs konversi: Rp1 = 1 kredit (1:1) |
| `BILLING_TOPUP_MIN_IDR` / `BILLING_TOPUP_MAX_IDR` | `10000` / `5000000` | Batas nominal top-up (Rp; maksimum aman untuk semua kanal) |
| `BILLING_TOPUP_EXPIRY_MINUTES` | `0` | `0` = field `expiryPeriod` tidak dikirim (pakai default kanal Duitku) |
| `BILLING_TOPUP_MAX_PENDING` | `3` | Cap order top-up pending per user (pengganti rate limiter) |
| `BILLING_DUITKU_MODE` | `sandbox` | `sandbox` / `production` → base URL Duitku (kredensial terpisah) |
| `BILLING_DUITKU_MERCHANT_CODE` | — | Merchant/project code Duitku (bukan secret) |
| `BILLING_DUITKU_API_KEY` | — | **RAHASIA** (HMAC-SHA256 key) — jangan commit/log/tampilkan |
| `BILLING_DUITKU_CALLBACK_URL` | — | URL callback **https absolut** yang dipanggil Duitku — **wajib publik tanpa autentikasi** (bukan tunnel ber-auth) + path persis `/payments/duitku/callback`, **dan** URL yang sama didaftarkan di dashboard Duitku; URL ditanam per order saat inquiry (ubah `.env` ⇒ perlu order baru + container recreate) |
| `BILLING_DUITKU_RETURN_URL` | — | Opsional; kosong ⇒ diturunkan dari origin callback URL + `/credits/topup/return` |
| `BILLING_DUITKU_ALLOW_HTTP` | `false` | `true` = izinkan callback `http://` — **khusus uji lokal**; produksi wajib https |
| `BILLING_DUITKU_METHOD_TTL` | `3600` | Cache daftar metode pembayaran (detik) |
| `BILLING_DUITKU_METHODS` | allowlist kanal | Fallback statis bila daftar metode online gagal (kanal kredit/paylater & account-link selalu dikecualikan) |
| `BILLING_DUITKU_TIMEOUT` | `15` | Timeout HTTP ke Duitku (detik; di-cap ≤30) |
| `BILLING_DUITKU_STATUS_MIN_INTERVAL` | `900` | Jeda minimum cek `transactionStatus` per order (detik; hindari blokir hit-rate) |
| `BILLING_DUITKU_FORCED_MIN_INTERVAL` | `15` | Floor jeda cek status saat pemicu user/halaman return (detik; efektif ≥1; throttle normal worker tetap `BILLING_DUITKU_STATUS_MIN_INTERVAL`) |
| `BILLING_DUITKU_STATUS_MAX_PER_TICK` | `20` | Maksimum order yang dicek statusnya per tick meteran |
| `BILLING_NOTICE_ENABLED` | `true` | Aktifkan notifikasi email "kredit tidak cukup untuk bulan depan" — dijalankan tick billing **setelah** penagihan (SPECS §7.12); `notify --force` melewati flag ini |
| `BILLING_NOTICE_DAY` | `25` | Tanggal kirim notifikasi (dijepit 1–28); sekali per periode `YYYY-MM` **bulan pengiriman**, catch-up bila dashboard sempat mati |
| `APP_URL` | (kosong) | Basis URL publik untuk tautan `/credits` di email (kosong = tanpa tautan) |
| `MAIL_HOST` | (kosong) | Host SMTP; kosong ⇒ notifikasi `skipped` (`mail_unconfigured`), bukan error |
| `MAIL_PORT` | `587` | Port SMTP (587 STARTTLS, 465 TLS implisit) |
| `MAIL_USERNAME` | (kosong) | User SMTP (kosong = tanpa autentikasi) |
| `MAIL_PASSWORD` | (kosong) | **RAHASIA** — password SMTP; jangan commit/log/tampilkan |
| `MAIL_ENCRYPTION` | `tls` | `none` / `tls` (STARTTLS) / `ssl` (TLS implisit); nilai lain jatuh ke `tls` |
| `MAIL_FROM` | (kosong) | Alamat pengirim valid; wajib diisi agar notifikasi terkirim |
| `MAIL_FROM_NAME` | (kosong) | Nama tampilan pengirim |
| `MAIL_TIMEOUT` | `10` | Timeout socket SMTP (detik; dijepit 1–30 sesuai batas repo) |
| `ERROR_LOG_RETENTION_DAYS` | `30` | Retensi grup & event error (hari); `0` = bersihkan semua data saat prune (SPECS §7.18) |
| `ERROR_LOG_MAX_EVENTS` | `5000` | Plafon total event error tersimpan; event tertua dibuang lebih dulu |
| `ERROR_LOG_MAX_SAMPLES` | `20` | Plafon sampel event per grup (tertua dibuang) |
| `ERROR_REPORT_MAX_BYTES` | `16384` | Batas body laporan klien `POST /api/errors` (byte) |
| `ERROR_REPORT_RATE_PER_MIN` | `20` | Kuota laporan per menit per user (klien) / per fingerprint (server) |
| `ANSIBLE_IMAGE` | `alpine/ansible:latest` | Image helper container yang menjalankan `ansible-playbook` untuk provisioning (SPECS §8k, ARCHITECTURE §5.21b) — **wajib dipin** ke tag/digest di produksi, bukan `latest` |
| `ANSIBLE_TIMEOUT` | `1800` | Timeout satu run `ansible-playbook` (detik) |
| `PROVISION_WORK_DIR` | `{proyek}/runtime/provision` | Direktori kerja per job (`inventory.yml`, `extra_vars.yml`, `onboarding.txt`) — berisi rahasia saat job berjalan, selalu dibersihkan worker |
| `PROVISION_LOG_DIR` | `{proyek}/runtime/logs/provision` | Log worker per job (`<jobId>.log`) yang dibaca UI lewat offset byte |
| `PROVISION_STALE_SECONDS` | `3600` | Job `running` lebih tua dari ini dianggap macet (worker hilang) ⇒ ditandai `error` oleh worker berikutnya |
| `PROVISION_AUTO_REGISTER` | `true` | Daftarkan server otomatis setelah playbook `provision-agent` sukses (verifikasi `GET /version` tetap wajib) |
| `PROVISION_KNOWN_HOSTS` | `{proyek}/database/keys/known_hosts` | `known_hosts` untuk SSH provisioning (default sama dengan `GIT_KNOWN_HOSTS`; dipisah bila ingin isolasi alur) |

### Notifikasi email kredit

Fitur role `member` (SPECS §7.12): peringatan "saldo kredit tidak cukup untuk bulan berikutnya" dikirim **setelah** penagihan (default tanggal **25**, `BILLING_NOTICE_DAY`) dan sekali per periode `YYYY-MM`. Isi email: saldo, pemakaian tertunggak (`pending`), proyeksi bulan depan (hanya app `running`), kekurangan kredit, dan tautan `/credits` bila `APP_URL` diisi. Kegagalan email tidak menggagalkan tick billing dan bukan pengaman otorisasi.

```bash
# .env — contoh STARTTLS (port 587)
APP_URL=https://panel.example.com
BILLING_NOTICE_ENABLED=true
BILLING_NOTICE_DAY=25

MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=notify@example.com
MAIL_PASSWORD=            # RAHASIA — jangan commit/log/tampilkan
MAIL_ENCRYPTION=tls       # tls = STARTTLS; ssl = TLS implisit; none = SMTP lokal tanpa TLS
MAIL_FROM=notify@example.com
MAIL_FROM_NAME=Rames Billing
MAIL_TIMEOUT=10
```

Variasi: **TLS implisit** ⇒ `MAIL_PORT=465` + `MAIL_ENCRYPTION=ssl`; **SMTP lokal tanpa TLS** (mis. MailHog) ⇒ `MAIL_ENCRYPTION=none`. Env dibaca saat container dibuat ⇒ jalankan **recreate** dashboard (`docker compose up -d`) setelah mengubahnya.

Uji manual — melewati gate tanggal **dan** flag `BILLING_NOTICE_ENABLED`, tetapi tetap idempoten per periode dan retry maksimum 1×/hari per user:

```bash
docker exec -it rames-webman php cli/billing.php notify --force
```

Tanpa `MAIL_HOST`/`MAIL_FROM` valid, hasilnya `skipped` (`mail_unconfigured`) — bukan error; kegagalan SMTP dicatat `failed` di koleksi `notices` store billing.

**Mode "Folder project" — DITARIK (SPECS §7.2d, ARCHITECTURE §5.46).** Tab/form folder tidak lagi dirender dan `POST /apps/create/folder` **ditolak sebelum analisis/IO apa pun** (flash kebijakan + redirect; non-admin 404), karena app baru hanya di-deploy di server `kind=agent`. Env `LOCAL_PROJECTS_ROOT`/`LOCAL_PROJECTS_ROOTS`/`LOCAL_PROJECT_MAX_ENTRIES` dan `GET /api/local-projects` **tidak perlu diisi/dipakai** untuk instalasi baru; nilai lama hanya dipertahankan agar app folder legacy tetap dapat **dibaca** (browse/containment), bukan untuk create. **JANGAN** mengikuti panduan mount/aktivasi mode folder dari versi dokumen lama — tidak ada lagi jalur deploy in-place di host dashboard.

## Struktur Direktori (Ringkas)

```
app/
├── command/MakeAdmin.php        # php webman make:admin (provisioning user awal)
├── command/ResetPassword.php    # php webman passwd:reset <username> (jalur darurat password)
├── controller/                  # AuthController, CreditController, PaymentController, FileController, SslController,
│                                #   NginxController, BrandingController, UserController, ServerController (registry server),
│                                #   ErrorController (Error Log), AgentController + AgentJobController + AgentLogController
│                                #   + AgentTerminalController + AgentFilesController + AgentDockerController (route mesin agent)
│   ├── app/                     # domain "app" (namespace app\controller\app): AppControllerBase, AppArtifactControllerBase,
│   │                            #   ListController, InfoController, CreateController, CreateDeployController, TemplateController,
│   │                            #   DeploymentController, DomainSettingsController, EnvironmentController, ComposeController,
│   │                            #   ContainerController, AccessController
│   └── backup/                  # domain "backup" (namespace app\controller\backup): BackupControllerBase,
│                                #   BackupOverviewController, BackupStatusController, BackupRunController,
│                                #   BackupArchiveController, BackupDbController
├── library/                     # SELURUH logika bisnis (controller hanya mediator)
│   ├── Auth/UserStore.php
│   ├── Branding/                # BrandingManager, BrandingLogo (nama & logo dashboard — SPECS §7.16)
│   ├── Billing/                 # kredit & penagihan + top-up Duitku: Pricing, BillingStore, CreditAccount,
│   │                            #   UsageMeter, Invoicer, BillingGate, BillingPeriod, InsufficientCredits,
│   │                            #   BillingRunner, AppStopper, DuitkuClient, DuitkuSignature, DuitkuError,
│   │                            #   TopUpOrder, TopUpService
│   ├── Agent/                   # transport & job agent: AgentClient, AgentError, TlsPinMaterializer,
│   │                            #   AgentJobStore, NonceStore, AgentAppProjection, AgentArtifactPackager,
│   │                            #   AgentArtifactMaterializer
│   ├── Deploy/                  # DeployerInterface, LocalDeployer, AgentDeployer, DeployerFactory,
│   │                            #   ServerResolver, DeployWorkerLauncher, PortOverrides, AgentParkedOps,
│   │                            #   AppDirectory (direktori app), ComposeOverrides (layout `.rames/`),
│   │                            #   PlacementPolicy (kebijakan penempatan), LocalProjectFolder (legacy browse)
│   ├── Deploy/Remote/           # pecahan operasi server agent: AgentContext, AgentService,
│   │                            #   AgentJobRunner, AgentFileOps, AgentNetworkOps, AgentNginxSslOps,
│   │                            #   AgentBackupOps (facade AgentDeployer hanya mendelegasikan)
│   ├── Docker/                  # ComposeParser, DockerClient, DockerComposeRunner, PortManager, AppContainers
│   ├── Errors/                  # Rekam Error: ErrorStore, ErrorReporter, ErrorRedactor,
│   │                            #   ErrorRateLimiter, ErrorInput, ErrorFingerprint, ErrorQuery
│   ├── Files/                   # file manager container: PathGuard, TextContent, ArchiveGuard,
│   │                            #   ListingParser, FileError, FilesInput, ContainerFiles
│   ├── Git/GitService.php
│   ├── Domain/                  # ParkedDomainValidator, ParkedDomainContent, ParkedTargetPolicy,
│   │                            #   ParkedJobPayload, ParkedVhostOps, ParkedDomainManager
│   ├── Nginx/                   # NginxConfigGenerator, ParkedNginxConfig, ParkedNginxOps,
│   │                            #   NginxStatusReader, NginxReloader
│   ├── SSL/                     # SslIssuer, SslChallengeVhost, SslDomainRows, ParkedSslIssuer, ParkedSslEnabler
│   ├── Storage/                 # SqliteDatabase, SqliteStore, SchemaMigrations, JsonImporter, DbBackup,
│   │                            #   JsonStore (cache runtime, flock), AppStore, ParkedDomainStore, BrandingStore
│   └── Support/ProcessRunner.php
├── middleware/                  # AuthMiddleware, CsrfMiddleware, AgentAuthMiddleware (mode agent)
├── process/BillingProcess.php   # timer billing (meteran + penagihan + top-up)
├── process/DbBackupProcess.php  # timer backup DB SQLite (snapshot + retensi)
└── view/                        # template Raw Webman (.html) + server/ (halaman Servers)
cli/deploy.php                   # background worker deploy/rebuild (dipakai juga oleh agent, env RAMES_JOB_ID)
cli/billing.php                  # worker CLI billing (status|sample|tick|invoice|expire)
cli/db.php                       # CLI basis data SQLite (status|migrate|import-json|export-json|integrity|backup|list|prune|restore)
cli/ssl.php                      # background worker SSL app (Let's Encrypt)
cli/parked-ssl.php               # worker SSL domain parkir (antrean; penerbitan di server agent)
install.sh                       # bootstrap one-liner: cek OS/paket dasar + clone + delegasi host/install.sh
install.agent.sh                 # bootstrap one-liner server AGENT: clone /opt/rames-agent + host/install.sh --deps-only + agent/install.sh
host/                            # installer host (install.sh), create-admin.sh, watcher/certbot, systemd unit
config/                          # konfigurasi Webman + config/deploy.php
database/                        # berkas JSON warisan (diimpor sekali) + keys/env/restic (gitignored)
                                 #   DB SQLite: named volume `rames` → /var/lib/rames/rames.sqlite (§8i)
                                 #   branding/ = berkas logo brand kustom (fallback dev; gitignored, §7.16)
apps/                           # hasil clone tiap app (gitignored)
.local-projects/                # sisa mode "Folder project" (ditarik; hanya kompatibilitas legacy)
agent/                           # paket server agent: install.sh + README.md (multi-server)
docker-compose.agent.yml         # compose server agent (project rames-agent, TLS di :8443)
nginx-status/                    # status reload nginx (gitignored)
public/css/app.css               # stylesheet dashboard
public/js/app-files.js           # file manager container (modal di detail app)
runtime/                         # state runtime (gitignored): logs/, db-backup/, files-transfer/
```

## Alur Create App

1. Pilih **server agent** (wajib; satu-satunya target) lalu isi nama app (slug), URL repo Git, branch.
2. Preflight server agent (`POST /apps/check`) → materialisasi artefak **di agent** → parse service & port.
3. Deteksi konflik port → halaman konfirmasi (pilih/ubah host port saat create + pilih primary service). Setelah app jadi, edit port dari tab Container hanya mengubah **port container** — host port tetap (§5.12b).
4. Submit → tulis override port/nama/limits/env → simpan app (status `deploying`) → spawn worker (di agent).
5. Worker di agent: `docker compose up -d --build` → kumpulkan info container → generate config Nginx → status `running`.
6. Config Nginx ditulis & nginx **di server agent** di-reload otomatis.

> Alur di atas adalah mode clone repo Git. Mode lain di `/apps/create`: **Template** dan **Compose (paste/upload)** — keduanya **wajib** di server `kind=agent` (pemilih server di setiap form; tanpa agent, create ditolak). Mode **Folder project** **ditarik** (legacy read-only). Lihat SPECS §7.2a–§7.2d, §7.14a.

## Keamanan

- Password di-hash bcrypt (`password_hash`/`password_verify`), tidak pernah plaintext.
- Semua request yang mengubah state divalidasi token CSRF.
- Eksekusi command memakai bentuk **array + `bypass_shell`** (tanpa shell → bebas command injection).
- Validasi input: slug app `[a-z0-9-]`, URL repo http/https, branch, port integer 1–65535.
- Data domain dashboard disimpan di **SQLite** — mutasi atomik lewat transaksi (`BEGIN IMMEDIATE`), berkas DB di named volume `rames` (gitignored bila di repo); cache runtime JSON ditulis dengan `flock` (anti race condition).
- Backup/restore basis data dashboard (`/backups/db/*`, CLI `cli/db.php`) **khusus admin** (non-admin → 404); restore validasi nama/path, `integrity_check`, dan tabel inti **sebelum** mengganti berkas + membuat safety snapshot.
- Mount `docker.sock` adalah risiko yang **disengaja** untuk Phase 1 — dashboard selalu di balik autentikasi.
- Direktori Nginx yang di-mount dibatasi hanya `sites-available/` + `sites-enabled/`.
- File manager container: ability `files` = operator ke atas (setara terminal/database); path & nama dinormalisasi (`PathGuard`) sebelum masuk `docker exec`/`docker cp` (argumen di-`escapeshellarg`), ekstraksi arsip di **host** dengan proteksi zip-slip, dan transfer byte lewat berkas temp — tidak memuat berkas besar ke memori PHP.
- **Callback pembayaran Duitku** (`POST /payments/duitku/callback`) adalah pengecualian CSRF **kedua & sempit** (path eksak, hanya POST; pengecualian Adminer tidak dilebarkan) — keamanannya dari verifikasi signature **HMAC-SHA256** (`hash_equals`) + kecocokan amount + idempotensi, tanpa session, respons polos tanpa data sensitif. `BILLING_DUITKU_API_KEY` hanya lewat `.env`/`config()` dan tidak pernah masuk log/view/JSON.

## Troubleshooting Umum

- **`Permission denied` saat menulis `/etc/nginx`** — dashboard harus berjalan sebagai root (container). Jangan jalankan `php webman start` di host saat container aktif; file runtime akan dimiliki root.
- **Update dari UI gagal `insufficient permission for adding an object to repository database .git/objects` (`fatal: unpack-objects failed`)** — kepemilikan campuran di `.git` (biasanya sisa `sudo git …` di host). Panel self-update menjalankan helper sebagai **pemilik direktori repo** dan menolak lebih awal dengan pesan yang menyebut path + mode-nya. Perbaiki di host: `sudo chown -R <uid>:<gid> <root>/.git` (atau seluruh repo; direktori rahasia seperti `secrets/` sebaiknya tetap `root` 0600). Bila pesannya menyebut **jaringan/DNS**, itu kegagalan yang berbeda (network helper internal/`Could not resolve host`) — lihat pesan di log update. Varian kepemilikan lain: `fatal: detected dubious ownership in repository at '<root>'` bila `.git` dimiliki uid lain daripada direktori repo (helper sengaja **tidak** memakai `safe.directory`); perbaikannya sama, `sudo chown -R <uid>:<gid> <root>/.git`.
- **Form server: `mengirim pengaturan agent ditolak agent: 404 Not Found`** — agent yang berjalan belum memuat endpoint pengaturan (`/system/agent-settings`); kode di server itu belum diperbarui/di-reload. Bootstrap **sekali** di server itu: `cd /opt/rames-agent && sudo git pull` → tambahkan `UPDATE_ALLOW_ROOT=true` ke wilayah operator `secrets/agent.env` (bila repo milik root) → `./agent/install.sh` (recreate; sekaligus memuat route baru). Setelah itu checkbox **Update agen** di `/servers/{id}` berfungsi tanpa recreate. Alternatif: perbaiki kepemilikan repo (`sudo chown -R <uid>:<gid> /opt/rames-agent`) lalu **Perbarui agen** dari dashboard, kemudian jalankan **Test connection**.
- **Update gagal `Direktori repo dimiliki root (uid:gid 0:0)`** — repo dashboard/agent dimiliki root, sedangkan helper self-update berjalan sebagai **pemilik direktori repo**, bukan root. Perbaiki dengan `sudo chown -R <uid>:<gid> <root>` (uid:gid = pemilik direktori induk repo / user installer; tertulis di pesan). Bila instalasi ini memang **seluruhnya** dijalankan sebagai root: (a) untuk **agent** paling mudah aktifkan checkbox **Update agen** di `/servers/{id}` lalu simpan — agent menulis `secrets/agent-settings.env` yang dibaca ulang tiap preflight, jadi **tanpa recreate**; (b) alternatif: set `UPDATE_ALLOW_ROOT=true` di `.env` dashboard / `secrets/agent.env` agent lalu **recreate** (`docker compose up -d`; agent: `docker compose -f docker-compose.agent.yml -p rames-agent up -d`) karena env hanya dibaca saat container dibuat (`restart` tidak cukup). Bila pesannya menyebut **kepemilikan campuran**, jalankan `sudo chown -R 0:0 <root>` agar `.git` juga milik root. Jangan memakai `safe.directory` sebagai jalan pintas.
- **Setelah Perbarui agen, container `rames-agent` hilang/berubah menjadi `rames-webman` (control plane `cURL error 28`)** — helper lama menjalankan `docker compose` **tanpa `-f`**, sehingga Compose memilih `docker-compose.yml` (template dashboard) di direktori agent dan me-recreate service yang salah. Pulihkan **di server agent** dari direktori instalasinya: `docker compose -f docker-compose.agent.yml -p rames-agent up -d` (env `secrets/agent.env` tetap dipakai), lalu jalankan **Test connection** dari `/servers`. Perbarui kode/image control plane lebih dulu sebelum mengulang Perbarui agen: helper baru mengirim `COMPOSE_FILE`/`COMPOSE_PROJECT_NAME` dan **menolak** update bila berkas compose tidak diketahui.
- **`Could not resolve host` saat clone** — resolv.conf host rusak; container memakai `dns:` eksplisit (atur `DNS_1`/`DNS_2`).
- **Port "sudah terpakai"** — dashboard hanya mendeteksi port milik app-nya sendiri; port yang dipakai container luar bisa diedit di halaman konfirmasi.
- **Deploy gagal `all predefined address pools have been fully subnetted`** — pool alamat Docker host habis (bawaan Docker hanya **32 network** — `172.16.0.0/12` size 16 + `192.168.0.0/16` size 20; `172.17.0.0/16` dipakai bridge default — sedangkan tiap app memakai satu network compose; laporan panel mengukur pool efektif, bukan pool target 16384). Buka halaman **edit server** `/servers/{id}` → panel **Pemeliharaan Docker host**: **Bersihkan network yatim** (hanya network 0 container berlabel compose; tanpa restart; network dibuat ulang saat app di-Deploy Ulang) atau **Perbesar pool & restart Docker** (memasang `default-address-pools` dari config server, dengan backup + validasi + rollback otomatis). **Peringatan**: perbesar pool me-restart Docker di server itu ⇒ semua container — termasuk dashboard/agent — restart dan koneksi putus sesaat; pool baru hanya dipakai network **baru**. Tindakan manual `docker network rm <nama>` hanya untuk network **0 container** (`docker network inspect <nama> -f '{{len .Containers}}'`) dan berisiko memutus app bila salah sasaran — jangan menghapus network yang dirujuk sebagai `external` app. Rincian: `docs/SPECS.md` §8l, `docs/ARCHITECTURE.md` §5.35a.
- **Subdomain tidak kebuka** — pastikan DNS resolve (hosts/dnsmasq) dan `sudo systemctl reload nginx`.
- **Unggah file manager gagal `413`** — batas 64 MiB per berkas (SPECS §7.9). Bila dashboard diakses lewat vhost Nginx, naikkan `client_max_body_size` vhost itu; perubahan `Dockerfile`/`config/server.php` juga baru berlaku setelah image dashboard di-build ulang & di-deploy ulang.
- **Unggahan dari dalam app (bukan dashboard) dibalas `413` meski batas app sudah dinaikkan** — vhost yang dirender `NginxConfigGenerator` kini menyetel `client_max_body_size` **hanya bila** app punya `nginx_upload_limit_mb > 0` (SPECS §8.2b); bila tidak disetel, Nginx host memakai default **1 MB** dan menolak request lebih besar **sebelum** mencapai container app (gejala: unggah gambar/berkas dari UI app gagal, log app bersih, tidak ada jejak di Chevereto/Ghost/etc.). Penangkal: setel **Batas Unggah Nginx** per app di tab **Domain & SSL** — dashboard menulis direktif ke serve block vhost app (HTTP & HTTPS, termasuk alias), menguji `nginx -t`, me-reload host, dan **me-rollback** nilai/config bila uji gagal. Nilai `0`/kosong = kembali ke default host. **Ingat** direktif ditulis di **server block** vhost app sehingga mengalahkan nilai `client_max_body_size` di konteks `http { … }` host (hanya direktif `location` yang lebih spesifik bisa memotong — periksa `nginx -T`), dan nilai app harus **≥** batas PHP app — contoh: template Chevereto memasang `CHEVERETO_MAX_*` = `512M`, sedangkan Nginx tetap memotong di 1 MB bila tidak disetel.
- **Tombol `Files` tidak muncul / operasi file manager menolak `409`** — file manager hanya untuk container app yang **berjalan** dan user ber-ability `files` (operator ke atas). Jalankan app lebih dulu; periksa role user bila tombol tidak tampil.
- **Setelah restore DB, data masih terlihat lama** — worker Webman memegang koneksi PDO ke inode lama. Jalankan `docker exec rames-webman php start.php reload` (tombol Restore di UI tidak me-reload otomatis). Lihat [Basis data dashboard (SQLite)](#basis-data-dashboard-sqlite).
- **Backup DB harian tidak pernah jalan** — proses `db-backup` adalah proses **baru**: butuh `docker exec rames-webman php start.php restart -d` (bukan `reload`) sekali setelah deploy; pastikan `DB_BACKUP_ENABLED=true`.
- **Aktivasi SSL "tidak bereaksi" setelah update (baris tetap `pending`)** — proses `ssl-queue` adalah proses **baru** (timer dashboard-only, SPECS §8a): butuh `docker exec rames-webman php start.php restart -d` (bukan `reload`) sekali setelah deploy. Cek juga `runtime/logs/ssl/queue.log` dan isi tabel `ssl_jobs` pada berkas SQLite (`config('deploy.sqlite_file')`). Bila job `failed`, pesan certbot tampil lewat tombol **Log** di baris domain.
- **`database/*.json` lama tidak terpakai** — impor ke SQLite hanya berjalan **sekali** (flag `kv.legacy_imported_at`, `DB_IMPORT_LEGACY_JSON=true`). Bila perlu impor ulang: `docker exec rames-webman php cli/db.php import-json --force` (store yang sudah berisi baris tidak ditimpa).

## Roadmap (Iterasi Berikutnya)

- Watcher host (`systemd` + `inotifywait`) untuk reload Nginx otomatis — sementara digantikan reload dari dashboard (lihat "Reload Nginx host")
- SSL multi-domain dalam satu sertifikat (SAN)
- **Multi-server (control plane + agent)** — ✅ **F0 + F1 + F2 + F3a + F3b/F3c + F3d + F4 + F4 lanjutan + F4b selesai & terverifikasi**: satu kode/image dengan dua peran runtime (`RAMES_MODE=dashboard|agent`), registry server admin-only (`/servers`) + satu domain dasar per server, deploy ke server agent lewat **job async** (polling status & log), TLS self-signed + pinning, keunikan nama/port/container/subdomain **per server**, Nginx/domain/SSL dijalankan **di server target** (op job `nginx_write|nginx_remove|nginx_reload|ssl_issue|ssl_revoke`, `GET /apps/{id}/nginx`, `POST /nginx/check`), **preflight create app di server agent** (`POST /apps/check`, read-only, dijalankan sebelum record app dibuat; agent lama 404 ⇒ dilewati, direktori tak dikenal tidak pernah dihapus otomatis), **log container & terminal diproksi** (`GET /apps/{id}/logs`, `POST /terminal/open|/terminal/{token}/input|close`, `GET /terminal/{token}/stream`; SSE byte-passthrough, sesi agent tidak ditutup saat klien drop; `Run` one-shot diproksi ke agent (`POST /terminal/run`; server dari data app), **file manager per server** (F3b: route agent `/files/*`, streaming ≤64 MiB, zip-slip ditolak), **monitoring per server** (F3c: `/system/host-usage` + `/monitor/containers` di agent, agregat `data.servers[]` di `/api/monitor/overview`; daftar server disaring **di server** — non-admin tak menerima & tak menghubungi server asing; satu server offline tidak menggagalkan `/monitor`), **database/Adminer + network & volume project per server** (F3d: route agent `/database/containers`, `/adminer/{container}`, `/networks*`, `/volumes`; helper Adminer di server app, body multipart utuh + `X-Forwarded-Prefix` + jar lewat header; sambungan lintas server ditolak), dan **backup/restore/dump volume per server** (F4a: job `backup_run|restore|db_dump` di server volume itu, kredensial S3/restic milik server itu — tidak pernah di payload/log/argv, riwayat ter-scope `server_id`; unduh `.sql` **arsip** agent ⇒ 422 fail-fast; restore arsip volume agent dijalankan sebagai job `restore_archived` **di server itu**). UI: pemilih/filter server di `/networks` (admin **atau** pemegang grant `server_select`), `/apps`, `/volumes`, `/backups`; `/monitor` hanya menampilkan kartu server yang menaungi app yang boleh dilihat user; kolom **Server** di `/database`, badge **server** di detail app. Aksi UI subdomain/rute/domain untuk app agent kini **sadar server** (`AppNginxReloader`/`AppSslRevoker` → job `nginx_reload`/`ssl_revoke` di servernya, bukan `NginxReloader`/`SslIssuer` host control plane). Sisa: **F3** gateway Docker generik `/docker/*`; **F4** purge/penghapusan volume server agent belum punya op di agent (`purge_orphans` lokal-only) & baris volume agent menampilkan `—` untuk driver/mountpoint/dibuat (ukuran diukur Engine server itu lewat `GET /system/volume-usage`). Cara menambah server kedua: lihat [Menambah server kedua](#menambah-server-kedua) & [`agent/README.md`](./agent/README.md) (detail: `docs/SPECS.md` §12, `docs/ARCHITECTURE.md` §5.27–§5.35 & §8)
- Role & permission antar user
- Log viewer real-time per container
- Backup **state dashboard** ke S3 via restic (repo terpisah) — **fase 1 (backup) + fase 2 (restore) + penyegaran status app pasca-restore (`reconcile`) + fase 3 (server lama sebagai agent + claim app) + fase 4a (migrasi app + data antar-server) relokasi selesai** (SPECS §8m, runbook [Backup state dashboard ke S3 (relokasi)](#backup-state-dashboard-ke-s3-relokasi), [Restore dashboard ke server baru (relokasi)](#restore-dashboard-ke-server-baru-relokasi), [Jadikan server lama (A) agent lalu claim app-nya](#jadikan-server-lama-a-agent-lalu-claim-app-nya) & [Memindahkan app antar-server (beserta data)](#memindahkan-app-antar-server-beserta-data)): `php cli/relocate.php backup|init|inspect|restore|reconcile|inventory|claim|migrate`, timer host `state-backup.timer` harian 03:15 untuk backup (restore **manual** saat container berhenti), status `runtime/state-backup/status.json` + `restore-status.json` + `runtime/relocate/migrations/`. **Fase 5b (`agentify`) selesai**: `php cli/relocate.php agentify --app=<id> [--server=<id>]` memindahkan app legacy `local` ke server agent pada host/daemon yang sama (`localize` tetap **dinonaktifkan**; runbook [Memindahkan app legacy lokal ke server agent](#memindahkan-app-legacy-lokal-ke-server-agent-agentify)). **Belum ada**: gate kapabilitas `include_app_dir`/`include_volumes`, UI agentify (claim, inventory, reconcile, agentify CLI-only; **UI migrasi antar-agent sudah ada** — kartu Server & Migrasi di tab Info), finalize/teardown sumber otomatis setelah migrasi, retry otomatis migrasi gagal, migrasi app `origin=folder`/`imported`, verifikasi restore end-to-end (deploy ulang/vhost/SSL tetap manual; status app disegarkan `reconcile`). Sisa lain: cache runtime tetap JSON (tidak ikut bundle state)
- Kredit & penagihan: refund/void top-up, rate limiting top-up, dan rekonsiliasi tagihan berbasis riwayat Docker (`StartedAt`) — menutup *under-count* saat dashboard mati (SPECS §7.12)
