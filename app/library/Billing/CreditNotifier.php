<?php
declare(strict_types=1);

namespace app\library\Billing;

use app\library\Auth\UserStore;
use app\library\Branding\BrandingManager;
use app\library\Mail\MailConfig;
use app\library\Mail\Mailer;
use app\library\Storage\AppStore;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Notifikasi email "saldo kredit tidak cukup untuk bulan berikutnya"
 * (docs/SPECS.md §7.12).
 *
 * Alur satu run:
 *   1. gate tanggal `BILLING_NOTICE_DAY` (default 25, dijepit 1..28) — `force`
 *      melewati gate ini untuk perintah CLI manual;
 *   2. hitung defisit tiap user `member` (admin dikecualikan) via
 *      {@see CreditForecast}: kirim hanya bila `saldo < required` dan
 *      `required > 0`;
 *   3. idempotensi per periode `YYYY-MM` (bulan **pengiriman**): record
 *      `notices` id `"{user_id}:{period}"`. Status `sent` = terminal; `failed`
 *      / `skipped` boleh dicoba ulang maksimal **1× per hari** (timezone
 *      `config('app.default_timezone')`) supaya email yang ditambahkan
 *      belakangan / SMTP yang sempat mati tetap bisa dikirimi;
 *   4. audit lengkap ditulis ke koleksi `notices` lewat
 *      {@see BillingStore::update()} (transaksi atomik, bukan file JSON).
 *
 * Kegagalan SMTP **tidak pernah** menggagalkan tick billing: setiap user
 * diproses independen dan exception dikonversi menjadi status `failed`.
 * Kelas ini tanpa properti statik dan tanpa cache lintas-request.
 */
final class CreditNotifier
{
    /** Maksimum baris app di isi email. */
    private const MAX_APPS = 20;

    /** Panjang maksimum pesan error yang disimpan (karakter). */
    private const ERROR_MAX_LENGTH = 500;

    private BillingStore $store;
    private AppStore $apps;
    private UserStore $users;
    private ?CreditAccount $account;
    private ?Mailer $mailer;

    /** @var callable|null fn(string $message): void */
    private $logger;

    private ?UsageMeter $meter;
    private ?string $brandName;

    public function __construct(
        ?BillingStore $store = null,
        ?AppStore $apps = null,
        ?UserStore $users = null,
        ?CreditAccount $account = null,
        ?Mailer $mailer = null,
        ?callable $logger = null,
        ?UsageMeter $meter = null,
        ?string $brandName = null,
    ) {
        $this->store = $store ?? new BillingStore();
        $this->apps = $apps ?? new AppStore();
        $this->users = $users ?? new UserStore();
        $this->account = $account;
        $this->mailer = $mailer;
        $this->logger = $logger;
        $this->meter = $meter;
        $this->brandName = $brandName;
    }

