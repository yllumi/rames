<?php
declare(strict_types=1);

namespace Tests;

use app\library\Billing\CreditForecast;
use PHPUnit\Framework\TestCase;

/**
 * Test proyeksi kredit (`CreditForecast`) — statik murni, tanpa I/O.
 *
 * Yang dikunci: pending menjumlah seluruh periode owner, proyeksi hanya app
 * `running` (app stopped tidak dihitung), backup monthly ikut, pembulatan uang
 * 2 desimal, dan jumlah hari bulan depan (Februari).
 */
class CreditForecastTest extends TestCase
{
    /**
     * @return array<string,mixed>
     */
    private function row(string $owner, float $pending, float $backupPending, float $hourly, float $backupMonthly, string $name = 'web'): array
    {
        return [
            'owner_id' => $owner,
            'name' => $name,
            'server_id' => 'local',
            'seconds_pending' => 3600,
            'credits_pending' => $pending,
            'hourly' => $hourly,
            'estimate_month' => 0.0,
            'backup_gb' => 1.0,
            'backup_credits' => $backupPending,
            'backup_monthly' => $backupMonthly,
        ];
    }

    public function testPendingSumsEveryPeriodOfOwnerOnly(): void
    {
        $usage = [
            'r1' => $this->row('u2', 60.0, 1.0, 120.0, 0.0),
            'r2' => $this->row('u2', 5.5, 0.25, 0.0, 0.0),
            'other' => $this->row('u3', 999.0, 0.0, 500.0, 0.0),
        ];

        $forecast = CreditForecast::forOwner('u2', $usage, ['r1' => 'running', 'r2' => 'running', 'other' => 'running'], 0.0, '2026-11');

        // Pending = (60 + 1) + (5.5 + 0.25) — milik u3 tidak ikut.
        $this->assertSame(66.75, $forecast['pending']);
        // Proyeksi hanya r1: 120 × 24 × 30 hari (November) = 86400.
        $this->assertSame(86400.0, $forecast['next_month']);
        $this->assertSame(86466.75, $forecast['required']);
        $this->assertSame(86466.75, $forecast['deficit']);
        $this->assertFalse($forecast['sufficient']);
        // Kedua app milik u2 berstatus running (r2 tanpa biaya) → keduanya di daftar.
        $this->assertSame(['r1', 'r2'], array_column($forecast['apps'], 'id'));
    }

    public function testStoppedAppIsNotProjectedButPendingStillCounts(): void
    {
        $usage = [
            'running' => $this->row('u2', 10.0, 0.0, 100.0, 0.0, 'web'),
            'stopped' => $this->row('u2', 25.0, 0.0, 500.0, 0.0, 'db'),
        ];

        $forecast = CreditForecast::forOwner(
            'u2',
            $usage,
            ['running' => 'running', 'stopped' => 'stopped'],
            0.0,
            '2026-02'
        );

        $this->assertSame(35.0, $forecast['pending'], 'pending semua app, apa pun statusnya');
        // Februari 2026 = 28 hari → 100 × 24 × 28 = 67200.
        $this->assertSame(67200.0, $forecast['next_month']);
        $this->assertSame(['running'], array_column($forecast['apps'], 'id'));
    }

    public function testBackupMonthlyIsAddedToProjection(): void
    {
        $usage = ['r1' => $this->row('u2', 0.0, 0.0, 0.0, 1000.0)];

        $forecast = CreditForecast::forOwner('u2', $usage, ['r1' => 'running'], 0.0, '2026-11');

        $this->assertSame(1000.0, $forecast['next_month']);
        $this->assertSame(['id' => 'r1', 'name' => 'web', 'monthly' => 1000.0], $forecast['apps'][0]);
    }

    public function testMoneyIsRoundedToTwoDecimalsAndSufficientIsInclusive(): void
    {
        $usage = ['r1' => $this->row('u2', 10.004, 0.005, 0.0, 0.0)];

        $forecast = CreditForecast::forOwner('u2', $usage, ['r1' => 'running'], 10.005, '2026-11');

        $this->assertSame(10.01, $forecast['pending'], '10.004 + 0.005 → 10.01');
        $this->assertSame(10.01, $forecast['required'], 'tanpa app running, next_month = 0');
        $this->assertSame(10.01, $forecast['balance'], 'saldo 10.005 → 10.01');
        $this->assertSame(0.0, $forecast['deficit'], 'setelah pembulatan saldo menutup kebutuhan');
        $this->assertTrue($forecast['sufficient']);
    }

    public function testSufficientWhenBalanceCoversRequirement(): void
    {
        $usage = ['r1' => $this->row('u2', 60.0, 0.0, 120.0, 0.0)];

        $forecast = CreditForecast::forOwner('u2', $usage, ['r1' => 'running'], 100000.0, '2026-11');

        $this->assertSame(86460.0, $forecast['required']);
        $this->assertSame(-13540.0, $forecast['deficit'], 'defisit negatif = kelebihan saldo');
        $this->assertTrue($forecast['sufficient']);
    }

    public function testAppsAreSortedByMonthlyCostDescending(): void
    {
        $usage = [
            'cheap' => $this->row('u2', 0.0, 0.0, 10.0, 0.0, 'cheap'),
            'expensive' => $this->row('u2', 0.0, 0.0, 100.0, 0.0, 'expensive'),
            'mid' => $this->row('u2', 0.0, 0.0, 50.0, 0.0, 'mid'),
        ];

        $forecast = CreditForecast::forOwner(
            'u2',
            $usage,
            ['cheap' => 'running', 'expensive' => 'running', 'mid' => 'running'],
            0.0,
            '2026-11'
        );

        $this->assertSame(['expensive', 'mid', 'cheap'], array_column($forecast['apps'], 'id'));
    }
}
