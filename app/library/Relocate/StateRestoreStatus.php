<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Storage\AppStore;
use app\library\Storage\JsonStore;
use app\library\Storage\ServerStore;
use Throwable;

/**
 * Langkah restore yang bergantung DB baru & telemetri run: re-identitas server
 * `local`, reset state turunan app, bersihkan cache runtime, warning vhost, dan
 * penulisan `restore-status.json` (sukses maupun gagal).
 *
 * Kegagalan menulis status **tidak pernah** membatalkan restore: status hanya
 * telemetri, tanpa rahasia.
 */
final class StateRestoreStatus
{
    /** Direktori cache runtime yang menunjuk host lama (dibersihkan best-effort). */
    private const RUNTIME_CACHE_DIRS = [
        'agent-tls',
        'agent-jobs',
        'terminal',
        'adminer-helper',
        'adminer-proxy',
        'files-transfer',
        'sessions',
    ];

    private string $sqliteFile;

    private string $statusFile;

    private string $runtimeDir;

    private string $dotenvPath;

    private string $appDomain;

    /** @var array{start:int,end:int} */
    private array $portRange;

    private string $hostname;

    private ?ServerStore $servers;

    /**
     * @param array{start:int,end:int} $portRange
     */
    public function __construct(
        string $sqliteFile,
        string $statusFile,
        string $runtimeDir,
        string $dotenvPath,
        string $appDomain,
        array $portRange,
        string $hostname,
        ?ServerStore $servers = null
    ) {
        $this->sqliteFile = $sqliteFile;
        $this->statusFile = $statusFile;
        $this->runtimeDir = $runtimeDir;
        $this->dotenvPath = $dotenvPath;
        $this->appDomain = $appDomain;
        $this->portRange = $portRange;
        $this->hostname = $hostname;
        $this->servers = $servers;
    }

    /**
     * Re-identitas baris server `local` (nama host, domain, rentang port).
     * `id`/`kind` tidak disentuh (dipaksa `ServerStore`).
     *
     * @return array{name:string,domain:string,port_range:array{start:int,end:int}}
     */
    public function reidentifyLocal(): array
    {
        $env = StateRestoreFiles::readDotenvValues($this->dotenvPath);
        $domain = strtolower(rtrim(trim((string) ($env['APP_DOMAIN'] ?? '')), '.'));
        if ($domain === '') {
            $domain = $this->appDomain;
        }
        $range = $this->portRange;
        $start = (int) ($env['PORT_RANGE_START'] ?? 0);
        $end = (int) ($env['PORT_RANGE_END'] ?? 0);
        if ($start > 0 && $end > $start && $end <= 65535) {
            $range = ['start' => $start, 'end' => $end];
        }

        $servers = $this->servers();
        if ($servers->find(ServerStore::LOCAL_ID) === null) {
            // Snapshot lama/rusak tanpa baris lokal: self-heal dulu.
            $servers->local();
        }
        $servers->update(ServerStore::LOCAL_ID, function (array &$server) use ($domain, $range): void {
            $server['name'] = $this->hostname;
            $server['domain'] = $domain;
            $server['port_range'] = ['start' => $range['start'], 'end' => $range['end']];
        });

        return ['name' => $this->hostname, 'domain' => $domain, 'port_range' => $range];
    }

    /**
     * Reset state turunan (status/containers/port/SSL) seluruh app hasil
     * restore; `deploy_history` dipertahankan + entri penanda; `server_id` tetap.
     *
     * Entri penanda memakai `status='info'` (bukan `success`/`restored`) supaya
     * {@see \app\controller\app\AppControllerBase::resolveActiveSha()} tidak
     * menganggap restore sebagai deploy aktif berkode kosong; `sha` diisi commit
     * bundle (bila ada) hanya sebagai konteks riwayat.
     *
     * @param array<string,mixed> $manifest
     */
    public function resetApps(array $manifest): int
    {
        $store = new AppStore($this->sqliteFile);
        $now = date('c');
        $commit = strtolower(trim((string) ($manifest['git_commit'] ?? '')));
        $sha = preg_match('/^[0-9a-f]{7,64}$/', $commit) === 1 ? $commit : '';
        $short = $sha !== '' ? substr($sha, 0, 7) : '';
        $count = 0;

        foreach ($store->all() as $app) {
            if (!is_array($app)) {
                continue;
            }
            $id = (string) ($app['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $store->update($id, static function (array &$doc) use ($now, $sha, $short): void {
                $doc['status'] = 'unknown';
                $doc['stage'] = 'restored';
                $doc['message'] = StateRestore::APP_RESET_MESSAGE;
                $doc['containers'] = [];
                unset($doc['host_ports']);
                $doc['ssl_status'] = 'unknown';
                unset($doc['ssl_stage'], $doc['ssl_message'], $doc['ssl_error'], $doc['ssl_expires_at']);

                $history = is_array($doc['deploy_history'] ?? null) ? $doc['deploy_history'] : [];
                $history[] = [
                    'sha' => $sha,
                    'short' => $short,
                    'action' => 'restore',
                    // Bukan status deploy: jangan jadi "versi aktif".
                    'status' => 'info',
                    'message' => StateRestore::APP_RESET_MESSAGE,
                    'created_at' => $now,
                ];
                $doc['deploy_history'] = array_values($history);
            });
            $count++;
        }

        return $count;
    }

