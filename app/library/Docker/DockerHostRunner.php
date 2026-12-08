<?php
declare(strict_types=1);

namespace app\library\Docker;

use app\library\Storage\AppStore;
use app\library\Support\ProcessRunner;
use Throwable;

/**
 * I/O untuk pemeliharaan host Docker: membaca kondisi network/pool, menghapus
 * network compose yatim, dan memperbesar pool alamat lewat helper container
 * privileged + `systemd-run`.
 *
 * Pembagian tanggung jawab:
 *  - {@see DockerHostMaintenance} = logika murni (kapasitas pool, pemilihan
 *    network prunable, merge/validasi `daemon.json`);
 *  - kelas ini = pembacaan Engine API, pembacaan `daemon.json` host, dan
 *    penulisan payload operasi (tanpa state properti lintas-request).
 *
 * Helper container mengikuti pola {@see \app\library\Nginx\NginxReloader}:
 * `docker run --rm --network host ... -v /:/host:rw <image> sh -c '<SKRIP
 * STATIS>' sh ARG1 ARG2 ...`. **Nilai dinamis tidak pernah masuk string shell**
 * — semua path/nama unit diteruskan sebagai argumen posisional `$1..$6` yang
 * dibaca skrip.
 *
 * Restart Docker **tidak** dijalankan di sini: helper hanya memasang
 * `daemon.json` + memvalidasinya dengan `dockerd --validate`, lalu menjadwalkan
 * `systemd-run --no-block` (unit `rames-docker-pool-<opid>`) supaya request
 * tidak terputus saat Docker (yang menjalankan dashboard) restart. Skrip
 * restart menulis status atomik ke `runtime/docker-host/local.json`; bila
 * daemon tidak kembali hidup, `daemon.json` semula dipulihkan otomatis
 * (termasuk kasus `daemon.json` semula tidak ada).
 */
final class DockerHostRunner
{
    /** Path `daemon.json` **host** (terlihat di dalam chroot helper). */
    private const HOST_DAEMON_PATH = '/etc/docker/daemon.json';

    /** Backup `daemon.json` host; `<backup>.absent` = penanda "semula tidak ada". */
    private const HOST_BACKUP_PATH = '/etc/docker/daemon.json.backup';

    /** Batas waktu helper `docker run` (pembacaan & penulisan). */
    private const HELPER_TIMEOUT = 120;

    /** Status `running` lebih tua dari ini dianggap macet (detik). */
    private const STALE_SECONDS = 3600;

    private const WARN_DAEMON_DOWN = 'Daemon Docker tidak dapat dihubungi.';

    private const MSG_NO_SYSTEMD_RUN = 'Host tidak menyediakan systemd-run; '
        . 'restart Docker otomatis tidak didukung. Perbesar pool manual di server.';

    /** Skrip READ-ONLY: cetak `daemon.json` host atau penanda `__ABSENT__`. */
    private const READ_DAEMON_SCRIPT = <<<'SH'
if [ -f /host/etc/docker/daemon.json ]
then
  cat /host/etc/docker/daemon.json
else
  echo __ABSENT__
fi
SH;

    /** Preflight READ-ONLY: apakah host menyediakan `systemd-run`. */
    private const PREFLIGHT_SCRIPT = 'test -x /host/usr/bin/systemd-run || test -x /host/bin/systemd-run';

