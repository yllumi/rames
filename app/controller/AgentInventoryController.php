<?php
declare(strict_types=1);

namespace app\controller;

use app\library\Agent\AgentInventory;
use app\library\Docker\DockerClient;
use support\Request;
use Webman\Http\Response;

/**
 * Inventaris project compose **sisi agent** (fase 3 relokasi dashboard):
 *
 * ```
 * GET /inventory/apps → {code:0,data:{projects:[{project,working_dir,config_files,containers,state}],truncated:bool}}
 * ```
 *
 * Dipakai control plane (`cli/relocate.php inventory` ⇒ `AgentDeployer::appInventory()`)
 * untuk melihat project compose yang **sudah berjalan** di server ini sebelum
 * app-nya di-*claim*. Route hanya terdaftar di mode `agent` dan otomatis
 * tertutup `AgentAuthMiddleware` (token + timestamp + nonce + signature) —
 * tanpa sesi/CSRF, bukan UI.
 *
 * Kontrak yang dijaga kelas ini:
 *  - sumbernya **Engine server ini** lewat {@see AgentInventory} /
 *    {@see \app\library\Docker\ComposeDiscovery} (satu sumber aturan penemuan &
 *    eksklusi project Rames);
 *  - respons **hanya** metadata project: tanpa nilai env, token, PEM, atau isi
 *    container;
 *  - kegagalan Engine ⇒ **502** envelope JSON (`{code:1,reason:'engine_failed'}`),
 *    bukan halaman galat — control plane tetap bisa menampilkan sebabnya.
 *
 * Controller hanya mediator (tanpa logika bisnis), stateless (seam uji
 * nullable), tanpa `session()`/`request()` di konstruktor.
 */
class AgentInventoryController
{
    private ?DockerClient $docker;

    /**
     * @param DockerClient|null $docker Engine API server ini (seam uji; null ⇒ bawaan)
     */
    public function __construct(?DockerClient $docker = null)
    {
        $this->docker = $docker;
    }

    /**
     * `GET /inventory/apps` — daftar project compose server ini (maks
     * {@see AgentInventory::MAX_PROJECTS}, `truncated` menandai pemotongan).
     */
    public function apps(Request $request): Response
    {
        try {
            $data = $this->inventory()->projects();
        } catch (\Throwable) {
            // Pesan Engine tidak pernah digemakan: ia bisa memuat path host.
            return $this->error(
                'Gagal membaca inventaris project compose dari Docker Engine di server agent.',
                'engine_failed',
                502
            );
        }

        return json(['code' => 0, 'data' => $data]);
    }

    /** Inventaris project (seam uji: Engine API dapat disuntikkan). */
    private function inventory(): AgentInventory
    {
        return new AgentInventory($this->docker);
    }

    /** Respons galat seragam (`code:1`), pola `AgentDockerController::error()`. */
    private function error(string $message, string $reason, int $status): Response
    {
        return json(['code' => 1, 'error' => $message, 'reason' => $reason])->withStatus($status);
    }
}
