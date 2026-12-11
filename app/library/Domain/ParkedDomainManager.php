<?php
declare(strict_types=1);

namespace app\library\Domain;

use app\library\Deploy\AgentParkedOps;
use app\library\Deploy\ServerResolver;
use app\library\Storage\AppStore;
use app\library\Storage\ParkedDomainStore;
use RuntimeException;
use Throwable;

/**
 * Orkestrasi domain parking: validasi → target agent → simpan metadata → tulis
 * konten → **tulis vhost di server agent** (job `parked_nginx_write`), dengan
 * **rollback transaksional** bila salah satu tahap gagal.
 *
 * Fase 5c — kebijakan penempatan (satu sumber:
 * {@see ParkedTargetPolicy}): dashboard adalah control plane. Registrasi dan
 * setiap aksi tulis domain parkir berjalan di server `kind=agent`; entri lama
 * ber-`server_id='local'` tetap **tampil** tetapi only-read (ubah mode/konten,
 * tulis/hapus vhost, SSL ditolak) dan **masih boleh dihapus record-nya**.
 *
 * Mengapa rollback wajib: vhost yang tertinggal di agent untuk entri yang gagal
 * dibuat meninggalkan config basi (dan `nginx -t` seluruh host bergantung pada
 * config itu); metadata tanpa vhost membuat UI berbohong. Karena itu kegagalan
 * apa pun setelah entri disimpan dibatalkan bersama berkas konten & vhost.
 *
 * Konten HTML disimpan di control plane (`deploy.parked_root`) sebagai salinan
 * sumber untuk form edit, lalu **dikirim** ke agent bersama job — agent menulis
 * salinannya sendiri di host itu (path dari konfigurasi agent, bukan dari
 * payload).
 *
 * API (`create`/`update`/`delete`) **tidak pernah melempar** — selalu
 * mengembalikan array dengan kunci `ok`, `error`, `reloaded`, `rolled_back`
 * (+ `created`/`domain` sesuai operasi). Pesan `error` berbahasa Indonesia:
 * penyebab + tindakan perbaikan. Bila rollback gagal, `error` memuat
 * `PERINGATAN: rollback gagal: …`.
 *
 * Instance tanpa state lintas-request: semua dependensi disuntikkan
 * (`ParkedDomainStore`, `AppStore`, `ParkedDomainContent`, `ParkedVhostOps`,
 * `ServerResolver` opsional) sehingga aman untuk worker Webman persistent dan
 * dapat diganti fake di tes.
 */
final class ParkedDomainManager
{
    private const MODE_HTML = 'html';
    private const MODE_REDIRECT = 'redirect';

    /**
     * @param ParkedVhostOps|null $host transport aksi tulis ke server agent
     *                                  (null ⇒ {@see AgentParkedOps})
     * @param ServerResolver|null $servers registry server (seam uji)
     */
    public function __construct(
        private readonly ParkedDomainStore $store,
        private readonly AppStore $apps,
        private readonly ParkedDomainContent $content,
        private readonly ?ParkedVhostOps $host = null,
        private readonly ?ServerResolver $servers = null,
    ) {
    }

