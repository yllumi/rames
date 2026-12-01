<?php
declare(strict_types=1);

namespace app\library\Billing;

/**
 * Proyeksi kebutuhan kredit seorang owner — statik murni, **tanpa I/O**.
 *
 * Rumus (docs/SPECS.md §7.12 — notifikasi kredit tidak cukup):
 * ```
 * pending      = Σ (credits_pending + backup_credits_pending) SEMUA baris usage owner
 * next_month   = Σ hourly × 24 × daysIn(periode berikutnya) + backup_monthly
 *                (HANYA app berstatus `running`)
 * required     = pending + next_month
 * deficit      = required − balance
 * sufficient   = deficit <= 0
 * ```
 *
 * `pending` sengaja mencakup seluruh periode baris usage (termasuk periode
 * lampau yang belum ditagih) karena notifikasi dikirim **setelah** langkah
 * penagihan: baris lampau normalnya sudah direset, sisa periode lampau berarti
 * memang belum tertagih. App `stopped` tidak menimbulkan biaya bulan depan,
 * jadi tidak masuk proyeksi (dan tidak masuk daftar `apps`).
 */
final class CreditForecast
{
    /**
     * @param array<string,array<string,mixed>> $usageSummary hasil {@see UsageMeter::summary()}
     * @param array<string,string> $appStatus peta appId → status (`running`/`stopped`/…)
     * @return array{pending:float,next_month:float,required:float,balance:float,deficit:float,sufficient:bool,apps:array<int,array{id:string,name:string,monthly:float}>}
     */
    public static function forOwner(
        string $ownerId,
        array $usageSummary,
        array $appStatus,
        float $balance,
        string $nextPeriod
    ): array {
        $ownerId = trim($ownerId);
        $days = BillingPeriod::daysIn($nextPeriod);

        $pending = 0.0;
        $nextMonth = 0.0;
        $apps = [];

        foreach ($usageSummary as $appId => $row) {
            if (!is_array($row) || (string) ($row['owner_id'] ?? '') !== $ownerId) {
                continue;
            }
            $appId = (string) $appId;

            // `UsageMeter::summary()` menamai akumulasi backup pending sebagai
            // `backup_credits`; nama field store (`backup_credits_pending`)
            // tetap diterima supaya pemanggil lain (baris mentah) juga benar.
            $backupPending = $row['backup_credits_pending'] ?? $row['backup_credits'] ?? 0.0;
            $pending += (float) ($row['credits_pending'] ?? 0.0) + (float) $backupPending;

            if ((string) ($appStatus[$appId] ?? '') !== 'running') {
                continue;
            }

            $hourly = (float) ($row['hourly'] ?? 0.0);
            $backupMonthly = (float) ($row['backup_monthly'] ?? 0.0);
            $monthly = round($hourly * 24 * $days + $backupMonthly, 2);

            $nextMonth += $monthly;
            $apps[] = [
                'id' => $appId,
                'name' => (string) ($row['name'] ?? ''),
                'monthly' => $monthly,
            ];
        }

        $pending = round($pending, 2);
        $nextMonth = round($nextMonth, 2);
        $required = round($pending + $nextMonth, 2);
        $balance = round($balance, 2);
        $deficit = round($required - $balance, 2);

        // Urutan stabil untuk isi email: termahal dulu, nama sebagai tie-break.
        usort($apps, static function (array $a, array $b): int {
            if ($a['monthly'] === $b['monthly']) {
                return strcmp($a['name'], $b['name']);
            }

            return $b['monthly'] <=> $a['monthly'];
        });

        return [
            'pending' => $pending,
            'next_month' => $nextMonth,
            'required' => $required,
            'balance' => $balance,
            'deficit' => $deficit,
            'sufficient' => $deficit <= 0.0,
            'apps' => $apps,
        ];
    }
}
