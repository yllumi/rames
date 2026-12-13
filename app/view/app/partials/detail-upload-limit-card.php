<?php
// Kartu "Batas Unggah Nginx" (tab Sumber Daya). Derivasi lokal agar partial
// aman dirender mandiri (test/smoke).
$hasHostPort = (bool) ($hasHostPort ?? false);
$canDomain = (bool) ($canDomain ?? false);
$isLegacyLocal = (bool) ($isLegacyLocal ?? false);
$legacyWriteTitle = 'App legacy lokal: perubahan batas unggah Nginx tidak tersedia — pindahkan app ke server agent';
?>
  <!-- ============ Kartu: Batas Unggah Nginx (client_max_body_size) ============ -->
  <section class="card mb-4" id="upload-limit-card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h2 class="h6 mb-0">Batas Unggah Nginx</h2>
      <span class="text-muted small mono">client_max_body_size</span>
    </div>
    <div class="card-body">
      <?php
      // Batas unggah Nginx per app (`apps.json.nginx_upload_limit_mb`) —
      // diterjemahkan NginxConfigGenerator menjadi `client_max_body_size <n>m;`
      // di serve block vhost app. 0/absen = tanpa direktif (ikut default host).
      // View hanya membaca nilai + mengirim POST ke /apps/{id}/upload-limit
      // (ability `domain`); validasi rentang tetap di server (NginxUploadLimit).
      $uploadLimitMb = \app\library\Nginx\NginxUploadLimit::fromApp($app);
      ?>
      <?php if (!$hasHostPort): ?>
        <p class="text-muted small mb-0">
          App ini tidak mem-publish port host, sehingga tidak ada vhost — batas unggah Nginx tidak berlaku.
          Tambahkan <span class="mono">ports:</span> pada compose app (tab Compose) lalu <strong>Deploy Ulang</strong> bila app perlu diakses lewat domain.
        </p>
      <?php else: ?>
        <p class="text-muted small">
          Nginx host secara default hanya menerima body request <strong>1 MB</strong>, sehingga unggahan dari UI app dibalas
          <strong>413</strong> sebelum request mencapai container app (log app tidak mencatat apa pun).
          Batas ini dipasang di vhost app — subdomain, custom domain, dan semua domain tambahan (HTTP &amp; HTTPS).
          Maksimal <strong>10240 MB</strong>.
        </p>
        <?php if ($uploadLimitMb > 0): ?>
          <p class="text-muted small mb-3">
            Batas aktif: <strong><?= e((string) $uploadLimitMb) ?> MB</strong>
            (<span class="mono">client_max_body_size <?= e((string) $uploadLimitMb) ?>m;</span> di vhost app).
          </p>
        <?php else: ?>
          <p class="mb-3"><span class="text-muted small">Belum disetel — mengikuti default host.</span></p>
        <?php endif; ?>
        <?php if (!$canDomain): ?>
          <p class="text-muted small mb-0">Anda tidak punya hak mengubah batas unggah app ini.</p>
        <?php else: ?>
          <form method="post" action="/apps/<?= e($app['id']) ?>/upload-limit"<?= $isLegacyLocal ? ' onsubmit="return false;"' : '' ?>>
            <?= csrf_field() ?>
            <div class="row g-2 align-items-end">
              <div class="col-12 col-md-auto">
                <label class="form-label small mb-1" for="upload-limit-mb">Batas unggah (MB)</label>
                <input type="number" class="form-control form-control-sm" id="upload-limit-mb" name="upload_limit_mb"
                       min="0" max="10240" step="1"
                       value="<?= $uploadLimitMb > 0 ? e((string) $uploadLimitMb) : '' ?>"
                       placeholder="0 = default host" style="max-width:200px;"<?= $isLegacyLocal ? ' readonly aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>>
              </div>
              <div class="col-12 col-md-auto">
                <button class="btn btn-primary btn-sm"<?= $isLegacyLocal ? ' disabled aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>>Simpan &amp; Terapkan</button>
              </div>
            </div>
            <div class="form-text">
              Kosong/0 = hapus batas khusus app (ikut default host).
              Menyimpan akan menulis ulang config Nginx app, mengujinya dengan <span class="mono">nginx -t</span>,
              lalu me-reload Nginx host; bila uji gagal, nilai dikembalikan ke kondisi sebelumnya.
            </div>
            <?php if ($isLegacyLocal): ?>
              <p class="text-muted small mt-2 mb-0">Dinonaktifkan — app legacy lokal hanya bisa dilihat.</p>
            <?php endif; ?>
          </form>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </section>
