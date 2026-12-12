<?php
declare(strict_types=1);

namespace app\controller;

use app\library\Agent\AgentRuntimeSettings;
use app\library\Relocate\MigrationRepo;
use app\library\Relocate\MigrationResticConfig;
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
 *
 * Kredensial tidak pernah dicetak ke log/respons. Controller ini hanya
 * mediator: validasi/penulisan/pembacaan ada di `MigrationResticConfig` &
 * `MigrationRepo` (satu implementasi dengan jalur migrasi).
 */
class AgentResticController
{
    public function store(Request $request): Response
    {
        $payload = json_decode((string) $request->rawBody(), true);
        if (!is_array($payload)) {
            return $this->error('Payload JSON wajib diisi.', 400);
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
        $action = is_array($payload) && is_scalar($payload['action'] ?? null)
            ? strtolower(trim((string) $payload['action']))
            : '';

        if (!in_array($action, ['status', 'init'], true)) {
            return $this->error('`action` wajib `status` atau `init`.', 422);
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

                return json(['code' => 0, 'action' => 'init', 'repository' => $result['repository']]);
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