    /**
     * Helper rw: backup + pasang `daemon.json`, validasi dengan
     * `dockerd --validate`, lalu jadwalkan restart lewat `systemd-run`.
     * Semua nilai dari argumen posisional.
     */
    private const WRITE_SCRIPT = <<<'SH'
set -eu
payload=$1
status=$2
backup=$3
timeout=$4
target=$5
unit=$6
mkdir -p /host/etc/docker
if [ -f "/host$target" ]
then
  cp -f "/host$target" "/host$backup"
  rm -f "/host$backup.absent"
else
  rm -f "/host$backup"
  : > "/host$backup.absent"
fi
cp -f "/host$payload/daemon.json" "/host$target"
chmod 0644 "/host$target"
if ! chroot /host /bin/sh -c 'command -v dockerd >/dev/null 2>&1 && /usr/bin/dockerd --validate --config-file=/etc/docker/daemon.json'
then
  if [ -f "/host$backup.absent" ]
  then
    rm -f "/host$target"
  else
    cp -f "/host$backup" "/host$target"
  fi
  # Artefak backup tidak boleh tertinggal di host setelah pemulihan.
  rm -f "/host$backup" "/host$backup.absent"
  rm -rf "/host$payload"
  echo "validasi konfigurasi daemon.json host gagal" >&2
  exit 3
fi
if ! chroot /host /bin/systemd-run --no-block "--unit=$unit" /bin/sh "$payload/restart.sh" "$payload" "$status" "$backup" "$timeout" "$target"
then
  if [ -f "/host$backup.absent" ]
  then
    rm -f "/host$target"
  else
    cp -f "/host$backup" "/host$target"
  fi
  # Sama seperti cabang validasi: jangan sisakan backup yatim di host.
  rm -f "/host$backup" "/host$backup.absent"
  rm -rf "/host$payload"
  echo "penjadwalan restart Docker gagal" >&2
  exit 4
fi
SH;

    /**
     * Skrip restart (dijalankan `chroot /host /bin/sh` oleh systemd-run).
     * Argumen: `$1` payload, `$2` status file, `$3` backup, `$4` timeout,
     * `$5` path `daemon.json` host. Menulis status JSON ATOMIK (tmp + mv).
     */
    private const RESTART_SCRIPT = <<<'SH'
#!/bin/sh
# Restart Docker host setelah pool alamat baru dipasang.
# $1 payload dir - $2 status file - $3 backup - $4 timeout - $5 daemon.json
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
export PATH
payload=$1
status=$2
backup=$3
timeout=$4
target=$5
opid=${payload##*/payload-}
started=$(date +%s)
copy=/tmp/rames-docker-pool-restart-$opid.sh

running=${RAMES_POOL_RUNNING:-}
if [ "$running" != "$opid" ]
then
  if cp "$0" "$copy" 2>/dev/null
  then
    RAMES_POOL_RUNNING=$opid
    export RAMES_POOL_RUNNING
    exec /bin/sh "$copy" "$payload" "$status" "$backup" "$timeout" "$target"
  fi
fi

case "$timeout" in
  ''|*[!0-9]*)
    timeout=120
    ;;
esac

escape() {
  # Buang SEMUA karakter kontrol (NUL..TAB, VT..US termasuk CR, DEL) agar nilai
  # JSON selalu valid; LF (satu-satunya yang tersisa) diganti spasi.
  printf '%s' "$1" | tr -d '\000-\011\013-\037\177' | tr '\n' ' ' | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g'
}

write_status() {
  state=$1
  step=$2
  message=$3
  error=$4
  restored=$5
  tmp=$status.tmp
  finished=$(date +%s)
  message_json=null
  error_json=null
  if [ -n "$message" ]
  then
    message_json="\"$(escape "$message")\""
  fi
  if [ -n "$error" ]
  then
    error_json="\"$(escape "$error")\""
  fi
  printf '{"state":"%s","step":"%s","message":%s,"error":%s,"restored":%s,"operation_id":"%s","started_at":%s,"finished_at":%s}\n' "$state" "$step" "$message_json" "$error_json" "$restored" "$opid" "$started" "$finished" > "$tmp"
  mv -f "$tmp" "$status"
  chmod 0644 "$status" 2>/dev/null || true
}

restore() {
  if [ -f "$backup.absent" ]
  then
    rm -f "$target"
    rm -f "$backup.absent"
    return 0
  fi
  if [ -f "$backup" ]
  then
    cp -f "$backup" "$target"
    rm -f "$backup"
    return 0
  fi
  return 1
}

write_status running restart "Memulai ulang Docker setelah memasang pool alamat baru." "" false

output=$(systemctl restart docker 2>&1)
code=$?
if [ "$code" -ne 0 ]
then
  restored=false
  if restore
  then
    restored=true
  fi
  systemctl restart docker >/dev/null 2>&1 || true
  write_status failed restore "Restart Docker gagal; konfigurasi semula dipulihkan." "systemctl restart docker keluar dengan kode $code: $output" "$restored"
  rm -f "$copy"
  exit 1
fi

attempt=0
limit=$((timeout / 2))
if [ "$limit" -lt 1 ]
then
  limit=1
fi
ready=0
while [ "$attempt" -lt "$limit" ]
do
  if docker info >/dev/null 2>&1
  then
    ready=1
    break
  fi
  attempt=$((attempt + 1))
  sleep 2
done

if [ "$ready" -eq 1 ]
then
  write_status ok done "Docker berjalan kembali dengan pool alamat baru." "" false
  rm -rf "$payload"
  rm -f "$copy"
  exit 0
fi

restored=false
if restore
then
  restored=true
fi
systemctl restart docker >/dev/null 2>&1 || true
write_status failed restore "Docker tidak kembali dalam batas waktu; konfigurasi semula dipulihkan." "docker info tidak menjawab dalam $timeout detik setelah restart" "$restored"
rm -f "$copy"
exit 1
SH;

