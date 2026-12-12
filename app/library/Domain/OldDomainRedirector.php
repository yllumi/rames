<?php
declare(strict_types=1);

namespace app\library\Domain;

use app\library\Deploy\ServerResolver;
use app\library\SSL\ParkedSslIssuer;
use app\library\Storage\AppStore;
use app\library\Storage\ParkedDomainStore;
use Throwable;

/**
 * Pembuat **redirect domain lama** pasca-migrasi app antar-server.
 *
 * Setelah app pindah server, FQDN lamanya tidak lagi dilayani siapa pun. Kelas
 * ini mendaftarkannya sebagai entri **Domain Parkir** mode `redirect` (301) di
 * server sumber sehingga pengunjung lama diarahkan ke domain baru.
 *
 * Satu-satunya jalur tulis adalah {@see ParkedDomainManager::create()} —
 * validasi domain/URL, keunikan lintas app/parkir, penulisan vhost, dan rollback
 * tetap milik manager (kelas ini tidak menyalin logika itu).
 *
 * Skema redirect dipilih pemanggil lewat `$secure` (`true` = `https`,
 * selain itu `http`); `$issueSsl=true` memaksa `https` **dan** memicu
 * penerbitan sertifikat entri parkir (best-effort, kegagalan hanya peringatan).
 *
 * Kontrak galat: **tidak pernah melempar** `Throwable`; hasil selalu
 * `{ok, error, id}`. Entri yang sudah terparkir bukan kegagalan fatal —
 * `ok=false` dengan pesan asli manager supaya pemanggil bisa memperlakukannya
 * sebagai peringatan idempoten.
 *
 * Tanpa state lintas-request: seluruh dependensi disuntikkan (store temp di
 * tes) sehingga aman untuk worker Webman persistent.
 */
final class OldDomainRedirector
{
    /**
     * @param ParkedDomainStore|null $store   store entri parkir (null ⇒ store default)
     * @param ParkedVhostOps|null    $host    transport aksi tulis (null ⇒ job agent)
     * @param AppStore|null          $apps    store app (validasi keunikan domain)
     * @param ServerResolver|null    $servers registry server (kebijakan target & seam uji)
     * @param ParkedSslIssuer|null   $ssl     penerbit SSL entri parkir (null ⇒ issuer default)
     */
    public function __construct(
        private readonly ?ParkedDomainStore $store = null,
        private readonly ?ParkedVhostOps $host = null,
        private readonly ?AppStore $apps = null,
        private readonly ?ServerResolver $servers = null,
        private readonly ?ParkedSslIssuer $ssl = null,
    ) {
    }

    /**
     * Buat entri parkir redirect `oldFqdn` → `scheme://newFqdn`.
     *
     * `$secure=true` (atau `$issueSsl=true`) memilih `https`; selain itu `http`.
     * Bila `$issueSsl=true` dan entri terbentuk, sertifikat entri diterbitkan
     * best-effort — kegagalannya **tidak** membatalkan redirect (`ok=true`,
     * `error` berisi peringatan SSL).
     *
     * @param string $oldFqdn        FQDN lama (domain entri parkir)
     * @param string $newFqdn        FQDN baru tujuan redirect (tanpa skema)
     * @param string $sourceServerId server sumber pemilik domain lama (wajib agent)
     * @param string $actorId        pelaku untuk audit (`created_by`)
     * @param bool   $issueSsl       terbitkan SSL untuk entri parkir
     * @param bool   $secure         tujuan memakai `https`
     * @return array{ok:bool,error:string,id:string}
     */
    public function create(
        string $oldFqdn,
        string $newFqdn,
        string $sourceServerId,
        string $actorId = '',
        bool $issueSsl = false,
        bool $secure = false,
    ): array {
        $old = ParkedDomainValidator::normalizeDomain($oldFqdn);
        $new = ParkedDomainValidator::normalizeDomain($newFqdn);
        if ($old === '' || $new === '') {
            return $this->failed('Domain lama/baru kosong — redirect tidak dibuat.');
        }

        $scheme = ($secure || $issueSsl) ? 'https' : 'http';

        try {
            $result = $this->manager()->create([
                'domain' => $old,
                'mode' => 'redirect',
                'redirect_to' => $scheme . '://' . $new,
                'redirect_code' => 301,
                'server_id' => trim($sourceServerId),
                'add_www' => false,
            ], $actorId);
        } catch (Throwable $e) {
            return $this->failed('Redirect ' . $old . ' gagal dibuat: ' . $e->getMessage());
        }

        if (($result['ok'] ?? false) !== true) {
            $error = trim((string) ($result['error'] ?? ''));

            return $this->failed($error !== '' ? $error : 'Redirect ' . $old . ' gagal dibuat.');
        }

        $entry = is_array($result['created'][0] ?? null) ? $result['created'][0] : [];
        $id = trim((string) ($entry['id'] ?? ''));
        if ($id === '') {
            return $this->failed('Entri parkir ' . $old . ' tidak mengembalikan id — periksa halaman Domain.');
        }

        if (!$issueSsl) {
            return ['ok' => true, 'error' => '', 'id' => $id];
        }

        try {
            $issued = $this->issuer()->issue($id);
        } catch (Throwable $e) {
            return [
                'ok' => true,
                'error' => 'PERINGATAN: redirect dibuat, tetapi SSL entri parkir gagal diterbitkan: '
                    . $e->getMessage() . ' — terbitkan manual dari halaman Domain.',
                'id' => $id,
            ];
        }

        if (($issued['ok'] ?? false) !== true) {
            $error = trim((string) ($issued['error'] ?? ''));

            return [
                'ok' => true,
                'error' => 'PERINGATAN: redirect dibuat, tetapi SSL entri parkir gagal diterbitkan: '
                    . ($error !== '' ? $error : 'alasan tidak dilaporkan')
                    . ' — terbitkan manual dari halaman Domain.',
                'id' => $id,
            ];
        }

        return ['ok' => true, 'error' => '', 'id' => $id];
    }

    /**
     * @return array{ok:bool,error:string,id:string}
     */
    private function failed(string $error): array
    {
        return ['ok' => false, 'error' => $error, 'id' => ''];
    }

    private function manager(): ParkedDomainManager
    {
        return new ParkedDomainManager(
            $this->store ?? new ParkedDomainStore(),
            $this->apps ?? new AppStore(),
            new ParkedDomainContent((string) config('deploy.parked_root')),
            $this->host,
            $this->servers,
        );
    }

    private function issuer(): ParkedSslIssuer
    {
        return $this->ssl ?? new ParkedSslIssuer($this->store ?? new ParkedDomainStore(), $this->host);
    }
}
