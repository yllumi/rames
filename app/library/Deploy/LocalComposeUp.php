<?php
declare(strict_types=1);

namespace app\library\Deploy;

use app\library\Docker\DockerComposeRunner;
use RuntimeException;

/**
 * Jalankan `docker compose up` untuk deployer lokal: siapkan bind mount source,
 * entitlement BuildKit, alirkan output per baris ke logger, dan ulangi sekali
 * tanpa build bila network project masih dipakai container di luar project.
 *
 * Tanpa state lintas-pemakaian — buffer output hidup hanya selama satu `up()`.
 */
final class LocalComposeUp
{
    public function __construct(
        private readonly DockerComposeRunner $compose,
        private readonly LocalAppFiles $files,
        private readonly LocalProjectTeardown $teardown,
    ) {
    }

    /**
     * Siapkan source bind mount compose (lihat ComposeBinds) lalu jalankan
     * `docker compose up`.
     *
     * Direktori bind yang belum ada (mis. `./data` atau `${PWD}/.hermes`) dibuat
     * otomatis di direktori app — tanpa ini daemon gagal dengan pesan
     * "failed to populate volume: ... no such file or directory".
     *
     * Bila `up` gagal karena network project masih dipakai container di luar
     * project (helper Adminer/dashboard/helper backup), attachment itu dilepas
     * ({@see LocalProjectTeardown::detachForeignContainers()}) dan `up` diulang
     * sekali tanpa build.
     *
     * @param array<int,string> $files
     */
    public function up(
        string $project,
        array $app,
        string $dir,
        array $files,
        bool $build,
        ?callable $logger = null
    ): void {
        $env = ['PWD' => $dir] + array_map('strval', is_array($app['env'] ?? null) ? $app['env'] : []);
        $binds = ComposeBinds::ensure($dir, $files, $env);

        // BuildKit menolak build yang meminta network host (`build.network: host`
        // atau `RUN --network=host`) tanpa entitlement eksplisit — Compose tidak
        // punya flag `--allow`, jadi entitlement ditulis ke override generated
        // tepat sebelum build. Legacy builder dulu mengizinkannya diam-diam.
        $overrides = ComposeOverrides::forApp($app, $dir);
        if ($build && BuildEntitlements::sync($dir, $files, $overrides)) {
            $files = BuildEntitlements::withOverride($files, $overrides);
        }

        foreach ($binds['created'] as $path) {
            if ($logger !== null) {
                $logger('volume', 'Membuat direktori bind mount: ' . $path);
            }
        }

        // Output `docker compose` dialirkan baris demi baris ke logger stage
        // `output` (worker menuliskannya mentah ke log deploy tanpa menulis ulang
        // apps.json per baris) supaya build yang lama bisa dipantau dari modal
        // log. Baris yang belum lengkap ditahan sampai newline berikutnya.
        $buffer = '';
        $onOutput = null;
        if ($logger !== null) {
            $onOutput = static function (string $chunk) use (&$buffer, $logger): void {
                $buffer .= str_replace(["\r\n", "\r"], ["\n", "\n"], $chunk);
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $logger('output', substr($buffer, 0, $pos + 1));
                    $buffer = substr($buffer, $pos + 1);
                }
                // Baris progress sangat panjang tanpa newline: jangan tahan memori.
                if (strlen($buffer) > 8192) {
                    $logger('output', $buffer . "\n");
                    $buffer = '';
                }
            };
        }

        try {
            $this->compose->up($project, $dir, $files, $build, $this->files->appEnvFile($app), $onOutput);
        } catch (\Throwable $e) {
            if (!LocalProjectTeardown::isNetworkInUseError($e->getMessage())) {
                throw new RuntimeException($e->getMessage() . ComposeBinds::missingHint($binds['missing']), 0, $e);
            }

            // `up` menciptakan ulang network project bila definisinya berubah.
            // Selama masih ada container di luar project yang menempel (mis.
            // helper `rames-adminer` yang di-attach on-demand oleh `/database`),
            // Engine menolak ("has active endpoints") dan deploy/rebuild gagal.
            // Lepas attachment container asing lalu ulangi SEKALI tanpa build —
            // image dari percobaan pertama sudah siap.
            $this->teardown->teardownLog(
                'PERINGATAN: docker compose gagal karena network project masih dipakai container di luar project '
                . '— attachment container asing dilepas lalu compose diulang sekali: ' . $e->getMessage(),
                $logger
            );
            $this->teardown->detachForeignContainers($project, $logger);

            try {
                $this->compose->up($project, $dir, $files, false, $this->files->appEnvFile($app), $onOutput);
            } catch (\Throwable $retry) {
                throw new RuntimeException(
                    $retry->getMessage() . ComposeBinds::missingHint($binds['missing'])
                    . ' (network project masih dipakai container di luar project; '
                    . 'lepaskan lewat halaman /networks lalu jalankan ulang deploy.)',
                    0,
                    $retry
                );
            }
        } finally {
            if ($logger !== null && $buffer !== '') {
                $logger('output', $buffer . "\n");
                $buffer = '';
            }
        }
    }
}
