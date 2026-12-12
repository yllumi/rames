<?php
// Kartu "Server & Migrasi" (tab Info). Derivasi lokal agar partial aman
// dirender mandiri (test/smoke).
$canMigrate = (bool) ($canMigrate ?? false);
$migrationTargets = is_array($migrationTargets ?? null) ? $migrationTargets : [];
$migration = is_array($migration ?? null) ? $migration : null;
$migrationDomains = is_array($migrationDomains ?? null) ? $migrationDomains : [];
$migrationBlockedReason = trim((string) ($migrationBlockedReason ?? ''));
$migrationStatus = $migration !== null ? (string) ($migration['status'] ?? '') : '';
$migrationBusy = in_array($migrationStatus, ['queued', 'running'], true);
$migrationDone = $migrationStatus === 'done';
$migrationFailed = $migrationStatus === 'error';
$migrationStage = $migration !== null ? (string) ($migration['stage'] ?? '') : '';
$migrationMessage = $migration !== null ? (string) ($migration['message'] ?? '') : '';
$migrationError = $migration !== null ? (string) ($migration['error'] ?? '') : '';
$migrationWarnings = $migration !== null && is_array($migration['warnings'] ?? null) ? $migration['warnings'] : [];
$migrationToName = $migration !== null ? (string) ($migration['to_name'] ?? '') : '';
$migrationToAddress = $migration !== null ? (string) ($migration['to_address'] ?? '') : '';
$migrationRolledBack = $migration !== null && (bool) ($migration['rolled_back'] ?? false);
$hasCapableTarget = false;
foreach ($migrationTargets as $candidate) {
    if (is_array($candidate) && (bool) ($candidate['capable'] ?? false)) {
        $hasCapableTarget = true;
        break;
    }
}
?>
<?php if ($canMigrate || $migration !== null): ?>
<section class="card mb-4" id="app-migration">
  <div class="card-header d-flex justify-content-between align-items-center gap-2 flex-wrap">
    <h2 class="h6 mb-0">Server &amp; Migrasi</h2>
<?php if ($migration !== null): ?>
    <span class="badge <?= e(match ($migrationStatus) {
        'done' => 'text-bg-success',
        'error' => 'text-bg-danger',
        'queued', 'running' => 'text-bg-info',
        default => 'text-bg-secondary',
    }) ?>"><?= e($migrationStatus !== '' ? $migrationStatus : 'tidak diketahui') ?></span>
<?php endif; ?>
  </div>
  <div class="card-body">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div class="small">
        Server saat ini:
        <strong class="mono"><?= e($appServerName) ?></strong>
        <?php if ($isRemoteServer): ?>
          <span class="text-muted">· migrasi menyalin volume project + berkas app; container dibuat ulang di target</span>
        <?php endif; ?>
      </div>
<?php if ($canMigrate && !$migrationBusy): ?>
      <button type="button" class="btn btn-outline-primary btn-sm"
              data-bs-toggle="modal" data-bs-target="#migrate-modal"
              <?= $migrationBlockedReason !== '' || !$hasCapableTarget ? 'disabled' : '' ?>>
        <?= svg_icon('move') ?> Pindahkan server
      </button>
<?php endif; ?>
    </div>

<?php if ($canMigrate && $migrationBlockedReason !== ''): ?>
    <div class="alert alert-info py-2 small mt-2 mb-0" role="alert"><?= e($migrationBlockedReason) ?></div>
<?php elseif ($canMigrate && !$hasCapableTarget): ?>
    <div class="alert alert-warning py-2 small mt-2 mb-0" role="alert">
      Tidak ada server agent target yang siap. Perbarui agen di server tujuan lalu jalankan
      <strong>Test connection</strong> di halaman <a href="/servers">Servers</a>.
    </div>
<?php endif; ?>

<?php if ($migration !== null): ?>
    <div class="mt-3" id="migration-progress"
         data-app-id="<?= e($app['id']) ?>"
         data-status-url="/api/apps/<?= e($app['id']) ?>/migration/status"
         data-busy="<?= $migrationBusy ? '1' : '0' ?>">
      <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap small">
        <div>
          Tujuan: <strong class="mono"><?= e($migrationToName !== '' ? $migrationToName : (string) ($migration['to'] ?? '')) ?></strong>
