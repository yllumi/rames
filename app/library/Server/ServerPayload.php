<?php
declare(strict_types=1);

namespace app\library\Server;

use app\library\Agent\AgentError;
use app\library\Agent\AgentSettingsConfig;
use app\library\Deploy\ServerResolver;
use app\library\Storage\ServerStore;
use app\library\Update\AgentVersionGate;
use support\Request;

/**
 * Bentuk data server untuk input form, halaman, dan JSON — dipindahkan apa adanya
 * dari `ServerController` (controller tetap mediator, tanpa logika bisnis).
 *
 * Invarian yang dijaga:
 *  - **rahasia tidak pernah dirender**: `publicServer()`/`formServer()` membuang
 *    `token`/`token_ref`/`tls_cert_pem` (PEM hanya dibiarkan di form edit),
 *    diganti penanda `has_token` + ringkasan publik `backup_restic`/agent settings;
 *  - `fingerprint()` tidak menghitung ulang bila `tls_fingerprint` sudah ada
 *    (openssl tidak dipanggil dua kali);
 *  - `capabilities()` membuang entri non-string (respons agen tidak dipercaya);
 *  - `friendlyError()` menyaring pesan lewat satu pintu
 *    `AgentError::sanitizeForServer()` sehingga identitas server tidak bocor.
 */
final class ServerPayload
{
    /** Field form server yang dibaca dari POST; field lain dari dokumen diabaikan. */
    private const FORM_FIELDS = [
        'name',
        'kind',
        'base_url',
        'token',
        'tls_cert_pem',
        'domain',
        'notes',
        'enabled',
    ];

    public function __construct(private readonly ServerStore $servers)
    {
    }

    /**
     * Input form server: **hanya** field yang benar-benar dikirim (field kosong
     * yang tidak dikirim tidak dianggap "diubah"/"diisi"), nilai non-skalar
     * ditolak-diam (validator yang memberi pesan jelas), `port_range` menerima
     * `port_range[start]`/`[end]`, teks `"31000-31999"`, atau pasangan
     * `port_range_start`/`port_range_end`.
     *
     * @return array<string,mixed>
     */
    public function serverInput(Request $request): array
    {
        $input = [];
        foreach (self::FORM_FIELDS as $field) {
            $value = $request->post($field);
            if (is_string($value) || is_int($value) || is_float($value)) {
                $input[$field] = (string) $value;
            }
        }

        // Tarif per server: field form `rate_cpu`/`rate_ram`/`rate_backup`
        // (string) → `rates` array. Kehadiran **salah satu** field (termasuk
        // string kosong) menandai "tarif dikirim", sehingga mengosongkan semua
        // field menghapus tarif. Normalisasi angka > 0 milik `ServerResolver`.
        $rateFields = ['rate_cpu' => 'cpu', 'rate_ram' => 'ram', 'rate_backup' => 'backup'];
        $rates = [];
        $ratesSubmitted = false;
        foreach ($rateFields as $field => $key) {
            $value = $request->post($field);
            if ($value === null) {
                continue;
            }
            $ratesSubmitted = true;
            if (is_string($value) || is_int($value) || is_float($value)) {
                $rates[$key] = (string) $value;
            }
        }
        if ($ratesSubmitted) {
            $input['rates'] = $rates;
        }

        if (AgentSettingsConfig::submitted((array) $request->post())) {
            $input['agent_settings'] = [
                'update_allow_root' => AgentSettingsConfig::fromForm((array) $request->post()),
            ];
        }

        if (ServerBackupResticConfig::submitted((array) $request->post())) {
            $input['backup_restic'] = ServerBackupResticConfig::fromForm((array) $request->post());
        }

        $range = $request->post('port_range');
        if (is_array($range)) {
            $input['port_range'] = $range;
        } elseif (is_string($range) && trim($range) !== '') {
            $input['port_range'] = trim($range);
        } else {
            $start = $request->post('port_range_start');
            $end = $request->post('port_range_end');
            $start = is_scalar($start) ? trim((string) $start) : '';
            $end = is_scalar($end) ? trim((string) $end) : '';
            if ($start !== '' || $end !== '') {
                $input['port_range'] = ['start' => $start, 'end' => $end];
            }
        }

        return $input;
    }

    /**
     * Fingerprint SHA-256 sertifikat agent untuk dokumen server.
     *
     * `ServerResolver::validate()` sudah menghitungnya; helper ini menjaga
     * invarian "fingerprint selalu ada & konsisten dengan PEM" tanpa menghitung
     * ulang saat nilainya sudah ada (openssl tidak dipanggil dua kali).
     *
     * @param array<string,mixed> $server
     */
    public function fingerprint(array $server): string
    {
        $fingerprint = trim((string) ($server['tls_fingerprint'] ?? ''));
        if ($fingerprint !== '') {
            return $fingerprint;
        }

        return ServerResolver::fingerprintFromPem((string) ($server['tls_cert_pem'] ?? ''));
    }