    /**
     * Bersihkan cache runtime yang menunjuk host lama (best-effort). Direktori
     * backup (`runtime/backup`, `runtime/db-backup`, `runtime/state-backup`)
     * TIDAK pernah disentuh.
     *
     * @return array<int,string> nama direktori yang dibersihkan
     */
    public function cleanRuntimeCaches(): array
    {
        $cleaned = [];
        foreach (self::RUNTIME_CACHE_DIRS as $name) {
            $dir = $this->runtimeDir . '/' . $name;
            if (!is_dir($dir)) {
                continue;
            }
            $entries = @scandir($dir);
            if ($entries === false) {
                continue;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                StateRestoreFiles::removeTree($dir . '/' . $entry);
            }
            $cleaned[] = $name;
        }

        return $cleaned;
    }

    /**
     * Vhost TIDAK ditulis/diaktifkan saat restore: host port per server belum
     * dialokasikan (`containers`/`host_ports` dikosongkan), jadi
     * `proxy_pass 127.0.0.1:<primary_port>` akan menunjuk port container yang
     * salah. Vhost baru dibuat saat deploy ulang.
     *
     * @return array<int,string>
     */
    public function vhostWarnings(): array
    {
        $pending = 0;
        foreach ((new AppStore($this->sqliteFile))->all() as $app) {
            if (!is_array($app) || AppStore::serverIdOf($app) !== ServerStore::LOCAL_ID) {
                continue;
            }
            if ((int) ($app['primary_port'] ?? 0) > 0) {
                $pending++;
            }
        }
        if ($pending === 0) {
            return [];
        }

        return [
            'Vhost Nginx untuk ' . $pending . ' app lokal dibuat saat deploy ulang — restore tidak menulis/mengaktifkan vhost.',
        ];
    }

    /**
     * @param array<string,mixed> $summary
     * @param array<string,mixed> $manifest
     */
    public function writeStatus(array $summary, array $manifest): void
    {
        try {
            (new JsonStore($this->statusFile))->update(static function (array &$data) use ($summary, $manifest): void {
                $data = [
                    'at' => date('c'),
                    'status' => 'ok',
                    'snapshot' => $summary['snapshot'],
                    'bundle_created_at' => (string) ($manifest['created_at'] ?? ''),
                    'bundle_hostname' => (string) ($manifest['hostname'] ?? ''),
                    'bundle_app_domain' => (string) ($manifest['app_domain'] ?? ''),
                    'schema_version' => (int) ($manifest['schema_version'] ?? 0),
                    'files' => (int) $summary['files'],
                    'bytes' => (int) $summary['bytes'],
                    'counts' => $summary['counts'] ?? null,
                    'apps_reset' => (int) $summary['apps_reset'],
                    'letsencrypt' => (bool) $summary['letsencrypt'],
                    'dotenv' => (string) $summary['dotenv'],
                    'dotenv_added' => array_values((array) $summary['dotenv_added']),
                    'safety_snapshot' => $summary['safety_snapshot'],
                    'server' => $summary['server'],
                    'warnings' => array_values((array) $summary['warnings']),
                    'duration_ms' => (int) $summary['duration_ms'],
                    'error' => null,
                ];
            });
        } catch (Throwable) {
            // Status adalah telemetri; kegagalan menulisnya tidak membatalkan restore.
        }
    }

    /**
     * Catat kegagalan restore (tanpa rahasia) agar restore setengah jadi tidak
     * hilang tanpa jejak. Kegagalan menulis status tidak membatalkan error asli.
     */
    public function writeStatusError(string $snapshot, Throwable $e, ?string $safetySnapshot): void
    {
        try {
            (new JsonStore($this->statusFile))->update(static function (array &$data) use ($snapshot, $e, $safetySnapshot): void {
                $data = [
                    'at' => date('c'),
                    'status' => 'error',
                    'snapshot' => $snapshot,
                    'error' => StateRestoreFiles::cleanMessage($e),
                    'safety_snapshot' => $safetySnapshot,
                    'updated_at' => date('c'),
                ];
            });
        } catch (Throwable) {
            // Error asli lebih penting daripada kegagalan menulis status.
        }
    }

    private function servers(): ServerStore
    {
        return $this->servers ??= new ServerStore($this->sqliteFile);
    }
}