    /**
     * Buat 1–2 entri parkir (opsi `add_www` membuat entri kedua dengan isi
     * identik tetapi id/direktori sendiri) di server agent terpilih.
     *
     * Urutan: validasi target agent (**tanpa server_id kosong/local**) →
     * validasi & keunikan → prasyarat direktori (mode html) → simpan entri →
     * tulis salinan konten → tulis vhost (+konten) di server agent. Gagal di
     * tahap mana pun setelah entri disimpan ⇒ rollback (hapus vhost yang sempat
     * ditulis, hapus berkas konten, hapus entri).
     *
     * @param array<string,mixed> $input
     * @return array{ok:bool,error:string,created:array<int,array<string,mixed>>,reloaded:bool,rolled_back:bool}
     */
    public function create(array $input, string $actorId = ''): array
    {
        $serverId = trim(is_scalar($input['server_id'] ?? null) ? (string) $input['server_id'] : '');
        try {
            // Gerbang kebijakan SEBELUM efek samping apa pun: target wajib
            // server agent yang dikenal (server_id kosong/local ditolak).
            $this->assertCreateTarget($serverId);
        } catch (Throwable $e) {
            return $this->createFailure($e->getMessage());
        }

        try {
            $payload = $this->normalizeInput($input);
        } catch (Throwable $e) {
            return $this->createFailure($e->getMessage());
        }

        $addWww = self::truthy($input['add_www'] ?? false);
        if ($addWww && str_starts_with($payload['domain'], 'www.')) {
            return $this->createFailure(
                'Domain "' . $payload['domain'] . '" sudah berawalan "www." — opsi tambah www tidak berlaku. '
                . 'Daftarkan domain tanpa awalan "www." lalu aktifkan opsi tambah www.'
            );
        }

        $domains = [$payload['domain']];
        if ($addWww) {
            $domains[] = 'www.' . $payload['domain'];
        }

        try {
            // Keunikan dulu (tanpa efek samping), baru prasyarat direktori
            // (ensureWritable boleh membuat direktori akar).
            foreach ($domains as $domain) {
                ParkedDomainValidator::assertDomainAvailable($domain, $this->apps, $this->store);
            }
            if ($payload['mode'] === self::MODE_HTML) {
                $this->content->ensureWritable();
            }
        } catch (Throwable $e) {
            return $this->createFailure($e->getMessage());
        }

        /** @var array<int,array<string,mixed>> $created */
        $created = [];
        /** @var array<int,string> $contentIds */
        $contentIds = [];
        /** @var array<int,array<string,mixed>> $hostEntries */
        $hostEntries = [];
        $stage = 'menyimpan entri domain parkir';

        try {
            foreach ($domains as $domain) {
                $created[] = $this->store->create([
                    'domain' => $domain,
                    'mode' => $payload['mode'],
                    'redirect_to' => $payload['redirect_to'],
                    'redirect_code' => $payload['redirect_code'],
                    'server_id' => $serverId,
                    'created_by' => trim($actorId),
                    // State SSL selalu ada sejak entri dibuat: satu bentuk data
                    // untuk UI/worker, tanpa perlu menebak kunci yang hilang.
                    'ssl_status' => 'disabled',
                    'ssl_stage' => null,
                    'ssl_message' => null,
                    'ssl_error' => null,
                    'ssl_expires_at' => null,
                ]);
            }

            if ($payload['mode'] === self::MODE_HTML) {
                $stage = 'menulis konten HTML';
                foreach ($created as $entry) {
                    $id = (string) ($entry['id'] ?? '');
                    $contentIds[] = $id;
                    $this->content->write($id, (string) $payload['html']);
                }
            }

            $stage = 'menulis vhost di server agent';
            foreach ($created as $entry) {
                $hostEntries[] = $entry;
                $this->host()->write($entry, $payload['mode'] === self::MODE_HTML ? (string) $payload['html'] : null);
            }
        } catch (Throwable $e) {
            $rollback = $this->rollbackCreate($created, $hostEntries, $contentIds);

            return [
                'ok' => false,
                'error' => $this->withRollbackWarning(
                    'Gagal ' . $stage . ': ' . $e->getMessage(),
                    $rollback
                ),
                'created' => [],
                'reloaded' => false,
                'rolled_back' => $rollback['rolled_back'],
            ];
        }

        return [
            'ok' => true,
            'error' => '',
            'created' => $created,
            'reloaded' => true,
            'rolled_back' => false,
        ];
    }

