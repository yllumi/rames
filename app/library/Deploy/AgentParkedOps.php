<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Domain\ParkedJobPayload;
use app\library\Domain\ParkedTargetPolicy;
use app\library\Domain\ParkedVhostOps;
use RuntimeException;
use Throwable;

/**
 * Transport **aksi tulis domain parkir** ke server agent (fase 5c).
 *
 * Implementasi {@see ParkedVhostOps} untuk runtime: tiap aksi menjadi **job
 * agent** (`POST /jobs`), dijalankan worker `cli/deploy.php` di server itu
 * (op `parked_*`, lihat {@see DeployWorkerLauncher::PARKED_OPS}). Dashboard
 * tidak pernah menulis Nginx, berkas konten parkir, atau menjalankan certbot di
 * host-nya sendiri untuk entri mana pun.
 *
 * Lapisan ini sengaja **tipis**: validasi penempatan (legacy read-only, target
 * wajib agent) ada di {@see ParkedTargetPolicy}, bentuk payload ada di
 * {@see ParkedJobPayload}, dan eksekusi ada di
 * {@see \app\library\Nginx\ParkedNginxOps} (sisi agent). Di sini hanya:
 * resolusi server → pemetaan payload → kirim job & tunggu hasil.
 *
 * Fail-fast **sebelum** HTTP:
 *  - gerbang versi/kapabilitas agen (`AgentVersionGate`,
 *    `AgentJobRunner::serverOpJob()`) — agen yang sudah melaporkan
 *    `capabilities` tanpa op ini ditolak `unsupported` dengan pesan jelas;
 *  - id entri & domain divalidasi ulang sebelum dikirim.
 *
 * Tanpa state lintas-request: hanya resolver + factory deployer (seam uji).
 */
final class AgentParkedOps implements ParkedVhostOps
{
    /** @var callable(array<string,mixed>):?AgentDeployer */
    private $deployerFactory;

    /**
     * @param ServerResolver|null $servers         registry server (null ⇒ bawaan)
     * @param callable|null       $deployerFactory seam uji:
     *                                             `(array $server): ?AgentDeployer` — null hasilnya berarti
     *                                             server tidak bisa dipakai sebagai agent
     */
    public function __construct(
        private readonly ?ServerResolver $servers = null,
        ?callable $deployerFactory = null,
    ) {
        $this->deployerFactory = $deployerFactory
            ?? static fn (array $server): ?AgentDeployer => AgentDeployer::forServer($server);
    }

    /**
     * Tulis/segarkan vhost entri (+ berkas konten HTML) di server agent.
     *
     * @param array<string,mixed> $entry
     * @param string|null         $html
     */
    public function write(array $entry, ?string $html): void
    {
        $this->run('parked_nginx_write', $entry, [
            ParkedJobPayload::HTML_FIELD => (string) ($html ?? ''),
        ]);
    }

    /**
     * Hapus vhost + berkas konten entri di server agent.
     *
     * @param array<string,mixed> $entry
     */
    public function remove(array $entry): void
    {
        $this->run('parked_nginx_remove', $entry);
    }

    /**
     * Terbitkan sertifikat + tulis vhost SSL di server agent; kembalikan tanggal
     * kedaluwarsa yang dilaporkan agent (bila ada).
     *
     * @param array<string,mixed> $entry
     * @param string|null         $html
     */
    public function issueSsl(array $entry, ?string $html = null): ?string
    {
        $job = $this->run('parked_ssl_issue', $entry, [
            ParkedJobPayload::HTML_FIELD => (string) ($html ?? ''),
        ]);

        $result = is_array($job['result'] ?? null) ? $job['result'] : [];
        $expires = $result['expires_at'] ?? null;

        return is_string($expires) && trim($expires) !== '' ? trim($expires) : null;
    }

