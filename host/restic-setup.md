# Panduan Setup Backup Volume ke S3 (restic)

Halaman ini memandu menyiapkan backup volume Docker ke object storage S3 memakai
**restic** (inkremental + dedup + terenkripsi). Fitur ini **terpisah** dari snapshot
basis data dashboard (SQLite, SPECS §8i), dari **backup state dashboard** yang
memakai repo restic kedua (bagian 9 di bawah, SPECS §8m), dan dari **repo migrasi
aplikasi antar-server** yang kini **global** dan diatur dari **Config → tab Restic
& S3** (`/nginx?tab=restic`) — jangan mencampur konfigurasinya.

> **Cara utama dari dashboard (tanpa menyunting `.env` + recreate):**
> - **Server agent**: repo **backup volume** per server diatur di **form detail
>   server agent** (`/servers/{id}`, panel *Backup volume — Restic & S3*). Saat
>   disimpan, dashboard mengecek kredensial + meng-`init` repo di agent itu
>   (fail-fast: gagal ⇒ berkas agent di-rollback dan simpan server dibatalkan).
>   Agent menulis `secrets/agent-volume-restic.env` (0600) +
>   `database/restic/password` (0600), dibaca ulang tiap operasi restic **tanpa
>   recreate** dan **menang** atas env.
> - **Repo migrasi app antar-server**: **satu repo global untuk semua server
>   agent**, diatur sekali di **Config → Restic & S3** (`POST /nginx/restic`).
>   Menyimpan Config mendorong konfigurasi + menjalankan `init` idempoten + probe
>   ke semua server agent (`secrets/agent-restic.env` + `database/restic/migration-password`).
> - **Dashboard lokal & fallback env manual** (bagian 2–5 di bawah) tetap
>   didukung untuk repo volume dashboard (`RESTIC_REPOSITORY`) dan sebagai
>   fallback bila konfigurasi dashboard tidak dipakai.

> **Penting — ada DUA rahasia berbeda (jangan tertukar):**
> 1. **Kredensial S3** (`AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY`) — di `.env`
>    (dashboard lokal/fallback) atau di form dashboard (agent).
> 2. **Passphrase restic** — kunci enkripsi isi repo, disimpan di **file**
>    `database/restic/password`. **Bila passphrase ini hilang, semua backup tidak
>    bisa dipulihkan.**
>
> Repo **state dashboard** (bagian 9) dan **repo migrasi** memakai passphrase
> **terpisah**.

---

## Prasyarat

- Image dashboard memuat binary `restic`. Pada instalasi lama, rebuild dulu:
  ```bash
  docker compose up -d --build
  docker exec rames-webman restic version   # bukti restic tersedia
  ```
- Service dashboard di `docker-compose.yml` tetap punya blok `dns:` (dipakai helper
  restic agar bisa me-resolve endpoint S3 bila `resolv.conf` host bermasalah).

## 1. Siapkan bucket & kredensial S3

- Sediakan bucket S3 dan satu **access key**. Beri izin pada bucket/prefix:
  `s3:ListBucket`, `s3:PutObject`, `s3:GetObject`, `s3:DeleteObject`, `s3:GetBucketLocation`.
- Tentukan **prefix** untuk repo (mis. `rames`).

## 2. Isi variabel di `.env` (dashboard lokal / fallback manual)

> Untuk **server agent**, konfigurasi repo volume sebaiknya diisi dari **detail
> server** di dashboard (lihat catatan di atas) — nilai ditulis ke
> `secrets/agent-volume-restic.env` dan berlaku tanpa recreate. Langkah `.env`
> di bawah dipakai untuk dashboard lokal atau bila memilih env fallback.

Tambahkan (contoh; ganti sesuai provider/region Anda):

```dotenv
RESTIC_REPOSITORY=s3:https://s3.amazonaws.com/<BUCKET>/rames
AWS_ACCESS_KEY_ID=AKIA...
AWS_SECRET_ACCESS_KEY=...
AWS_DEFAULT_REGION=ap-southeast-1
# RESTIC_PASSWORD_FILE biarkan kosong → otomatis {proyek}/database/restic/password
```