    /**
     * Ubah satu entri (domain/mode/isi) — dijalankan di server agent pemiliknya.
     *
     * `add_www` **diabaikan** di sini: menambah/menghapus varian www dilakukan
     * lewat create/delete terpisah agar semantik "entri kedua" tidak berubah
     * diam-diam.
     *
     * Urutan: snapshot entri + konten lama → persist → tulis konten baru
     * (mode html) → tulis vhost di agent. Gagal ⇒ pulihkan entri, pulihkan
     * konten lama (atau buang konten baru), tulis ulang vhost lama di agent
     * (best-effort). Bila mode berubah html → redirect, salinan konten lama
     * dihapus hanya SETELAH sukses (berkas di agent menjadi tak terpakai dan
     * dibersihkan saat entri dihapus).
     *
     * Rename domain (dibandingkan case-insensitive) me-reset state `ssl_*`
     * karena sertifikat terikat domain lama, lalu mencabut sertifikat lama
     * **di agent** best-effort setelah vhost domain **baru** ditulis; revoke
     * hanya menyentuh sertifikat (vhost tidak ditulis ulang), sehingga
     * `server_name` di agent tetap domain baru. Kegagalan revoke hanya
     * menambah `PERINGATAN` di `error` dengan `ok=true`. Rollback memulihkan
     * seluruh snapshot termasuk field `ssl_*`.
     *
     * @param array<string,mixed> $input
     * @return array{ok:bool,error:string,domain:?array<string,mixed>,reloaded:bool,rolled_back:bool}
     */
    public function update(string $id, array $input): array
    {
        try {
            $entry = $this->store->find($id);
        } catch (Throwable $e) {
            return $this->updateFailure('Gagal membaca entri domain parkir: ' . $e->getMessage());
        }
        if ($entry === null) {
            return $this->updateFailure(
                'Entri domain parkir tidak ditemukan: ' . $id . '. Muat ulang halaman lalu coba lagi.'
            );
        }

        // Gerbang kebijakan: entri legacy server lokal tidak boleh diubah.
        try {
            ParkedTargetPolicy::assertWritable($entry, 'parked_nginx_write');
        } catch (Throwable $e) {
            return $this->updateFailure($e->getMessage());
        }

        try {
            $payload = $this->normalizeInput($input);
            if ($payload['mode'] === self::MODE_HTML) {
                $this->content->ensureWritable();
            }
            ParkedDomainValidator::assertDomainAvailable($payload['domain'], $this->apps, $this->store, $id);
        } catch (Throwable $e) {
            return $this->updateFailure($e->getMessage());
        }

        $oldMode = strtolower(trim(is_scalar($entry['mode'] ?? null) ? (string) $entry['mode'] : ''));
        $oldDomain = strtolower(trim(is_scalar($entry['domain'] ?? null) ? (string) $entry['domain'] : ''));
        // Sertifikat terikat ke nama domain: rename wajib membuang state SSL
        // lama, sedangkan perubahan lain (mode/HTML/target) mempertahankannya.
        $domainChanged = $oldDomain !== $payload['domain'];
        $oldHtml = null;
        try {
            if ($oldMode === self::MODE_HTML) {
                $oldHtml = $this->content->read($id);
            }
        } catch (Throwable $e) {
            return $this->updateFailure(
                'Gagal membaca konten HTML lama: ' . $e->getMessage() . ' — perubahan dibatalkan.'
            );
        }

        try {
            $updated = $this->store->update($id, static function (array &$row) use ($payload, $domainChanged): void {
                $row['domain'] = $payload['domain'];
                $row['mode'] = $payload['mode'];
                $row['redirect_to'] = $payload['redirect_to'];
                $row['redirect_code'] = $payload['redirect_code'];
                if ($domainChanged) {
                    // Sertifikat domain lama tidak berlaku untuk domain baru.
                    $row['ssl_status'] = 'disabled';
                    $row['ssl_stage'] = null;
                    $row['ssl_message'] = null;
                    $row['ssl_error'] = null;
                    $row['ssl_expires_at'] = null;
                }
            });
        } catch (Throwable $e) {
            return $this->updateFailure('Gagal menyimpan perubahan domain parkir: ' . $e->getMessage());
        }

        $contentWritten = false;
        $stage = 'menulis konten HTML';
        try {
            if ($payload['mode'] === self::MODE_HTML) {
                $this->content->write($id, (string) $payload['html']);
                $contentWritten = true;
            }

            $stage = 'menulis vhost di server agent';
            $this->host()->write($updated, $payload['mode'] === self::MODE_HTML ? (string) $payload['html'] : null);
        } catch (Throwable $e) {
            return $this->rollbackUpdate(
                $id,
                $entry,
                $oldMode,
                $oldHtml,
                $payload['mode'],
                $contentWritten,
                'Gagal ' . $stage . ': ' . $e->getMessage() . ' — perubahan dibatalkan.'
            );
        }

        $notes = [];
        if ($payload['mode'] === self::MODE_REDIRECT && $oldMode === self::MODE_HTML) {
            try {
                $this->content->remove($id);
            } catch (Throwable $e) {
                $notes[] = 'Catatan: perubahan tersimpan, tetapi salinan konten HTML lama gagal dihapus: '
                    . $e->getMessage();
            }
        }

        if ($domainChanged) {
            // Revoke best-effort: sertifikat domain lama tidak boleh tetap aktif
            // untuk domain yang tidak lagi dikelola entri ini. Kegagalan revoke
            // hanya jadi peringatan — perubahan domain tetap sukses.
            $warning = $this->revokeCertificate($entry);
            if ($warning !== '') {
                $notes[] = $warning;
            }
        }

        return [
            'ok' => true,
            'error' => implode(' — ', $notes),
            'domain' => $updated,
            'reloaded' => true,
            'rolled_back' => false,
        ];
    }

