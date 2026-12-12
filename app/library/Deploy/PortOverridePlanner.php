<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Docker\AppPorts;
use RuntimeException;

/**
 * Perencanaan perubahan port container dari input form dan penentuan
 * `primary_port` hasil rencana.
 *
 * Host port **tidak pernah** diubah — identitas baris adalah host port, karena
 * host port adalah kontrak `proxy_pass` Nginx (lihat {@see PortOverrides}).
 * Statik murni tanpa state; tanpa I/O selain pembacaan array `$app`.
 */
final class PortOverridePlanner
{
    private const MIN_PORT = 1;
    private const MAX_PORT = 65535;

    /**
     * Hitung rencana port dari input form.
     *
     * Identitas baris = **host port** (unik per app, tidak pernah berubah):
     * `$posted` = `ports[<service>][<host>] = "<port container>"` (nilai string).
     * Nilai kosong/null = port container lama dipertahankan. Host port itu
     * sendiri **tidak pernah** diubah oleh method ini — nilainya diambil apa
     * adanya dari `$rows`.
     *
     * Fail-fast (`RuntimeException`, pesan menyebut service/host) bila:
     *  - service+host tidak ada di `$rows` (input asing / halaman basi);
     *  - baris hanya-diekspos (`host === null`, tanpa identitas host) dikirimi
     *    nilai — tidak ada yang bisa dipetakan;
     *  - baris non-editable (port range / IP bind / bentuk tak terbaca)
     *    dikirimi nilai berbeda;
     *  - nilai bukan angka murni atau di luar 1..65535;
     *  - pasangan (host, port container) menjadi duplikat di dalam rencana.
     *
     * Port container **boleh** sama pada host port berbeda (`8080:80` dan
     * `8081:80`) — Docker mengizinkannya.
     *
     * `$usedPorts` (host port milik app **lain** di server yang sama) sengaja
     * **tidak** dipakai lagi untuk menolak: host port tidak pernah berubah,
     * jadi operasi ini tidak mungkin menciptakan konflik host baru. Parameter
     * dipertahankan di signature supaya pemanggil tidak perlu berubah.
     *
     * @param array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}> $rows
     * @param array<int|string,mixed> $posted
     * @param array<int,int|string>   $usedPorts tidak dipakai (lihat catatan di atas)
     * @return array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>
     */
    public static function plan(array $rows, array $posted, array $usedPorts): array
    {
        // Identitas form = host port; baris tanpa host tidak punya identitas dan
        // tidak bisa dialamatkan input (dikumpulkan terpisah untuk pesan jelas).
        $byHost = [];
        $exposed = [];
        foreach ($rows as $i => $row) {
            $service = (string) $row['service'];
            if ($row['host'] === null) {
                $key = $service . '|' . (int) $row['container'];
                if (!isset($exposed[$key])) {
                    $exposed[$key] = $i;
                }
                continue;
            }
            $key = $service . '|' . (int) $row['host'];
            if (!isset($byHost[$key])) {
                $byHost[$key] = $i;
            }
        }

        $containers = [];
        foreach ($rows as $i => $row) {
            $containers[$i] = (int) $row['container'];
        }

        foreach ($posted as $rawService => $entries) {
            $service = trim((string) $rawService);
            if (!is_array($entries)) {
                throw new RuntimeException(
                    'Format port tidak valid pada service "' . $service . '": setiap service wajib berupa '
                    . 'map {host port: port container}, bukan nilai skalar.'
                );
            }

            foreach ($entries as $rawHost => $value) {
                $hostKey = trim((string) $rawHost);
                $host = ctype_digit($hostKey) ? (int) $hostKey : 0;
                $validHost = $host >= self::MIN_PORT && $host <= self::MAX_PORT;

                $index = $validHost ? ($byHost[$service . '|' . $host] ?? null) : null;
                if ($index === null) {
                    if ($validHost && isset($exposed[$service . '|' . $host])) {
                        throw new RuntimeException(
                            'Port ' . $host . ' pada service "' . $service . '" hanya diekspos di jaringan '
                            . 'container (tidak dipublikasikan ke host), jadi tidak ada host port yang bisa '
                            . 'dipakai sebagai identitas — port ini tidak bisa diubah dari dashboard.'
                        );
                    }
                    throw new RuntimeException(
                        'Host port ' . ($hostKey === '' ? '(kosong)' : $hostKey)
                        . ' pada service "' . $service . '" tidak dikenal untuk app ini. '
                        . 'Muat ulang halaman lalu coba lagi.'
                    );
                }

                if ($value !== null && !is_scalar($value)) {
                    throw new RuntimeException(
                        'Port container untuk host port ' . $host . ' pada service "' . $service
                        . '" tidak sah (harus angka 1-' . self::MAX_PORT . ').'
                    );
                }

                $text = trim((string) $value);
                if ($text === '') {
                    continue;   // kosong = pertahankan port container lama
                }

                $row = $rows[$index];

                if (!$row['editable']) {
                    $unchanged = (int) $row['container'] >= self::MIN_PORT
                        && $text === (string) (int) $row['container'];
                    if (!$unchanged) {
                        throw new RuntimeException(self::lockedMessage($row));
                    }
                    continue;
                }

                if (!ctype_digit($text)) {
                    throw new RuntimeException(
                        'Port container "' . $text . '" untuk host port ' . $host . ' pada service "'
                        . $service . '" tidak sah (harus angka 1-' . self::MAX_PORT . ').'
                    );
                }
                $container = (int) $text;
                if ($container < self::MIN_PORT || $container > self::MAX_PORT) {
                    throw new RuntimeException(
                        'Port container "' . $text . '" untuk host port ' . $host . ' pada service "'
                        . $service . '" di luar rentang 1-' . self::MAX_PORT . '.'
                    );
                }

                $containers[$index] = $container;
            }
        }

        $plan = [];
        foreach ($rows as $i => $row) {
            $plan[] = [
                'service' => (string) $row['service'],
                'container' => $containers[$i],
                'host' => $row['host'] === null ? null : (int) $row['host'],
                'protocol' => (string) $row['protocol'],
                'raw' => $row['raw'],
                'editable' => (bool) $row['editable'],
            ];
        }

        self::assertNoDuplicateMappings($plan);

        return $plan;
    }