    /**
     * Jalankan satu putaran notifikasi.
     *
     * @param string|null $now ISO 8601/tanggal (null = sekarang, timezone app)
     * @param bool $force lewati gate tanggal (tetap idempoten per periode)
     * @return array{checked:int,sent:int,failed:int,skipped:int,recipients:array<int,string>}
     */
    public function run(?string $now = null, bool $force = false): array
    {
        $summary = ['checked' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'recipients' => []];

        // Fitur billing mati total = tidak ada tagihan, jadi notifikasi pun mati
        // (CLI `notify` tetap menghormati flag ini).
        if (!(bool) config('deploy.billing_enabled', true)) {
            return $summary;
        }
        if (!$force && BillingPeriod::dayOfMonth($now) < $this->noticeDay()) {
            return $summary;
        }

        $timezone = $this->timezone();
        $moment = $this->moment($now, $timezone);
        $today = $moment->format('Y-m-d');
        $attemptAt = $moment->format(DATE_ATOM);

        $period = BillingPeriod::current($now);
        $target = BillingPeriod::next($period);

        $usage = $this->meter()->summary();
        $appStatus = [];
        foreach ($this->apps->all() as $app) {
            if (!is_array($app)) {
                continue;
            }
            $appId = (string) ($app['id'] ?? '');
            if ($appId !== '') {
                $appStatus[$appId] = (string) ($app['status'] ?? '');
            }
        }

        $account = $this->account ?? new CreditAccount($this->store, $this->users);
        $notices = $this->store->notices();

        $mailerResolved = false;
        $mailer = $this->mailer;

        foreach ($this->users->all() as $user) {
            if (!is_array($user)) {
                continue;
            }
            $userId = (string) ($user['id'] ?? '');
            if ($userId === '') {
                continue;
            }
            if ($this->users->roleOf($user) !== UserStore::ROLE_MEMBER) {
                continue; // admin dikecualikan (gratis)
            }

            $forecast = CreditForecast::forOwner(
                $userId,
                $usage,
                $appStatus,
                $account->balance($userId),
                $target
            );
            if ($forecast['required'] <= 0.0 || $forecast['balance'] >= $forecast['required']) {
                continue; // saldo cukup / tidak ada biaya
            }

            $summary['checked']++;

            $id = $userId . ':' . $period;
            $existing = is_array($notices[$id] ?? null) ? $notices[$id] : null;
            $attempts = 0;
            if ($existing !== null) {
                if ((string) ($existing['status'] ?? '') === 'sent') {
                    continue; // terminal — sekali per periode
                }
                if ($this->attemptedToday((string) ($existing['last_attempt_at'] ?? ''), $timezone, $today)) {
                    continue; // batas retry 1× per hari
                }
                $attempts = (int) ($existing['attempts'] ?? 0);
            }

            $username = (string) ($user['username'] ?? '');
            $email = $this->users->emailOf($user);
            $reason = '';
            $status = 'skipped';
            $error = '';
            $sentAt = null;

            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $reason = 'no_email';
            } else {
                if (!$mailerResolved) {
                    $mailer = $this->mailer ?? MailConfig::fromConfig()->mailer();
                    $mailerResolved = true;
                }
                if ($mailer === null) {
                    $reason = 'mail_unconfigured';
                } else {
                    try {
                        [$subject, $text, $html] = $this->compose($username, $forecast, $target);
                        $mailer->send($email, $subject, $text, $html);
                        $status = 'sent';
                        $sentAt = $attemptAt;
                        $summary['sent']++;
                        $summary['recipients'][] = $email;
                    } catch (Throwable $e) {
                        $status = 'failed';
                        $error = $this->sanitizeError($e->getMessage());
                        $summary['failed']++;
                    }
                }
            }
            if ($status === 'skipped') {
                $summary['skipped']++;
            }

            $attempts++;
            $notice = [
                'id' => $id,
                'user_id' => $userId,
                'username' => $username,
                'email' => $email,
                'period' => $period,
                'target_period' => $target,
                'status' => $status,
                'reason' => $reason,
                'attempts' => $attempts,
                'last_attempt_at' => $attemptAt,
                'sent_at' => $sentAt,
                'balance' => $forecast['balance'],
                'pending' => $forecast['pending'],
                'next_month' => $forecast['next_month'],
                'required' => $forecast['required'],
                'deficit' => $forecast['deficit'],
                'error' => $error,
            ];
            $notices[$id] = $notice;

            $this->store->update(static function (array &$data) use ($id, $notice): void {
                if (!is_array($data['notices'] ?? null)) {
                    $data['notices'] = [];
                }
                $data['notices'][$id] = $notice;
            });

            $this->log($notice);
        }

