<?php
declare(strict_types=1);

namespace app\library\Mail;

/**
 * Kontrak pengiriman email satu arah (teks + HTML opsional).
 *
 * Implementasi produksi: {@see SmtpMailer} (symfony/mailer). Tes memakai
 * implementasi palsu (fake) sehingga tidak ada koneksi jaringan.
 */
interface Mailer
{
    /**
     * Kirim satu email ke `$to`.
     *
     * @throws MailError bila penerima tidak valid atau pengiriman gagal
     */
    public function send(string $to, string $subject, string $text, string $html = ''): void;
}
