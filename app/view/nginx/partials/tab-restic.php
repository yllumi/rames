<?php
/**
 * Tab "Restic & S3" — repo migrasi global untuk semua server agent.
 *
 * Presentasi murni: seluruh nilai di-escape dengan `e()`, tidak ada query/logika
 * bisnis dan tidak ada pembacaan request (`$_POST`). Nilai rahasia tidak pernah
 * dikembalikan controller; hanya ringkasan publik (`$resticGlobal`) yang aman
 * dirender. Field form dikirim ke `POST /nginx/restic` (simpan + terapkan ke
 * semua agent); kosong = pertahankan nilai tersimpan, `restic_clear=1` = hapus.
 *
 * Kontrak data dari NginxController::index():
 *   $resticGlobal: array{repository, region, has_access_key, has_secret_key,
 *       has_passphrase, access_key_fingerprint, passphrase_fingerprint,
 *       updated_at, synced_at, sync_error}
 * Normalisasi defensif menjaga partial tetap dirender walau payload hilang
 * atau kosong (mis. smoke render tanpa controller).
 */
$resticGlobal = is_array($resticGlobal ?? null) ? $resticGlobal : [];

$repository = trim((string) ($resticGlobal['repository'] ?? ''));
$region = trim((string) ($resticGlobal['region'] ?? ''));
$hasAccessKey = (bool) ($resticGlobal['has_access_key'] ?? false);
$hasSecretKey = (bool) ($resticGlobal['has_secret_key'] ?? false);
$hasPassphrase = (bool) ($resticGlobal['has_passphrase'] ?? false);
$accessFingerprint = trim((string) ($resticGlobal['access_key_fingerprint'] ?? ''));
$passphraseFingerprint = trim((string) ($resticGlobal['passphrase_fingerprint'] ?? ''));
$updatedAt = trim((string) ($resticGlobal['updated_at'] ?? ''));
$syncedAt = trim((string) ($resticGlobal['synced_at'] ?? ''));
$syncError = trim((string) ($resticGlobal['sync_error'] ?? ''));

