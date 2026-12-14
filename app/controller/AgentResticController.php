<?php
declare(strict_types=1);

namespace app\controller;

use app\library\Agent\AgentRuntimeSettings;
use app\library\Backup\VolumeBackupRepo;
use app\library\Backup\VolumeBackupResticConfig;
use app\library\Relocate\MigrationRepo;
use app\library\Relocate\MigrationResticConfig;
use Closure;
use RuntimeException;
use support\Request;
use Webman\Http\Response;

/**
 * Konfigurasi **repo restic migrasi** di sisi agent (relokasi fase 4a) —
 * dikendalikan dashboard, tanpa menyunting `secrets/agent.env` + recreate
 * container.
 *
 * Route (mode agent, di balik `AgentAuthMiddleware`):
 *  - `POST /system/restic-config` — tulis `secrets/agent-restic.env` (0600) +
 *    berkas passphrase, lalu balas ringkasan **tanpa nilai rahasia**;
 *  - `POST /system/restic-repo` — `action=status|init`: probe (`snapshots`) atau
 *    inisialisasi (`restic init`) repo memakai konfigurasi yang baru ditulis.
 *  - `POST /system/volume-restic-config` — endpoint khusus repo backup volume
 *    (`secrets/agent-volume-restic.env` + `database/restic/password`), agar
 *    control plane tidak pernah mengirim `kind=volume` ke agen lama (yang akan
 *    menuliskannya ke berkas migrasi sebelum tahu versi tidak mendukung).
 *  - `POST /system/volume-restic-repo` — `action=status|init` untuk repo volume.
 *
 * Kredensial tidak pernah dicetak ke log/respons. Controller ini hanya
 * mediator: validasi/penulisan/pembacaan ada di `MigrationResticConfig` &
 * `MigrationRepo` (satu implementasi dengan jalur migrasi).
 */
class AgentResticController
{
    /**
     * Seam uji: factory repo backup volume (tanpa Docker nyata). Produksi =
     * `new VolumeBackupRepo()`.
     *
     * @var Closure():object|null
     */
    private readonly ?Closure $volumeRepoFactory;

    /**
     * @param callable|object|null $volumeRepo        seam uji (objek atau factory)
     * @param callable|null        $volumeRepoFactory alias factory seam uji
     */
    public function __construct(
        callable|object|null $volumeRepo = null,
        ?callable $volumeRepoFactory = null,
    ) {
        $factory = $volumeRepoFactory;
        if ($factory === null && $volumeRepo !== null) {
            $factory = is_callable($volumeRepo) && !($volumeRepo instanceof VolumeBackupRepo)
                ? $volumeRepo
                : static fn (): object => $volumeRepo;
        }

        $this->volumeRepoFactory = $factory !== null ? Closure::fromCallable($factory) : null;
    }

    public function store(Request $request): Response
    {
        $payload = json_decode((string) $request->rawBody(), true);
        if (!is_array($payload)) {
            return $this->error('Payload JSON wajib diisi.', 400);
        }

        $kind = $this->kindFrom($payload);
        if ($kind === null) {
            return $this->error('`kind` wajib `migration` atau `volume`.', 422);
        }
        if ($kind === 'volume') {
            return $this->applyVolumeConfig($payload);
        }

        try {
            $config = MigrationResticConfig::normalize($payload);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        if ($config['repository'] === '') {
            return $this->error('`repository` wajib diisi.', 422);
        }

        $passwordFile = MigrationResticConfig::passwordFilePath();
        $hasPasswordFile = is_file($passwordFile) && filesize($passwordFile) > 0;
        if ($config['passphrase'] === '' && !$hasPasswordFile) {
            return $this->error('`passphrase` wajib diisi untuk pertama kali (berkas passphrase belum ada).', 422);
        }

        try {
            if ($config['passphrase'] !== '') {
                MigrationResticConfig::writeFile($passwordFile, $config['passphrase'] . "\n");
            }

            MigrationResticConfig::writeFile(
                MigrationResticConfig::filePath(),
                MigrationResticConfig::renderEnv($config, $passwordFile)
            );
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 500);
        }

        return json([
            'code' => 0,
            'config' => MigrationResticConfig::publicView([
                'repository' => $config['repository'],
                'region' => $config['region'],
                'access_key_id' => $config['access_key_id'],
                'secret_access_key' => $config['secret_access_key'],
                'passphrase' => $config['passphrase'] !== '' ? $config['passphrase'] : 'existing',
                'updated_at' => date('c'),
            ]),
        ]);
    }