    private ProcessRunner $runner;

    private DockerClient $docker;

    private string $helperImage;

    private string $statusDir;

    private int $restartTimeout;

    private string $poolBase;

    private int $poolSize;

    /**
     * @param ProcessRunner|null $runner      seam uji (null ⇒ ProcessRunner nyata)
     * @param DockerClient|null  $docker      seam uji (null ⇒ socket `deploy.docker_socket`)
     * @param string|null        $basePath    akar repo (null ⇒ `base_path()`); bila diisi,
     *                                        direktori status default = `<basePath>/runtime/docker-host`
     * @param string|null        $helperImage override image helper (null ⇒ config)
     */
    public function __construct(
        ?ProcessRunner $runner = null,
        ?DockerClient $docker = null,
        ?string $basePath = null,
        ?string $helperImage = null,
    ) {
        $this->runner = $runner ?? new ProcessRunner();
        $this->docker = $docker ?? new DockerClient(
            (string) config('deploy.docker_socket', '/var/run/docker.sock'),
            10
        );

        $image = trim((string) ($helperImage ?? ''));
        if ($image === '') {
            $image = trim((string) config('deploy.docker_host_helper_image', ''));
        }
        if ($image === '') {
            $image = trim((string) config('deploy.nginx_reload_image', 'alpine'));
        }
        $this->helperImage = $image !== '' ? $image : 'alpine';

        $statusDir = trim((string) config('deploy.docker_host_status_dir', ''));
        if ($statusDir !== '') {
            $this->statusDir = rtrim($statusDir, '/');
        } elseif ($basePath !== null && trim($basePath) !== '') {
            // Seam uji: akar repo disuntikkan ⇒ runtime di bawahnya (tanpa
            // menyentuh `runtime/` repo saat tes).
            $this->statusDir = rtrim(trim($basePath), '/') . '/runtime/docker-host';
        } else {
            $this->statusDir = (string) runtime_path('docker-host');
        }

        $timeout = (int) config('deploy.docker_host_restart_timeout', 120);
        $this->restartTimeout = $timeout > 0 ? min($timeout, 3600) : 120;
        $this->poolBase = trim((string) config('deploy.docker_pool_base', DockerHostMaintenance::DEFAULT_POOL_BASE));
        if ($this->poolBase === '') {
            $this->poolBase = DockerHostMaintenance::DEFAULT_POOL_BASE;
        }
        $size = (int) config('deploy.docker_pool_size', DockerHostMaintenance::DEFAULT_POOL_SIZE);
        $this->poolSize = $size > 0 ? $size : DockerHostMaintenance::DEFAULT_POOL_SIZE;
    }