    /**
     * Cabut sertifikat entri di server agent — **hanya** sertifikat; vhost
     * `_parked_{id}.conf` tidak disentuh (kontrak payload `{target, domain}`,
     * lihat {@see ParkedJobPayload::TARGET_OPS}). Vhost sudah dikelola
     * `write()`/`remove()` sebelum/sesudah revoke oleh pemanggil
     * (`ParkedDomainManager`).
     *
     * @param array<string,mixed> $entry
     */
    public function revokeSsl(array $entry): void
    {
        $this->run('parked_ssl_revoke', $entry);
    }

    /**
     * Dokumen server agent pemilik entri (resolusi + gerbang kebijakan).
     *
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     *
     * @throws RuntimeException entri legacy, server tak dikenal/bukan agent
     */
    public function serverFor(array $entry, string $action, string $context = ''): array
    {
        return ParkedTargetPolicy::resolveTarget($entry, $this->servers, $action, $context);
    }

    /**
     * Kirim satu job op domain parkir ke server pemilik entri, tunggu selesai.
     *
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $extra field payload tambahan (HTML)
     * @return array<string,mixed> rekaman job final dari agent
     *
     * @throws RuntimeException server/target/payload tidak sah, atau job gagal
     */
    private function run(string $op, array $entry, array $extra = []): array
    {
        $server = $this->serverFor($entry, $op);
        $target = ParkedJobPayload::assertTarget(
            is_scalar($entry['id'] ?? null) ? (string) $entry['id'] : ''
        );

        // Payload dibangun dari kontrak yang sama dengan yang divalidasi agent
        // (`ParkedJobPayload::entry()`), jadi kunci apa pun di luar daftar ini
        // tidak pernah ikut terkirim.
        $payload = $this->payloadFor($op, $entry, $extra);

        try {
            $deployer = ($this->deployerFactory)($server);
        } catch (Throwable $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }

        if (!$deployer instanceof AgentDeployer) {
            throw new RuntimeException(
                'Server "' . (string) ($server['id'] ?? '?')
                . '" tidak bisa dipakai sebagai server agent — aksi domain parkir dibatalkan.'
            );
        }

        return $deployer->runServerOp($op, $target, $payload);
    }

    /**
     * Payload sempit satu op (hanya field yang dikenal agent).
     *
     * Op di {@see ParkedJobPayload::TARGET_OPS} (remove/revoke) hanya membawa
     * `domain`: tidak ada mode/redirect/HTML karena agent tidak merender vhost
     * (revoke murni operasi sertifikat).
     *
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private function payloadFor(string $op, array $entry, array $extra): array
    {
        $domain = strtolower(trim(is_scalar($entry['domain'] ?? null) ? (string) $entry['domain'] : ''));
        if ($domain === '') {
            throw new RuntimeException('Entri domain parkir tanpa domain tidak bisa dikirim ke server agent.');
        }

        $payload = ['domain' => $domain];
        if (!ParkedJobPayload::needsEntry($op)) {
            return $payload;
        }

        $mode = strtolower(trim(is_scalar($entry['mode'] ?? null) ? (string) $entry['mode'] : ''));
        $payload[ParkedJobPayload::MODE_FIELD] = $mode === 'redirect' ? 'redirect' : 'html';
        if ($payload[ParkedJobPayload::MODE_FIELD] === 'redirect') {
            $payload[ParkedJobPayload::REDIRECT_TO_FIELD] = (string) (
                is_scalar($entry['redirect_to'] ?? null) ? $entry['redirect_to'] : ''
            );
            $payload[ParkedJobPayload::REDIRECT_CODE_FIELD] = (int) (
                is_scalar($entry['redirect_code'] ?? null) ? $entry['redirect_code'] : 301
            );
        }
        // Sama dengan `ParkedJobPayload::entry()` di sisi agent: penerbitan
        // selalu ber-443; op tulis lain mengikuti status entri.
        $payload[ParkedJobPayload::SSL_ACTIVE_FIELD] = match ($op) {
            'parked_ssl_issue' => true,
            default => strtolower(trim(
                is_scalar($entry['ssl_status'] ?? null) ? (string) $entry['ssl_status'] : ''
            )) === 'active',
        };

        foreach ($extra as $key => $value) {
            $payload[$key] = $value;
        }

        return $payload;
    }
}
