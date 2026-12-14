# 5. Alur Utama — Multi-Server: Operasional per Server

> Bagian dari [dokumentasi arsitektur](../ARCHITECTURE.md) · Spesifikasi: [SPECS.md](../SPECS.md) · Panduan operasional: [DETAILS.md](../../DETAILS.md)

## 5.21a Onboarding via Ansible (opsional)

Lanjutan §5.21 ([`05-08-multiserver-core.md`](./05-08-multiserver-core.md)) untuk operator yang memprovisi banyak server. `ops/ansible/` **tidak** mengimplementasikan ulang onboarding: role `rames_agent` + playbook `provision-agent.yml` / `verify-agent.yml` / `upgrade-agents.yml` hanyalah **pembungkus idempoten** di control node operator (di luar image Rames, modul `ansible.builtin.*` saja).

```mermaid
flowchart LR
    OP[Operator] --> AP["ansible-playbook<br/>provision-agent.yml"]
    AP --> HD["host/install.sh --deps-only"]
    HD --> AI["agent/install.sh<br/>(tanpa --force)"]
    AI --> VF["GET /version<br/>verify-agent.yml"]
    AI --> OB["berkas onboarding 0600<br/>control node"]
    OB --> AS["Add Server + Test connection<br/>(manual, tetap di dashboard)"]
```

| Ditangani Ansible (idempoten) | Tetap manual / di luar Ansible |
|---|---|
| Preflight (OS Debian, `git`, direktori bukan dashboard), clone/`git update` ke `rames_install_dir` | VPS/host, DNS wildcard `*.<APP_DOMAIN>`, port 80/443 di cloud firewall |
| Dependensi host lewat `host/install.sh --deps-only` (`rames_agent_manage_deps`) | `agent/install.sh` **tidak** dipanggil dengan `--force` (rotasi rahasia = tindakan sadar operator) |
| `agent/install.sh` + `ufw allow` yang belum ada (hanya menambah, `rames_agent_manage_firewall`) | **Add Server → Test connection** di `/servers` (paste token/PEM dari berkas onboarding) |
| Salin berkas onboarding `0600` ke control node (`rames_agent_onboarding_out`, `no_log`) | Isi berkas onboarding: tetap rahasia — dibaca manual, dihapus setelah server terdaftar |
| Verifikasi `GET /version` dengan CA self-signed (`verify-agent.yml` read-only) | Rotasi/token baru, perubahan identitas server (`APP_DOMAIN`, rentang port) |

**Guard produksi (default role).**

- `rames_agent_run_installer=auto` ⇒ installer hanya dijalankan bila `secrets/agent.env` **belum ada**; rerun tidak me-recreate container agent tanpa diminta (`true` memaksa, `false` tidak pernah — mode adopsi read-only).
- `rames_agent_assert_identity=true` ⇒ role **berhenti** bila `APP_DOMAIN`/`PORT_RANGE_*`/`AGENT_BIND` inventaris ≠ isi `secrets/agent.env` (pesan hanya menyebut nama kunci, bukan nilainya) — identitas server tidak berubah diam-diam.
- **DILARANG** `--force` dari playbook (`install.yml` tidak pernah mengirimkannya), **DILARANG** `ufw enable` / `ufw --force` / ubah default policy, **DILARANG** hapus/ganti aturan firewall yang sudah ada. `upgrade-agents.yml` memakai `git` `force: false` dan menolak worktree kotor (`git status --porcelain`), `serial: 1` + `any_errors_fatal`.
- Recreate container agent = **20–90 detik** tanpa dashboard untuk server itu (job yang berjalan terputus); container app milik user **tidak** ikut mati. `--check` tidak sepenuhnya read-only untuk tugas `async` (dipagari `not ansible_check_mode`).

