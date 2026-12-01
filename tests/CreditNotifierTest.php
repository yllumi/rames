<?php
declare(strict_types=1);

namespace Tests;

use app\library\Auth\UserStore;
use app\library\Billing\BillingStore;
use app\library\Billing\CreditNotifier;
use app\library\Billing\UsageMeter;
use app\library\Mail\MailError;
use app\library\Mail\Mailer;
use app\library\Storage\AppStore;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use Tests\Support\SqliteFixture;
use Webman\Config;

/**
 * Test `CreditNotifier` — notifikasi email "kredit tidak cukup untuk bulan
 * berikutnya" (docs/SPECS.md §7.12).
 *
 * Tanpa jaringan & tanpa data runtime: store SQLite temp, mailer palsu
 * (anonymous class), brand di-inject, seluruh config dimuat dari direktori
 * temp (dipulihkan di tearDown).
 */
class CreditNotifierTest extends TestCase
{
    private const DAY_25 = '2026-10-25T10:00:00+07:00';
    private const DAY_26 = '2026-10-26T09:00:00+07:00';
    private const BEFORE_DAY = '2026-10-24T23:59:00+07:00';

    private string $tmp;
    private string $db;
    private AppStore $apps;
    private BillingStore $billing;
    private UserStore $users;

    /** @var array<string,mixed> */
    private array $configState = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames-notifier-' . bin2hex(random_bytes(5));
        mkdir($this->tmp . '/config', 0777, true);
        $this->configState = $this->snapshotConfigState();
        $this->useConfig([]);

        $this->db = $this->tmp . '/rames-notifier.sqlite';
        SqliteFixture::users($this->db, [
            ['id' => 'u1', 'username' => 'admin', 'password_hash' => 'x', 'role' => 'admin', 'created_at' => '', 'email' => 'admin@example.test'],
            ['id' => 'u2', 'username' => 'member', 'password_hash' => 'x', 'role' => 'member', 'created_at' => '', 'email' => 'member@example.test'],
            ['id' => 'u3', 'username' => 'tanpa-email', 'password_hash' => 'x', 'role' => 'member', 'created_at' => ''],
        ]);

