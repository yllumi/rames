<?php
declare(strict_types=1);

namespace app\library\Docker;

use app\library\Agent\AgentClient;
use app\library\Agent\AgentError;
use app\library\Deploy\ServerResolver;
use Throwable;

/**
 * Dispatcher pemeliharaan host Docker untuk **satu** server: lokal (dirinya
 * sendiri) atau server `kind=agent`.
 *
 * Controller tetap mediator ({@see \app\controller\ServerController}): semua
 * percabangan jalur lokal vs agent, pembukaan envelope respons agent, dan
 * normalisasi bentuk hasil ada di sini. Logika murni tetap di
 * {@see DockerHostMaintenance}, I/O host lokal di {@see DockerHostRunner}, dan
 * transport HTTP di {@see AgentClient}.
 *
 * Kontrak respons agent (endpoint `docker-host/*`, sudah ada):
 *  - `GET  /system/docker-host`        ⇒ `{code:0,data:{report,status}}`
 *  - `GET  /system/docker-host/status` ⇒ `{code:0,data:{state,...}}`
 *  - `POST /system/docker-host/prune`  body `{names:[...]}` ⇒ `{code:0,data:{ok,removed,skipped,error}}`
 *  - `POST /system/docker-host/pool`   body `{confirm:"RESTART"}` ⇒ `{code:0,data:{ok,queued,operation_id,message,error}}`
 *
 * Invarian:
 *  - **tidak pernah melempar**: galat transport/konfigurasi agent (atau galat
 *    tak terduga dari runner lokal) dilaporkan pada kunci `error` yang sudah
 *    disanitasi ({@see AgentError::sanitizeForServer()}) — tanpa token/host/PEM;
 *  - bentuk hasil selalu memuat kunci yang dipakai controller (`ok`, `removed`,
 *    `skipped`, `error`, `queued`, `operation_id`, `message`) dengan default
 *    aman (`ok` gagal-aman = `false`);
 *  - instance dibangun **per request** (dokumen server + seam uji) — bukan cache
 *    lintas-request pada worker persistent.
 */
final class DockerHostService
{
    private const REPORT_PATH = '/system/docker-host';
    private const STATUS_PATH = '/system/docker-host/status';
    private const PRUNE_PATH = '/system/docker-host/prune';
    private const POOL_PATH = '/system/docker-host/pool';

    /**
     * @param array<string,mixed>|null $server      dokumen server (`null` ⇒ diperlakukan sebagai lokal)
     * @param DockerHostRunner|null    $localRunner seam uji jalur lokal
     * @param AgentClient|null         $agentClient seam uji jalur agent (null ⇒ dibangun dari dokumen)
     */
    public function __construct(
        private readonly ?array $server = null,
        private readonly ?DockerHostRunner $localRunner = null,
        private readonly ?AgentClient $agentClient = null,
    ) {
    }

    /** Server ini dikendalikan lewat agent? (`false` ⇒ jalur lokal). */
    public function isAgent(): bool
    {
        return $this->server !== null && !ServerResolver::isLocal($this->server);
    }

    /**
     * Laporan kondisi host: network/prunable/pool/daemon + (lokal) status operasi.
     *
     * Agent mengembalikan isi `data` apa adanya (`{report,status}`); pemetaan ke
     * `data.report`/`data.status` tetap tanggung jawab controller. Galat ⇒
     * `['error' => pesan]`.
     *
     * @return array<string,mixed>
     */
    public function report(): array
    {
        if (!$this->isAgent()) {
            try {
                return $this->runner()->report();
            } catch (Throwable $e) {
                return ['error' => $this->sanitize($e->getMessage())];
            }
        }

        return $this->call(
            static fn (AgentClient $client): array => $client->get(self::REPORT_PATH),
            fn (array $data): array => $this->sanitizeReportData($data)
        );
    }

    /**
     * Status operasi pool terakhir (`idle|running|ok|failed`, `stale`,
     * `docker_reachable`). Galat transport agent ⇒ `['error' => pesan]` (tanpa
     * `state`; controller menjawab `state=unreachable` hanya untuk bentuk itu).
     *
     * @return array<string,mixed>
     */
    public function status(): array
    {
        if (!$this->isAgent()) {
            try {
                return $this->runner()->status();
            } catch (Throwable $e) {
                return ['error' => $this->sanitize($e->getMessage())];
            }
        }

        return $this->call(
            static fn (AgentClient $client): array => $client->get(self::STATUS_PATH),
            fn (array $data): array => $this->sanitizeStatusData($data)
        );
    }

    /**
     * Hapus network compose yatim. Runner/agent hanya menghapus nama yang ada di
     * irisan `prunable` laporan terbaru server itu.
     *
     * @param list<string> $names
     * @return array{ok:bool,removed:list<string>,skipped:list<string>,error:?string}
     */
    public function prune(array $names): array
    {
        if (!$this->isAgent()) {
            try {
                return $this->normalizePrune($this->runner()->prune(array_values($names)));
            } catch (Throwable $e) {
                return $this->pruneFailure(array_values($names), $e->getMessage());
            }
        }

        return $this->call(
            static fn (AgentClient $client): array => $client->post(self::PRUNE_PATH, ['names' => array_values($names)]),
            fn (array $data): array => $this->normalizePrune($data),
            fn (string $message): array => $this->pruneFailure(array_values($names), $message)
        );
    }