    /**
     * Dokumen server untuk halaman/JSON: rahasia dibuang, ditambah penanda
     * `has_token` supaya UI tetap tahu token sudah terpasang.
     *
     * @param array<string,mixed> $server
     * @return array<string,mixed>
     */
    public function publicServer(array $server): array
    {
        $hasToken = trim((string) ($server['token'] ?? $server['token_ref'] ?? '')) !== '';
        unset($server['token'], $server['token_ref'], $server['tls_cert_pem'], $server['restic']);
        $server['has_token'] = $hasToken;
        // Konfigurasi backup restic per server: diganti ringkasan publik
        // (tanpa secret). Key `restic` migrasi lama tidak pernah dibocorkan.
        $server['backup_restic'] = ServerBackupResticConfig::publicView(
            is_array($server['backup_restic'] ?? null) ? $server['backup_restic'] : null
        );
        $server['agent_settings'] = AgentSettingsConfig::publicView(
            is_array($server['agent_settings'] ?? null) ? $server['agent_settings'] : null
        );
        // Ringkasan kompatibilitas versi (F4 lanjutan) untuk halaman Servers:
        // `ok`/`errors`/`warnings` + versi yang terlibat. Murni turunan dokumen
        // server (tanpa jaringan, tanpa rahasia) — server lokal selalu `ok`.
        $server['agent_compat'] = AgentVersionGate::check($server);

        return $server;
    }

    /**
     * Dokumen server untuk form edit: token **dikosongkan** (rahasia tidak
     * dirender; kosong saat submit = tidak diubah), PEM dibiarkan apa adanya
     * (sertifikat self-signed bukan rahasia, plan §11.5) + `has_token`.
     *
     * @param array<string,mixed>|null $server
     * @param bool|null                $hasToken penanda "token sudah terpasang";
     *                                           `null` = disimpulkan dari dokumen
     *                                           (dipakai saat form dirender ulang
     *                                           setelah update gagal, karena input
     *                                           lama tokennya memang kosong)
     * @return array<string,mixed>|null
     */
    public function formServer(?array $server, ?bool $hasToken = null): ?array
    {
        if ($server === null) {
            return null;
        }

        $hasToken ??= trim((string) ($server['token'] ?? $server['token_ref'] ?? '')) !== '';
        unset($server['token_ref'], $server['restic']);
        // Rahasia tidak pernah dirender: token dikosongkan (kosong saat submit =
        // tidak diubah; nilai tersimpan tetap dipertahankan controller).
        $server['token'] = '';
        $server['has_token'] = $hasToken;
        // Rahasia backup restic tidak pernah dirender: field isian dikosongkan,
        // yang tersisa hanya ringkasan publik + penanda "sudah tersimpan".
        $server['backup_restic'] = ServerBackupResticConfig::publicView(
            is_array($server['backup_restic'] ?? null) ? $server['backup_restic'] : null
        );

        return $server;
    }

    /**
     * @param array<string,mixed>|null $server   dokumen (edit) atau input lama (form gagal)
     * @param array<int,string>        $errors
     * @param bool|null                $hasToken penanda token tersimpan (lihat `formServer()`)
     * @return array<string,mixed>
     */
    public function formVars(?array $server, array $errors, bool $isEdit, ?bool $hasToken = null): array
    {
        return [
            'server' => $isEdit ? $this->formServer($server, $hasToken) : $server,
            'errors' => $errors,
            'isEdit' => $isEdit,
            'active' => 'servers',
        ];
    }

    /**
     * Daftar capabilities dari respons `/version` (array string; entri lain
     * dibuang) — dipakai control plane untuk menolak op yang tidak didukung.
     *
     * @return array<int,string>
     */
    public function capabilities(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Pesan galat koneksi dalam bahasa Indonesia + petunjuk tindakan.
     *
     * Pesan `AgentError` sudah disanitasi pemiliknya (token/signature di-redaksi),
     * tetapi **identitas server** (`base_url`/host internal, blok PEM) juga harus
     * dibuang dari pesan yang tampil — itu **satu pintu**
     * `AgentError::sanitizeForServer()` (jangan memakai `sanitize()` di sini dan
     * jangan menyalin regex `base_url`).
     *
     * @param array<string,mixed> $server
     */
    public function friendlyError(AgentError $e, array $server): string
    {
        $detail = AgentError::sanitizeForServer($e->getMessage(), $server);

        $hint = match ($e->reason) {
            AgentError::UNREACHABLE => 'Agent tidak bisa dihubungi (koneksi/timeout/DNS). Periksa URL, apakah container agent hidup, dan firewall allowlist IP dashboard.',
            AgentError::TLS_FAILED => 'Verifikasi TLS gagal: sertifikat agent kemungkinan berubah. Bandingkan fingerprint di form edit server dengan keluaran agent/install.sh di server itu, lalu tempel PEM sertifikat yang baru.',
            AgentError::UNAUTHORIZED => 'Token agent ditolak. Salin ulang token dari keluaran agent/install.sh di server itu (token hanya ditampilkan sekali saat instalasi).',
            AgentError::NOT_FOUND => 'Endpoint agent tidak ditemukan (404) — versi agent mungkin tidak cocok dengan control plane ini.',
            AgentError::UNSUPPORTED => 'Agent tidak mendukung permintaan ini (versi agent terlalu lama?).',
            AgentError::SERVER_ERROR => 'Agent gagal memproses permintaan (5xx). Periksa log agent di server itu.',
            AgentError::BAD_RESPONSE => 'Respons agent tidak sesuai kontrak (bukan JSON). Periksa versi agent.',
            AgentError::INVALID_CONFIG => 'Konfigurasi server cacat sehingga panggilan ke agent dibatalkan.',
            default => 'Gagal menghubungi agent.',
        };

        return $detail === '' ? $hint : $hint . ' Detail: ' . $detail;
    }

    /** Nama sudah dipakai server **lain**? (keunikan nama = global di store). */
    public function nameTakenByOther(string $name, string $id): bool
    {
        $other = $this->servers->findByName($name);

        return $other !== null && (string) ($other['id'] ?? '') !== $id;
    }
}
