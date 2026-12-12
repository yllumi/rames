#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * CLI relokasi dashboard (Fase 1: backup state ke S3 via restic; Fase 2:
 * restore state ke server baru; Fase 3: claim app server lama sebagai agent).
 *
 *   php cli/relocate.php backup [--with-apps] [--no-dotenv] [--no-letsencrypt] [--dry-run]
 *   php cli/relocate.php init
 *   php cli/relocate.php inspect [--snapshot=<id|latest>]
 *   php cli/relocate.php restore [--snapshot=<id|latest>] [--force] [--no-letsencrypt] [--dotenv=none|merge] [--dry-run]
 *   php cli/relocate.php claim --server=<id> [--app=<id>] [--dry-run]
 *   php cli/relocate.php inventory --server=<id> [--json]
 *   php cli/relocate.php reconcile [--server=<id|local>] [--app=<id>] [--all] [--dry-run]
 *   php cli/relocate.php migrate --app=<id> --to=<server_id> [--no-data] [--dry-run] [--keep-target-on-failure] [--migration-id=<16hex>]
 *     (target `--to=local` ditolak — exit 2; dashboard bukan target deploy)
 *   php cli/relocate.php normalize-domains [--app=<id>] [--dry-run] [--no-redirect] [--rewrite-vhosts]
 *     (normalisasi subdomain FQDN lama + vhost + redirect domain parkir)
 *   php cli/relocate.php agentify --app=<id> [--server=<id>] [--dry-run]
 *     (server agent diturunkan dari bukti host/daemon sama; `--server` = validasi silang)
 *   php cli/relocate.php localize --server=<id> [--app=<id>] [--dry-run]   (dinonaktifkan, exit 2)
 *
 * Backup dijalankan oleh timer host yang memanggil skrip ini DI DALAM container
 * dashboard. Restore dijalankan manual di server baru setelah container
 * dashboard dihentikan (`docker compose stop webman`). Repo restic state
 * terpisah dari repo volume app (§8h).
 *
 * Fase 3 (setelah restore): server lama (dulu dashboard) didaftarkan sebagai
 * server `kind=agent`, lalu `claim` memindahkan record app lokal ke server itu
 * **tanpa men-deploy ulang** — worker agent mencatat proyeksi + env lalu
 * mengamati container yang sudah berjalan (`adopt`). `inventory` hanya membaca
 * project compose yang berjalan di server itu (read-only, tanpa env/secret).
 *
 * Fase 4a: `migrate` memindahkan **satu app beserta datanya** ke server lain
 * (`--to=<server_id>`; target `local` **ditolak** — `InvalidArgumentException`
 * ⇒ exit 2, dashboard bukan target deploy) lewat repo restic migrasi bersama
 * (`RESTIC_MIGRATION_REPOSITORY`, terpisah dari repo volume & state). App
 * `origin=folder|imported` ditolak. Alur: stop sumber → push data → pindah
 * `server_id` → deploy target → stop/pull/start target → tarik state; kegagalan
 * setelah switch di-rollback (server_id kembali, sumber di-start, target
 * di-teardown kecuali `--keep-target-on-failure`). `--no-data` melewati
 * push/pull data (stop sumber tetap dilakukan agar tidak dobel).
 *
 * `normalize-domains` (perbaikan data pasca-migrasi): record `subdomain` lama
 * yang masih berupa FQDN turunan domain server **sumber** dinormalkan menjadi
 * label (domain efektif mengikuti server app saat ini), slot SSL subdomain
 * di-reset, vhost ditulis di server saat ini / dihapus di server sumber
 * (`kind=agent`), lalu domain lama didaftarkan sebagai **Domain Parkir**
 * redirect 301 ke domain baru (`--no-redirect` melewati langkah terakhir).
 * `--rewrite-vhosts` menulis ulang vhost **semua app target** (atau hanya
 * `--app` yang diberikan) walau tidak ada rebase — worker agent lalu
 * menegakkan guard SSL host-local sehingga vhost 443 yang menunjuk sertifikat
 * yang tidak ada di host itu dibersihkan dan reload Nginx pulih (gejala:
 * domain baru tampil "Welcome to Nginx" setelah state dimigrasikan).
 * Idempoten; `--dry-run` hanya mencetak rencana. Opsi/argumen salah = exit 1,
 * `--app` tidak ada = exit 2, kegagalan nyata = exit 1.
 *
 * `agentify` (Fase 5b — kebalikan `localize`): memindahkan app **legacy scope
 * local** ke server `kind=agent` pada **host/daemon yang sama**. Server target
 * diturunkan dari bukti same-host: nama container project lokal == state app,
 * dan daftar volume project lokal == volume yang dilaporkan agent
 * (`GET /volumes?project=`). `--server=<id>` opsional sebagai validasi silang
 * yang wajib cocok. Alur: stop lokal → `migration_push` direktori penuh
 * (`include_app_dir=true`, `include_volumes=false`) → pindah `server_id` ke
 * agent → hapus container lokal via Engine (tanpa volume/network) →
 * `migration_pull` di agent (`include_app_dir=true`) → alokasi host port dari
 * rentang agent + deploy via `AgentDeployer` → verifikasi `running` +
 * penyesuaian `host_ports` → remap backup `{volume}` → `{serverId}::{volume}`.
 * Kegagalan setelah switch di-rollback (server_id kembali local, container
 * agent dibersihkan tanpa volume, deploy+start lokal, state lokal ditarik).
 * Named volume **tidak pernah** dihapus/dipindah. `--dry-run` hanya mencetak
 * rencana (tanpa tulis/hapus).
 *
 * `localize` (konsolidasi app server agent ke scope `local` pada **host/daemon
 * yang sama**): tanpa memindahkan named volume — hanya berkas bind
 * (`migration_push` files-only) yang di-snapshot. Preflight mewajibkan bukti
 * host/daemon sama (nama container project lokal == state agent; nama volume
 * project lokal == daftar volume agent). Alur: stop agent → push berkas →
 * pindah `server_id=local` → hapus container sumber (tanpa volume) → pull
 * berkas → alokasi ulang host port lokal + deploy → verifikasi/reconcile →
 * remap entri backup ke scope local. Kegagalan setelah switch di-rollback
 * (server_id kembali, deploy+start agent, state agent ditarik). `--dry-run`
 * hanya mencetak rencana (tanpa tulis/hapus).
 *
 * Setelah restore state turunan app sengaja kosong (`status=unknown`,
 * `containers=[]`, `host_ports` dihapus) sehingga dashboard menampilkan semua
 * app Unknown. `reconcile` menyegarkannya **tanpa** job deploy/stop/start:
 * proyeksi app ditarik dari agen (server agent) atau container project dibaca
 * dari Engine (server lokal), lalu hanya field state (status/stage/message/
 * error/containers/deploy_history/SSL) yang ditulis; `host_ports` diisi dari
 * port yang di-publish hanya bila kosong. Read-only terhadap container, tanpa
 * compose, idempoten, dan `--dry-run` hanya menghitung rencana. App yang sedang
 * sibuk (`status=deploying` / `stage=migration`) **dilewati** (`skipped`,
 * `reason=busy`) — penanda sibuk tidak pernah dihapus oleh reconcile.
 *
 * Override aman untuk uji: `RAMES_DB_FILE`, `RAMES_DB_BACKUP_DIR`,
 * `STATE_BACKUP_DIR`, `RESTIC_STATE_REPOSITORY`, `RESTIC_STATE_PASSWORD_FILE`.
 * Tidak ada rahasia yang dicetak (passphrase hanya lewat berkas; token/PEM agent
 * tidak pernah ditampilkan).
 *
 * **Kode keluar** (semua subcommand, jangan diubah per subcommand):
 *  - **1** = opsi/argumen tidak dikenal (**penggunaan salah**) atau kegagalan
 *    nyata (termasuk `claim` yang punya app `failed`);
 *  - **2** = **konfigurasi kurang/tidak sah** (mis. `--server` wajib tetapi
 *    kosong, repo state belum dikonfigurasi, server tak ada/bukan agent/tidak
 *    terjangkau pada `inventory`);
 *  - **0** = sukses (termasuk `--dry-run`).
 */

