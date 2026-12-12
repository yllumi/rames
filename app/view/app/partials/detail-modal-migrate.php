<?php
// Modal "Pindahkan server": pilih server agent target + opsi data.
$canMigrate = (bool) ($canMigrate ?? false);
$migrationTargets = is_array($migrationTargets ?? null) ? $migrationTargets : [];
$migrationBlockedReason = trim((string) ($migrationBlockedReason ?? ''));
$migrationStatus = is_array($migration ?? null) ? (string) ($migration['status'] ?? '') : '';
$migrationBusy = in_array($migrationStatus, ['queued', 'running'], true);
$migrationDomains = is_array($migrationDomains ?? null) ? $migrationDomains : [];
$hasCapableTarget = false;
foreach ($migrationTargets as $candidate) {
    if (is_array($candidate) && (bool) ($candidate['capable'] ?? false)) {
        $hasCapableTarget = true;
        break;
    }
}
?>
<?php if ($canMigrate && !$migrationBusy && $migrationBlockedReason === '' && $hasCapableTarget): ?>
<div class="modal fade" id="migrate-modal" tabindex="-1" aria-labelledby="migrate-modal-label" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="post" action="/apps/<?= e($app['id']) ?>/migrate" class="modal-content" id="migrate-form">
      <?= csrf_field() ?>
      <div class="modal-header">
        <h5 class="modal-title" id="migrate-modal-label">Pindahkan app ke server agent lain</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
      </div>
      <div class="modal-body">
        <div class="alert alert-warning py-2 small" role="alert">
          <strong>App sumber dihentikan lebih dulu</strong> selama migrasi (downtime). Data volume
          project dan berkas bind di direktori app disalin ke server tujuan; container dibuat ulang
          di sana. Server sumber <strong>tidak dihapus</strong> — verifikasi dulu sebelum membersihkannya.
        </div>

        <div class="mb-3">
          <label class="form-label fw-semibold" for="migrate-target">Server tujuan</label>
          <select class="form-select" id="migrate-target" name="target_server_id" required>
            <option value="" selected disabled>— pilih server agent —</option>
<?php foreach ($migrationTargets as $target): ?>
<?php if (!is_array($target)) { continue; } ?>
            <option value="<?= e((string) ($target['id'] ?? '')) ?>" <?= (bool) ($target['capable'] ?? false) ? '' : 'disabled' ?>>
              <?= e((string) ($target['name'] ?? '')) ?><?= trim((string) ($target['address'] ?? '')) !== '' ? ' — ' . e((string) $target['address']) : '' ?><?= (bool) ($target['capable'] ?? false) ? '' : ' (belum siap)' ?>
            </option>
<?php endforeach; ?>
          </select>
<?php if (!$hasCapableTarget): ?>
          <div class="form-text text-warning">Belum ada target siap. Perbarui agen + Test connection di halaman Servers.</div>
<?php endif; ?>
        </div>

        <div class="form-check mb-2">
          <?php // Hidden 0 + checkbox 1: tanpa centang field tetap terkirim (server memakai nilai terakhir). ?>
          <input type="hidden" name="include_data" value="0">
          <input class="form-check-input" type="checkbox" value="1" id="migrate-include-data" name="include_data" checked>
          <label class="form-check-label" for="migrate-include-data">
            Sertakan data (volume project + berkas app)
          </label>
          <div class="form-text">
            Hilangkan centang hanya bila data akan dipindahkan manual — volume di target akan kosong.
          </div>
        </div>

<?php if ($migrationDomains !== []): ?>
        <div class="border rounded p-2 small mt-3">
          <div class="fw-semibold mb-1">Setelah migrasi berhasil</div>
          Arahkan DNS record berikut ke alamat server baru:
          <ul class="mb-1">
<?php foreach ($migrationDomains as $domain): ?>
            <li class="mono"><?= e((string) $domain) ?></li>
<?php endforeach; ?>
          </ul>
          Lalu terbitkan ulang SSL (tab Domain &amp; SSL). Migrasi tidak menyalin sertifikat.
        </div>
<?php endif; ?>

        <div class="alert alert-danger py-2 small mt-3 mb-0 d-none" id="migrate-form-error" role="alert"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Batal</button>
        <button type="submit" class="btn btn-primary btn-sm" <?= $hasCapableTarget ? '' : 'disabled' ?>>
          <?= svg_icon('move') ?> Mulai migrasi
        </button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
