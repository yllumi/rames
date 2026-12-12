<?php
declare(strict_types=1);

namespace app\library\Deploy;

use Symfony\Component\Yaml\Yaml;

/**
 * Pembaca baris port app: metadata `host_ports`, berkas override port, dan base
 * compose → baris kanonik
 * `{service:string, container:int, host:?int, protocol:string, raw:?string, editable:bool}`.
 *
 * Statik murni tanpa state (I/O hanya baca berkas lewat {@see self::parseFile()});
 * aman untuk worker Webman persistent. Aturan bentuk baris, pemilihan sumber,
 * dan dedupe dijelaskan per method.
 */
final class PortOverrideParser
{
    private const MIN_PORT = 1;
    private const MAX_PORT = 65535;

    /**
     * Daftar baris port app — sumber berurutan:
     *
     *  1. `$app['host_ports']` (metadata app server agent; dipakai walau
     *     `$dir === ''`), bentuk `[{service,container,host,protocol?}]`, `host`
     *     boleh null; **satu-satunya** sumber (tanpa penggabungan — host ini
     *     tidak punya base compose app agent);
     *  2. `$dir/docker-compose.override.ports.yml` bila ada (port yang berlaku)
     *     **digabung** dengan base compose `ComposeSource::resolveMainFile()`:
     *     service yang belum punya baris di override (mis. service baru dari
     *     `git pull`) tetap tampil dari base. Urutan: baris override dulu, lalu
     *     service baru dari base (urutan base). Service yang sudah ada di
     *     override **tidak** diambil dari base sama sekali;
     *  3. base compose `ComposeSource::resolveMainFile()` di `$dir` bila ada
     *     (app yang belum pernah diedit, mis. app lama).
     *
     * Urutan baris = urutan service lalu urutan entri; duplikat entri identik
     * (service + container + protokol yang sama) dibuang — entri pertama yang
     * menang. Base yang gagal di-parse diabaikan (bukan kegagalan fatal).
     *
     * @param array<string,mixed>    $app
     * @param string                 $dir          direktori app ('' = tanpa filesystem)
     * @param array<int,string>      $composeFiles daftar compose_files app (opsional;
     *                                             menentukan nama base yang dibaca)
     * @param ComposeOverrides|null  $overrides    layout berkas override app (null =
     *                                             layout sesuai record app)
     * @return array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>
     */
    public static function rows(array $app, string $dir = '', array $composeFiles = [], ?ComposeOverrides $overrides = null): array
    {
        $metadata = self::rowsFromMetadata($app);
        if ($metadata !== []) {
            return $metadata;
        }

        if ($dir === '') {
            return [];
        }

        $overrides ??= ComposeOverrides::forApp($app, $dir);
        $override = rtrim($dir, '/') . '/' . $overrides->name(ComposeSource::PORTS_OVERRIDE_FILE);
        if (is_file($override)) {
            $parsed = self::parseFile($override);
            if ($parsed !== []) {
                return array_merge($parsed, self::rowsForMissingServices($parsed, $dir, $composeFiles));
            }
        }

        $baseName = self::baseComposeName($dir, $composeFiles);
        $base = rtrim($dir, '/') . '/' . $baseName;
        if ($baseName !== '' && is_file($base)) {
            return self::parseFile($base);
        }

        return [];
    }

    /**
     * Baris port dari base compose untuk service yang **belum** muncul di baris
     * sumber lain (mis. override port) — supaya service baru yang ditambahkan
     * repo lewat `git pull` tetap terlihat & bisa diubah dari dashboard.
     *
     * Urutan mengikuti service di base. Base yang tidak ada / gagal di-parse
     * menghasilkan `[]` (bukan exception).
     *
     * @param array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}> $existing
     * @param array<int,string> $composeFiles
     * @return array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>
     */
    private static function rowsForMissingServices(array $existing, string $dir, array $composeFiles): array
    {
        $known = [];
        foreach ($existing as $row) {
            $known[(string) $row['service']] = true;
        }

        $baseName = self::baseComposeName($dir, $composeFiles);
        $base = rtrim($dir, '/') . '/' . $baseName;
        if ($baseName === '' || !is_file($base)) {
            return [];
        }

        $extra = [];
        foreach (self::parseFile($base) as $row) {
            if (isset($known[(string) $row['service']])) {
                continue;   // service sudah diwakili override (jangan duplikasi)
            }
            $extra[] = $row;
        }

        return $extra;
    }

    /**
     * Nama file compose utama app (`compose_files` → deteksi di direktori).
     *
     * @param array<int,string> $composeFiles
     */
    private static function baseComposeName(string $dir, array $composeFiles): string
    {
        $baseName = ComposeSource::mainFileFrom($composeFiles);
        if ($baseName !== '') {
            return $baseName;
        }

        return ComposeSource::resolveMainFile($dir, ['compose_files' => $composeFiles]);
    }