    /**
     * Hapus satu entri.
     *
     * Dua jalur (kebijakan fase 5c):
     *  - entri **agent**: hapus vhost + konten **di server agent** lebih dulu
     *    (fail ⇒ record tidak dihapus sehingga state tetap konsisten), baru
     *    hapus record + salinan konten lokal, lalu revoke sertifikat
     *    best-effort — revoke hanya menyentuh sertifikat, jadi vhost yang sudah
     *    dihapus **tidak** dihidupkan kembali;
     *  - entri **legacy `local`**: hanya record-nya yang dihapus (hapus record
     *    tetap boleh) — vhost di host dashboard dibiarkan apa adanya karena
     *    dashboard tidak lagi menulis Nginx; hasil `error` memuat catatan
     *    eksplisit agar operator tahu.
     *
     * @return array{ok:bool,error:string,reloaded:bool,rolled_back:bool}
     */
    public function delete(string $id): array
    {
        try {
            $entry = $this->store->find($id);
        } catch (Throwable $e) {
            return $this->deleteFailure('Gagal membaca entri domain parkir: ' . $e->getMessage());
        }
        if ($entry === null) {
            return $this->deleteFailure(
                'Entri domain parkir tidak ditemukan: ' . $id . '. Mungkin sudah dihapus — muat ulang halaman.'
            );
        }

        $legacy = ParkedTargetPolicy::isLegacyLocal($entry);

        if (!$legacy) {
            try {
                // Vhost di agent harus hilang lebih dulu: bila gagal, record
                // dipertahankan supaya UI tetap menampilkan entri yang masih
                // dilayani Nginx.
                $this->host()->remove($entry);
            } catch (Throwable $e) {
                return $this->deleteFailure(
                    'Gagal menghapus vhost domain parkir di server agent: ' . $e->getMessage()
                    . ' — entri belum dihapus (perbaiki penyebabnya lalu ulangi).'
                );
            }
        }

        try {
            $this->store->delete($id);
        } catch (Throwable $e) {
            if (!$legacy) {
                // Kembalikan vhost yang sudah dihapus supaya entri yang tetap
                // ada di store tidak kehilangan vhost-nya.
                try {
                    $this->host()->write($entry, $this->htmlSnapshot($id, $entry));
                } catch (Throwable $restoreError) {
                    return $this->deleteFailure(
                        'Gagal menghapus entri domain parkir: ' . $e->getMessage()
                        . ' — PERINGATAN: vhost di server agent gagal ditulis ulang: '
                        . $restoreError->getMessage()
                    );
                }
            }

            return $this->deleteFailure('Gagal menghapus entri domain parkir: ' . $e->getMessage());
        }

        $notes = [];
        try {
            $this->content->remove($id);
        } catch (Throwable $e) {
            $notes[] = 'Catatan: entri terhapus, tetapi salinan konten HTML lokal gagal dibersihkan: '
                . $e->getMessage();
        }

        if ($legacy) {
            $notes[] = 'Catatan: vhost Nginx entri legacy ini TIDAK dihapus (dashboard tidak lagi menulis Nginx '
                . 'di host ini) — hapus manual dari host bila domain sudah tidak dipakai.';
        }

        // Revoke best-effort SETELAH penghapusan sukses: kegagalan revoke tidak
        // boleh mengembalikan record yang sudah bersih. Entri legacy dilewati
        // oleh `revokeCertificate()` dengan catatan (aksi SSL di host dashboard
        // dilarang kebijakan).
        $warning = $this->revokeCertificate($entry);
        if ($warning !== '') {
            $notes[] = $warning;
        }

        return [
            'ok' => true,
            'error' => implode(' — ', $notes),
            'reloaded' => true,
            'rolled_back' => false,
        ];
    }

