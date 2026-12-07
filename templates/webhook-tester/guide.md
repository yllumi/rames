## Ringkasan

Webhook Tester adalah *request bin* self-hosted: penangkap dan inspektur
webhook untuk pengujian integrasi. Aplikasi berjalan sebagai satu container
(FastAPI + SQLite) tanpa akun, tanpa database eksternal, dan tanpa layanan
pihak ketiga. Setiap *bin* memberi URL unik `/hook/<id>`; request yang masuk
ditampilkan real-time (method, path, query, header, body) lewat SSE, dan respons
HTTP dapat dikustomisasi untuk menguji perilaku retry di sisi pengirim.

## Yang disiapkan template

| Item | Nilai |
|------|-------|
| Service | `webhook-tester` |
| Image | `ghcr.io/webhooker-eu/webhook-tester:0.1.0` (multi-arch amd64 + arm64) |
| Port container | `8080` (di-proxy Rames ke domain/subdomain app) |
| Named volume | `webhook-tester-data` → `/data` (SQLite + seluruh request) |
| Healthcheck | `GET http://127.0.0.1:8080/healthz` (image juga punya HEALTHCHECK bawaan) |

Hanya ada satu service — tidak ada database atau worker terpisah.

## Variabel environment

| Key | Default | Keterangan |
|-----|---------|------------|
| `MAX_BODY_BYTES` | `1048576` | Batas body request yang disimpan (1 MB). Body lebih besar tidak disimpan penuh. |
| `MAX_REQUESTS_PER_BIN` | `200` | Jumlah maksimum request per URL; request tertua dibuang saat batas terlampaui. |
| `BIN_TTL_HOURS` | `168` | URL (beserta request-nya) dihapus otomatis setelah **168 jam tanpa request baru**. Isi `0` untuk menonaktifkan kedaluwarsa. |
| `FORWARDED_ALLOW_IPS` | `*` | Daftar reverse proxy tepercaya untuk header `X-Forwarded-For`. Rames mem-proxy lewat Nginx host sehingga koneksi masuk dari gateway Docker; `*` membuat IP klien asli tercatat. Hanya memengaruhi IP yang ditampilkan. |

Semua variabel punya default, jadi tidak ada yang wajib diisi saat create.
Nilai dapat diubah kapan saja lewat tab **Environment**, lalu **Deploy Ulang**.

## Alur pakai

1. Buka domain/subdomain app.
2. Buat bin baru dari halaman utama; aplikasi menampilkan URL unik
   `https://<domain app>/hook/<id>`.
3. Salin URL tersebut ke penyedia layanan yang mengirim webhook.
4. Picu event dari penyedia (atau kirim manual dengan `curl`) — request muncul
   di halaman bin secara real-time lewat SSE, tanpa perlu refresh.
5. Klik request untuk memeriksa method, path, query, header, dan body.
6. Atur respons kustom (status, `Content-Type`, body) bila ingin menguji apakah
   pengirim melakukan retry pada status non-2xx.
7. Request lama terhapus otomatis mengikuti `MAX_REQUESTS_PER_BIN` dan
   `BIN_TTL_HOURS`.

Endpoint yang tersedia pada port yang sama: `POST /api/bins`,
`GET /api/bins/{id}`, `GET /api/bins/{id}/requests`,
`GET /api/bins/{id}/stream` (SSE), dan `ANY /hook/{id}`.

## Akses & domain

- Port container yang di-proxy Rames: `8080`.
- Port host yang dipublikasikan **bukan** 8080: dashboard mengalokasikan host
  port dari rentang `PORT_RANGE_*` (default `30000`–`30999`) lalu
  me-reverse-proxy ke domain/subdomain app.
- Aktifkan **SSL** pada app agar URL yang disalin ke penyedia berbentuk
  `https://…` (banyak penyedia menolak endpoint webhook non-HTTPS).
- Karena Nginx host yang mem-proxy, `FORWARDED_ALLOW_IPS=*` membuat kolom IP
  menampilkan IP klien asli, bukan IP gateway Docker.

## Peringatan keamanan

- **Tidak ada autentikasi.** Siapa pun yang dapat membuka instance dapat membuat
  URL baru, dan siapa pun yang mengetahui `/hook/<id>` dapat membaca request
  yang masuk ke URL itu. Jangan mengekspos instance ini ke internet publik
  tanpa lapisan autentikasi di depannya.
- Bila harus publik, minimal batasi akses ke UI dan `/api/*` (mis. basic auth
  atau allowlist IP pada reverse proxy). `/hook/*` harus tetap terbuka agar
  pengirim webhook dapat menjangkau URL-nya.
- Jangan mengirim data sensitif (kredensial, token, PII) ke URL yang tidak
  dikendalikan; isi request tersimpan apa adanya di SQLite.
- Pengaturan retensi (`MAX_REQUESTS_PER_BIN`, `BIN_TTL_HOURS`) membatasi umur
  data, tetapi **bukan** pengganti kontrol akses.

## Batas retensi

- `MAX_REQUESTS_PER_BIN` (default `200`): request tertua dibuang saat jumlah
  request pada satu URL melewati batas.
- `MAX_BODY_BYTES` (default `1048576`): body di atas 1 MB tidak disimpan penuh.
- `BIN_TTL_HOURS` (default `168` = 7 hari): URL beserta request-nya dihapus
  otomatis bila tidak ada request baru selama jangka waktu ini (berbasis
  inaktivitas, bukan umur absolut); `0` menonaktifkan kedaluwarsa (data tumbuh
  terus).

## Backup

- Seluruh data (database SQLite `webhook-tester.db` dan request yang tertangkap)
  berada di volume `webhook-tester-data` (`/data`). Sertakan volume ini pada
  strategi backup Rames.
- Untuk snapshot yang konsisten, hentikan app lebih dulu sebelum menyalin isi
  `/data` (SQLite memakai WAL); sertakan berkas `-wal`/`-shm` bila ada.
- Named volume di-scope per app (nama project compose = nama app), jadi aman
  dipakai banyak app sekaligus.

## Update

1. Periksa tag baru di halaman rilis proyek.
2. Ubah baris `image:` pada tab **Compose** (mis. `:0.1.0` → tag rilis berikutnya
   yang sudah diverifikasi).
3. Klik **Deploy Ulang**. Tag baru akan ditarik saat deploy.
4. Bila tetap memakai tag yang sama dan upstream mengganti digest-nya, tarik
   ulang image lewat tab **Template** halaman Config, lalu **Deploy Ulang**.

## Catatan

- Template mem-pin `0.1.0` (bukan `latest`) agar deploy reprodusibel dan tidak
  berubah diam-diam. Image tersedia untuk `linux/amd64` dan `linux/arm64`.
- Container berjalan sebagai user non-root `appuser` dengan `/data` miliknya;
  tidak ada `user:` yang perlu ditulis.
- Dokumentasi resmi:
  [webhooker-eu/webhook-tester](https://github.com/webhooker-eu/webhook-tester)