use app\library\Deploy\AgentDeployer;
use app\library\Deploy\ServerResolver;
use app\library\Domain\DomainRepairService;
use app\library\Relocate\AgentifyService;
use app\library\Relocate\ClaimService;
use app\library\Relocate\MigrationBusyException;
use app\library\Relocate\MigrationLog;
use app\library\Relocate\MigrationRepo;
use app\library\Relocate\MigrationService;
use app\library\Relocate\ReconcileService;
use app\library\Relocate\StateBackup;
use app\library\Relocate\StateRestore;
use app\library\Relocate\StateRestic;
use app\library\Storage\AppStore;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../support/bootstrap.php';

/** @var callable(string):void $out */
$out = static function (string $line): void {
    // `@`: pipe yang ditutup lebih awal memunculkan E_WARNING "Broken pipe" yang
    // oleh bootstrap Webman diubah menjadi ErrorException — bukan kegagalan.
    @fwrite(STDOUT, $line . PHP_EOL);
};
/** @var callable(string):void $err */
$err = static function (string $line): void {
    @fwrite(STDERR, $line . PHP_EOL);
};

$usage = <<<TXT
Usage:
  php cli/relocate.php backup [--with-apps] [--no-dotenv] [--no-letsencrypt] [--dry-run]
  php cli/relocate.php init
  php cli/relocate.php inspect [--snapshot=<id|latest>]
  php cli/relocate.php restore [--snapshot=<id|latest>] [--force] [--no-letsencrypt] [--dotenv=none|merge] [--dry-run]
  php cli/relocate.php claim --server=<id> [--app=<id>] [--dry-run]
  php cli/relocate.php inventory --server=<id> [--json]
  php cli/relocate.php reconcile [--server=<id|local>] [--app=<id>] [--all] [--dry-run]
  php cli/relocate.php migrate --app=<id> --to=<server_id> [--no-data] [--dry-run] [--keep-target-on-failure] [--migration-id=<16hex>]
      (target `--to=local` ditolak — exit 2)
  php cli/relocate.php normalize-domains [--app=<id>] [--dry-run] [--no-redirect] [--rewrite-vhosts]
      (record subdomain FQDN lama → label; tulis/hapus vhost + redirect 301;
       --rewrite-vhosts juga menulis ulang vhost app tanpa rebase)
  php cli/relocate.php agentify --app=<id> [--server=<id>] [--dry-run]
      (server agent diturunkan dari bukti host/daemon sama; `--server` wajib cocok bila diisi)
  php cli/relocate.php localize --server=<id> [--app=<id>] [--dry-run]   (dinonaktifkan, exit 2)

