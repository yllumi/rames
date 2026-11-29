<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Agent\AgentArtifactPackager;
use app\library\Agent\AgentClient;
use app\library\Agent\AgentError;
use RuntimeException;

/**
 * Konteks `readonly` yang dibagi semua operasi agent (`kind=agent`).
 *
 * Hasil pemecahan `AgentDeployer` (facade `app\library\Deploy\AgentDeployer`):
 * server, klien agent, batas waktu/polling, pemaket artefak, direktori sementara
 * proxy Adminer, dan seam uji `sleep`/`clock` hidup di sini supaya kelas domain
 * tidak menyimpan state sendiri.
 */
final class AgentContext
{
    /** Bentuk job id / id app yang boleh masuk path URL (anti path traversal). */
    public const ID_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/';

    /**
     * @param array<string,mixed> $server dokumen server (identitas pesan galat + sanitasi token)
     * @param AgentClient         $client klien agent (disuntikkan; seam uji)
     * @param int                 $timeout batas total waktu satu job (detik)
     * @param int                 $pollIntervalMs interval polling (ms)
     * @param \Closure(int):void  $sleep seam uji: `(int $microseconds): void`
     * @param \Closure():float    $clock seam uji: `(): float` detik (monoton naik)
     * @param AgentArtifactPackager $packager pemaket artefak app
     * @param string|null         $adminerTempDir direktori berkas sementara proxy Adminer
     */
    public function __construct(
        public readonly array $server,
        public readonly AgentClient $client,
        public readonly int $timeout,
        public readonly int $pollIntervalMs,
        public readonly \Closure $sleep,
        public readonly \Closure $clock,
        public readonly AgentArtifactPackager $packager,
        public readonly ?string $adminerTempDir,
    ) {}

    /** Label server untuk pesan galat (nama + id) — pola `DeployerFactory::label()`. */
    public function label(): string
    {
        $name = trim((string) ($this->server['name'] ?? ''));
        $id = trim((string) ($this->server['id'] ?? ''));
        if ($name !== '' && $id !== '') {
            return "Server \"{$name}\" ({$id})";
        }
        if ($name !== '') {
            return "Server \"{$name}\"";
        }

        return $id !== '' ? "Server ({$id})" : 'Server tanpa id';
    }

    /**
     * Sanitasi pesan lewat **satu pintu** {@see AgentError::sanitizeForServer()}:
     * token, header `Authorization`, signature, **blok PEM**, dan identitas server
     * (`base_url`/host internal) dibuang. Label server (`Server "nama" (id)`) tetap
     * di luar sanitasi — ia memang identitas yang dibutuhkan admin di pesan galat.
     *
     * Dipakai untuk pesan galat maupun baris log yang diteruskan ke logger worker.
     * Jangan kembali ke `AgentError::sanitize()` saja: di sana blok PEM (mis. dari
     * galat TLS/`open_ssl`) dan host internal agent masih bisa lolos ke wizard/log.
     */
    public function sanitize(string $message): string
    {
        return AgentError::sanitizeForServer($message, $this->server);
    }

    /**
     * Id app di store agent (= id control plane, lihat `AgentAppProjection`).
     *
     * @param array<string,mixed> $app
     * @throws RuntimeException app tanpa id tidak bisa dikirim ke agent
     */
    public function appId(array $app): string
    {
        $id = is_scalar($app['id'] ?? null) ? trim((string) $app['id']) : '';
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new RuntimeException(
                $this->label() . ': app tanpa `id` yang sah tidak bisa dijalankan di server agent.'
            );
        }

        return $id;
    }

    /** Waktu sekarang (detik) dari seam `clock` — sumber deadline/backoff. */
    public function now(): float
    {
        return ($this->clock)();
    }

    /** Tidur lewat seam `sleep` (mikrodetik) — tanpa `usleep` langsung. */
    public function pause(int $microseconds): void
    {
        ($this->sleep)($microseconds);
    }

    /** Bentuk id job/app yang sah (satu sumber {@see AgentContext::ID_PATTERN}). */
    public static function isValidId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, trim($id)) === 1;
    }
}
