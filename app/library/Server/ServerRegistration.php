<?php
declare(strict_types=1);

namespace app\library\Server;

use app\library\Agent\AgentSettingsConfig;
use app\library\Deploy\ServerResolver;
use app\library\Relocate\ServerResticConfig;
use app\library\Storage\ServerStore;
use RuntimeException;

/**
 * Penulisan dokumen server dari input form (tambah & perbarui) — dipindahkan
 * apa adanya dari `ServerController`.
 *
 * Controller tetap pemilik respons (form/JSON/redirect) dan pemilik **seam**
 * sinkronisasi (`agentSettingsSync()`/`resticSync()`); kelas ini hanya:
 * validasi lewat {@see ServerResolver}, normalisasi subdokumen
 * restic/agent_settings, dan penulisan baris lewat {@see ServerStore}.
 *
 * Hasil selalu berbentuk array (bukan exception) supaya controller dapat
 * merender ulang form dengan input lama:
 *  - `create()`: `ok`, `error`, `name`;
 *  - `update()`: `ok`, `error`, `input` (input yang dipakai saat gagal),
 *    `has_token` (penanda token tersimpan), `name`, `settings` (subdokumen
 *    agent_settings yang perlu didorong ke agent, `null` = tidak disubmit), dan
 *    `restic` (konfigurasi restic yang perlu didorong, `null` = tidak disubmit).
 *
 * `settings`/`restic` hanya berisi nilai non-`null` bila baris benar-benar
 * berubah; urutan efek samping (tulis → agent settings → restic) tetap milik
 * controller.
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

            $restic = ServerResticConfig::merge(
                is_array($input['restic'] ?? null) ? $input['restic'] : [],
                null
            );
            if ($restic !== null) {
                $server['restic'] = $restic;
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
     * @return array{ok:bool,error:string,input:array<string,mixed>,has_token:bool,name:string,settings:array<string,mixed>|null,restic:array<string,mixed>|null}
     */
    public function update(string $id, array $server, array $input): array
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
            'restic' => null,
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

            $resticSubmitted = array_key_exists('restic', $input);
            $restic = $resticSubmitted
                ? ServerResticConfig::merge(
                    is_array($input['restic']) ? $input['restic'] : [],
                    is_array($server['restic'] ?? null) ? $server['restic'] : null
                )
                : (is_array($server['restic'] ?? null) ? $server['restic'] : null);

            $this->servers->update($id, static function (array &$row) use ($doc, $identityChanged, $ratesSubmitted, $resticSubmitted, $restic, $settingsSubmitted, $agentSettings): void {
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

                // Konfigurasi restic hanya ditulis bila form mengirim field-nya
                // (form lama/halaman lain tidak menghapus konfigurasi tersimpan).
                if ($resticSubmitted) {
                    if ($restic === null) {
                        unset($row['restic']);
                    } else {
                        $row['restic'] = $restic;
                    }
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
            'restic' => $resticSubmitted && $restic !== null ? $restic : null,
        ];
    }
}