    // ==================================================================
    // Target & kebijakan
    // ==================================================================

    /**
     * Validasi target registrasi: `server_id` wajib menunjuk server
     * `kind=agent` yang terdaftar.
     *
     * @throws RuntimeException server kosong/tidak dikenal/non-agent
     */
    private function assertCreateTarget(string $serverId): void
    {
        if (trim($serverId) === '') {
            ParkedTargetPolicy::assertCreatableTarget(null, 'menambah domain parkir');
        }

        $server = ($this->servers ?? new ServerResolver())->resolve($serverId);
        ParkedTargetPolicy::assertCreatableTarget($server, 'menambah domain parkir');
    }

    /**
     * Transport aksi tulis (default: job ke server agent).
     */
    private function host(): ParkedVhostOps
    {
        return $this->host ?? new AgentParkedOps($this->servers);
    }

    // ==================================================================
    // Validasi input
    // ==================================================================

    /**
     * Normalisasi + validasi input mentah (dipakai create & update).
     *
     * @param array<string,mixed> $input
     * @return array{domain:string,mode:string,html:?string,redirect_to:?string,redirect_code:int}
     *
     * @throws RuntimeException pesan Indonesia (penyebab + tindakan)
     */
    private function normalizeInput(array $input): array
    {
        $domain = ParkedDomainValidator::normalizeDomain(
            is_scalar($input['domain'] ?? null) ? (string) $input['domain'] : ''
        );
        if (!ParkedDomainValidator::isValidDomain($domain)) {
            throw new RuntimeException(
                'Domain tidak valid: "' . $domain . '". Gunakan FQDN publik (mis. contoh.com) tanpa http://, '
                . 'path, wildcard, atau underscore.'
            );
        }

        $mode = is_scalar($input['mode'] ?? null) ? strtolower(trim((string) $input['mode'])) : '';
        if ($mode !== self::MODE_HTML && $mode !== self::MODE_REDIRECT) {
            throw new RuntimeException(
                'Mode tidak valid: "' . $mode . '". Pilih "html" (halaman statis) atau "redirect" (alihkan ke URL lain).'
            );
        }

        if ($mode === self::MODE_HTML) {
            $html = is_string($input['html'] ?? null) ? $input['html'] : '';
            if (trim($html) === '') {
                throw new RuntimeException(
                    'Isi HTML wajib diisi untuk mode HTML. Tempel kode HTML halaman parkir, atau pilih mode redirect.'
                );
            }
            ParkedDomainValidator::assertHtmlSize($html);

            return [
                'domain' => $domain,
                'mode' => self::MODE_HTML,
                'html' => $html,
                'redirect_to' => null,
                'redirect_code' => ParkedDomainValidator::DEFAULT_REDIRECT_CODE,
            ];
        }

        $target = ParkedDomainValidator::normalizeRedirectTarget(
            is_scalar($input['redirect_to'] ?? null) ? (string) $input['redirect_to'] : ''
        );
        if (!ParkedDomainValidator::isValidRedirectTarget($target)) {
            throw new RuntimeException(
                'Target redirect tidak valid: "' . $target . '". Gunakan URL http:// atau https:// tanpa userinfo, '
                . 'query, atau fragmen (mis. https://contoh.com).'
            );
        }

        return [
            'domain' => $domain,
            'mode' => self::MODE_REDIRECT,
            'html' => null,
            'redirect_to' => $target,
            'redirect_code' => ParkedDomainValidator::normalizeRedirectCode($input['redirect_code'] ?? null),
        ];
    }

