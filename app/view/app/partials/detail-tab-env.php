  <!-- ============ Tab: Environment ============ -->
  <div class="tab-pane fade" id="tab-env" role="tabpanel" aria-labelledby="tab-env-btn">
    <?php
    $envVars = is_array($app['env'] ?? null) ? $app['env'] : [];
    $envExampleExists = empty($isRemoteServer) && is_file(\app\library\Deploy\AppDirectory::of($app) . '/.env.example');
    // App legacy lokal: env = apply ulang container → form dinonaktifkan (baca saja).
    // `$isLegacyLocal` dari detail-setup.php; fallback false untuk render mandiri.
    $isLegacyLocal = (bool) ($isLegacyLocal ?? false);
    ?>

    <section class="card mb-4">
      <div class="card-header d-flex justify-content-between align-items-center gap-2 flex-wrap">
        <h2 class="h6 mb-0">Environment Variables</h2>
        <?php if ($canEnv): ?>
        <div class="d-flex flex-wrap gap-2 align-items-center">
          <form method="post" action="/apps/<?= e($app['id']) ?>/env/upload" enctype="multipart/form-data" class="d-flex flex-wrap gap-2 align-items-center"<?= $isLegacyLocal ? ' onsubmit="return false;"' : '' ?>>
            <?= csrf_field() ?>
            <input type="file" name="env_file" accept=".env,text/plain" required aria-label="File .env" class="form-control form-control-sm" style="max-width:230px;" <?= $isBusy || $isLegacyLocal ? 'disabled' : '' ?>>
            <select name="mode" class="form-select form-select-sm" style="max-width:230px;" title="Gabungkan: kunci dari file ditambahkan, kunci yang sama ditimpa. Ganti semua: daftar variabel lama dibuang dan diganti isi file." <?= $isBusy || $isLegacyLocal ? 'disabled' : '' ?>>
              <option value="merge">Gabungkan (timpa kunci yang sama)</option>
              <option value="replace">Ganti semua</option>
            </select>
            <button class="btn btn-outline-secondary btn-sm" <?= $isBusy || $isLegacyLocal ? 'disabled' : '' ?>><?= svg_icon('upload') ?> Upload .env</button>
          </form>
          <?php if ($envExampleExists): ?>
          <form method="post" action="/apps/<?= e($app['id']) ?>/env/import" class="d-inline">
            <?= csrf_field() ?>
            <button class="btn btn-outline-secondary btn-sm" <?= $isBusy || $isLegacyLocal ? 'disabled' : '' ?>><?= svg_icon('download') ?> Import dari .env.example</button>
          </form>
          <?php endif; ?>
        </div>
        <?php endif; ?>
  </div>
  <div class="">
    <?php if (!$canEnv): ?>
      <p class="text-muted small mb-0 p-3">
        Environment variable app ini hanya bisa dilihat user dengan hak <strong>Operator</strong> ke atas
        (nilainya bisa berisi kredensial database/API).
      </p>
    <?php else: ?>
    <?php if ($isLegacyLocal): ?>
    <div class="alert alert-warning py-2 small m-3 mb-0" role="alert">
      App legacy lokal — environment variable hanya dapat dilihat. Menyimpan env berarti menciptakan ulang
      container, jadi dinonaktifkan. <strong>Pindahkan app ke server agent</strong> untuk mengubah env.
    </div>
    <?php endif; ?>
    <form method="post" action="/apps/<?= e($app['id']) ?>/env" id="env-form"<?= $isLegacyLocal ? ' onsubmit="return false;"' : '' ?>>
      <?= csrf_field() ?>
      <?php if (empty($envVars)): ?>
        <p class="text-muted small mb-3 p-3 pb-0">Belum ada environment variable. Tambahkan variabel untuk aplikasi app (mis. kredensial database), lalu klik <strong>Simpan &amp; Terapkan</strong>.</p>
      <?php endif; ?>
      <div class="table-responsive">
        <table class="table align-middle mb-3" id="env-table">
          <thead>
            <tr>
              <th class="w-40">Key</th>
              <th>Value</th>
              <th class="text-end" style="width:70px;">Hapus</th>
            </tr>
          </thead>
          <tbody>
            <?php $i = 0; foreach ($envVars as $k => $v): ?>
            <tr data-env-row>
              <td><input type="text" name="env[<?= $i ?>][key]" value="<?= e((string) $k) ?>" class="form-control form-control-sm mono" placeholder="APP_KEY" required<?= $isLegacyLocal ? ' readonly' : '' ?>></td>
              <td>
                <div class="input-group input-group-sm">
                  <input type="password" name="env[<?= $i ?>][value]" value="<?= e((string) $v) ?>" class="form-control mono env-value" placeholder="nilai" autocomplete="off"<?= $isLegacyLocal ? ' readonly' : '' ?>>
                  <button type="button" class="btn btn-outline-secondary env-reveal" tabindex="-1" title="Tampilkan / sembunyikan nilai"><?= svg_icon('eye') ?></button>
                </div>
              </td>
              <td class="text-end">
                <input class="form-check-input" type="checkbox" name="env_delete[]" value="<?= e((string) $k) ?>" title="Hapus variabel ini"<?= $isLegacyLocal ? ' disabled' : '' ?>>
              </td>
            </tr>
            <?php $i++; endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="p-3">
        <p class="text-muted small mb-3">
          Nilai ter-mask; klik ikon mata per baris atau tombol <strong>Tampilkan semua</strong>. Perubahan diterapkan dengan menciptakan
          ulang container yang env-nya berubah (tanpa rebuild source). Variabel tersedia
          untuk substitusi <code>${VAR}</code> di <span class="mono">docker-compose.yml</span>
          dan di-inject ke environment <strong>semua container</strong> app.
          Upload <span class="mono">.env</span> menambahkan/menimpa variabel dari file
          (mode <strong>Ganti semua</strong> menghapus variabel lama yang tidak ada di file)
          dan belum diterapkan sampai Anda menekan <strong>Simpan &amp; Terapkan</strong>.
          <?php if (!empty($isRemoteServer)): ?>
          <span class="d-block mt-2">App ini berjalan di server agent: <strong>Simpan &amp; Terapkan</strong> dikirim sebagai job ke server tersebut; progresnya terlihat pada status app.</span>
          <?php endif; ?>
        </p>
        <div class="d-flex flex-wrap gap-2 align-items-center">
          <button type="button" class="btn btn-outline-secondary btn-sm" id="env-toggle-all" aria-pressed="false" title="Tampilkan semua nilai variabel"><?= svg_icon('eye') ?> Tampilkan semua</button>
          <button type="button" class="btn btn-outline-secondary btn-sm" id="env-add-row"<?= $isLegacyLocal ? ' disabled aria-disabled="true"' : '' ?>><?= svg_icon('plus') ?> Tambah variabel</button>
          <button type="submit" class="btn btn-primary btn-sm" <?= $isBusy || $isLegacyLocal ? 'disabled' : '' ?><?= $isLegacyLocal ? ' aria-disabled="true" title="App legacy lokal: apply env tidak tersedia — pindahkan app ke server agent"' : '' ?>>Simpan &amp; Terapkan</button>
          <?php if ($isLegacyLocal): ?>
            <span class="text-muted small">Dinonaktifkan — app legacy lokal hanya bisa dilihat.</span>
          <?php elseif ($isBusy): ?>
            <span class="text-muted small">Dinonaktifkan sementara app sedang diproses.</span>
          <?php endif; ?>
        </div>
      </div>
    </form>
    <?php endif; ?>
  </div>
