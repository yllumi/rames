<?php
declare(strict_types=1);

namespace app\library\Domain;

use app\library\Deploy\DeployWorkerLauncher;
use app\library\Deploy\PlacementPolicy;
use app\library\Deploy\ServerResolver;
use app\library\Storage\ServerStore;
use RuntimeException;
use Throwable;

/**
 * Satu sumber kebijakan **penempatan domain parkir** (fase 5c).
 *
 * Kebijakan produk (sama semangatnya dengan {@see PlacementPolicy} untuk app):
 * dashboard = control plane, seluruh runtime ada di server **agent**.
 *
 *  - **Registrasi/perubahan** domain parkir wajib menunjuk server `kind=agent`
 *    ({@see self::assertCreatableTarget()}). `server_id` kosong/`local`/server
 *    non-agent ditolak **sebelum** efek samping apa pun.
 *  - Entri lama ber-`server_id='local'` (legacy) **tetap tampil** (baca status
 *    & SSL), tetapi semua aksi **tulis** — ubah mode/konten, tulis/hapus
 *    vhost, terbitkan/perbarui/cabut sertifikat — ditolak
 *    ({@see self::assertWritable()}). Dashboard tidak lagi menulis Nginx atau
 *    menjalankan certbot di host-nya sendiri.
 *  - **Hapus entri (record)** tetap boleh untuk entri legacy
 *    ({@see self::RECORD_DELETE_ACTION}) — pembersihan metadata tidak
 *    menyentuh runtime.
 *
 * Daftar aksi tulis **tidak** disalin dari `PlacementPolicy` (itu daftar mode
 * worker app): di sini aksinya adalah op agent domain parkir
 * ({@see DeployWorkerLauncher::PARKED_OPS}), satu sumber daftar itu.
 *
 * Kelas statik murni — tanpa I/O selain resolusi registry server yang
 * disuntikkan pemanggil, sehingga mudah diuji dan dipakai controller, manager,
 * issuer SSL, dan worker.
 */
final class ParkedTargetPolicy
{
    /**
     * Aksi **hapus record** entri legacy — satu-satunya aksi yang tetap
     * diizinkan tanpa server agent (tidak menulis runtime).
     */
    public const RECORD_DELETE_ACTION = 'record_delete';

    /**
     * Aksi tulis yang wajib berjalan di host agent (subset
     * {@see DeployWorkerLauncher::PARKED_OPS}) + aksi hapus record.
     *
     * @var array<int,string>
     */
    public const ACTIONS = [
        'parked_nginx_write',
        'parked_nginx_remove',
        'parked_ssl_issue',
        'parked_ssl_revoke',
        self::RECORD_DELETE_ACTION,
    ];

    /**
     * `server_id` efektif entri; `''`/absen = legacy server lokal
     * ({@see ServerStore::LOCAL_ID}).
     *
     * @param array<string,mixed> $entry
     */
    public static function serverIdOf(array $entry): string
    {
        $id = is_scalar($entry['server_id'] ?? null) ? trim((string) $entry['server_id']) : '';

        return $id !== '' ? $id : ServerStore::LOCAL_ID;
    }

    /**
     * Entri berada di server lokal (dashboard) — legacy, read-only.
     *
     * @param array<string,mixed> $entry
     */
    public static function isLegacyLocal(array $entry): bool
    {
        return self::isLegacyLocalId(self::serverIdOf($entry));
    }

    /**
     * `server_id` mentah menunjuk server lokal (`''`/absen = legacy `local`).
     */
    public static function isLegacyLocalId(string $serverId): bool
    {
        $id = trim($serverId);

        return $id === '' || $id === ServerStore::LOCAL_ID;
    }

    /**
     * Target **registrasi/perubahan** wajib server agent.
     *
     * `null` = server tidak ditemukan/`server_id` kosong — jangan pernah jatuh
     * diam-diam ke server lokal. Pesan memakai satu sumber validasi
     * {@see PlacementPolicy::assertAgentTarget()} (server non-agent, termasuk
     * baris `local`, ditolak dengan pesan yang menyebut jalan keluarnya).
     *
     * @param array<string,mixed>|null $server dokumen server hasil resolver
     * @param string                   $context nama aksi untuk pesan galat
     *
     * @throws RuntimeException target bukan server agent / belum dipilih
     */
    public static function assertCreatableTarget(?array $server, string $context): void
    {
        PlacementPolicy::assertAgentTarget($server, $context);
    }

    /**
     * Gerbang **aksi tulis** satu entri (termasuk entri legacy).
     *
     * @param array<string,mixed> $entry
     * @param string              $action op agent ({@see DeployWorkerLauncher::PARKED_OPS})
     *                                    atau {@see self::RECORD_DELETE_ACTION}
     *
     * @throws RuntimeException entri legacy + aksi tulis
     */
    public static function assertWritable(array $entry, string $action): void
    {
        $action = trim($action);
        if ($action === '') {
            $action = 'aksi tulis';
        }

        if (!in_array($action, self::ACTIONS, true)) {
            throw new RuntimeException(
                'Aksi "' . $action . '" bukan aksi domain parkir yang dikenal ('
                . implode(', ', self::ACTIONS) . ').'
            );
        }

        if (!self::isLegacyLocal($entry) || $action === self::RECORD_DELETE_ACTION) {
            return;
        }

        throw new RuntimeException(
            'Domain parkir "' . self::label($entry) . '" berada di server lokal (legacy): aksi tulis "'
            . $action . '" tidak diizinkan — dashboard tidak lagi menulis vhost/SSL di host ini. '
            . 'Daftarkan ulang domain ini di server agent, atau hapus entrinya (hapus record tetap boleh).'
        );
    }

    /**
     * Dokumen server agent pemilik entri (resolusi registry + gerbang agent).
     *
     * Dipakai semua aksi tulis domain parkir **sebelum** efek samping. Server
     * yang sudah dihapus dari registry, atau yang bukan agent, ditolak dengan
     * pesan yang menyebut entri & tindakannya.
     *
     * @param array<string,mixed> $entry
     * @param ServerResolver|null $resolver registry server (seam uji)
     * @param string              $action   op agent ({@see DeployWorkerLauncher::PARKED_OPS})
     * @param string              $context  frasa aksi untuk pesan galat (default: `$action`)
     * @return array<string,mixed> dokumen server `kind=agent`
     *
     * @throws RuntimeException entri legacy, server tak dikenal, atau non-agent
     */
    public static function resolveTarget(
        array $entry,
        ?ServerResolver $resolver,
        string $action,
        string $context = '',
    ): array {
        self::assertWritable($entry, $action);

        $serverId = self::serverIdOf($entry);
        try {
            $server = ($resolver ?? new ServerResolver())->resolve($serverId);
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Server "' . $serverId . '" pemilik domain parkir "' . self::label($entry) . '" tidak ditemukan di '
                . 'registry server (' . $e->getMessage() . ') — aksi dibatalkan, tidak dijalankan di server lokal.'
            );
        }

        self::assertCreatableTarget($server, trim($context) !== '' ? trim($context) : $action);

        return $server;
    }

    /**
     * Label entri untuk pesan galat/log (domain, atau id bila domain kosong).
     *
     * @param array<string,mixed> $entry
     */
    public static function label(array $entry): string
    {
        $domain = strtolower(trim(is_scalar($entry['domain'] ?? null) ? (string) $entry['domain'] : ''));
        if ($domain !== '') {
            return $domain;
        }

        $id = trim(is_scalar($entry['id'] ?? null) ? (string) $entry['id'] : '');

        return $id !== '' ? $id : '?';
    }
}
