<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Deploy\AppDirectory;
use app\library\Deploy\PortOverrides;
use app\library\Docker\AppPorts;
use app\library\Storage\AppStore;
use InvalidArgumentException;
use RuntimeException;

/**
 * Rencana + penulisan metadata **host port** app agent pada agentify.
 *
 * `planPorts()` **read-only** (aman untuk `--dry-run`): baca port dari compose
 * app (fallback metadata/state), alokasikan dari rentang port server agent
 * dengan port terpakai scope server itu. `writeAgentPorts()` menulis
 * `compose_files` + `host_ports` hasil alokasi (agent membangkitkan override
 * port sendiri — host ini tidak menulis berkas override untuk app agent) dan
 * mencatat langkah ke rekaman run.
 *
 * Tanpa state lintas-pemakaian; store app, akar direktori app, dan rekaman
 * progres lewat konstruktor.
 */
final class AgentifyPorts
{
    private readonly AppStore $apps;

    private readonly ?string $appsPath;

    private readonly AgentifyProgress $progress;

    /**
     * @param AppStore         $apps     store app control plane
     * @param string|null      $appsPath akar direktori app
     * @param AgentifyProgress $progress rekaman/progres run
     */
    public function __construct(AppStore $apps, ?string $appsPath, AgentifyProgress $progress)
    {
        $this->apps = $apps;
        $this->appsPath = $appsPath;
        $this->progress = $progress;
    }

    /**
     * Rencana host port dari rentang server agent — **read-only** (aman untuk
     * `--dry-run`).
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $server
     * @return array{rows:array<int,array<string,mixed>>,ports:array<int,array<string,mixed>>,warnings:array<int,string>}
     */
    public function planPorts(array $app, array $server, string $serverId): array
    {
        $name = trim((string) ($app['name'] ?? ''));
        $warnings = [];
        $dir = AppDirectory::of($app, $this->appsPath);
        $hasDir = $dir !== '' && $dir !== '/' && is_dir($dir);

        $rows = [];
        if ($hasDir) {
            $rows = PortOverrides::rows(
                $app,
                $dir,
                array_values(array_map('strval', (array) ($app['compose_files'] ?? [])))
            );
        }
        if ($rows === []) {
            $rows = RelocationSupport::rowsFromAppPorts($app);
            if ($rows !== []) {
                $warnings[] = $hasDir
                    ? $name . ': compose tidak memuat port — rencana port memakai metadata/state lokal.'
                    : $name . ': direktori app tidak ditemukan — rencana port memakai metadata/state lokal.';
            }
        }
        if ($rows === []) {
            return ['rows' => [], 'ports' => [], 'warnings' => $warnings];
        }

        $used = AppPorts::usedOn($this->apps->all(), $serverId);
        try {
            $rows = RelocationSupport::allocatePorts($rows, $server, $used);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException(
                'Rentang port server agent tidak bisa dipakai untuk rencana port: '
                . RelocationSupport::errorText($e),
                0,
                $e
            );
        }

        return [
            'rows' => $rows,
            'ports' => RelocationSupport::metadataFromRows($rows),
            'warnings' => $warnings,
        ];
    }

    /**
     * Tulis metadata port agent (`compose_files` + `host_ports`) hasil alokasi.
     *
     * Agent membangkitkan override port dari `host_ports` lewat
     * `AgentArtifactPackager`, jadi host ini **tidak** menulis berkas override
     * untuk app agent.
     *
     * @param array<int,array<string,mixed>> $ports
     * @param array<string,mixed>            $record (by ref)
     * @return array<string,mixed>
     */
    public function writeAgentPorts(string $appId, array $ports, array &$record): array
    {
        $app = $this->apps->find($appId);
        if ($app === null) {
            throw new RuntimeException('App hilang dari store saat menyiapkan port server agent.');
        }

        $files = RelocationSupport::agentComposeFiles($app, $ports);

        $updated = $this->apps->update($appId, static function (array &$row) use ($files, $ports): void {
            $row['compose_files'] = $files;
            if ($ports === []) {
                unset($row['host_ports']);
            } else {
                $row['host_ports'] = $ports;
            }
        });

        $record['steps'][] = [
            'at' => date('c'),
            'stage' => 'ports',
            'message' => 'Host port server agent: ' . ($ports === []
                ? '(tanpa port terpublish)'
                : implode(', ', array_map(
                    static fn (array $port): string => (string) $port['host'] . '→' . (string) $port['container'],
                    $ports
                ))),
        ];
        $this->progress->writeRecord((string) $record['id'], $record);

        return $updated;
    }
}
