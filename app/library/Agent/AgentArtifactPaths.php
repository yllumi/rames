<?php
declare(strict_types=1);

namespace app\library\Agent;

use app\library\Deploy\ComposeSource;
use app\library\Git\SshKeyManager;
use RuntimeException;

/**
 * Path artefak app **di server agent** + utilitas direktori artefak.
 *
 * Satu sumber lokasi yang dipakai penulis ({@see AgentArtifactWriter}), peng-clone
 * ({@see AgentArtifactRepo}), dan pengelola keadaan direktori
 * ({@see AgentArtifactState}) — penulis dan pembaca artefak tidak boleh menebak
 * path sendiri-sendiri:
 *
 * | Artefak | Path |
 * |---|---|
 * | direktori app | `{deploy.apps_path}/{name}` |
 * | deploy key | `{deploy.database_path}/{ssh_key}` (fallback `{deploy.ssh_keys_path}/{name}`) |
 *
 * Stateless & instansi (bukan statik murni) karena path di-override saat tes
 * (pola `EnvManager`/`TemplateCatalog`); dipakai di dalam request, bukan cache
 * lintas-request.
 */
final class AgentArtifactPaths
{
    /**
     * @param string|null $appsPath     direktori app agent (default `deploy.apps_path`)
     * @param string|null $databasePath direktori data agent (default `deploy.database_path`)
     * @param string|null $keysDir      direktori deploy key (default `deploy.ssh_keys_path`)
     */
    public function __construct(
        private ?string $appsPath = null,
        private ?string $databasePath = null,
        private ?string $keysDir = null,
    ) {
    }

    /** Direktori app agent (`apps_path/<name>`). */
    public function appDir(string $name): string
    {
        return $this->appsPath() . '/' . $name;
    }

    /** Direktori app agent (config `deploy.apps_path`). */
    public function appsPath(): string
    {
        $path = rtrim($this->appsPath ?? (string) config('deploy.apps_path'), '/');
        if ($path === '') {
            throw new RuntimeException('Konfigurasi `deploy.apps_path` kosong — artefak tidak bisa ditulis.');
        }

        return $path;
    }

    /** Direktori data agent (`keys/`, `env/`) — config `deploy.database_path`. */
    public function databasePath(): string
    {
        $path = rtrim($this->databasePath ?? (string) config('deploy.database_path'), '/');
        if ($path === '') {
            throw new RuntimeException('Konfigurasi `deploy.database_path` kosong — deploy key tidak bisa ditulis.');
        }

        return $path;
    }

    /** Direktori deploy key (config `deploy.ssh_keys_path`, lewat `SshKeyManager`). */
    public function keysDir(): string
    {
        return rtrim($this->keysDir ?? (string) (new SshKeyManager())->keysDir(), '/');
    }

    /**
     * Path absolut private key deploy app di agent — cermin
     * `LocalDeployer::appSshKeyPath()` (pembaca sebenarnya).
     *
     * @param array<string,mixed> $app
     */
    public function keyPath(array $app): string
    {
        $relative = is_scalar($app['ssh_key'] ?? null) ? trim((string) $app['ssh_key']) : '';
        if ($relative !== '') {
            return $this->databasePath() . '/' . ComposeSource::sanitizeName($relative);
        }

        return $this->keysDir() . '/' . AgentArtifactMaterializer::appDirName($app);
    }

    /**
     * Hapus direktori artefak beserta isinya (hanya dipakai untuk direktori
     * sementara `apps_path` + hasil clone ke path-nya sendiri, serta direktori
     * app yang memang milik app ini / sisa app yang sudah dihapus).
     */
    public static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /** Direktori benar-benar kosong (selain `.`/`..`) — read-only. */
    public static function isEmptyDir(string $dir): bool
    {
        $entries = @scandir($dir);

        return is_array($entries) && array_values(array_diff($entries, ['.', '..'])) === [];
    }
}
