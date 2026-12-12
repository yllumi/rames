<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Agent\AgentError;

/**
 * Terminal interaktif, perintah one-shot, dan log container **di server agent**
 * (`POST /terminal/*`, `GET /apps/{id}/logs`).
 *
 * Hasil pemecahan `AgentDeployer` (facade `app\library\Deploy\AgentDeployer`):
 * seluruh I/O ke agent lewat `AgentClient`, tanpa state lintas-pemakaian.
 */
final class AgentTerminalOps extends AgentService
{
    /**
     * Batas ukuran teks log per respons (byte). **Satu sumber** kontrak ini:
     * sisi agent (`AgentLogController`) memotong ke plafon yang sama, dan control
     * plane memotong lagi sebagai jaring pengaman supaya satu respons tidak
     * pernah menahan memori worker tanpa batas.
     */
    public const MAX_LOG_BYTES = 1048576;

    /** Bentuk nama token sesi terminal (pola yang dibuat `DockerExec::open()`). */
    private const TOKEN_PATTERN = '/^[a-f0-9]{32}$/';

    /**
     * Log container app **dari agent** (`GET /apps/{id}/logs`) — Docker Engine
     * host control plane tidak pernah dibaca untuk app server agent.
     *
     * @param array<string,mixed> $app
     * @throws AgentError
     */
    public function containerLogs(array $app, string $container, int $tail, bool $timestamps = true): string
    {
        $id = $this->appId($app);
        $data = $this->short('membaca log container', fn (): array => $this->ctx->client->getWithQuery(
            '/apps/' . rawurlencode($id) . '/logs',
            [
                'container' => $container,
                'tail' => $tail,
                'timestamps' => $timestamps ? 1 : 0,
            ]
        ));
        $data = $this->ok($data, 'membaca log container');

        $payload = $data['data'] ?? null;
        $text = is_array($payload) ? (string) ($payload['text'] ?? '') : '';
        if (strlen($text) > self::MAX_LOG_BYTES) {
            $text = substr($text, -self::MAX_LOG_BYTES);
        }

        return $text;
    }

    /**
     * `POST /terminal/open` — buka sesi shell interaktif **di server agent**
     * (sesi hidup di sana; control plane hanya memegang token).
     *
     * @param array<string,mixed>   $app
     * @param array{shell?:string,user?:string} $opts
     * @return array{token:string,pid:int,shell:string,user:string,container:string}
     * @throws AgentError
     */
    public function terminalOpen(array $app, string $container, array $opts): array
    {
        $id = $this->appId($app);
        $data = $this->short('membuka sesi terminal', fn (): array => $this->ctx->client->post('/terminal/open', [
            'app_id' => $id,
            'container' => $container,
            'shell' => (string) ($opts['shell'] ?? ''),
            'user' => (string) ($opts['user'] ?? ''),
        ]));
        $data = $this->ok($data, 'membuka sesi terminal');

        $session = $data['data'] ?? null;
        if (!is_array($session)) {
            throw new AgentError(
                $this->label() . ': agent tidak mengembalikan data sesi terminal.',
                AgentError::BAD_RESPONSE
            );
        }

        $token = trim((string) ($session['token'] ?? ''));
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            throw new AgentError(
                $this->label() . ': agent tidak mengembalikan token sesi terminal yang sah.',
                AgentError::BAD_RESPONSE
            );
        }