    public function repo(Request $request): Response
    {
        $payload = json_decode((string) $request->rawBody(), true);
        $data = is_array($payload) ? $payload : [];

        $kind = $this->kindFrom($data);
        if ($kind === null) {
            return $this->error('`kind` wajib `migration` atau `volume`.', 422);
        }

        $action = is_array($payload) && is_scalar($payload['action'] ?? null)
            ? strtolower(trim((string) $payload['action']))
            : '';

        if (!in_array($action, ['status', 'init'], true)) {
            return $this->error('`action` wajib `status` atau `init`.', 422);
        }

        if ($kind === 'volume') {
            return $this->repoVolumeAction($action);
        }

        $repo = new MigrationRepo();

        try {
            if ($action === 'init') {
                try {
                    $result = $repo->initialize();
                } catch (RuntimeException $e) {
                    // Repo yang sudah ada = keadaan yang diinginkan; restic
                    // menolak init ganda dengan pesan ini.
                    if (stripos($e->getMessage(), 'already initialized') !== false
                        || stripos($e->getMessage(), 'already exists') !== false
                    ) {
                        $result = ['repository' => $repo->repository(), 'initialized' => true];
                    } else {
                        throw $e;
                    }
                }

                // Probe setelah init (atau repo sudah ada) agar kredensial/repo
                // benar-benar terverifikasi dan jumlah snapshot ikut dilaporkan.
                $probe = $repo->probe();

                return json([
                    'code' => 0,
                    'action' => 'init',
                    'repository' => $probe['repository'] ?? $result['repository'],
                    'snapshots' => (int) ($probe['snapshots'] ?? 0),
                ]);
            }

            $result = $repo->probe();

            return json([
                'code' => 0,
                'action' => 'status',
                'repository' => $result['repository'],
                'snapshots' => $result['snapshots'],
            ]);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    /**
     * `POST /system/volume-restic-config` — endpoint khusus konfigurasi repo
     * backup volume. Agen lama yang belum mengenal route ini menjawab 404 tanpa
     * efek samping (tidak menyentuh `secrets/agent-restic.env`).
     */
    public function storeVolume(Request $request): Response
    {
        $payload = json_decode((string) $request->rawBody(), true);
        if (!is_array($payload)) {
            return $this->error('Payload JSON wajib diisi.', 400);
        }

        return $this->applyVolumeConfig($payload);
    }

    /**
     * `POST /system/volume-restic-repo` — probe/inisialisasi repo backup volume
     * (`action=status|init`).
     */
    public function repoVolume(Request $request): Response
    {
        $payload = json_decode((string) $request->rawBody(), true);
        $data = is_array($payload) ? $payload : [];

        $action = is_scalar($data['action'] ?? null)
            ? strtolower(trim((string) $data['action']))
            : '';

        if (!in_array($action, ['status', 'init'], true)) {
            return $this->error('`action` wajib `status` atau `init`.', 422);
        }

        return $this->repoVolumeAction($action);
    }

    /**
     * Simpan konfigurasi repo backup volume (`kind=volume` atau endpoint
     * volume khusus), lalu langsung
     * inisialisasi (idempoten) + probe untuk memastikan kredensial/repo dapat
     * diakses. Gagal init/probe ⇒ berkas permanen dikembalikan seperti semula.
     *
     * @param array<string,mixed> $payload
     */
    private function applyVolumeConfig(array $payload): Response
    {
        try {
            $config = VolumeBackupResticConfig::normalize($payload);
        } catch (RuntimeException $e) {
            return $this->error($this->redact($e->getMessage(), $payload), 422);
        }

        if ($config['repository'] === '') {
            return $this->error('`repository` wajib diisi.', 422);
        }

        $envPath = VolumeBackupResticConfig::filePath();
        $passwordFile = VolumeBackupResticConfig::passwordFilePath();
        $hasPasswordFile = is_file($passwordFile) && filesize($passwordFile) > 0;
        if ($config['passphrase'] === '' && !$hasPasswordFile) {
            return $this->error('`passphrase` wajib diisi untuk pertama kali (berkas passphrase belum ada).', 422);
        }

        $previousEnv = $this->snapshotFile($envPath);
        $previousPassword = $this->snapshotFile($passwordFile);

        try {
            if ($config['passphrase'] !== '') {
                VolumeBackupResticConfig::writeFile($passwordFile, $config['passphrase'] . "\n");
            }

            VolumeBackupResticConfig::writeFile(
                $envPath,
                VolumeBackupResticConfig::renderEnv($config, $passwordFile)
            );
        } catch (RuntimeException $e) {
            $this->rollbackVolumeFiles($envPath, $passwordFile, $previousEnv, $previousPassword);

            return $this->error($this->redact($e->getMessage(), $config), 500);
        }

        try {
            $repo = $this->volumeRepo();
            $this->initializeVolumeRepo($repo);
            $probe = $repo->probe();
        } catch (\Throwable $e) {
            $this->rollbackVolumeFiles($envPath, $passwordFile, $previousEnv, $previousPassword);

            if ($e instanceof RuntimeException || $e instanceof \InvalidArgumentException) {
                return $this->error($this->redact($e->getMessage(), $config), 422);
            }

            throw $e;
        }

        $effectivePassphrase = $config['passphrase'];
        if ($effectivePassphrase === '' && is_file($passwordFile)) {
            $rawPassword = @file_get_contents($passwordFile);
            $effectivePassphrase = is_string($rawPassword) ? trim($rawPassword) : '';
        }

        return json([
            'code' => 0,
            'config' => VolumeBackupResticConfig::publicView([
                'repository' => $config['repository'],
                'region' => $config['region'],
                'access_key_id' => $config['access_key_id'],
                'secret_access_key' => $config['secret_access_key'],
                'passphrase' => $effectivePassphrase,
                'updated_at' => date('c'),
            ]),
            'action' => 'init',
            'repository' => $probe['repository'] ?? $config['repository'],
            'snapshots' => (int) ($probe['snapshots'] ?? 0),
        ]);
    }

    private function repoVolumeAction(string $action): Response
    {
        try {
            $repo = $this->volumeRepo();

            if ($action === 'init') {
                $this->initializeVolumeRepo($repo);
                $probe = $repo->probe();

                return json([
                    'code' => 0,
                    'action' => 'init',
                    'repository' => $probe['repository'] ?? $repo->repository(),
                    'snapshots' => (int) ($probe['snapshots'] ?? 0),
                ]);
            }

            $probe = $repo->probe();

            return json([
                'code' => 0,
                'action' => 'status',
                'repository' => $probe['repository'] ?? $repo->repository(),
                'snapshots' => (int) ($probe['snapshots'] ?? 0),
            ]);
        } catch (\InvalidArgumentException|RuntimeException $e) {
            return $this->error($this->redact($e->getMessage(), []), 422);
        }
    }

    /**
     * `kind` opsional: absen/kosong = `migration`; selain `migration`/`volume`
     * ⇒ null (pemanggil membalas 422).
     *
     * @param array<string,mixed> $payload
     */
    private function kindFrom(array $payload): ?string
    {
        if (!array_key_exists('kind', $payload) || $payload['kind'] === null) {
            return 'migration';
        }
        if (!is_scalar($payload['kind'])) {
            return null;
        }
        $kind = strtolower(trim((string) $payload['kind']));
        if ($kind === '') {
            return 'migration';
        }

        return in_array($kind, ['migration', 'volume'], true) ? $kind : null;
    }

    private function volumeRepo(): object
    {
        if ($this->volumeRepoFactory === null) {
            return new VolumeBackupRepo();
        }

        $repo = ($this->volumeRepoFactory)();
        if (!is_object($repo)) {
            throw new RuntimeException('Factory repo backup volume tidak mengembalikan objek.');
        }

        return $repo;
    }

    /**
     * `restic init` idempoten: repo yang sudah ada ("already initialized" /
     * "already exists") dianggap sukses.
     */
    private function initializeVolumeRepo(object $repo): void
    {
        try {
            $repo->initialize();
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
            if (stripos($message, 'already initialized') === false
                && stripos($message, 'already exists') === false
            ) {
                throw $e;
            }
        }
    }

    /**
     * @return array{exists:bool,content:string}
     */
    private function snapshotFile(string $path): array
    {
        if (!is_file($path)) {
            return ['exists' => false, 'content' => ''];
        }
        $raw = @file_get_contents($path);

        return ['exists' => true, 'content' => is_string($raw) ? $raw : ''];
    }

    /**
     * Pulihkan berkas env/passphrase ke keadaan sebelumnya (hapus bila
     * sebelumnya tidak ada) + bersihkan sisa berkas temp.
     *
     * @param array{exists:bool,content:string} $previousEnv
     * @param array{exists:bool,content:string} $previousPassword
     */
    private function rollbackVolumeFiles(
        string $envPath,
        string $passwordFile,
        array $previousEnv,
        array $previousPassword,
    ): void {
        $this->cleanupTmp($envPath);
        $this->cleanupTmp($passwordFile);
        $this->restoreFile($envPath, $previousEnv);
        $this->restoreFile($passwordFile, $previousPassword);
    }

    /**
     * @param array{exists:bool,content:string} $previous
     */
    private function restoreFile(string $path, array $previous): void
    {
        if (!$previous['exists']) {
            if (is_file($path)) {
                @unlink($path);
            }

            return;
        }

        try {
            VolumeBackupResticConfig::writeFile($path, $previous['content']);
        } catch (\Throwable) {
            @file_put_contents($path, $previous['content']);
            @chmod($path, 0600);
        }
    }

    private function cleanupTmp(string $path): void
    {
        foreach (glob($path . '.tmp-*') ?: [] as $tmp) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Hapus nilai rahasia dari pesan galat sebelum dikembalikan ke control
     * plane/UI.
     *
     * @param array<string,mixed> $context
     */
    private function redact(string $message, array $context): string
    {
        $secrets = [];
        foreach ([
            'secret_access_key',
            'restic_secret_access_key',
            'access_key_id',
            'restic_access_key_id',
            'passphrase',
            'restic_passphrase',
        ] as $key) {
            if (!isset($context[$key]) || !is_scalar($context[$key])) {
                continue;
            }
            $value = trim((string) $context[$key]);
            if ($value !== '') {
                $secrets[$value] = true;
            }
        }
        if ($secrets === []) {
            return $message;
        }

        $needles = array_keys($secrets);
        usort($needles, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return str_replace($needles, '***', $message);
    }

    /**
     * `POST /system/agent-settings` — pengaturan runtime agent yang dikelola
     * dashboard. Implementasi pertama: `update_allow_root` (opt-in self-update
     * pada instalasi root). Berkas `secrets/agent-settings.env` dibaca ulang
     * tiap preflight, jadi berlaku tanpa recreate container.
     */
    public function settings(Request $request): Response
    {
        $payload = json_decode((string) $request->rawBody(), true);
        if (!is_array($payload) || !array_key_exists('update_allow_root', $payload)) {
            return $this->error('`update_allow_root` wajib diisi (boolean).', 422);
        }

        $raw = $payload['update_allow_root'];
        if (!is_bool($raw) && !is_int($raw) && !is_string($raw)) {
            return $this->error('`update_allow_root` wajib boolean.', 422);
        }

        $allow = is_bool($raw)
            ? $raw
            : in_array(strtolower(trim((string) $raw)), ['1', 'true', 'on', 'yes', 'ya'], true);

        try {
            AgentRuntimeSettings::writeUpdateAllowRoot($allow);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 500);
        }

        return json([
            'code' => 0,
            'settings' => ['update_allow_root' => $allow],
        ]);
    }

    private function error(string $message, int $status): Response
    {
        return json(['code' => 1, 'error' => $message])->withStatus($status);
    }
}