Prasyarat, kontrak variabel (`rames_agent_*`), contoh perintah, tabel dampak, dan runbook adopsi ada di [`ops/ansible/README.md`](../../ops/ansible/README.md) — jangan diduplikasi di sini. Panduan pengguna: [DETAILS.md § Menambah server kedua](../../DETAILS.md#menambah-server-kedua).

## 5.21b Provisioning dari Dashboard (Ansible, opsi B)

Jalur manual §5.21a menuntut operator menjalankan `ansible-playbook` sendiri lalu menempel token/PEM di **Add Server**. Opsi B memindahkan langkah itu ke dashboard: admin membuat **satu kunci provisioning bersama** (`rames-agent-key`) sekali, menyalin **public key**-nya ke `~/.ssh/authorized_keys` VM tujuan, lalu mengisi form; control plane menjalankan playbook `ops/ansible/` di **helper container one-shot** dan **mendaftarkan server sendiri** bila verifikasi agent lolos. Private key tidak pernah melewati browser. Ansible tetap **tooling ops di luar image Rames** — `Dockerfile` tidak memuat Ansible; helper memakai image terpisah (`ANSIBLE_IMAGE`, default `alpine/ansible:latest`).

```mermaid
flowchart TB
    ADM["Admin: /servers/provision"] -->|"POST /servers/provision/keypair<br/>(sekali, idempoten)"| KEYGEN["ProvisionAgentKey::ensure<br/>rames-agent-key ed25519, private 0600"]
    KEYGEN --> COPY["Salin public key + fingerprint"]
    COPY -->|"tempel di ~/.ssh/authorized_keys VM"| SUBMIT["Admin submit form"]
    SUBMIT -->|POST + CSRF| VAL["ProvisionInput::validate<br/>allowlist, force ditolak"]
    VAL --> KEYCHK{"Kunci bersama ada?"}
    KEYCHK -->|belum| N422K["422 / form + errors"]
    KEYCHK -->|ada| NAME{"ServerStore::nameExists?"}
    NAME -->|ada| N422["422 / form + errors<br/>(job belum dibuat)"]
    NAME -->|belum| JOB["ProvisionJobStore::create<br/>provision_jobs (skema v6, queued)"]
    JOB --> WK["DetachedWorker<br/>php cli/provision.php jobId"]
    WK --> PIN["HostKeyPinner (TOFU)<br/>ssh-keyscan + ssh-keygen -lf"]
    PIN -->|host key berubah| ERR["job error<br/>pin TIDAK diperbarui"]
    PIN --> RUN["helper container<br/>docker run --rm ansible-playbook"]
    RUN -->|exit != 0| ERR
    RUN --> REG{"provision-agent +<br/>auto_register + onboarding.txt?"}
    REG -->|tidak| DONE["job done"]
    REG -->|ya| ONB["ProvisionOnboarding::register<br/>validate → ServerStore::create → GET /version"]
    ONB -->|verifikasi gagal| DEL["baris server dihapus + job error"]
    ONB -->|lolos| DONE
    DONE --> POLL["UI polling status 2 dtk<br/>GET /servers/provision/status"]
    ERR --> POLL
```

**Route & otorisasi.** Ketujuh route didaftarkan **sebelum** `/servers/{id}` (agar `provision` tidak terbaca sebagai id server) dan **tidak ada** di `RAMES_MODE=agent` (`tests/AgentModeTest.php`). Non-admin dijawab **404, bukan 403**, dicek `ProvisionController::guard()` **sebelum** efek samping apa pun.

| Route | Metode | Perilaku | Guard |
|---|---|---|---|
| `/servers/provision` | GET | Render form + panel **Kunci SSH provisioning** + tabel **job terakhir** dan atribut `data-provision-active-job` (pemantauan dilanjutkan otomatis setelah refresh; `?job=<id>` memantau job tertentu) (`agent_key`: `exists/slot/public_key/fingerprint/public_path`; default dari `config('deploy.port_range')`, `agent_port` 8443, `bind` `0.0.0.0:8443`) | admin-only ⇒ **404** |
| `/servers/provision/jobs/delete` | POST | Hapus riwayat job **terminal** + berkas log: `job=<id>` atau `scope=failed|done|finished`; job aktif ⇒ **409**, scope asing ⇒ **422**, id tak ada ⇒ **404** | admin-only ⇒ 404; CSRF global |
| `/servers/provision/jobs` | GET | Daftar job terbaru (`{code:0,jobs:[…]}`, `can_cancel` turunan status) — dipakai panel **Provisioning server** di `/servers` (polling 3 dtk) dan tabel job di halaman provision; **tanpa** rahasia | admin-only ⇒ 404 |
| `/servers/provision/keypair` | POST | `ProvisionAgentKey::ensure()` — buat kunci bersama bila belum ada (idempoten, kunci lama tidak diregenerasi); respons `{code:0,public_key,fingerprint,created}`. **Private key tidak pernah dikirim** | admin-only ⇒ 404; **CSRF global** |
| `/servers/provision` | POST | Validasi → cek kunci bersama (**422** bila belum ada) → job → spawn worker; sukses `{code:0,job_id,status_url}`, input tidak sah **422** (JSON) / form + `errors`, gagal spawn **500** | admin-only ⇒ **404**; **CSRF global** |
| `/servers/provision/status?job=&offset=` | GET | Kolom job + potongan log baru; `offset` = offset lanjutan | admin-only ⇒ 404; id/job tak dikenal ⇒ **404 JSON** |
| `/servers/provision/cancel` | POST | `AnsibleRunner::cancel()` + `markCancelled()`; job terminal/tak ada tetap `{code:0}` (idempoten) | admin-only ⇒ 404; CSRF; id berbentuk asing ⇒ **422** |

**Alur worker `cli/provision.php <jobId>`** (dipanggil `DetachedWorker`, bukan di worker HTTP):

1. `failStaleRunning(deploy.provision_stale_seconds, default 3600)` — job `running` yang ditinggal worker (host reboot/recreate) ditandai `error`, tidak memblokir antrean.
2. Stage `preflight` — tulis `inventory.yml` + `extra_vars.yml` (0600) di `<provision_work_dir>/<jobId>`; `extra_vars` dari `ProvisionInput::extraVars()` (hanya `rames_agent_*`, tanpa token/kunci) + `rames_agent_onboarding_out=/job/onboarding.txt` bila auto-register.
3. Stage `hostkey` — `HostKeyPinner::pin(slot = nama server, host, port)`: pin **TOFU** ke `known_hosts` bersama (`PROVISION_KNOWN_HOSTS`, default `database/keys/known_hosts`).
4. Stage `run` — helper container: `--rm`, label `rames.role=ansible-runner` + `rames.provision.job=<id>`, `--network host`, mount playbook `:ro`, jobdir `:rw`, kunci bersama `<keysDir>/provision/rames-agent-key` `:ro` di `/ssh/id`, `known_hosts` `:ro`, `StrictHostKeyChecking=yes` + `IdentitiesOnly=yes`, timeout `ANSIBLE_TIMEOUT` (default 1800 dtk).
5. Stage `register` — hanya playbook `provision-agent` **dan** `PROVISION_AUTO_REGISTER=true` **dan** `onboarding.txt` ada: `ProvisionOnboarding::register()`. Setelah terdaftar, worker mendorong konfigurasi repo restic migrasi **global** (`MigrationResticStore::get()`) ke agent baru lewat `ServerResticConfig::sync(..., 'init')` (stage `restic`; tanpa berkas temp `runtime/provision/restic-*.env`, tanpa field restic di form `/servers/provision`); kegagalan push menjadi **peringatan** pada status job — provisioning tetap sukses (§5.48). Tanpa konfigurasi global tersimpan, tahap ini dilewati / menjadi catatan.
6. `done`/`error`; direktori job — berisi `onboarding.txt` (token + PEM) — **selalu** dibersihkan di `finally`, baik sukses maupun gagal.

**Guard keamanan.**

- **Rahasia tidak pernah di basis data/UI.** `provision_jobs` (skema v6) hanya metadata job; private key hidup di `ProvisionAgentKey` (`<ssh_keys_path>/provision/rames-agent-key`, direktori 0700, berkas 0600) dan hanya di-mount **read-only** ke helper. Form **tidak** menerima `private_key`; `keypair` hanya mengembalikan public key + fingerprint. Status JSON dibatasi kolom job + potongan log; pemotongan baris 2000 karakter di log hanya membatasi ukuran (bukan pengaman rahasia) — penangkal yang sebenarnya adalah `no_log: true` pada task `agent/install.sh` & `uri` di role, sehingga blok onboarding (token+PEM) yang tetap dicetak installer tidak pernah masuk output Ansible.
- **`force` ditolak.** `ProvisionInput::rejectForce()` menolak `force`/`--force` truthy ⇒ otomasi tidak bisa merotasi token/TLS tanpa niat (server harus di-onboard ulang). Tidak ada jalur `--force` dari worker.
- **Tanpa shell.** `AnsibleRunner` menyusun **argv array** (`ProcessRunner` + `bypass_shell`); id job/server dibatasi `[A-Za-z0-9_-]{1,64}`, nama host `--limit` tidak boleh diawali `-`, playbook hanya dari allowlist `ProvisionInput::PLAYBOOKS`.
- **Kunci bersama, bukan per-server.** Form tidak lagi meminta kunci privat sehingga job tidak menyimpan kunci per nama server; `AnsibleRunner` selalu me-mount `<keysDir>/provision/rames-agent-key`. Satu public key dipasang di **semua** VM agent; rotasi = ganti pasangan kunci + perbarui `authorized_keys` semua VM. `ServerSshKeyStore` tinggal dipakai `HostKeyPinner` untuk `known_hosts` + penanda `servers/<slot>.pin` (slot = nama server, bukan sumber kunci privat).
- **Host key tidak pernah "dipinj ulang diam-diam".** Perubahan host key ⇒ job `error`, `known_hosts` tidak ditulis.
- **Mode agent tidak punya permukaan ini** — playbook dijalankan dari control plane, jadi route provisioning tidak didaftarkan di agent.

**Skenario gagal.**

| Kejadian | Yang terjadi | Tindakan operator |
|---|---|---|
| Host key server berubah (reinstall sah / MITM) | `HostKeyPinner::pin()` mengembalikan `host_key_changed=true`; worker melempar galat, job `error`, pin lama **tidak** ditimpa, server **tidak** terdaftar | Bandingkan fingerprint `SHA256:…` di log dengan server tujuan; bila pergantian sah, hapus slot kunci (`ServerSshKeyStore::delete(slot)`) lalu ulangi job — jangan menormalkan dengan mematikan `StrictHostKeyChecking` |
| Image Ansible tidak bisa ditarik (`docker run` gagal, egress/DNS registry) | Helper keluar dengan kode ≠ 0; log job memuat galat Docker, job `error`; tidak ada perubahan di server tujuan | Pastikan control plane punya egress ke registry; tarik image lebih dulu (`docker pull <ANSIBLE_IMAGE>`) atau pin image internal |
| Playbook sukses tetapi verifikasi agent gagal (`GET /version`) | `ProvisionOnboarding::register()` **menghapus** baris server yang baru dibuat, lalu melempar galat (token/PEM diredaksi); job `error` | Periksa port agent (8443) terbuka dari control plane, PEM/token di berkas onboarding, dan log SSH pada langkah `register` |
| Nama server sudah dipakai | `ServerStore::nameExists()` fail-fast ⇒ **422**/form + `errors`, **tanpa** job dan tanpa menyimpan kunci | Pilih nama lain (nama = slug server = slot kunci = nama host inventori) |
| Kunci provisioning bersama belum dibuat | `POST /servers/provision` ditolak **422** sebelum job dibuat; panel menampilkan badge “belum dibuat” | Klik **Buat kunci** (`POST /servers/provision/keypair`), salin public key, lalu submit lagi |
| Public key `rames-agent-key` belum dipasang di VM | Job berhenti di stage `run` dengan `Permission denied (publickey)` walau kunci “sudah ada” di dashboard (GOTCHA no. 66) | Pasang public key di `~/.ssh/authorized_keys` user SSH server tujuan (atau field SSH key saat membuat VM), lalu ulangi job |
| Worker tidak bisa di-spawn (`pcntl` tidak tersedia/fork gagal) | Job ditandai `error`, respons `500` | Jalankan control plane yang mendukung `pcntl`; periksa log server |
| Worker mati di tengah job | Job tetap `running` sampai `PROVISION_STALE_SECONDS`; job berikutnya menandainya `error` (“job macet …”) | Ulangi job; cek `runtime/logs/provision/<id>.log` |
| Admin menekan **Batal** | Helper container dimatikan (`docker rm -f` atas label job), status `cancelled` — exit code ≠ 0 **tidak** menimpanya menjadi `error` | — |

**Variabel env terkait** (rincian di [DETAILS.md#konfigurasi-env](../../DETAILS.md#konfigurasi-env)): `ANSIBLE_IMAGE`, `ANSIBLE_TIMEOUT`, `PROVISION_WORK_DIR`, `PROVISION_LOG_DIR`, `PROVISION_STALE_SECONDS`, `PROVISION_AUTO_REGISTER`, `PROVISION_KNOWN_HOSTS`. Prasyarat host/playbook dan larangan role tetap milik §5.21a + [`ops/ansible/README.md`](../../ops/ansible/README.md).

**Yang tetap manual:** VPS/host, DNS wildcard, port 80/443 di cloud firewall, dan keputusan menerima host key baru. Panduan tombol + troubleshooting: [DETAILS.md § Provision server dari dashboard](../../DETAILS.md#provision-server-dari-dashboard).

## 5.27 Nginx & SSL per Server (F2)

Semua operasi Nginx/SSL app server agent berjalan **di server itu** (agent memakai library Nginx/SSL-nya sendiri) — control plane **tidak** menyalin logika/path Nginx.

**A. Job async (op F2)** — route `POST /jobs` (`AgentJobController`), dieksekusi cabang mode `cli/deploy.php` **sebelum** gerbang kredit:

| Op | Yang dijalankan di agent (`cli/deploy.php`) |
|---|---|
| `nginx_write` | `DeployerFactory::createForApp($app)->writeNginxConfig($app)` → `LocalDeployer::renderNginxConfig()` (webroot/letsencrypt/domain **milik agent**) + `NginxReloader::reload()` |
| `nginx_remove` | `removeNginxConfig($app)` + reload |
| `nginx_reload` | `NginxReloader::reload()` saja (gagal ⇒ job `error`) |
| `ssl_issue` | `SslChallengeVhost::ensure($app, $deployer, $logger)` — **tulis ulang vhost + reload Nginx (FATAL hanya bila reload gagal; app tanpa host port ⇒ peringatan di log job, vhost TIDAK ditulis ulang, certbot tetap jalan)** → `SslIssuer::issue($domain)` (preflight izin `assertChallengePathServable()` + preflight visibilitas webroot di HOST `assertChallengeVisibleOnHost()` — penanda `PRESENT`/`MISSING`, lalu certbot + `deploy.letsencrypt_path` server itu) → set slot `ssl`/`custom_ssl` `active` + `_expires_at` dari `certExpiry()` → tulis ulang vhost 443 + reload (best-effort). Semua langkah berjalan **di server itu**; hint `403`/`404` & bukti insiden: GOTCHA no. 28 |
| `ssl_revoke` | `SslIssuer::revoke($domain)` → slot `disabled` → tulis ulang vhost + reload |

- **Urutan penerbitan SSL HTTP-01 (wajib, jangan diubah — GOTCHA no. 28)**: (1) worker agent `cli/deploy.php` (job `ssl_issue`) / `cli/ssl.php` (server lokal) memanggil `SslChallengeVhost::ensure($app, $deployer, $logger)` → guard `AppPorts::hasHostPort()` (**tanpa host port ⇒ peringatan di log job + `return`**: vhost tidak ditulis ulang karena `writeNginxConfig()` menghapusnya; certbot tetap jalan, hasil `404` ⇒ Deploy Ulang app) → `writeNginxConfig($app)` → `NginxReloader::reload()`; reload gagal di sini **FATAL** (`RuntimeException('Reload Nginx sebelum penerbitan SSL GAGAL …')`, penerbitan dibatalkan) — beda dari `nginx_write` yang best-effort; (2) `SslIssuer::issue()`: `prepareDirs()` → preflight izin `403` (`assertChallengePathServable()`) → preflight visibilitas webroot di **host** `404` (`assertChallengeVisibleOnHost()`: probe `docker run … sh -c '… echo PRESENT/MISSING'`, gagal hanya bila penanda `MISSING`); (3) certbot; (4) vhost 443 ditulis ulang + reload (best-effort); (5) kontrol plane menyalin state eksekusi (`cli/ssl.php` → `AgentDeployer::appState($app)` → `{slot}_expires_at`, best-effort).
- `domain` datang dari **payload job** (dibersihkan/dinormalisasi; satu-satunya field payload tambahan yang diizinkan — kredensial DNS **tidak pernah** melintas: agent memakai berkas kredensial yang sudah ada di server itu, mis. `CLOUDFLARE_CREDS`).
- **`ADMIN_EMAIL` wajib ada di server yang mengeksekusi `ssl_issue`.** Karena job dijalankan `cli/deploy.php` **di server agent**, identitas ACME dibaca dari env server itu (`SslIssuer::buildCommand()`, `app/library/SSL/SslIssuer.php:623-626` ⇒ melempar "ADMIN_EMAIL belum diatur …" bila `config('deploy.admin_email')` kosong; env → `config/deploy.php:139`). Di server agent nilainya tinggal di blok kelolaan `secrets/agent.env` (dibuat/diperbarui `agent/install.sh --email`; **bukan** `.env` dashboard), sedangkan penyetelan webroot (`SSL_WEBROOT`) ditulis di **wilayah operator** berkas yang sama dan tidak terhapus rerun (§4.5). Mengisi/mengubah env tetap **wajib recreate** container agent (env dibaca saat create).
- Slot SSL ditentukan `$sslSlotFor()`: `custom_ssl` bila `domain == custom_domain`, `ssl` bila `== app_subdomain_of($app)`, selain itu **galat** (domain bukan milik app).
- `AgentDeployer::writeNginxConfig()`/`removeNginxConfig()`/`reloadNginx()` melempar `AgentError('unsupported')` bila agent menolak; **tidak ada** fallback ke `LocalDeployer`.

**B. Endpoint non-job** (read-only / app-less, ≤30 s):

| Endpoint (agent) | Isi |
|---|---|
| `GET /apps/{id}/nginx` | Config vhost **hasil perakitan di agent** (`DeployerFactory::createForApp($app)->renderNginxConfig($app)`) → `{code:0, op:'nginx_render', config}`. App tak dikenal ⇒ 404; app tanpa vhost (tak mem-publish port host) ⇒ 409 |
| `POST /nginx/check` | preflight `DeployerFactory::create()->ensureWritable()` (bukan job: `ensureWritable()` tanpa app) → `{code:0, op:'nginx_check', ok:true}` / 500 |
| `POST /apps/check` | preflight **ketersediaan direktori app** `apps/<name>` (bukan Nginx, bukan job; ditempatkan di sini sebagai tetangga `POST /nginx/check`): `{app:{id,name,repo_url?}}` → `{code:0, op:'app_check', available, state, message}` via `AgentArtifactMaterializer::appDirState()` — read-only, satu pembacaan direktori. Payload tak sah ⇒ **400 `invalid_request`**, galat sisi agent ⇒ **500 `app_check_failed`** (pesan di sana hanya dipangkas `sanitizeMessage()`, **bukan** diredaksi — redaksi token/PEM/`base_url` terjadi di sisi master, §5.22). Dipakai `AgentDeployer::assertAppTargetAvailable()` dari `CreateDeployController::createAndDeploy()` (detail & semantik state: §5.22, §5.24) |

**C. Jalur SSL control plane** — `SslController::enable()` **sadar server**: untuk app agent ia `assertDomainBase()` (server tanpa `APP_DOMAIN` ditolak lebih awal) lalu **meng-enqueue** job `ssl_jobs` (antrean global §5.44 — tidak lagi men-spawn worker); proses `ssl-queue` (dashboard-only) menjalankan `cli/ssl.php` **satu job pada satu waktu** lintas semua server; worker memilih `DeployerFactory::createForApp()` → `AgentDeployer::issueSsl()` (job `ssl_issue`) dan **menarik** state SSL (`GET /apps/{id}`) untuk `_expires_at`. `AgentDeployer::revokeSsl()` = job `ssl_revoke`.

> **TERPERBAIKI (F3b, terverifikasi assurance).** Jalur UI `setSubdomain()`/`saveRoutes()`/`setDomain()`/`removeDomain()` kini **sadar server** lewat satu pintu per operasi (tidak ada `new NginxReloader()`/`new SslIssuer()` lokal di `DomainSettingsController`):
> - subdomain & rute → `AppNginxReloader` (`NginxConfigGuard` menerimanya apa adanya): app lokal ⇒ `NginxReloader` lama, app agent ⇒ job `nginx_reload` (`AgentDeployer::reloadNginx()`) — termasuk **jalur rollback** guard, sehingga host control plane tidak pernah di-reload untuk app agent;
> - custom domain → `AppSslRevoker`: app lokal ⇒ `SslIssuer::revoke()`, app agent ⇒ job `ssl_revoke` (`AgentDeployer::revokeSsl()`) — `ssl_revoke` akhirnya terpakai dari UI.
>
> `server_id` tak dikenal / deployer bukan `AgentDeployer` ⇒ **melempar** (fail-fast, tanpa fallback lokal). Bukti: `tests/AppControllerAgentHostIsolationTest.php` (spy reloader/issuer lokal = 0 panggilan, op agent benar, rollback & fail-fast, app lokal tetap perilaku lama). Rincian: §8 GOTCHA no. 15.

**Pengujian**: `tests/AgentDeployerNginxTest.php`, `tests/SslControllerServerTest.php`, `tests/AppControllerServerScopeTest.php`, `tests/AgentJobControllerTest.php`, `tests/AppControllerAgentHostIsolationTest.php`.

## 5.28 Log Container & Terminal Diproxy (F3a)

Sesi terminal app agent **hidup di agent** (`DockerExec`, FIFO di `runtime/terminal/{token}/` server itu); control plane hanya **mem-proxy** apa adanya.

| Endpoint (agent) | Isi |
|---|---|
| `GET /apps/{id}/logs?container=&tail=&timestamps=` | Log container app dari Engine server itu (`DockerClient` agent) |
| `POST /terminal/open` | Buka sesi (`DockerExec::open()`), balas `token` |
| `GET /terminal/{token}/stream` | SSE chunked dari sesi |
| `POST /terminal/{token}/input` | Kirim input |
| `POST /terminal/{token}/close` | Tutup sesi |

- **Kontrak token**: `app_id` ikut di query/body tiap panggilan → validasi "token milik app ini" tetap satu sumber di `DockerExec::sessionInfo($token, $appId)`; token saja tidak cukup.
- **Control plane** (`LogController`, `TerminalController`) memilih deployer lewat `AgentDeployer::forApp($app)` (pintu tunggal resolusi `server_id`); `null` ⇒ jalur lokal lama. Untuk app agent: `AgentDeployer::containerLogs()` (`GET /apps/{id}/logs`) dan `AgentDeployer::terminalStream()` (`GET /terminal/{token}/stream`).
- **SSE byte-passthrough**: `TerminalController::proxyAgentStream()` mengembalikan `Webman\Http\Response` + `SSE_HEADERS` (chunked) dan mengalirkan chunk via `Timer` (`PROXY_TICK`) → `$connection->send(new Chunk($chunk))`; **tidak** di-buffer penuh di memori.
- **Sesi agent TIDAK ditutup saat klien drop** (aturan repo): `$connection->onClose = $cleanup` **hanya** menutup socket upstream (`$stream['close']()`), sesi tetap hidup di agent sampai `close`, proses keluar, atau prune TTL — sehingga `EventSource` boleh menyambung ulang. `AgentLogController`/`AgentTerminalController` **tidak** menulis audit (identitas pelaku hanya di control plane).
- **`Run` (one-shot) untuk app agent diproksi ke agent** (bukan dieksekusi lokal): `TerminalController::run()` memilih `agentDeployer($app)` lebih dulu dan memanggil `AgentDeployer::runCommand()` → agent `POST /terminal/run` (`DockerExec::runCommand()` di server itu, non-interaktif, timeout ≤600 dtk) — hasil setara jalur lokal (GOTCHA §8 no. 13).

**Pengujian**: `tests/LogTerminalServerProxyTest.php` (proksi log/terminal, chunked & sesi tidak ditutup saat drop, `run` diproksi ke agent), `tests/AgentTerminalControllerTest.php`, `tests/AgentLogControllerTest.php`, `tests/TerminalStreamContractTest.php`, `tests/SigchldGuardTest.php`.

## 5.29 File Manager per Server (F3b)

File manager container app di server `kind=agent` berjalan **di agent** — Docker Engine host control plane tidak pernah disentuh untuk app remote (plan §3 butir 4). Control plane hanya mem-proxy (`FileController::withAgent()` → `AgentDeployer::file*()`); `null` ⇒ jalur lokal lama, sedangkan konfigurasi agent yang cacat **melempar** `AgentError` (tidak ada fallback ke server lokal).

| Route dashboard (control plane) | Route agent | Ability |
|---|---|---|
| `GET /api/apps/{id}/files` | `GET /files/list` | `files` (operator+) |
| `GET /api/apps/{id}/files/read` | `GET /files/read` | `files` |
| `GET /apps/{id}/files/download` | `GET /files/download` | `files` |
| `POST /apps/{id}/files/{write,mkdir,rename,delete,move,upload,extract}` | `POST /files/{write,mkdir,rename,delete,move,upload,extract}` | `files` |

- **Otorisasi sebelum efek samping**: `FileController::requireApp()` (`AppStore::find` + `AppAccess::require('files', …)`) → app tak berhak = **404** (`AppAccessDenied`), dijalankan **sebelum** panggilan agent/Engine.
- **Route agent** hanya didaftarkan di `RAMES_MODE=agent` (di mode dashboard **tidak ada**) dan tertutup `AgentAuthMiddleware` (token + timestamp + nonce + signature). `app_id` ikut di query (GET) / body (POST) — app dibaca dari **proyeksi agent**, bukan tebakan pemanggil.
- **Bentuk respons UI tidak berubah** (JS lama tetap jalan): envelope agent `{code:0,data}` diteruskan apa adanya; galat **domain** memakai HTTP **200** + `{code:<status>,msg}` sehingga kode 409 (container berhenti), 413 (terlalu besar), 415 (biner), 404 **sama dengan jalur lokal**. **Pengecualian**: `GET /files/download` memakai **status HTTP nyata** (409/413/404) + envelope `{code,msg}` supaya control plane bisa membedakan "respons ini JSON galat" dari "respons ini isi berkas" — tidak pernah ada byte galat yang mengalir sebagai berkas.
- **Batas & keamanan (library yang sama dengan jalur lokal)**: path/nama divalidasi `PathGuard` sebelum `docker exec`/`docker cp`; arsip `.zip`/`.tar.gz` diekstrak lewat `ArchiveGuard` (**zip-slip** & symlink escape ditolak, batas `MAX_ENTRIES`/`MAX_EXTRACT_BYTES`); editor teks `TextContent::MAX_TEXT_BYTES` = 2 MiB & tolak biner (415); listing dipotong `ContainerFiles::MAX_LIST_ENTRIES` = **5000** entri (`truncated`, jaring pengaman kedua di control plane); transfer berkas dibatasi `AgentDeployer::MAX_TRANSFER_BYTES` = **64 MiB** (ditegakkan di agent **dan** sebagai jaring pengaman kedua di `FileController::streamDownload()`).
- **Streaming & kebersihan**: unduhan agent → klien dialirkan **chunked** via `Timer` (`PROXY_TICK`, `Webman\Http\Response` + `Chunk`, tanpa buffer penuh); unggahan mengirim body biner mentah (field kecil di query). Berkas temp (agent & control plane) selalu dibersihkan (`ContainerFiles::scheduleCleanup()`/`cleanup()`), termasuk saat 413.
- **Audit** operasi berkas (jalur lokal & agent) ditulis di control plane saja (`runtime/logs/files/`, identitas pelaku hanya ada di sana); agent tidak menulis audit.
- Endpoint agent tak dikenal (app di luar proyeksi / container tak dikenal) ⇒ HTTP **404** `{code:1,error,reason}` agar `AgentClient` memetakannya ke `AgentError('not_found')`.

**Pengujian**: `tests/AgentFilesControllerTest.php`, `tests/FileMonitorServerProxyTest.php` (proksi & isolasi host lokal), `tests/FileControllerEnvelopeTest.php`, `tests/FileArchiveGuardTest.php`, `tests/ContainerFilesRootUserTest.php`.

## 5.30 Monitoring per Server (F3c)

`GET /api/monitor/overview` mengumpulkan **server yang boleh dilihat user** — admin semua server, non-admin hanya server yang menaungi minimal satu app yang ia lihat. Kunci lama (`host`/`containers`/`totals`/`error`/`scope`/`at`) tetap milik server **lokal** sehingga `public/js/monitor.js` berjalan apa adanya; agregat per server ditambahkan di kunci baru **`data.servers[]`**.

| Entri `servers[]` | Sumber |
|---|---|
| lokal (`kind:'local'`, `status:'online'`) | hasil `ResourceCollector::collect()` jalur lama (`/proc` host ini + Engine host ini); hanya app berserver lokal yang dipetakan ke project host ini |
| agent (`kind:'agent'`) | `AgentDeployer::hostUsage()` (`GET /system/host-usage`; CPU/memori/load/uptime **dan storage server** `/proc`+`statvfs` server itu) + `AgentDeployer::containerStats()` (`GET /monitor/containers`) — metrik dibaca **di server itu** |

- **Bentuk entri**: `{id,name,kind,status,enabled,host,containers,totals,error,at}`. Penyaringan hak akses sisi control plane (`remoteRows()` mengikuti aturan `ResourceCollector`): container milik app → hanya bila app boleh dilihat user; container "eksternal" (tanpa project) → hanya admin; project bukan app dashboard → tidak pernah.
- **Satu server rusak tidak mematikan halaman**: server agent yang mati/token ditolak/respons tak sesuai kontrak ⇒ entri ber-`status:'offline'` + `error` tersanitasi (`AgentError::sanitize()`, token tidak pernah muncul), **tanpa** melempar — halaman `/monitor` tetap HTTP 200.
- **Metrik host control plane tidak pernah dipakai untuk server agent** (kebalikannya juga): `MonitorController::dockerClient()`/`localApps()` khusus lokal, `AgentDockerController` khusus server agent.
- `GET /api/monitor/host` (dipoll tiap beberapa detik) **tetap server lokal saja** — memanggil seluruh agent di sini akan membanjiri jaringan; metrik per server disajikan `overview` (saat halaman dibuka/di-refresh).
- **`data.servers[]` disaring di SERVER, bukan di JS** (keputusan §9.3, `ServerAccess::visibleServers()`): admin menerima semua server; non-admin hanya server yang menaungi app yang boleh ia lihat (`AppAccess::visible()`), tanpa app terlihat ⇒ daftar **kosong** (fail-closed). **WAJIB — grant `server_select` tidak membuka metrik host**: server yang hanya "terlihat" karena grant/allowlist tanpa satu pun app user di sana **tidak** boleh dirakit/dihubungi `overview` (rantai filter app terlihat diterapkan **sebelum** entri server dibuat). Server yang tidak boleh dilihat **tidak pernah dihubungi** (entrinya tidak dirakit) sehingga id/nama/kind/status/host-nya tak mungkin bocor lewat JSON. Penyaringan di `public/js/monitor.js` hanya lapisan kedua (UX), bukan pengaman.
- **UI `/monitor` (F4)**: `app/view/monitor/index.php` + `partials/panel.php` merender kartu ringkasan **per server** dari `data.servers[]`: kartu host server ini (dipoll `/api/monitor/host`), **kartu statistik host tiap server agent** (CPU + load, memori, storage server, agregat container, uptime — bentuk kartu sama, dirender JS dari template `data-m="host-card"`; server `offline` hanya kepala + catatan), dan tabel ringkasan per server (badge `online`/`offline`/`unknown`/`nonaktif`, tabel container per server) — admin juga melihat tautan registry `/servers`; non-admin tidak. Kartu server agent & tabel diperbarui saat halaman dibuka/Refresh (tidak dipoll, sama seperti baris per server). Kolom **Disk** tabel itu memuat **dua baris**: volume Docker terpakai (hanya dihitung untuk server lokal, dari `GET /api/volumes/usage`) dan **storage server** (terpakai / total · sisa, dari `host.disk_*` masing-masing server). `public/js/monitor.js` (kontrak `data-is-admin`) menyaring baris & kartu sebagai lapisan kedua lewat satu `visibleServers()`.
- **Metrik per-app di tab Info (§5.13a)**: app **lokal** memakai `ResourceCollector` + `DockerClient` host ini (storage dari `GET /system/df`); app **server agent** memakai `AgentDeployer::containerStats()` (`GET /monitor/containers`, disaring `app_id`) dan `AgentDeployer::diskUsage()` → route agent **`GET /system/disk-usage?project=<app>`** (volume project + writable layer container di server itu; image bersama tidak dihitung). Agent memvalidasi `project` (≤63 karakter, `^[a-z0-9][a-z0-9-]*$`) → **400** tanpa menyentuh Engine, dan kegagalan Engine → **502**; control plane menyaring pesan galat lewat `AgentError::sanitizeForServer()`. Agent lama yang menjawab **404** ⇒ storage `available:false` ("belum mendukung"), tab Info tetap **200** — jangan menormalkan ini menjadi 500.
- **Belum**: metrik historis/grafik per server (polling `host` tetap lokal saja); grafik 5 menit per-app dirakit browser dan tidak tersimpan (§5.13a).

**Pengujian**: `tests/FileMonitorServerProxyTest.php` (agregat `servers[]`, offline tidak menggagalkan halaman, penyaringan per role, **non-admin tak menerima & tak menghubungi server asing**, endpoint host tetap lokal), `tests/MonitorServerGrantTest.php` (grant/allowlist tanpa app terlihat **tidak** membuka metrik host; setelah ada app terlihat ⇒ server muncul), `tests/AgentDockerControllerTest.php` (`/proc` server agent sendiri, Engine agent sendiri), `tests/MultiServerViewTest.php` (render kartu server + `monitor.js`).

## 5.31 Database/Adminer, Network & Volume per Server (F3d)

Resource Engine bersifat **per server** (satu daemon = satu himpunan container/network/volume). Karena itu `/database` dan `/networks` membaca targetnya dari server yang bersangkutan, bukan dari host control plane.

| Control plane (route) | Agent (route, mode `RAMES_MODE=agent`) | Sumber kebenaran |
|---|---|---|
| `GET /database` (kolom **server** per baris) | `GET /database/containers` | `AgentDeployer::dbContainers()` → `DbContainerDetector` di server itu |
| `ANY /database/{container}/adminer[/{path:.*}]` | `ANY /adminer/{container}[/{path:.*}]` | helper Adminer (`AdminerHelper`/`AdminerProxy`) dijalankan **di server itu** (helper tanpa port publik) |
| `GET /networks`, `GET /networks/{id}`, `POST /networks/*` | `GET /networks`, `GET /networks/{id}`, `POST /networks/*` | `NetworkManager`/`DockerClient` Engine server itu |
| `GET /volumes`, `POST /volumes/purge` (baris dari server yang boleh dilihat user; **purge hanya Engine host ini** — volume agent ditolak fail-fast, §5.35) | `GET /volumes?project=` | `NetworkManager`/`DockerClient` Engine server itu |

- **Server app mana yang dipakai ditentukan oleh data, bukan input user**: proxy Adminer mencari app pemilik container (`DatabaseController::findOwningApp()` → ability `database`, penolakan **404**) lalu membaca `app.server_id`; app server lokal memakai `AdminerProxy` lokal, app server agent di-proxy ke agent itu. Tidak ada parameter `?server=` di jalur Adminer, jadi tidak ada cara user memaksa helper server lain.
- **Body permintaan diteruskan mentah** (`multipart/form-data`, unduhan, unggahan `.sql`) — proxy tidak mem-parse/menulis ulang body, hanya mengganti host tujuan; header browser disaring daftar-putih dan `X-Forwarded-Prefix` **hanya** boleh datang dari control plane (bukan dari klien). **Jar cookie** (state login Adminer) hidup **di sesi control plane** dan dititipkan ke agent per request lewat header `X-Rames-Adminer-Jar` (base64 JSON) — agent tetap tanpa sesi/basis data user, dan header `X-Rames-Adminer-*` tidak pernah keluar ke browser.
- **Network & volume hanya bermakna dalam satu server**: `NetworkController` membandingkan `serverKeyOf()` app dengan server network; connect/delete container lintas server ditolak dengan pesan jelas (`assertContainerServer()`) — bukan "network tidak ditemukan".
- **Volume project per server**: daftar volume sebuah project dibaca lewat `DeployerInterface::getProjectVolumes()` — `AgentDeployer` memakai route agent `GET /volumes?project=` (filter label `com.docker.compose.project` dijalankan Engine **server itu**, jadi hasilnya sama dengan `LocalDeployer`; dipakai modal konfirmasi delete app di server agent), dan halaman `/backups` menggabungkan volume lokal dengan **volume backup server agent** (`AgentDeployer::backupVolumes()` → agent `GET /backups/volumes`, §5.32). **Per server (kini terlihat)**: `/volumes` (`VolumeController::collectAgentVolumes()`) membaca **seluruh** volume ber-label compose server agent lewat `AgentDeployer::backupVolumes()` (`GET /backups/volumes`) — bukan per project — sehingga volume **yatim** (project/app sudah dihapus) ikut tampil; `orphaned` diputuskan control plane dari `apps.json` server itu (bukan medan `orphaned` agent). Purge tetap **lokal-only** (GOTCHA no. 23).
- **Penjaga antar-fase**: op yang belum server-aware **ditolak eksplisit** (mis. `appArtifactDirOrFail()` untuk container-name/limits/external-network app agent), bukan dieksekusi di server lokal. **Env sudah server-aware** (§5.37): app agent disimpan sebagai metadata + job `apply_env` (control plane tidak menulis `database/env/*`), upload `.env` review-only, import `.env.example` ditolak dengan pesan akurat karena berkas itu hanya ada di checkout agent. **Port container juga server-aware** (§5.12b): app agent menyimpan metadata `host_ports` + job `apply_ports` (control plane tidak menulis override port app remote).

**Pengujian**: `tests/DatabaseAdminerServerProxyTest.php`, `tests/AgentAdminerControllerTest.php`, `tests/AdminerProxyForwardTest.php`, `tests/AdminerForwardContextTest.php`, `tests/AdminerHelperTest.php`, `tests/AdminerNetworkTtlTest.php`, `tests/CsrfExemptAdminerProxyTest.php`, `tests/NetworkServerScopeTest.php`, `tests/DbContainerVisibilityTest.php`, `tests/DatabaseIndexServerScopeTest.php`, `tests/AppPortsServerScopeTest.php`.

## 5.32 Data per Server (F4): Backup / Restore / Dump & UI

Op berat data (restic, helper container, dump logis) berjalan **di server yang memiliki volume itu**. Control plane hanya mengirim job & menyimpan riwayat.

| Peran | Kelas / CLI | Catatan |
|---|---|---|
| UI & otorisasi | `app/controller/backup/*` (`/backups`, `POST /backups/run\|restore\|db-dump`, `GET /api/backups/status\|snapshots`) | ability `backup` = **operator**, `restore` = **owner** (`BackupAccess` → `AppAccess`, penolakan **404**); volume yatim admin-only |
| Worker control plane | `cli/backup.php run\|restore\|db-dump … <serverId>` | volume lokal ⇒ jalur lama; `serverId` non-lokal ⇒ `BackupDispatcher` (hook uji `RAMES_BACKUP_DISPATCHER_CLASS`) |
| Router | `BackupDispatcher` | memilih job agent vs jalur lokal; menolak **sebelum efek samping** |
| Job agent | `POST /jobs` op `backup_run\|restore\|db_dump` (`AgentJobController::DATA_OPS`) → worker `cli/deploy.php` di server itu → `BackupJobRunner` | kredensial **server itu** (env-file 0600); riwayat **tidak** ditulis di agent |
| Registry | `BackupRegistry::scopeKey()` = `<server_id>::<volume>` (server lokal tetap nama volume) | dua server dengan volume bernama sama **tidak bertabrakan**; kolom turunan `server_id` disimpan **di dalam** entri JSON — **tanpa migrasi skema** |

- **Payload job data sangat sempit**: hanya `op`, `volume`, `snapshot`/`trigger`, `app_id`, `ref`, `actor_id`, `preserve_volumes`, `domain`, dan dokumen `app` (metadata tanpa kredensial). **Tidak ada** kredensial restic/S3/passphrase di payload, rekaman job (`runtime/agent-jobs/`), log, atau `argv` — kredensial tetap di `database/restic/*` + env server itu (`CredentialEnvFile` 0600).
- **Aman lintas server** (semua dicek di `BackupDispatcher`): server tak dikenal/`enabled:false` ⇒ ditolak; volume tidak ada / tidak terhubung app (yatim) ⇒ ditolak; app pemilik volume terdaftar di `server_id` **berbeda** ⇒ ditolak ("mencegah backup/restore di server yang salah"); dispatcher **tidak pernah** dijalankan untuk server lokal (kesalahan pemanggil).
- **`VolumeStateGuard` tetap berlaku di jalur agent**: strategi `snapshot` dengan policy `stop` memanggil `assertStopped()` (tidak ada container yang me-mount volume) sebelum `restic backup`, dan `start` dikembalikan di `finally` — aturan yang sama dengan jalur lokal karena `BackupJobRunner` memakai `VolumeBackupService` bawaan server itu.
- **Fail-fast 422, bukan setengah jalan (yang memang belum didukung)**: `restore-archived` untuk volume agent kini **didukung** — job tingkat server `restore_archived` di server itu (§5.34, payload `snapshot`+`target_name`, `VolumeArchiveRestore` + `VolumeStateGuard`); yang masih **422** adalah `GET /api/backups/archive/snapshots` & `GET /backups/archive/sql` (unduh `.sql` arsip) untuk `server_id` non-lokal — arsip & repo restic volume agent hidup di server itu, dibaca lewat `GET /api/backups/snapshots?volume=…&server_id=…` (→ `AgentDeployer::backupSnapshots()` → agent `GET /backups/snapshots`) atau di-dump dengan job `db_dump`, bukan dari repo control plane yang bisa punya volume bernama sama.
- **Kapabilitas sebelum spawn**: `BackupControllerBase::assertAgentSupports()` memeriksa `capabilities` server — server yang **melaporkan** capability **tanpa** op data ⇒ **422** tanpa spawn worker; server yang belum pernah melaporkan capability ⇒ operasi diteruskan (keputusan di agent: op tak dikenal ⇒ **501 `unsupported`**) — selaras `DeployWorkerLauncher::MODES` ≡ `AgentJobController::OPS` ≡ daftar mode `cli/deploy.php` (tak ada op "senyap").
- **UI F4**: `/monitor` merender kartu **per server** (§5.30); pemilih server di `/networks` tersedia untuk admin **atau** pemegang grant `server_select` (daftar disaring `ServerAccess::visibleServers()`; non-admin di luar jangkauan ⇒ 404 fail-closed, §5.31); `/database` merender **kolom Server** (badge `agent` + nama server untuk baris dari agent, kosong untuk baris lokal) dan tetap menyaring baris milik app yang boleh dilihat user; detail app merender **badge server** (`<span class="badge text-bg-info">Server: <nama></span>`, hanya untuk app server agent) dan tab Info menampilkan baris `Server` (`agent <nama>` vs `lokal`).
- **Visibilitas baris agent di `/backups`**: `GET /api/backups/status` menyegarkan baris volume server agent **best-effort dengan TTL** (`BackupStatusController::AGENT_ROWS_TTL` = 300 dtk, `agents_at` di cache) untuk server yang boleh dilihat user — jadi volume app agent terlihat & bisa di-backup/dijadwalkan tanpa menuntut admin menekan *Segarkan*. Poll dalam TTL, atau server yang gagal dihubungi (dicatat `touchAgentSync`), tidak menghubungi agent lagi. Penulisan cache jalur lokal (`VolumeBackupService::refreshCatalog()`/`writeCatalog()`) memakai `BackupCatalog::write($rows, keepCachedAgentRows: true)` sehingga baris agent **tidak terhapus** setiap run lokal; baris dari server yang sama di data live tetap menang. Baris agent juga membawa `last_run_at`/`last_ok`/`last_message` dari **status run terakhir server itu** (`BackupJobRunner::volumeRows()` → `VolumeBackupService::lastStatus()`), dan `BackupStatusController::status()` mengisi kolom yang masih kosong dari **registry sukses control plane** (`withRegistryFallback()`). Tanpa keduanya kolom **Backup terakhir** tampil "belum pernah" padahal snapshot sudah ada.
- **Mendarat setelah F4 (F4 lanjutan, §5.33–§5.35)**: **jadwal fan-out per server** — timer host tetap `cli/backup.php run` tanpa `serverId`, tetapi run itu kini memfans-out volume bertanda `scheduled` milik server agent sebagai job `backup_run` ke server pemiliknya (satu clock di control plane; `agent/install.sh` **tidak** memasang timer), dengan exit code per volume/server; **unduh `.sql` bertahap + retensi staging** (agent `GET /backups/dump` + `DumpStaging::prune()`, 3 knob config); **restore arsip volume server agent** (job `restore_archived`, `VolumeArchiveRestore` + `VolumeStateGuard`); **template pull per server** (`template_pull` di agent); **self-update agen + versi/kapabilitas** (`AgentVersionGate`, `POST /servers/{id}/agent-update`, status job di UI lewat `GET /servers/{id}/agent-update/status` — §5.33a, gerbang `control_plane_version` di sisi agen); **`Run` (one-shot) app agent** (agent `POST /terminal/run`, bukan lagi 501 — GOTCHA no. 13); **halaman `/volumes` & `/apps` sadar-server** (§5.35). **Sudah mendarat lebih dulu**: **metering & tagihan per server (F4b)** — §5.18 (ii).
- **Sisa yang masih terbuka (F4)**: **penghapusan/purge volume server agent** belum punya op/job di agent ⇒ `purge_orphans` tetap lokal-only + laporan eksplisit, dan baris agent `can_purge=false`; baris volume agent menampilkan `—` untuk driver/mountpoint/dibuat (ukuran volume agent kini diukur Engine server itu lewat `GET /system/volume-usage`, §5.35; kontrak `GET /backups/volumes` sendiri tidak menginspeksi volume per baris); **risiko higienitas sisa** — pesan galat yang ditulis worker (`cli/deploy.php` → `apps.error`/log deploy) dapat memuat `AgentError` mentah, `AgentTemplatePull::panel()['log_tail']` menampilkan log job apa adanya, dan `AppStopper` menulis galat stop agent ke log billing.

**Pengujian**: `tests/BackupServerScopeTest.php` (job agent, payload tanpa kredensial, registry ter-scope, fail-fast), `tests/AgentBackupOpsTest.php` (op-nya punya jalur eksekusi, guard filesystem, worker local-only), `tests/BackupControllerAgentTargetsTest.php` (routing worker + `server_id`, 422 kapabilitas, 404 tanpa efek samping), `tests/VolumeBackupCredentialHygieneTest.php`, `tests/VolumeRestoreCredentialHygieneTest.php`, `tests/ResticArgvTest.php`, `tests/MultiServerViewTest.php`.

## 5.33 Versi & Kapabilitas Agen (`AgentVersionGate`) + Perbarui Agen dari Dashboard

Satu kode, satu image, **dua peran runtime** (§3) — tetapi sebuah agen bisa tertinggal beberapa rilis. Gerbang versi/kapabilitas menolak ketidakcocokan **sebelum efek samping apa pun**, di kedua arah:

| Arah | Nilai | Penegak |
|---|---|---|
| Control plane terlalu tua untuk agen | `GET /version['min_control_plane_version']` disimpan di baris server (`min_control_plane_version`) | `AgentVersionGate::check($server,$op)` ⇒ `errors` (dipakai `ServerController::agentUpdate` ⇒ **400**) & `assertCompatible()` ⇒ `AgentError` `unsupported`; sisi **agen**: `assertControlPlaneCompatibleWithAgent($jobPayload['control_plane_version'])` ⇒ tolak (versi **kosong** pun ditolak) |
| Agen terlalu tua untuk control plane | `MIN_AGENT_VERSION` (`AgentVersionGate`) | `check()` ⇒ `errors`; UI menandai baris "tidak kompatibel" + tombol Perbarui agen **disabled** |
| Op tidak ada di `capabilities` agen | `capabilities` hasil Test connection (tersimpan di baris server; = `AgentJobController::OPS` = `DeployWorkerLauncher::MODES`) | `supports()`/`check($server,$op)` ⇒ `errors`; **capabilities diutamakan atas string versi**; capabilities **kosong** = "belum diuji" ⇒ hanya `warnings` (keputusan akhir di agen, `POST /jobs` ⇒ **501 `unsupported`**) |

- **Satu angka versi**: `AgentVersionGate::CODEBASE_VERSION` (kini `0.1.0`) — dirujuk `AgentController::VERSION`/`MIN_CONTROL_PLANE_VERSION` dan dikirim control plane sebagai `control_plane_version` di payload job `self_update` (`ServerController::agentUpdate`). Jangan menyalin angkanya ke tempat lain.
- **Perbarui agen dari dashboard**: `POST /servers/{id}/agent-update` (admin-only ⇒ non-admin **404**; JSON) → `AgentVersionGate::check()` **dulu** (tidak kompatibel ⇒ 400, tanpa job) → job tingkat server `self_update` target `agent` di server itu (payload `update_mode` + `control_plane_version`, lihat §5.34); balasannya **hanya `job_id`** (job berjalan asinkron di agen). Server lokal ditolak 400 (dashboard diperbarui lewat Config → tab Update). UI `/servers`: kolom **Versi & kompatibilitas** (badge `kompatibel`/`tidak kompatibel`/`belum diketahui`) + tombol **Perbarui agen** per baris (`public/js/server.js`, dinonaktifkan bila tidak kompatibel); setelah `job_id` diterima, baris itu **memantau status job** lewat `GET /servers/{id}/agent-update/status` (§5.33a) — bukan sekadar menampilkan id.
- Pesan galat gerbang **tidak pernah** memuat token/`base_url` (hanya nama + id server, `AgentVersionGate::label()`).
- **Endpoint non-job tidak ikut `capabilities`**: `capabilities` = op job (`AgentJobController::OPS` = `DeployWorkerLauncher::MODES`); `POST /nginx/check` & `POST /apps/check` tidak dilaporkan di sana, jadi ketiadaannya pada agent lama dideteksi murni dari **HTTP 404** (preflight create app ⇒ `AgentError::NOT_FOUND` **dilewati**, §5.22; GOTCHA §8 no. 36). Jangan menambahkannya ke `capabilities` tanpa mengubah deteksi itu.

**Pengujian**: `tests/AgentVersionGateTest.php` (kapabilitas vs versi, dua arah, pesan tanpa kredensial, tidak ada op "senyap"), `tests/ServerControllerTest.php`, `tests/ServerViewTest.php`, `tests/CliDeployServerOpsTest.php` (gerbang sisi agen di worker), `tests/MultiServerViewTest.php` (badge/tombol di `/servers`). Pengujian endpoint status & polling UI ada di §5.33a.

## 5.33a Status Job Update Agen di UI `/servers` (Polling)

`self_update` berjalan **di agen** (asinkron) dan `POST /servers/{id}/agent-update` hanya menjawab `job_id`; kegagalan nyata — mis. `UpdateService::preflight()` menolak repo agen yang kotor (`Repo punya perubahan yang belum di-commit (N berkas): …`) — hanya tercatat di `runtime/logs/deploy/agent.log` **server agen**. Sebelum §5.33a UI berhenti di "Update agen dimulai. Job <id>." sehingga user melihat "tidak ada respon". Endpoint status meneruskan rekaman job + potongan log agen ke UI (route **dashboard-only**; tidak ada di mode agent).

| Item | Nilai |
|---|---|
| Route | `GET /servers/{id}/agent-update/status?job=<jobId>[&offset=<int>]` (`config/route.php` → `ServerController::agentUpdateStatus()`) |
| Otorisasi | admin-only lewat `guard()` (`ServerAccess::requireManageServers()`); non-admin / server tak dikenal ⇒ **404** |
| **400 — input** | `job` kosong atau tidak sah (`AgentDeployer::isValidJobId()`, dievaluasi **sebelum** panggilan jaringan), baris `local`, atau `kind` server tak dikenal ⇒ `{code:400,msg}` (tanpa `reason`); pesan disanitasi `AgentError::sanitizeForServer()` (tanpa token/`base_url`) |
| **400 — deterministik** | `AgentError` **non-transien** dari agen: `invalid_config` (token/PEM/`base_url` kosong — gagal **sebelum** jaringan), `unauthorized`, `tls_failed`, `unsupported`, `bad_response` ⇒ `{code:400,msg,reason}`. Tidak akan sembuh sendiri, jadi UI **berhenti** — jangan disamarkan sebagai "restart" |
| `offset` | non-numerik/array ⇒ 0; negatif di-clamp 0 |
| **200** | `{code:0,data:{job_id,status,stage,message,error,finished_at,log,offset,reason?}}`; `reason` hanya ada pada `status=unreachable` |
| `status` | `pending\|running\|done\|error\|unreachable`; rekaman tanpa `status` ⇒ `pending` |
| `error` | hanya terisi saat `status=error` — `AgentDeployer::serverJobFailure()` → `jobError()` (label server + pesan agen, sudah disanitasi) |
| `log` / `offset` | potongan baris **lengkap** sejak `offset` + `offset` lanjutan; baris terakhir yang belum selesai dibaca ulang pada polling berikutnya (pola `drainLog()`), jadi tidak ada baris hilang/terduplikasi |
| **200 `unreachable`** | **hanya** galat transien: `unreachable` (transport), `server_error` (HTTP 5xx agen), `not_found` (rekaman job hilang, mis. agen di-recreate). `data.reason` = alasan mentah (bukan rahasia); `offset` dikembalikan apa adanya (tidak ada log yang dikonsumsi) — **bukan** 4xx, polling UI lanjut |

- **Satu pembacaan per request, tanpa state**: `AgentDeployer::serverJobProgress()` menormalkan `trim($jobId)` **sekali di awal** (lalu `isValidJobId()`) sebelum `jobRecord()`/`jobLog()` — `AgentClient` menolak id ber-spasi; di dalamnya dua panggilan HTTP ke agen (`GET /jobs/{id}` + `GET /jobs/{id}/log?offset=`). Controller tidak melakukan loop/tidur, tidak menyimpan hasil terakhir, dan tidak memakai properti state. Pengulangan adalah urusan browser (`public/js/server.js`).
- **Klasifikasi transien satu sumber**: `Remote\AgentJobRunner::JOB_POLL_TRANSIENT_REASONS` (konstanta privat) + `AgentDeployer::isTransientJobPollError()` (delegasi) menentukan 200 `unreachable` vs 400 deterministik. `data.reason`/`reason` hanya untuk diagnosis UI (bukan rahasia) — **jangan menyalin daftar reason** ke controller, JS, atau dokumen lain; rujuk konstanta/metode itu. **Sengaja berbeda** dari `TRANSIENT_REASONS` (loop tunggu job sinkron): `not_found` transien **hanya** di pemantauan status job dashboard, sedangkan pada loop sinkron `not_found` tetap permanen — jangan menyatukan kedua daftar tanpa meninjau kedua pemakaian.
- **`data.reason` hanya ada pada 200 `unreachable`** (bukan pada 200 status normal, bukan pada 400 input salah); 400 deterministik mengirim `reason` di level atas body.
- **GOTCHA — repo agen kotor ⇒ `self_update` ditolak preflight dan kegagalannya dulu tak terlihat di dashboard.** **Gejala**: tombol **⟳ Perbarui agen** hanya menampilkan "Update agen dimulai. Job <id>." lalu diam (user menyimpulkan "tidak ada respon"), padahal job langsung `error` dengan pesan preflight di log agen. **Sebab**: preflight (`UpdateService::preflight()`) dievaluasi **di server agen**, dan control plane hanya memegang `job_id`; tanpa endpoint status, satu-satunya bukti ada di `runtime/logs/deploy/agent.log` server itu. **Penangkal**: UI **wajib** memantau `GET …/agent-update/status` sampai terminal dan menampilkan `error`/`message` dari rekaman job; jangan menyimpulkan sukses/gagal dari ada-tidaknya balasan `POST`.
- **GOTCHA — `self_update` me-recreate container agen ⇒ polling akan `unreachable` sesaat; bedakan dari galat deterministik.** **Gejala**: beberapa detik setelah update dimulai, respons 200 `status=unreachable` (UI ⏳) — mudah disalahartikan "update gagal". **Sebab**: update menjalankan `docker compose up -d --build --force-recreate` pada project agen; koneksi TLS putus selama container dibuat ulang dan rekaman job baru terbaca setelah agen hidup lagi. **Penangkal**: `agentUpdateStatus()` menjawab **200 `unreachable`** (bukan 4xx) **hanya** untuk galat transien (`isTransientJobPollError()`); UI tetap polling dengan `offset` yang sama dan memakai `data.reason` — `not_found` langsung memakai pesan tegas ("job hilang, kemungkinan agen sudah di-recreate") sejak tick pertama, transien lain memakai pesan pendek sampai tick ke-10 (~20 detik) lalu ajakan Test connection. **DILARANG** menelan galat deterministik (`invalid_config`/`unauthorized`/`tls_failed`/`unsupported`/`bad_response`) sebagai "sedang restart" — itu **400 + `reason`** dan polling harus berhenti. Batas akhir tetap 90 percobaan / 5 kegagalan jaringan.
- **WAJIB — endpoint status DILARANG menambahkan cek `AgentVersionGate` atau cache/latch status.** Gerbang kompatibilitas sudah dievaluasi `POST /servers/{id}/agent-update` sebelum job (dan di sisi agen); endpoint ini hanya membaca rekaman job. Menambah gerbang di sini akan menolak agen yang baru saja di-update membaca statusnya sendiri, sedangkan cache/latch akan menahan status basi melewati recreate container.
- **Batas UI (`public/js/server.js`, cache-buster `server.js?v=5`)**: polling tiap **2 detik** dengan `setTimeout` (bukan `setInterval`), maksimum **90 percobaan** (±3 menit ⇒ pesan ⏱), toleransi **5 kegagalan jaringan** berturut-turut (⇒ pesan ⚠), berhenti pada `done`/`error`/**400**/404 (termasuk 400 deterministik + `reason`); `unreachable` **tidak** menghentikan polling. Tab tersembunyi (`document.hidden`) melewati tick **tanpa** dihitung dan dilanjutkan pada `visibilitychange`; timer dibersihkan pada `pagehide`/`beforeunload`. Hanya **8 baris log terakhir** yang dipertahankan dan ditulis ke atribut `title`; semua teks lewat `textContent` (tanpa `innerHTML`), pesan galat dipotong ≤300 karakter. State polling ada di memori halaman — reload membuang pemantauan (job tetap berjalan di agen), dan `done` hanya berarti job selesai ⇒ verifikasi versi baru tetap lewat Test connection.

**Pengujian**: `tests/ServerAgentUpdateStatusTest.php` (404 non-admin/tanpa panggilan agen; 400 input tanpa jaringan; **400 deterministik + `reason`** untuk `invalid_config` token kosong/PEM hilang, `unauthorized`, `tls_failed`, `bad_response`, `unsupported`, dan `kind` tak dikenal; 200 `unreachable` untuk transport/5xx/`not_found` beserta `reason`; sanitasi `stage`/`message`; `offset` negatif/non-numerik; fallback `pending`), `tests/ServerJsPollingTest.php` (**perilaku** `public/js/server.js` dijalankan di Node dengan stub DOM/fetch/timer — 9 skenario: POST sukses, `running`→`done`, `error` dipotong ≤300 & anti-HTML, 400/404 berhenti, `unreachable` lanjut >10 tick, `not_found`, 5 kegagalan jaringan, batas 90, higienitas timer `pagehide`/`hidden`. **Skip otomatis bila binary `node` tidak tersedia** ⇒ di CI tanpa Node perlindungan regresi JS **hilang tanpa menggagalkan build**; image CI harus menyediakan `node`/`nodejs`), `tests/NginxServerViewTest.php` (kontrak statis JS: endpoint, interval/batas, `reason`, tanpa `innerHTML`, cache-buster).

## 5.34 Op Tingkat Server di Agen, Jadwal Fan-out, Retensi Staging & Unduh Bertahap

**Op tingkat server** = mode `cli/deploy.php` yang **tidak terikat satu app** (`DeployWorkerLauncher::SERVER_OPS` = {`template_pull`, `self_update`, `restore_archived`} + empat op domain parkir `parked_nginx_write|parked_nginx_remove|parked_ssl_issue|parked_ssl_revoke` (fase 5c, dibahas terpisah di §5.52), semuanya anggota `MODES` ⇒ otomatis ikut `AgentJobController::OPS` & `capabilities`). Karena tanpa app, slot `argv[1]` berisi **target** (slug template / `agent` / nama volume arsip / id entri `pd_`+12 hex) dan blok ini berjalan **sebelum** pemuatan app di store:

| Op | Target | Yang dijalankan **di server itu** |
|---|---|---|
| `template_pull` | slug template | `TemplatePullService::preflight()` (slug dikenal, template valid, ada image, tidak ada run berjalan) lalu worker `cli/pull.php` **sinkron** (`TemplateCatalog` + `docker pull` per image) ⇒ image masuk daemon **server itu**; preflight gagal ⇒ job 400 tanpa `docker pull` |
| `self_update` | `agent` (tetap) | `UpdateService` (helper container **di luar** compose project server itu) dengan mode dari payload (`update`\|`rollback`); hanya berlaku di `RAMES_MODE=agent` (mode dashboard ⇒ tolak: dashboard diperbarui lewat Config → tab Update); prasyarat `preflight()` gagal ⇒ fail-closed tanpa start (kegagalannya dibaca UI lewat `GET …/agent-update/status`, §5.33a — karena rekaman job + log ada di agen); gerbang versi sisi agen (§5.33) diperiksa lebih dulu |
| `restore_archived` | nama volume **arsip** | `VolumeArchiveRestore` (`docker volume create` → `restic restore` → hapus volume target bila gagal) dengan `VolumeStateGuard` tetap ditegakkan; payload wajib `snapshot` + `target_name` (keduanya divalidasi library yang sama dengan jalur lokal) |
| `parked_*` (4 op) | id entri domain parkir `pd_`+12 hex | `ParkedNginxOps` di server itu (vhost `_parked_{id}.conf` + konten + certbot + reload). Payload metadata entri tanpa path/kredensial, divalidasi `ParkedJobPayload`; **bukan** app, tanpa artefak. Tabel op/payload lengkap: §5.52 |

**Route agent baru** (mode `agent` saja, `config/route.php`): `GET /backups/dump?volume&offset&limit` (potongan berkas `.sql` staging **server itu** + header `X-Rames-File`/`X-Rames-Offset`/`X-Rames-Size`/`X-Rames-Eof`; `limit` dipagari `DumpStaging::MAX_READ_BYTES`; belum ada dump ⇒ **404**, bukan 500) dan varian `?stream=1` (berkas penuh via `response()->download()` streaming + `X-Rames-Stream: file`, `X-Rames-File`, `X-Rames-Size`, `X-Rames-Eof: true` — dipakai control plane agar tidak menahan dump di memori), `POST /terminal/run` (perintah **satu-kali** lewat `DockerExec::runCommand()` yang sama dengan jalur lokal — bukan sesi terminal, jadi tidak ada sesi/FIFO tertinggal). Route dashboard: `GET /backups/dump/sql?volume&server_id` (ability `backup` = operator; `server_id` **satu pintu** `BackupControllerBase::findTarget()` — volume server agent dialirkan streaming dari server itu lewat `AgentBackupOps::downloadDumpStream()` + `Timer`/`Chunk` chunked ke browser tanpa buffer penuh, volume lokal via `response()->download()` dari staging host ini; ukuran > plafon ⇒ **422** sebelum streaming; agen lama tanpa header streaming ⇒ 502 pesan perbarui agen; `Content-Disposition` attachment).

**Jadwal backup fan-out per server — satu clock di control plane.** Timer host (`host/systemd/volume-backup.timer`) tetap menjalankan `cli/backup.php run` **tanpa** `serverId`; yang berubah adalah artinya: run tanpa daftar volume memanggil `BackupSelection::scheduledByServer()` sehingga volume **server lokal** dijalankan `VolumeBackupService` di host itu, sedangkan volume **server agent** dikirim sebagai job `backup_run` (trigger `schedule`) ke server pemiliknya lewat `BackupDispatcher`. `agent/install.sh` **tidak** memasang timer apa pun (sengaja: satu clock, satu tempat melihat hasil). **Exit code `cli/backup.php run` = hasil nyata per volume/server**: sukses job agent ⇒ **0** walau Engine host lokal tidak terbaca (cron jangan menandai backup agent gagal), dan sebaliknya kegagalan agent ⇒ non-nol walau jalur lokal sukses.

**Retensi staging dump (3 knob)** — berlaku di sisi mana pun yang menjalankan dump (host maupun agent), dipanggil `BackupJobRunner::dbDump()` dan `VolumeBackupWorker::backupDump()` setelah dump sukses (`DumpStaging::pruneFromConfig()` → `prune()`): `VOLUME_BACKUP_DUMP_KEEP` (`volume_backup_dump_keep`, default 5 = jumlah dump terbaru per project), `VOLUME_BACKUP_DUMP_MAX_AGE_DAYS` (`volume_backup_dump_max_age_days`, default 7), `VOLUME_BACKUP_DUMP_DOWNLOAD_MAX_BYTES` (`volume_backup_dump_download_max_bytes`, default 128 MiB = plafon satu unduhan `.sql`). `prune()` tidak pernah menghapus berkas di luar root staging.

**Pengujian**: `tests/AgentServerOpsTest.php`, `tests/AgentVersionGateTest.php`, `tests/CliDeployServerOpsTest.php` (subproses: op server dieksekusi di agent, gerbang versi, seam `RAMES_SELF_UPDATE_CLASS`/`RAMES_BACKUP_ARCHIVE_RESTORE_CLASS`), `tests/AgentArchiveRestoreTest.php`, `tests/AgentBackupScheduleFanoutTest.php` (fan-out + exit code per server), `tests/AgentDumpDownloadTest.php` (potongan + header, 404 tanpa dump), `tests/AgentTerminalRunTest.php`, `tests/DeployWorkerLauncherTest.php` (paritas `MODES` ≡ `cli/deploy.php`), `tests/VolumeStateGuardDumpabilityTest.php`.

## 5.35 Halaman `/volumes` & `/apps` Sadar-Server

- **`/apps`**: kolom **Server** (nama server agent tanpa badge `agent`; `lokal (legacy)` untuk host ini) + filter `?server=<id>` — pilihan filter diambil dari `ServerAccess::visibleServers()` sehingga **non-admin tidak pernah melihat/memilih server di luar jangkauannya** (server yang menaungi app terlihat + server grant `server_select`; tanpa keduanya: tanpa pemilih server sama sekali); tab (scope mine/all) mempertahankan filter. Ditambah **filter query-string `?name=`/`?domain=`/`?owner=`** (SPECS §8e) lewat `AppFilter`: digabung **AND** dengan `scope`/`server` (filter diterapkan sebelum hitung tab ⇒ `counts` ikut menyempit), `?owner=` **hanya dihormati untuk admin** (non-admin diabaikan total), id owner di luar `user_names()` diabaikan; tautan tab mempertahankan filter, tombol **Reset** membuang filter sambil menyisakan `scope`/`server`.
  - **Toolbar filter = satu form GET.** Seluruh kontrol (Server/Nama/Domain/Owner + hidden `scope`) berada dalam **satu** `<form class="card" method="get" action="/apps" aria-label="Filter daftar app">` di bawah tab scope — bukan dua form berdampingan; satu tombol **Terapkan**. Berbasis query string (GET, **tanpa CSRF** — bukan POST) sehingga berfungsi penuh tanpa JS & URL tetap bisa dibagikan; aksi utama **`+ Create App`** tetap di `page-head` (di luar form).
  - **Lebar kolom adaptif.** Jumlah field yang benar-benar dirender (`$__filterFieldCount` di `app/view/app/index.php` = ada pilihan Server?1:0 **+2** (Nama+Domain) **+** admin?1:0 (Owner)) memilih `$__filterCol`: 2 field ⇒ `col-6 col-md-6 col-xl-4`, 3 ⇒ `col-6 col-md-4 col-xl-3`, 4 ⇒ `col-6 col-md-3 col-xl-2` — pada `md` tiap kombinasi mengisi **12/12** kolom (tanpa celah kanan) dan pada `xl` menyisakan ruang sehingga grup tombol (`col-12 col-xl-auto ms-xl-auto`) muat **sebaris**.
  - **WAJIB — non-admin tetap membawa `?server=`.** Non-admin **tanpa grant** tidak pernah mendapat pemilih server (`$serverOptions === []`), tetapi `?server=<id>` bisa datang dari tautan/bookmark yang dibagikan admin. Karena semua kontrol kini satu form, nilai itu **wajib** dibawa lewat **input tersembunyi kondisional** `name="server"` (`$__serverFilter !== '' && $__serverOptions === []`); tanpa itu menekan **Terapkan** membuang filter server padahal tautan tab tetap mempertahankannya (tidak konsisten). Param `server` **DILARANG** terkirim dua kali (select + hidden) — itulah sebabnya input tersembunyi **kondisional** (hanya saat select tidak dirender). Tombol **Reset** muncul hanya bila ada filter aktif **atau** `?server=` terisi, dan menyisakan `scope`+`server` (`$__resetUrl`).
- **`/volumes`**: baris datang dari **setiap server yang boleh dilihat user** (lokal dari Engine host ini, agent dari `AgentDeployer::backupVolumes()` server itu — daftar **per server**, bukan per project, sehingga volume **yatim** ikut terlihat), kolom **Server** menandai asalnya. **Penyaringan satu pintu**: `VolumeController::collectRows()` menyaring per project yang boleh dilihat user — non-admin: server agent tanpa satu pun app terlihat **tidak dihubungi sama sekali** (fail-closed, bukan "semua lalu disaring"); **admin selalu menghubungi setiap server agent** (server yang seluruh app-nya sudah dihapus justru satu-satunya tempat volume yatim berada). `orphaned` diputuskan control plane dari `apps.json` server itu. Server tak terjangkau ⇒ **satu pesan per server** (`serverErrors`, diredaksi `AgentError::sanitizeForServer()`) dan halaman **tetap tampil**. Agent lama tanpa `GET /backups/volumes` (404/`unsupported`) memakai **jalur mundur** per project (`GET /volumes?project=`) — volume app tetap tampil, yatim tidak.
- **Purge volume fail-fast**: `POST /volumes/purge` admin-only. Volume milik **server agent** ditolak **sebelum efek samping apa pun** (`agentVolumeOwners` dipetakan lebih dulu) sehingga tidak ada volume lokal yang terhapus karena salah atribusi server; `purge_orphans=1` menyasar **hanya** Engine host ini dan melaporkan yatim server agent secara eksplisit (penghapusan volume agent belum punya op/job di agent). Baris agent selalu `can_purge=false`; satu-satunya cara membersihkannya adalah di server itu sendiri sampai op `volume_rm` tersedia.
- **Baris agent**: driver/mountpoint/dibuat tetap `—` (kontrak `GET /backups/volumes` melaporkan `{name, project, app_id, orphaned}` — tidak ada inspeksi volume per baris). **Ukuran tidak lagi `—`**: `GET /api/volumes/usage` mengukur baris lokal di Engine host ini dan baris agent di **Engine server itu** (`AgentDeployer::volumeUsage()` → `GET /system/volume-usage`; baris `{name, project, size, ref_count, size_human}`; ukuran tak terbaca = `size:-1`/`N/A`, tidak dijumlahkan). Peta per server (`data.servers[serverId]`) mencegah nama volume sama di dua server bertabrakan; hanya nama milik project yang boleh diakses user yang dikirim, dan volume DB dashboard/agent (`rames.role`) dikecualikan di sisi agent. Jangan mengambil ukuran agent dari Engine host ini.

**Pengujian**: `tests/VolumeServerScopeTest.php` (penyaringan kepemilikan, server offline tidak menggagalkan halaman, purge fail-fast), `tests/AppListServerScopeTest.php`, `tests/AppControllerServerScopeTest.php`, `tests/VolumeAppServerViewTest.php` (termasuk kontrak toolbar `/apps`: `testAppsPageKeepsEveryFilterInOneToolbarForm` — satu `<form>`, satu submit, keempat kontrol di dalam form, `+ Create App` di luar form, badge + Reset; `testAppsPageHidesResetWhenNoFilterIsActive`; `testAppsPageMemberKeepsServerFilterThroughSubmit` — non-admin tanpa `id="server-filter"`, ada `name="server" value="…"`, param server **tidak ganda**, tab mempertahankan filter), `tests/MultiServerViewTest.php`, `tests/AppListFilterTest.php` (filter `name`/`domain`/`owner` menyempitkan baris & `counts`, AND dengan scope/server, `owner` admin-only & id asing diabaikan), `tests/AppFilterTest.php` (unit murni `AppFilter`).

## 5.35a Pemeliharaan Docker Host (Pool Alamat & Network Yatim)

Panel **Pemeliharaan Docker host** di halaman **edit** server `/servers/{id}` (§4.1 `ServerController`) menangani gejala `all predefined address pools have been fully subnetted` (SPECS §8l): setiap app memakai satu network compose, sedangkan pool alamat bawaan Docker hanya **32 network** (`172.16.0.0/12` size 16 ⇒ 16 network + `192.168.0.0/16` size 20 ⇒ 16 network; `172.17.0.0/16` dipakai bridge default `docker0` sehingga tidak tersedia). Panel hanya dirender saat edit (butuh id server) dan berlaku untuk server lokal maupun `kind=agent` — markup placeholder di `app/view/server/form.php`, perilaku di `public/js/server.js` (`initDockerHostPanel()`, tanpa `innerHTML`).

**Pengukuran efektif vs target.** `DockerHostMaintenance::report()` mengukur pool **efektif**: isi `default-address-pools` `daemon.json` bila ada (`report().pool.source = "daemon"`), selain itu `engineDefaultPools()`/`ENGINE_DEFAULT_POOLS` (`source = "engine"`, kapasitas 32). Pool **target** = `defaultPools()` (`10.64.0.0/10` size 24, 16384 subnet) — nilai bawaan config `docker_pool_base`/`docker_pool_size` yang ditulis `expand()`/`mergeDaemon()`; di `report()` pool target **hanya** dipakai sebagai batas pembanding warning tumpang tindih, **tidak** dipakai mengukur. Host yang belum disetel menampilkan `used / 32` dan `habis` saat penuh. `pool.source` hanya ada di JSON laporan (debug); panel merender `used / capacity` dari pool efektif, tidak membaca `source`. Warning yang terikat: `daemon.json belum menyetel default-address-pools; Docker memakai pool bawaan (32 network).` (saat `source=engine`; bila `daemon.json` tidak ada ia berdampingan dengan warning `tidak ditemukan`, tetapi bila `daemon.json` ada dan tidak valid warning ini ditekan dan hanya `tidak valid` yang muncul), dan warning tumpang tindih yang **hanya** membandingkan subnet network terhadap pool target (`defaultPools()`) — bukan pool efektif — agar network `172.x`/`192.168.x` di pool bawaan tidak memicu peringatan palsu.

| Control plane (route) | Agent (route) | Kelas / metode |
|---|---|---|
| `GET /servers/{id}/docker-host` (`{server_id,is_agent,report,status,pool_default}`) | `GET /system/docker-host` (`{report,status}` — satu panggilan) | `DockerHostService::report()` |
| `GET /servers/{id}/docker-host/status` | `GET /system/docker-host/status` | `DockerHostService::status()` |
| `POST /servers/{id}/docker-host/prune` (`names[]` / string koma, ≤200) | `POST /system/docker-host/prune` (`{names:[…]}`) | `DockerHostService::prune()` |
| `POST /servers/{id}/docker-host/pool` (`confirm=RESTART`) | `POST /system/docker-host/pool` (`{confirm:"RESTART"}`) | `DockerHostService::expand()` |

**Alur aksi "perbesar pool & restart Docker"** (UI → endpoint → service → runner → helper → `systemd-run` → status):

1. **UI** (`initDockerHostPanel()`): tombol meminta konfirmasi dua langkah (`confirm()`, lalu `prompt()` yang wajib **persis** `RESTART`), lalu `POST /servers/{id}/docker-host/pool` form-urlencoded `confirm=RESTART` + `_token` (CSRF di body, GOTCHA no. 3).
2. **Controller**: `guard()` → `ServerAccess::requireManageServers()` (non-admin **404**, tanpa efek samping) → `dockerHostService($server)` → `DockerHostService::expand()`. Server tak dikenal ⇒ 404 JSON. Pool **tidak** dibaca dari body; `pool_default` di respons laporan berasal dari config control plane, sedangkan helper server agent memakai config **milik server itu** (bila keduanya berbeda, angka target di UI control plane bisa berbeda dari pool yang benar-benar dipasang).
3. **Service**: `isAgent()` (`ServerResolver::isLocal()`) memilih runner lokal (`DockerHostRunner`) atau `AgentClient::post('/system/docker-host/pool')`; hasil dinormalisasi gagal-aman dan pesan disanitasi `AgentError::sanitizeForServer()`.
4. **Runner fail-fast**: status `running` non-stale ditolak (anti double-run) → `daemon.json` tak terbaca ditolak, `daemon.json` rusak ditolak → preflight helper read-only `test -x /host/usr/bin/systemd-run || test -x /host/bin/systemd-run` (gagal ⇒ pesan "perbesar pool manual", **tanpa** menulis apa pun) → nilai `deploy.docker_pool_base`/`docker_pool_size` divalidasi `DockerHostMaintenance::assertPool()` → `mergeDaemon()` (kunci lain dipertahankan) → `flock <statusDir>/pool.lock` `LOCK_NB`.
5. **Helper privileged**: `docker run --rm --network host -v /:/host:rw <image> sh -c '<WRITE_SCRIPT>' sh <payload> <status> <backup> <timeout> <target> <unit>` — semua nilai **argv posisional**, skrip statis. Backup `daemon.json` (`daemon.json.backup`, atau penanda `.backup.absent` bila semula tidak ada) → tulis `daemon.json` → `chroot /host … dockerd --validate` (gagal ⇒ pulihkan + exit 3, unit tidak dijadwalkan).
6. **`systemd-run` di host**: `chroot /host /bin/systemd-run --no-block --unit=rames-docker-pool-<opid> /bin/sh <payload>/restart.sh …` ⇒ request dashboard **tidak** menunggu restart; unit menjalankan `systemctl restart docker`, menunggu `docker info` (≤ `deploy.docker_host_restart_timeout`, dicoba tiap 2 dtk), menulis status **atomik** (`tmp` + `mv`) ke `runtime/docker-host/local.json`.
7. **Status**: sukses `ok`; gagal/timeout ⇒ backup dipulihkan, Docker direstart lagi, status `failed` + `restored`. UI memantau `GET …/status` tiap ±3 dtk selama `running`; agent yang putus saat restart dijawab **200 `state=unreachable`** sehingga polling berlanjut, dan status `failed` yang sah diteruskan beserta `error`-nya.

**Aksi "bersihkan network yatim"** (`prune`): tanpa restart. `ServerController::dockerHostPruneNames()` menerima array atau string dipisah koma, maks 200, pola `^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$`; runner hanya menghapus nama yang ada di irisan `report()['prunable']` **dan** punya id di snapshot yang sama (0 container + label `com.docker.compose.network` + bukan `bridge|host|none` + bukan external app). Engine tak terjangkau ⇒ `ok=false`, tidak ada yang dihapus; nama di luar irisan ⇒ `skipped`. Network dibuat ulang saat app di-Deploy Ulang.

**Invarian**: satu operasi pool per host (`flock` + tolak status `running`), status `running` >1 jam = `stale` (helper mati), `daemon.json` tak terbaca **tidak** pernah ditimpa, dan host tanpa `systemd-run` tetap bisa prune tetapi **tidak** bisa expand.

**Pengujian**: `tests/DockerHostMaintenanceTest.php` (validasi pool, kapasitas/pemakaian, klasifikasi prunable, merge/validate daemon), `tests/DockerHostRunnerTest.php` (argv posisional tanpa JSON mentah, preflight `systemd-run`, lock, status stale, sanitasi teks status), `tests/DockerHostServiceTest.php` (lokal vs agent, envelope, gagal-aman, sanitasi), `tests/ServerDockerHostControllerTest.php` (404 non-admin, CSRF/konfirmasi persis, validasi `names`, `unreachable` vs `failed`), `tests/ServerDockerHostViewTest.php` (panel edit lokal/agent, tanpa panel saat create/tanpa id, endpoint di JS), `tests/AgentModeTest.php` (jumlah route dashboard/agent).

## 5.47 Adopsi Server Lama (`adopt`) & Claim App (relokasi fase 3)

Fase 1–2 relokasi (§5.15a/§5.15b) menyelamatkan **state** dashboard ke server baru. Fase 3 menutup sisa yang tidak bisa dilakukan restore: server lama (A) masih **menjalankan** container app yang dulu dikelola dashboard, sedangkan record app-nya kini hidup di server **C**. Fase 3 tidak memindahkan apa pun — ia hanya membuat record di C dan proyeksi di A menunjuk ke keadaan yang **sudah ada**. Kebutuhan & batasan: SPECS §7.14 + §8m.14; runbook: [DETAILS.md](../../DETAILS.md#jadikan-server-lama-a-agent-lalu-claim-app-nya).

Tiga komponen, satu arah:

| Komponen | Peran |
|---|---|
| `GET /inventory/apps` (`AgentInventoryController` → `AgentInventory`) | agent-only; read-only daftar project compose **server itu** dari `ComposeDiscovery`. Bentuk `{code:0,data:{projects:[{project,working_dir,config_files,containers,state}],truncated}}`, plafon 200 project; project Rames (`ComposeDiscovery::EXCLUDED_PROJECTS`) tidak pernah muncul; gagal Engine ⇒ **502** `reason:'engine_failed'`. `working_dir`/`config_files` = path host ⇒ endpoint admin/CLI, bukan UI |
| `ClaimService` (`cli/relocate.php claim`) | control plane: preflight server & app, set `server_id`, kirim job `adopt`, tarik state, putuskan sukses/gagal/revert |
| `AgentAdoption` (op job `adopt`, `cli/deploy.php`) | agent: tulis proyeksi + managed env + (bila ada) deploy key, lalu **amati** Engine; tanpa deploy |

```mermaid
sequenceDiagram
    participant Op as Operator (CLI di C)
    participant C as Control plane (C)
    participant A as Agent (A)
    Op->>C: claim --server=idA [--app=id] [--dry-run]
    C->>C: preflight server (kind=agent, enabled, base_url) + capability adopt dari registry
    C->>C: set server_id = idA (nilai lama dicatat)
    C->>A: POST /jobs {op: adopt, app: dokumen penuh, artifacts: ssh_key bila ada}
    A->>A: proyeksi app (upsert) + managed env (env di payload) + deploy key
    A->>A: observasi Engine project apps.name → containers[] + host_ports
    A-->>C: job done (+ message)
    C->>A: GET /apps/{id} (1 percobaan + 1 tarik ulang)
    A-->>C: state (status/containers/deploy_history/ssl*)
    C->>C: terapkan state + host_ports (hanya bila kosong)
    Note over C: gagal job ⇒ server_id direvert, app failed
    Note over C: job ok tapi pull gagal ⇒ server_id tetap, status=unknown / stage=claimed
```

**Non-destruktif (mengikat).** Op `adopt` **tidak** clone repo, **tidak** `docker compose up/build/down`, **tidak** menghapus direktori/volume, dan **tidak** menulis vhost Nginx — artefak hidup di server A dibiarkan apa adanya (`AgentJobController` melewati `dropStaleDir()`/`materialize()`, hanya `materializeSecrets()` untuk deploy key). Container lama tetap berjalan **di A**; volume & data tidak ikut ke mana pun. Konsekuensi operasional: app hasil claim tetap `running` hanya selama container itu hidup; operasi berikutnya (deploy ulang, stop, SSL) dieksekusi agent A lewat job biasa.

**Dua jalur kegagalan `ClaimService::claimOne()`** — jangan diseragamkan:

| Kejadian | `server_id` | Record | Ringkasan |
|---|---|---|---|
| Job `adopt` **gagal** (tidak ada tulis sah di A) | **direvert** ke nilai lama | `failed` dengan pesan (≤500 karakter, tanpa newline) | `failed[{app,name,error}]` |
| Job `adopt` **sukses**, penarikan `GET /apps/{id}` gagal (timeout/5xx/404, 1 retry) | **dipertahankan** | `status='unknown'`, `stage='claimed'`, `message` = warning "state belum tersalin — jalankan Refresh/Test connection", `error=null` | `claimed[]` + `warning` |

Alasan asimetri: setelah job `adopt` sukses, proyeksi + managed env (+ deploy key) **sudah** tertulis di A; mengembalikan `server_id` ke server lama justru mengarahkan seluruh operasi app ke host yang salah. Kegagalan pull hanya berarti state eksekusi **belum** tercermin di C — best-effort, sama seperti `AgentJobRunner::mergeExecutionState()` (`Remote\AgentJobRunner`), dan **bukan** kegagalan claim.

**Detail state yang disalin.** Hanya `AgentAppProjection::EXECUTION` (`status`, `stage`, `message`, `error`, `containers`, `deploy_history`, `ssl_status`) + `ClaimService::SSL_FIELDS` (state SSL per domain). `host_ports` diisi **hanya bila kosong** dari `containers[].ports` (`hostPortsFromContainers()`) — `host_ports` memang tidak ada di whitelist `AgentJobController::APP_FIELDS`, jadi agent tidak pernah mengirimkannya sebagai metadata; tanpa penurunan ini tab Container app agent tidak punya rencana port host.

**Operasi baca-state tanpa job (`reconcile`).** Claim memindahkan record; untuk app yang **sudah** menunjuk server agent tetapi state-nya basi (agent di-reinstall, dashboard sempat mati, pasca-`restore` §5.15b), state dibaca ulang **read-only** lewat `php cli/relocate.php reconcile --server=<id>` — `Relocate\ReconcileService`, SPECS §8m.16, alur §5.15c. Ia hanya memanggil `GET /apps/{id}` (tanpa job, tanpa compose), menyalin `EXECUTION` + `SSL_FIELDS` saja, mengisi `host_ports` hanya bila kosong, dan **melewati** app `status=deploying`/`stage=migration` (`skipped`, bukan `failed`). Proyeksi yang tidak ada (404) ⇒ `status=unknown`/`stage=unreconciled` + warning "jalankan claim/adopt" — reconcile **tidak** membuat proyeksi; app yang belum pernah ada di agent tetap harus lewat `claim`/`adopt`.

**Preflight yang tidak boleh dilonggarkan.** (a) Server harus `kind=agent`, `enabled`, `base_url` sah — `ServerResolver::baseUrl()`. (b) Dukungan op `adopt` dibaca `AgentVersionGate::check()` dari **registry** (`servers.capabilities` = hasil Test connection) ⇒ **fail-closed**: capabilities kosong = "belum diuji" ⇒ ditolak, bukan ditebak dari nomor versi (GOTCHA no. 74). (c) App `origin=folder` (artefak di host dashboard) & `origin=imported` (project eksternal) ditolak; app yang sudah di server lain ditolak. `--dry-run` berhenti sebelum tulis/HTTP apa pun.

**Identitas nama.** Nama app dipakai sebagai segmen nama berkas (`env/<name>.env`, `apps/<name>`) sehingga divalidasi tiga lapis: `AgentAdoption` (id/nama) → `AgentAppProjection::normalizeName()` → `EnvManager::assertAppName()`. Pola `NAME_PATTERN` (`^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$`) sengaja **lebih longgar** dari slug create app agar app impor/legacy bisa diadopsi; ia menjamin keamanan sebagai satu segmen berkas, bukan gaya penamaan. Nama tak aman ⇒ **400** (`invalid_request`) sebelum disk disentuh (GOTCHA no. 76).

**UI.** Detail app merender `alert-info` (ikon `message`) bila `!busy && status !== 'error' && (status='unknown' || stage='claimed' || stage='restored') && message !== ''`, dengan **judul sadar-stage**: `claimed` ⇒ **Status belum tersalin**, `restored` ⇒ **Status perlu disegarkan**, default ⇒ **Status belum diketahui**; pesan di-`e()`. Daftar app menampilkan badge `unknown` ber-tooltip `message` (§4.6).

**Batasan.** Claim **CLI-only** (belum ada UI), begitu pula `inventory` & `reconcile`. Pemindahan app beserta data tersedia sebagai **fase 4a** lewat `php cli/relocate.php migrate` **atau UI kartu Server & Migrasi** (§5.48, SPECS §8m.15) — hanya untuk app managed; finalize dan app `origin=folder`/`imported` belum ada. `inventory` juga CLI-only (path host).

**Pengujian**: `tests/AgentAdoptionTest.php` (proyeksi/env/key, observasi `containers`+`host_ports` termasuk dedupe dual-stack, project tidak ada ⇒ `stopped`, Engine mati ⇒ `observed=false` & state lama utuh, idempoten, id/nama tak aman ditolak), `tests/AgentInventoryTest.php` (bentuk respons, eksklusi project Rames, `truncated`, Engine gagal ⇒ 502, tanpa secret), `tests/ClaimServiceTest.php` (preflight, dry-run tanpa tulis/HTTP, revert hanya saat job gagal, jalur `claimed+warning`, `host_ports` tidak menimpa), `tests/CliDeployAdoptTest.php` (subproses worker `adopt`; tanpa `docker compose`; `null` tidak mengosongkan store), `tests/CliRelocateClaimTest.php` (exit 1/2, `inventory` non-agent ⇒ 2), `tests/AgentInventoryTest.php` (route) & `tests/AgentModeTest.php` (`GET /inventory/apps` hanya di mode agent).

## 5.48 Migrasi App antar-Server (Fase 4a)

Fase 1–2 relokasi memindahkan **state dashboard**; fase 3 menyelaraskan **record** app yang sudah berjalan. Fase 4a memindahkan **satu app beserta datanya** ke server lain: record di control plane, volume project, dan berkas bind di dalam direktori app. Container **tidak** disalin — target membuat container baru lewat deploy. **Target wajib server `kind=agent`**: `--to=local` ditolak `InvalidArgumentException` (exit 2) sebelum store/HTTP disentuh — dashboard bukan target deploy (§5.50). Kebutuhan & batasan: SPECS §8m.15 + §7.14; runbook: [DETAILS.md](../../DETAILS.md#memindahkan-app-antar-server-beserta-data).

**Komponen.** `MigrationService` (fasad orkestrasi, `cli/relocate.php migrate`) mendelegasikan ke kolaborator internal — `MigrationPreflight` (fail-fast: origin, server, capability, bentrok nama/domain/port/prefix, bind luar), `MigrationProgress` (rekaman langkah/log), `MigrationAppState` (`switchServer`/`applyState`/snapshot/`revertRecord`), `MigrationBackupRemap` (remap seleksi+riwayat), `MigrationDomainHandover` (rebased domain + redirect pasca-sukses, §5.48a) — dengan dua `MigrationSide`: `LocalMigrationSide` (`DeployerFactory` + `MigrationVolumes`/`MigrationFiles`) atau `AgentMigrationSide` (job agent lewat `AgentDeployer`). Signature/perilaku/urutan efek samping tidak berubah oleh pemecahan ini. Data dipindahkan lewat **repo restic migrasi ketiga** (`MigrationRepo`, `RESTIC_MIGRATION_REPOSITORY`) — terpisah dari repo volume per-server dan repo state dashboard. Rekaman & lock: `MigrationLog` + `MigrationLock` (`runtime/relocate/migrations/`).

**Konfigurasi repo restic migrasi — GLOBAL (Config → Restic & S3).** Repo migrasi **satu** untuk semua server agent, dikelola dari halaman Config (bukan per server, tanpa menyunting `secrets/agent.env` + recreate):

| Langkah | Kelas / endpoint | Catatan |
|---|---|---|
| Simpan global | `POST /nginx/restic` (`NginxController::saveRestic`, admin-only ⇒ **404**, CSRF) → `ServerResticConfig::merge()` → `MigrationResticStore::save()` | store SQLite `restic_migration` (tabel fisik `restic_migration_settings`, dokumen id `migration`, skema DB v8): `repository`, `region`, `access_key_id`, `secret_access_key`, `passphrase`, `updated_at`, `synced_at`, `sync_error`; field rahasia kosong = **pertahankan**, `restic_clear=1` = hapus global; tanpa server agent ⇒ simpan saja (`results=[]`) |
| Dorong ke semua agent | `ServerResticConfig::sync($server, $stored, 'init')` untuk tiap server `kind=agent` → `AgentDeployer::pushResticConfig()` (`Remote\AgentResticOps`) → `POST /system/restic-config` | body HTTPS tertoken; respons ringkasan publik tanpa secret; kegagalan per server dicatat di `results` + `sync_error`/`synced_at` via `recordApply()` — konfigurasi global tetap tersimpan |
| Tulis di agent | `AgentResticController::store()` (`kind` default `migration`) → `MigrationResticConfig::normalize()`/`writeFile()` | `secrets/agent-restic.env` 0600 (tmp→rename) + passphrase `database/restic/migration-password` 0600; `normalize()` menolak URL http(s) polos & userinfo |
| Init + probe | `AgentDeployer::resticRepoAction('init')` → `POST /system/restic-repo` `action=init` → `MigrationRepo::initialize()` + `probe()` | `init` idempoten ("already initialized/already exists" = sukses) dan mengembalikan `snapshots`; `action=status` tetap didukung untuk probe saja; galat → 422 |
| Baca di operasi restic | `MigrationRepo::__construct()` | **berkas menang atas env** (`config('deploy.restic_migration_repository')`); pasangan access+secret dipakai hanya bila lengkap ⇒ berlaku tanpa recreate |

Route & probe: migrasi memakai `POST /system/restic-config` & `/system/restic-repo`; backup volume memakai route khusus `POST /system/volume-restic-config` & `/system/volume-restic-repo` (semua di balik `AgentAuthMiddleware`; agent +2 route; agen lama 404 ⇒ perbarui agen). Route dashboard per-server `POST /servers/{id}/restic/test|init`, panel `#server-restic-panel`, dan `public/js/server-restic.js` sudah **dihapus** (dashboard net −1 route: hapus 2 per-server, tambah `POST /nginx/restic`).

- **Sinkronisasi best-effort.** Menyimpan Config selalu mencoba `init` + probe ke semua agent; kegagalan satu/lebih server **tidak** menggagalkan simpan — flash warning + `results` + `sync_error`, nilai global tetap tersimpan dan bisa diterapkan ulang dengan menyimpan ulang Config.
- **Admin-only.** `NginxController::saveRestic` memeriksa admin ⇒ non-admin **404** sebelum efek samping; validasi galat ⇒ 422 JSON (`{code:1,error}`) atau flash error + redirect `/nginx?tab=restic`.
- **Provisioning.** Form `/servers/provision` **tidak** lagi menerima field restic; worker `cli/provision.php` mendorong konfigurasi global `MigrationResticStore::get()` ke agent yang baru terdaftar via `ServerResticConfig::sync(..., 'init')` (tanpa berkas temp `runtime/provision/restic-*.env`). Kegagalan push = peringatan pada status job; provisioning tetap sukses.
- **Preflight control plane vs agent.** `MigrationService` hanya mewajibkan repo di control plane (`MigrationRepo::assertConfigured()`) bila **sumber = `local`** — pada migrasi agent → agent, push/pull dijalankan worker server masing-masing yang membaca konfigurasi server itu (`secrets/agent-restic.env`), sehingga `.env` dashboard yang kosong tidak memblokir. Kegagalan konfigurasi agent baru terlihat saat job berjalan (push/pull) dan memicu rollback.
- **WAJIB repo sama + init.** Karena repo migrasi global dan disimpan satu tempat, semua agent menerima repo/passphrase yang sama saat Config disimpan (init + probe dijalankan per agent). Jangan memakai path per-server — lihat GOTCHA [`09-gotcha-multiserver.md`](./09-gotcha-multiserver.md) #103/#104.

**Konfigurasi repo backup volume per server agent (terpisah).** Repo restic **backup volume** tiap server tetap milik server itu dan diatur di **form detail server agent** (panel `#server-backup-restic-panel`, key dokumen server `backup_restic`; server lokal & create tanpa panel), **bukan** di Config. Field `backup_restic_repository`, `backup_restic_region`, `backup_restic_access_key_id`, `backup_restic_s3_access_key`, `backup_restic_passphrase` (tanpa kata `secret` di HTML/id; secret tidak pernah dirender; kosong = pertahankan). Saat Simpan form server (bila field `backup_restic_*` dikirim **dan konfigurasi berubah**; field kosong yang mempertahankan nilai tersimpan = tidak berubah ⇒ tanpa panggilan agent), `ServerController::update` → `ServerRegistration::update` callable `$beforeWrite` → `ServerBackupResticConfig::sync()` → `AgentDeployer::applyVolumeBackupRepo()` mendorong ke agent lewat `POST /system/volume-restic-config` **sebelum** dokumen server ditulis: agent menulis `secrets/agent-volume-restic.env` (0600) + `database/restic/password` (0600), lalu `restic init` idempoten + `probe` (`VolumeBackupRepo`); gagal ⇒ berkas agent di-rollback dan **simpan server dibatalkan** (fail-fast, form error, dokumen server tidak berubah). Sukses mencatat `backup_restic.synced_at`/`sync_error=''`. Di agent, `VolumeBackupResticConfig::effective()` memprioritaskan berkas `secrets/agent-volume-restic.env` di atas env `RESTIC_REPOSITORY`/`RESTIC_PASSWORD_FILE`/`AWS_*`; env lama tetap fallback. `VolumeBackupService`/`VolumeRestoreService` memakai config efektif (override eksplisit pemanggil tetap menang). `AgentDeployer::volumeBackupRepoAction()` tersedia untuk status/init manual (`POST /system/volume-restic-repo`).

**Jalur UI (Fase 4a).** `MigrationController` (`POST /apps/{id}/migrate`, ability `migrate` = owner/admin; `GET /api/apps/{id}/migration/status`, ability `view`) hanya mediator — daftar target, preflight, spawn, dan turunan status ada di `Relocate\MigrationLauncher`:

- `targets($app)` — server `kind=agent` **aktif** selain sumber, capability `migration_pull` fail-closed (`AgentVersionGate::check()`), alamat lewat `ServerAddress::forApp()` (token/`base_url`/PEM tidak keluar).
- `start($app,$to,$includeData)` — tolak app legacy `local` (arahkan `agentify`) dan rekaman `queued|running` (`MigrationBusyException`); preflight sinkron `migrate(['dry_run'=>true])`; tulis rekaman `queued`; spawn **detached** `[PHP_BINARY, cli/relocate.php, migrate, --app=…, --to=…, --migration-id=…, (--no-data)]` lewat `SigchldGuard::withDefault` + `DetachedWorker::spawn`; spawn gagal ⇒ rekaman `error` + galat **500**.
- `status($appId)` — `MigrationLog::latestForApp()` + derivasi langkah terakhir, `to_name`/`to_address`, dan sanitasi `AgentError::sanitizeForServer()` untuk **server sumber & tujuan**.
- Pemetaan galat controller: **422** preflight/konfigurasi, **409** busy (`{busy:true}`), **500** spawn. Penolakan hak akses tetap **404** (`findApp()`).
- UI: kartu **Server & Migrasi** di tab **Sumber Daya** (`detail-migration-card.php` + modal `detail-modal-migrate.php`), polling 3 detik (`detail-migration-scripts.php`) yang berhenti saat `document.hidden`, dibersihkan pada `pagehide`, dan berhenti setelah ±600 tick. Setelah `done`, panduan DNS/SSL/teardown sumber/catatan backup ditampilkan.

| Artefak / data | Sumber | Target | Catatan |
|---|---|---|---|
| Record app (control plane) | `apps` store | `server_id` dipindah, `status=unknown`, `stage=migration`, `containers=[]`, `host_ports` dihapus | field state + `host_ports` asli dipulihkan saat rollback |
| Volume project | snapshot `kind:volume` (bind `:ro`) | volume **yang sudah dibuat deploy target** (bind `:rw`) | `restoreVolume` `--target / --delete --include /data`; migrate **tidak** membuat volume |
| Berkas bind di direktori app | snapshot `kind:files` (`<appDir>:/data:ro`, `--exclude .git` — mode ini bind-only) | `<appDir>` di target | restore `--target /` + include path yang sama, **tanpa** `--delete` |
| Container / compose / vhost | — | dibuat **deploy target** | migrasi tidak menyalin container/artefak/Nginx |
| Riwayat/seleksi backup (metadata) | `BackupSelection` + `BackupRegistry` scope server sumber | diremap ke scope server tujuan (hanya volume yang benar-benar dipindahkan) | kegagalan remap = **warning**, bukan gagal; `include_data=false` tidak remap. Snapshot tetap di repo restic masing-masing server (GOTCHA [`09-gotcha-multiserver.md`](./09-gotcha-multiserver.md) #101) |
| Data sumber | tetap utuh | — | snapshot read-only; tidak ada `down -v`/`volume rm`; finalize belum ada |

```mermaid
flowchart TD
    P[Preflight: origin, server, capability, repo, bentrok, bind luar] -->|gagal| X[Tolak tanpa efek samping<br/>exit 2 atau Migrasi ditolak exit 1]
    P -->|--dry-run| D[planned: tanpa lock/rekaman]
    P --> L[Lock per app .lock.appId]
    L --> S[Stop app sumber]
    S --> U[Push data ke repo migrasi<br/>volume :ro, berkas :ro]
    U --> W[Switch server_id<br/>status unknown / stage migration]
    W --> DP[Deploy target<br/>volume dibuat kosong]
    DP --> ST[Stop target]
    ST --> PL[Pull data ke target<br/>restore :rw]
    PL --> SR[Start target]
    SR --> SS[Tarik state target]
    SS --> RM[Remap seleksi + riwayat backup<br/>ke scope server tujuan]
    RM --> OK[done]
    OK --> DH[Handover domain: hapus vhost sumber<br/>+ redirect parkir 301 best-effort]
    DH -.semua kegagalan = warning.-> DHW[warnings[]]
    RM -.warning non-fatal.-> OK
    S -.gagal sebelum switch.-> RS[Start sumber<br/>tanpa teardown]
    DP -.gagal.-> R[Rollback]
    ST -.gagal.-> R
    PL -.gagal.-> R
    SR -.gagal.-> R
    R --> RB[server_id kembali + state/host_ports pulih<br/>start sumber + teardown target]
```

**Lock & exit code.** Lock per app `.lock.<appId>` (`flock LOCK_EX|LOCK_NB`); app `status=deploying`/`stage=migration` juga ditolak. **Exit 1** = lock dipegang ("Migrasi ditolak") atau kegagalan migrasi nyata; **exit 2** = konfigurasi kurang/tidak sah (`--app`/`--to` kosong, preflight, setup direktori/berkas lock gagal); **0** = sukses/`--dry-run`. Kegagalan setup lock **bukan** "app sibuk" — jangan diseragamkan. Penarikan state target adalah langkah internal migrasi (sisi `state()`), **bukan** `reconcile`: `reconcile` (SPECS §8m.16, §5.15c) tidak memindahkan app, tidak menghapus sumber, dan tidak boleh dipakai sebagai finalize.

> **GOTCHA — restore target `/`, bukan `/data`.** Snapshot berkas menyimpan path absolut `/data/<rel>` karena backup memakai bind `<appDir>:/data`. `restore --target /` memulihkannya ke `<appDir>/<rel>`; `--target /data` menghasilkan `<appDir>/data/<rel>` (dobel). Volume memakai bentuk yang sama (`--target / --delete --include /data`).

**Remap backup (warning non-fatal).** Setelah state ditarik, `MigrationBackupRemap::remapBackupsAfterMigration()` memindahkan **seleksi** + **riwayat** backup volume yang benar-benar dipindahkan (`BackupSelection::remapBetweenServers()` / `BackupRegistry::remapBetweenServers()`) dari scope server sumber ke server tujuan supaya tab Backup app menunjuk server baru. Kegagalan remap **tidak** menggagalkan migrasi (data sudah berpindah) — dicatat di `warnings[]`; `include_data=false` tidak remap dan memberi warning. Remap hanya **metadata**: snapshot lama tetap berada di repo restic server sumber (lihat GOTCHA [`09-gotcha-multiserver.md`](./09-gotcha-multiserver.md) #101).

**Domain lama (rebase + handover).** Sebelum switch, `MigrationAppState::switchServer()` menormalkan `subdomain` FQDN turunan server sumber menjadi label + mereset **seluruh slot SSL** (sertifikat host-local tidak ikut pindah); preflight bentrok memakai domain **baru**. Setelah migrasi `done` (dan setelah remap), `MigrationDomainHandover` menghapus vhost app lama di server sumber lalu membuat entri Domain Parkir redirect 301 domain lama → domain baru — best-effort, kegagalan hanya `warnings[]`. Rincian lengkap: §5.48a.

**Batasan.** Finalize/penghapusan sumber otomatis **belum ada** (teardown sumber manual setelah verifikasi). **UI migrasi antar-agent sudah ada** (kartu Server & Migrasi, §5.48) — **UI `agentify` tetap CLI-only** (§5.51). App `origin=folder`/`origin=imported` ditolak, app legacy `local` diarahkan ke `agentify`, dan **tidak ada retry otomatis**. Migrasi tidak menyalin container/Nginx/sertifikat; repo restic server tujuan harus dapat membaca snapshot lama bila restore dari target diinginkan (bila tidak, jalankan Backup baru). Source agent memeriksa bind luar saat job `migration_push` berjalan (dry-run hanya warning); opsi `allow_outside_binds` tidak didukung.

**Pengujian**: `tests/MigrationServiceTest.php` (alur sukses, `--no-data`, rollback sebelum/setelah switch + pemulihan `host_ports`, `--keep-target-on-failure`, preflight folder/imported/server sama/repo/capability, busy & lock konkuren, setup lock = konfigurasi, dry-run tanpa efek samping, id unik), `tests/MigrationResticArgvTest.php` (argv volume/berkas tanpa secret, `:ro` saat push & `:rw` saat pull, `--delete --include /data` untuk volume, pull berkas tanpa `--delete` + target `/`, tolak project berjalan & volume tujuan hilang, tag unik, bind luar ditolak), `tests/MigrationAgentJobTest.php` (job push/pull tanpa materialisasi artefak, payload `migration_id`/`include_files`/`include_volumes`/`include_app_dir` divalidasi), `tests/MigrationEnvWiringTest.php` (compose/.env.example/agent README untuk empat key migrasi), `tests/MigrationLauncherTest.php` (targets/preflight/spawn/status, rekaman `queued`, spawn gagal ⇒ `error`), `tests/MigrationControllerTest.php` (ability `migrate`, 422/409, polling `view`), serta remap backup di `tests/MigrationServiceTest.php`, `tests/BackupSelectionTest.php`, `tests/BackupRegistryTest.php`. **Konfigurasi restic migrasi global & backup volume per server**: `tests/MigrationResticConfigTest.php` (normalisasi menolak kredensial/karakter kontrol, round-trip berkas 0600, `publicView()` tanpa secret, **presedensi berkas atas env**), `tests/MigrationResticStoreTest.php` (dokumen tunggal `migration`, `save`/`recordApply`/`reset`), `tests/ServerResticConfigTest.php` (field rahasia kosong dipertahankan, `restic_clear`, validasi repo, `sync()` default `init` & menolak server lokal/tanpa jaringan), `tests/NginxResticControllerTest.php` (`POST /nginx/restic`: non-admin 404, simpan + terapkan ke semua agent + redirect tab, kegagalan per server ⇒ warning/`sync_error`, tanpa agent ⇒ simpan saja, JSON + clear, validasi 422), `tests/SchemaMigrationsV8Test.php` (tabel `restic_migration_settings`, idempoten, migrasi `servers.restic` → global + hapus key lama), `tests/ResticTabViewTest.php` (tab Restic & S3 + ringkasan aman + escape), `tests/ServerBackupResticConfigTest.php` (field `backup_restic_*`, pertahankan kosong, `publicView()`, `sync()`), `tests/VolumeBackupResticConfigTest.php` (env-file 0600, `effective()` berkas di atas env + fallback, probe/init helper, rollback env-file, service memakai config berkas), `tests/AgentResticControllerTest.php` (tulis berkas tanpa membocorkan nilai, passphrase wajib saat pertama, aksi tak dikenal, endpoint volume `POST /system/volume-restic-config`/`/system/volume-restic-repo` + rollback), `tests/ServerControllerTest.php` (simpan/push/clear/422; backup restic per server fail-fast), `tests/ServerViewTest.php` (panel `#server-backup-restic-panel` hanya edit agent, tanpa secret), `tests/ProvisionInputTest.php`/`tests/ProvisionViewTest.php` (tanpa field restic di `/servers/provision`), `tests/AgentModeTest.php` (agent +2 route volume `/system/volume-restic-config` & `/system/volume-restic-repo`; dashboard net −1: `POST /nginx/restic` tanpa route restic per-server). **Domain pasca-migrasi (§5.48a)**: `tests/SubdomainRebaseTest.php`, `tests/DomainRepairServiceTest.php`, `tests/OldDomainRedirectorTest.php`, dan `tests/MigrationServiceTest.php` (`testSuccessfulMigrationRebasesSubdomainFqdnToLabel`, `testRedirectorReceivesOldAndNewEffectiveDomainsAfterRemovingSourceVhost` — vhost sumber dihapus sebelum redirect, `testFailedMigrationRollsBackSubdomainAndSkipsRedirect`).

## 5.48a Domain Lama Pasca-Migrasi — Rebase Subdomain, Hapus Vhost, Redirect Parkir

> Spesifikasi produk: SPECS §8m.19; aturan subdomain & deteksi: §5.6d; alur migrasi: §5.48. Ringkas: setelah app pindah server, domain lamanya **tidak boleh** tetap dipakai sebagai `subdomain` app (FQDN turunan server sumber) dan trafik lama harus diarahkan ke domain baru.

**1. Rebase saat switch + reset semua slot SSL.** `MigrationAppState::switchServer($app, $to, $migrationId, $resolver)` menjalankan `Deploy\SubdomainRebase::detect()` pada probe `$app` ber-`server_id` target **sebelum** menulis record. Bila terdeteksi: `subdomain` ← label. Terlepas dari rebase, **seluruh slot SSL direset** — subdomain (`ssl`), domain utama (`custom_ssl`), dan setiap entri `custom_domains[]`: `*_status=disabled`, field `*_stage`/`*_message`/`*_error`/`*_expires_at` null, `needs_ssl`/`custom_needs_ssl=false` — karena sertifikat **host-local** tidak ikut pindah server. Nama domain (`custom_domain`, `custom_domains[].domain`, `subdomain` hasil rebase) **tidak** diubah. Snapshot rollback (`STATE_FIELDS`) kini memuat `subdomain`, `needs_ssl`, `custom_needs_ssl`, `custom_domains`, dan seluruh slot `ssl_*`/`custom_ssl_*`, jadi rollback memulihkan FQDN **dan** status SSL lama (rollback **tidak** membuat redirect; vhost sumber hanya dihapus **setelah** sukses).

**1a. Guard di worker target.** Deploy/pull target berjalan di worker agent yang memasang `SSL\SslStateGuard` (§5.6e) sebelum menulis vhost: slot `active` tanpa sertifikat di host itu dinonaktifkan + warning, sehingga `nginx -t`/reload tidak lagi gagal global. Status SSL di control plane untuk domain utama/alias bisa tertinggal `active` sampai diterbitkan ulang, tetapi vhost aman karena guard menegakkan per job.

**2. Preflight memakai domain baru.** `MigrationPreflight::assertTargetAvailable()` menyusun probe dengan `server_id=target` dan menerapkan label hasil rebase sebelum memanggil `app_subdomain_of()`; keunikan di target diperiksa atas domain baru (plus `custom_domain` & alias). Memakai FQDN sumber akan lolos padahal target bentrok.

**3. Handover setelah sukses.** `MigrationDomainHandover::handoverOldDomain($summary, $migrationId, $from, $app, $sourceSide, $oldEffective, $newEffective)` dipanggil **setelah** remap backup dan sebelum rekaman `done`. `$oldEffective` diambil `app_subdomain_of($app)` pada dokumen **pra-switch**, `$newEffective` dari dokumen pasca-switch.

| Langkah | Mekanisme | Gagal ⇒ |
|---|---|---|
| Hapus vhost aplikasi lama di server sumber | `MigrationSide::removeVhost($appPraSwitch)` — agent: `AgentDeployer::removeNginxConfig()` (job `nginx_remove`); lokal: `LocalDeployer::removeNginxConfig()` | warning "hapus manual agar tidak ada dua `server_name`"; redirect tetap dicoba |
| Redirect domain lama | `Domain\OldDomainRedirector::create($old, $new, $sourceId, 'migration:<id>', $issueSsl, $secure)` → entri Domain Parkir `mode=redirect`, `redirect_code=301`, `add_www=false`, `server_id` = sumber | warning; migrasi tetap `done` |
| SSL entri parkir (opsional) | `ParkedSslIssuer::issue($id)` hanya bila `$issueSsl` | redirect tetap `ok=true` + warning "terbitkan manual" |

- `$secure` (skema tujuan) = SSL custom domain utama `active` **atau** SSL subdomain lama `active`; `$issueSsl` = SSL subdomain lama `active`. `OldDomainRedirector` memakai `https` bila `$secure`/`$issueSsl`, selain itu `http`.
- **Sumber `local`**: tidak menyentuh Nginx host dashboard; `warnings[]` menyuruh membuat redirect manual. (Server sumber yang sudah dihapus dari registry gagal lebih awal di preflight, jadi handover tidak berjalan.)
- Ordering wajib: hapus vhost **dulu**, baru tulis vhost parkir — dua `server_name` untuk FQDN sama membuat Nginx ambigu.
- Kegagalan pencatatan progres (`MigrationProgress::step`) ditelan; handover tetap berjalan. Tidak ada token/secret pada pesan.

**4. Perbaikan record lama — CLI `normalize-domains`.** `DomainRepairService` menangani app yang sudah telanjur migrasi (record masih FQDN) atau yang vhost/redirect-nya belum tertata:

```bash
php cli/relocate.php normalize-domains [--app=<id>] [--dry-run] [--no-redirect] [--rewrite-vhosts]
```

| Tahap (per app) | Perilaku |
|---|---|
| Normalisasi record | `AppStore::update()`: `subdomain` = label + reset slot SSL subdomain (sentuhan sama dengan `NginxConfigGuard::applySubdomain()`); `custom_domain`/`custom_domains[]` tidak disentuh |
| Tulis vhost server sekarang | `DeployerFactory::createForApp($updated)->writeNginxConfig()` — best-effort; gagal ⇒ warning "jalankan Deploy Ulang/Rebuild" |
| Hapus vhost server sumber | Deployer dengan dokumen `server_id=sumber`, `subdomain=FQDN lama`; sumber `local`/tak dikenal ⇒ dilewati + warning |
| Redirect parkir | `OldDomainRedirector` (`actor='repair:normalize-domains'`, skema sama seperti handover); `--no-redirect` melewati; entri yang sudah ada (`ParkedDomainStore::byDomain()`) dilaporkan `sudah terparkir` tanpa menulis ulang |
| Tulis ulang vhost (`--rewrite-vhosts`) | Untuk app yang **tidak** terdeteksi rebase (atau domain efektif tidak berubah): `DeployerFactory::createForApp($app)->writeNginxConfig($app)` tanpa perubahan state. Pada agent memicu `SslStateGuard` sehingga blok 443 basi dibersihkan dan reload Nginx pulih; best-effort (gagal ⇒ warning "jalankan Deploy Ulang"); `--dry-run` hanya merencanakan |

- `--rewrite-vhosts` berlaku untuk semua app target, atau hanya `--app` yang diberikan; app yang terdeteksi rebase tetap memakai jalur normalisasi (vhost sudah ditulis di sana). Baris ringkasan memakai `rewrite_only=true` dengan `old == new ==` domain efektif saat ini.

- **Idempoten**: setelah sukses `subdomain` berupa label ⇒ `detect()` = `null` ⇒ run berikutnya tidak mengubah record. `--dry-run` hanya mengumpulkan `plans[].actions` (tanpa tulis vhost/record/redirect); yang dibaca hanya registry server + dokumen app (store parkir tidak disentuh).
- **Dilewati**: FQDN yang bukan turunan server mana pun (dihormati apa adanya); domain efektif tidak berubah (`new === old`, mis. server lain berdomain dasar sama). Keduanya **tetap** ditulis ulang vhost-nya bila `--rewrite-vhosts` aktif (tujuan flag itu membersihkan config basi, bukan memindahkan domain).
- **Exit code**: **0** = selesai (termasuk "tidak ada record"); **1** = opsi/argumen tidak dikenal atau kegagalan nyata (`ok=false`); **2** = `--app` menunjuk record yang tidak ada (kesalahan konfigurasi, bukan kegagalan perbaikan).
- Ringkasan JSON/teks memuat `plans[]` (`app_id`, `name`, `label`, `old`, `new`, `source_server_id`, `actions[]`, `redirect`, `applied`) dan `warnings[]`; tanpa secret.

> **GOTCHA — redirect 301 hidup di server sumber; DNS domain lama wajib tetap ke sana.** Bila DNS domain lama sudah diarahkan ke server baru, entri parkir tidak pernah menerima trafik dan redirect tampak "tidak bekerja". Pertahankan DNS lama selama transisi; jangan menghapus vhost/entri parkir sumber sebelum redirect terverifikasi (GOTCHA [`09-gotcha-multiserver.md`](./09-gotcha-multiserver.md) no. 106/107). `custom_domain` sengaja tidak dinormalkan — domain itu milik user, bukan turunan domain server.

**Pengujian**: `tests/SubdomainRebaseTest.php`, `tests/DomainRepairServiceTest.php` (alur lengkap, dry-run, idempoten, `--no-redirect`, `--rewrite-vhosts` untuk app tanpa rebase/semua app/dry-run/gagal ⇒ warning, domain dasar sama, app tak dikenal), `tests/OldDomainRedirectorTest.php` (https/http, SSL warning, sudah terparkir), `tests/MigrationServiceTest.php` (`testSuccessfulMigrationRebasesSubdomainFqdnToLabel`, `testRedirectorReceivesOldAndNewEffectiveDomainsAfterRemovingSourceVhost`, `testFailedMigrationRollsBackSubdomainAndSkipsRedirect`, reset semua slot SSL + rollback).

## 5.49 Konsolidasi Agent → Local (DINONAKTIFKAN — referensi historis)

> **DINONAKTIFKAN (Fase 5a).** `cli/relocate.php localize` **selalu exit 2** (*"localize dinonaktifkan: dashboard tidak lagi menjadi target deploy; gunakan server agent (agentify menyusul)"*) — tidak ada app/store/HTTP yang disentuh. Kebijakan produk menetapkan dashboard = control plane, app hanya di agent, `local` = legacy read-only (§5.50 / SPECS §7.14a). Arah resmi memindahkan app legacy `local` → agent adalah **`agentify`** (§5.51 / SPECS §8m.18). Bagian ini mempertahankan penjelasan `LocalizeService` sebagai referensi implementasi/tes — **bukan** prosedur operasional.

Konsolidasi menjadikan app milik server `kind=agent` yang berjalan di **Docker daemon yang sama** dengan dashboard sebagai app `local` (setara app baru dashboard). Berbeda dari §5.48, **named volume tidak dipindahkan**: nama project compose (`<nama app>`) tidak berubah, sehingga volume `com.docker.compose.project=<nama app>` yang sudah ada dipakai ulang deploy lokal; yang dikirim lewat repo migrasi adalah **seluruh direktori app** (app mode compose: `.git` dikecualikan; app berbasis repo Git: `.git` **ikut**), bukan hanya daftar bind — root app agent (`<apps_path agent>/<name>`) ≠ root app lokal (`<apps_path dashboard>/<name>`) meski host/daemon sama, dan container dashboard hanya me-mount `${PWD}`. Downtime terjadwal (stop → deploy lokal), volume **tidak pernah** dihapus. Kebutuhan & batasan: SPECS §8m.17; runbook: [DETAILS.md](../../DETAILS.md#konsolidasi-app-dari-agent-ke-local-host-yang-sama).

> **Konsekuensi.** App yang terlanjur berada di scope `local` tidak dapat dipindahkan lewat `localize` lagi; jalurnya adalah `agentify` (§5.51) — dan itu hanya sah bila agent berada di host/daemon yang sama. App legacy yang host-nya berbeda tetap tidak punya jalur otomatis (hanya baca/stop/start/backup/delete, §5.50).

**Komponen.** `LocalizeService` (orkestrasi + preflight + bukti same-host + rollback, `cli/relocate.php localize`) memakai dua `MigrationSide` yang sama dengan §5.48 — `AgentMigrationSide` untuk stop/push/start/deploy agent dan `LocalMigrationSide` (`DeployerFactory` + `MigrationFiles`) untuk pull/deploy lokal — dengan `includeVolumes=false` sehingga `MigrationVolumes` **tidak pernah** dipanggil, dan `includeAppDir=true` sehingga `MigrationFiles` memakai mode **seluruh direktori app** (satu target `/data`; `.git` dikecualikan hanya untuk app mode compose, **ikut** untuk app repo Git) pada push **dan** pull. Lock: `MigrationLock` (direktori yang sama dengan migrasi). Rekaman: `runtime/relocate/localize/<runId>.{json,log}` (§4.5). Remap backup: `BackupSelection::remapToLocal()` + `BackupRegistry::remapToLocal()` (§4.3).

**Bukti same-host (gerbang WAJIB).** Preflight ini berjalan **sebelum** stop/push/switch, juga pada `--dry-run`:

| Bukti | Engine lokal (host dashboard) | Server agent | Tidak terbukti |
|---|---|---|---|
| Nama container project | `DockerClient::listContainersForProject(<nama app>)` | `GET /apps/{id}` → `containers[].container_name` | app `failed`, tanpa efek samping, rekaman tidak ditulis |
| Nama volume project | `DockerClient::listVolumesForProject(<nama app>)` | `GET /volumes?project=<nama app>` | app `failed`, tanpa efek samping |

Kegagalan **konektivitas** (Engine lokal/agent tak terbaca) dilempar sebagai galat tersendiri dengan pesan yang menyebut sumbernya (agent disanitasi) — bukan pesan "bukan host/daemon yang sama", yang hanya dipakai untuk perbedaan nama container/volume.

```mermaid
flowchart TD
    P["Preflight server: agent aktif, enabled, base_url sah<br/>op migration_push/migration_pull ada di worker<br/>capability migration_push (registry) + repo migrasi"] --> B["Bukti same-host (read-only):<br/>himpunan container project lokal == state agent<br/>daftar volume project lokal == GET /volumes?project="]
    B -->|mismatch / tidak ada container| X["failed tanpa efek samping<br/>exit 1"]
    B -->|Engine/agent tak terbaca| C["failed: galat konektivitas<br/>(bukan mismatch), exit 1"]
    B -->|--dry-run| D["planned: container, volume, port rencana<br/>tanpa lock/rekaman/tulis"]
    B --> L["Lock per app<br/>runtime/relocate/migrations/.lock.appId"]
    L --> S["Stop app di server agent"]
    S --> U["migration_push files-only + seluruh direktori app<br/>include_volumes=false, include_app_dir=true"]
    U --> W["Switch server_id=local<br/>status unknown / stage localizing<br/>containers kosong, host_ports dihapus<br/>metadata domain/SSL/env/limits/prefix dipertahankan"]
    W --> R["Hapus container sumber di Engine lokal<br/>force=true, removeVolumes=false"]
    R --> PR["migration_pull files-only + seluruh direktori app<br/>include_app_dir=true, --target / , tanpa --delete"]
    PR --> PO["Alokasi host port dari rentang server local<br/>tulis override port + compose_files/host_ports"]
    PO --> DP["Deploy lokal (LocalDeployer)<br/>vhost Nginx ditulis dengan port baru"]
    DP --> V["Verifikasi container running<br/>tarik state dari Engine + syncHostPorts"]
    V --> BK["Remap entri backup ke scope local<br/>(kegagalan = warning)"]
    BK --> OK["done"]
    S -.gagal sebelum switch.-> RS["Start agent kembali<br/>record utuh, rolled_back=false"]
    U -.gagal sebelum switch.-> RS
    W -.gagal.-> RB["Rollback"]
    R -.gagal.-> RB
    PR -.gagal.-> RB
    PO -.gagal.-> RB
    DP -.gagal.-> RB
    V -.gagal.-> RB
    RB --> RBD["server_id kembali + state/host_ports asli pulih<br/>stage=localizing_rollback<br/>container lokal dihapus tanpa volume<br/>agent deploy + start + state ditarik"]
```

| Langkah | Yang berubah | Catatan |
|---|---|---|
| Stop agent | container app berhenti | awal downtime; gagal stop/push ⇒ app di-start kembali bila stop sudah berhasil |
| Push files-only + direktori penuh | snapshot `migration:<id>` `kind:files` berisi `/data` (seluruh direktori app) | `include_volumes=false, include_app_dir=true`; app compose `.git` dikecualikan, app repo `.git` ikut; `node_modules`/`.next`/`vendor` ikut; direktori app hilang ⇒ galat (bukan `skipped`); `skipped`/snapshot kosong ⇒ `assertFilesTransferred()` fail-fast (agen lama), app agent di-start kembali |
| Switch | record app: `server_id=local`, `status=unknown`, `stage=localizing`, `containers=[]`, `host_ports` dihapus | metadata tidak disentuh; satu `AppStore::update` |
| Hapus container | container project lokal dihapus | **tanpa** volume/network |
| Pull | `<appDir>` lokal terisi seluruh isi direktori app agent | `include_app_dir=true`: `--target /`, `--include /data`, **tanpa** `--delete`; `.git` app repo ikut terpulihkan, sisa lama di direktori tujuan **tidak** dibersihkan |
| Port + deploy | override port, `compose_files`, `host_ports`, vhost | port lokal dari `PORT_RANGE_*` server `local` |
| Verifikasi | `status`/`containers` dari Engine; `host_ports` diselaraskan | `syncHostPorts()` toleran protokol (UDP dipertahankan); host berbeda ⇒ warning vhost perlu reload |
| Remap backup | kunci `{serverId}::{volume}` → `{volume}` | target yang sudah ada **tidak** ditimpa; entri app/server lain tidak disentuh |

**GOTCHA — jangan pernah menghapus volume project saat konsolidasi.** Volume itu **bukan** data sumber yang akan disalin; ia **satu-satunya** salinan data app dan justru dipakai ulang oleh project compose lokal setelah `server_id` dipindah. Penghapusan container memakai `removeVolumes=false`, dan rollback pun menghapus container **tanpa** volume. `docker compose down -v`/`docker volume rm` di tengah atau setelah `localize` = kehilangan data permanen (data hanya ada di volume itu; snapshot migrasi hanya berisi **berkas direktori app** — `include_app_dir=true` — bukan isi named volume).

**GOTCHA — app dengan `build: .` tanpa `volumes:` tidak punya bind; daftar bind saja = push `skipped`.** **Gejala**: `migration_push` melaporkan `files.status=skipped`/tanpa snapshot dan `localize` berhenti di tahap push (pesan "agent kemungkinan masih versi lama"); pada kode lama tanpa assert, deploy lokal gagal **"Base compose tidak ditemukan"**. App sumber sehat karena hanya memakai build context. **Sebab**: enumerasi berkas mode `migrate` hanya mengumpulkan bind yang dideklarasikan compose; compose `services.web.build: .` tanpa `volumes:` tidak menghasilkan path apa pun, sehingga push `skipped` dan tidak ada snapshot. Pada host yang sama, root app agent juga **bukan** root app lokal, jadi container dashboard tidak bisa menyalin direktori agent secara langsung. **Penangkal**: `localize` **wajib** memakai `includeAppDir=true` pada push **dan** pull (rencana berkas `['']` = target `/data`; app compose: `.git` dikecualikan, app repo Git: `.git` **ikut** — lihat GOTCHA `.git` di bawah); **DILARANG** menormalkan `skipped` pada `localize` — bila agent masih versi lama yang mengabaikan `include_app_dir`, `LocalizeService::assertFilesTransferred()` **fail-fast tepat setelah push** dengan pesan "agent kemungkinan masih versi lama (belum mendukung include_app_dir)" (app agent di-start kembali, tanpa switch); perbarui agent + Test connection lebih dulu — belum ada gate kapabilitas untuk field ini. Bukti: `tests/LocalizeServiceTest.php` (`testAppWithBuildOnlyComposeIsLocalizedWithWholeDirectoryMode`, `testPushSkippedByOldAgentFailsFastAndRestartsAgentWithoutRollback`, `testPushWithEmptySnapshotFailsFastInsteadOfDeployingEmptyDirectory`), `tests/MigrationResticArgvTest.php` (`testFilesPushWithoutBindsIsSkippedByDefault`, `testFilesPushAndPullWholeAppDirectoryMode`).

**GOTCHA — jangan memakai `migrate` lintas host untuk kasus same-host, dan jangan memakai `localize` lintas host.** `migrate` menyalin volume lewat repo migrasi (lambat, butuh ruang dua kali, dan target membuat volume kosong) padahal pada daemon yang sama volume lama sudah bisa dipakai apa adanya; sebaliknya `localize` **menolak** app yang tidak terbukti same-host (tidak ada flag paksa). Salah memilih berarti: `localize` gagal di preflight (aman, tanpa efek samping), atau `migrate` menyalin data besar tanpa perlu.

**GOTCHA — `.git` app repo wajib ikut; menghapusnya atau mengandalkan restore tanpa `--delete` merusak deploy berikutnya.** **Gejala**: setelah `migration_pull`/`localize` app repo Git, deploy/rebuild gagal — agent: "Direktori artefak app (…) sudah ada dan bukan clone git (tanpa remote `.git`)"; lokal: `git pull --ff-only` gagal. **Sebab**: `MigrationFiles::backupExcludes()` hanya mengecualikan `.git` pada mode bind-only dan pada mode direktori penuh untuk app mode compose; app repo Git membawa `.git` (regresi lama: rebuild app `renkeu` di agent A gagal). **Penangkal**: **DILARANG** menghapus `.git`/memindahkan isi direktori app repo tanpa `.git`; restore **tanpa** `--delete` tidak membersihkan sisa di direktori tujuan (mis. `.git/index.lock` basi) — bersihkan/arsipkan direktori sebelum migrasi. Detail gejala–sebab–penangkal: [`09-gotcha-multiserver.md`](./09-gotcha-multiserver.md) #91. Bukti: `tests/MigrationResticArgvTest.php` (`testFilesWholeAppDirectoryModeKeepsGitForRepoApp`).

**Batasan.** UI localize & finalize belum ada (pembersihan proyeksi/artefak agent setelah app menjadi `local` manual); `origin=folder`/`imported` ditolak; bind di luar direktori app menggagalkan push (sebelum switch, app agent di-start kembali) — juga pada mode direktori penuh; **tidak ada gate kapabilitas/versi `include_app_dir`** — agen lama yang mengabaikannya menjalankan mode bind-only; `LocalizeService::assertFilesTransferred()` lalu **fail-fast setelah push** (`skipped`/snapshot kosong ⇒ pesan "agent kemungkinan masih versi lama", app agent di-start kembali, tanpa switch) atau setelah pull (⇒ rollback), bukan snapshot seluruh direktori app; agen lama tanpa dukungan `include_volumes` tetap ikut snapshot volume (hanya snapshot berlebih) dan **belum ada gate versi** untuk itu. Ukuran snapshot = isi direktori app (`node_modules`/`.next`/`vendor` ikut; `.git` tidak) — perhitungkan waktu/ruang repo migrasi.

**Pengujian**: `tests/LocalizeServiceTest.php` (bukti same-host menolak nama container/volume berbeda tanpa efek samping & tanpa rekaman, galat Engine = konektivitas bukan mismatch, alur sukses mempertahankan metadata + memakai volume lama + urutan langkah + port lokal, app `build: .` tanpa `volumes:` memakai mode seluruh direktori app pada push & pull sehingga base compose ada setelah pull, push `skipped`/snapshot kosong ⇒ fail-fast setelah push (start agent, tanpa switch) dan pull `skipped` ⇒ fail-fast + rollback sebelum alokasi port, `syncHostPorts` + warning vhost + UDP, fallback port dari state agent, gagal push sebelum switch, gagal deploy setelah switch ⇒ rollback agent, remap backup tanpa menimpa target/app lain, guard sibuk & origin, lock konkuren & setup lock = konfigurasi, dry-run nol tulis/hapus), `tests/LocalizeWorkerIncludeVolumesTest.php` (subproses worker: `include_volumes=false` tidak memanggil `MigrationVolumes`, default true, `include_files=false`, `RAMES_RUNTIME_PATH`), `tests/CliRelocateClaimTest.php` (usage memuat `localize`, exit 2/1/0), `tests/MigrationAgentJobTest.php` (validasi payload `include_volumes`/`include_app_dir`, non-boolean ⇒ 400), `tests/MigrationResticArgvTest.php` (argv mode direktori penuh: satu target `/data`, app compose `.git` dikecualikan sedangkan app repo Git tanpa `--exclude` — `.git` ikut (`testFilesWholeAppDirectoryModeKeepsGitForRepoApp`), pull tanpa `--delete`, direktori hilang ⇒ galat).

## 5.51 Agentify app legacy `local` → server agent pada host/daemon yang sama (Fase 5b)

Kebijakan penempatan (§5.50) menetapkan dashboard = control plane dan app hanya hidup di server `kind=agent`; `localize` (§5.49) yang memindahkan app ke arah sebaliknya **dinonaktifkan**. Fase 5b menutup sisa terakhirnya: app **legacy scope `local`** yang berjalan di **host/daemon yang sama** dengan sebuah agent dipindahkan ke server agent itu **beserta direktori app**, tanpa memindahkan atau menghapus named volume. Kebutuhan/exit code/batasan: SPECS §8m.18; runbook: [DETAILS.md](../../DETAILS.md#memindahkan-app-legacy-lokal-ke-server-agent-agentify).

**Komponen.** `AgentifyService` (orkestrasi + preflight + bukti same-host + rollback, `cli/relocate.php agentify`) memakai dua `MigrationSide` yang sama dengan §5.48/§5.49 — `LocalMigrationSide` untuk stop/deploy/start lokal dan `AgentMigrationSide` untuk `migration_pull`/deploy agent — dengan `includeVolumes=false, includeAppDir=true` sehingga `MigrationVolumes` **tidak pernah** dipanggil dan `MigrationFiles` memakai mode **seluruh direktori app** (app compose: `.git` dikecualikan; app repo Git: `.git` ikut). Helper arah-netral `RelocationSupport` (§4.3) mengumpulkan snapshot/apply state, guard sibuk, pembacaan state Engine, pembersihan container project, alokasi host port, perakitan `compose_files` gaya agent, dan penyelarasan `host_ports`. Lock: `MigrationLock` **direktori yang sama** dengan migrasi (`.lock.<appId>`) supaya `migrate`/`localize`/`agentify` tidak pernah berjalan bersamaan pada satu app. Rekaman: `runtime/relocate/agentify/<runId>.{json,log}` (tanpa secret). Remap backup: `BackupSelection::remapToServer()` + `BackupRegistry::remapToServer()`.

**Bukti same-host (gerbang WAJIB, sebelum efek samping — juga pada `--dry-run`).**

| Bukti | Engine lokal (host dashboard) | Server agent | Tidak terbukti |
|---|---|---|---|
| Nama container project | `DockerClient::listContainersForProject(<nama app>)` (`Names[0]`) | `containers[].container_name` di state app | exit **2** (bukan mismatch host); tanpa container ⇒ exit **2**, sarankan `reconcile` |
| Nama volume project | `DockerClient::listVolumesForProject(<nama app>)` | `AgentDeployer::getProjectVolumes()` (`GET /volumes?project=`) | daftar berbeda ⇒ exit **2** |

Tanpa `--server`, kandidat dicari dari bukti itu: 0 kandidat ⇒ exit 2, >1 kandidat ⇒ wajib `--server=<id>`. Galat **konektivitas** (Engine/agent tak terbaca) dilempar sebagai galat tersendiri dengan sumbernya (agent disanitasi) ⇒ exit **1** — **DILARANG** disamarkan menjadi "bukan host/daemon yang sama".

```mermaid
flowchart TD
    P["Preflight: app legacy (PlacementPolicy::isLegacyLocal), origin managed,<br/>tidak sibuk, repo migrasi terkonfigurasi,<br/>capability migration_pull + op di worker"] --> T["Bukti same-host (read-only):<br/>container Engine lokal == containers[].container_name<br/>volume project lokal == GET /volumes?project="]
    T -->|mismatch / tanpa container| X["exit 2 — tanpa efek samping"]
    T -->|Engine/agent tak terbaca| C["exit 1 — galat konektivitas"]
    T -->|"dry-run"| D["planned: container, volume, rencana port<br/>(tanpa lock/rekaman/tulis)"]
    T --> L["Lock per app .lock.appId"]
    L --> S["Stop app lokal"]
    S --> U["migration_push direktori penuh<br/>include_app_dir=true, include_volumes=false"]
    U --> W["Switch server_id → agent<br/>status unknown / stage agentifying<br/>containers kosong, host_ports dihapus"]
    W --> R["Hapus container project lokal (Engine)<br/>force, removeVolumes=false"]
    R --> PO["Alokasi host port rentang agent<br/>compose_files + host_ports (override dibuat agent)"]
    PO --> PR["migration_pull direktori penuh di agent<br/>assertFilesTransferred() fail-fast"]
    PR --> DP["Deploy agent — vhost/SSL ditulis di host agent"]
    DP --> V["Verifikasi running + syncHostPorts<br/>(warning bila host port berubah)"]
    V --> BK["Remap backup {volume} → {serverId}::{volume}"]
    BK --> OK["done"]
    S -.gagal sebelum switch.-> RS["Start lokal kembali<br/>record utuh, rolled_back=false"]
    U -.gagal sebelum switch.-> RS
    W -.gagal.-> RB["Rollback"]
    R -.gagal.-> RB
    PO -.gagal.-> RB
    PR -.gagal.-> RB
    DP -.gagal.-> RB
    V -.gagal.-> RB
    RB --> RBD["server_id=local + state/host_ports/compose_files pulih<br/>stage=agentifying_rollback<br/>container agent teardown preserve_volumes<br/>deploy+start lokal, state lokal ditarik"]
```

| Langkah | Yang berubah | Catatan |
|---|---|---|
| Stop lokal | container app lokal berhenti | awal downtime; gagal stop/push ⇒ start lokal kembali, **tanpa** switch |
| Push direktori penuh | snapshot `migration:<id>` `kind:files` = seluruh direktori app | `include_app_dir=true, include_volumes=false`; `.git` app repo ikut, app compose dikecualikan; `skipped`/snapshot kosong ⇒ `assertFilesTransferred()` fail-fast |
| Switch | satu `AppStore::update`: `server_id` agent, `status=unknown`, `stage=agentifying`, `containers=[]`, `host_ports` dihapus | metadata (`container_prefix`, `primary_*`, domain, SSL, `limits`, `env`, `repo_url`) **dipertahankan** |
| Hapus container lokal | container project lokal dihapus dari Engine | `force=true`, `removeVolumes=false`, **tanpa** hapus network; named volume tetap dipakai project agent |
| Port + compose_files | `compose_files` gaya agent (`base → reset/ports → names → limits → override lain → env`), `host_ports` dari rentang server agent | rencana dihitung ulang **di dalam lock** dari dokumen app **sebelum** switch; override port dibangkitkan `AgentArtifactPackager` di agent |
| Pull di agent | direktori app agent terisi (`--target /`, tanpa `--delete`) | `assertFilesTransferred()` fail-fast bila agen lama mengabaikan `include_app_dir` ⇒ **rollback** |
| Deploy agent | container + vhost agent dibuat | vhost memakai host port **baru** dari rentang server agent |
| Verifikasi | `status=running` wajib; `syncHostPorts()` menyelaraskan metadata dengan port terpublish | toleran protokol (UDP dipertahankan); host berbeda ⇒ metadata mengikuti kenyataan + **warning** vhost mungkin perlu ditulis ulang/reload |
| Remap backup | kunci `{volume}` → `{serverId}::{volume}` | target yang sudah ada **tidak ditimpa**; `app_mismatch` dihormati; kegagalan = warning, bukan rollback |

**Rollback.** Sebelum switch: app lokal di-start kembali, record utuh (`rolled_back=false`). Setelah switch: `server_id=local`, field state + `host_ports` + `compose_files` lama dipulihkan, `stage=agentifying_rollback`, container agent dibersihkan **tanpa volume**, app di-deploy + di-start lokal, lalu state lokal ditarik (fallback: dibaca dari Engine). Bila state belum tersalin ⇒ `status=unknown` + warning; app **tidak** dibiarkan mati. Direktori app lokal **tidak** dihapus.

> **DILARANG — menghapus volume project saat `agentify` maupun rollback.** **Gejala**: setelah agentify (atau setelah rollback yang "merapikan" container), app agent/lokal kehilangan seluruh data (database, unggahan). **Sebab**: named volume project **bukan** objek migrasi — ia satu-satunya salinan data app dan dipakai ulang project compose dengan nama yang sama di daemon yang sama; snapshot `agentify` hanya memuat **berkas direktori app**. Pembersihan container agent saat rollback memakai `AgentDeployer::teardown()` dengan daftar volume project sebagai `preserve_volumes` (bukan `-v`); bila daftar volume tak terbaca, teardown **sengaja tidak dijalankan** (lebih aman meninggalkan container daripada menebak). **Penangkal**: **DILARANG** menjalankan `docker compose down -v`/`docker volume rm` pada project app kapan pun selama/setelah agentify; bersihkan container secara manual **tanpa** `-v`. Detail: [`09-gotcha-multiserver.md`](./09-gotcha-multiserver.md) #94.

> **GOTCHA — agen lama tanpa `include_app_dir`: pull `skipped` terjadi SETELAH switch ⇒ rollback penuh.** **Gejala**: app legacy hilang dari host lokal (container dihapus), lalu agentify selesai `failed` dengan pesan "agent kemungkinan masih versi lama (belum mendukung include_app_dir)" dan app kembali berjalan di `local`. **Sebab**: `AgentVersionGate` hanya memeriksa op `migration_pull` ada di capability registry; field `include_app_dir` **tidak** punya gate, jadi agen lama menerima payload sah lalu menjalankan mode bind-only (app tanpa `volumes:` ⇒ `skipped`/snapshot kosong). **Penangkal**: perbarui kode agent + **Test connection** sebelum agentify; uji satu app lebih dulu; jangan menormalkan `skipped` sebagai hasil wajar. Detail: #96.

> **GOTCHA — app repo Git membawa `.git`; ukuran snapshot = seluruh direktori app.** **Gejala**: push/pull agentify memakan waktu jauh lebih lama dari perkiraan dan repo migrasi membengkak; downtime memanjang. **Sebab**: mode direktori penuh memuat semua isi direktori app — app repo Git **termasuk riwayat `.git`**, plus `node_modules`/`.next`/`vendor` bila ada (hanya app mode compose yang `.git`-nya dikecualikan). **Penangkal**: perhitungkan ruang/waktu sebelum menjalankan; **DILARANG** membuang `.git` demi menghemat (deploy/rebuild agent menolak direktori tanpa remote `.git`, #91). Detail: #95.

> **WAJIB — verifikasi SSL & vhost di agent secara manual.** Sertifikat **tidak** dipindahkan oleh agentify. Pada host yang sama berkas certbot host biasanya sudah ada dan vhost ditulis agent, tetapi vhost memakai host port **baru** (rentang server agent ≠ rentang `local`). Uji `curl` per domain + reload Nginx agent setelah verifikasi; lihat warning `host_ports disesuaikan …` di rekaman run.

**Batasan.** UI agentify & finalize/pembersihan artefak lokal belum ada (CLI-only). `origin=folder`/`imported` ditolak; bind di luar direktori app ditolak **di preflight** (`MigrationFiles::assertMovable()`), termasuk pada `--dry-run`. **Preflight ketersediaan direktori app agent (`POST /apps/check`) tidak dipanggil** — direktori stale di root app agent baru terdeteksi saat pull/deploy (⇒ rollback). Alokasi host port antar-app hanya dijaga **lock per app**: dua agentify app berbeda yang berjalan bersamaan dapat menghitung port dari snapshot `apps` yang sama, jadi jalankan **berurutan**. Belum ada gate kapabilitas `include_app_dir`/`include_volumes` (SPECS §12).

**Pengujian**: `tests/AgentifyServiceTest.php` (alur sukses: direktori penuh tanpa volume, urutan langkah, port dari rentang agent, metadata dipertahankan; bind luar ditolak sebelum stop; app non-legacy ditolak tanpa I/O; bukti same-host menolak volume berbeda & galat konektivitas dibedakan; deploy gagal ⇒ rollback + container agent tanpa volume; pull `skipped` ⇒ fail-fast + rollback; `syncHostPorts` + warning; `--dry-run` nol tulis/hapus; sibuk/lock konkuren ⇒ `skipped`; setup lock ⇒ konfigurasi; remap backup tidak menimpa target), `tests/CliRelocateClaimTest.php` (usage `agentify`, tanpa `--app` ⇒ exit 2, app tak dikenal ⇒ exit 2).
