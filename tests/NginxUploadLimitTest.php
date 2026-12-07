<?php
declare(strict_types=1);

namespace Tests;

use app\library\Nginx\NginxUploadLimit;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Unit test NginxUploadLimit — parsing input form, pembacaan data app yang
 * toleran, dan bentuk direktif `client_max_body_size`.
 *
 * Kontrak: `0`/kosong = tidak ada direktif (warisi default host); rentang sah
 * 1..10240 MB; data `apps.json` rusak tidak boleh menggagalkan render config.
 */
class NginxUploadLimitTest extends TestCase
{
    public function testParseEmptyNullAndZeroMeanNoDirective(): void
    {
        $this->assertSame(0, NginxUploadLimit::parse(null));
        $this->assertSame(0, NginxUploadLimit::parse(''));
        $this->assertSame(0, NginxUploadLimit::parse('   '));
        $this->assertSame(0, NginxUploadLimit::parse(0));
        $this->assertSame(0, NginxUploadLimit::parse('0'));
        $this->assertSame(0, NginxUploadLimit::parse('0000'));
    }

    public function testParseDigitStringAndInt(): void
    {
        $this->assertSame(512, NginxUploadLimit::parse('512'));
        $this->assertSame(512, NginxUploadLimit::parse(512));
        $this->assertSame(512, NginxUploadLimit::parse(' 512 '), 'spasi pinggir dipangkas');
        $this->assertSame(1, NginxUploadLimit::parse('1'));
        $this->assertSame(NginxUploadLimit::MAX_MB, NginxUploadLimit::parse((string) NginxUploadLimit::MAX_MB));
        $this->assertSame(NginxUploadLimit::MAX_MB, NginxUploadLimit::parse(NginxUploadLimit::MAX_MB));
    }

    public function testParseRejectsNegative(): void
    {
        foreach (['-1', '-1024'] as $raw) {
            try {
                NginxUploadLimit::parse($raw);
                $this->fail("parse('{$raw}') seharusnya melempar");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('0–10240 MB', $e->getMessage());
                $this->assertStringContainsString('default host', $e->getMessage());
            }
        }
    }

    public function testParseRejectsNonNumeric(): void
    {
        foreach (['abc', '12mb', '1.5', '1,5', '+5', '1 2', '512M'] as $raw) {
            try {
                NginxUploadLimit::parse($raw);
                $this->fail("parse('{$raw}') seharusnya melempar");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('angka bulat', $e->getMessage());
            }
        }
    }

    public function testParseRejectsOtherTypes(): void
    {
        foreach ([true, false, 1.5, ['512'], new \stdClass()] as $raw) {
            try {
                NginxUploadLimit::parse($raw);
                $this->fail('tipe selain int/string digit harus ditolak');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('0–10240 MB', $e->getMessage());
            }
        }
    }

    public function testParseRejectsAboveMax(): void
    {
        $above = NginxUploadLimit::MAX_MB + 1;
        foreach ([$above, (string) $above, '99999999999999999999'] as $raw) {
            try {
                NginxUploadLimit::parse($raw);
                $this->fail('nilai di atas MAX harus ditolak');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('0–10240 MB', $e->getMessage());
            }
        }
    }

    public function testFromAppReadsValidValue(): void
    {
        $this->assertSame(512, NginxUploadLimit::fromApp(['nginx_upload_limit_mb' => 512]));
        $this->assertSame(64, NginxUploadLimit::fromApp(['nginx_upload_limit_mb' => '64']));
        $this->assertSame(0, NginxUploadLimit::fromApp(['nginx_upload_limit_mb' => 0]));
    }

    public function testFromAppToleratesAbsentAndBrokenValues(): void
    {
        $this->assertSame(0, NginxUploadLimit::fromApp([]), 'field absen = tanpa direktif');
        $this->assertSame(0, NginxUploadLimit::fromApp(['name' => 'app']));
        $this->assertSame(0, NginxUploadLimit::fromApp(['nginx_upload_limit_mb' => null]));
        $this->assertSame(0, NginxUploadLimit::fromApp(['nginx_upload_limit_mb' => 'banyak']));
        $this->assertSame(0, NginxUploadLimit::fromApp(['nginx_upload_limit_mb' => -5]));
        $this->assertSame(0, NginxUploadLimit::fromApp(['nginx_upload_limit_mb' => ['512']]));
        $this->assertSame(0, NginxUploadLimit::fromApp(['nginx_upload_limit_mb' => 999999]));
    }

    public function testDirective(): void
    {
        $this->assertSame('', NginxUploadLimit::directive(0));
        $this->assertSame('', NginxUploadLimit::directive(-1));
        $this->assertSame('client_max_body_size 512m;', NginxUploadLimit::directive(512));
        $this->assertSame('client_max_body_size 1m;', NginxUploadLimit::directive(1));
    }

    public function testDirectiveRejectsValueAboveMaximum(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        NginxUploadLimit::directive(NginxUploadLimit::MAX_MB + 1);
    }
}