</section>

<script>
(function () {
  var table = document.getElementById('env-table');
  var addBtn = document.getElementById('env-add-row');
  if (!table || !addBtn) return;
  var toggleAllBtn = document.getElementById('env-toggle-all');
  // Status global "semua nilai sedang tampil" — dipakai baris baru agar ikut
  // aturan yang sama, dan diselaraskan ulang setiap kali ikon mata per baris diklik.
  var revealedAll = false;
  var rowIndex = <?= (int) count($envVars) ?>;

  function envValues() {
    var tbody = table.querySelector('tbody');
    if (!tbody) return [];
    return Array.prototype.slice.call(tbody.querySelectorAll('.env-value'));
  }

  function isAllRevealed() {
    var values = envValues();
    if (!values.length) return false;
    return values.every(function (input) { return input.type === 'text'; });
  }

  function syncToggleAll() {
    if (!toggleAllBtn) return;
    revealedAll = isAllRevealed();
    toggleAllBtn.replaceChildren(
      ramesIconNode(revealedAll ? 'eye-off' : 'eye'),
      document.createTextNode(revealedAll ? ' Sembunyikan semua' : ' Tampilkan semua')
    );
    toggleAllBtn.setAttribute('aria-pressed', revealedAll ? 'true' : 'false');
    toggleAllBtn.title = revealedAll ? 'Sembunyikan semua nilai variabel' : 'Tampilkan semua nilai variabel';
  }

  function setRowRevealed(tr, reveal) {
    var input = tr.querySelector('.env-value');
    if (!input) return;
    input.type = reveal ? 'text' : 'password';
    var btn = tr.querySelector('.env-reveal');
    if (btn) btn.replaceChildren(ramesIconNode(reveal ? 'eye-off' : 'eye'));
  }

  if (toggleAllBtn) {
    // Tampilkan/sembunyikan SEMUA nilai sekaligus (tidak submit, tidak ubah nilai).
    toggleAllBtn.addEventListener('click', function () {
      var reveal = !isAllRevealed();
      var rows = table.querySelectorAll('tbody tr[data-env-row]');
      for (var i = 0; i < rows.length; i++) setRowRevealed(rows[i], reveal);
      syncToggleAll();
    });

    // Label awal selalu konsisten dengan kondisi DOM (mis. browser me-restore form).
    syncToggleAll();
  }

  addBtn.addEventListener('click', function () {
    var tr = document.createElement('tr');
    tr.setAttribute('data-env-row', '');
    // Markup baris statis (tanpa data pengguna) — ikon sprite lewat
    // `ramesIcon()`, aman di innerHTML; ikon dinamis memakai `ramesIconNode()`.
    tr.innerHTML =
      '<td><input type="text" name="env[' + rowIndex + '][key]" class="form-control form-control-sm mono" placeholder="APP_KEY"></td>' +
      '<td><div class="input-group input-group-sm">' +
        '<input type="password" name="env[' + rowIndex + '][value]" class="form-control mono env-value" placeholder="nilai" autocomplete="off">' +
        '<button type="button" class="btn btn-outline-secondary env-reveal" tabindex="-1" title="Tampilkan / sembunyikan nilai">' + ramesIcon('eye') + '</button>' +
      '</div></td>' +
      '<td class="text-end"><input class="form-check-input" type="checkbox" name="env_delete[]" title="Hapus variabel ini"></td>';
    table.querySelector('tbody').appendChild(tr);
    // Baris baru ikut status global: bila semua sedang tampil, langsung tampil.
    setRowRevealed(tr, revealedAll);
    rowIndex++;
  });

  // Reveal/sembunyikan nilai (delegasi — ikut berlaku untuk baris baru)
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('.env-reveal');
    if (!btn) return;
    var input = btn.parentElement.querySelector('.env-value');
    if (!input) return;
    input.type = input.type === 'password' ? 'text' : 'password';
    btn.replaceChildren(ramesIconNode(input.type === 'password' ? 'eye' : 'eye-off'));
    // Jangan biarkan label tombol global berbohong setelah toggle per baris.
    syncToggleAll();
  });
})();
</script>
  </div>
