## Ringkasan

GlitchTip adalah layanan *error tracking* self-hosted yang kompatibel dengan
protokol Sentry. Aplikasi mengirim error/exception ke GlitchTip lewat DSN, lalu
dashboard menampilkan daftar issue, jejak stack, release, sourcemap, dan uptime
monitor. Template ini menjalankan GlitchTip dalam satu container app
(`glitchtip/glitchtip`, `SERVER_ROLE=all_in_one` — web, worker, dan beat
sekaligus) dengan PostgreSQL 18 dan Valkey 9 internal.

## Yang disiapkan template

| Service | Image | Port container | Named volume → mount |
|---------|-------|----------------|----------------------|
| `web` | `glitchtip/glitchtip:7` | `8000` (di-proxy) | `uploads` → `/code/uploads` |
| `postgres` | `postgres:18` | — internal | `pg-data` → `/var/lib/postgresql` |
| `valkey` | `valkey/valkey:9` | — internal | — (cache/queue saja) |

- `web` menunggu `postgres` dan `valkey` sehat sebelum dijalankan.
- Postgres dijalankan dengan `-c max_locks_per_transaction=512` karena tabel
  partisi GlitchTip membutuhkan lock lebih banyak daripada nilai default.
- Volume Postgres dipasang di `/var/lib/postgresql` (bukan `.../data`) sebab
  image `postgres:18` menyimpan PGDATA di subdirektori induk tersebut.

## Variabel environment

| Key | Status | Keterangan |
|-----|--------|------------|
| `GLITCHTIP_DOMAIN` | **Wajib diisi** | URL publik lengkap **dengan skema**, mis. `https://glitchtip.example.com`. Harus sama dengan domain/subdomain app di Rames — dipakai untuk tautan di email, DSN, dan penentuan cookie `Secure`. Tidak mengatur `ALLOWED_HOSTS`/CSRF (lihat `ALLOWED_HOSTS`). |
| `ALLOWED_HOSTS` | Default `*` | Daftar hostname yang diterima (dipisah koma). Default `*` menerima semua Host dan membuat GlitchTip menulis peringatan di log; isi hostname app untuk hardening. |
| `SECRET_KEY` | Auto (`generate: secret`) | Kunci Django untuk sesi/token. Pakai nilai yang sama bila memakai volume lama. |
| `POSTGRES_PASSWORD` | Auto (`generate: secret`) | Password user PostgreSQL `glitchtip` (format hex). |
| `EMAIL_URL` | Default `consolemail://` | Default menulis email ke log container. Isi `smtp://user:pass@smtp.example.com:587` atau `smtps://...` agar email benar terkirim. |
| `DEFAULT_FROM_EMAIL` | Default `noreply@example.com` | Alamat pengirim email notifikasi. |
| `ENABLE_USER_REGISTRATION` | Default `True` | `True` agar user pertama bisa mendaftar. Setelah akun pertama dibuat, ubah ke `False`. |
| `GLITCHTIP_RETENTION_DAYS` | Default `90` | Umur penyimpanan event (hari) sebelum dibersihkan. |

## Setelah deploy

1. Tunggu status container sehat. Start pertama menjalankan migrasi database,
   jadi healthcheck baru hijau setelah sekitar 1-2 menit (`start_period` 90 detik).
2. Aktifkan SSL untuk app (tab Domain & SSL) lalu buka domain app.
3. Daftar akun pertama lewat halaman signup. User pertama **tidak** otomatis
   menjadi superuser Django.
4. Buat **Organization** dan **Project**. Pembuat organization pertama menjadi
   OWNER organization itu; organization berikutnya hanya bisa dibuat superuser
   (default `ENABLE_ORGANIZATION_CREATION=False`).
5. Buka project settings dan salin **DSN**, lalu pasang di aplikasi yang
   memakai Sentry SDK (`SENTRY_DSN` / `dsn` sesuai SDK). Kirim satu error uji
   untuk memastikan event masuk.
6. Setelah akun pertama dibuat, isi `ENABLE_USER_REGISTRATION=False` di tab
   Environment lalu **Deploy Ulang** agar tidak ada orang lain yang mendaftar.

> **Penting:** `GLITCHTIP_DOMAIN` wajib memakai skema (`https://…`) — tanpa
> skema container gagal start — dan sebaiknya sama persis dengan URL publik
> yang dipakai membuka dashboard (tanpa garis miring di akhir). Bila berbeda,
> tautan di email dan DSN menjadi salah. Membatasi hostname yang diterima
> dilakukan lewat `ALLOWED_HOSTS`, bukan variabel ini. Ubah env lalu Deploy
> Ulang bila domain berubah.

