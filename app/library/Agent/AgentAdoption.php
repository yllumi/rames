<?php
declare(strict_types=1);

namespace app\library\Agent;

use app\library\Docker\AppContainers;
use app\library\Docker\DockerClient;
use app\library\Deploy\EnvManager;
use app\library\Storage\AppStore;
use InvalidArgumentException;

/**
 * Adopsi app **lama** ke server agent ini (fase 3 relokasi dashboard).
 *
 * Skenario: dashboard dipulihkan di server C, sedangkan server A (dulu dashboard)
 * masih menjalankan container app-nya. Server A didaftarkan sebagai server
 * `kind=agent`, lalu app yang dulu `server_id=local` di-*claim* ke server A.
 * Adopsi **bukan deploy**: tidak ada `docker compose up/build`, tidak ada
 * container/volume/vhost yang disentuh, dan tidak ada clone repo. Yang
 * dikerjakan hanya:
 *
 *  1. proyeksi app di `AppStore` **agent** ({@see AgentAppProjection::upsert()}) —
 *     metadata control plane (nama, owner, env, compose_files, …) ditimpa dari
 *     payload job; state eksekusi lama tidak dihapus;
 *  2. managed env app (`EnvManager::write()`) — **hanya** bila payload memuat
 *     field `env` (dokumen parsial tidak boleh menghapus env yang sudah ada);
 *  3. deploy key — bila `artifacts.ssh_key` ikut (jalur controller/materializer);
 *     worker agent memanggil dengan `artifacts = []` karena rekaman job agent
 *     **tidak pernah** memuat secret (payload diredaksi `AgentJobStore`);
 *  4. observasi Engine server ini: container project compose = `apps.name`
 *     (label `com.docker.compose.project`) → `containers[]`
 *     ({@see AppContainers::fromEngineRows()}, bentuk yang sama dengan app lokal)
 *     dan `host_ports` (`{service,container,host,protocol?}` dari port yang
 *     benar-benar di-publish).
 *
 * Idempoten: adopsi ulang menimpa metadata & menyegarkan observasi, tidak
 * menggandakan app (proyeksi di-`upsert` berdasarkan `app.id`).
 *
 * **Project tidak ditemukan** (Engine terbaca, tidak ada container ber-label
 * project itu) ⇒ `status='stopped'` + pesan jelas, tetap **sukses** (adopt bukan
 * deploy). **Engine tidak terbaca** ⇒ adopsi tetap sukses untuk metadata, tetapi
 * `containers`/`status`/`host_ports` **dikembalikan `null`** (jangan dikosongkan)
 * dengan pesan tanpa detail host — detail teknis hanya masuk log lokal agent.
 *
 * Instance (bukan statik) agar path store/env dapat di-override saat tes — pola
 * `AgentAppProjection`/`AgentArtifactMaterializer`. Tanpa state lintas-request.
 */
final class AgentAdoption
{
    /** Pola id app (sama dengan proyeksi & materializer agent). */
    public const ID_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/';

    /** Protokol port yang dikenali Engine/compose (selain ini ⇒ `tcp`). */
    private const PORT_PROTOCOLS = ['tcp', 'udp', 'sctp'];

    private readonly AppStore $apps;

    private readonly AgentAppProjection $projection;

    private readonly EnvManager $env;

    private readonly AgentArtifactMaterializer $materializer;

    private readonly ?DockerClient $docker;

    /**
     * @param string|null                     $dbFile       berkas `.sqlite` agent (null = store bawaan)
     * @param DockerClient|null               $docker       Engine API server ini (seam uji)
     * @param EnvManager|null                 $env          penulis managed env app (seam uji)
     * @param AgentArtifactMaterializer|null  $materializer penulis deploy key (seam uji)
     */
    public function __construct(
        ?string $dbFile = null,
        ?DockerClient $docker = null,
        ?EnvManager $env = null,
        ?AgentArtifactMaterializer $materializer = null,
    ) {
        $this->apps = new AppStore($dbFile);
        $this->projection = new AgentAppProjection($dbFile);
        $this->env = $env ?? new EnvManager();
        $this->materializer = $materializer ?? new AgentArtifactMaterializer();
        $this->docker = $docker;
    }

    /**
     * Jalankan adopsi satu app.
     *
     * @param array<string,mixed> $app       dokumen app dari control plane
     * @param array<string,mixed> $artifacts artefak job (hanya `ssh_key` yang bermakna di sini)
     * @param callable|null       $logger    callable(string $stage, string $message): void
     * @return array{observed:bool,status:?string,message:string,containers:?array<int,array>,host_ports:?array<int,array>}
     * @throws InvalidArgumentException `id`/`name` tidak sah
     */
    public function adopt(array $app, array $artifacts = [], ?callable $logger = null): array
    {
        $id = self::normalizeId($app['id'] ?? null);
        if ($id === '') {
            throw new InvalidArgumentException('Adopsi app: `id` wajib dan hanya boleh [A-Za-z0-9_-].');
        }

        // `name` dipakai sebagai segmen nama berkas (env `<name>.env`, direktori
        // `apps/<name>`) ⇒ divalidasi **tanpa syarat** di sini, bukan hanya
        // mengandalkan proyeksi. Satu sumber pola: `AgentAppProjection`.
        $name = AgentAppProjection::normalizeName($app['name'] ?? null);
        $app['name'] = $name;

        $this->log($logger, 'adopt', 'Menulis proyeksi app "' . $name . '" (tanpa deploy) ...');
        $projected = $this->projection->upsert($app);

        // Managed env: hanya bila payload benar-benar menyebut `env` — dokumen
        // parsial tidak boleh menghapus env yang sudah tertulis di server ini.
        if (array_key_exists('env', $app)) {
            $this->env->write($name, self::envOf($projected));
        }

        // Deploy key: jalur controller menulisnya SEBELUM spawn (payload job
        // tidak pernah memuat secret); parameter ini menerima isi kunci hanya
        // bila pemanggil memang memilikinya.
        if ($artifacts !== []) {
            $this->materializer->materializeSecrets($projected, $artifacts);
        }

        return $this->observe($id, $name, $logger);
    }

