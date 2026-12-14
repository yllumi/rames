<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Agent\AgentError;
use app\library\Update\AgentVersionGate;
use RuntimeException;

/**
 * Backup/restore/dump volume **di server agent** (F4): daftar volume & snapshot,
 * job `backup_run`/`restore`/`db_dump`/`restore_archived`, dan unduhan dump
 * bertahap. Kredensial restic/DB tidak pernah ikut payload.
 *
 * Hasil pemecahan `AgentDeployer` (facade `app\library\Deploy\AgentDeployer`).
 */
final class AgentBackupOps extends AgentService
{
    /** Batas satu potongan unduhan dump (byte) pada jalur agent. */
    public const DUMP_CHUNK_BYTES = 4194304; // 4 MiB per panggilan

    /**
     * Plafon total satu unduhan dump dari server agent (byte) — dapat diubah
     * lewat `deploy.volume_backup_dump_download_max_bytes`.
     */
    public const MAX_DUMP_BYTES = 134217728; // 128 MiB

    public function __construct(AgentContext $ctx, private readonly AgentJobRunner $jobs)
    {
        parent::__construct($ctx);
    }

    /**
     * Baris ringkasan volume backup **server agent** (`GET /backups/volumes`) —
     * target volume (name/project/app/orphaned) + strategi + state container +
     * jumlah snapshot, seluruhnya dibaca di server itu.
     *
     * Dipakai control plane agar volume yang hidup di server agent terlihat di
     * halaman `/backups` **tanpa** menyentuh Engine control plane (plan §3
     * butir 4). Baris di sini murni bacaan; otorisasi tetap di control plane
     * (`BackupAccess`).
     *
     * @return array{volumes:array<int,array<string,mixed>>,status:array<string,mixed>}
     * @throws AgentError
     */
    public function backupVolumes(): array
    {
        $data = $this->short(
            'membaca daftar volume backup',
            fn (): array => $this->ctx->client->get('/backups/volumes')
        );
        $data = $this->ok($data, 'membaca daftar volume backup');

        $volumes = $data['data']['volumes'] ?? null;
        if (!is_array($volumes)) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan daftar volume backup '
                . '(kontrak: `{code:0,data:{volumes,status}}`).'
            );
        }

        $rows = [];
        foreach ($volumes as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        $status = $data['data']['status'] ?? [];

        return ['volumes' => $rows, 'status' => is_array($status) ? $status : []];
    }

    /**
     * Daftar snapshot restic satu volume **di server agent**
     * (`GET /backups/snapshots?volume=…`) — repo restic milik server itu.
     *
     * @return array<int,array<string,mixed>>
     * @throws AgentError
     */
    public function backupSnapshots(string $volume): array
    {
        $volume = self::assertVolumeName($volume);

        $data = $this->short(
            'membaca snapshot volume',
            fn (): array => $this->ctx->client->getWithQuery('/backups/snapshots', ['volume' => $volume])
        );
        $data = $this->ok($data, 'membaca snapshot volume');

        $snapshots = $data['data']['snapshots'] ?? null;
        if (!is_array($snapshots)) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan daftar snapshot (kontrak: `{code:0,data:{snapshots}}`).'
            );
        }

        $rows = [];
        foreach ($snapshots as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Jalankan backup satu volume **di server agent** (job `backup_run`).
     *
     * Payload job hanya memuat `volume` + `trigger` + `backup_mode` — **tidak
     * pernah** kredensial restic/S3: server agent memakai konfigurasi/env-nya
     * sendiri (plan §10.5). `backup_mode` (`snapshot`|`sync`) adalah keputusan
     * control plane ({@see \app\library\Backup\BackupSelection}); nilai tak
     * dikenal dinormalisasi ke `snapshot` agar agent lama/tak ketemu mode tidak
     * pernah mematikan retensi tanpa sengaja.
     * Job ditunggu sampai `done`/`error` (pemanggil jalur ini adalah worker
     * detached control plane, bukan request UI), lalu rekaman job terakhir
     * dikembalikan supaya pemanggil dapat mencatat hasilnya di registry
     * **control plane** (agent tidak mengirim riwayat).
     *
     * @param array<string,mixed> $app
     * @return array{message:string,status:string}
     * @throws RuntimeException|AgentError job gagal / timeout
     */
    public function backupRun(array $app, string $volume, string $trigger = 'manual', ?callable $logger = null, ?string $mode = null): array
    {
        $volume = self::assertVolumeName($volume);
        $trigger = in_array($trigger, ['manual', 'schedule'], true) ? $trigger : 'manual';

        return $this->jobs->dataJob('backup_run', $app, $logger, [
            'volume' => $volume,
            'trigger' => $trigger,
            'backup_mode' => \app\library\Backup\BackupSelection::normalizeMode((string) $mode),
        ]);
    }

    /**
     * Pulihkan satu volume di server agent dari snapshot (job `restore`).
     *
     * `snapshot` divalidasi bentuknya di control plane (fail-fast sebelum HTTP);
     * kepemilikan volume terhadap app diputuskan worker di server agent yang
     * memegang label Engine & proyeksi app-nya.
     *
     * @param array<string,mixed> $app
     * @return array{message:string,status:string}
     * @throws RuntimeException|AgentError
     */
    public function restoreVolume(array $app, string $volume, string $snapshot, ?callable $logger = null): array
    {
        $volume = self::assertVolumeName($volume);
        $snapshot = self::assertSnapshotRef($snapshot);

        return $this->jobs->dataJob('restore', $app, $logger, ['volume' => $volume, 'snapshot' => $snapshot]);
    }

    /**
     * Jalankan op **tingkat server** `restore_archived` di agent — restore volume
     * arsip ke volume target BARU (plan §5, F4 lanjutan).
     *
     * Tidak ada app: volume arsip sudah kehilangan app-nya, jadi op ini dikirim
     * sebagai op tingkat server (`target` = nama volume) — payload hanya memuat
     * `snapshot` + `target_name` (dua penanda, tanpa kredensial). Pembuatan volume
     * target & restic dijalankan **di server itu**, dan `VolumeStateGuard` di sana
     * tetap menolak snapshot filesystem selama container masih me-mount volume.
     *
     * @return array{message:string,status:string}
     * @throws RuntimeException|AgentError job gagal / timeout / transport
     */
    public function restoreArchivedVolume(
        string $volume,
        string $snapshot,
        string $targetName,
        ?callable $logger = null,
    ): array {
        $volume = self::assertVolumeName($volume);
        $targetName = self::assertVolumeName($targetName);
        $snapshot = self::assertSnapshotRef($snapshot);

        AgentVersionGate::assertCompatible($this->ctx->server, 'restore_archived');

        // Target op = nama volume (bukan slug/`agent`), jadi bentuknya divalidasi
        // aturan volume di atas — bukan `ID_PATTERN` milik op tingkat server lain.
        $started = $this->jobs->postJob('restore_archived', [
            'op' => 'restore_archived',
            'target' => $volume,
            'snapshot' => $snapshot,
            'target_name' => $targetName,
        ], $volume, $logger);

        $job = $this->jobs->pollJob((string) $started['job_id'], 'restore_archived', (int) $started['log_offset'], $logger);

        return [
            'status' => 'done',
            'message' => trim((string) ($job['message'] ?? '')),
        ];
    }

    /**
     * Unduh **satu potongan** berkas `.sql` hasil `db_dump` terakhir sebuah volume
     * **di server agent** (`GET /backups/dump`, streaming bertahap).
     *
     * Setiap panggilan ≤30 s (`AgentClient`) dan dibatasi `limit` byte; kontrolnya
     * `offset` + `eof` dari header agent, jadi control plane dapat meneruskan isi
     * berkas ke pengguna tanpa menunggu seluruh dump selesai dibaca.
     *
     * @return array{name:string,offset:int,size:int,eof:bool,data:string}
     * @throws AgentError transport/HTTP (termasuk berkas belum ada ⇒ 404/409)
     */
    public function downloadDumpChunk(string $volume, int $offset, int $limit = self::DUMP_CHUNK_BYTES): array
    {
        $volume = self::assertVolumeName($volume);
        $offset = max(0, $offset);
        $limit = max(1, min($limit, self::DUMP_CHUNK_BYTES));

        $response = $this->short(
            'mengunduh hasil dump',
            fn (): array => $this->ctx->client->getRaw('/backups/dump', [
                'volume' => $volume,
                'offset' => $offset,
                'limit' => $limit,
            ])
        );

        $data = (string) ($response['body'] ?? '');
        $headers = is_array($response['headers'] ?? null) ? $response['headers'] : [];
        $size = self::headerInt($headers, 'X-Rames-Size', $offset + strlen($data));
        $next = self::headerInt($headers, 'X-Rames-Offset', $offset + strlen($data));
        $eof = strtolower(self::headerString($headers, 'X-Rames-Eof')) === 'true';
        $name = self::headerString($headers, 'X-Rames-File');

        if ($data === '' && !$eof) {
            // Berkas kosong/terpotong tanpa penanda selesai: jangan mengulang
            // selamanya — laporkan sebagai respons agent yang cacat.
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengirim isi dump maupun penanda `eof`.'
            );
        }

        return [
            'name' => $name,
            'offset' => $next,
            'size' => $size,
            'eof' => $eof,
            'data' => $data,
        ];
    }

    /**
     * Buka aliran unduhan **streaming** berkas `.sql` hasil `db_dump` terakhir
     * sebuah volume dari server agent (`GET /backups/dump?volume=…&stream=1`) —
     * byte dialirkan apa adanya tanpa di-buffer di memori worker control plane.
     *
     * Agen lama yang belum mengenal `stream=1` akan menjawab dengan potongan
     * chunk lama (2xx tanpa `X-Rames-Stream: file` dan/atau `X-Rames-Eof: true`);
     * respons seperti itu **ditolak** (`AgentError::unsupported`) setelah stream
     * ditutup, supaya data chunk tidak pernah disajikan sebagai berkas utuh yang
     * terpotong. Galat domain agent (404/409/dll.) dikembalikan di kunci `error`
     * tanpa mengalirkan byte galat sebagai isi berkas.
     *
     * @return array{status:int,name:string,size:int,read:callable():?string,close:callable():void,error:?array<string,mixed>}
     * @throws AgentError transport/konfigurasi (termasuk agen lama tanpa header streaming)
     */
    public function downloadDumpStream(string $volume): array
    {
        $volume = self::assertVolumeName($volume);

        $stream = $this->short(
            'mengunduh hasil dump',
            fn (): array => $this->ctx->client->openStreamEnvelope('/backups/dump', [
                'volume' => $volume,
                'stream' => 1,
            ])
        );

        $error = $stream['error'] ?? null;
        if (is_array($error)) {
            return [
                'status' => (int) ($stream['status'] ?? 0),
                'name' => '',
                'size' => -1,
                'read' => $stream['read'],
                'close' => $stream['close'],
                'error' => $error,
            ];
        }

        $headers = is_array($stream['headers'] ?? null) ? $stream['headers'] : [];
        $isStream = strtolower(self::headerString($headers, 'X-Rames-Stream')) === 'file';
        $eof = strtolower(self::headerString($headers, 'X-Rames-Eof')) === 'true';
        if (!$isStream || !$eof) {
            ($stream['close'])();
            throw AgentError::unsupported(
                $this->label() . ': server agent belum mendukung unduhan dump streaming — '
                . 'perbarui server agent lalu coba lagi.'
            );
        }

        $name = self::headerString($headers, 'X-Rames-File');
        $size = self::headerInt($headers, 'X-Rames-Size', -1);

        return [
            'status' => (int) ($stream['status'] ?? 200),
            'name' => $name,
            'size' => $size,
            'read' => $stream['read'],
            'close' => $stream['close'],
            'error' => null,
        ];
    }

    /**
     * Unduh **seluruh** berkas `.sql` hasil `db_dump` terakhir sebuah volume di
     * server agent — hasil agregasi potongan ({@see self::downloadDumpChunk()}),
     * dibatasi {@see self::MAX_DUMP_BYTES} supaya satu permintaan tidak menahan
     * data tanpa batas (kredensial tetap tidak ikut: hanya isi berkas dump).
     *
     * @return array{name:string,bytes:int,content:string}
     * @throws RuntimeException|AgentError dump terlalu besar / belum ada / transport
     */
    public function downloadDump(string $volume, ?callable $logger = null): array
    {
        $volume = self::assertVolumeName($volume);
        $maxBytes = max(1, (int) config('deploy.volume_backup_dump_download_max_bytes', self::MAX_DUMP_BYTES));

        $content = '';
        $name = '';
        $offset = 0;

        while (true) {
            $chunk = $this->downloadDumpChunk($volume, $offset);

            if ($chunk['name'] !== '') {
                $name = (string) $chunk['name'];
            }
            $content .= $chunk['data'];
            $offset = (int) $chunk['offset'];

            if (strlen($content) > $maxBytes) {
                throw new RuntimeException(
                    "Berkas dump volume {$volume} melebihi batas unduh ({$maxBytes} byte) — "
                    . 'unduh langsung di server agent, atau gunakan strategi snapshot.'
                );
            }

            if ($chunk['eof'] === true) {
                break;
            }
        }

        if ($content === '') {
            throw new RuntimeException("Berkas dump volume {$volume} kosong — tidak ada yang bisa diunduh.");
        }

        if ($logger !== null) {
            $logger('agent', "Unduhan dump {$name} dari {$this->label()} selesai (" . strlen($content) . ' byte).');
        }

        return ['name' => $name, 'bytes' => strlen($content), 'content' => $content];
    }

    /**
     * Validasi bentuk nama volume sebelum masuk payload/HTTP (fail-fast, satu
     * sumber aturan dengan sisi agent: `VolumeStateGuard::assertVolumeName()`).
     *
     * @throws RuntimeException
     */
    public static function assertVolumeName(string $volume): string
    {
        $volume = trim($volume);
        \app\library\Backup\VolumeStateGuard::assertVolumeName($volume);

        return $volume;
    }

    /**
     * Validasi bentuk id snapshot restic sebelum masuk payload/HTTP.
     *
     * @throws RuntimeException
     */
    public static function assertSnapshotRef(string $snapshot): string
    {
        $snapshot = trim($snapshot);
        try {
            return \app\library\Backup\ResticRunner::assertSnapshotId($snapshot);
        } catch (\Throwable $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Satu header respons agent (nama kasus-tidak-peka, nilai pertama).
     *
     * @param array<string,mixed> $headers header Guzzle (`name => string[]`)
     */
    private static function headerString(array $headers, string $name): string
    {
        foreach ($headers as $key => $values) {
            if (strcasecmp((string) $key, $name) !== 0) {
                continue;
            }
            if (is_array($values)) {
                return (string) ($values[0] ?? '');
            }

            return is_scalar($values) ? (string) $values : '';
        }

        return '';
    }

    /**
     * Header numerik respons agent (default bila tidak ada/tidak masuk akal).
     *
     * @param array<string,mixed> $headers
     */
    private static function headerInt(array $headers, string $name, int $default): int
    {
        $raw = self::headerString($headers, $name);

        return is_numeric($raw) ? max(0, (int) $raw) : $default;
    }
}
