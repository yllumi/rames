<?php
declare(strict_types=1);

namespace app\library\Domain;

/**
 * Seam transport **aksi tulis domain parkir** ke host pemiliknya.
 *
 * Kebijakan fase 5c: seluruh aksi tulis domain parkir berjalan di server
 * **agent** (dashboard hanya control plane). Interface ini memisahkan
 * orkestrasi (`ParkedDomainManager`, `ParkedSslIssuer`) dari transportnya
 * sehingga:
 *
 *  - produksi memakai {@see \app\library\Deploy\AgentParkedOps} (job agent
 *    `parked_nginx_write|parked_nginx_remove|parked_ssl_issue|parked_ssl_revoke`);
 *  - unit test memakai implementasi palsu di `tests/` (tanpa HTTP/Docker/Nginx
 *    dan tanpa certbot).
 *
 * Kontrak galat: setiap method **melempar** `RuntimeException` dengan pesan
 * berbahasa Indonesia (penyebab + tindakan) bila host target menolak/gagal.
 * Pemanggil (`ParkedDomainManager`/`ParkedSslIssuer`) yang memutuskan rollback
 * dan bentuk pesan akhir — implementasi tidak menyentuh store.
 *
 * Implementasi **tidak boleh** menyimpan state lintas-request: entri selalu
 * dikirim sebagai argumen.
 */
interface ParkedVhostOps
{
    /**
     * Tulis/segarkan vhost entri + berkas konten HTML-nya, lalu reload Nginx
     * **di host target**.
     *
     * @param array<string,mixed> $entry entri store (`id`, `domain`, `mode`, `redirect_*`, `ssl_status`)
     * @param string|null         $html  isi halaman statis (mode `html`); `null` = tidak menulis berkas konten
     *
     * @throws \RuntimeException host target menolak/gagal
     */
    public function write(array $entry, ?string $html): void;

    /**
     * Hapus vhost entri + berkas kontennya, lalu reload Nginx di host target.
     *
     * @param array<string,mixed> $entry
     *
     * @throws \RuntimeException host target menolak/gagal
     */
    public function remove(array $entry): void;

    /**
     * Terbitkan (atau pertahankan) sertifikat entri **di host target**, tulis
     * ulang vhost ber-443, lalu reload Nginx di sana.
     *
     * Idempoten: host target melewati certbot bila sertifikat sudah ada.
     *
     * @param array<string,mixed> $entry
     * @param string|null         $html  isi konten (mode `html`) agar berkas di
     *                                   agent ikut tersinkron; `null` = biarkan
     * @return string|null tanggal kedaluwarsa sertifikat (ISO-8601) bila dilaporkan
     *
     * @throws \RuntimeException host target menolak/gagal
     */
    public function issueSsl(array $entry, ?string $html = null): ?string;

    /**
     * Cabut sertifikat entri di host target (best-effort oleh pemanggil).
     *
     * **Hanya** operasi sertifikat: vhost `_parked_{id}.conf`/symlink/berkas
     * konten **tidak boleh** ditulis atau dihapus di sini — vhost dikelola
     * {@see self::write()}/{@see self::remove()}. Pemanggil sudah menetapkan
     * keadaan vhost yang benar sebelum revoke (`delete()`: vhost dihapus dulu;
     * rename domain: vhost sudah memakai domain baru), sehingga menulis ulang
     * vhost di sini akan menghidupkan vhost basi / mengembalikan `server_name`
     * lama.
     *
     * @param array<string,mixed> $entry entri store (`domain` wajib; `id` hanya penanda)
     *
     * @throws \RuntimeException host target menolak/gagal
     */
    public function revokeSsl(array $entry): void;
}