Exit: 1 = opsi/argumen tidak dikenal atau kegagalan; 2 = konfigurasi kurang
      (mis. --server wajib, repo state belum dikonfigurasi, reconcile tanpa
      --server/--app/--all, target migrate `local` / `localize` tidak
      didukung, agentify pada app non-legacy / app tidak ada / bukti
      host-daemon tidak cocok, normalize-domains dengan --app tidak ada,
      server tak dikenal).

TXT;

$mode = (string) ($argv[1] ?? '');
if (!in_array($mode, ['backup', 'init', 'inspect', 'restore', 'claim', 'inventory', 'reconcile', 'migrate', 'agentify', 'localize', 'normalize-domains'], true)) {
    $err($usage);
    exit(1);
}

$options = array_slice($argv, 2);
$dryRun = in_array('--dry-run', $options, true);
$withApps = in_array('--with-apps', $options, true);
$noDotenv = in_array('--no-dotenv', $options, true);
$noLetsencrypt = in_array('--no-letsencrypt', $options, true);
$force = in_array('--force', $options, true);
$json = in_array('--json', $options, true);
$all = in_array('--all', $options, true);
$noData = in_array('--no-data', $options, true);
$keepTargetOnFailure = in_array('--keep-target-on-failure', $options, true);
$noRedirect = in_array('--no-redirect', $options, true);
$rewriteVhosts = in_array('--rewrite-vhosts', $options, true);
$dotenv = 'merge';
$snapshot = null;
$serverId = '';
$claimedAppId = '';
$migrateTo = '';
$migrationId = '';
foreach ($options as $option) {
    if (str_starts_with($option, '--snapshot=')) {
        $snapshot = substr($option, strlen('--snapshot='));
    } elseif (str_starts_with($option, '--dotenv=')) {
        $dotenv = substr($option, strlen('--dotenv='));
    } elseif (str_starts_with($option, '--server=')) {
        $serverId = trim(substr($option, strlen('--server=')));
    } elseif (str_starts_with($option, '--app=')) {
        $claimedAppId = trim(substr($option, strlen('--app=')));
    } elseif (str_starts_with($option, '--to=')) {
        $migrateTo = trim(substr($option, strlen('--to=')));
    } elseif (str_starts_with($option, '--migration-id=')) {
        $migrationId = trim(substr($option, strlen('--migration-id=')));
    } elseif (str_starts_with($option, '--')) {
        if (!in_array($option, ['--dry-run', '--with-apps', '--no-dotenv', '--no-letsencrypt', '--force', '--json', '--no-data', '--keep-target-on-failure', '--all', '--no-redirect', '--rewrite-vhosts'], true)) {
            $err('Opsi tidak dikenal: ' . $option);
            $err($usage);
            exit(1);
        }
    }
}

/**
 * Jalankan aksi; exit non-zero saat gagal (pola cli/db.php).
 *
 * @param callable():void $action
 */
$runGuarded = static function (callable $action) use ($err): void {
    try {
        $action();
    } catch (InvalidArgumentException $e) {
        // Kesalahan konfigurasi (mis. semua STATE_BACKUP_KEEP_* = 0).
        $err('Konfigurasi tidak valid: ' . $e->getMessage());
        exit(2);
    } catch (MigrationBusyException $e) {
        // App sedang deploying/migrating atau lock per app dipegang — bukan
        // kegagalan migrasi; pesannya sudah actionable.
        $err('Migrasi ditolak: ' . $e->getMessage());
        exit(1);
    } catch (Throwable $e) {
        $err('Gagal: ' . $e->getMessage());
        exit(1);
    }
};

