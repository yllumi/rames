<?php
declare(strict_types=1);

namespace Tests;

use app\library\Mail\MailConfig;
use app\library\Mail\MailError;
use app\library\Mail\SmtpMailer;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Webman\Config;

/**
 * Test konfigurasi email (`MailConfig`) + validasi transport (`SmtpMailer`).
 *
 * Tidak ada koneksi jaringan: pengujian `SmtpMailer` hanya memastikan alamat
 * penerima divalidasi SEBELUM socket dibuka. Path config temp — config runtime
 * tidak dibaca/diubah permanen (dipulihkan di tearDown).
 */
class MailConfigTest extends TestCase
{
    private string $tmp;

    /** @var array<string,mixed> */
    private array $configState = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rames-mailcfg-' . bin2hex(random_bytes(5));
        mkdir($this->tmp . '/config', 0777, true);
        $this->configState = $this->snapshotConfigState();
        file_put_contents($this->tmp . '/config/app.php', "<?php return [];\n");
    }

    protected function tearDown(): void
    {
        $this->restoreConfigState($this->configState);
        @unlink($this->tmp . '/config/app.php');
        @unlink($this->tmp . '/config/deploy.php');
        @rmdir($this->tmp . '/config');
        @rmdir($this->tmp);
    }

    public function testNormalizesPortEncryptionAndTimeout(): void
    {
        $config = new MailConfig('smtp.example.test', 0, '', '', 'SSL', 'no-reply@example.test', '', 99);
        $this->assertSame(587, $config->port, 'port ≤ 0 → 587');
        $this->assertSame('ssl', $config->encryption, 'encryption dinormalisasi huruf kecil');
        $this->assertSame(30, $config->timeout, 'timeout dijepit ≤ 30');

        $unknown = new MailConfig('smtp.example.test', 2525, '', '', 'starttls', 'no-reply@example.test', '', 0);
        $this->assertSame('tls', $unknown->encryption, 'nilai tak dikenal → tls');
        $this->assertSame(1, $unknown->timeout, 'timeout dijepit ≥ 1');
    }

    public function testIsConfiguredRequiresHostPortAndValidSender(): void
    {
        $this->assertFalse((new MailConfig('', 587, '', '', 'tls', 'no-reply@example.test'))->isConfigured());
        $this->assertFalse((new MailConfig('smtp.example.test', 70000, '', '', 'tls', 'no-reply@example.test'))->isConfigured());
        $this->assertFalse((new MailConfig('smtp.example.test', 587, '', '', 'tls', 'bukan-email'))->isConfigured());
        $this->assertTrue((new MailConfig('smtp.example.test', 587, '', '', 'tls', 'no-reply@example.test'))->isConfigured());
    }

    public function testMailerIsNullWhenUnconfigured(): void
    {
        $this->assertNull((new MailConfig())->mailer());
    }

    public function testMailerReturnsSmtpTransportWhenConfigured(): void
    {
        $config = new MailConfig('smtp.example.test', 587, 'user', 'secret', 'tls', 'no-reply@example.test', 'Rames', 10);

        $this->assertInstanceOf(SmtpMailer::class, $config->mailer());
        // Password tidak pernah tampil di representasi apa pun (readonly, tanpa __toString).
        $this->assertSame('secret', $config->password);
    }

    public function testFromConfigReadsDeployKeys(): void
    {
        file_put_contents(
            $this->tmp . '/config/deploy.php',
            '<?php return ' . var_export([
                'mail_host' => 'smtp.mail.test',
                'mail_port' => 465,
                'mail_username' => 'user',
                'mail_password' => 'p@ss',
                'mail_encryption' => 'SSL',
                'mail_from' => 'no-reply@mail.test',
                'mail_from_name' => 'Rames',
                'mail_timeout' => 12,
            ], true) . ';' . PHP_EOL
        );
        Config::load($this->tmp . '/config');

        $config = MailConfig::fromConfig();

        $this->assertSame('smtp.mail.test', $config->host);
        $this->assertSame(465, $config->port);
        $this->assertSame('user', $config->username);
        $this->assertSame('p@ss', $config->password);
        $this->assertSame('ssl', $config->encryption);
        $this->assertSame('no-reply@mail.test', $config->from);
        $this->assertSame('Rames', $config->fromName);
        $this->assertSame(12, $config->timeout);
        $this->assertTrue($config->isConfigured());
    }

    public function testSmtpMailerRejectsInvalidRecipientWithoutConnecting(): void
    {
        $mailer = new SmtpMailer(new MailConfig(
            'smtp.invalid',
            2525,
            '',
            '',
            'none',
            'no-reply@example.test',
            '',
            1
        ));

        $started = microtime(true);
        try {
            $mailer->send('bukan-email', 'Subjek', 'Body');
            $this->fail('Alamat penerima tidak valid harus melempar MailError.');
        } catch (MailError $e) {
            $this->assertStringContainsString('tidak valid', $e->getMessage());
        }
        $this->assertLessThan(1.0, microtime(true) - $started, 'validasi terjadi sebelum koneksi');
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
}
