<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Agent\AgentError;

/**
 * Pengaturan runtime **agent** yang dikelola dashboard (`POST /system/agent-settings`).
 *
 * Saat ini satu saklar: `update_allow_root` — opt-in self-update untuk
 * instalasi yang seluruhnya dijalankan sebagai root (repo + `.git` sama-sama
 * root). Agent menulisnya ke `secrets/agent-settings.env`; preflight
 * self-update membacanya ulang, sehingga berlaku **tanpa** recreate container.
 *
 * Hasil pemecahan `AgentDeployer` (facade `app\library\Deploy\AgentDeployer`).
 */
final class AgentSettingsOps extends AgentService
{
    /**
     * @param array{update_allow_root:bool} $settings
     * @return array{update_allow_root:bool}
     * @throws AgentError
     */
    public function pushSettings(array $settings): array
    {
        if (!array_key_exists('update_allow_root', $settings)) {
            throw AgentError::invalidConfig('`update_allow_root` wajib dikirim.');
        }

        $allow = (bool) $settings['update_allow_root'];

        try {
            $data = $this->short('mengirim pengaturan agent', fn (): array => $this->ctx->client->post(
                '/system/agent-settings',
                ['update_allow_root' => $allow]
            ));
            $data = $this->ok($data, 'mengirim pengaturan agent');
        } catch (AgentError $e) {
            if ($e->reason === AgentError::NOT_FOUND) {
                // Agen versi lama belum punya endpoint ini. Jangan tampilkan
                // "404 Not Found" mentah: beri jalan keluar yang bisa langsung
                // dijalankan operator (tanpa recreate lewat dashboard).
                throw AgentError::unsupported(
                    $this->label() . ': agen versi lama belum mendukung pengaturan lewat dashboard '
                    . '(endpoint `/system/agent-settings` tidak ada). Perbarui agen dari server itu '
                    . '(`git pull` + `docker compose -f docker-compose.agent.yml -p rames-agent up -d`) — atau, '
                    . 'bila update agen masih tertahan kepemilikan repo, set `UPDATE_ALLOW_ROOT=true` di '
                    . '`secrets/agent.env` lalu jalankan `./agent/install.sh` (recreate), atau perbaiki '
                    . 'kepemilikan repo (`sudo chown -R <uid>:<gid> /opt/rames-agent`).'
                );
            }

            throw $e;
        }

        $applied = $data['settings']['update_allow_root'] ?? null;

        return ['update_allow_root' => is_bool($applied) ? $applied : $allow];
    }
}