switch ($mode) {
    case 'backup':
        $runGuarded(static function () use ($out, $err, $dryRun, $withApps, $noDotenv, $noLetsencrypt): void {
            $backup = StateBackup::fromConfig();
            $summary = $backup->run([
                'dry_run' => $dryRun,
                'with_apps' => $withApps,
                'no_dotenv' => $noDotenv,
                'no_letsencrypt' => $noLetsencrypt,
            ]);

            if (!empty($summary['skipped'])) {
                $reason = (string) ($summary['reason'] ?? '');
                $message = match ($reason) {
                    'busy' => 'Backup state lain sedang berjalan — run ini dilewati (busy).',
                    'not_configured' => 'Repo state restic belum dikonfigurasi — backup dilewati. '
                        . 'Isi RESTIC_STATE_REPOSITORY & RESTIC_STATE_PASSWORD_FILE.',
                    'disabled' => 'Backup state dimatikan (STATE_BACKUP_ENABLED=false) — dilewati.',
                    default => 'Backup state dilewati: ' . $reason . '.',
                };
                $out($message);
                return;
            }

            if ($dryRun) {
                $out('dry-run  : validasi selesai (restic tidak dipanggil, status tidak ditulis)');
                $out('files    : ' . (int) $summary['files']);
                $out('bytes    : ' . (int) $summary['bytes']);
                $out('durasi   : ' . (int) $summary['duration_ms'] . ' ms');
                $out('manifest :');
                $out((string) json_encode($summary['manifest'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                return;
            }

            $out('snapshot : ' . (string) ($summary['snapshot'] ?? '-'));
            $out('files    : ' . (int) $summary['files']);
            $out('bytes    : ' . (int) $summary['bytes']);
            $out('durasi   : ' . (int) $summary['duration_ms'] . ' ms');
            if (!empty($summary['retention_error'])) {
                $err('Retensi gagal (snapshot tetap tersimpan): ' . (string) $summary['retention_error']);
            }
        });
        break;

    case 'init':
        $runGuarded(static function () use ($out, $err): void {
            $restic = StateRestic::fromConfig();
            if (!$restic->configured()) {
                $err('Repo state restic belum dikonfigurasi: isi RESTIC_STATE_REPOSITORY & RESTIC_STATE_PASSWORD_FILE.');
                exit(2);
            }
            $restic->init();
            $out('repo state siap: ' . $restic->repository());
            $out('snapshots: ' . count($restic->snapshots()));
        });
        break;

    case 'inspect':
        $runGuarded(static function () use ($out, $err, $snapshot): void {
            $restic = StateRestic::fromConfig();
            if (!$restic->configured()) {
                $err('Repo state restic belum dikonfigurasi: isi RESTIC_STATE_REPOSITORY & RESTIC_STATE_PASSWORD_FILE.');
                exit(2);
            }
            $restic->assertConfigured();

            if ($snapshot === null || $snapshot === '') {
                $snapshots = $restic->snapshots();
                if ($snapshots === []) {
                    $out('(belum ada snapshot state di repo)');
                    return;
                }
                $out(sprintf('%-10s %-22s %-20s %s', 'id', 'waktu', 'host', 'tag'));
                foreach (array_reverse($snapshots) as $row) {
                    $tags = is_array($row['tags'] ?? null) ? implode(',', array_map('strval', $row['tags'])) : '';
                    $out(sprintf(
                        '%-10s %-22s %-20s %s',
                        (string) ($row['short_id'] ?? substr((string) ($row['id'] ?? ''), 0, 8)),
                        (string) ($row['time'] ?? ''),
                        (string) ($row['hostname'] ?? ''),
                        $tags
                    ));
                }
                return;
            }

            $manifest = $restic->dumpManifest($snapshot);
            $counts = $manifest['counts'] ?? null;
            $out('bundle_version : ' . (string) ($manifest['bundle_version'] ?? ''));
            $out('created_at     : ' . (string) ($manifest['created_at'] ?? ''));
            $out('hostname       : ' . (string) ($manifest['hostname'] ?? ''));
            $out('app_domain     : ' . (string) ($manifest['app_domain'] ?? ''));
            $out('git_ref        : ' . (string) ($manifest['git_ref'] ?? '-'));
            $out('git_commit     : ' . (string) ($manifest['git_commit'] ?? '-'));
            $out('schema_version : ' . (string) ($manifest['schema_version'] ?? ''));
            if (is_array($counts)) {
                $out(sprintf(
                    'counts         : apps=%d users=%d servers=%d parked=%d',
                    (int) ($counts['apps'] ?? 0),
                    (int) ($counts['users'] ?? 0),
                    (int) ($counts['servers'] ?? 0),
                    (int) ($counts['parked'] ?? 0)
                ));
            } else {
                $out('counts         : tidak tersedia');
            }
            $out('includes       : ' . implode(', ', array_map('strval', (array) ($manifest['includes'] ?? []))));
            foreach ((array) ($manifest['warnings'] ?? []) as $warning) {
                if (is_string($warning) && $warning !== '') {
                    $out('warning        : ' . $warning);
                }
            }

            foreach ((array) ($manifest['servers'] ?? []) as $row) {
                if (is_array($row)) {
                    $out(sprintf(
                        'server         : %s [%s] %s%s',
                        (string) ($row['id'] ?? ''),
                        (string) ($row['kind'] ?? ''),
                        (string) ($row['name'] ?? ''),
                        (string) ($row['domain'] ?? '') !== '' ? ' (' . (string) $row['domain'] . ')' : ''
                    ));
                }
            }
            foreach ((array) ($manifest['apps'] ?? []) as $row) {
                if (is_array($row)) {
                    $out(sprintf(
                        'app            : %s %s (server: %s)',
                        (string) ($row['id'] ?? ''),
                        (string) ($row['name'] ?? ''),
                        (string) ($row['server_id'] ?? '')
                    ));
                }
            }

            $files = (array) ($manifest['files'] ?? []);
            $bytes = array_sum(array_map(static fn (mixed $f): int => is_array($f) ? (int) ($f['bytes'] ?? 0) : 0, $files));
            $out('files          : ' . count($files) . ' (' . $bytes . ' B)');
            foreach (array_slice($files, 0, 20) as $file) {
                if (!is_array($file)) {
                    continue;
                }
                $path = (string) ($file['path'] ?? '');
                if (($file['type'] ?? 'file') === 'symlink') {
                    $out('  - ' . $path . ' -> ' . (string) ($file['target'] ?? ''));
                } else {
                    $out('  - ' . $path . ' (' . (int) ($file['bytes'] ?? 0) . ' B)');
                }
            }
            if (count($files) > 20) {
                $out('  … ' . (count($files) - 20) . ' berkas lain');
            }
        });
        break;

    case 'restore':
        $runGuarded(static function () use ($out, $err, $snapshot, $force, $noLetsencrypt, $dotenv, $dryRun): void {
            $restore = StateRestore::fromConfig();
            $summary = $restore->restore([
                'snapshot' => $snapshot ?? 'latest',
                'force' => $force,
                'letsencrypt' => !$noLetsencrypt,
                'dotenv' => $dotenv,
                'dry_run' => $dryRun,
            ]);

            $out('snapshot   : ' . (string) ($summary['snapshot'] ?? '-'));
            if ($dryRun) {
                $bundle = is_array($summary['bundle'] ?? null) ? $summary['bundle'] : [];
                $out('dry-run    : rencana terbentuk — TIDAK ada berkas yang ditulis');
                $out('bundle     : ' . (string) ($bundle['created_at'] ?? '-')
                    . ' (' . (string) ($bundle['hostname'] ?? '-') . ', domain ' . (string) ($bundle['app_domain'] ?? '-') . ')');
                $out('skema      : ' . (int) ($bundle['schema_version'] ?? 0));
                $out('berkas     : ' . (int) ($summary['files'] ?? 0) . ' (' . (int) ($summary['bytes'] ?? 0) . ' B)');
                $out('letsencrypt: ' . (!empty($summary['letsencrypt']) ? 'ya' : 'tidak'));
                $out('dotenv     : ' . (string) ($summary['dotenv'] ?? '-')
                    . ' (kunci baru: ' . implode(', ', array_map('strval', (array) ($summary['dotenv_added'] ?? []))) . ')');
                $safetyDir = $summary['safety_snapshot_dir'] ?? null;
                $out('safety DB  : ' . (is_string($safetyDir) ? 'akan dibuat di ' . $safetyDir : '-'));
            } else {
                $out('database   : ' . (string) ($summary['database'] ?? '-'));
                $out('berkas     : ' . (int) ($summary['files'] ?? 0) . ' (' . (int) ($summary['bytes'] ?? 0) . ' B)');
                $out('app reset  : ' . (int) ($summary['apps_reset'] ?? 0));
                $server = is_array($summary['server'] ?? null) ? $summary['server'] : [];
                $range = is_array($server['port_range'] ?? null) ? $server['port_range'] : [];
                $out('server     : ' . (string) ($server['name'] ?? '-')
                    . ' domain ' . (string) ($server['domain'] ?? '-')
                    . ' port ' . (int) ($range['start'] ?? 0) . '-' . (int) ($range['end'] ?? 0));
                $out('letsencrypt: ' . (!empty($summary['letsencrypt']) ? 'ya' : 'tidak'));
                $out('dotenv     : ' . (string) ($summary['dotenv'] ?? '-')
                    . ' (kunci baru: ' . implode(', ', array_map('strval', (array) ($summary['dotenv_added'] ?? []))) . ')');
                if (is_string($summary['dotenv_restored_review'] ?? null)) {
                    $out('review env : ' . (string) $summary['dotenv_restored_review']);
                }
                $out('safety DB  : ' . (string) ($summary['safety_snapshot'] ?? '-'));
                $out('status     : ' . $restore->statusFile());
                $out('catatan    : vhost Nginx dibuat saat deploy ulang; reload Nginx terjadi saat container dashboard start.');
                $out('lanjut     : docker compose start webman (deploy ulang app untuk alokasi host port final).');
            }

            foreach ((array) ($summary['warnings'] ?? []) as $warning) {
                if (is_string($warning) && $warning !== '') {
                    $err('warning    : ' . $warning);
                }
            }
        });
        break;

    case 'claim':
        if ($serverId === '') {
            $err('Konfigurasi tidak valid: `--server=<id>` wajib untuk claim.');
            $err($usage);
            exit(2);
        }

        $claimSummary = null;
        $runGuarded(static function () use ($out, $serverId, $claimedAppId, $dryRun, &$claimSummary): void {
            $claim = new ClaimService(
                null,
                null,
                null,
                null,
                static function (string $stage, string $message) use ($out): void {
                    $out('[' . $stage . '] ' . $message);
                }
            );

            $claimSummary = $claim->claim([
                'server_id' => $serverId,
                'app_id' => $claimedAppId,
                'dry_run' => $dryRun,
            ]);
        });

        /** @var array{claimed?:array<int,array<string,mixed>>,skipped?:array<int,array<string,mixed>>,failed?:array<int,array<string,mixed>>,dry_run?:bool}|null $claimSummary */
        $summary = is_array($claimSummary) ? $claimSummary : ['claimed' => [], 'skipped' => [], 'failed' => []];
        $out('server     : ' . $serverId . (!empty($summary['dry_run']) ? ' (dry-run)' : ''));
        foreach ((array) ($summary['claimed'] ?? []) as $row) {
            $out(sprintf(
                'claimed    : %s (%s) — %s',
                (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : (string) ($row['app'] ?? ''),
                (string) ($row['status'] ?? '-'),
                (string) ($row['message'] ?? '')
            ));
            if ((string) ($row['warning'] ?? '') !== '') {
                $err('warning    : ' . (string) $row['warning']);
            }
        }
        foreach ((array) ($summary['skipped'] ?? []) as $row) {
            $out(sprintf(
                'skipped    : %s — %s',
                (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : (string) ($row['app'] ?? ''),
                (string) ($row['reason'] ?? '')
            ));
        }
        foreach ((array) ($summary['failed'] ?? []) as $row) {
            $err(sprintf(
                'failed     : %s — %s',
                (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : (string) ($row['app'] ?? ''),
                (string) ($row['error'] ?? '')
            ));
        }

        // Kegagalan per app adalah kegagalan perintah (skipped bukan kegagalan).
        if (($summary['failed'] ?? []) !== []) {
            exit(1);
        }
        break;

    case 'inventory':
        if ($serverId === '') {
            $err('Konfigurasi tidak valid: `--server=<id>` wajib untuk inventory.');
            $err($usage);
            exit(2);
        }
        // Semua kegagalan di sini berarti "server tidak ada/bukan agent/tidak
        // terjangkau" ⇒ exit 2 (kegagalan konfigurasi/koneksi, bukan hasil parsial).
        try {
            $server = (new ServerResolver())->resolve($serverId);
            $agent = AgentDeployer::forServer($server);
            if ($agent === null) {
                throw new InvalidArgumentException(
                    'Server "' . $serverId . '" bukan server agent (kind=local) — inventory hanya untuk server agent.'
                );
            }
            $inventory = $agent->appInventory();
        } catch (Throwable $e) {
            $err('Gagal membaca inventaris server: ' . $e->getMessage());
            exit(2);
        }

        if ($json) {
            $encoded = json_encode($inventory, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            @fwrite(STDOUT, ($encoded !== false ? $encoded : '{}') . PHP_EOL);
            break;
        }

        $projects = (array) ($inventory['projects'] ?? []);
        if ($projects === []) {
            $out('(tidak ada project compose di server itu)');
            break;
        }

        $out(sprintf('%-24s %-10s %-11s %s', 'project', 'state', 'containers', 'working_dir'));
        foreach ($projects as $row) {
            $out(sprintf(
                '%-24s %-10s %-11d %s',
                (string) ($row['project'] ?? ''),
                (string) ($row['state'] ?? ''),
                (int) ($row['containers'] ?? 0),
                (string) ($row['working_dir'] ?? '')
            ));
        }
        if (!empty($inventory['truncated'])) {
            $err('catatan    : daftar project dipotong (batas agen) — lihat inspector Docker di server itu.');
        }
        break;

    case 'reconcile':
        if ($serverId === '' && $claimedAppId === '' && !$all) {
            $err('Konfigurasi tidak valid: salah satu `--server=<id|local>`, `--app=<id>`, atau `--all` wajib untuk reconcile.');
            $err($usage);
            exit(2);
        }

        $reconcileSummary = null;
        $runGuarded(static function () use ($serverId, $claimedAppId, $all, $dryRun, &$reconcileSummary): void {
            $reconcile = new ReconcileService();
            $reconcileSummary = $reconcile->reconcile([
                'server_id' => $serverId,
                'app_id' => $claimedAppId,
                'all' => $all,
                'dry_run' => $dryRun,
            ]);
        });

        /** @var array<string,mixed> $summary */
        $summary = is_array($reconcileSummary) ? $reconcileSummary : [];
        $target = $serverId !== '' ? 'server ' . $serverId : ($claimedAppId !== '' ? 'app ' . $claimedAppId : 'semua server');
        $out('sasaran    : ' . $target . (!empty($summary['dry_run']) ? ' (dry-run)' : ''));
        $out('reconciled : ' . (int) ($summary['reconciled'] ?? 0));
        $out('unchanged  : ' . (int) ($summary['unchanged'] ?? 0));
        $out('skipped    : ' . count((array) ($summary['skipped'] ?? [])));

        foreach ((array) ($summary['results'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!empty($row['skipped'])) {
                $out(sprintf(
                    '%-10s : %s [%s] — %s',
                    'skipped',
                    (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : (string) ($row['app'] ?? ''),
                    (string) ($row['server_id'] ?? ''),
                    (string) ($row['reason'] ?? 'busy')
                ));
                continue;
            }
            $out(sprintf(
                '%-10s : %s [%s] — %s',
                !empty($row['changed']) ? 'reconciled' : 'unchanged',
                (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : (string) ($row['app'] ?? ''),
                (string) ($row['server_id'] ?? ''),
                (string) ($row['status'] ?? '') !== '' ? (string) $row['status'] : '-'
            ));
        }

        foreach ((array) ($summary['warnings'] ?? []) as $warning) {
            if (is_string($warning) && $warning !== '') {
                $err('warning    : ' . $warning);
            }
        }
        foreach ((array) ($summary['failed'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $err(sprintf(
                'failed     : %s — %s',
                (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : (string) ($row['app'] ?? ''),
                (string) ($row['error'] ?? '')
            ));
        }

        // Kegagalan per app adalah kegagalan perintah (app lain tetap diproses).
        if (($summary['failed'] ?? []) !== []) {
            exit(1);
        }
        break;

    case 'migrate':
        if ($claimedAppId === '' || $migrateTo === '') {
            $err('Konfigurasi tidak valid: `--app=<id>` dan `--to=<server_id>` wajib untuk migrate (target `local` ditolak).');
            $err($usage);
            exit(2);
        }

        if ($migrationId !== '') {
            try {
                $migrationId = MigrationRepo::assertMigrationId($migrationId);
            } catch (InvalidArgumentException $e) {
                $err('Konfigurasi tidak valid: ' . $e->getMessage());
                exit(2);
            }
        }

        $migrationSummary = null;
        $runGuarded(static function () use ($out, $claimedAppId, $migrateTo, $noData, $dryRun, $keepTargetOnFailure, $migrationId, &$migrationSummary): void {
            $service = new MigrationService(
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                static function (string $stage, string $message) use ($out): void {
                    $out('[' . $stage . '] ' . $message);
                }
            );

            try {
                $migrationSummary = $service->migrate([
                    'app_id' => $claimedAppId,
                    'to' => $migrateTo,
                    'include_data' => !$noData,
                    'dry_run' => $dryRun,
                    'keep_target_on_failure' => $keepTargetOnFailure,
                    'migration_id' => $migrationId,
                ]);
            } catch (\Throwable $e) {
                // Preflight/lock gagal SEBELUM service menyentuh rekaman: tutup
                // record `queued` dari launcher UI agar polling tidak menggantung.
                if ($migrationId !== '') {
                    try {
                        $log = new MigrationLog();
                        if ($log->read($migrationId) !== []) {
                            $log->update($migrationId, static function (array &$row) use ($e): void {
                                if (!in_array((string) ($row['status'] ?? ''), ['queued', 'running'], true)) {
                                    return;
                                }
                                $message = trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));
                                $row['status'] = 'error';
                                $row['error'] = $message !== '' ? $message : 'migrasi gagal sebelum data dipindahkan';
                                $row['finished_at'] = date('c');
                            });
                        }
                    } catch (\Throwable) {
                        // rekaman tidak terbaca — jangan menutupi galat asli
                    }
                }
                throw $e;
            }
        });

        /** @var array<string,mixed> $summary */
        $summary = is_array($migrationSummary) ? $migrationSummary : [];
        $out('migrasi    : ' . (string) ($summary['migration_id'] ?? '-'));
        $out('app        : ' . (string) ($summary['app'] ?? $claimedAppId));
        $out('arah       : ' . (string) ($summary['from'] ?? '-') . ' → ' . (string) ($summary['to'] ?? '-'));
        $out('status     : ' . (string) ($summary['status'] ?? '-'));
        if (!empty($summary['rolled_back'])) {
            $out('rollback   : ya — app dikembalikan ke server ' . (string) ($summary['from'] ?? '-'));
        }

        $snapshots = is_array($summary['snapshots'] ?? null) ? $summary['snapshots'] : [];
        $volumes = is_array($snapshots['volumes'] ?? null) ? $snapshots['volumes'] : [];
        $files = is_array($snapshots['files'] ?? null) ? $snapshots['files'] : [];
        $out('volume     : ' . count($volumes));
        foreach ($volumes as $row) {
            if (is_array($row)) {
                $out('  - ' . (string) ($row['volume'] ?? '') . ' ← ' . (string) ($row['snapshot'] ?? ''));
            }
        }
        $out('berkas     : ' . (string) ($files['status'] ?? 'skipped')
            . (($files['snapshot'] ?? null) !== null ? ' (snapshot ' . (string) $files['snapshot'] . ')' : ''));

        foreach ((array) ($summary['warnings'] ?? []) as $warning) {
            if (is_string($warning) && $warning !== '') {
                $err('warning    : ' . $warning);
            }
        }

        if ((string) ($summary['status'] ?? '') === MigrationService::STATUS_ERROR) {
            $err('error      : ' . (string) ($summary['error'] ?? 'migrasi gagal'));
            if (!empty($summary['rolled_back'])) {
                $err('catatan    : migrasi GAGAL & sudah di-rollback ke server ' . (string) ($summary['from'] ?? '-')
                    . ' (app sumber dijalankan kembali; target dibersihkan kecuali --keep-target-on-failure).');
            }
            exit(1);
        }
        break;

    case 'agentify':
        if ($claimedAppId === '') {
            $err('Konfigurasi tidak valid: `--app=<id>` wajib untuk agentify.');
            $err($usage);
            exit(2);
        }

        $agentifySummary = null;
        $runGuarded(static function () use ($out, $claimedAppId, $serverId, $dryRun, &$agentifySummary): void {
            $service = new AgentifyService(
                logger: static function (string $stage, string $message) use ($out): void {
                    $out('[' . $stage . '] ' . $message);
                }
            );

            $agentifySummary = $service->agentify([
                'app_id' => $claimedAppId,
                'server_id' => $serverId,
                'dry_run' => $dryRun,
            ]);
        });

        /** @var array<string,mixed> $summary */
        $summary = is_array($agentifySummary) ? $agentifySummary : [];
        $out('agentify   : app ' . $claimedAppId . (!empty($summary['dry_run']) ? ' (dry-run)' : ''));

        foreach ((array) ($summary['agentified'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $out(sprintf(
                'agentified : %s [%s] — %s',
                (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : (string) ($row['app'] ?? ''),
                (string) ($row['server_id'] ?? '-'),
                (string) ($row['status'] ?? '-')
            ));
            $ports = is_array($row['ports'] ?? null) ? $row['ports'] : [];
            if ($ports !== []) {
                $out('port       : ' . implode(', ', array_map(
                    static fn (array $port): string => (string) ($port['host'] ?? '?') . '→'
                        . (string) ($port['container'] ?? '?')
                        . (isset($port['protocol']) ? '/' . (string) $port['protocol'] : ''),
                    array_filter($ports, static fn (mixed $port): bool => is_array($port))
                )));
            }
            $volumes = is_array($row['volumes'] ?? null) ? $row['volumes'] : [];
            if ($volumes !== []) {
                $out('volume     : ' . implode(', ', array_map('strval', $volumes)) . ' (tidak dipindah/dihapus)');
            }
            if ((string) ($row['warning'] ?? '') !== '') {
                $err('warning    : ' . (string) $row['warning']);
            }
        }

        foreach ((array) ($summary['skipped'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $out(sprintf(
                'skipped    : %s — %s',
                (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : (string) ($row['app'] ?? ''),
                (string) ($row['reason'] ?? 'busy')
            ));
        }

        foreach ((array) ($summary['warnings'] ?? []) as $warning) {
            if (is_string($warning) && $warning !== '') {
                $err('warning    : ' . $warning);
            }
        }

        foreach ((array) ($summary['failed'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $err(sprintf(
                'failed     : %s — %s',
                (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : (string) ($row['app'] ?? ''),
                (string) ($row['error'] ?? 'agentify gagal')
            ));
            if (!empty($row['rolled_back'])) {
                $err('rollback   : ya — app dikembalikan ke scope local (container agent dibersihkan tanpa volume).');
            }
        }

        // Kegagalan per app adalah kegagalan perintah (skipped bukan kegagalan).
        if (($summary['failed'] ?? []) !== []) {
            exit(1);
        }
        break;

    case 'normalize-domains':
        // `--app` menunjuk record yang tidak ada ⇒ kesalahan konfigurasi (exit
        // 2), bukan kegagalan perbaikan. Diperiksa di sini supaya service tetap
        // bisa dipakai pemanggil lain tanpa ketergantungan exit code CLI.
        if ($claimedAppId !== '' && (new AppStore())->find($claimedAppId) === null) {
            $err('App tidak ditemukan: ' . $claimedAppId . '.');
            exit(2);
        }

        $repairSummary = null;
        $runGuarded(static function () use ($claimedAppId, $dryRun, $noRedirect, $rewriteVhosts, &$repairSummary): void {
            $repairSummary = (new DomainRepairService())->repair([
                'app_id' => $claimedAppId,
                'dry_run' => $dryRun,
                'no_redirect' => $noRedirect,
                'rewrite_vhosts' => $rewriteVhosts,
            ]);
        });

        /** @var array<string,mixed> $summary */
        $summary = is_array($repairSummary) ? $repairSummary : [];
        $plans = is_array($summary['plans'] ?? null) ? $summary['plans'] : [];

        $out('normalisasi: ' . ($claimedAppId !== '' ? 'app ' . $claimedAppId : 'semua app')
            . ($rewriteVhosts ? ' + tulis ulang vhost' : '')
            . ($dryRun ? ' (dry-run)' : ''));
        if ($plans === []) {
            $out('hasil      : (tidak ada record subdomain FQDN lama yang perlu dinormalisasi)');
        }
        foreach ($plans as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!empty($row['rewrite_only'])) {
                $out(sprintf(
                    '%-10s : %s — tulis ulang vhost (server %s)',
                    !empty($row['applied']) ? 'ok' : 'rencana',
                    (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : (string) ($row['app_id'] ?? ''),
                    (string) ($row['server_id'] ?? '') !== ''
                        ? (string) $row['server_id']
                        : 'saat ini'
                ));
                foreach ((array) ($row['actions'] ?? []) as $action) {
                    if (is_string($action) && $action !== '') {
                        $out('           - ' . $action);
                    }
                }
                continue;
            }
            $out(sprintf(
                '%-10s : %s — %s → %s',
                !empty($row['applied']) ? 'ok' : 'rencana',
                (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : (string) ($row['app_id'] ?? ''),
                (string) ($row['old'] ?? '-'),
                (string) ($row['new'] ?? '-')
            ));
            foreach ((array) ($row['actions'] ?? []) as $action) {
                if (is_string($action) && $action !== '') {
                    $out('           - ' . $action);
                }
            }
            $redirect = is_array($row['redirect'] ?? null) ? $row['redirect'] : null;
            if ($redirect !== null) {
                $out('           redirect : ' . (!empty($redirect['ok']) ? 'ok' : 'gagal')
                    . (trim((string) ($redirect['id'] ?? '')) !== '' ? ' (' . (string) $redirect['id'] . ')' : '')
                    . (trim((string) ($redirect['error'] ?? '')) !== ''
                        ? ' — ' . (string) $redirect['error']
                        : ''));
            }
        }

        foreach ((array) ($summary['warnings'] ?? []) as $warning) {
            if (is_string($warning) && $warning !== '') {
                $err('warning    : ' . $warning);
            }
        }

        if (($summary['ok'] ?? true) !== true) {
            $err('error      : ' . (string) ($summary['error'] ?? 'normalisasi domain gagal'));
            exit(1);
        }
        break;

    case 'localize':
        // Dinonaktifkan: dashboard tidak lagi menjadi target deploy (arahan
        // resmi = server agent; `agentify` menyusul di misi terpisah).
        $err('localize dinonaktifkan: dashboard tidak lagi menjadi target deploy; gunakan php cli/relocate.php agentify --app=<id> (host/daemon sama) atau migrate ke server agent lain');
        exit(2);
}

exit(0);