<?php if ($migrationToAddress !== ''): ?>
          <span class="text-muted">· <?= e($migrationToAddress) ?></span>
<?php endif; ?>
        </div>
        <div class="mono" id="migration-stage"><?= e($migrationStage !== '' ? $migrationStage : $migrationStatus) ?></div>
      </div>
<?php if ($migrationBusy): ?>
      <div class="progress mt-2" role="progressbar" aria-label="Progres migrasi" aria-valuemin="0" aria-valuemax="100" aria-valuenow="3">
        <div class="progress-bar progress-bar-striped progress-bar-animated" id="migration-progress-bar" style="width:3%"></div>
      </div>
<?php endif; ?>
      <div class="small text-muted mt-2" id="migration-message"><?= e($migrationMessage) ?></div>

<?php if ($migrationWarnings !== []): ?>
      <ul class="small text-warning mt-2 mb-0" id="migration-warnings">
  <?php foreach ($migrationWarnings as $warning): ?>
        <li><?= e((string) $warning) ?></li>
  <?php endforeach; ?>
      </ul>
<?php else: ?>
      <ul class="small text-warning mt-2 mb-0 d-none" id="migration-warnings"></ul>
<?php endif; ?>

      <div class="alert alert-danger py-2 small mt-2 <?= $migrationError !== '' ? '' : 'd-none' ?>" id="migration-error" role="alert"><?= e($migrationError) ?></div>

<?php if ($migrationDone): ?>
      <div class="alert alert-success py-2 small mt-2 mb-2" role="alert">
        Migrasi selesai — app sekarang berjalan di <strong><?= e($migrationToName !== '' ? $migrationToName : 'server tujuan') ?></strong>.
      </div>
      <div class="border rounded p-3 small">
        <p class="fw-semibold mb-2">Langkah lanjutan (manual)</p>
<?php if ($migrationDomains !== []): ?>
        <p class="mb-1">
          Arahkan DNS record berikut ke
          <strong><?= e($migrationToAddress !== '' ? $migrationToAddress : 'alamat server tujuan (lihat halaman Servers)') ?></strong>:
        </p>
        <ul class="mb-2">
  <?php foreach ($migrationDomains as $domain): ?>
          <li class="mono"><?= e((string) $domain) ?></li>
  <?php endforeach; ?>
        </ul>
<?php else: ?>
        <p class="mb-2">Arahkan domain/custom domain app ke alamat server tujuan setelah verifikasi.</p>
<?php endif; ?>
        <p class="mb-1">
          <strong>SSL:</strong> terbitkan ulang sertifikat setelah DNS mengarah ke target
          (tab Domain &amp; SSL) — migrasi tidak menyalin sertifikat.
        </p>
        <p class="mb-1">
          <strong>Server sumber tidak dihapus.</strong> Setelah data + URL + SSL terverifikasi,
          hentikan/hapus container dan volume di server lama secara manual
          (<strong>tanpa</strong> langkah otomatis dari dashboard).
        </p>
        <p class="mb-0">
          <strong>Backup:</strong> riwayat backup dipindahkan ke server baru. Pastikan repo restic
          server tujuan dapat membaca snapshot lama; bila tidak, jalankan <strong>Backup sekarang</strong>
          dari tab Backup app ini.
        </p>
      </div>
<?php elseif ($migrationFailed): ?>
      <div class="alert alert-danger py-2 small mt-2 mb-0" role="alert">
        Migrasi gagal.
<?php if ($migrationRolledBack): ?>
        App sudah <strong>di-rollback</strong> ke server sumber dan dijalankan kembali.
<?php else: ?>
        App sumber dijalankan kembali; record tidak dipindahkan.
<?php endif; ?>
        Periksa pesan galat di atas, perbaiki penyebabnya, lalu coba lagi.
      </div>
<?php endif; ?>
    </div>
<?php endif; ?>
  </div>
</section>
<?php endif; ?>
