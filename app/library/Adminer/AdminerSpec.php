<?php
declare(strict_types=1);

namespace app\library\Adminer;

/**
 * Normalisasi spec proxy Adminer dari config (tanpa I/O): default helper, batas
 * timeout ≤ 30 detik (aturan repo), prefix berawalan '/', dan direktori temp.
 *
 * Statik murni — dipakai {@see AdminerProxy::normalizeSpec()} dan diuji tanpa
 * Docker/HTTP.
 */
final class AdminerSpec
{
    /**
     * Default spec dari config (tanpa I/O).
     *
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    public static function normalize(array $overrides): array
    {
        $defaults = [
            'base_url' => 'http://' . (string) config('deploy.adminer_container', 'rames-adminer')
                . ':' . AdminerHelper::PORT,
            'prefix' => '/',
            'timeout' => (int) config('deploy.adminer_proxy_timeout', 30),
            'max_bytes' => (int) config('deploy.adminer_proxy_max_bytes', 67108864),
            'temp_dir' => runtime_path() . '/adminer-proxy',
            // Konteks proxy (`X-Forwarded-*`) — BUKAN nilai dari klien:
            // `forwarded_proto` = skema permintaan dashboard (http/https),
            // `forwarded_for` = alamat klien dashboard (REMOTE_ADDR, IP saja).
            // Keduanya opsional; kosong → `http` & tanpa `X-Forwarded-For`.
            'forwarded_proto' => '',
            'forwarded_for' => '',
            'credentials' => [],
        ];

        $spec = array_replace($defaults, array_intersect_key($overrides, $defaults));

        // Aturan repo: klien HTTP tidak boleh punya timeout > 30 detik.
        $spec['timeout'] = max(1, min(30, (int) $spec['timeout']));
        $spec['max_bytes'] = max(1024, (int) $spec['max_bytes']);
        $spec['prefix'] = '/' . trim((string) $spec['prefix'], '/');
        $spec['base_url'] = rtrim((string) $spec['base_url'], '/');
        $spec['temp_dir'] = rtrim((string) $spec['temp_dir'], '/');

        return $spec;
    }
}
