<?php
declare(strict_types=1);

namespace app\library\Update;

use app\library\Docker\DockerClient;

/**
 * Konteks compose & container dashboard untuk helper self-update
 * (docs/SPECS.md §7.8 / docs/ARCHITECTURE.md §5.14).
 *
 * Kelas ini mengumpulkan pengetahuan "container dashboard ini milik project
 * compose yang mana, dan bagaimana helper harus dijalankan agar recreate-nya
 * benar":
 *
 *  - berkas compose yang dipakai container ini ({@see resolveComposeFiles()})
 *    beserta validasinya — tanpa `-f` yang benar, `docker compose` memilih
 *    template yang salah dan me-recreate service lain (bug production agent);
 *  - env interpolasi compose yang EFEKTIF ({@see helperEnv()},
 *    {@see composeEnvFromInspect()}) — allowlist eksplisit, tanpa rahasia;
 *  - network helper ({@see chooseHelperNetwork()}, {@see internalNetworkFlags()})
 *    — wajib network non-internal milik project compose dashboard;
 *  - URL health check internal ({@see healthUrl()}) — skema mengikuti listener.
 *
 * Metode statik murni bila tanpa I/O; `DockerClient` (inspect network,
 * best-effort) diterima lewat konstruktor. Tidak ada state lintas-request.
 * Perilaku, signature, dan pesan galat identik dengan versi sebelumnya di
 * {@see UpdateService} (yang kini hanya mendelegasi).
 */
final class UpdateComposeContext
{
    /**
     * Env interpolasi compose yang boleh diteruskan ke helper (`-e NAME=value`).
     *
     * Helper menjalankan `docker compose -p … --project-directory … up` dengan
     * environment-nya SENDIRI, sehingga setiap `${VAR:-default}` di compose
     * kembali ke default bila variabelnya tidak ada. Untuk agent itu berarti
     * `AGENT_PORT_PUBLISH` kembali ke `8443` walau instalasi memakai port lain
     * (`--bind`, dipandu `agent/install.sh`) — container hasil recreate pindah
     * port dan control plane menembak port lama (timeout). Hal yang sama berlaku
     * untuk wiring host yang dikustomisasi (`NGINX_*`, `DOCKER_*`, `RAMES_DB_DIR`,
     * `DNS_*`).
     *
     * Allowlist ini **eksplisit**: rahasia/identitas (`AGENT_TOKEN`,
     * `AGENT_TLS_*`, `ADMIN_*`, `APP_DOMAIN`, `PORT_RANGE_*`, kunci apa pun)
     * TIDAK PERNAH diteruskan. Nilai itu memang dibaca `docker compose` dari
     * `env_file` di dalam project — bukan dari environment helper.
     */
    private const COMPOSE_ENV_ALLOWLIST = [
        'NGINX_CONF_PATH',
        'NGINX_ENABLED_PATH',
        'NGINX_HTTP_CONF',
        'NGINX_BIN',
        'NGINX_RELOAD_IMAGE',
        'DOCKER_SOCKET',
        'DOCKER_BINARY',
        'RAMES_DB_DIR',
        'DNS_1',
        'DNS_2',
    ];

    /** Port container agent yang dipublikasikan lewat `AGENT_PORT_PUBLISH`. */
    private const AGENT_CONTAINER_PORT = '8443';

    /**
     * Nama project compose container agent (`docker compose -f docker-compose.agent.yml
     * -p rames-agent`, ditulis `agent/install.sh`). Dipakai HANYA di fallback
     * pemilihan berkas compose saat label `com.docker.compose.project.config_files`
     * tidak ada — bukan tebakan dari nama container.
     */
    private const AGENT_COMPOSE_PROJECT = 'rames-agent';

    /** Nama berkas compose agent (selain template dashboard `docker-compose.yml`). */
    private const AGENT_COMPOSE_FILE = 'docker-compose.agent.yml';

    public function __construct(private readonly DockerClient $docker)
    {
    }

