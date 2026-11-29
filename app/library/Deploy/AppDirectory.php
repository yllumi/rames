<?php
declare(strict_types=1);

namespace app\library\Deploy;

/**
 * Satu sumber kebenaran **direktori kerja app**.
 *
 * Sebagian besar kode lama mengasumsikan direktori app = `deploy.apps_path/{name}`
 * (app hasil clone/unggah compose). Mode **folder project** (deploy in-place di
 * folder milik user, lihat plan folder-project) memakai direktori lain: folder
 * user itu sendiri (`compose_dir`). Semua kode yang butuh direktori app wajib
 * lewat kelas ini agar app non-folder tidak berubah perilaku sama sekali.
 *
 * Aturan:
 *  - `origin === 'folder'` **dan** `compose_dir` non-kosong (bukan `/`) ⇒ folder
 *    user (di-rtrim tanpa trailing slash);
 *  - selain itu ⇒ perilaku lama `rtrim(apps_path, '/') . '/' . name`.
 *
 * Tanpa I/O, tanpa state — aman untuk worker Webman persistent.
 */
final class AppDirectory
{
    /** Penanda app yang artefaknya berupa folder project milik user (in-place). */
    public const ORIGIN_FOLDER = 'folder';

    /**
     * Apakah app ber-origin folder project.
     *
     * Field `origin` absen/bernilai lain (managed/imported) = app biasa.
     */
    public static function isFolder(array $app): bool
    {
        return (string) ($app['origin'] ?? '') === self::ORIGIN_FOLDER;
    }

    /**
     * Direktori kerja app (absolut, tanpa trailing slash).
     *
     * @param array       $app      entri app (apps.json) — boleh `pending` wizard
     * @param string|null $appsPath akar direktori app (null = config `deploy.apps_path`)
     */
    public static function of(array $app, ?string $appsPath = null): string
    {
        if (self::isFolder($app)) {
            $dir = rtrim(str_replace('\\', '/', trim((string) ($app['compose_dir'] ?? ''))), '/');
            // '/' & '' bukan folder project yang sah (jangan pernah menjadikan
            // root filesystem sebagai direktori kerja app).
            if ($dir !== '' && $dir !== '/') {
                return $dir;
            }
        }

        return self::managed($app, $appsPath);
    }

    /**
     * Direktori app dari data `pending_app` wizard create (sebelum record ada).
     *
     * @param array       $pending
     * @param string|null $appsPath null = config `deploy.apps_path`
     */
    public static function ofPending(array $pending, ?string $appsPath = null): string
    {
        return self::of($pending, $appsPath);
    }

    /**
     * Direktori app gaya lama: `{apps_path}/{name}`.
     *
     * @param array       $app
     * @param string|null $appsPath null = config `deploy.apps_path`
     */
    public static function managed(array $app, ?string $appsPath = null): string
    {
        $root = rtrim((string) ($appsPath ?? config('deploy.apps_path')), '/');

        return $root . '/' . (string) ($app['name'] ?? '');
    }
}