> **Jangan** menyematkan kredensial di dalam nilai `RESTIC_REPOSITORY` (nilai repo
> masuk argv proses helper dan terlihat di `ps`). Cukup endpoint + bucket + prefix.

## 3. Buat file passphrase restic

Passphrase **bukan** kredensial S3 — ini kunci enkripsi repo. Buat sekali dan
**simpan salinannya di tempat aman** (password manager):

```bash
mkdir -p database/restic && chmod 700 database/restic
openssl rand -base64 32 > database/restic/password
chmod 600 database/restic/password
```

Folder `database/restic/` sudah gitignored — jangan pernah di-commit.

## 4. Terapkan konfigurasi ke container

Perubahan `.env` butuh recreate container:

```bash
docker compose up -d
docker exec rames-webman sh -c 'echo "$RESTIC_REPOSITORY | $AWS_DEFAULT_REGION | ${AWS_ACCESS_KEY_ID:+key-ok}"'
```

## 5. Inisialisasi repo restic (sekali saja)

> Repo backup volume **server agent** di-`init` **otomatis** (idempoten) saat form
> detail server disimpan; repo migrasi global di-`init` di semua agent saat
> **Config → Restic & S3** disimpan. Langkah manual di bawah hanya untuk dashboard
> lokal atau fallback env.

Repo harus di-`init` sebelum dipakai:

```bash
docker exec -w "$PWD" rames-webman sh -c \
  'restic --repo "$RESTIC_REPOSITORY" --password-file "$PWD/database/restic/password" init'
```

Verifikasi koneksi (harus mencetak `no snapshots`/`0 snapshots`, bukan error):

```bash
docker exec -w "$PWD" rames-webman sh -c \
  'restic --repo "$RESTIC_REPOSITORY" --password-file "$PWD/database/restic/password" snapshots'
```

## 6. Pasang timer harian (host)

Timer host menjalankan backup tiap hari (02:30) lewat `host/backup.sh`:

```bash
cd ~/rames && sudo ./host/install.sh
systemctl list-timers | grep volume-backup
```

## 7. Jalankan & verifikasi

- **Backup sekarang** (per volume) atau seluruhnya:
  ```bash
  docker exec rames-webman php cli/backup.php run
  ```
- Buka halaman **Backup**, klik **Segarkan status** untuk memuat katalog, lalu cek
  snapshot/riwayat. Status run: `runtime/backup/status.json`, log
  `runtime/logs/backup/*.log`.

## 8. Memilih volume yang dibackup berkala

- Kolom **Berkala** di halaman Backup menentukan volume mana yang ikut run harian.
- **Default OFF** untuk volume yang **belum pernah** ter-backup (opt-in); volume
  yang sudah punya snapshot otomatis diaktifkan.
- Hanya **admin** yang bisa mengubah kolom ini.

---

## 9. Repo state dashboard (terpisah)

Selain repo volume di atas, Rames punya **repo restic kedua** untuk *state dashboard*
(fase 1 relokasi): SQLite `rames.sqlite`, env app, deploy key, branding, `.env`,
sertifikat, dan opsional `apps/`. Repo ini **wajib berbeda** dari
`RESTIC_REPOSITORY` — atur lewat `RESTIC_STATE_REPOSITORY` +
`RESTIC_STATE_PASSWORD_FILE` (passphrase **berbeda**, salinannya simpan **di luar
server**). Backup state berjalan **di dalam container dashboard** (bukan helper),
dipicu timer host `state-backup.timer` harian **03:15**, dan **tidak** memuat named
volume app.

```bash
docker exec rames-webman php cli/relocate.php init          # sekali, idempoten
docker exec rames-webman php cli/relocate.php inspect       # daftar snapshot state
```

Spesifikasi lengkap: `docs/SPECS.md` §8m (restore: §8m.13). Langkah instalasi &
perubahan timeout wrapper host: `DETAILS.md` bagian **Backup state dashboard ke S3
(relokasi)**; prosedur pemulihan: `DETAILS.md` bagian **Restore dashboard ke server
baru (relokasi)**.

