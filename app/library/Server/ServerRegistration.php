<?php
declare(strict_types=1);

namespace app\library\Server;

use app\library\Agent\AgentSettingsConfig;
use app\library\Deploy\ServerResolver;
use app\library\Storage\ServerStore;
use RuntimeException;

/**
 * Penulisan dokumen server dari input form (tambah & perbarui) — dipindahkan
 * apa adanya dari `ServerController`.
 *
 * Controller tetap pemilik respons (form/JSON/redirect) dan pemilik **seam**
 * sinkronisasi (`agentSettingsSync()`/`backupResticSync()`); kelas ini hanya:
 * validasi lewat {@see ServerResolver}, normalisasi subdokumen
 * backup_restic/agent_settings, dan penulisan baris lewat {@see ServerStore}.
 *
 * Hasil selalu berbentuk array (bukan exception) supaya controller dapat
 * merender ulang form dengan input lama:
 *  - `create()`: `ok`, `error`, `name`;
 *  - `update()`: `ok`, `error`, `input` (input yang dipakai saat gagal),
 *    `has_token` (penanda token tersimpan), `name`, `settings` (subdokumen
 *    agent_settings yang perlu didorong ke agent, `null` = tidak disubmit), dan
 *    `backup_restic` (konfigurasi backup restic yang berubah & perlu
 *    disinkronkan, `null` = tidak disubmit/tidak berubah).
 *
 * Sinkronisasi `backup_restic` bersifat **fail-fast**: callable `$beforeWrite`
 * dipanggil SEBELUM baris ditulis; exception darinya membatalkan update tanpa
 * menulis store. Agent settings tetap best-effort setelah tulis (milik
 * controller).
 */
final class ServerRegistration
{
    public function __construct(
        private readonly ServerStore $servers,
        private readonly ServerResolver $resolver,
        private readonly ServerPayload $payload,
    ) {
    }

    /**
     * Tambah server agent baru.
     *
     * `resolver->validate()` menormalkan seluruh field, **menghitung
     * `tls_fingerprint`** dari PEM (`ServerResolver::fingerprintFromPem()`), dan
     * menolak `kind=local` (server lokal hanya milik sistem).
     *
     * @param array<string,mixed> $input
     * @return array{ok:bool,error:string,name:string}
     */
    public function create(array $input): array
    {
        try {
            $server = $this->resolver->validate($input);
            $server['tls_fingerprint'] = $this->payload->fingerprint($server);
            $server['status'] = 'unknown';

            if (array_key_exists('backup_restic', $input)) {
                $backup = ServerBackupResticConfig::merge(
                    is_array($input['backup_restic']) ? $input['backup_restic'] : [],
                    null
                );
                if ($backup !== null) {
                    throw new RuntimeException(
                        'Konfigurasi backup volume restic diatur dari halaman detail server agent setelah server terdaftar.'
                    );
                }
            }

            if (is_array($input['agent_settings'] ?? null)) {
                $server['agent_settings'] = AgentSettingsConfig::merge(
                    (bool) ($input['agent_settings']['update_allow_root'] ?? false),
                    null
                );
            }

            $created = $this->servers->create($server);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'name' => ''];
        }

