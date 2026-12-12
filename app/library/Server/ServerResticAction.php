<?php
declare(strict_types=1);

namespace app\library\Server;

use app\library\Deploy\ServerResolver;
use app\library\Relocate\ServerResticConfig;

/**
 * Aksi repo restic (`POST /servers/{id}/restic/test|init`) — bagian keputusan &
 * bentuk JSON-nya, dipindahkan apa adanya dari `ServerController`.
 *
 * Controller tetap pemilik seam `resticSync()`/`recordResticSync()`: prasyarat
 * (server ada, bukan lokal, konfigurasi lengkap) diperiksa **sebelum** seam
 * dipanggil, dan hasil seam dipetakan ke `[status HTTP, body]`.
 *
 * Galat agent disanitasi pemiliknya (`ServerResticConfig::sync()`), jadi body
 * 422 hanya memuat `error` apa adanya — tanpa token/passphrase.
 */
final class ServerResticAction
{
    /**
     * Prasyarat aksi restic: `null` = boleh lanjut, selain itu `[status, body]`.
     *
     * Server lokal memakai konfigurasi restic dari `.env` dashboard (repo diuji
     * dari host dashboard), dan repo tanpa repository + passphrase ditolak lebih
     * awal supaya tidak ada panggilan jaringan sia-sia.
     *
     * @param array<string,mixed> $server
     * @return array{0:int,1:array<string,mixed>}|null
     */
    public function precheck(array $server): ?array
    {
        if (ServerResolver::isLocal($server)) {
            return [422, [
                'code' => 1,
                'error' => 'Server lokal memakai konfigurasi restic dari .env dashboard; repo diuji dari host dashboard.',
            ]];
        }

        if (!ServerResticConfig::isComplete($this->config($server))) {
            return [422, [
                'code' => 1,
                'error' => 'Lengkapi Repository + Passphrase restic dulu, lalu simpan server.',
            ]];
        }

        return null;
    }

    /**
     * Konfigurasi restic tersimpan pada dokumen server.
     *
     * @param array<string,mixed> $server
     * @return array<string,mixed>
     */
    public function config(array $server): array
    {
        return is_array($server['restic'] ?? null) ? $server['restic'] : [];
    }

    /**
     * Hasil seam `resticSync()` (sudah dicatat pemanggil) ⇒ `[status, body]`.
     *
     * @param array{ok:bool,error:string,action:string,repository:string,snapshots:?int} $result
     * @param array<string,mixed>                                                        $stored konfigurasi tersimpan (untuk ringkasan publik)
     * @return array{0:int,1:array<string,mixed>}
     */
    public function result(array $result, array $stored): array
    {
        if (!$result['ok']) {
            return [422, ['code' => 1, 'error' => $result['error']]];
        }

        return [200, [
            'code' => 0,
            'action' => $result['action'],
            'repository' => $result['repository'],
            'snapshots' => $result['snapshots'],
            'restic' => ServerResticConfig::publicView($stored),
        ]];
    }
}
