# ARCHITECTURE.md — Rames (Deploy Dashboard)

Dokumen ini menjelaskan **struktur kode** dan **cara kerja** Rames. Untuk spesifikasi kebutuhan produk lihat [`SPECS.md`](./SPECS.md); untuk instalasi, konfigurasi, dan operasional lihat [`DETAILS.md`](../DETAILS.md).

Dokumen dipecah per bagian di folder [`ARCHITECTURE/`](./ARCHITECTURE/): setiap file memuat satu bagian atau satu kelompok alur. **Nomor section** (mis. §5.18) yang dipakai di komentar kode, SPECS, dan DETAILS merujuk ke judul bagian pada file-file tersebut — pertahankan nomornya saat menyunting.

## Peta Dokumen

| Bagian | Cakupan | File |
|---|---|---|
| 1 | Ringkasan komponen inti dan dua peran runtime (`dashboard`/`agent`) | [`01-ringkasan.md`](./ARCHITECTURE/01-ringkasan.md) |
| 2 | Diagram arsitektur host, container, dan multi-server | [`02-diagram-arsitektur.md`](./ARCHITECTURE/02-diagram-arsitektur.md) |
| 3 | Mode menjalankan (`RAMES_MODE`) dan environment runtime | [`03-mode-menjalankan.md`](./ARCHITECTURE/03-mode-menjalankan.md) |
| 4.1 | Lapisan HTTP — `app/controller/` (peta controller per domain §4.1a) | [`04-01-layer-http-controller.md`](./ARCHITECTURE/04-01-layer-http-controller.md) |
| 4.2 | Middleware — `app/middleware/` | [`04-02-middleware.md`](./ARCHITECTURE/04-02-middleware.md) |
| 4.3 | Lapisan bisnis — `app/library/` | [`04-03-layer-bisnis-library.md`](./ARCHITECTURE/04-03-layer-bisnis-library.md) |
| 4.4 | Background worker — `cli/deploy.php` | [`04-04-background-worker.md`](./ARCHITECTURE/04-04-background-worker.md) |
| 4.5 | Storage (SQLite, JSON runtime, berkas) | [`04-05-storage.md`](./ARCHITECTURE/04-05-storage.md) |
| 4.6 | View & aset statis — `app/view/` + `public/` | [`04-06-view-dan-aset.md`](./ARCHITECTURE/04-06-view-dan-aset.md) |
| 4.7 | Skrip host & bootstrap | [`04-07-skrip-host-bootstrap.md`](./ARCHITECTURE/04-07-skrip-host-bootstrap.md) |
| 5.1–5.4 | Siklus hidup app: create (git/compose/template — target wajib server agent), impor project compose eksternal (monitor/read-only), rebuild, stop/start, delete; mode folder project **ditarik** (§5.46) | [`05-01-siklus-hidup-app.md`](./ARCHITECTURE/05-01-siklus-hidup-app.md) |
| 5.5–5.5b | Autentikasi, profil (ubah password self-service), dan verifikasi dua langkah / 2FA TOTP | [`05-02-autentikasi-profil.md`](./ARCHITECTURE/05-02-autentikasi-profil.md) |
| 5.6–5.6e | Custom domain (utama + domain tambahan/alias), SSL per domain/slot, rute proxy, subdomain, batas unggah Nginx per app, rebase subdomain + handover domain lama saat migrasi (redirect parkir 301), **guard SSL host-local** (`SslStateGuard`: slot `active` tanpa sertifikat dinonaktifkan sebelum vhost ditulis) | [`05-03-domain-ssl-subdomain.md`](./ARCHITECTURE/05-03-domain-ssl-subdomain.md) |
| 5.7–5.10 | Rollback, network, terminal, kepemilikan & sharing | [`05-04-rollback-network-terminal-sharing.md`](./ARCHITECTURE/05-04-rollback-network-terminal-sharing.md) |
| 5.11–5.12b | Log container/deploy, batalkan build, nama container, batas resource, port container | [`05-05-log-deploy-container-limits.md`](./ARCHITECTURE/05-05-log-deploy-container-limits.md) |
| 5.13–5.15c | Monitoring (host & per-app), self-update dashboard, backup volume, backup **state dashboard** ke repo restic terpisah + **restore state ke server baru** (relokasi fase 1–2) + **reconcile status app pasca-restore** (read-only, tanpa job) | [`05-06-monitoring-update-backup.md`](./ARCHITECTURE/05-06-monitoring-update-backup.md) |
| 5.16–5.20 | File manager, Adminer, billing, SQLite, tarik image template | [`05-07-files-database-billing-sqlite-template.md`](./ARCHITECTURE/05-07-files-database-billing-sqlite-template.md) |
| 5.21–5.26 | Multi-server inti: onboarding, create di agent, job async, artefak, registry | [`05-08-multiserver-core.md`](./ARCHITECTURE/05-08-multiserver-core.md) |
| 5.21a | Onboarding via Ansible (opsional) — pembungkus `ops/ansible/`, guard produksi | [`05-09-multiserver-operasional.md`](./ARCHITECTURE/05-09-multiserver-operasional.md) |
| 5.21b | Provisioning dari dashboard (opsi B) — kunci bersama `rames-agent-key`, job `provision_jobs`, TOFU host key, helper container Ansible, auto-register | [`05-09-multiserver-operasional.md`](./ARCHITECTURE/05-09-multiserver-operasional.md) |
| 5.27–5.35a | Multi-server operasional: Nginx/SSL, log/terminal, file, monitor, DB/network/volume, backup, versi agen & status job update agen, pemeliharaan host Docker (pool alamat & prune network) | [`05-09-multiserver-operasional.md`](./ARCHITECTURE/05-09-multiserver-operasional.md) |
| 5.36–5.46 | SSL AJAX, env per app, domain parking (sejak Fase 5c **wajib di server agent**, legacy `local` read-only — §5.38a), installer, branding, tema, rekam error, antrean aktivasi SSL, API eksternal + dokumentasi OpenAPI, mode **Folder project** (**ditarik** — legacy read-only) | [`05-10-fitur-lain.md`](./ARCHITECTURE/05-10-fitur-lain.md) |
| 5.47 | Adopsi server lama sebagai agent & **claim** app (relokasi fase 3): op `adopt`, `GET /inventory/apps`, dua jalur kegagalan claim, capability dari registry; **reconcile** state app agent tanpa job | [`05-09-multiserver-operasional.md`](./ARCHITECTURE/05-09-multiserver-operasional.md) |
| 5.48 | Migrasi app antar-server beserta data (relokasi fase 4a): repo restic migrasi **global** di Config → Restic & S3 (didorong + di-`init` ke semua agent) + repo backup volume per server agent di detail server (fail-fast), op `migration_push`/`migration_pull`, alur stop→push→switch→deploy→pull→remap backup, rollback, lock & exit code; **UI** `MigrationLauncher` + `MigrationController` (ability `migrate`, worker detached, polling status) | [`05-09-multiserver-operasional.md`](./ARCHITECTURE/05-09-multiserver-operasional.md) |
| 5.48a | **Domain lama pasca-migrasi**: rebase `subdomain` FQDN → label + **reset semua slot SSL** saat switch (sertifikat host-local), preflight memakai domain baru, hapus vhost sumber + redirect parkir 301, CLI `normalize-domains` + `--rewrite-vhosts` (pemulihan vhost/reload, idempoten, exit 0/1/2) | [`05-09-multiserver-operasional.md`](./ARCHITECTURE/05-09-multiserver-operasional.md) |
| 5.49 | Konsolidasi app agent → `local` pada host/daemon yang sama (`localize`) — **DINONAKTIFKAN** (CLI exit 2). Referensi implementasi: bukti same-host, push files-only seluruh direktori app, remap backup, rollback; arah resmi: **`agentify`** (§5.51) | [`05-09-multiserver-operasional.md`](./ARCHITECTURE/05-09-multiserver-operasional.md) |
| 5.50 | **Kebijakan penempatan app** (Fase 5a): dashboard = control plane, create/migrate hanya ke server `kind=agent`, scope `local` legacy read-only (aksi izin/larangan), konsekuensi pemindahan dashboard = state saja, dua root app, larangan gate di worker agent | [`05-08-multiserver-core.md`](./ARCHITECTURE/05-08-multiserver-core.md) |
| 5.51 | **Agentify** app legacy `local` → server agent pada host/daemon yang sama (Fase 5b): `AgentifyService` + `RelocationSupport`, bukti same-host, urutan stop→push→switch→hapus container→port→pull→deploy→verifikasi→remap backup, rollback tanpa menghapus volume, larangan `down -v`, exit 0/1/2 | [`05-09-multiserver-operasional.md`](./ARCHITECTURE/05-09-multiserver-operasional.md) |
| 5.52 | **Domain parkir di server agent** (Fase 5c): target wajib `kind=agent`, legacy `local` read-only + hapus record, op job `parked_nginx_write|parked_nginx_remove|parked_ssl_issue|parked_ssl_revoke` (target id entri `pd_`+12 hex, payload penanda tanpa path/kredensial), capability gate (501 + rollback vs fail-fast), eksekusi `ParkedNginxOps` di host agent (vhost `write`/`remove`; sertifikat `issueSsl` + `revoke` **cert-only**) | [`05-08-multiserver-core.md`](./ARCHITECTURE/05-08-multiserver-core.md) |
| 5.53 | **Domain lama setelah app pindah server** (routing, bukan penempatan): redirect = entri Domain Parkir di server sumber, DNS lama wajib tetap ke sumber, sumber `local` tidak didukung, migrasi baru otomatis vs CLI `normalize-domains` untuk data lama | [`05-08-multiserver-core.md`](./ARCHITECTURE/05-08-multiserver-core.md) |
| 6 | Keputusan teknis penting | [`06-keputusan-teknis.md`](./ARCHITECTURE/06-keputusan-teknis.md) |
| 7 | Keamanan | [`07-keamanan.md`](./ARCHITECTURE/07-keamanan.md) |
| 8 | Batasan dan future work | [`08-batasan-future-work.md`](./ARCHITECTURE/08-batasan-future-work.md) |
| GOTCHA-1 | Jebakan multi-server (F0–F4) | [`09-gotcha-multiserver.md`](./ARCHITECTURE/09-gotcha-multiserver.md) |
| GOTCHA-2 | Jebakan tema tampilan (mode gelap) | [`10-gotcha-tema.md`](./ARCHITECTURE/10-gotcha-tema.md) |

> Panduan implementasi API eksternal (untuk aplikasi lain / agen AI): [`API.md`](./API.md). Isinya turunan dari `OpenApiSpec::build()` — setiap endpoint baru wajib muncul di keduanya.

## Cara Menjaga Dokumen

- Perubahan perilaku wajib memperbarui file bagian yang tepat (bukan hanya index ini).
- Jangan mengubah nomor section yang sudah dirujuk kode/SPECS; tambahkan subsection baru bila perlu.
- Jebakan baru dicatat sebagai **GOTCHA/WAJIB/DILARANG** di file bagian terkait atau di `09-gotcha-multiserver.md`.