        return $summary;
    }

    /**
     * Susun subjek + body (teks & HTML sederhana).
     *
     * @param array{pending:float,next_month:float,required:float,balance:float,deficit:float,sufficient:bool,apps:array<int,array{id:string,name:string,monthly:float}>} $forecast
     * @return array{0:string,1:string,2:string}
     */
    private function compose(string $username, array $forecast, string $target): array
    {
        $brand = $this->brand();
        $label = BillingPeriod::label($target);
        $subject = sprintf('[%s] Kredit tidak cukup untuk %s', $brand, $label);
        // Header email satu baris: netralkan CR/LF dari nilai brand.
        $subject = trim((string) preg_replace('/[\r\n]+/', ' ', $subject));

        $balance = Pricing::format($forecast['balance']);
        $pending = Pricing::format($forecast['pending']);
        $nextMonth = Pricing::format($forecast['next_month']);
        $required = Pricing::format($forecast['required']);
        $deficit = Pricing::format($forecast['deficit']);

        $apps = array_slice($forecast['apps'], 0, self::MAX_APPS);

        $lines = [
            'Halo ' . ($username !== '' ? $username : 'pengguna') . ',',
            '',
            'Saldo kredit Anda saat ini ' . $balance . ' kredit.',
            'Tagihan bulan berjalan yang belum tertagih: ' . $pending . ' kredit.',
            'Proyeksi biaya bulan depan (' . $label . '): ' . $nextMonth . ' kredit.',
            'Total kebutuhan kredit: ' . $required . ' kredit.',
            'Kekurangan kredit: ' . $deficit . ' kredit.',
            '',
            'App yang berjalan dan estimasi biaya bulanan:',
        ];
        if ($apps === []) {
            $lines[] = '- (tidak ada app berjalan)';
        } else {
            foreach ($apps as $app) {
                $lines[] = '- ' . $this->appLabel($app) . ': ' . Pricing::format($app['monthly']) . ' kredit/bulan';
            }
        }
        $lines[] = '';
        $lines[] = 'Silakan tambah saldo kredit sebelum ' . $label . ' agar app Anda tetap berjalan.';

        $link = $this->creditsUrl();
        if ($link !== '') {
            $lines[] = 'Kelola kredit: ' . $link;
        }

        return [$subject, implode("\n", $lines) . "\n", $this->composeHtml($username, $forecast, $label, $link, $apps)];
    }

    /**
     * @param array{balance:float,pending:float,next_month:float,required:float,deficit:float} $forecast
     * @param array<int,array{id:string,name:string,monthly:float}> $apps
     */
    private function composeHtml(string $username, array $forecast, string $label, string $link, array $apps): string
    {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

        $items = '';
        if ($apps === []) {
            $items = '<li>(tidak ada app berjalan)</li>';
        } else {
            foreach ($apps as $app) {
                $items .= '<li>' . $e($this->appLabel($app)) . ' — '
                    . $e(Pricing::format($app['monthly'])) . ' kredit/bulan</li>';
            }
        }

        $linkHtml = $link !== ''
            ? '<p><a href="' . $e($link) . '">Kelola kredit</a></p>'
            : '';

        return '<div style="font-family:system-ui,-apple-system,Segoe UI,sans-serif;color:#111827;line-height:1.5">'
            . '<h2 style="margin:0 0 12px">Kredit tidak cukup untuk ' . $e($label) . '</h2>'
            . '<p>Halo ' . $e($username !== '' ? $username : 'pengguna') . ',</p>'
            . '<table cellpadding="4" cellspacing="0" style="border-collapse:collapse">'
            . '<tr><td>Saldo kredit saat ini</td><td align="right">' . $e(Pricing::format($forecast['balance'])) . '</td></tr>'
            . '<tr><td>Tagihan bulan berjalan (belum tertagih)</td><td align="right">' . $e(Pricing::format($forecast['pending'])) . '</td></tr>'
            . '<tr><td>Proyeksi bulan depan (' . $e($label) . ')</td><td align="right">' . $e(Pricing::format($forecast['next_month'])) . '</td></tr>'
            . '<tr><td><strong>Total kebutuhan</strong></td><td align="right"><strong>' . $e(Pricing::format($forecast['required'])) . '</strong></td></tr>'
            . '<tr><td><strong>Kekurangan</strong></td><td align="right"><strong>' . $e(Pricing::format($forecast['deficit'])) . '</strong></td></tr>'
            . '</table>'
            . '<p><strong>App yang berjalan (estimasi bulanan):</strong></p>'
            . '<ul>' . $items . '</ul>'
            . '<p>Silakan tambah saldo kredit sebelum ' . $e($label) . ' agar app Anda tetap berjalan.</p>'
            . $linkHtml
            . '</div>';
    }

    /**
     * @param array{id:string,name:string,monthly:float} $app
     */
    private function appLabel(array $app): string
    {
        return $app['name'] !== '' ? $app['name'] : $app['id'];
    }

    /**
     * URL halaman kredit untuk email — hanya bila `APP_URL` dikonfigurasi.
     */
    private function creditsUrl(): string
    {
        $base = trim((string) config('deploy.app_url', ''));
        if ($base === '') {
            return '';
        }

        return rtrim($base, '/') . '/credits';
    }

    /**
     * Nama brand: dari parameter (tes) atau `BrandingManager` — dibaca **hanya**
     * saat benar-benar mengirim.
     */
    private function brand(): string
    {
        $brand = trim((string) ($this->brandName ?? ''));
        if ($brand !== '') {
            return $brand;
        }
        try {
            $brand = trim((new BrandingManager())->name());
        } catch (Throwable) {
            $brand = '';
        }

        return $brand !== '' ? $brand : 'Rames';
    }

    /**
     * Apakah percobaan terakhir terjadi pada hari yang sama (timezone app)?
     */
    private function attemptedToday(string $lastAttemptAt, DateTimeZone $timezone, string $today): bool
    {
        if (trim($lastAttemptAt) === '') {
            return false;
        }
        try {
            return (new DateTimeImmutable($lastAttemptAt))
                ->setTimezone($timezone)
                ->format('Y-m-d') === $today;
        } catch (Throwable) {
            return false; // nilai rusak ⇒ anggap belum dicoba hari ini
        }
    }

    /**
     * Nilai `BILLING_NOTICE_DAY` dijepit 1..28 (di atas 28 bisa melewati bulan).
     */
    private function noticeDay(): int
    {
        $day = (int) config('deploy.billing_notice_day', 25);

        return max(1, min(28, $day));
    }

    private function moment(?string $now, DateTimeZone $timezone): DateTimeImmutable
    {
        if ($now === null || trim($now) === '') {
            return new DateTimeImmutable('now', $timezone);
        }

        return new DateTimeImmutable($now, $timezone);
    }

    private function timezone(): DateTimeZone
    {
        $name = trim((string) config('app.default_timezone', 'Asia/Jakarta'));
        if ($name === '') {
            $name = 'Asia/Jakarta';
        }
        try {
            return new DateTimeZone($name);
        } catch (Throwable) {
            return new DateTimeZone('Asia/Jakarta');
        }
    }

    private function meter(): UsageMeter
    {
        return $this->meter ?? new UsageMeter($this->apps, $this->store, $this->users, null, null, $this->logger);
    }

    /**
     * Satu baris log ringkas per aksi (tanpa secret/isi email).
     *
     * @param array<string,mixed> $notice
     */
    private function log(array $notice): void
    {
        if ($this->logger === null) {
            return;
        }
        $line = sprintf(
            'notice %s user=%s period=%s target=%s to=%s deficit=%s',
            (string) ($notice['status'] ?? ''),
            (string) ($notice['user_id'] ?? ''),
            (string) ($notice['period'] ?? ''),
            (string) ($notice['target_period'] ?? ''),
            (string) ($notice['email'] ?? ''),
            Pricing::format((float) ($notice['deficit'] ?? 0.0))
        );
        $reason = (string) ($notice['reason'] ?? '');
        if ($reason !== '') {
            $line .= ' reason=' . $reason;
        }
        $error = (string) ($notice['error'] ?? '');
        if ($error !== '') {
            $line .= ' error=' . $error;
        }
        ($this->logger)($line);
    }

    private function sanitizeError(string $message): string
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $message));
        // Pertahanan berlapis: implementasi `Mailer` lain bisa memuat password
        // SMTP di pesannya — jangan sampai tercatat di audit/log.
        $password = (string) config('deploy.mail_password', '');
        if ($password !== '') {
            $message = str_replace($password, '***', $message);
        }
        if ($message === '') {
            $message = 'pengiriman email gagal tanpa pesan';
        }

        return function_exists('mb_substr')
            ? mb_substr($message, 0, self::ERROR_MAX_LENGTH, 'UTF-8')
            : substr($message, 0, self::ERROR_MAX_LENGTH);
    }
}
