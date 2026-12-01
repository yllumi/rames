<?php
declare(strict_types=1);

namespace app\library\Mail;

/**
 * Konfigurasi transport SMTP yang sudah dinormalisasi (immutable).
 *
 * Satu sumber normalisasi nilai `config('deploy.mail_*')`:
 *  - `encryption` hanya `none|tls|ssl` (selain itu `tls`);
 *  - `port` ≤ 0 ⇒ 587 (port di luar 1..65535 tetap disimpan agar
 *    {@see self::isConfigured()} menolaknya, bukan diam-diam diganti);
 *  - `timeout` dijepit 1..30 detik (larangan repo: timeout ≤ 30 detik).
 *
 * `mailer()` mengembalikan `null` bila konfigurasi belum lengkap — pemanggil
 * (notifikasi kredit) menandainya `skipped` alih-alih mencoba koneksi.
 */
final class MailConfig
{
    public readonly string $host;
    public readonly int $port;
    public readonly string $username;
    public readonly string $password;
    public readonly string $encryption;
    public readonly string $from;
    public readonly string $fromName;
    public readonly int $timeout;

    public function __construct(
        string $host = '',
        int $port = 587,
        string $username = '',
        string $password = '',
        string $encryption = 'tls',
        string $from = '',
        string $fromName = '',
        int $timeout = 10,
    ) {
        $this->host = trim($host);
        $this->port = $port <= 0 ? 587 : $port;
        $this->username = trim($username);
        // Password TIDAK di-trim: spasi bisa bagian sah kredensial.
        $this->password = $password;
        $encryption = strtolower(trim($encryption));
        $this->encryption = in_array($encryption, ['none', 'tls', 'ssl'], true) ? $encryption : 'tls';
        $this->from = trim($from);
        $this->fromName = trim($fromName);
        $this->timeout = max(1, min(30, $timeout));
    }

    public static function fromConfig(): self
    {
        return new self(
            (string) config('deploy.mail_host', ''),
            (int) config('deploy.mail_port', 587),
            (string) config('deploy.mail_username', ''),
            (string) config('deploy.mail_password', ''),
            (string) config('deploy.mail_encryption', 'tls'),
            (string) config('deploy.mail_from', ''),
            (string) config('deploy.mail_from_name', ''),
            (int) config('deploy.mail_timeout', 10),
        );
    }

    /**
     * Host terisi, port wajar, dan alamat pengirim valid — syarat minimum
     * untuk membuka koneksi SMTP.
     */
    public function isConfigured(): bool
    {
        return $this->host !== ''
            && $this->port >= 1
            && $this->port <= 65535
            && filter_var($this->from, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Mailer SMTP siap pakai, atau `null` bila konfigurasi belum lengkap.
     */
    public function mailer(): ?Mailer
    {
        if (!$this->isConfigured()) {
            return null;
        }

        return new SmtpMailer($this);
    }
}
