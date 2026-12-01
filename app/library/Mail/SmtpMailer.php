<?php
declare(strict_types=1);

namespace app\library\Mail;

use Symfony\Component\Mailer\Mailer as SymfonyMailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Transport email produksi via `symfony/mailer` (SMTP polos/STARTTLS/TLS).
 *
 * Mode `encryption`:
 *  - `ssl`  → TLS implisit (biasanya port 465);
 *  - `tls`  → STARTTLS wajib (port 587);
 *  - `none` → tanpa TLS (HANYA untuk uji lokal, mis. MailHog).
 *
 * Timeout socket diset eksplisit dari {@see MailConfig::$timeout} — bawaan
 * symfony 60 detik melanggar batas repo (≤30 detik) dan membuat tick billing
 * menggantung. Alamat penerima divalidasi SEBELUM koneksi. Seluruh `Throwable`
 * dipetakan ke {@see MailError} dengan pesan tersanitasi (password → `***`,
 * dipotong ±500 karakter) supaya tidak pernah bocor ke log/UI.
 */
final class SmtpMailer implements Mailer
{
    /** Panjang maksimum pesan error yang disimpan (karakter). */
    private const ERROR_MAX_LENGTH = 500;

    private readonly MailConfig $config;

    public function __construct(MailConfig $config)
    {
        $this->config = $config;
    }

    public function send(string $to, string $subject, string $text, string $html = ''): void
    {
        $recipient = trim($to);
        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new MailError('Alamat email penerima tidak valid.');
        }

        try {
            $stream = (new SocketStream())
                ->setHost($this->config->host)
                ->setPort($this->config->port);
            $stream->setTimeout((float) $this->config->timeout);

            $implicitTls = $this->config->encryption === 'ssl';
            $transport = new EsmtpTransport(
                $this->config->host,
                $this->config->port,
                $implicitTls,
                null,
                null,
                $stream
            );

            if (!$implicitTls && $this->config->encryption === 'tls') {
                $transport->setAutoTls(true);
                $transport->setRequireTls(true);
            } elseif (!$implicitTls) {
                // Hanya untuk SMTP lokal tanpa TLS; jangan dipakai di produksi.
                $transport->setAutoTls(false);
                $transport->setRequireTls(false);
            }

            if ($this->config->username !== '') {
                $transport->setUsername($this->config->username);
                $transport->setPassword($this->config->password);
            }

            $email = (new Email())
                ->from(new Address($this->config->from, $this->config->fromName))
                ->to(new Address($recipient))
                ->subject($subject)
                ->text($text);
            if ($html !== '') {
                $email->html($html);
            }

            (new SymfonyMailer($transport))->send($email);
        } catch (Throwable $e) {
            throw new MailError($this->sanitize($e->getMessage()));
        }
    }

    /**
     * Pesan error aman untuk log: password diganti `***`, dipotong.
     */
    private function sanitize(string $message): string
    {
        $message = trim($message);
        if ($this->config->password !== '') {
            $message = str_replace($this->config->password, '***', $message);
        }
        if ($message === '') {
            $message = 'pengiriman email gagal tanpa pesan';
        }

        return function_exists('mb_substr')
            ? mb_substr($message, 0, self::ERROR_MAX_LENGTH, 'UTF-8')
            : substr($message, 0, self::ERROR_MAX_LENGTH);
    }
}
