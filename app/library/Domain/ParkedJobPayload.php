<?php
declare(strict_types=1);

namespace app\library\Domain;

use app\library\Deploy\DeployWorkerLauncher;
use InvalidArgumentException;
use RuntimeException;

/**
 * Kontrak payload **job agent** untuk domain parkir (fase 5c) — satu sumber
 * validasi yang dipakai **dua sisi**:
 *
 *  - sisi agent (`AgentJobController`) memvalidasi `POST /jobs` lalu menolak
 *    400 sebelum job dicatat/diluncurkan;
 *  - sisi worker agent (`cli/deploy.php`) memetakan ulang payload terekam
 *    menjadi dokumen entri untuk `ParkedNginxOps`.
 *
 * Bentuk payload (semua **penanda**, tanpa path filesystem — agent menurunkan
 * path dari konfigurasinya sendiri sehingga tidak ada path traversal):
 *
 * ```
 * {
 *   "op":     "parked_nginx_write",   // salah satu DeployWorkerLauncher::PARKED_OPS
 *   "target": "pd_0123456789ab",      // id entri (dipakai sebagai nama berkas config)
 *   "domain": "parkir.contoh.com",    // FQDN huruf kecil, tanpa skema/path/port
 *   "parked_mode": "html",            // html | redirect
 *   "parked_redirect_to": "https://…",// wajib untuk mode redirect (tanpa userinfo/query/fragmen)
 *   "parked_redirect_code": 301,      // 301 | 302
 *   "parked_ssl_active": false,       // entri ber-SSL aktif ⇒ render blok 443
 *   "parked_html": "<!doctype …>"     // isi halaman statis (mode html, ≤ 1 MiB)
 * }
 * ```
 *
 * Kontrak **per op** (dua bentuk, tidak saling bertentangan):
 *
 *  - op yang **merender vhost** ({@see self::ENTRY_OPS}) ⇒ dokumen entri penuh
 *    (`domain` + `parked_mode` + redirect + `parked_ssl_active`, HTML opsional)
 *    yang divalidasi {@see self::entry()}. `parked_html` tidak pernah wajib
 *    untuk `parked_ssl_issue` (berkas konten sudah ada di agent sejak
 *    `parked_nginx_write`; bila dikirim kosong, agent tidak menulis ulang
 *    berkas konten).
 *  - op yang **tidak merender vhost** ({@see self::TARGET_OPS}: hapus vhost &
 *    cabut sertifikat) ⇒ **hanya** `{target, domain}` yang divalidasi
 *    {@see self::targetOnly()}. Tidak ada `parked_mode`/redirect/HTML: vhost
 *    dihapus oleh `parked_nginx_remove`, sedangkan `parked_ssl_revoke` murni
 *    operasi sertifikat (vhost tidak disentuh sama sekali), jadi metadata
 *    render tidak relevan dan tidak boleh dituntut.
 *
 * Secret **tidak pernah** ada di payload: kredensial certbot (mis. Cloudflare)
 * dibaca agent dari berkas konfigurasinya sendiri.
 *
 * Kelas statik murni (tanpa I/O) supaya mudah diuji; pesan galatnya tetap
 * (tidak menggemakan nilai payload).
 */
final class ParkedJobPayload
{
    /** Kunci payload — dipakai controller & worker (satu sumber nama field). */
    public const MODE_FIELD = 'parked_mode';
    public const REDIRECT_TO_FIELD = 'parked_redirect_to';
    public const REDIRECT_CODE_FIELD = 'parked_redirect_code';
    public const SSL_ACTIVE_FIELD = 'parked_ssl_active';
    public const HTML_FIELD = 'parked_html';

    /** Op hapus vhost — kontrak payload sempit `{target, domain}`. */
    public const REMOVE_OP = 'parked_nginx_remove';

    /** Op cabut sertifikat (tanpa menyentuh vhost) — `{target, domain}`. */
    public const REVOKE_OP = 'parked_ssl_revoke';

    /**
     * Op yang **merender vhost** ⇒ butuh dokumen entri lengkap
     * ({@see self::entry()}). Hanya op di daftar ini yang boleh memanggil
     * `entry()`; op di {@see self::TARGET_OPS} memakai
     * {@see self::targetOnly()}.
     */
    public const ENTRY_OPS = ['parked_nginx_write', 'parked_ssl_issue'];