        // Whitelist field (bukan salin lalu hapus): hanya yang dipakai UI.
        return [
            'token' => $token,
            'pid' => (int) ($session['pid'] ?? 0),
            'shell' => (string) ($session['shell'] ?? ''),
            'user' => (string) ($session['user'] ?? ''),
            'container' => (string) ($session['container'] ?? $container),
        ];
    }

    /**
     * `POST /terminal/{token}/input` — kirim input keyboard/resize ke sesi yang
     * hidup di agent.
     *
     * @param array<string,mixed> $app
     * @throws AgentError
     */
    public function terminalInput(array $app, string $token, string $data): void
    {
        $id = $this->appId($app);
        $data = $this->short('mengirim input terminal', fn (): array => $this->ctx->client->post(
            '/terminal/' . $this->tokenRef($token) . '/input',
            ['app_id' => $id, 'data' => $data]
        ));

        $this->ok($data, 'mengirim input terminal');
    }

    /**
     * `POST /terminal/{token}/close` — tutup sesi **di agent** (hanya jalur ini
     * yang menutup sesi; koneksi stream yang drop tidak pernah menutupnya).
     *
     * @param array<string,mixed> $app
     * @throws AgentError
     */
    public function terminalClose(array $app, string $token): void
    {
        $id = $this->appId($app);
        $data = $this->short('menutup sesi terminal', fn (): array => $this->ctx->client->post(
            '/terminal/' . $this->tokenRef($token) . '/close',
            ['app_id' => $id]
        ));

        $this->ok($data, 'menutup sesi terminal');
    }

    /**
     * `GET /terminal/{token}/stream` — aliran output sesi dari agent, sudah
     * terhubung & **tidak** di-buffer (dibaca bertahap oleh controller lewat
     * `Workerman\Timer`).
     *
     * `close()` pada handle hanya menutup socket upstream; sesi di agent tetap
     * hidup sampai `terminalClose()` / TTL-nya sendiri (aturan repo: koneksi
     * SSE drop ≠ sesi berakhir, supaya `EventSource` boleh menyambung ulang).
     *
     * @param array<string,mixed> $app
     * @return array{status:int,headers:array<string,string>,read:callable():?string,close:callable():void}
     * @throws AgentError
     */
    public function terminalStream(array $app, string $token): array
    {
        $id = $this->appId($app);

        return $this->short('membuka aliran terminal', fn (): array => $this->ctx->client->openStream(
            '/terminal/' . $this->tokenRef($token) . '/stream',
            ['app_id' => $id]
        ));
    }

    /**
     * `POST /terminal/run` — jalankan **satu perintah (one-shot, non-interaktif)**
     * di container app yang hidup **di server agent**, lalu kembalikan hasilnya
     * (kode keluar, stdout, stderr) ke control plane.
     *
     * Ini mekanisme yang **sama** dengan jalur lokal (`DockerExec::runCommand()`
     * di server itu) — bukan sesi terminal interaktif: tanpa FIFO/PTY, output
     * dibatasi `timeout`, dan tidak ada sesi yang tertinggal di agent.
     *
     * `timeout` dibatasi **anggaran HTTP** klien agent (`AgentClient` ≤30 s,
     * aturan repo #7): satu panggilan tidak boleh menggantung melewati timeout
     * klien. Nilai lebih besar dipangkas (dan `timedOut` dari container tetap
     * dilaporkan apa adanya), sedangkan `timeout <= 0` memakai anggaran penuh.
     *
     * @param array<string,mixed> $app
     * @return array{code:int,stdout:string,stderr:string,timedOut:bool}
     * @throws AgentError koneksi/HTTP ke agent atau container tidak dikenali
     */
    public function runCommand(
        array $app,
        string $container,
        string $command,
        int $timeout = 0,
        string $user = '',
    ): array {
        $id = $this->appId($app);

        $budget = max(1, $this->ctx->client->timeout() - 5);
        $timeout = $timeout > 0 ? min($timeout, $budget) : $budget;

        $data = $this->short('menjalankan perintah di container', fn (): array => $this->ctx->client->post('/terminal/run', [
            'app_id' => $id,
            'container' => $container,
            'command' => $command,
            'timeout' => $timeout,
            'user' => $user,
        ]));
        $data = $this->ok($data, 'menjalankan perintah di container');

        $payload = $data['data'] ?? null;
        if (!is_array($payload)) {
            throw AgentError::badResponse(
                $this->label() . ': agent tidak mengembalikan hasil perintah (kontrak: `{code:0,data:{code,stdout,stderr,timedOut}}`).'
            );
        }

        return [
            'code' => (int) ($payload['code'] ?? 0),
            'stdout' => (string) ($payload['stdout'] ?? ''),
            'stderr' => (string) ($payload['stderr'] ?? ''),
            'timedOut' => (bool) ($payload['timedOut'] ?? false),
        ];
    }

    /**
     * Token sesi terminal dari controller — dibatasi polanya sebelum masuk URL
     * (anti path traversal), tanpa memanggil agent.
     *
     * @throws AgentError bentuk token tidak sah (permintaan pemanggil, bukan respons agent)
     */
    private function tokenRef(string $token): string
    {
        $token = trim($token);
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            throw new AgentError(
                $this->label() . ': token sesi terminal tidak sah.',
                AgentError::BAD_RESPONSE
            );
        }

        return $token;
    }
}