## Akses & domain

- Port container yang di-proxy Rames: `8000`.
- Health endpoint internal (tanpa auth): `GET /_health/` — dipakai healthcheck
  container, bukan untuk publik.
- Aktifkan SSL app. `GLITCHTIP_DOMAIN` memakai skema `https://` untuk menentukan
  cookie sesi `Secure` dan menyusun tautan/DSN publik.
- `ALLOWED_HOSTS` default `*` (semua Host). Setelah domain app diketahui, isi
  env ini dengan hostname app agar GlitchTip tidak lagi menulis peringatan
  "Restrict to known hostnames" dan header Host asing ditolak.

## Batas unggah Nginx

Upload sourcemap dan debug symbol dikirim sebagai body request besar. Nginx
host Rames default hanya menerima **1 MB**, sehingga unggahan dibalas `413`
sebelum mencapai container.

1. Buka tab **Domain & SSL** app, kartu **Batas Unggah Nginx**.
2. Isi minimal **40** MB (dokumentasi GlitchTip menyarankan
   `client_max_body_size 40M`), lalu simpan — Rames menerapkan ulang vhost app.
3. Direktif ditulis Rames di **server block** vhost app, sehingga mengalahkan
   nilai `client_max_body_size` di level `http { … }` host. Yang tetap bisa
   memotong hanyalah direktif di level `location` yang lebih spesifik pada
   config host di luar kendali dashboard — periksa dengan `nginx -T` bila
   unggahan masih `413` meski batas app sudah dinaikkan.

## Sumber daya

- Satu container `all_in_one` memakai sekitar **512 MB RAM** saat idle;
  worker dan beat berjalan di dalamnya.
- Disk tumbuh mengikuti jumlah event; retensi default 90 hari membatasi
  pertumbuhan, turunkan `GLITCHTIP_RETENTION_DAYS` bila perlu.
- Valkey menyimpan cache/queue sementara dan **tidak** menyimpan data penting.

## Backup

- Volume `pg-data`: seluruh issue, event, user, dan konfigurasi project.
- Volume `uploads`: sourcemap/debug symbol yang diunggah.
- Sertakan keduanya pada backup rutin. `SECRET_KEY` juga perlu disimpan —
  memakai nilai berbeda dengan database lama membuat sesi/token tidak valid.

## Update

1. Buka tab **Compose** app dan ubah tag image `glitchtip/glitchtip:7`
   (mis. ke major berikutnya) bila ingin naik versi.
2. Klik **Deploy Ulang**. Migrasi database berjalan otomatis saat container
   start; tunggu healthcheck hijau.
3. Tag `7` adalah tag major multi-arch (amd64 + arm64). Pin ke `7.0.0` bila
   butuh versi yang benar-benar tetap.

## Catatan keamanan

- Default autentikasi adalah akun lokal; GlitchTip juga mendukung SSO/OIDC
  (OpenID Connect, Google, GitHub, GitLab, Okta, dst.) lewat social app yang
  dikonfigurasi di server/organisasi — tidak aktif otomatis.
- Jangan biarkan `ENABLE_USER_REGISTRATION=True` setelah akun pertama dibuat —
  tanpa pembatasan tambahan siapa pun bisa membuat akun.
- Email default (`consolemail://`) hanya menulis ke log container; reset
  password tidak akan terkirim sampai `EMAIL_URL` diisi SMTP.
- Simpan `SECRET_KEY` dan `POSTGRES_PASSWORD` sebagai secret; jangan
  menempelkannya ke repositori.
- Bila mengisi `POSTGRES_PASSWORD` manual, hindari karakter `@ : / #` (dipakai
  mentah di `DATABASE_URL`); biarkan auto-generate kecuali perlu password
  tertentu. `SECRET_KEY` juga sebaiknya dibiarkan auto-generate (hex).

## Valkey opsional

Valkey dipakai untuk cache/queue. Untuk menghemat RAM, `VALKEY_URL` boleh
dikosongkan (cache dimatikan) dan service `valkey` dihapus manual dari tab
Compose. **Wajib** hapus juga entri `depends_on.valkey` pada service `web` —
tanpa itu `docker compose` menolak project karena bergantung pada service yang
tidak ada. Komposisi menjadi `web` + `postgres` saja; Deploy Ulang setelah
mengubah compose.

## Dokumentasi resmi

- [GlitchTip — Instalasi](https://glitchtip.com/documentation/install)
- [Compose contoh resmi](https://glitchtip.com/assets/compose.sample.yml)