    /**
     * Host port yang sedang menjadi target `proxy_pass` Nginx — dihitung
     * **sebelum** rencana diterapkan (dari `apps.json` versi lama).
     *
     * Null bila app tidak punya host port sama sekali (mis. app yang hanya
     * mengekspos port di jaringan container) — tanpa host tidak ada mapping yang
     * di-proxy, jadi `primary_port` tidak perlu disentuh.
     *
     * @param array<string,mixed> $app
     */
    public static function proxiedHostPort(array $app): ?int
    {
        try {
            return AppPorts::primaryHostPort($app);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Port container baru untuk `primary_port` bila mapping yang di-proxy ikut
     * berubah port containernya.
     *
     * `$proxiedHost` null (app tanpa host port) ⇒ tidak ada yang di-proxy.
     * `$primaryService` kosong ⇒ filter service diabaikan (data app lama tanpa
     * `primary_service`), sama seperti {@see AppPorts::primaryHostPort()}.
     *
     * @param array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}> $plan
     */
    public static function primaryPortFromPlan(array $plan, ?int $proxiedHost, string $primaryService): ?int
    {
        if ($proxiedHost === null) {
            return null;
        }

        foreach ($plan as $row) {
            if ($row['host'] !== $proxiedHost) {
                continue;
            }
            if ($primaryService !== '' && (string) $row['service'] !== $primaryService) {
                continue;
            }

            return (int) $row['container'];
        }

        return null;
    }

    /**
     * Tolak pasangan (host port, port container) yang sama dua kali — host yang
     * dipertahankan, jadi duplikat hanya mungkin muncul dari dua baris berbeda
     * yang mengarah ke pemetaan identik. Port container yang sama pada host
     * **berbeda** tetap sah (`8080:80` + `8081:80`).
     *
     * @param array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}> $plan
     * @throws RuntimeException pasangan (host, container) duplikat
     */
    private static function assertNoDuplicateMappings(array $plan): void
    {
        $seen = [];
        foreach ($plan as $row) {
            $host = $row['host'];
            if ($host === null) {
                continue;
            }
            $key = $host . '|' . $row['container'];
            $label = $row['service'] . ' (host port ' . $host . ', port container ' . $row['container'] . ')';
            if (isset($seen[$key])) {
                throw new RuntimeException(
                    'Pemetaan host port ' . $host . ' → port container ' . $row['container']
                    . ' dipakai lebih dari sekali pada app ini: ' . $seen[$key] . ' dan ' . $label . '.'
                );
            }
            $seen[$key] = $label;
        }
    }

    /**
     * Pesan penolakan untuk baris non-editable (port range / IP bind / bentuk
     * tak terbaca).
     *
     * @param array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool} $row
     */
    private static function lockedMessage(array $row): string
    {
        $label = is_string($row['raw'] ?? null) && $row['raw'] !== ''
            ? $row['raw']
            : (string) $row['container'];

        return 'Port ' . $label . ' pada service ' . $row['service']
            . ($row['host'] !== null ? ' (host port ' . (int) $row['host'] . ')' : '')
            . ' tidak bisa diubah dari dashboard (bentuk entri di compose tidak sederhana).';
    }
}
