<?php
declare(strict_types=1);

namespace app\library\Agent;

use app\library\Deploy\ComposeSource;
use app\library\Template\TemplateCatalog;
use InvalidArgumentException;
use RuntimeException;

/**
 * Penulisan artefak app di server agent: file compose utama, berkas pendukung
 * (`files`), hasil materialisasi template katalog, deploy key `0600`, serta
 * penanda kepemilikan direktori app.
 *
 * Aturan yang dijaga (jangan diubah tanpa mengubah kontraknya):
 *  - compose ditulis lewat jalur penyimpanan mode compose
 *    (`ComposeSource::store()`) sehingga validasinya identik dengan control
 *    plane (YAML valid, ada `services`, tanpa `build:`);
 *  - template dimaterialisasi lewat `TemplateCatalog::materialize()` — jalur
 *    yang sama dengan control plane;
 *  - deploy key ditulis atomik (`rename()`) dengan direktori `0700` & berkas
 *    `0600` (lihat `SshKeyManager`);
 *  - direktori app non-repo hanya boleh ditulisi bila penanda kepemilikannya
 *    milik app ini (atau direktori kosong); selain itu **melempar** — penimpaan
 *    diam-diam dilarang.
 *
 * Stateless: path & katalog template disuntik lewat konstruktor (seam uji);
 * tidak ada cache statik maupun state lintas-pemakaian.
 */
final class AgentArtifactWriter
{
    private ?TemplateCatalog $catalog;

    /**
     * @param AgentArtifactPaths $paths      path app/key di server agent
     * @param TemplateCatalog|null $catalog  katalog template agent (default `deploy.templates_path`)
     */
    public function __construct(
        private AgentArtifactPaths $paths,
        ?TemplateCatalog $catalog = null,
    ) {
        $this->catalog = $catalog;
    }

    /**
     * Pastikan direktori app ada **dan** milik app ini, lalu segarkan penanda.
     *
     * @param array<string,mixed> $app
     * @throws RuntimeException direktori milik app lain / tak bisa dibuat
     */
    public function ensureOwnedDir(string $dir, array $app): void
    {
        if (is_dir($dir)) {
            $marker = $this->readMarker($dir);
            if ($marker !== null) {
                $owner = is_scalar($marker['app_id'] ?? null) ? trim((string) $marker['app_id']) : '';
                if ($owner !== (string) ($app['id'] ?? '')) {
                    throw new RuntimeException(
                        'Direktori artefak app (' . $dir . ') sudah dipakai app lain di server ini '
                        . '(penanda kepemilikan berbeda). Hapus/pindahkan direktori itu lebih dulu — penimpaan '
                        . 'diam-diam dilarang.'
                    );
                }
            } elseif (AgentArtifactPaths::isEmptyDir($dir)) {
                // Direktori kosong (mis. sisa job yang gagal) → boleh dipakai.
            } else {
                throw new RuntimeException(
                    'Direktori artefak app (' . $dir . ') sudah ada dan bukan milik app ini (tanpa penanda '
                    . 'kepemilikan). Dipakai proses lain? Pindahkan/hapus direktori itu lebih dulu.'
                );
            }
        } elseif (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Gagal membuat direktori artefak app (' . $dir . ').');
        }

        $this->writeMarker($dir, $app);
    }

