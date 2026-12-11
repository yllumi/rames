<?php
declare(strict_types=1);

namespace app\library\SSL;

use app\library\Deploy\AgentParkedOps;
use app\library\Domain\ParkedDomainContent;
use app\library\Domain\ParkedDomainValidator;
use app\library\Domain\ParkedTargetPolicy;
use app\library\Domain\ParkedVhostOps;
use app\library\Storage\ParkedDomainStore;
use Throwable;

/**
 * Penerbitan sertifikat Let's Encrypt untuk **domain parkir** (SPECS §8j).
 *
 * Fase 5c: penerbitan **tidak lagi** dijalankan di host dashboard. Kelas ini
 * adalah orkestrasi di control plane yang mendelegasikan seluruh pekerjaan
 * berat (certbot, tulis vhost 443, reload Nginx) ke host **pemilik entri**
 * lewat {@see ParkedVhostOps} — di runtime {@see AgentParkedOps} (job agent
 * `parked_ssl_issue`).
 *
 * Alur (dipanggil worker `cli/parked-ssl.php` dari antrean SSL; UI tidak
 * menunggu):
 *   validasi entri/domain → **gerbang kebijakan** (entri legacy `local`
 *   ditolak, bukan didiamkan) → job penerbitan di server agent → simpan
 *   `ssl_status='active'` + `ssl_expires_at` dari hasil agent (atau `failed` +
 *   `ssl_error`).
 *
 * Pemisahan tanggung jawab:
 * - **Kegagalan penerbitan/tulis config/reload di agent** ⇒ status `failed` +
 *   `ssl_error`, `ok=false` (UI menampilkan Retry). `ssl_expires_at` lama
 *   dipertahankan: sertifikat bisa saja sudah terbit di agent sebelum langkah
 *   berikutnya gagal, dan tanggal lama lebih informatif daripada kosong.
 * - **Penolakan kebijakan** (entri legacy server lokal) ⇒ status `failed` +
 *   pesan kebijakan; tidak ada job yang dikirim.
 *
 * Seluruh method **tidak pernah melempar** (`Throwable` ditangkap); pesan
 * berbahasa Indonesia: penyebab + tindakan perbaikan. Tidak ada secret yang
 * dibaca/ditulis di sini (kredensial certbot milik server agent).
 */
final class ParkedSslIssuer
{
    /**
     * @param ParkedVhostOps|null      $host    transport ke host pemilik entri
     *                                          (null ⇒ {@see AgentParkedOps})
     * @param ParkedDomainContent|null $content salinan konten HTML di control plane
     *                                          (dikirim agar berkas di agent ikut tersinkron;
     *                                          null ⇒ agent memakai berkasnya sendiri)
     */
    public function __construct(
        private readonly ParkedDomainStore $store,
        private readonly ?ParkedVhostOps $host = null,
        private readonly ?ParkedDomainContent $content = null,
    ) {
    }

    /**
     * Terbitkan (atau pertahankan) sertifikat untuk satu entri domain parkir.
     *
     * @param callable(string,string):void|null $logger pelapor progres; TIDAK
     *        dipanggil setelah status final (`active`/`failed`) tersimpan.
     * @return array{ok:bool,error:string,domain:string}
     */
    public function issue(string $id, ?callable $logger = null): array
    {
        try {
            $entry = $this->store->find($id);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'error' => 'Gagal membaca entri domain parkir: ' . $e->getMessage()
                    . ' — sertifikat tidak diterbitkan.',
                'domain' => '',
            ];
        }
        if ($entry === null) {
            return [
                'ok' => false,
                'error' => 'Entri domain parkir tidak ditemukan: ' . $id
                    . '. Mungkin sudah dihapus — muat ulang halaman.',
                'domain' => '',
            ];
        }

        $domain = ParkedDomainValidator::normalizeDomain(
            is_scalar($entry['domain'] ?? null) ? (string) $entry['domain'] : ''
        );
        if (!ParkedDomainValidator::isValidDomain($domain)) {
            return [
                'ok' => false,
                'error' => 'Domain parkir tidak valid: "' . $domain
                    . '". Gunakan FQDN publik seperti contoh.com.',
                'domain' => $domain,
            ];
        }

        // Gerbang kebijakan SEBELUM efek samping apa pun: entri legacy server
        // lokal tidak boleh menerbitkan sertifikat di host dashboard.
        try {
            ParkedTargetPolicy::assertWritable($entry, 'parked_ssl_issue');
        } catch (Throwable $e) {
            $this->markFailed($id, $e->getMessage());

            return ['ok' => false, 'error' => $e->getMessage(), 'domain' => $domain];
        }

        if (!SslIssuer::isPublicDomain($domain)) {
            return [
                'ok' => false,
                'error' => 'Domain ' . $domain . ' bukan domain publik — SSL otomatis tidak didukung '
                    . '(mis. TLD .local atau alamat IP).',
                'domain' => $domain,
            ];
        }

        $html = $this->htmlFor($id, $entry);

        if ($logger !== null) {
            $logger('issue', 'Menerbitkan sertifikat untuk ' . $domain . ' di server agent ...');
        }

        try {
            $host = $this->host ?? new AgentParkedOps();
            $expires = $host->issueSsl($entry, $html);
        } catch (Throwable $e) {
            $message = $e->getMessage();
            $this->markFailed($id, $message);

            return ['ok' => false, 'error' => $message, 'domain' => $domain];
        }

        try {
            $this->store->update($id, static function (array &$row) use ($expires): void {
                $row['ssl_status'] = 'active';
                $row['ssl_stage'] = null;
                $row['ssl_message'] = null;
                $row['ssl_error'] = null;
                if ($expires !== null && $expires !== '') {
                    $row['ssl_expires_at'] = $expires;
                }
            });
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'error' => 'Sertifikat terbit tetapi state SSL gagal disimpan: ' . $e->getMessage()
                    . ' — jalankan ulang penerbitan.',
                'domain' => $domain,
            ];
        }

        return ['ok' => true, 'error' => '', 'domain' => $domain];
    }

    /**
     * Isi HTML terkini untuk dikirim bersama job (mode `html`). Kegagalan baca
     * **tidak** menggagalkan penerbitan: agent masih punya berkas kontennya
     * sendiri dari `parked_nginx_write` sebelumnya.
     *
     * @param array<string,mixed> $entry
     */
    private function htmlFor(string $id, array $entry): ?string
    {
        if ($this->content === null) {
            return null;
        }

        $mode = strtolower(trim(is_scalar($entry['mode'] ?? null) ? (string) $entry['mode'] : ''));
        if ($mode !== 'html') {
            return null;
        }

        try {
            return $this->content->read($id);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Tandai status `failed` + pesan galat. Tanggal kedaluwarsa yang sudah ada
     * **tidak** dikosongkan (sertifikat bisa saja sudah terbit di agent sebelum
     * langkah berikutnya gagal — tanggal lama lebih informatif).
     */
    private function markFailed(string $id, string $message): void
    {
        try {
            $this->store->update($id, static function (array &$row) use ($message): void {
                $row['ssl_status'] = 'failed';
                $row['ssl_stage'] = null;
                $row['ssl_message'] = null;
                $row['ssl_error'] = $message;
            });
        } catch (Throwable) {
            // Store bermasalah: kegagalan asli tetap yang dilaporkan.
        }
    }
}
