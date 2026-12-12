<?php
declare(strict_types=1);

namespace app\library\Deploy;

use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

/**
 * Render dua lapis override port (`ports: !reset []` + daftar port final) dari
 * baris port — murni, tanpa I/O.
 *
 * Bentuk YAML **wajib** identik dengan perilaku lama
 * `AppArtifactControllerBase::writeOverride()`: `Yaml::dump(…, 4, 2)` dan
 * `TaggedValue('reset', [])`. Lihat {@see PortOverrides} untuk latar belakang
 * dua lapis dan arti kolom baris.
 */
final class PortOverrideRenderer
{
    /**
     * Render dua lapis override dari baris port — **murni**, tanpa I/O.
     *
     * `reset` hanya memuat service yang punya ≥1 baris (service tanpa baris
     * tidak perlu di-reset). `ports` menulis entri final: `raw` apa adanya untuk
     * baris non-editable, `host:container` / `container` untuk baris editable,
     * plus sufiks `/proto` hanya bila protokolnya bukan `tcp`.
     *
     * Baris kosong ⇒ `services: {  }` pada kedua dokumen (bentuk yang sama
     * dengan perilaku lama `AppArtifactControllerBase::writeOverride()` saat tanpa port).
     *
     * @param array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}> $rows
     * @return array{reset:string,ports:string}
     */
    public static function render(array $rows): array
    {
        $reset = ['services' => []];
        $ports = ['services' => []];

        foreach ($rows as $row) {
            $service = trim((string) ($row['service'] ?? ''));
            if ($service === '') {
                continue;
            }

            $reset['services'][$service]['ports'] = new TaggedValue('reset', []);
            $ports['services'][$service]['ports'][] = self::renderEntry($row);
        }

        return [
            'reset' => Yaml::dump($reset, 4, 2),
            'ports' => Yaml::dump($ports, 4, 2),
        ];
    }

    /**
     * Entri YAML untuk satu baris port.
     *
     * @param array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool} $row
     */
    private static function renderEntry(array $row): string
    {
        $raw = $row['raw'] ?? null;
        if (is_string($raw) && ($row['editable'] ?? true) === false) {
            return $raw;
        }

        $container = (int) ($row['container'] ?? 0);
        $host = $row['host'] ?? null;
        $entry = $host !== null ? $host . ':' . $container : (string) $container;

        $protocol = (string) ($row['protocol'] ?? PortOverrides::DEFAULT_PROTOCOL);
        if ($protocol !== '' && $protocol !== PortOverrides::DEFAULT_PROTOCOL) {
            $entry .= '/' . $protocol;
        }

        return $entry;
    }

    /**
     * Normalisasi protokol port ke bentuk kanonik (`tcp`/`udp`/`sctp`).
     *
     * Nilai kosong / tak dikenal / bukan skalar ⇒ `tcp` (protokol default
     * compose). Murni. Dipakai juga oleh {@see PortOverrideWriter::persistMetadata()}.
     */
    public static function normalizeProtocol(mixed $value): string
    {
        if (!is_scalar($value)) {
            return PortOverrides::DEFAULT_PROTOCOL;
        }
        $candidate = strtolower(trim((string) $value));

        return in_array($candidate, PortOverrides::PROTOCOLS, true) ? $candidate : PortOverrides::DEFAULT_PROTOCOL;
    }
}