    /**
     * Berkas compose yang dipakai container ini — sumber kebenaran untuk helper.
     *
     * Sumber utama: label `com.docker.compose.project.config_files` (daftar path
     * dipisah koma yang ditulis Docker Compose saat container dibuat). Label itu
     * WAJIB dihormati: agent dibuat dengan `-f docker-compose.agent.yml`
     * (`-p rames-agent`), sedangkan berkas default di direktori project adalah
     * `docker-compose.yml` milik DASHBOARD. Menjalankan compose tanpa `-f`
     * membuat helper "memperbarui" service `webman` project agent memakai
     * template dashboard: container `rames-agent` diganti `rames-webman`
     * (RAMES_MODE dashboard, port 8787) dan agent hilang ⇒ control plane
     * timeout (`cURL error 28`).
     *
     * Fallback hanya bila label tidak ada (container dibuat di luar compose atau
     * Compose versi lama): project `rames-agent` + `<root>/docker-compose.agent.yml`
     * ada ⇒ berkas itu; selain itu `<root>/docker-compose.yml` (perilaku lama).
     * Jangan menebak dari nama container.
     *
     * @param string $labelFiles nilai label `com.docker.compose.project.config_files`
     * @param string $workingDir nilai label `com.docker.compose.project.working_dir` (basis path relatif)
     * @param string $root       akar repo (fallback bila label kosong)
     * @param string $project    nama project compose (label `com.docker.compose.project`)
     * @return array<int,string> path absolut berkas compose (urutan dipertahankan)
     */
    public static function resolveComposeFiles(string $labelFiles, string $workingDir, string $root, string $project): array
    {
        $root = rtrim($root, '/');
        $base = $workingDir !== '' ? rtrim($workingDir, '/') : $root;

        $files = [];
        foreach (explode(',', $labelFiles) as $file) {
            $file = trim($file);
            if ($file === '') {
                continue;
            }
            if (!str_starts_with($file, '/') && $base !== '') {
                $file = $base . '/' . $file;
            }
            $files[] = $file;
        }
        if ($files !== []) {
            return $files;
        }

        $agent = ($root !== '' ? $root : '.') . '/' . self::AGENT_COMPOSE_FILE;
        if ($project === self::AGENT_COMPOSE_PROJECT && is_file($agent)) {
            return [$agent];
        }

        return [($root !== '' ? $root : '.') . '/docker-compose.yml'];
    }

    /**
     * Pesan galat bila berkas compose tidak bisa dipakai (tidak ada / kosong) —
     * `null` = aman. Diperiksa SEBELUM helper di-spawn: compose tanpa berkas
     * yang benar me-recreate service yang salah (lihat `resolveComposeFiles()`).
     *
     * @param array<int,string> $files
     */
    public static function composeFilesError(array $files): ?string
    {
        if ($files === []) {
            return 'Berkas compose tidak diketahui — update dibatalkan agar tidak me-recreate service yang salah.';
        }
        foreach ($files as $file) {
            if (!is_file($file)) {
                return 'Berkas compose ' . $file . ' tidak ditemukan — update dibatalkan agar tidak me-recreate service yang salah.';
            }
            if ((int) @filesize($file) <= 0) {
                return 'Berkas compose ' . $file . ' kosong — update dibatalkan agar tidak me-recreate service yang salah.';
            }
        }

        return null;
    }

    /**
     * Env lengkap untuk helper (`-e NAME=value`), fungsi murni:
     *
     *  - interpolasi compose efektif hasil {@see composeEnvFromInspect()}
     *    (`AGENT_PORT_PUBLISH`, `NGINX_*`, `DOCKER_*`, `RAMES_DB_DIR`, `DNS_*`);
     *  - `COMPOSE_FILE` = berkas compose container ini (pemisah `:`, format
     *    Docker Compose) — TANPA ini helper memakai `docker-compose.yml` default
     *    dan me-recreate service yang salah (bug production agent);
     *  - `COMPOSE_PROJECT_NAME` = project compose container ini, berpasangan
     *    dengan `COMPOSE_FILE` (project agent `rames-agent`, dashboard `rames`).
     *
     * @param array<string,mixed> $context hasil {@see UpdateService::selfContext()}
     * @return array<string,string>
     */
    public static function helperEnv(array $context): array
    {
        $env = (array) ($context['env'] ?? []);

        $files = array_values(array_filter(
            array_map('strval', (array) ($context['compose_files'] ?? [])),
            static fn (string $file): bool => $file !== ''
        ));
        if ($files !== []) {
            $env['COMPOSE_FILE'] = implode(':', $files);
        }

        $project = (string) ($context['project'] ?? '');
        if ($project !== '') {
            $env['COMPOSE_PROJECT_NAME'] = $project;
        }

        return $env;
    }