    /**
     * Op yang **tidak merender vhost** ⇒ payload sempit `{target, domain}`
     * ({@see self::targetOnly()}): `parked_nginx_remove` menghapus vhost,
     * `parked_ssl_revoke` hanya mencabut sertifikat — tidak satu pun butuh
     * mode/redirect/HTML. Satu daftar ini dipakai `needsEntry()` sehingga
     * tidak ada op yang lolos ke jalur validasi yang salah.
     */
    public const TARGET_OPS = [self::REMOVE_OP, self::REVOKE_OP];

    /**
     * Validasi target op: id entri domain parkir (`pd_` + 12 hex).
     *
     * Id dipakai agent sebagai nama berkas `_parked_{id}.conf` (dan nama
     * direktori konten), jadi bentuknya **wajib** diperiksa sebelum menyentuh
     * disk — satu-satunya penangkal path traversal di jalur ini.
     *
     * @throws InvalidArgumentException bentuk id tidak sah
     */
    public static function assertTarget(string $target): string
    {
        $target = trim($target);
        if (preg_match(ParkedDomainContent::ID_PATTERN, $target) !== 1) {
            throw new InvalidArgumentException(
                'id entri domain parkir wajib berbentuk "pd_" diikuti 12 karakter heksadesimal'
            );
        }

        return $target;
    }

    /**
     * Apakah op ini membutuhkan dokumen entri (domain/mode/redirect/SSL)?
     *
     * Hanya `parked_nginx_write` dan `parked_ssl_issue` yang **merender
     * vhost**, jadi mode & target redirect wajib ikut (tanpa itu entri
     * `redirect` akan ditulis sebagai vhost HTML statis). Op di
     * {@see self::TARGET_OPS} (`parked_nginx_remove`, `parked_ssl_revoke`)
     * tidak merender apa pun; payload-nya cukup `{target, domain}`
     * ({@see self::targetOnly()}).
     *
     * Satu sumber kebenaran: {@see self::ENTRY_OPS} — controller & worker
     * memakai method ini, bukan membandingkan nama op sendiri-sendiri.
     */
    public static function needsEntry(string $op): bool
    {
        return in_array($op, self::ENTRY_OPS, true);
    }

    /**
     * Validasi payload op yang **tidak merender vhost** — satu jalur untuk
     * `parked_nginx_remove` & `parked_ssl_revoke` (satu-satunya bentuknya).
     *
     * Kontrak sempit: `target` = id entri (`pd_` + 12 hex) dan `domain` = FQDN
     * sah. Tidak ada `parked_mode`/redirect/HTML: vhost hanya dihapus (remove)
     * atau tidak disentuh sama sekali (revoke), jadi menuntut metadata render
     * akan menggagalkan setiap permintaan hapus/revoke (rollback create/update
     * pun tidak bisa membersihkan vhost agent).
     *
     * Op yang butuh dokumen entri ditolak di sini (bukan diam-diam menghasilkan
     * entri tanpa mode) — pasangan cek dari {@see self::needsEntry()}.
     *
     * @param array<string,mixed> $payload payload job agent
     * @return array{id:string,domain:string}
     *
     * @throws InvalidArgumentException op/target/domain tidak sah
     */
    public static function targetOnly(string $op, string $target, array $payload): array
    {
        if (!in_array($op, self::TARGET_OPS, true)) {
            throw new InvalidArgumentException('op ini butuh dokumen entri (bukan `{target, domain}`)');
        }

        return ['id' => self::assertTarget($target), 'domain' => self::domainOf($payload)];
    }

    /**
     * Domain entri dari payload (normalisasi + validasi FQDN), sumber tunggal
     * untuk {@see self::entry()} & {@see self::targetOnly()}.
     *
     * @param array<string,mixed> $payload
     *
     * @throws InvalidArgumentException domain kosong/tidak sah
     */
    private static function domainOf(array $payload): string
    {
        try {
            $domain = ParkedDomainValidator::normalizeDomain(
                is_scalar($payload['domain'] ?? null) ? (string) $payload['domain'] : ''
            );
            if (!ParkedDomainValidator::isValidDomain($domain)) {
                throw new InvalidArgumentException('domain tidak sah (harus FQDN tanpa skema/path/port)');
            }
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }

        return $domain;
    }

