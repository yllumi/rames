<?php
declare(strict_types=1);

namespace app\library\Nginx;

use InvalidArgumentException;

/**
 * Batas ukuran body request per app (batas unggah Nginx) — data tersimpan di
 * `apps.json`:
 *
 *   nginx_upload_limit_mb: 512
 *
 * Nilainya diterjemahkan menjadi direktif `client_max_body_size <n>m;` **hanya
 * di serve block** vhost app ({@see NginxConfigGenerator::render()}), bukan di
 * blok redirect. Tanpa direktif ini Nginx host memakai default **1 MB**, sehingga
 * unggahan dari UI app ditolak `413` sebelum request mencapai container app
 * (log app bersih).
 *
 * `0`/absen = **tidak ada direktif** → warisi default host (perilaku lama).
 * Direktif tidak boleh lebih kecil dari batas PHP app: nilai host harus ≥ batas
 * unggah yang dipakai app (mis. template Chevereto 512M).
 *
 * Stateless (murni statik, tanpa properti) — aman untuk worker Webman persistent.
 */
final class NginxUploadLimit
{
    /** Batas atas yang diizinkan (MB) — 10 GiB; di luar ini hampir pasti salah input. */
    public const MAX_MB = 10240;

    /** Pesan tunggal untuk semua input tak valid (jelas & actionable). */
    private const INVALID_MESSAGE = 'Batas unggah Nginx harus angka bulat 0–10240 MB '
        . '(0 atau kosong = ikut default host).';

    /**
     * Parse input form (teks/int) menjadi batas MB.
     *
     * Kosong/`null` → `0` (tidak ada direktif). Hanya **digit** yang diterima
     * (int atau string; spasi di pinggir dipangkas). Nilai negatif, pecahan,
     * non-numerik, atau > {@see self::MAX_MB} → {@see InvalidArgumentException}.
     *
     * @throws InvalidArgumentException input tak valid (pesan berbahasa Indonesia)
     */
    public static function parse(mixed $raw): int
    {
        if ($raw === null) {
            return 0;
        }
        if (is_int($raw)) {
            return self::assertRange($raw);
        }
        if (!is_string($raw)) {
            throw new InvalidArgumentException(self::INVALID_MESSAGE);
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return 0;
        }
        if (preg_match('/^\d+$/', $trimmed) !== 1) {
            // Termasuk nilai negatif ("-1"), pecahan ("1.5"), dan "+5".
            throw new InvalidArgumentException(self::INVALID_MESSAGE);
        }

        // Bandingkan sebagai string lebih dulu: string digit raksasa akan
        // meluap bila dicor langsung ke int (PHP_INT_MAX).
        $digits = ltrim($trimmed, '0');
        if ($digits === '') {
            return 0;
        }
        $max = (string) self::MAX_MB;
        if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            throw new InvalidArgumentException(self::INVALID_MESSAGE);
        }

        return (int) $digits;
    }

    /**
     * Batas MB milik app (`apps.json`), toleran data lama/rusak.
     *
     * Absen, `null`, atau nilai tak valid → `0` (= tanpa direktif). Pola sama
     * {@see NginxRoutes::all()}: satu nilai rusak tidak boleh menggagalkan
     * render/deploy config Nginx.
     *
     * @param array<string,mixed> $app
     */
    public static function fromApp(array $app): int
    {
        /** @var mixed $raw */
        $raw = $app['nginx_upload_limit_mb'] ?? 0;

        try {
            return self::parse($raw);
        } catch (InvalidArgumentException) {
            return 0;
        }
    }

    /**
     * Direktif Nginx (tanpa indentasi; generator yang meng-indentasi).
     *
     * `0`/negatif → `''` (tidak ada direktif). Nilai di atas {@see self::MAX_MB}
     * ditolak fail-fast agar pemanggil baru tidak pernah menulis direktif di
     * luar rentang yang sudah divalidasi `parse()`.
     *
     * @throws InvalidArgumentException di atas MAX_MB
     */
    public static function directive(int $mb): string
    {
        if ($mb <= 0) {
            return '';
        }
        if ($mb > self::MAX_MB) {
            throw new InvalidArgumentException(self::INVALID_MESSAGE);
        }

        return 'client_max_body_size ' . $mb . 'm;';
    }

    /**
     * @throws InvalidArgumentException di luar rentang 0..MAX_MB
     */
    private static function assertRange(int $mb): int
    {
        if ($mb < 0 || $mb > self::MAX_MB) {
            throw new InvalidArgumentException(self::INVALID_MESSAGE);
        }

        return $mb;
    }
}