        $this->apps = new AppStore($this->db);
        $this->billing = new BillingStore($this->db);
        $this->users = new UserStore($this->db);
    }

    protected function tearDown(): void
    {
        $this->restoreConfigState($this->configState);
        $this->removeDir($this->tmp);
    }

    public function testBeforeNoticeDaySendsNothing(): void
    {
        $this->runningApp('web', 'u2');
        $this->seedUsage((string) $this->apps->all()[0]['id'], 'u2', 60.0);
        $mailer = $this->mailer();

        $summary = $this->notifier($mailer)->run(self::BEFORE_DAY);

        $this->assertSame(
            ['checked' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'recipients' => []],
            $summary
        );
        $this->assertSame([], $mailer->sent);
        $this->assertSame([], $this->billing->notices());
    }

    public function testForceBypassesDayGateButStaysIdempotent(): void
    {
        $this->runningApp('web', 'u2');
        $this->seedUsage((string) $this->apps->all()[0]['id'], 'u2', 60.0);
        $mailer = $this->mailer();

        $summary = $this->notifier($mailer)->run(self::BEFORE_DAY, true);

        $this->assertSame(1, $summary['sent']);
        $this->assertSame(['member@example.test'], $summary['recipients']);

        $again = $this->notifier($mailer)->run(self::BEFORE_DAY, true);
        $this->assertSame(0, $again['sent'], 'forced kedua tidak mengirim ulang');
        $this->assertCount(1, $mailer->sent);
    }

    public function testNoticeDaySendsOnceAndSecondRunIsIdempotent(): void
    {
        $this->useConfig(['app_url' => 'https://panel.example.test/']);
        $this->runningApp('web', 'u2');
        $this->seedUsage((string) $this->apps->all()[0]['id'], 'u2', 60.0);
        $this->setBalance('u2', 100.0);
        $mailer = $this->mailer();

        $summary = $this->notifier($mailer)->run(self::DAY_25);

        $this->assertSame(1, $summary['checked']);
        $this->assertSame(1, $summary['sent']);
        $this->assertSame(0, $summary['failed']);
        $this->assertSame(0, $summary['skipped']);
        $this->assertSame(['member@example.test'], $summary['recipients']);
        $this->assertCount(1, $mailer->sent);

        $email = $mailer->sent[0];
        $this->assertSame('member@example.test', $email['to']);
        $this->assertSame('[Rames] Kredit tidak cukup untuk November 2026', $email['subject']);
        $this->assertStringContainsString('Saldo kredit Anda saat ini 100.00 kredit.', $email['text']);
        $this->assertStringContainsString('Tagihan bulan berjalan yang belum tertagih: 60.00 kredit.', $email['text']);
        $this->assertStringContainsString('Proyeksi biaya bulan depan (November 2026): 86400.00 kredit.', $email['text']);
        $this->assertStringContainsString('Total kebutuhan kredit: 86460.00 kredit.', $email['text']);
        $this->assertStringContainsString('Kekurangan kredit: 86360.00 kredit.', $email['text']);
        $this->assertStringContainsString('- web: 86400.00 kredit/bulan', $email['text']);
        $this->assertStringContainsString('https://panel.example.test/credits', $email['text']);
        $this->assertStringContainsString('https://panel.example.test/credits', $email['html']);

        $notice = $this->billing->notices()['u2:2026-10'];
        $this->assertSame('sent', $notice['status']);
        $this->assertSame('', $notice['reason']);
        $this->assertSame('2026-10', $notice['period']);
        $this->assertSame('2026-11', $notice['target_period']);
        $this->assertSame(1, $notice['attempts']);
        $this->assertSame(self::DAY_25, $notice['last_attempt_at']);
        $this->assertSame(self::DAY_25, $notice['sent_at']);
        $this->assertSame(100.0, $notice['balance']);
        $this->assertSame(60.0, $notice['pending']);
        $this->assertSame(86400.0, $notice['next_month']);
        $this->assertSame(86460.0, $notice['required']);
        $this->assertSame(86360.0, $notice['deficit']);
        $this->assertSame('member@example.test', $notice['email']);

        // Run kedua hari yang sama: tidak kirim ulang, attempts tidak bertambah.
        $again = $this->notifier($mailer)->run('2026-10-25T12:00:00+07:00');
        $this->assertSame(1, $again['checked']);
        $this->assertSame(0, $again['sent']);
        $this->assertCount(1, $mailer->sent);
        $this->assertSame(1, $this->billing->notices()['u2:2026-10']['attempts']);

        // Hari berikutnya pun `sent` tetap terminal (sekali per periode).
        $tomorrow = $this->notifier($mailer)->run(self::DAY_26);
        $this->assertSame(0, $tomorrow['sent']);
        $this->assertCount(1, $mailer->sent);
    }

    public function testStoppedAppIsNotProjected(): void
    {
        $running = $this->runningApp('web', 'u2');
        $stopped = $this->stoppedApp('db', 'u2');
        $this->seedUsage((string) $running['id'], 'u2', 60.0, 'web');
        $this->seedUsage((string) $stopped['id'], 'u2', 10.0, 'db');
        $mailer = $this->mailer();

        $this->notifier($mailer)->run(self::DAY_25);

        $notice = $this->billing->notices()['u2:2026-10'];
        $this->assertSame(70.0, $notice['pending'], 'pending app stopped tetap dihitung');
        $this->assertSame(86400.0, $notice['next_month'], 'proyeksi hanya app running');
        $this->assertSame(86470.0, $notice['required']);
    }

    public function testSufficientBalanceSendsNothing(): void
    {
        $this->runningApp('web', 'u2');
        $this->seedUsage((string) $this->apps->all()[0]['id'], 'u2', 60.0);
        $this->setBalance('u2', 200000.0);
        $mailer = $this->mailer();

        $summary = $this->notifier($mailer)->run(self::DAY_25);

        $this->assertSame(0, $summary['checked']);
        $this->assertSame(0, $summary['sent']);
        $this->assertSame([], $mailer->sent);
        $this->assertSame([], $this->billing->notices());
    }

    public function testMemberWithoutEmailIsSkippedAndRetriedTomorrow(): void
    {
        $this->runningApp('web', 'u3');
        $this->seedUsage((string) $this->apps->all()[0]['id'], 'u3', 60.0);
        $mailer = $this->mailer();
        $logs = [];

        $summary = $this->notifier($mailer, function (string $message) use (&$logs): void {
            $logs[] = $message;
        })->run(self::DAY_25);

        $this->assertSame(1, $summary['checked']);
        $this->assertSame(0, $summary['sent']);
        $this->assertSame(1, $summary['skipped']);
        $this->assertSame([], $mailer->sent);

        $notice = $this->billing->notices()['u3:2026-10'];
        $this->assertSame('skipped', $notice['status']);
        $this->assertSame('no_email', $notice['reason']);
        $this->assertSame(1, $notice['attempts']);
        $this->assertSame('2026-10-25', substr((string) $notice['last_attempt_at'], 0, 10));
        $this->assertNotNull($this->findLog($logs, 'reason=no_email'));

        // Hari yang sama: tidak dicoba ulang.
        $sameDay = $this->notifier($mailer)->run('2026-10-25T18:00:00+07:00');
        $this->assertSame(0, $sameDay['skipped']);
        $this->assertSame(1, $this->billing->notices()['u3:2026-10']['attempts']);

        // Besok: dicoba lagi (maks 1× per hari) → tetap skipped, attempts naik.
        $nextDay = $this->notifier($mailer)->run(self::DAY_26);
        $this->assertSame(1, $nextDay['skipped']);
        $notice = $this->billing->notices()['u3:2026-10'];
        $this->assertSame(2, $notice['attempts']);
        $this->assertSame('2026-10-26', substr((string) $notice['last_attempt_at'], 0, 10));
    }

    public function testSmtpFailureMarksFailedAndRetriesTomorrow(): void
    {
        $this->runningApp('web', 'u2');
        $this->seedUsage((string) $this->apps->all()[0]['id'], 'u2', 60.0);
        $mailer = $this->mailer('Connection refused');

        $summary = $this->notifier($mailer)->run(self::DAY_25);

        $this->assertSame(1, $summary['failed']);
        $this->assertSame(0, $summary['sent']);
        $notice = $this->billing->notices()['u2:2026-10'];
        $this->assertSame('failed', $notice['status']);
        $this->assertSame('Connection refused', $notice['error']);
        $this->assertSame(1, $notice['attempts']);
        $this->assertNull($notice['sent_at']);

        $sameDay = $this->notifier($mailer)->run('2026-10-25T20:00:00+07:00');
        $this->assertSame(0, $sameDay['failed']);
        $this->assertSame(1, $this->billing->notices()['u2:2026-10']['attempts']);

        $nextDay = $this->notifier($mailer)->run(self::DAY_26);
        $this->assertSame(1, $nextDay['failed']);
        $this->assertSame(2, $this->billing->notices()['u2:2026-10']['attempts']);
    }

    public function testUnconfiguredMailIsSkippedAndRetriedTomorrow(): void
    {
        $this->runningApp('web', 'u2');
        $this->seedUsage((string) $this->apps->all()[0]['id'], 'u2', 60.0);

        // Mailer null + MAIL_HOST kosong di config temp ⇒ skipped, bukan gagal.
        $summary = $this->notifier(null)->run(self::DAY_25);

        $this->assertSame(1, $summary['skipped']);
        $this->assertSame(0, $summary['failed']);
        $notice = $this->billing->notices()['u2:2026-10'];
        $this->assertSame('skipped', $notice['status']);
        $this->assertSame('mail_unconfigured', $notice['reason']);

        $nextDay = $this->notifier(null)->run(self::DAY_26);
        $this->assertSame(1, $nextDay['skipped'], 'besok dicoba lagi (maks 1× per hari)');
        $notice = $this->billing->notices()['u2:2026-10'];
        $this->assertSame('skipped', $notice['status']);
        $this->assertSame('mail_unconfigured', $notice['reason']);
        $this->assertSame(2, $notice['attempts']);
    }

    public function testAdminIsExempt(): void
    {
        $this->runningApp('web', 'u1');
        $this->seedUsage((string) $this->apps->all()[0]['id'], 'u1', 60.0);
        $mailer = $this->mailer();

        $summary = $this->notifier($mailer)->run(self::DAY_25);

        $this->assertSame(0, $summary['checked']);
        $this->assertSame([], $mailer->sent);
        $this->assertSame([], $this->billing->notices());
    }

    // ------------------------------------------------------------------
    // Helper
    // ------------------------------------------------------------------

    /**
     * Mailer palsu: merekam email; `$failWith` membuat `send()` melempar MailError.
     *
     * @return Mailer&object{sent:array<int,array{to:string,subject:string,text:string,html:string}>,failWith:?string}
     */
    private function mailer(?string $failWith = null): Mailer
    {
        return new class ($failWith) implements Mailer {
            /** @var array<int,array{to:string,subject:string,text:string,html:string}> */
            public array $sent = [];
            public ?string $failWith;

            public function __construct(?string $failWith)
            {
                $this->failWith = $failWith;
            }

            public function send(string $to, string $subject, string $text, string $html = ''): void
            {
                if ($this->failWith !== null) {
                    throw new MailError($this->failWith);
                }
                $this->sent[] = ['to' => $to, 'subject' => $subject, 'text' => $text, 'html' => $html];
            }
        };
    }

    private function notifier(?Mailer $mailer, ?callable $logger = null): CreditNotifier
    {
        return new CreditNotifier(
            $this->billing,
            $this->apps,
            $this->users,
            null,
            $mailer,
            $logger,
            new UsageMeter($this->apps, $this->billing, $this->users),
            'Rames'
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function runningApp(string $name, string $owner): array
    {
        return $this->apps->create([
            'name' => $name,
            'owner_id' => $owner,
            'status' => 'running',
            'limits' => ['web' => ['cpus' => 1.0, 'memory_mb' => 1024]],
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    private function stoppedApp(string $name, string $owner): array
    {
        return $this->apps->create([
            'name' => $name,
            'owner_id' => $owner,
            'status' => 'stopped',
            'limits' => ['web' => ['cpus' => 1.0, 'memory_mb' => 1024]],
        ]);
    }

    private function seedUsage(string $appId, string $owner, float $credits, string $name = 'web'): void
    {
        $this->billing->update(function (array &$data) use ($appId, $owner, $credits, $name): void {
            $data['usage'][$appId] = [
                'name' => $name,
                'owner_id' => $owner,
                'period' => '2026-10',
                'seconds_pending' => 3600,
                'credits_pending' => $credits,
                'backup_credits_pending' => 0.0,
            ];
        });
    }

    private function setBalance(string $userId, float $balance): void
    {
        $this->billing->update(function (array &$data) use ($userId, $balance): void {
            $data['users'][$userId] = ['balance' => $balance, 'updated_at' => '', 'ledger' => []];
        });
    }

    /**
     * @param array<int,string> $logs
     */
    private function findLog(array $logs, string $needle): ?string
    {
        foreach ($logs as $line) {
            if (str_contains($line, $needle)) {
                return $line;
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function useConfig(array $overrides): void
    {
        Config::clear();
        file_put_contents($this->tmp . '/config/app.php', "<?php return [];\n");
        file_put_contents(
            $this->tmp . '/config/deploy.php',
            '<?php return ' . var_export([
                'sqlite_file' => $this->tmp . '/rames-notifier.sqlite',
                'database_path' => $this->tmp,
                'billing_log_path' => $this->tmp . '/logs',
                'billing_notice_day' => 25,
            ] + $overrides, true) . ';' . PHP_EOL
        );
        Config::load($this->tmp . '/config');
    }

    /**
     * @return array<string,mixed>
     */
    private function snapshotConfigState(): array
    {
        $state = [];
        foreach (['config', 'configPath', 'loaded', 'flatCache'] as $name) {
            $prop = new ReflectionProperty(Config::class, $name);
            $prop->setAccessible(true);
            $state[$name] = $prop->getValue(null);
        }

        return $state;
    }

    /**
     * @param array<string,mixed> $state
     */
    private function restoreConfigState(array $state): void
    {
        foreach ($state as $name => $value) {
            $prop = new ReflectionProperty(Config::class, $name);
            $prop->setAccessible(true);
            $prop->setValue(null, $value);
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
