<?php
declare(strict_types=1);

namespace app\library\Server;

use support\Request;

/**
 * Pembacaan input aksi pemeliharaan host Docker (`/servers/{id}/docker-host/*`)
 * — dipindahkan apa adanya dari `ServerController`.
 *
 * Payload JSON/aksi: form (`post()`) diutamakan, lalu body JSON (pemanggil
 * `fetch` ber-`Content-Type: application/json`). Normalisasi `names` untuk prune
 * **fail-closed**: satu entri tidak sah menolak seluruh permintaan (tidak ada
 * nama yang diteruskan sebagian).
 */
final class ServerDockerHostInput
{
    /** Batas nama network per permintaan prune (sama dengan endpoint agent). */
    private const MAX_PRUNE_NAMES = 200;

    /** Pola nama network Docker yang boleh diteruskan (fail-closed). */
    private const NETWORK_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/';

    /**
     * Payload request JSON/aksi: form (`post()`) diutamakan, lalu body JSON
     * (pemanggil `fetch` ber-`Content-Type: application/json`). Body yang bukan
     * objek ⇒ `[]` (tanpa melempar).
     *
     * @return array<string,mixed>
     */
    public function dockerHostPayload(Request $request): array
    {
        $post = $request->post();
        if (is_array($post) && $post !== []) {
            return $post;
        }

        $decoded = json_decode((string) $request->rawBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Normalisasi input `names` untuk prune: array (`names[]`) atau string
     * dipisah koma. Entri kosong diabaikan; entri tidak sah = tolak seluruh
     * permintaan (tanpa meneruskan sebagian).
     *
     * @return list<string>|string daftar nama; string = pesan 400
     */
    public function dockerHostPruneNames(Request $request): array|string
    {
        $payload = $this->dockerHostPayload($request);
        $raw = $payload['names'] ?? ($payload['names[]'] ?? null);

        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return 'Parameter `names` wajib berisi nama network.';
        }
        if (count($raw) > self::MAX_PRUNE_NAMES) {
            return 'Maksimal ' . self::MAX_PRUNE_NAMES . ' nama network per permintaan.';
        }

        $clean = [];
        foreach ($raw as $entry) {
            if (!is_scalar($entry)) {
                return '`names` memuat nama network yang tidak sah.';
            }
            $name = trim((string) $entry);
            if ($name === '') {
                continue;
            }
            if (preg_match(self::NETWORK_NAME_PATTERN, $name) !== 1) {
                // Pesan sengaja tidak menggemakan nilai kiriman klien.
                return '`names` memuat nama network yang tidak sah.';
            }
            $clean[$name] = true;
        }

        if ($clean === []) {
            return 'Parameter `names` wajib berisi minimal satu nama network.';
        }

        return array_keys($clean);
    }
}