    // ==================================================================
    // Rollback
    // ==================================================================

    /**
     * Batalkan efek create: vhost agent → konten → entri (urutan terbalik dari
     * penulisan). Semua langkah best-effort; kegagalan dikumpulkan.
     *
     * @param array<int,array<string,mixed>> $created
     * @param array<int,array<string,mixed>> $hostEntries entri yang vhost-nya mungkin sudah ditulis
     * @param array<int,string>              $contentIds
     * @return array{rolled_back:bool,error:string}
     */
    private function rollbackCreate(array $created, array $hostEntries, array $contentIds): array
    {
        $errors = [];

        foreach (array_reverse($hostEntries) as $entry) {
            try {
                $this->host()->remove($entry);
            } catch (Throwable $e) {
                $errors[] = 'hapus vhost ' . ParkedTargetPolicy::label($entry) . ' di server agent: ' . $e->getMessage();
            }
        }

        foreach (array_reverse($contentIds) as $id) {
            try {
                $this->content->remove($id);
            } catch (Throwable $e) {
                $errors[] = 'hapus konten ' . $id . ': ' . $e->getMessage();
            }
        }

        foreach (array_reverse($created) as $entry) {
            $id = (string) ($entry['id'] ?? '');
            if ($id === '') {
                continue;
            }
            try {
                $this->store->delete($id);
            } catch (Throwable $e) {
                $errors[] = 'hapus entri ' . $id . ': ' . $e->getMessage();
            }
        }

        if ($errors === []) {
            return ['rolled_back' => true, 'error' => ''];
        }

        return ['rolled_back' => false, 'error' => 'PERINGATAN: rollback gagal: ' . implode('; ', $errors)];
    }

    /**
     * Pulihkan state setelah update gagal: entri lama → konten lama (atau buang
     * konten baru) → vhost lama di agent (best-effort).
     *
     * @param array<string,mixed> $old
     * @return array{ok:bool,error:string,domain:?array<string,mixed>,reloaded:bool,rolled_back:bool}
     */
    private function rollbackUpdate(
        string $id,
        array $old,
        string $oldMode,
        ?string $oldHtml,
        string $newMode,
        bool $contentWritten,
        string $originalError,
    ): array {
        $warnings = [];
        $rolledBack = true;

        try {
            $this->store->update($id, static function (array &$row) use ($old): void {
                // Pulihkan SELURUH field snapshot lama (domain/mode/redirect_* +
                // ssl_*) supaya reset state SSL saat rename ikut dibatalkan.
                // `id` tetap dikunci oleh store setelah mutator.
                $row = $old;
            });
        } catch (Throwable $e) {
            $rolledBack = false;
            $warnings[] = 'PERINGATAN: rollback gagal: ' . $e->getMessage();
        }

        try {
            if ($oldMode === self::MODE_HTML) {
                if ($oldHtml !== null) {
                    $this->content->write($id, $oldHtml);
                } elseif ($contentWritten) {
                    $this->content->remove($id);
                }
            } elseif ($newMode === self::MODE_HTML && $contentWritten) {
                $this->content->remove($id);
            }
        } catch (Throwable $e) {
            $warnings[] = 'konten lama gagal dipulihkan: ' . $e->getMessage();
        }

        try {
            $this->host()->write($old, $oldMode === self::MODE_HTML ? $oldHtml : null);
        } catch (Throwable $e) {
            $warnings[] = 'vhost lama gagal ditulis ulang di server agent: ' . $e->getMessage()
                . ' (periksa/terapkan ulang secara manual)';
        }

        return [
            'ok' => false,
            'error' => $this->withWarnings($originalError, $warnings),
            'domain' => null,
            'reloaded' => false,
            'rolled_back' => $rolledBack,
        ];
    }