    /**
     * Baris dari hasil `ComposeParser::parse()['services']` (jalur create app &
     * editor compose). Semua baris `editable=true`, `raw=null`; protokol diambil
     * dari entri (`tcp` default). Urutan mengikuti service lalu entri.
     *
     * Tidak melakukan dedupe: jalur ini harus menghasilkan override yang sama
     * persis dengan perilaku lama `AppArtifactControllerBase::writeOverride()`.
     *
     * @param array<string,array<string,mixed>> $services
     * @return array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>
     */
    public static function rowsFromServices(array $services): array
    {
        $rows = [];
        foreach ($services as $service => $config) {
            $name = trim((string) $service);
            if ($name === '' || !is_array($config)) {
                continue;
            }
            foreach ((array) ($config['ports'] ?? []) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $container = (int) ($entry['container'] ?? 0);
                if ($container < self::MIN_PORT || $container > self::MAX_PORT) {
                    continue;
                }
                $host = isset($entry['host']) ? (int) $entry['host'] : 0;
                $protocol = strtolower(trim((string) ($entry['protocol'] ?? PortOverrides::DEFAULT_PROTOCOL)));

                $rows[] = [
                    'service' => $name,
                    'container' => $container,
                    'host' => $host >= self::MIN_PORT && $host <= self::MAX_PORT ? $host : null,
                    'protocol' => in_array($protocol, PortOverrides::PROTOCOLS, true) ? $protocol : PortOverrides::DEFAULT_PROTOCOL,
                    'raw' => null,
                    'editable' => true,
                ];
            }
        }

        return $rows;
    }

    /**
     * Baris dari metadata `host_ports` app (rencana host port server agent).
     *
     * Protokol dibaca per entri bila ada (entri lama tanpa `protocol` = `tcp`;
     * nilai tak dikenal juga diperlakukan `tcp` — toleran karena ini metadata
     * lokal, validasi ketat rencana deploy ada di
     * `AgentArtifactPackager::hostPortPlan()`).
     *
     * Toleran terhadap dokumen app yang tidak lengkap: entri yang bukan map /
     * service kosong / port tidak sah **dilewati** (bukan melempar).
     *
     * @param array<string,mixed> $app
     * @return array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>
     */
    public static function rowsFromMetadata(array $app): array
    {
        $raw = $app['host_ports'] ?? null;
        if (!is_array($raw)) {
            return [];
        }

        $rows = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $service = is_scalar($entry['service'] ?? null) ? trim((string) $entry['service']) : '';
            $container = is_scalar($entry['container'] ?? null) ? (int) $entry['container'] : 0;
            if ($service === '' || $container < self::MIN_PORT || $container > self::MAX_PORT) {
                continue;
            }

            $rawHost = $entry['host'] ?? null;
            $host = $rawHost === null ? null : (int) (is_scalar($rawHost) ? $rawHost : 0);
            if ($host !== null && ($host < self::MIN_PORT || $host > self::MAX_PORT)) {
                $host = null;
            }

            $protocol = PortOverrides::DEFAULT_PROTOCOL;
            if (is_scalar($entry['protocol'] ?? null)) {
                $candidate = strtolower(trim((string) $entry['protocol']));
                if (in_array($candidate, PortOverrides::PROTOCOLS, true)) {
                    $protocol = $candidate;
                }
            }

            $rows[] = [
                'service' => $service,
                'container' => $container,
                'host' => $host,
                'protocol' => $protocol,
                'raw' => null,
                'editable' => true,
            ];
        }