    /**
     * Amati project compose app di Engine server ini.
     *
     * @return array{observed:bool,status:?string,message:string,containers:?array<int,array>,host_ports:?array<int,array>}
     */
    private function observe(string $id, string $name, ?callable $logger): array
    {
        try {
            $rows = $this->docker()->listContainersForProject($name);
        } catch (\Throwable $e) {
            $existing = $this->apps->find($id);
            $status = is_array($existing) ? trim((string) ($existing['status'] ?? '')) : '';
            $message = 'App diadopsi; state container tidak bisa dibaca dari Docker Engine di server ini. '
                . 'Jalankan ulang adopsi (atau deploy ulang) setelah Engine sehat.';

            // Detail teknis hanya ke log lokal agent — jangan pernah mengirim
            // path host/socket ke control plane.
            $this->log($logger, 'adopt', 'Engine tidak terbaca: ' . $e->getMessage());

            return [
                'observed' => false,
                'status' => $status !== '' ? $status : null,
                'message' => $message,
                'containers' => null,
                'host_ports' => null,
            ];
        }

        $containers = AppContainers::fromEngineRows($rows);
        $total = count($containers);
        $running = 0;
        foreach ($containers as $container) {
            if ((string) ($container['status'] ?? '') === 'running') {
                $running++;
            }
        }

        if ($total === 0) {
            $status = 'stopped';
            $message = 'Project compose "' . $name . '" tidak ditemukan di server ini (belum ada container) — '
                . 'app diadopsi tanpa container.';
        } elseif ($running === $total) {
            $status = 'running';
            $message = 'App diadopsi; ' . $total . ' container berjalan.';
        } elseif ($running === 0) {
            $status = 'stopped';
            $message = 'App diadopsi; ' . $total . ' container ada tetapi tidak berjalan.';
        } else {
            $status = 'running';
            $message = 'App diadopsi; ' . $running . ' dari ' . $total . ' container berjalan.';
        }

        $this->log($logger, 'adopt', $message);

        return [
            'observed' => true,
            'status' => $status,
            'message' => $message,
            'containers' => $containers,
            'host_ports' => self::publishedPorts($rows),
        ];
    }

    /**
     * Port yang benar-benar di-publish (`host_ports` bentuk kanonik metadata app:
     * `{service,container,host}` + `protocol` untuk non-tcp).
     *
     * Sumbernya baris mentah Engine (bukan `containers[]`) karena hanya baris
     * mentah yang menyimpan `Ports[].Type`; entri duplikat (publish dual-stack
     * IPv4/IPv6) dibuang lewat dedupe kunci penuh.
     *
     * @param array<int,array> $rows baris `GET /containers/json`
     * @return array<int,array{service:string,container:int,host:int,protocol?:string}>
     */
    private static function publishedPorts(array $rows): array
    {
        $ports = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $labels = is_array($row['Labels'] ?? null) ? $row['Labels'] : [];
            $service = trim((string) ($labels['com.docker.compose.service'] ?? ''));
            if ($service === '') {
                continue;
            }

            foreach ((array) ($row['Ports'] ?? []) as $port) {
                if (!is_array($port) || !isset($port['PublicPort'], $port['PrivatePort'])) {
                    continue;
                }
                $host = (int) $port['PublicPort'];
                $container = (int) $port['PrivatePort'];
                if ($host <= 0 || $container <= 0) {
                    continue;
                }

                $protocol = strtolower(trim((string) ($port['Type'] ?? '')));
                if (!in_array($protocol, self::PORT_PROTOCOLS, true)) {
                    $protocol = 'tcp';
                }

                $key = $service . ':' . $container . ':' . $host . ':' . $protocol;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $entry = ['service' => $service, 'container' => $container, 'host' => $host];
                if ($protocol !== 'tcp') {
                    $entry['protocol'] = $protocol;
                }
                $ports[] = $entry;
            }
        }

        usort($ports, static function (array $a, array $b): int {
            return $a['host'] <=> $b['host']
                ?: $a['container'] <=> $b['container']
                ?: strcmp($a['service'], $b['service']);
        });

        return $ports;
    }

    /**
     * Env app dari dokumen proyeksi (hanya pasangan skalar KEY ⇒ nilai string).
     *
     * @param array<string,mixed> $app
     * @return array<string,string>
     */
    private static function envOf(array $app): array
    {
        $env = [];
        foreach ((array) ($app['env'] ?? []) as $key => $value) {
            if (!is_string($key) || trim($key) === '' || !is_scalar($value)) {
                continue;
            }
            $env[$key] = (string) $value;
        }

        return $env;
    }

    /** Id app yang aman (pola berkas/kolom `AgentAppProjection`). */
    private static function normalizeId(mixed $raw): string
    {
        $id = is_scalar($raw) ? trim((string) $raw) : '';

        return preg_match(self::ID_PATTERN, $id) === 1 ? $id : '';
    }

    private function docker(): DockerClient
    {
        if ($this->docker !== null) {
            return $this->docker;
        }

        return new DockerClient((string) config('deploy.docker_socket', '/var/run/docker.sock'));
    }

    /** @param callable|null $logger */
    private function log(?callable $logger, string $stage, string $message): void
    {
        if ($logger !== null) {
            $logger($stage, $message);
        }
    }
}