    // ==================================================================
    // Helper
    // ==================================================================

    /**
     * Salinan konten HTML di control plane untuk satu entri (mode html);
     * `null` bila tidak ada.
     *
     * @param array<string,mixed> $entry
     */
    private function htmlSnapshot(string $id, array $entry): ?string
    {
        $mode = strtolower(trim(is_scalar($entry['mode'] ?? null) ? (string) $entry['mode'] : ''));
        if ($mode !== self::MODE_HTML) {
            return null;
        }

        try {
            return $this->content->read($id);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Revoke sertifikat domain dari snapshot entri **di server agent** —
     * best-effort: tidak pernah melempar. Hanya dijalankan bila entri berstatus
     * `active` (tanpa `active` tidak ada sertifikat yang dikelola dashboard).
     *
     * Revoke adalah operasi **sertifikat** saja: implementasi host tidak boleh
     * menulis/menghapus vhost, jadi urutan pemanggil tetap sah — `delete()`
     * sudah menghapus vhost sebelum revoke, dan rename sudah menulis vhost
     * dengan domain baru.
     *
     * Entri legacy `local` dilewati: aksi tulis/SSL di host dashboard dilarang
     * kebijakan (sertifikat lama dibiarkan sampai operator membersihkannya).
     *
     * @param array<string,mixed> $entry snapshot entri (domain lama untuk rename)
     * @return string peringatan berawalan `PERINGATAN:`, atau '' bila sukses/tidak perlu
     */
    private function revokeCertificate(array $entry): string
    {
        $status = strtolower(trim(is_scalar($entry['ssl_status'] ?? null) ? (string) $entry['ssl_status'] : ''));
        if ($status !== 'active') {
            return '';
        }

        if (ParkedTargetPolicy::isLegacyLocal($entry)) {
            return 'Catatan: sertifikat entri legacy tidak dicabut (aksi SSL di host dashboard dilarang kebijakan).';
        }

        try {
            $this->host()->revokeSsl($entry);
        } catch (Throwable $e) {
            return 'PERINGATAN: revoke sertifikat lama ' . ParkedTargetPolicy::label($entry)
                . ' gagal: ' . $e->getMessage();
        }

        return '';
    }

    /**
     * Gabungkan error asli dengan peringatan rollback (bila ada).
     *
     * @param array{rolled_back:bool,error:string} $rollback
     */
    private function withRollbackWarning(string $error, array $rollback): string
    {
        if ($rollback['rolled_back']) {
            return $error;
        }

        return $error . ' — ' . $rollback['error'];
    }

    /**
     * @param array<int,string> $warnings
     */
    private function withWarnings(string $error, array $warnings): string
    {
        return $warnings === [] ? $error : $error . ' — ' . implode('; ', $warnings);
    }

    /**
     * Nilai "truthy" dari form/JSON (`1`, `true`, `on`, `yes`, `true` bool).
     */
    private static function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
        }

        return false;
    }

    /**
     * @return array{ok:bool,error:string,created:array<int,array<string,mixed>>,reloaded:bool,rolled_back:bool}
     */
    private function createFailure(string $error): array
    {
        return ['ok' => false, 'error' => $error, 'created' => [], 'reloaded' => false, 'rolled_back' => false];
    }

    /**
     * @return array{ok:bool,error:string,domain:?array<string,mixed>,reloaded:bool,rolled_back:bool}
     */
    private function updateFailure(string $error): array
    {
        return ['ok' => false, 'error' => $error, 'domain' => null, 'reloaded' => false, 'rolled_back' => false];
    }

    /**
     * @return array{ok:bool,error:string,reloaded:bool,rolled_back:bool}
     */
    private function deleteFailure(string $error): array
    {
        return ['ok' => false, 'error' => $error, 'reloaded' => false, 'rolled_back' => false];
    }
}