**Restore dijalankan di server TUJUAN dan memakai passphrase repo STATE** (berkas yang
dirujuk `RESTIC_STATE_PASSWORD_FILE` — **bukan** `database/restic/password` milik repo
volume, dan berkas itu justru dilindungi dari penimpaan saat restore). Urutannya:
`docker compose stop webman` → `docker compose run --rm --no-deps webman php
cli/relocate.php restore --snapshot=latest` → `docker compose start webman`. Restore
tidak menulis vhost Nginx; app harus di-deploy ulang. Claim server lama sebagai agent &
migrate otomatis **belum ada** (fase 3+).

---

## Troubleshooting

| Gejala | Sebab | Solusi |
|---|---|---|
| Halaman Backup macet di **"Memuat …"** | Halaman memuat dari **cache**; data live hanya saat run/Segarkan | Klik **Segarkan status** (admin) atau tunggu run berikutnya |
| `Access Denied` pada `Stat(<config/>)` | Kredensial salah/region salah, atau env-file berkutip (bug lama) | Perbaiki kredensial di detail server (agent) / Config → Restic & S3 (migrasi), atau `AWS_*` di `.env` tanpa kutip lalu `docker compose up -d` (dashboard lokal/fallback) |
| `Fatal: unable to open config file … repository does not exist` | Repo belum di-`init` | Simpan ulang detail server (volume agent) / Config → Restic & S3 (migrasi) agar `init` otomatis dijalankan, atau jalankan langkah **5** (`restic init`) untuk dashboard lokal/fallback |
| Simpan form server gagal: "Gagal memeriksa/menginisialisasi repo backup volume di agent" | Repo backup volume agent tidak dapat dijangkau/di-`init` dengan kredensial itu | Perbaiki repository/region/kredensial di panel *Backup volume* (agent), pastikan repo berbeda dari repo migrasi, lalu simpan ulang — simpan server dibatalkan sampai repo siap |
| `restic: not found` di dalam container | Image belum memuat restic | Rebuild: `docker compose up -d --build` |
| `Export gagal (exit 127): sh: --host=... not found` | Volume non-DB keliru terdeteksi sebagai container DB | Sudah diperbaiki (deteksi sadar-kapabilitas) — perbarui kode & **Segarkan status** |
| Helper restic gagal resolve endpoint S3 | Helper `docker run` tak mewarisi DNS dashboard | Pastikan blok `dns:` di service dashboard tetap ada |
| Restore **dump** (DB) gagal setelah app dihapus | Import dump butuh container DB hidup | Buat ulang app (nama sama) lalu restore, atau unduh SQL-nya |

## Keamanan

- **Jangan** commit `.env` atau `database/restic/password`.
- Kredensial S3 tidak pernah masuk argv/log/JSON (diteruskan ke helper lewat env-file
  sementara `0600`); passphrase hanya lewat `--password-file` yang di-mount `:ro`.
- Restore bersifat **destruktif** (isi volume ditimpa) dan hanya untuk pemilik app
  (ability `restore`); operasi arsip & refresh status khusus **admin**.
- Retensi snapshot **per volume**, diatur **mode** di halaman `/backups` (kolom **Mode**):
  `snapshot` (default) menyimpan versi harian + pekanan (`VOLUME_BACKUP_KEEP_DAILY`,
  default `7`; `VOLUME_BACKUP_KEEP_WEEKLY`, default `4`; **tanpa** bulanan);
  `sync` hanya menyimpan **1 snapshot terbaru** (`restic forget --keep-last 1`) —
  snapshot lama dipangkas pada run berikutnya dan berkas yang dihapus dari volume
  ikut hilang dari snapshot. `VOLUME_BACKUP_KEEP_MONTHLY` **tidak dipakai** untuk
  backup volume (bulanan hanya milik backup DB dashboard, `DB_BACKUP_KEEP_MONTHLY`).