    /**
     * Nilai interpolasi compose yang EFEKTIF di container dashboard, dibaca dari
     * hasil `inspectContainer()`:
     *
     *  - `NGINX_*`, `DOCKER_*`, `RAMES_DB_DIR`, `DNS_*` dari `Config.Env` (env
     *    nyata yang dipakai container — sudah termasuk nilai dari `env_file` &
     *    hasil interpolasi compose saat container dibuat);
     *  - `AGENT_PORT_PUBLISH` dari `HostConfig.PortBindings`: port host yang
     *    dipublikasikan untuk port container agent `8443` (HostPort numerik
     *    pertama). Ini SATU-SATUNYA sumber port publish agent — nilainya tidak
     *    ada di `Config.Env` karena hanya dipakai saat compose membuat container.
     *
     * Hanya nama di {@see COMPOSE_ENV_ALLOWLIST} yang lolos; nama lain (termasuk
     * rahasia) diabaikan. Nilai kosong dilewati — lebih baik compose memakai
     * default-nya sendiri daripada helper mengirim `-e NAME=` (mengosongkan
     * variabel yang justru punya default berguna).
     *
     * @param array<string,mixed> $inspect hasil `DockerClient::inspectContainer()`
     * @return array<string,string>
     */
    public static function composeEnvFromInspect(array $inspect): array
    {
        $env = [];
        foreach ((array) ($inspect['Config']['Env'] ?? []) as $entry) {
            if (!is_string($entry) || !str_contains($entry, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $entry, 2);
            if (!in_array($name, self::COMPOSE_ENV_ALLOWLIST, true) || $value === '') {
                continue;
            }
            $env[$name] = $value;
        }

        $hostPort = self::publishedHostPort(
            is_array($inspect['HostConfig']['PortBindings'] ?? null) ? $inspect['HostConfig']['PortBindings'] : [],
            self::AGENT_CONTAINER_PORT
        );
        if ($hostPort !== '') {
            $env['AGENT_PORT_PUBLISH'] = $hostPort;
        }

        return $env;
    }

    /**
     * Port host numerik pertama yang dipublikasikan untuk satu port container
     * (`PortBindings` berbentuk `"8443/tcp" => [{"HostIp":…,"HostPort":"9443"}]`).
     *
     * Rentang (`"8000-8010"`) diabaikan: itu bukan nilai `AGENT_PORT_PUBLISH`
     * yang sah dan tidak boleh diteruskan apa adanya.
     *
     * @param array<string,mixed> $bindings
     */
    private static function publishedHostPort(array $bindings, string $containerPort): string
    {
        foreach ($bindings as $key => $entries) {
            if (explode('/', (string) $key, 2)[0] !== $containerPort) {
                continue;
            }
            foreach ((array) $entries as $entry) {
                $hostPort = is_array($entry) ? (string) ($entry['HostPort'] ?? '') : '';
                if ($hostPort !== '' && ctype_digit($hostPort)) {
                    return $hostPort;
                }
            }
        }

        return '';
    }

    /**
     * Pilih network untuk helper self-update (murni — mudah diuji).
     *
     * Helper WAJIB berada di network yang memenuhi DUA syarat:
     *  1. **non-internal** — network `internal: true` tidak punya route keluar,
     *     sehingga DNS eksternal pun gagal walau `--dns` diberikan
     *     (`fatal: … Could not resolve host: github.com`) → `git fetch gagal`.
     *  2. **tempat container dashboard hasil recreate berada** — helper mengecek
     *     kesehatan lewat NAMA container dashboard (`http://<name>:<port>/healthz`),
     *     dan nama itu hanya ter-resolve di network yang sama. Container dashboard
     *     dibuat ulang dari `docker-compose.yml`, jadi network default project
     *     compose (`<project>_default`) adalah pilihan paling pasti.
     *
     * Kenapa tidak boleh `array_key_first(NetworkSettings.Networks)`: dashboard
     * juga ter-attach ke network di luar compose — helper Adminer
     * (`rames-helpers`, `internal: true`, di-attach permanen oleh
     * `AdminerHelper`) dan network DB app saat dump/restore
     * (`DbConnectionResolver`). Urutan peta itu mengikuti urutan kunci JSON
     * (terurut abjad), dan `rames-helpers` < `rames_default`, sehingga network
     * **internal** justru terpilih lebih dulu.
     *
     * Network milik project lain TIDAK dipakai sebagai pelarian: ia memang punya
     * egress, tetapi container dashboard hasil recreate tidak ada di sana sehingga
     * `/healthz` lewat nama container gagal → update berakhir rollback. Bila tidak
     * ada network project compose yang non-internal, kembalikan `''` (preflight
     * menolak dengan pesan jelas) — kecuali status internal tidak bisa dipastikan
     * sama sekali (Engine tidak menjawab), yang memakai preferensi lama.
     *
     * @param array<int,string> $attached nama network yang di-attach dashboard
     * @param array<string,bool> $internal hasil inspect network; nama yang TIDAK
     *        ada di sini berarti statusnya belum bisa dipastikan (Engine tidak
     *        menjawab) dan dianggap layak agar update tidak terblokir.
     * @return string nama network terpilih, '' bila tidak ada yang layak
     */
    public static function chooseHelperNetwork(array $attached, array $internal, string $project): string
    {
        if ($attached === []) {
            return '';
        }

        $usable = static fn (string $name): bool => ($internal[$name] ?? false) === false;

        $default = $project !== '' ? $project . '_default' : '';
        if ($default !== '' && in_array($default, $attached, true) && $usable($default)) {
            return $default;
        }

        // Network lain milik project compose yang sama (compose dengan daftar
        // `networks:` eksplisit / tanpa network default).
        foreach ($attached as $name) {
            if ($project !== '' && str_starts_with($name, $project . '_') && $usable($name)) {
                return $name;
            }
        }

        // Status internal tidak bisa dipastikan sama sekali (Engine tidak menjawab)
        // → jangan menebak: pakai preferensi lama (default project, lalu yang
        // pertama) supaya update tidak terblokir oleh keterbatasan Engine.
        if ($internal === []) {
            return $default !== '' && in_array($default, $attached, true) ? $default : (string) reset($attached);
        }

        // Informasi ADA dan tidak menyisakan network project compose yang
        // non-internal → berhenti. Network milik project/app lain punya egress,
        // tetapi TIDAK memuat container dashboard setelah recreate (health-check
        // lewat nama container gagal) — memilihnya "supaya jalan" hanya
        // menghasilkan update yang berakhir rollback.
        return '';
    }

    /**
     * Tandai network yang `internal: true` lewat Engine API (best-effort).
     *
     * Gagal inspect satu network → network itu TIDAK ditandai: lebih baik tetap
     * mencoba update daripada memblokir karena Engine tidak menjawab.
     *
     * @param array<int,string> $names
     * @return array<string,bool>
     */
    public function internalNetworkFlags(array $names): array
    {
        $flags = [];
        foreach ($names as $name) {
            try {
                $info = $this->docker->inspectNetwork($name);
            } catch (\Throwable) {
                continue;
            }
            $flags[$name] = (bool) ($info['Internal'] ?? false);
        }

        return $flags;
    }

    /**
     * URL /healthz versi baru, diakses helper lewat nama container di network yang
     * sama (bukan lewat port publik host — tidak bergantung pada APP_PORT).
     *
     * Skema WAJIB mengikuti protokol listener, bukan ditebak dari nama container:
     * mode agent menyalakan TLS lewat `process.webman.transport => 'ssl'` (TLS
     * diterminasi Workerman), sehingga `/healthz` agent HANYA dilayani HTTPS.
     * Dengan `http://…` helper selalu menganggap versi baru tidak sehat →
     * update dianggap gagal/rollback walau agent sehat. Dashboard tidak menyetel
     * `transport` ⇒ tetap `http`.
     *
     * @param array<string,mixed> $context
     */
    public function healthUrl(array $context): string
    {
        return $this->healthScheme() . '://' . (string) $context['name'] . ':' . $this->listenPort() . '/healthz';
    }

    /** Skema HTTP untuk health check internal (satu sumber: config listener). */
    private function healthScheme(): string
    {
        return strtolower(trim((string) config('process.webman.transport', ''))) === 'ssl' ? 'https' : 'http';
    }

    private function listenPort(): int
    {
        $listen = (string) config('process.webman.listen', '');
        if (preg_match('/:(\d+)\s*$/', $listen, $m) === 1) {
            return (int) $m[1];
        }

        return 8787;
    }
}
