<?php
declare(strict_types=1);

namespace app\library\Update;

/**
 * Penyusun argv `docker run` untuk **helper container** self-update
 * (docs/SPECS.md §7.8 / docs/ARCHITECTURE.md §5.14).
 *
 * Helper adalah container terpisah (`docker run -d`, BUKAN bagian compose
 * project) karena proses update berjalan di dalam container dashboard yang akan
 * di-recreate: kalau update dijalankan dari dalam, container itu mematikan
 * dirinya sendiri di tengah pekerjaan.
 *
 * Seluruh argumen disusun sebagai **array** (tanpa shell, bebas command
 * injection) dengan nilai yang sudah divalidasi pemanggil (SHA hex, branch,
 * path). UID/GID helper = pemilik direktori repo, akses Docker socket lewat
 * `--group-add <gid>`, network non-internal milik project compose, dan DNS yang
 * sama dengan dashboard — semua disiapkan oleh
 * {@see UpdateOwnership}/{@see UpdateComposeContext} dan diteruskan sebagai
 * `$spec`.
 *
 * Statik-murni: tidak membaca `config()`, tidak menyentuh Engine/socket, tidak
 * ada state lintas-request — mudah diuji sebagai array argv.
 */
final class UpdateHelperCommand
{
    /**
     * Perintah `docker run` helper (array, tanpa shell — bebas command injection).
     *
     * `sh -c 'cp "$1" … && cp "$2" … && exec sh /tmp/… "$3"'` menyalin skrip helper
     * ke /tmp SEBELUM dijalankan: `git pull` di dalam repo akan mengganti berkas
     * skrip di tengah eksekusi, dan shell membaca skrip secara bertahap —
     * menjalankannya dari /tmp membuat eksekusi stabil.
     *
     * `$spec['env']` (nama⇒nilai, hasil {@see UpdateComposeContext::helperEnv()})
     * diteruskan sebagai pasangan `-e NAME=value` SETELAH env bawaan — nilainya
     * sudah disaring allowlist (`UpdateComposeContext::composeEnvFromInspect()`)
     * + `COMPOSE_FILE`/`COMPOSE_PROJECT_NAME`,
     * jadi tanpa rahasia dan tetap satu elemen argv per variabel.
     *
     * @param array<string,mixed> $spec
     * @return array<int,string>
     */
    public static function build(array $spec): array
    {
        $docker = (string) ($spec['docker_binary'] ?? 'docker');
        $root = (string) ($spec['root'] ?? '');
        $uid = (int) ($spec['uid'] ?? 0);
        $gid = (int) ($spec['gid'] ?? 0);
        $groupAdd = (int) ($spec['group_add'] ?? 0);

        $command = [
            $docker, 'run', '-d', '--rm',
            '--name', (string) ($spec['container'] ?? ''),
            '--user', $uid . ':' . $gid,
        ];

        if ($groupAdd > 0) {
            $command[] = '--group-add';
            $command[] = (string) $groupAdd;
        }

        $network = (string) ($spec['network'] ?? '');
        if ($network !== '') {
            $command[] = '--network';
            $command[] = $network;
        }

        // DNS: daemon Docker tidak mewarisi `dns:` milik container dashboard, dan
        // di sebagian host /etc/resolv.conf host rusak → helper WAJIB memakai DNS
        // yang sama dengan dashboard agar `git pull` bisa resolve remote.
        foreach ((array) ($spec['dns'] ?? []) as $dns) {
            $dns = trim((string) $dns);
            if ($dns !== '') {
                $command[] = '--dns';
                $command[] = $dns;
            }
        }

        // Helper butuh HOME/DOCKER_CONFIG/COMPOSER_HOME yang bisa ditulis.
        foreach (['HOME=/tmp', 'DOCKER_CONFIG=/tmp/.docker', 'COMPOSER_HOME=/tmp/composer', 'PWD=' . $root] as $env) {
            $command[] = '-e';
            $command[] = $env;
        }

        // Nilai interpolasi compose yang EFEKTIF di container dashboard (mis.
        // `AGENT_PORT_PUBLISH` hasil `--bind` installer, `NGINX_*`/`DNS_*` kustom).
        // Tanpa ini `docker compose up` di helper memakai `${VAR:-default}` sehingga
        // container hasil recreate bisa pindah port/path. Nilainya sudah disaring
        // allowlist di `UpdateComposeContext::composeEnvFromInspect()` — tanpa
        // rahasia, tanpa shell (`NAME=value` tetap SATU elemen argv).
        foreach ((array) ($spec['env'] ?? []) as $name => $value) {
            $name = (string) $name;
            $value = (string) $value;
            if ($name === '' || $value === '') {
                continue;
            }
            $command[] = '-e';
            $command[] = $name . '=' . $value;
        }

        $socket = (string) ($spec['socket'] ?? '/var/run/docker.sock');
        $command[] = '-v';
        $command[] = $socket . ':' . $socket;
        $command[] = '-v';
        $command[] = $root . ':' . $root;
        $command[] = '-w';
        $command[] = $root;
        $command[] = (string) ($spec['image'] ?? '');
        $command[] = 'sh';
        $command[] = '-c';
        $command[] = 'cp "$1" /tmp/rames-self-update.sh && cp "$2" /tmp/rames-update-report.php && exec sh /tmp/rames-self-update.sh "$3"';
        $command[] = 'sh';
        $command[] = (string) ($spec['script'] ?? '');
        $command[] = (string) ($spec['report'] ?? '');
        $command[] = (string) ($spec['plan'] ?? '');

        return $command;
    }
}
