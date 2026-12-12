<?php
declare(strict_types=1);

namespace app\library\Relocate;

use app\library\Deploy\AppDirectory;
use app\library\Deploy\ComposeSource;
use app\library\Deploy\ContainerNames;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Deploy\ServerResolver;
use app\library\Deploy\SubdomainRebase;
use app\library\Domain\AppDomains;
use app\library\Docker\AppPorts;
use app\library\Storage\AppStore;
use app\library\Storage\ServerStore;
use app\library\Update\AgentVersionGate;
use InvalidArgumentException;
use RuntimeException;

/**
 * Preflight migrasi satu app: **fail-fast tanpa efek samping** sebelum record
 * disentuh. Mencakup kelayakan `origin`, kesibukan app, validitas/keaktifan
 * server sumber & tujuan, capability op migrasi (fail-closed), serta bentrok
 * nama/domain/port/prefix container di server tujuan.
 *
 * Tanpa state lintas pemakaian: store lewat konstruktor (seam uji path temp),
 * resolver diberikan pemanggil per panggilan supaya validasi tetap membaca
 * registry terbaru.
 */
final class MigrationPreflight
{
    private readonly ?AppStore $apps;

    public function __construct(?AppStore $apps = null)
    {
        $this->apps = $apps;
    }

    /**
     * Preflight bentrok nama/domain/port/prefix container di target.
     *
     * @param array<string,mixed> $app
     */
    public function assertTargetAvailable(array $app, string $to, ServerResolver $resolver): void
    {
        $appId = (string) ($app['id'] ?? '');
        $name = trim((string) ($app['name'] ?? ''));
        $apps = $this->apps()->all();

        if ($name !== '' && $this->apps()->nameExistsOnServer($name, $to)) {
            throw new InvalidArgumentException(
                'Nama app "' . $name . '" sudah dipakai di server tujuan (' . $to . ') — migrasi dibatalkan.'
            );
        }

        $probe = $app;
        $probe['server_id'] = $to;

        // Record subdomain FQDN lama akan dinormalkan menjadi label saat switch;
        // bentrok domain di target harus diperiksa terhadap domain **baru**,
        // bukan FQDN server sumber yang akan ditinggalkan. Probe sudah berisi
        // `server_id` target sehingga server sumber tetap kandidat rebase.
        $rebase = SubdomainRebase::detect($probe, $resolver);
        if ($rebase !== null) {
            $probe['subdomain'] = (string) $rebase['label'];
        }

        $domains = [app_subdomain_of($probe, $resolver)];
        $custom = trim((string) ($app['custom_domain'] ?? ''));
        if ($custom !== '') {
            $domains[] = $custom;
        }
        foreach ((array) ($app['custom_domains'] ?? []) as $alias) {
            if (is_array($alias) && trim((string) ($alias['domain'] ?? '')) !== '') {
                $domains[] = trim((string) $alias['domain']);
            }
        }

        foreach (array_values(array_unique($domains)) as $domain) {
            $owner = AppDomains::ownerOf($apps, $domain, $appId, $to);
            if ($owner !== null) {
                throw new InvalidArgumentException(
                    'Domain ' . $domain . ' sudah dipakai app "' . (string) ($owner['app_name'] ?? '?')
                    . '" di server tujuan (' . $to . ') — migrasi dibatalkan.'
                );
            }
        }

        foreach (AppPorts::all($app) as $port) {
            $host = (int) ($port['host'] ?? 0);
            if ($host <= 0) {
                continue;
            }
            $owner = AppPorts::conflictsOn($apps, $host, $to, $appId);
            if ($owner !== null) {
                throw new InvalidArgumentException(
                    'Host port ' . $host . ' sudah dipakai app "' . (string) ($owner['name'] ?? '?')
                    . '" di server tujuan (' . $to . ') — ubah port app sebelum migrasi.'
                );
            }
        }

        $prefix = ContainerNames::normalizePrefix($app['container_prefix'] ?? '');
        if ($prefix !== '') {
            foreach ($apps as $other) {
                if ((string) ($other['id'] ?? '') === $appId || AppStore::serverIdOf($other) !== $to) {
                    continue;
                }
                if (ContainerNames::normalizePrefix($other['container_prefix'] ?? '') === $prefix) {
                    throw new InvalidArgumentException(
                        'Prefix container "' . $prefix . '" sudah dipakai app "' . (string) ($other['name'] ?? '?')
                        . '" di server tujuan (' . $to . ') — migrasi dibatalkan.'
                    );
                }
            }
        }
    }

