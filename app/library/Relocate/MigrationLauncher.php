<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Agent\AgentError;
use app\library\Deploy\ServerAddress;
use app\library\Deploy\ServerResolver;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Support\DetachedWorker;
use app\library\Support\SigchldGuard;
use app\library\Update\AgentVersionGate;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Peluncur migrasi app antar-server agent dari dashboard (relokasi fase 4a).
 *
 * Migrasi bisa berjalan menit-an (stop → push → switch → deploy → pull →
 * start), jadi request HTTP **tidak** menjalankannya: kelas ini melakukan
 * preflight sinkron (`MigrationService::migrate(['dry_run' => true])`), menulis
 * rekaman `queued`, lalu men-spawn `cli/relocate.php migrate` sebagai worker
 * **detached** (pola `DetachedWorker` + `SigchldGuard`, sama dengan worker
 * deploy). UI memantau nilai kembalian {@see self::status()}.
 *
 * Tanpa state lintas-request: seluruh dependensi disuntikkan (store/log/service
 * dan seam spawn) sehingga teruji tanpa Docker/HTTP.
 */
final class MigrationLauncher
{
    private readonly AppStore $apps;

    private readonly ServerStore $servers;

    private readonly MigrationLog $log;

    private readonly ?MigrationService $service;

    /** @var Closure(array<int,string>, ?int):bool */
    private readonly Closure $spawn;

    /**
     * @param AppStore|null          $apps    store app (seam uji path temp)
     * @param ServerStore|null       $servers registry server (seam uji path temp)
     * @param MigrationLog|null      $log     rekaman migrasi (seam uji dir temp)
     * @param MigrationService|null  $service service migrasi (seam uji)
     * @param callable|null          $spawn   seam uji: `fn(array $argv, ?int &$pid): bool`
     */
    public function __construct(
        ?AppStore $apps = null,
        ?ServerStore $servers = null,
        ?MigrationLog $log = null,
        ?MigrationService $service = null,
        ?callable $spawn = null,
    ) {
        $this->apps = $apps ?? new AppStore();
        $this->servers = $servers ?? new ServerStore();
        $this->log = $log ?? new MigrationLog();
        $this->service = $service;
        $this->spawn = $spawn !== null
            ? Closure::fromCallable($spawn)
            : static fn (array $argv, ?int &$pid = null): bool => DetachedWorker::spawn($argv, $pid);
    }

    /**
     * Kandidat server target: server `kind=agent` aktif selain server app,
     * dengan capability `migration_pull` (fail-closed, sama dengan preflight).
     *
     * `address` hanya lewat {@see ServerAddress} — token/`base_url` utuh/PEM
     * tidak pernah keluar dari kelas ini.
     *
     * @param array<string,mixed> $app
     * @return array<int,array{id:string,name:string,address:string,capable:bool,error:string}>
     */
    public function targets(array $app): array
    {
        $current = AppStore::serverIdOf($app);
        $resolver = new ServerResolver($this->servers);
        $out = [];

        foreach ($this->servers->all() as $server) {
            if (!is_array($server)) {
                continue;
            }
            $id = trim((string) ($server['id'] ?? ''));
            if ($id === '' || $id === $current || $id === ServerStore::LOCAL_ID || ServerResolver::isLocal($server)) {
                continue;
            }
            if (!ServerResolver::isEnabled($server)) {
                continue;
            }

            $report = AgentVersionGate::check($server, 'migration_pull');
            $capable = $report['ok'] && in_array('migration_pull', $report['capabilities'], true);
            $error = implode(' ', $report['errors']);
            if (!$capable && $error === '') {
                $error = AgentVersionGate::label($server)
                    . ': capabilities agen belum dilaporkan — jalankan Test connection di halaman Servers.';
            }

            $probe = $app;
            $probe['server_id'] = $id;

            $out[] = [
                'id' => $id,
                'name' => trim((string) ($server['name'] ?? '')) !== ''
                    ? trim((string) ($server['name'] ?? ''))
                    : $id,
                'address' => ServerAddress::forApp($probe, $resolver),
                'capable' => $capable,
                'error' => $error,
            ];
        }

        usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $out;
    }

    /**
     * Rekaman migrasi terbaru untuk app + turunan untuk UI (`null` bila belum
     * pernah ada migrasi). Semua pesan disanitasi terhadap server sumber dan
     * tujuan — server bisa sudah berganti setelah switch.
     *
     * @return array<string,mixed>|null
     */
    public function status(string $appId): ?array
    {
        $record = $this->log->latestForApp($appId);
        if ($record === []) {
            return null;
        }

        $app = $this->apps->find($appId);
        $fromServer = $this->serverDoc((string) ($record['from'] ?? ''));
        $toServer = $this->serverDoc((string) ($record['to'] ?? ''));

        $steps = [];
        foreach ((array) ($record['steps'] ?? []) as $step) {
            if (!is_array($step)) {
                continue;
            }
            $steps[] = [
                'at' => is_scalar($step['at'] ?? null) ? (string) $step['at'] : '',
                'stage' => is_scalar($step['stage'] ?? null) ? (string) $step['stage'] : '',
                'message' => $this->clean(
                    is_scalar($step['message'] ?? null) ? (string) $step['message'] : '',
                    $fromServer,
                    $toServer
                ),
            ];
        }
        $last = $steps !== [] ? $steps[count($steps) - 1] : ['stage' => '', 'message' => ''];

        $toId = (string) ($record['to'] ?? '');
        $address = '';
        if (is_array($app) && $toId !== '') {
            $probe = $app;
            $probe['server_id'] = $toId;
            $address = ServerAddress::forApp($probe, new ServerResolver($this->servers));
        }

        return [
            'migration_id' => (string) ($record['migration_id'] ?? ''),
            'app_id' => (string) ($record['app_id'] ?? ''),
            'status' => (string) ($record['status'] ?? ''),
            'stage' => (string) ($last['stage'] ?? ''),
            'message' => (string) ($last['message'] ?? ''),
            'error' => $this->clean((string) ($record['error'] ?? ''), $fromServer, $toServer),
            'from' => (string) ($record['from'] ?? ''),
            'to' => $toId,
            'to_name' => trim((string) ($toServer['name'] ?? '')) !== ''
                ? trim((string) ($toServer['name'] ?? ''))
                : $toId,
            'to_address' => $address,
            'include_data' => (bool) ($record['include_data'] ?? true),
            'rolled_back' => (bool) ($record['rolled_back'] ?? false),
            'warnings' => array_values(array_filter(array_map(
                fn (mixed $warning): string => is_scalar($warning)
                    ? $this->clean((string) $warning, $fromServer, $toServer)
                    : '',
                (array) ($record['warnings'] ?? [])
            ), static fn (string $warning): bool => $warning !== '')),
            'created_at' => (string) ($record['created_at'] ?? ''),
            'started_at' => (string) ($record['started_at'] ?? ''),
            'finished_at' => (string) ($record['finished_at'] ?? ''),
            'steps' => $steps,
        ];
    }