        return ['ok' => true, 'error' => '', 'name' => (string) ($created['name'] ?? '')];
    }

    /**
     * Perbarui baris **server lokal**: hanya field yang dikembalikan
     * `ServerResolver::validateLocal()` (domain/notes/rates yang dikirim) yang
     * ditulis; sisanya dipertahankan apa adanya. Validator adalah satu sumber
     * aturan field mana yang boleh berubah vs dikunci.
     *
     * @param array<string,mixed> $server dokumen tersimpan
     * @param array<string,mixed> $input  hasil {@see ServerPayload::serverInput()}
     * @return array{ok:bool,error:string}
     */
    public function updateLocal(array $server, array $input): array
    {
        try {
            $doc = ServerResolver::validateLocal($input, $server);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        $this->servers->update(ServerStore::LOCAL_ID, static function (array &$row) use ($doc): void {
            foreach ($doc as $field => $value) {
                $row[$field] = $value;
            }
        });

        return ['ok' => true, 'error' => ''];
    }

    /**
     * Perbarui server agent.
     *
     * Token/PEM yang dikosongkan (form edit tidak menampilkan rahasia) berarti
     * "tidak diubah" — nilai tersimpan dipakai agar validasi tetap lengkap (alias
     * lama `token_ref` tetap dihormati saat membaca). Bila
     * `base_url`/`token`/`tls_cert_pem` berubah, state koneksi lama (`status`,
     * `agent_version`, `capabilities`, `last_seen_at`) direset ke `unknown`
     * karena tidak lagi menggambarkan endpoint yang baru.
     *
     * @param array<string,mixed> $server dokumen tersimpan
     * @param array<string,mixed> $input  hasil {@see ServerPayload::serverInput()}
     * @param callable(array<string,mixed>,array<string,mixed>):mixed|null $beforeWrite
     *        dipanggil sebelum baris ditulis bila `backup_restic` berubah (melempar
     *        RuntimeException ⇒ update dibatalkan tanpa menulis store)
     * @return array{ok:bool,error:string,input:array<string,mixed>,has_token:bool,name:string,settings:array<string,mixed>|null,backup_restic:array<string,mixed>|null}
     */
    public function update(string $id, array $server, array $input, ?callable $beforeWrite = null): array
    {
        $storedToken = (string) ($server['token'] ?? $server['token_ref'] ?? '');
        $storedPem = (string) ($server['tls_cert_pem'] ?? '');
        if (trim((string) ($input['token'] ?? '')) === '') {
            $input['token'] = $storedToken;
        }
        if (trim((string) ($input['tls_cert_pem'] ?? '')) === '') {
            $input['tls_cert_pem'] = $storedPem;
        }
        $input['kind'] = 'agent';

        // Nilai yang dikembalikan ke controller pada jalur gagal (render ulang form).
        $failed = [
            'ok' => false,
            'error' => '',
            'input' => $input + ['id' => $id],
            'has_token' => $storedToken !== '',
            'name' => '',
            'settings' => null,
            'backup_restic' => null,
        ];

        try {
            $doc = $this->resolver->validate($input);
            $doc['tls_fingerprint'] = $this->payload->fingerprint($doc);

            if ($this->payload->nameTakenByOther($doc['name'], $id)) {
                throw new RuntimeException(sprintf('Nama server "%s" sudah dipakai server lain.', $doc['name']));
            }

            // Endpoint/kredensial berganti ⇒ jejak koneksi lama tidak berlaku lagi.
            $identityChanged = $doc['base_url'] !== (string) ($server['base_url'] ?? '')
                || $doc['token'] !== $storedToken
                || $doc['tls_cert_pem'] !== trim($storedPem);

            $ratesSubmitted = array_key_exists('rates', $input);

            $settingsSubmitted = array_key_exists('agent_settings', $input);
            $agentSettings = $settingsSubmitted
                ? AgentSettingsConfig::merge(
                    (bool) ($input['agent_settings']['update_allow_root'] ?? false),
                    is_array($server['agent_settings'] ?? null) ? $server['agent_settings'] : null
                )
                : (is_array($server['agent_settings'] ?? null) ? $server['agent_settings'] : null);

            $backupSubmitted = array_key_exists('backup_restic', $input);
            $existingBackup = is_array($server['backup_restic'] ?? null) ? $server['backup_restic'] : null;
            $backup = $backupSubmitted
                ? ServerBackupResticConfig::merge(
                    is_array($input['backup_restic']) ? $input['backup_restic'] : [],
                    $existingBackup
                )
                : null;
            $backupChanged = $backup !== null
                && !self::sameBackupConfig($existingBackup, $backup);

            if ($backupSubmitted && !$backupChanged) {
                $backup = null;
            }

            if ($backup !== null && $beforeWrite !== null) {
                $candidateDoc = array_merge($server, $doc, ['id' => $id]);
                $beforeWrite($candidateDoc, $backup);
            }

            if ($backup !== null) {
                $backup['synced_at'] = date('c');
                $backup['sync_error'] = '';
            }

            $this->servers->update($id, static function (array &$row) use ($doc, $identityChanged, $ratesSubmitted, $backupSubmitted, $backup, $settingsSubmitted, $agentSettings): void {
                // Hanya field yang dikelola form ini yang disentuh; `id`, `kind`,
                // `created_at`, `status`, `agent_version`, `capabilities`, dan
                // `last_seen_at` dipertahankan apa adanya (kecuali reset di bawah).
                $row['name'] = $doc['name'];
                $row['base_url'] = $doc['base_url'];
                $row['token'] = $doc['token'];
                unset($row['token_ref']); // bentuk kanonik memakai `token`
                $row['tls_cert_pem'] = $doc['tls_cert_pem'];
                $row['tls_fingerprint'] = $doc['tls_fingerprint'];
                $row['domain'] = $doc['domain'];
                $row['notes'] = $doc['notes'];
                $row['enabled'] = $doc['enabled'];

                if (array_key_exists('port_range', $doc)) {
                    $row['port_range'] = $doc['port_range'];
                } else {
                    unset($row['port_range']);
                }

                // Tarif per server hanya ditulis bila form mengirim field tarif
                // (form lama tanpa field tarif tidak menghapus tarif tersimpan).
                // Nilai kosong hasil normalisasi = hapus tarif (array kosong).
                if ($ratesSubmitted) {
                    $row['rates'] = $doc['rates'];
                }

                // Konfigurasi backup restic hanya ditulis bila form mengirim
                // field-nya dan nilainya benar-benar berubah.
                if ($backupSubmitted && $backup !== null) {
                    $row['backup_restic'] = $backup;
                }

                if ($settingsSubmitted && $agentSettings !== null) {
                    $row['agent_settings'] = $agentSettings;
                }

                if ($identityChanged) {
                    $row['status'] = 'unknown';
                    unset(
                        $row['agent_version'],
                        $row['capabilities'],
                        $row['min_control_plane_version'],
                        $row['last_seen_at']
                    );
                }
            });
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()] + $failed;
        }

        return [
            'ok' => true,
            'error' => '',
            'input' => $failed['input'],
            'has_token' => $storedToken !== '',
            'name' => (string) $doc['name'],
            // Hanya subdokumen yang benar-benar disubmit & valid yang didorong ke
            // agent (baris ini bukan server lokal — dijaga controller).
            'settings' => $settingsSubmitted && $agentSettings !== null ? $agentSettings : null,
            'backup_restic' => $backup,
        ];
    }

    /**
     * Konfigurasi backup restic sama secara isi? (abaikan jejak waktu/sinkron)
     *
     * @param array<string,mixed>|null $existing
     * @param array<string,mixed>      $candidate
     */
    private static function sameBackupConfig(?array $existing, array $candidate): bool
    {
        if ($existing === null) {
            return false;
        }
        foreach (ServerBackupResticConfig::STORED_KEYS as $key) {
            $a = is_scalar($existing[$key] ?? null) ? trim((string) $existing[$key]) : '';
            $b = is_scalar($candidate[$key] ?? null) ? trim((string) $candidate[$key]) : '';
            if ($a !== $b) {
                return false;
            }
        }

        return true;
    }
}