        return self::dedupe($rows);
    }

    /**
     * Parse berkas compose / override menjadi baris port (semua service).
     *
     * Berkas yang tidak ada / tidak bisa di-parse ⇒ `[]` (pemanggil memperlakukan
     * sebagai "tidak ada port", bukan kegagalan fatal — halaman port tetap bisa
     * dibuka).
     *
     * @return array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>
     */
    public static function parseFile(string $path): array
    {
        try {
            $data = Yaml::parseFile($path, Yaml::PARSE_CUSTOM_TAGS);
        } catch (\Throwable) {
            return [];
        }
        if (!is_array($data) || !is_array($data['services'] ?? null)) {
            return [];
        }

        $rows = [];
        foreach ($data['services'] as $service => $config) {
            $name = trim((string) $service);
            if ($name === '' || !is_array($config)) {
                continue;
            }
            $ports = $config['ports'] ?? null;
            if (!is_array($ports)) {
                continue;   // absen / tag YAML tak dikenal (!reset dll.)
            }
            foreach ($ports as $entry) {
                $row = is_string($entry)
                    ? self::parseShortEntry($name, $entry)
                    : self::parseLongEntry($name, $entry);
                if ($row !== null) {
                    $rows[] = $row;
                }
            }
        }

        return self::dedupe($rows);
    }

    /**
     * Parse sintaks pendek `[ip:][host:]container[/proto]`.
     *
     * Hanya bentuk sederhana (`container`, `host:container`, boleh ber-`/proto`)
     * yang `editable=true`. Bentuk lain (IP bind, port range, bagian tak
     * terbaca) tetap dikembalikan dengan `editable=false` + `raw` aslinya.
     *
     * @return array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}|null
     */
    private static function parseShortEntry(string $service, string $raw): ?array
    {
        $text = trim($raw);
        if ($text === '') {
            return null;
        }

        $protocol = PortOverrides::DEFAULT_PROTOCOL;
        if (preg_match('#^(?<rest>.*)/(?<proto>[A-Za-z]+)$#', $text, $match) === 1) {
            $candidate = strtolower($match['proto']);
            if (in_array($candidate, PortOverrides::PROTOCOLS, true)) {
                $protocol = $candidate;
                $text = $match['rest'];
            }
        }

        $parts = explode(':', $text);
        $containerRaw = trim((string) end($parts));
        $hostRaw = count($parts) >= 2 ? trim((string) $parts[count($parts) - 2]) : null;

        $container = ctype_digit($containerRaw) ? (int) $containerRaw : 0;
        $host = $hostRaw !== null && ctype_digit($hostRaw) ? (int) $hostRaw : null;

        $simple = count($parts) <= 2
            && $container >= self::MIN_PORT && $container <= self::MAX_PORT
            && ($host === null
                ? count($parts) === 1
                : ($host >= self::MIN_PORT && $host <= self::MAX_PORT));

        return [
            'service' => $service,
            'container' => $container,
            'host' => $host !== null && $host >= self::MIN_PORT && $host <= self::MAX_PORT ? $host : null,
            'protocol' => $protocol,
            'raw' => $raw,
            'editable' => $simple,
        ];
    }

    /**
     * Parse sintaks panjang (`{target, published, protocol}`). Dukungan dibatasi:
     * entri berbentuk map **tidak** bisa disunting dari dashboard (bentuk asli
     * tidak bisa direproduksi sebagai string pendek), jadi hasilnya selalu
     * `editable=false` dan `raw` = bentuk pendek setara (`[host:]container[/proto]`)
     * yang dirender apa adanya — semantik port tetap sama dengan berkas aslinya.
     *
     * @return array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}|null
     */
    private static function parseLongEntry(string $service, mixed $entry): ?array
    {
        if (!is_array($entry)) {
            return null;
        }

        $container = isset($entry['target']) && is_scalar($entry['target']) ? (int) $entry['target'] : 0;
        if ($container < self::MIN_PORT || $container > self::MAX_PORT) {
            return null;
        }
        $published = isset($entry['published']) && is_scalar($entry['published']) ? (int) $entry['published'] : 0;
        $host = $published >= self::MIN_PORT && $published <= self::MAX_PORT ? $published : null;

        $protocol = strtolower(trim((string) ($entry['protocol'] ?? PortOverrides::DEFAULT_PROTOCOL)));
        if (!in_array($protocol, PortOverrides::PROTOCOLS, true)) {
            $protocol = PortOverrides::DEFAULT_PROTOCOL;
        }

        $raw = ($host !== null ? $host . ':' : '') . $container
            . ($protocol !== PortOverrides::DEFAULT_PROTOCOL ? '/' . $protocol : '');

        return [
            'service' => $service,
            'container' => $container,
            'host' => $host,
            'protocol' => $protocol,
            'raw' => $raw,
            'editable' => false,
        ];
    }

    /**
     * Buang duplikat entri identik (service + port container + protokol). Untuk
     * baris yang port containernya tak terbaca (`0`), `raw` ikut jadi kunci
     * supaya entri berbeda tidak saling menghapus.
     *
     * Protokol ikut jadi kunci: `3000/tcp` dan `3000/udp` pada service yang sama
     * adalah dua port berbeda dan tidak boleh saling menghapus.
     *
     * @param array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}> $rows
     * @return array<int,array{service:string,container:int,host:?int,protocol:string,raw:?string,editable:bool}>
     */
    public static function dedupe(array $rows): array
    {
        $seen = [];
        $result = [];
        foreach ($rows as $row) {
            $key = $row['service'] . '|' . $row['container'] . '|' . (string) $row['protocol'];
            if ($row['container'] === 0) {
                $key .= '|' . (string) $row['raw'];
            }
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = $row;
        }

        return $result;
    }
}
