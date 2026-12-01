<?php
declare(strict_types=1);

namespace app\library\Mail;

use RuntimeException;

/**
 * Kegagalan pengiriman email (penerima tidak valid, koneksi/auth SMTP gagal).
 *
 * Pesan **selalu sudah tersanitasi** oleh {@see SmtpMailer} (password diganti
 * `***`, dipotong ±500 karakter) sehingga aman dicatat ke log/`notices`.
 */
class MailError extends RuntimeException
{
}