    /**
     * Perbesar pool alamat Docker memakai config server (bukan input klien) dan
     * jadwalkan restart lewat helper `systemd-run`.
     *
     * @return array{ok:bool,queued:bool,operation_id:?string,message:string,error:?string}
     */
    public function expand(): array
    {
        if (!$this->isAgent()) {
            try {
                return $this->normalizeExpand($this->runner()->expand());
            } catch (Throwable $e) {
                return $this->expandFailure($e->getMessage());
            }
        }

        return $this->call(
            static fn (AgentClient $client): array => $client->post(self::POOL_PATH, ['confirm' => 'RESTART']),
            fn (array $data): array => $this->sanitizeExpandData($this->normalizeExpand($data)),
            fn (string $message): array => $this->expandFailure($message)
        );
    }

    // ------------------------------------------------------------------
    // Internal
    // ------------------------------------------------------------------

    private function runner(): DockerHostRunner
    {
        return $this->localRunner ?? new DockerHostRunner();
    }

    private function client(): AgentClient
    {
        return $this->agentClient ?? new AgentClient($this->server ?? []);
    }

    /**
     * Satu panggilan agent: buka envelope `{code:0,data:…}` (bila ada), normalisasi,
     * dan ubah galat apa pun menjadi hasil gagal-aman — tanpa melempar.
     *
     * @param callable(AgentClient):array               $request
     * @param (callable(array<string,mixed>):array)|null $normalize
     * @param (callable(string):array)|null             $onError
     * @return array<string,mixed>
     */
    private function call(callable $request, ?callable $normalize = null, ?callable $onError = null): array
    {
        try {
            $response = $request($this->client());
        } catch (Throwable $e) {
            $message = $this->sanitize($e->getMessage());

            return $onError !== null ? $onError($message) : ['error' => $message];
        }

        $data = is_array($response['data'] ?? null) ? $response['data'] : $response;

        return $normalize !== null ? $normalize($data) : $data;
    }

    private function sanitize(string $message): string
    {
        $clean = AgentError::sanitizeForServer($message, $this->server ?? []);

        return $clean !== '' ? $clean : 'Permintaan ke server agent gagal.';
    }

    /**
     * Sanitasi teks bebas dari agent (warning/status/message) di control plane:
     * token, alamat agent, dan blok PEM tidak boleh ikut tampil. Bentuk kunci
     * tetap utuh.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function sanitizeReportData(array $data): array
    {
        if (is_array($data['report'] ?? null)) {
            $report = $data['report'];
            if (is_array($report['warnings'] ?? null)) {
                $warnings = [];
                foreach ($report['warnings'] as $warning) {
                    $warnings[] = is_string($warning) && trim($warning) !== ''
                        ? $this->sanitize($warning)
                        : $warning;
                }
                $report['warnings'] = $warnings;
            }
            $data['report'] = $report;
        }

        if (is_array($data['status'] ?? null)) {
            $data['status'] = $this->sanitizeStatusData($data['status']);
        }

        return $data;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function sanitizeStatusData(array $data): array
    {
        foreach (['message', 'error', 'step'] as $key) {
            $value = $data[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $data[$key] = $this->sanitize($value);
            }
        }

        return $data;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function sanitizeExpandData(array $data): array
    {
        if (is_string($data['message'] ?? null) && trim($data['message']) !== '') {
            $data['message'] = $this->sanitize($data['message']);
        }

        return $data;
    }

    /**
     * @param array<string,mixed> $data
     * @return array{ok:bool,removed:list<string>,skipped:list<string>,error:?string}
     */
    private function normalizePrune(array $data): array
    {
        return [
            // Gagal-aman: hasil tanpa `ok` eksplisit tidak boleh dilaporkan sukses.
            'ok' => ($data['ok'] ?? false) === true,
            'removed' => $this->stringList($data['removed'] ?? []),
            'skipped' => $this->stringList($data['skipped'] ?? []),
            'error' => $this->errorString($data['error'] ?? null),
        ];
    }

    /**
     * @param array<string,mixed> $data
     * @return array{ok:bool,queued:bool,operation_id:?string,message:string,error:?string}
     */
    private function normalizeExpand(array $data): array
    {
        $operationId = $data['operation_id'] ?? null;

        return [
            'ok' => ($data['ok'] ?? false) === true,
            'queued' => ($data['queued'] ?? false) === true,
            'operation_id' => is_string($operationId) && $operationId !== '' ? $operationId : null,
            'message' => is_string($data['message'] ?? null) ? $data['message'] : '',
            'error' => $this->errorString($data['error'] ?? null),
        ];
    }

    /**
     * @param list<string> $names
     * @return array{ok:bool,removed:list<string>,skipped:list<string>,error:string}
     */
    private function pruneFailure(array $names, string $message): array
    {
        return [
            'ok' => false,
            'removed' => [],
            'skipped' => $names,
            'error' => $this->sanitize($message),
        ];
    }

    /** @return array{ok:bool,queued:bool,operation_id:null,message:string,error:string} */
    private function expandFailure(string $message): array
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

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }

    private function errorString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $this->sanitize($value) : null;
    }
}