    /**
     * Preflight lalu spawn worker migrasi detached.
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed> rekaman `queued` (berisi `migration_id`)
     * @throws InvalidArgumentException preflight/konfigurasi tidak sah
     * @throws MigrationBusyException app sedang deploying/migrating atau migrasi lain berjalan
     * @throws RuntimeException worker gagal di-spawn
     */
    public function start(array $app, string $targetServerId, bool $includeData = true): array
    {
        $appId = trim((string) ($app['id'] ?? ''));
        $to = trim($targetServerId);
        if ($appId === '') {
            throw new InvalidArgumentException('App tidak sah untuk dimigrasikan.');
        }
        if ($to === '') {
            throw new InvalidArgumentException('Server tujuan migrasi wajib dipilih.');
        }

        $from = AppStore::serverIdOf($app);
        $source = $this->serverDoc($from);
        if (ServerResolver::isLocal($source) || $from === ServerStore::LOCAL_ID) {
            throw new InvalidArgumentException(
                'App ini berada di scope lokal (legacy) — migrasi antar-agent tidak berlaku. '
                . 'Pindahkan ke server agent dengan `php cli/relocate.php agentify --app=' . $appId . '`.'
            );
        }

        $existing = $this->log->latestForApp($appId);
        $existingStatus = (string) ($existing['status'] ?? '');
        if (in_array($existingStatus, ['queued', 'running'], true)) {
            throw new MigrationBusyException(
                'App "' . $appId . '" sudah punya migrasi berjalan (migration_id '
                . (string) ($existing['migration_id'] ?? '?') . '). Tunggu sampai selesai.'
            );
        }

        $plan = $this->service()->migrate([
            'app_id' => $appId,
            'to' => $to,
            'include_data' => $includeData,
            'dry_run' => true,
        ]);

        $migrationId = bin2hex(random_bytes(8));
        $now = date('c');
        $this->log->create([
            'migration_id' => $migrationId,
            'status' => 'queued',
            'app_id' => $appId,
            'name' => (string) ($app['name'] ?? ''),
            'from' => $from,
            'to' => $to,
            'include_data' => $includeData,
            'keep_target_on_failure' => false,
            'created_at' => $now,
            'steps' => [[
                'at' => $now,
                'stage' => 'queued',
                'message' => 'Menunggu worker migrasi ...',
            ]],
            'snapshots' => ['volumes' => [], 'files' => []],
            'warnings' => is_array($plan['warnings'] ?? null) ? array_values($plan['warnings']) : [],
        ]);

        $argv = [
            PHP_BINARY,
            base_path('cli/relocate.php'),
            'migrate',
            '--app=' . $appId,
            '--to=' . $to,
            '--migration-id=' . $migrationId,
        ];
        if (!$includeData) {
            $argv[] = '--no-data';
        }

        try {
            $spawned = SigchldGuard::withDefault(function () use ($argv): bool {
                $pid = 0;

                return (bool) ($this->spawn)($argv, $pid);
            });
        } catch (\Throwable $e) {
            $spawned = false;
        }

        if (!$spawned) {
            $this->log->update($migrationId, static function (array &$row): void {
                $row['status'] = 'error';
                $row['error'] = 'Worker migrasi gagal dijalankan (spawn ditolak).';
                $row['finished_at'] = date('c');
            });

            throw new RuntimeException('Worker migrasi gagal dijalankan — tidak ada perubahan pada app.');
        }

        return $this->log->read($migrationId);
    }

    private function service(): MigrationService
    {
        return $this->service ?? new MigrationService($this->apps, $this->servers, $this->log);
    }

    /**
     * @return array<string,mixed>
     */
    private function serverDoc(string $serverId): array
    {
        $serverId = trim($serverId);
        if ($serverId === '') {
            return [];
        }
        $server = $this->servers->find($serverId);

        return is_array($server) ? $server : [];
    }

    /**
     * @param array<string,mixed> $fromServer
     * @param array<string,mixed> $toServer
     */
    private function clean(string $text, array $fromServer, array $toServer): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        if ($text === '') {
            return '';
        }

        $text = AgentError::sanitizeForServer($text, $fromServer);

        return AgentError::sanitizeForServer($text, $toServer);
    }
}