    /**
     * Isi penanda kepemilikan direktori app (JSON) — `null` bila belum ada/tidak terbaca.
     *
     * @return array<string,mixed>|null
     */
    public function readMarker(string $dir): ?array
    {
        $path = $dir . '/' . AgentArtifactMaterializer::MARKER_FILE;
        if (!is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string,mixed> $app
     */
    public function writeMarker(string $dir, array $app): void
    {
        $payload = json_encode([
            'app_id' => (string) ($app['id'] ?? ''),
            'name' => (string) ($app['name'] ?? ''),
            'updated_at' => date('c'),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($payload === false || @file_put_contents($dir . '/' . AgentArtifactMaterializer::MARKER_FILE, $payload, LOCK_EX) === false) {
            throw new RuntimeException('Gagal menulis penanda artefak app di ' . $dir . '.');
        }
    }

    /**
     * Tulis file compose utama lewat jalur penyimpanan mode compose
     * (`ComposeSource::store()`) supaya validasi identik dengan control plane
     * (YAML valid, ada `services`, tanpa `build:`).
     */
    public function writeCompose(string $dir, ?string $composeName, string $content): void
    {
        $name = $composeName !== null && $composeName !== ''
            ? self::composeName($composeName)
            : AgentArtifactMaterializer::DEFAULT_COMPOSE_NAME;

        ComposeSource::store(
            $dir,
            [],
            $content,
            AgentArtifactMaterializer::MAX_COMPOSE_BYTES,
            AgentArtifactMaterializer::MAX_TOTAL_BYTES,
            $name
        );
    }

    /**
     * Tulis berkas pendukung (cadangan kontrak; packager belum mengirimnya) —
     * hanya nama relatif yang aman & bukan berkas sistem yang diterima
     * ({@see AgentArtifactMaterializer::validate()}).
     *
     * @param array<string,string> $files
     */
    public function writeFiles(string $dir, array $files): void
    {
        foreach ($files as $relative => $content) {
            $path = $dir . '/' . $relative;
            $parent = dirname($path);
            if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
                throw new RuntimeException('Gagal membuat direktori artefak ' . $parent . '.');
            }
            if (@file_put_contents($path, $content, LOCK_EX) === false) {
                throw new RuntimeException('Gagal menulis artefak ' . $relative . '.');
            }
        }
    }

    /**
     * Template dari katalog template **agent** (`templates/<slug>/`) — jalur yang
     * sama dipakai control plane saat create. Dipanggil **sebelum** direktori app
     * disentuh supaya template yang tidak ada di checkout agent tidak
     * meninggalkan artefak setengah jadi.
     *
     * @return array<string,mixed> dokumen template (hasil `TemplateCatalog::require()`)
     * @throws RuntimeException template tidak ada / tidak valid
     */
    public function resolveTemplate(string $slug): array
    {
        try {
            return $this->catalog()->require($slug);
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Template "' . $slug . '" tidak bisa dipakai di server agent ini ('
                . $e->getMessage() . '). Sinkronkan checkout server agent (template pull) lalu deploy lagi — '
                . 'job dihentikan supaya app tidak setengah jadi.'
            );
        }
    }

    /**
     * Materialisasi app ber-template lewat jalur kontrol plane
     * (`TemplateCatalog::materialize()` ⇒ `ComposeSource::store()`), sehingga
     * hasilnya identik: compose utama + berkas pendukung dari `files/`.
     *
     * @param array<string,mixed> $template
     */
    public function writeTemplate(string $dir, array $template): void
    {
        $this->catalog()->materialize(
            $template,
            $dir,
            AgentArtifactMaterializer::MAX_COMPOSE_BYTES,
            AgentArtifactMaterializer::MAX_TOTAL_BYTES
        );
    }

    /**
     * Tulis private key deploy app.
     *
     * Lokasi = **path yang dibaca agent saat deploy**
     * (`LocalDeployer::appSshKeyPath()`): `{deploy.database_path}/{ssh_key}`;
     * bila app tidak menyimpan `ssh_key`, dipakai lokasi kanonik
     * `{deploy.ssh_keys_path}/{name}` (API `SshKeyManager`) — mode direktori
     * `0700` & berkas `0600` sama seperti `SshKeyManager`.
     *
     * Ditulis ke berkas sementara `0600` lalu `rename()` (atomik): tidak pernah
     * ada jendela waktu kunci setengah tertulis dengan mode salah.
     *
     * @param array<string,mixed> $app
     */
    public function writeKey(array $app, string $content): void
    {
        $target = $this->paths->keyPath($app);
        $dir = dirname($target);

        if (!is_dir($dir)) {
            if (!@mkdir($dir, AgentArtifactMaterializer::PRIVATE_KEY_DIR_MODE, true) && !is_dir($dir)) {
                throw new RuntimeException('Gagal membuat direktori deploy key (' . $dir . ').');
            }
        }
        // Kunci privat = rahasia ⇒ direktori tempatnya wajib 0700. Direktori data
        // (`deploy.database_path`) sendiri tidak pernah diubah modenya, karena ia
        // juga memuat `env/` yang dibaca proses lain.
        if (rtrim($dir, '/') !== rtrim($this->paths->databasePath(), '/')) {
            @chmod($dir, AgentArtifactMaterializer::PRIVATE_KEY_DIR_MODE);
        }

        $tmp = $target . '.tmp' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $content) === false) {
            throw new RuntimeException('Gagal menulis deploy key app di server agent.');
        }
        @chmod($tmp, AgentArtifactMaterializer::PRIVATE_KEY_MODE);
        if (!@rename($tmp, $target)) {
            @unlink($tmp);
            throw new RuntimeException('Gagal memasang deploy key app di server agent (' . $target . ').');
        }
        @chmod($target, AgentArtifactMaterializer::PRIVATE_KEY_MODE);
    }

    /**
     * Nama file compose utama app: dari `compose_name` artefak, atau
     * `compose_files` app, atau deteksi di disk, terakhir nama default.
     *
     * @param array<string,mixed> $app
     */
    public function mainNameOf(array $app, string $dir): string
    {
        $declared = ComposeSource::mainFile($app);
        if ($declared !== '') {
            return $declared;
        }

        $detected = ComposeSource::detectMainFile($dir);

        return $detected !== '' ? $detected : AgentArtifactMaterializer::DEFAULT_COMPOSE_NAME;
    }

    /**
     * Nama file compose yang sah: satu segmen aman + salah satu nama utama yang
     * dikenali `ComposeSource` (`docker-compose.yml`, `compose.yaml`, …).
     */
    public static function composeName(string $name): string
    {
        $safe = self::safeName($name);
        if (!ComposeSource::isMainFileName($safe)) {
            throw new InvalidArgumentException(
                'Nama file compose tidak dikenali: ' . $safe . ' (harus salah satu dari '
                . implode(', ', ComposeSource::MAIN_FILES) . ').'
            );
        }

        return $safe;
    }

    /**
     * Nama file relatif yang aman sebagai artefak — pola
     * {@see ComposeSource::sanitizeName()} (tolak absolut, `..`, segmen aneh),
     * tapi galatnya diklasifikasikan sebagai **bentuk payload tidak sah**
     * (`InvalidArgumentException`) supaya controller bisa menjawab 400 tanpa
     * menyentuh disk.
     */
    public static function safeName(string $name): string
    {
        try {
            return ComposeSource::sanitizeName($name);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException('Nama berkas artefak tidak sah: ' . $name, 0, $e);
        }
    }

    /** Katalog template agent (config `deploy.templates_path`). */
    private function catalog(): TemplateCatalog
    {
        return $this->catalog ??= new TemplateCatalog();
    }
}
