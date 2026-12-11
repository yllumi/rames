<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Relocate\MigrationRepo;
use app\library\Update\AgentVersionGate;
use InvalidArgumentException;

/**
 * Migrasi data app antar-server **di server agent** (relokasi fase 4a).
 *
 * Dua op app-scoped:
 *  - `migration_push` — backup volume project + (opsional) berkas bind direktori
 *    app ke repo restic migrasi **server itu**;
 *  - `migration_pull` — restore snapshot migrasi ke volume/berkas yang **sudah
 *    dibuat deploy target** (tidak membuat volume, tidak men-start container).
 *
 * Payload job hanya `migration_id` + `include_files` + `include_volumes` +
 * `include_app_dir` (+ dokumen app dari control plane): **tanpa kredensial** —
 * passphrase & kredensial S3 dibaca dari environment/berkas server agent.
 * `include_volumes` (default true) memungkinkan snapshot **berkas saja** (mis.
 * `localize` di host yang sama, volume lama tetap dipakai). `include_app_dir`
 * (default false) memperluas cakupan berkas dari daftar bind menjadi **seluruh
 * direktori app** — dibutuhkan `localize` karena root app agent ≠ root app lokal
 * pada host yang sama. Hasil mesin (daftar snapshot) dikembalikan lewat field
 * `result` rekaman job (lihat `cli/deploy.php`).
 *
 * **Kompatibilitas agen lama:** worker agen yang belum membaca `include_volumes`
 * akan tetap mem-backup volume (payload tetap sah karena field opsional). Itu
 * hanya snapshot berlebih — tidak ada penghapusan volume dan tidak ada data yang
 * berubah; gate capability `migration_push` tetap fail-closed. Agen yang belum
 * membaca `include_app_dir` mengabaikannya dan mengembalikan `status: skipped`;
 * pemanggil (`localize`) yang **wajib** mendeteksinya (`assertFilesTransferred`)
 * karena hasilnya direktori app lokal kosong. Dicatat untuk Docs Architect, bukan
 * alasan menambah gate versi baru di sini.
 */
final class AgentMigrationOps extends AgentService
{
    public const OP_PUSH = 'migration_push';
    public const OP_PULL = 'migration_pull';

    public function __construct(AgentContext $ctx, private readonly AgentJobRunner $jobs)
    {
        parent::__construct($ctx);
    }

    /**
     * Kirim data app ke repo migrasi (job `migration_push`).
     *
     * @param array<string,mixed> $app
     * @return array{volumes:array<int,array<string,mixed>>,files:array<string,mixed>}
     * @throws InvalidArgumentException id migrasi tidak sah
     * @throws \app\library\Agent\AgentError / \RuntimeException job gagal
     */
    public function migrationPush(
        array $app,
        string $migrationId,
        bool $includeFiles,
        ?callable $logger = null,
        bool $includeVolumes = true,
        bool $includeAppDir = false,
    ): array {
        return $this->run(self::OP_PUSH, $app, $migrationId, $includeFiles, $logger, $includeVolumes, $includeAppDir);
    }

    /**
     * Pulihkan data app dari repo migrasi (job `migration_pull`).
     *
     * @param array<string,mixed> $app
     * @return array{volumes:array<int,array<string,mixed>>,files:array<string,mixed>}
     */
    public function migrationPull(
        array $app,
        string $migrationId,
        bool $includeFiles,
        ?callable $logger = null,
        bool $includeVolumes = true,
        bool $includeAppDir = false,
    ): array {
        return $this->run(self::OP_PULL, $app, $migrationId, $includeFiles, $logger, $includeVolumes, $includeAppDir);
    }

    /**
     * @param array<string,mixed> $app
     * @return array{volumes:array<int,array<string,mixed>>,files:array<string,mixed>}
     */
    private function run(
        string $op,
        array $app,
        string $migrationId,
        bool $includeFiles,
        ?callable $logger,
        bool $includeVolumes,
        bool $includeAppDir,
    ): array {
        try {
            $migrationId = MigrationRepo::assertMigrationId($migrationId);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException($this->label() . ': ' . $e->getMessage(), 0, $e);
        }

        AgentVersionGate::assertCompatible($this->ctx->server, $op);

        $job = $this->jobs->dataJob($op, $app, $logger, [
            'migration_id' => $migrationId,
            'include_files' => $includeFiles,
            'include_volumes' => $includeVolumes,
            'include_app_dir' => $includeAppDir,
        ]);

        $result = is_array($job['result'] ?? null) ? $job['result'] : [];

        return [
            'volumes' => is_array($result['volumes'] ?? null) ? $result['volumes'] : [],
            'files' => is_array($result['files'] ?? null) ? $result['files'] : [],
        ];
    }
}
