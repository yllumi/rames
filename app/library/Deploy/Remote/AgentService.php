<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Agent\AgentError;

/**
 * Basis kelas domain operasi agent: satu `AgentContext` + helper bersama.
 *
 * Hasil pemecahan `AgentDeployer` (facade `app\library\Deploy\AgentDeployer`).
 * Hanya berisi helper yang dipakai lintas kelas domain (`label`, `sanitize`,
 * `appId`, `short`, `ok`, `assertContainer`); tanpa state mutable.
 */
abstract class AgentService
{
    /**
     * Bentuk nama container yang boleh dikirim ke agent (huruf/angka, `_`, `.`,
     * `-`; tanpa spasi/slash) — anti path/argumen injection sebelum HTTP.
     */
    public const CONTAINER_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$/';

    public function __construct(protected readonly AgentContext $ctx) {}

    /** Label server untuk pesan galat — {@see AgentContext::label()}. */
    protected function label(): string
    {
        return $this->ctx->label();
    }

    /** Sanitasi pesan lewat satu pintu — {@see AgentContext::sanitize()}. */
    protected function sanitize(string $message): string
    {
        return $this->ctx->sanitize($message);
    }

    /** Id app di store agent — {@see AgentContext::appId()}. */
    protected function appId(array $app): string
    {
        return $this->ctx->appId($app);
    }

    /**
     * Bungkus **panggilan pendek** ke agent (log/terminal ≤30 s): galat transport
     * diberi identitas server + disanitasi (`AgentError` sudah merahasiakan token,
     * `sanitize()` menutup sisanya) sehingga pemanggil tidak perlu tahu detailnya.
     *
     * @template T
     * @param callable():T $call
     * @return T
     * @throws AgentError
     */
    protected function short(string $what, callable $call): mixed
    {
        try {
            return $call();
        } catch (AgentError $e) {
            throw new AgentError(
                $this->label() . ': gagal ' . $what . ' di server agent: ' . $this->sanitize($e->getMessage()),
                $e->reason
            );
        }
    }

    /**
     * Respons JSON endpoint terminal agent (konvensi dashboard `{code,msg}` —
     * sesi tidak ada ⇒ `code:404` dengan HTTP 200, sama seperti jalur lokal).
     * `code != 0` ⇒ `AgentError` dengan reason yang setara supaya controller bisa
     * meneruskan kode yang benar (404 tetap 404).
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     * @throws AgentError
     */
    protected function ok(array $data, string $what): array
    {
        $code = (int) ($data['code'] ?? 0);
        if ($code === 0) {
            return $data;
        }

        $message = trim((string) ($data['msg'] ?? $data['error'] ?? ''));
        if ($message === '') {
            $message = 'agent tidak menyertakan pesan';
        }

        throw new AgentError(
            $this->label() . ': ' . $what . ' ditolak agent: ' . $this->sanitize($message),
            match ($code) {
                404 => AgentError::NOT_FOUND,
                400 => AgentError::BAD_RESPONSE,
                default => AgentError::SERVER_ERROR,
            }
        );
    }

    /**
     * Nama container yang boleh dikirim ke agent (bentuk + keanggotaan sudah
     * diputuskan `containerRef()` di control plane; ini jaring terakhir).
     *
     * @throws AgentError bentuk nama container tidak sah
     */
    protected function assertContainer(string $container): string
    {
        if (preg_match(self::CONTAINER_PATTERN, $container) !== 1) {
            throw new AgentError($this->label() . ': nama container tidak sah.', AgentError::BAD_RESPONSE);
        }

        return $container;
    }
}
