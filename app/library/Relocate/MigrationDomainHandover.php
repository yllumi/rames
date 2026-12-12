<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Deploy\ServerResolver;
use app\library\Domain\OldDomainRedirector;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use Closure;

/**
 * Handover domain lama setelah migrasi **sukses**: hapus vhost app di server
 * sumber lalu buat entri Domain Parkir redirect 301 domain lama → domain baru.
 *
 * Urutan: hapus vhost app lama di server sumber (agar tidak ada dua
 * `server_name`) → redirect parkir. Hanya untuk server sumber `kind=agent`;
 * sumber lokal tidak boleh menyentuh Nginx host dashboard (warning).
 * Best-effort: semua kegagalan menjadi `warnings[]` pada ringkasan, tidak
 * pernah melempar dan tidak mengubah status migrasi. Tanpa state lintas
 * pemakaian dan tanpa token/secret pada pesan.
 */
final class MigrationDomainHandover
{
    private readonly MigrationProgress $progress;

    private readonly ServerResolver $resolver;

    private readonly ?AppStore $apps;

    /**
     * Pembuat redirect domain lama. Signature:
     * `fn(string $oldFqdn, string $newFqdn, string $sourceServerId, string $actorId, bool $issueSsl, bool $secure): array{ok:bool,error:string}`
     * — `$secure` opsional (pemanggil lama 5 argumen tetap kompatibel).
     *
     * @var Closure(string,string,string,string,bool,bool):array{ok:bool,error:string,id?:string}|null
     */
    private readonly ?Closure $redirector;

    /**
     * @param MigrationProgress $progress   rekaman/progres (langkah + pesan galat)
     * @param ServerResolver    $resolver   resolver server (dipakai redirector bawaan)
     * @param AppStore|null     $apps       store app control plane
     * @param callable|null     $redirector seam uji; null = {@see OldDomainRedirector}
     */
    public function __construct(
        MigrationProgress $progress,
        ServerResolver $resolver,
        ?AppStore $apps = null,
        ?callable $redirector = null,
    ) {
        $this->progress = $progress;
        $this->resolver = $resolver;
        $this->apps = $apps;
        $this->redirector = $redirector !== null ? Closure::fromCallable($redirector) : null;
    }

    /**
     * Alihkan domain lama setelah migrasi **sukses**.
     *
     * Skema SSL: `https` bila dokumen app **pra-switch** punya custom domain
     * ber-SSL aktif ATAU SSL subdomain aktif; `issueSsl` hanya untuk SSL
     * subdomain aktif. Pesan tidak memuat token/secret apa pun.
     *
     * @param array<string,mixed> $summary ringkasan dimutasi (warnings)
     * @param array<string,mixed> $app     dokumen app pra-switch
     */
    public function handoverOldDomain(
        array &$summary,
        string $migrationId,
        string $from,
        array $app,
        MigrationSide $sourceSide,
        string $oldEffective,
        string $newEffective,
    ): void {
        if ($oldEffective === '' || $oldEffective === $newEffective) {
            return;
        }

        if ($from === ServerStore::LOCAL_ID) {
            $summary['warnings'][] = 'Domain lama ' . $oldEffective . ' tidak dialihkan: server sumber adalah '
                . 'server lokal (host dashboard tidak disentuh) — buat redirect manual bila perlu.';

            return;
        }

        $customDomain = trim((string) ($app['custom_domain'] ?? ''));
        $secure = ($customDomain !== '' && strtolower(trim((string) ($app['custom_ssl_status'] ?? ''))) === 'active')
            || strtolower(trim((string) ($app['ssl_status'] ?? ''))) === 'active';
        $issueSsl = strtolower(trim((string) ($app['ssl_status'] ?? ''))) === 'active';

        try {
            $this->progress->step($migrationId, 'domain', 'Menghapus vhost lama ' . $oldEffective . ' di server ' . $from . ' ...');
        } catch (\Throwable) {
            // Pencatatan progres gagal tidak boleh menggagalkan migrasi yang
            // sudah sukses — handover domain tetap dijalankan best-effort.
        }

        try {
            $sourceSide->removeVhost($app);
        } catch (\Throwable $e) {
            $summary['warnings'][] = 'Vhost lama ' . $oldEffective . ' di server ' . $from . ' gagal dihapus: '
                . $this->progress->errorText($e) . ' — hapus manual agar tidak ada dua server_name.';
        }

        try {
            $result = $this->redirect(
                $oldEffective,
                $newEffective,
                $from,
                'migration:' . $migrationId,
                $issueSsl,
                $secure
            );
        } catch (\Throwable $e) {
            $summary['warnings'][] = 'Redirect domain lama ' . $oldEffective . ' gagal dibuat: ' . $this->progress->errorText($e);

            return;
        }

        if (($result['ok'] ?? false) !== true) {
            $error = trim((string) ($result['error'] ?? ''));
            $summary['warnings'][] = 'Redirect domain lama ' . $oldEffective . ' → ' . $newEffective
                . ' gagal dibuat: ' . ($error !== '' ? $error : 'alasan tidak dilaporkan');

            return;
        }

        $sslWarning = trim((string) ($result['error'] ?? ''));
        if ($sslWarning !== '') {
            $summary['warnings'][] = $sslWarning;
        }
    }

    /**
     * Redirect domain lama: seam uji bila disuntikkan, selain itu
     * {@see OldDomainRedirector} dengan skema yang sudah dihitung pemanggil.
     *
     * @return array{ok:bool,error:string,id:string}
     */
    private function redirect(
        string $oldFqdn,
        string $newFqdn,
        string $sourceServerId,
        string $actorId,
        bool $issueSsl,
        bool $secure,
    ): array {
        if ($this->redirector !== null) {
            $result = ($this->redirector)($oldFqdn, $newFqdn, $sourceServerId, $actorId, $issueSsl, $secure);

            return [
                'ok' => ($result['ok'] ?? false) === true,
                'error' => trim((string) ($result['error'] ?? '')),
                'id' => trim((string) ($result['id'] ?? '')),
            ];
        }

        return (new OldDomainRedirector(null, null, $this->apps ?? new AppStore(), $this->resolver))
            ->create($oldFqdn, $newFqdn, $sourceServerId, $actorId, $issueSsl, $secure);
    }
}