$configured = $repository !== '' || $hasAccessKey || $hasSecretKey || $hasPassphrase;
?>
<div class="row g-3">
  <div class="col-lg-7">
    <div class="card h-100">
      <div class="card-header">
        <h2 class="h6 mb-0">Repo migrasi global (Restic &amp; S3)</h2>
      </div>
      <div class="card-body">
        <p class="text-muted small mb-3">
          Repo ini dipakai <strong>semua server agent</strong> untuk fitur <strong>pindahkan app antar-server</strong>
          (sumber &amp; tujuan harus memakai repo yang sama). Saat disimpan, dashboard mengecek kredensial dan
          menginisialisasi repo di setiap server agent. Field rahasia yang dikosongkan mempertahankan nilai
          tersimpan; nilai rahasia tidak pernah ditampilkan ulang.
        </p>

        <form method="post" action="/nginx/restic">
          <?= csrf_field() ?>
          <input type="hidden" name="tab" value="restic">

          <div class="mb-3">
            <label class="form-label" for="restic-repository">Repository</label>
            <input type="text" class="form-control mono" id="restic-repository" name="restic_repository"
                   value="<?= e($repository) ?>" autocomplete="off" spellcheck="false"
                   placeholder="s3:https://<endpoint>/<bucket>/rames/migration">
            <div class="form-text">Bentuk <span class="mono">s3:https://…</span> tanpa kredensial di URL.</div>
          </div>

          <div class="mb-3">
            <label class="form-label" for="restic-region">Region S3 <span class="text-muted small">(opsional)</span></label>
            <input type="text" class="form-control mono" id="restic-region" name="restic_region"
                   value="<?= e($region) ?>" autocomplete="off" spellcheck="false" placeholder="sg-sgp-1">
          </div>

          <div class="row g-3 mb-3">
            <div class="col-md-6">
              <label class="form-label" for="restic-access">Access key ID</label>
              <input type="password" class="form-control mono" id="restic-access" name="restic_access_key_id"
                     value="" autocomplete="new-password" spellcheck="false"
                     placeholder="<?= $hasAccessKey ? 'tersimpan — kosongkan untuk mempertahankan' : 'wajib untuk S3 privat' ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label" for="restic-s3-access">Secret access key</label>
              <input type="password" class="form-control mono" id="restic-s3-access" name="restic_s3_access_key"
                     value="" autocomplete="new-password" spellcheck="false"
                     placeholder="<?= $hasSecretKey ? 'tersimpan — kosongkan untuk mempertahankan' : 'wajib untuk S3 privat' ?>">
            </div>
          </div>

          <div class="mb-3">
            <label class="form-label" for="restic-passphrase">Passphrase repo</label>
            <input type="password" class="form-control mono" id="restic-passphrase" name="restic_passphrase"
                   value="" autocomplete="new-password" spellcheck="false"
                   placeholder="<?= $hasPassphrase ? 'tersimpan — kosongkan untuk mempertahankan' : 'wajib' ?>">
            <div class="form-text">
              Passphrase yang sama dipakai semua server agent dan dashboard untuk repo migrasi ini.
            </div>
          </div>

          <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" value="1" id="restic-clear" name="restic_clear">
            <label class="form-check-label small" for="restic-clear">
              Hapus konfigurasi repo migrasi global
            </label>
            <div class="form-text">
              Centang lalu simpan untuk menghapus konfigurasi repo migrasi global; nilai lain di form diabaikan.
            </div>
          </div>

          <button class="btn btn-primary btn-sm" type="submit">
            <?= svg_icon('refresh') ?> Simpan &amp; terapkan ke semua agent
          </button>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card h-100">
      <div class="card-header">
        <h2 class="h6 mb-0">Status repo migrasi</h2>
      </div>
      <div class="card-body">
        <?php if (!$configured): ?>
        <p class="text-muted small mb-0">
          Belum ada konfigurasi repo migrasi global. Isi Repository + Passphrase (beserta kredensial S3 bila
          privat) lalu simpan untuk menerapkannya ke semua server agent.
        </p>
        <?php else: ?>
        <dl class="row small mb-3">
          <dt class="col-5 text-muted fw-normal">Repo aktif</dt>
          <dd class="col-7 mono mb-1"><?= e($repository !== '' ? $repository : '—') ?></dd>
          <dt class="col-5 text-muted fw-normal">Region</dt>
          <dd class="col-7 mono mb-1"><?= e($region !== '' ? $region : '—') ?></dd>
          <dt class="col-5 text-muted fw-normal">Access key ID</dt>
          <dd class="col-7 mb-1"><?= $hasAccessKey ? 'tersimpan' : 'belum diisi' ?></dd>
          <dt class="col-5 text-muted fw-normal">Secret access key</dt>
          <dd class="col-7 mb-1"><?= $hasSecretKey ? 'tersimpan' : 'belum diisi' ?></dd>
          <dt class="col-5 text-muted fw-normal">Passphrase</dt>
          <dd class="col-7 mb-1"><?= $hasPassphrase ? 'tersimpan' : 'belum diisi' ?></dd>
          <?php if ($accessFingerprint !== ''): ?>
          <dt class="col-5 text-muted fw-normal">Fingerprint access key</dt>
          <dd class="col-7 mono mb-1"><?= e($accessFingerprint) ?></dd>
          <?php endif; ?>
          <?php if ($passphraseFingerprint !== ''): ?>
          <dt class="col-5 text-muted fw-normal">Fingerprint passphrase</dt>
          <dd class="col-7 mono mb-1"><?= e($passphraseFingerprint) ?></dd>
          <?php endif; ?>
          <?php if ($updatedAt !== ''): ?>
          <dt class="col-5 text-muted fw-normal">Diubah</dt>
          <dd class="col-7 mb-1"><?= e($updatedAt) ?></dd>
          <?php endif; ?>
          <?php if ($syncedAt !== ''): ?>
          <dt class="col-5 text-muted fw-normal">Diterapkan</dt>
          <dd class="col-7 mb-1"><?= e($syncedAt) ?></dd>
          <?php endif; ?>
        </dl>
        <?php endif; ?>

        <?php if ($syncError !== ''): ?>
        <div class="alert alert-warning py-2 small mb-0" role="alert">
          Penerapan terakhir gagal: <?= e($syncError) ?>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