    /**
     * Laporan kondisi host (network + pool + `daemon.json`) beserta status
     * operasi terakhir.
     *
     * Kegagalan Engine **tidak** melempar: baris network kosong + warning.
     * Kegagalan membaca `apps.json`/daemon juga tidak melempar (`[]` / `null`).
     *
     * @return array<string,mixed>
     */
    public function report(): array
    {
        return $this->snapshot()['report'];
    }

    /**
     * Status operasi pool terakhir (`runtime/docker-host/<id>.json`).
     *
     * Tidak ada/rusak ⇒ `state: idle`. Field `stale` menandai `running` yang
     * lebih tua dari 1 jam (mis. helper mati sebelum menulis status akhir).
     *
     * @return array<string,mixed>
     */
    public function status(): array
    {
        $path = DockerHostMaintenance::statusPath('local', $this->statusDir);
        $status = [
            'state' => 'idle',
            'step' => null,
            'message' => null,
            'error' => null,
            'operation_id' => null,
            'started_at' => null,
            'finished_at' => null,
            'updated_at' => null,
        ];

        if (is_file($path)) {
            $raw = @file_get_contents($path);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded) && $this->isValidState($decoded['state'] ?? null)) {
                foreach (['step', 'message', 'error', 'operation_id', 'started_at', 'finished_at'] as $key) {
                    $value = $decoded[$key] ?? null;
                    if ($value === null || is_scalar($value)) {
                        $status[$key] = $value;
                    }
                }
                $status['state'] = (string) $decoded['state'];
                $status['message'] = $this->sanitizeNullable($status['message']);
                $status['error'] = $this->sanitizeNullable($status['error']);

                $mtime = @filemtime($path);
                if (is_int($mtime)) {
                    $status['updated_at'] = date('c', $mtime);
                    $status['stale'] = $status['state'] === 'running'
                        && (time() - $mtime) > self::STALE_SECONDS;
                }
            }
        }

        if (!array_key_exists('stale', $status)) {
            $status['stale'] = false;
        }

        $status['docker_reachable'] = $this->ping();

        return $status;
    }

    /**
     * Hapus network **hanya** dari irisan `prunable` laporan terbaru.
     *
     * Nama yang diminta tetapi tidak prunable (punya container / reserved /
     * external) masuk `skipped`. Tidak pernah melempar.
     *
     * @param array<int,string> $names
     * @return array{ok:bool, removed:list<string>, skipped:list<string>, error:?string}
     */
    public function prune(array $names): array
    {
        $result = ['ok' => true, 'removed' => [], 'skipped' => [], 'error' => null];

        $requested = [];
        foreach ($names as $name) {
            if (!is_scalar($name)) {
                continue;
            }
            $value = trim((string) $name);
            if ($value !== '') {
                $requested[$value] = true;
            }
        }

        try {
            $snapshot = $this->snapshot();
        } catch (Throwable $exception) {
            // snapshot() menelan kegagalan Engine; ini jaring pengaman terakhir.
            return [
                'ok' => false,
                'removed' => [],
                'skipped' => array_keys($requested),
                'error' => 'Laporan host Docker tidak dapat dibaca.',
            ];
        }

        $prunable = [];
        foreach ((array) ($snapshot['report']['prunable'] ?? []) as $name) {
            if (is_string($name)) {
                $prunable[$name] = true;
            }
        }
        $ids = $snapshot['ids'];

        if (!($snapshot['reachable'] ?? true)) {
            // Tanpa daftar network dari Engine tidak ada yang bisa dipastikan
            // aman dihapus: laporkan gagal, jangan diam-diam melewati semuanya.
            $result['ok'] = false;
            $result['error'] = self::WARN_DAEMON_DOWN;
            $result['skipped'] = array_keys($requested);

            return $result;
        }

        foreach (array_keys($requested) as $name) {
            if (!isset($prunable[$name]) || !isset($ids[$name])) {
                $result['skipped'][] = $name;
                continue;
            }
            try {
                $this->docker->removeNetwork($ids[$name]);
                $result['removed'][] = $name;
            } catch (Throwable $exception) {
                $result['skipped'][] = $name;
                $result['ok'] = false;
                $result['error'] = $this->sanitize($exception->getMessage());
            }
        }

        return $result;
    }

    /**
     * Perbesar pool alamat Docker memakai nilai **config server** (bukan input
     * klien): pasang `default-address-pools` lalu jadwalkan restart Docker.
     *
     * Alur fail-fast: operasi `running` lain yang belum basi ⇒ berhenti tanpa
     * menulis; `daemon.json` tidak terbaca ⇒ berhenti (config lain tidak boleh
     * tertimpa); daemon.json rusak ⇒ berhenti (tidak menimpa config rusak);
     * host tanpa `systemd-run` ⇒ berhenti **sebelum** menulis apa pun; helper
     * gagal validasi ⇒ payload dibersihkan, unit tidak dijadwalkan.
     *
     * Blok tulis payload + helper penulis dilindungi `flock` non-blocking
     * `<statusDir>/pool.lock` (satu helper penulis per host).
     *
     * @return array{ok:bool, queued:bool, operation_id:?string, message:string, error:?string}
     */
    public function expand(): array
    {
        // Cegah dua operasi bersamaan: operasi `running` yang belum basi berarti
        // helper lain sedang menulis/merestart Docker. Status ini dibaca sebelum
        // menyentuh host sama sekali.
        $current = $this->status();
        if (($current['state'] ?? null) === 'running' && ($current['stale'] ?? false) !== true) {
            $startedAt = $current['started_at'] ?? null;
            $started = is_scalar($startedAt) ? trim((string) $startedAt) : '';

            return $this->failure(
                'Operasi pool lain sedang berjalan'
                . ($started !== '' ? ' (mulai ' . $started . ')' : '')
                . '. Tunggu sampai selesai sebelum memulai lagi.'
            );
        }

        $snapshot = $this->snapshot();
        $daemonJson = $snapshot['daemon_json'];

        // `null` bisa berarti absen (aman di-merge dari `{}`) atau gagal dibaca
        // (tidak aman: kunci lain di berkas akan tertimpa). Hanya absen yang
        // boleh lanjut.
        if ($daemonJson === null && ($snapshot['daemon_absent'] ?? false) !== true) {
            return $this->failure(
                'daemon.json host tidak dapat dibaca; memperbesar pool dibatalkan agar konfigurasi lain tidak tertimpa.'
            );
        }

        if ($daemonJson !== null) {
            $validation = DockerHostMaintenance::validateDaemon($daemonJson);
            if (!$validation['ok']) {
                return $this->failure(
                    'daemon.json host tidak valid: ' . (string) ($validation['error'] ?? 'tidak diketahui')
                    . ' Perbaiki manual sebelum memperbesar pool.'
                );
            }
        }

        // Preflight sistem: tanpa systemd-run tidak ada cara menunggu daemon hidup
        // kembali tanpa memutus request yang sedang berjalan.
        $preflight = $this->runner->run(
            $this->readOnlyHelper(self::PREFLIGHT_SCRIPT),
            null,
            self::HELPER_TIMEOUT
        );
        if ((int) ($preflight['code'] ?? -1) !== 0) {
            return $this->failure(self::MSG_NO_SYSTEMD_RUN);
        }

        $pools = [['base' => $this->poolBase, 'size' => $this->poolSize]];
        try {
            DockerHostMaintenance::assertPool($this->poolBase, $this->poolSize);
            $newJson = DockerHostMaintenance::mergeDaemon($daemonJson ?? '{}', $pools);
        } catch (Throwable $exception) {
            return $this->failure($this->sanitize($exception->getMessage()));
        }

        // Lock antar-proses murah: hanya satu helper penulis yang boleh berjalan
        // pada satu waktu (status `running` di atas bisa saja belum ditulis).
        $lock = $this->acquirePoolLock();
        if ($lock === null) {
            return $this->failure('Operasi pool lain sedang berjalan.');
        }

        $run = null;
        $opid = '';
        $payloadDir = '';
        try {
            $opid = bin2hex(random_bytes(8));
            $payloadDir = rtrim($this->statusDir, '/') . '/payload-' . $opid;
            $statusFile = DockerHostMaintenance::statusPath('local', $this->statusDir);

            try {
                $this->writePayload($payloadDir, $opid, $newJson, $statusFile);
            } catch (Throwable $exception) {
                $this->removeDir($payloadDir);

                return [
                    'ok' => false,
                    'queued' => false,
                    'operation_id' => $opid,
                    'message' => 'Gagal menyiapkan payload operasi pool Docker.',
                    'error' => $this->sanitize($exception->getMessage()),
                ];
            }

            $unit = 'rames-docker-pool-' . $opid;
            $run = $this->runner->run(
                $this->writeHelper($payloadDir, $statusFile, $unit),
                null,
                self::HELPER_TIMEOUT
            );
        } catch (Throwable $exception) {
            // `proc_open` gagal ⇒ exception, bukan hasil; payload yang sudah
            // ditulis (berisi daemon.json 0600) tidak boleh tertinggal.
            $this->removeDir($payloadDir);

            return [
                'ok' => false,
                'queued' => false,
                'operation_id' => $opid,
                'message' => 'Perbesar pool alamat Docker gagal dijadwalkan.',
                'error' => $this->sanitize($exception->getMessage()),
            ];
        } finally {
            $this->releasePoolLock($lock);
        }

        if ((int) ($run['code'] ?? -1) !== 0) {
            $this->removeDir($payloadDir);
            $stderr = trim((string) ($run['stderr'] ?? ''));
            $error = $stderr !== ''
                ? $this->sanitize($stderr)
                : 'Helper gagal memasang konfigurasi Docker (exit ' . (int) ($run['code'] ?? -1) . ').';

            return [
                'ok' => false,
                'queued' => false,
                'operation_id' => $opid,
                'message' => 'Perbesar pool alamat Docker gagal dijadwalkan.',
                'error' => $error,
            ];
        }

        return [
            'ok' => true,
            'queued' => true,
            'operation_id' => $opid,
            'message' => sprintf(
                'Restart Docker dijadwalkan; pool alamat menjadi %s/%d setelah daemon hidup kembali.',
                $this->poolBase,
                $this->poolSize
            ),
            'error' => null,
        ];
    }

    /**
     * Satu pembacaan kondisi host: baris network, id per nama, isi daemon.json,
     * lalu laporan murni + status. Tidak pernah melempar.
     *
     * @return array{report:array<string,mixed>, ids:array<string,string>, daemon_json:?string, daemon_absent:bool, reachable:bool}
     */
    private function snapshot(): array
    {
        $warnings = [];
        $reachable = true;
        $rows = [];
        try {
            $rows = $this->docker->listNetworks();
        } catch (Throwable $exception) {
            $rows = [];
            $reachable = false;
            $warnings[] = self::WARN_DAEMON_DOWN;
        }

        $rawRows = [];
        $ids = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rawRows[] = $row;
            $normalized = DockerHostMaintenance::normalizeNetworkRow($row);
            if ($normalized['id'] !== '' && $normalized['name'] !== '') {
                $ids[$normalized['name']] = $normalized['id'];
            }
        }

        $daemon = $this->readDaemonJson();
        $daemonJson = $daemon['json'];
        $warnings = array_merge($warnings, $daemon['warnings']);

        $report = DockerHostMaintenance::report($rawRows, $daemonJson, $this->referencedExternals());
        $report['warnings'] = array_values(array_merge(
            $warnings,
            (array) ($report['warnings'] ?? [])
        ));
        $report['docker_reachable'] = $reachable;
        $report['status'] = $this->status();

        return [
            'report' => $report,
            'ids' => $ids,
            'daemon_json' => $daemonJson,
            'daemon_absent' => $daemon['absent'],
            'reachable' => $reachable,
        ];
    }

    /**
     * Baca `daemon.json` host lewat helper READ-ONLY (`-v /:/host:ro`).
     *
     * Penanda `absent` membedakan **tidak ada** (aman di-merge dari `{}`) dari
     * **gagal dibaca** (expand wajib berhenti supaya kunci lain tidak tertimpa).
     *
     * @return array{json:?string, absent:bool, warnings:list<string>}
     */
    private function readDaemonJson(): array
    {
        $unreadable = [
            'json' => null,
            'absent' => false,
            'warnings' => ['daemon.json host tidak dapat dibaca.'],
        ];

        try {
            $result = $this->runner->run(
                $this->readOnlyHelper(self::READ_DAEMON_SCRIPT),
                null,
                self::HELPER_TIMEOUT
            );
        } catch (Throwable $exception) {
            return $unreadable;
        }

        if ((int) ($result['code'] ?? -1) !== 0) {
            return $unreadable;
        }

        $stdout = trim((string) ($result['stdout'] ?? ''));
        if ($stdout === '__ABSENT__' || $stdout === '') {
            return ['json' => null, 'absent' => true, 'warnings' => []];
        }

        return ['json' => $stdout, 'absent' => false, 'warnings' => []];
    }

    /**
     * Nama network external yang dirujuk `apps.json` (via AppStore).
     *
     * Kegagalan apa pun (config kosong, basis data rusak, bentuk tak terduga)
     * ⇒ `[]`: laporan tetap tampil, network external yang tak terbaca tidak
     * boleh membuat network app terhapus.
     *
     * @return list<string>
     */
    private function referencedExternals(): array
    {
        try {
            $apps = (new AppStore())->all();
        } catch (Throwable $exception) {
            return [];
        }

        $names = [];
        foreach ($apps as $app) {
            if (!is_array($app)) {
                continue;
            }
            $networks = $app['external_networks'] ?? [];
            if (!is_array($networks)) {
                continue;
            }
            foreach ($networks as $network) {
                if (is_string($network)) {
                    $name = trim($network);
                } elseif (is_array($network) && is_scalar($network['name'] ?? null)) {
                    $name = trim((string) $network['name']);
                } else {
                    continue;
                }
                if ($name !== '') {
                    $names[$name] = true;
                }
            }
        }

        return array_keys($names);
    }

    /**
     * Tulis payload operasi: `daemon.json` (0600), `restart.sh` (0700), dan
     * `meta.json` (0600) di `<statusDir>/payload-<opid>/`.
     *
     * @throws \RuntimeException Bila direktori/berkas tidak dapat dibuat.
     */
    private function writePayload(string $dir, string $opid, string $newJson, string $statusFile): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('direktori payload tidak dapat dibuat');
        }
        @chmod($dir, 0700);

        $daemonFile = $dir . '/daemon.json';
        if (@file_put_contents($daemonFile, $newJson) === false) {
            throw new \RuntimeException('daemon.json payload tidak dapat ditulis');
        }
        @chmod($daemonFile, 0600);

        $scriptFile = $dir . '/restart.sh';
        if (@file_put_contents($scriptFile, self::RESTART_SCRIPT . "\n") === false) {
            throw new \RuntimeException('restart.sh payload tidak dapat ditulis');
        }
        @chmod($scriptFile, 0700);

        $meta = json_encode([
            'operation_id' => $opid,
            'created_at' => date('c'),
            'pool' => [['base' => $this->poolBase, 'size' => $this->poolSize]],
            'restart_timeout' => $this->restartTimeout,
            'helper_image' => $this->helperImage,
            'status_file' => $statusFile,
            'target' => self::HOST_DAEMON_PATH,
            'backup' => self::HOST_BACKUP_PATH,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($meta === false) {
            throw new \RuntimeException('meta.json payload tidak dapat dirakit');
        }
        $metaFile = $dir . '/meta.json';
        if (@file_put_contents($metaFile, $meta . "\n") === false) {
            throw new \RuntimeException('meta.json payload tidak dapat ditulis');
        }
        @chmod($metaFile, 0600);
    }

    /**
     * Argv helper READ-ONLY (mount host root `ro`, tanpa `--privileged`).
     *
     * @return array<int,string>
     */
    private function readOnlyHelper(string $script): array
    {
        return [
            'docker', 'run', '--rm',
            '--network', 'host',
            '-v', '/:/host:ro',
            $this->helperImage,
            'sh', '-c', $script,
        ];
    }

    /**
     * Argv SATU helper rw: backup + pasang daemon.json, validasi
     * `dockerd --validate`, lalu jadwalkan `systemd-run --no-block`.
     *
     * Nilai dinamis (path, timeout, unit) HANYA lewat argumen posisional
     * setelah `sh`; skrip tetap statis.
     *
     * @return array<int,string>
     */
    private function writeHelper(string $payloadDir, string $statusFile, string $unit): array
    {
        return [
            'docker', 'run', '--rm',
            '--network', 'host',
            '--pid', 'host',
            '--privileged',
            '-v', '/:/host:rw',
            $this->helperImage,
            'sh', '-c', self::WRITE_SCRIPT, 'sh',
            $payloadDir,
            $statusFile,
            self::HOST_BACKUP_PATH,
            (string) $this->restartTimeout,
            self::HOST_DAEMON_PATH,
            $unit,
        ];
    }

    /**
     * Ambil lock antar-proses `<statusDir>/pool.lock` (non-blocking).
     *
     * `null` ⇒ lock dipegang proses lain **atau** lock tidak dapat dibuat
     * (direktori status tak dapat ditulis); pemanggil wajib gagal-tertutup.
     *
     * @return resource|null
     */
    private function acquirePoolLock()
    {
        $dir = rtrim($this->statusDir, '/');
        if ($dir !== '' && !is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }

        $handle = @fopen($dir . '/pool.lock', 'c');
        if ($handle === false) {
            return null;
        }

        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            @fclose($handle);

            return null;
        }

        return $handle;
    }

    /** @param resource $handle */
    private function releasePoolLock($handle): void
    {
        @flock($handle, LOCK_UN);
        @fclose($handle);
    }

    /** @return array{ok:false, queued:false, operation_id:null, message:string, error:string} */
    private function failure(string $message): array
    {
        $clean = $this->sanitize($message);

        return [
            'ok' => false,
            'queued' => false,
            'operation_id' => null,
            'message' => $clean,
            'error' => $clean,
        ];
    }

    private function ping(): bool
    {
        try {
            return $this->docker->ping();
        } catch (Throwable $exception) {
            return false;
        }
    }

    /** Hapus direktori payload secara rekursif (best-effort, tanpa melempar). */
    private function removeDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $entries = @scandir($dir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $dir . '/' . $entry;
                if (is_dir($path) && !is_link($path)) {
                    $this->removeDir($path);
                } else {
                    @unlink($path);
                }
            }
        }
        @rmdir($dir);
    }

    private function isValidState(mixed $state): bool
    {
        return is_string($state) && in_array($state, ['idle', 'running', 'ok', 'failed'], true);
    }

    /**
     * Sanitasi pesan galat: tanpa path absolut/token, satu baris, dipotong.
     * Pesan berasal dari daemon/helper dan tidak boleh membocorkan path host.
     */
    private function sanitize(string $message): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $message) ?? $message;
        // Path absolut (mis. /etc/docker/... atau /home/...): ganti dengan [path].
        $clean = preg_replace('#(?<![\w])/(?:[\w.@+-]+/)*[\w.@+-]+#', '[path]', $clean) ?? $clean;
        // Token/ID panjang (hex/base64-ish) tidak dipakai UI.
        $clean = preg_replace('/\b[0-9a-f]{24,}\b/i', '[redacted]', $clean) ?? $clean;
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);
        if (strlen($clean) > 300) {
            $clean = substr($clean, 0, 297) . '...';
        }

        return $clean;
    }

    private function sanitizeNullable(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_scalar($value)) {
            return null;
        }

        return $this->sanitize((string) $value);
    }
}