    /**
     * Dokumen entri hasil normalisasi payload (bentuk yang dibaca
     * {@see \app\library\Nginx\ParkedNginxConfig}).
     *
     * **Hanya** untuk op yang merender vhost ({@see self::ENTRY_OPS});
     * `parked_nginx_remove`/`parked_ssl_revoke` memakai
     * {@see self::targetOnly()} — memanggil `entry()` untuk op itu akan
     * ditolak (kontraknya tidak memuat mode) alih-alih menghasilkan entri
     * rekaan.
     *
     * @param array<string,mixed> $payload payload job agent
     * @return array{id:string,domain:string,mode:string,redirect_to:?string,redirect_code:int,ssl_status:string}
     *
     * @throws InvalidArgumentException op/payload tidak lengkap/tidak sah
     */
    public static function entry(string $op, string $target, array $payload): array
    {
        if (!in_array($op, DeployWorkerLauncher::PARKED_OPS, true)) {
            throw new InvalidArgumentException('op domain parkir tidak dikenal');
        }
        if (!self::needsEntry($op)) {
            throw new InvalidArgumentException('op tanpa render vhost tidak memakai dokumen entri (cukup `{target, domain}`)');
        }

        $id = self::assertTarget($target);
        $domain = self::domainOf($payload);

        $mode = is_scalar($payload[self::MODE_FIELD] ?? null)
            ? strtolower(trim((string) $payload[self::MODE_FIELD]))
            : '';
        if ($mode !== 'html' && $mode !== 'redirect') {
            throw new InvalidArgumentException('mode entri parkir wajib "html" atau "redirect"');
        }

        $redirectTo = null;
        $redirectCode = ParkedDomainValidator::DEFAULT_REDIRECT_CODE;
        if ($mode === 'redirect') {
            try {
                $redirectTo = ParkedDomainValidator::normalizeRedirectTarget(
                    is_scalar($payload[self::REDIRECT_TO_FIELD] ?? null)
                        ? (string) $payload[self::REDIRECT_TO_FIELD]
                        : ''
                );
                if (!ParkedDomainValidator::isValidRedirectTarget($redirectTo)) {
                    throw new InvalidArgumentException(
                        'target redirect tidak sah (URL http(s) tanpa userinfo/query/fragmen)'
                    );
                }
                $redirectCode = ParkedDomainValidator::normalizeRedirectCode(
                    $payload[self::REDIRECT_CODE_FIELD] ?? null
                );
            } catch (RuntimeException $e) {
                throw new InvalidArgumentException($e->getMessage(), 0, $e);
            }
            if (!in_array($redirectCode, ParkedDomainValidator::REDIRECT_CODES, true)) {
                throw new InvalidArgumentException('kode redirect wajib 301 atau 302');
            }
        }

        // Op penerbitan selalu menulis vhost ber-SSL setelah cert terbit; op
        // tulis lain mengikuti status entri yang dikirim control plane.
        $sslActive = match ($op) {
            'parked_ssl_issue' => true,
            default => ($payload[self::SSL_ACTIVE_FIELD] ?? false) === true,
        };

        return [
            'id' => $id,
            'domain' => $domain,
            'mode' => $mode,
            'redirect_to' => $redirectTo,
            'redirect_code' => $redirectCode,
            'ssl_status' => $sslActive ? 'active' : 'disabled',
        ];
    }

    /**
     * Isi HTML yang ikut payload (string kosong = tidak ada/ tidak perlu).
     *
     * @param array<string,mixed> $payload
     *
     * @throws InvalidArgumentException isi bukan string atau melebihi batas
     */
    public static function html(array $payload): string
    {
        $raw = $payload[self::HTML_FIELD] ?? '';
        if (!is_string($raw)) {
            throw new InvalidArgumentException('isi HTML harus berupa string');
        }
        if (trim($raw) === '') {
            return '';
        }
        try {
            ParkedDomainValidator::assertHtmlSize($raw);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }

        return $raw;
    }
}