    /**
     * Tolak app yang sedang diproses proses lain: deploy berjalan (`status`
     * `deploying`) atau migrasi berjalan (`stage` `migration`). Lock per app
     * menutup sisa jendela balapan setelah preflight.
     *
     * @param array<string,mixed> $app
     * @throws MigrationBusyException
     */
    public function assertNotBusy(array $app, string $appId): void
    {
        $status = strtolower(trim((string) ($app['status'] ?? '')));
        $stage = strtolower(trim((string) ($app['stage'] ?? '')));

        if ($status === 'deploying') {
            throw new MigrationBusyException(
                'App "' . $appId . '" sedang deploying — tunggu sampai deploy selesai sebelum migrasi.'
            );
        }
        if ($stage === 'migration') {
            throw new MigrationBusyException(
                'App "' . $appId . '" sedang dimigrasikan (stage=migration) — migrasi lain tidak boleh berjalan bersamaan.'
            );
        }
    }

    /**
     * `origin` harus managed: app folder/imported tidak punya artefak yang bisa
     * dikelola server lain.
     *
     * @param array<string,mixed> $app
     * @throws InvalidArgumentException
     */
    public function assertOriginManaged(array $app): void
    {
        if (AppDirectory::isFolder($app)) {
            throw new InvalidArgumentException(
                'App mode folder project (origin=folder) memakai folder milik host ini — tidak bisa dimigrasikan.'
            );
        }
        if (ComposeSource::isImported($app)) {
            throw new InvalidArgumentException(
                'App hasil impor project compose eksternal (origin=imported) tidak dikelola Rames — tidak bisa dimigrasikan.'
            );
        }
    }

    /**
     * Baris server target/sumber yang aktif & sah.
     *
     * @return array<string,mixed>
     */
    public function resolveServer(ServerResolver $resolver, string $serverId, string $role): array
    {
        try {
            $server = $resolver->resolve($serverId);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException('Server ' . $role . ' tidak dikenal: ' . $e->getMessage());
        }

        if (!ServerResolver::isEnabled($server)) {
            throw new InvalidArgumentException('Server ' . $role . ' (' . $serverId . ') dinonaktifkan — aktifkan dulu.');
        }

        if (!ServerResolver::isLocal($server)) {
            try {
                ServerResolver::baseUrl($server);
            } catch (RuntimeException $e) {
                throw new InvalidArgumentException('Konfigurasi server ' . $role . ' tidak valid: ' . $e->getMessage());
            }
        }

        return $server;
    }

    /**
     * Fail-closed dukungan op migrasi oleh server agent. Server lokal selalu
     * mampu (kode yang sama sudah memuat kelasnya).
     *
     * @param array<string,mixed> $server
     * @throws InvalidArgumentException
     */
    public function assertCapable(array $server, string $op): void
    {
        if (ServerResolver::isLocal($server)) {
            return;
        }

        if (!in_array($op, DeployWorkerLauncher::MODES, true)) {
            throw new RuntimeException(
                'Op "' . $op . '" belum ada di worker deploy kode ini — migrasi dibatalkan (kesalahan implementasi).'
            );
        }

        $report = AgentVersionGate::check($server, $op);
        if (!$report['ok']) {
            throw new InvalidArgumentException(implode(' ', $report['errors']));
        }

        if (!in_array($op, $report['capabilities'], true)) {
            throw new InvalidArgumentException(
                'Server "' . trim((string) ($server['name'] ?? ($server['id'] ?? ''))) . '": agen belum melaporkan '
                . 'dukungan op `' . $op . '` — perbarui agen di server itu lalu jalankan Test connection sebelum migrasi '
                . '(capabilities lama/kosong tidak ditebak).'
            );
        }
    }

    private function apps(): AppStore
    {
        return $this->apps ?? new AppStore();
    }
}
