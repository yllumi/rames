<?php $pageTitle = 'Create App'; $active = 'apps'; ?>
<?php
// Empat mode create app:
//   git      — clone repo yang berisi docker-compose.yml (default)
//   compose  — paste/upload docker-compose.yml + file pendukung (tanpa repo Git),
//              untuk app dengan image prebuilt (tanpa build context).
//   template — galeri template app siap-pakai (compose prebuilt yang sudah
//              disiapkan di folder `templates/<slug>/`, docs/SPECS.md §7.2b).
//   folder   — daftarkan project compose yang SUDAH ADA di folder server lokal
//              (deploy in-place, `build:` didukung). Admin-only dan hanya aktif
//              bila allowlist env `LOCAL_PROJECTS_ROOTS` diisi; Rames menulis
//              berkas override-nya ke `<folder>/.rames/` (docs/SPECS.md §7.2).
$mode = in_array(($mode ?? 'git'), ['compose', 'template', 'folder'], true) ? (string) $mode : 'git';
$templates = $templates ?? [];

// State tambahan: saat clone repo private gagal, form dirender ulang bersama
// public key deploy key supaya user bisa menambahkannya ke repo lalu coba lagi.
$sshPubkey = $sshPubkey ?? null;
$authMethod = $auth_method ?? 'none';
$previewError = $preview_error ?? null;
// Nilai form dipertahankan saat re-render setelah Analisis Repo gagal.
$formName = $form_name ?? '';
// Subdomain opsional (label, bukan FQDN). Field diisi otomatis dari nama app
// oleh JS di bawah; nilai dari server (bila ada) tidak pernah ditimpa.
$formSubdomain = $form_subdomain ?? '';
$formRepoUrl = $form_repo_url ?? '';
$formBranch = $form_branch ?? 'main';
// Nilai form mode compose dipertahankan saat validasi gagal.
$formCompose = $form_compose ?? '';
$composeError = $compose_error ?? null;

// Mode "Folder project" (deploy in-place). Semua variabel opsional: view tetap
// aman bila controller belum mengirimnya (mode folder otomatis tidak aktif).
$folderAvailable = (bool) ($folderAvailable ?? false);
$folderRoots = is_array($folderRoots ?? null)
    ? array_values(array_filter(
        $folderRoots,
        static fn (mixed $root): bool => is_string($root) && trim($root) !== ''
    ))
    : [];
$folderErrorValue = $folderError ?? null;
$folderError = is_string($folderErrorValue) && trim($folderErrorValue) !== ''
    ? trim($folderErrorValue)
    : null;
// Path folder yang dipertahankan saat validasi gagal (bukan path final —
// server memvalidasi ulang allowlist & isi folder).
$formFolder = is_string($formFolder ?? null) ? trim((string) $formFolder) : '';
if ($mode === 'folder' && !$folderAvailable) {
    // Pertahanan berlapis: tab folder tidak dirender tanpa allowlist env, jadi URL
    // `?mode=folder` yang diketik manual jatuh kembali ke mode Git. Server tetap
    // menolak `POST /apps/create/folder` (otorisasi + allowlist).
    $mode = 'git';
}

// Pemilih server tujuan (multi-server: docs/SPECS.md §2a, docs/ARCHITECTURE.md §5.22).
// Payload dari `CreateController::serverFormContext()`: `servers`,
// `selectedServerId`, `canSelectServer`. View hanya merender — server tetap
// sumber kebenaran (`resolveCreateServer()` memvalidasi ulang `server_id`).
// Nilai teks aman dari payload: hanya scalar yang dipakai (array/objek
// diabaikan) supaya view tidak pernah warning karena data registry rusak.
$wizardText = static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '';

$wizardServers = is_array($servers ?? null) ? array_values(array_filter($servers, 'is_array')) : [];
$wizardSelectedServerId = $wizardText($selectedServerId ?? '');
if ($wizardSelectedServerId === '') {
    $wizardSelectedServerId = \app\library\Storage\ServerStore::LOCAL_ID;
}
$wizardCanSelectServer = (bool) ($canSelectServer ?? false);
// Selektor dirender untuk user yang **boleh memilih server** (admin maupun member
// bergrant `server_select`) bila ada >1 pilihan. Controller hanya mengirim server
// lokal saat `canSelectServer` false, jadi nama server lain tidak pernah dirender
// (bukan sekadar tombol yang disembunyikan). View tetap menjaga diri sendiri: bila
// `$wizardCanSelectServer` false, catatan read-only memakai proyeksi server lokal
// (lihat `$wizardLocalServerProjection` di bawah).
$wizardShowServerSelect = $wizardCanSelectServer && count($wizardServers) > 1;

// Navigasi wizard mempertahankan pilihan server (docs/SPECS.md §2a). Parameter
// `server_id` hanya ditambahkan bila server terpilih BUKAN server lokal **dan**
// user memang boleh memilih server (`$wizardCanSelectServer`) — supaya URL
// default user tanpa grant tetap bersih (absen = server lokal) dan payload di
// luar kontrak tidak membocorkan id server agent lewat `href`.
$wizardNavServerParam = ($wizardCanSelectServer
    && $wizardSelectedServerId !== ''
    && strtolower($wizardSelectedServerId) !== \app\library\Storage\ServerStore::LOCAL_ID)
    ? 'server_id=' . rawurlencode($wizardSelectedServerId)
    : '';
// Menempelkan parameter tanpa merusak query yang sudah ada (`?mode=…`); hasil
// tetap di-`e()` di atribut href, jadi `&` di sini menjadi `&amp;`.
$wizardNavUrl = static function (string $path) use ($wizardNavServerParam): string {
    if ($wizardNavServerParam === '') {
        return $path;
    }

    return $path . (str_contains($path, '?') ? '&' : '?') . $wizardNavServerParam;
};

// Proyeksi render tiap server: label opsi (teks polos — `<option>` tidak bisa
// memuat badge), kelas badge baku repo, dan catatan kesiapan.
$wizardServerOptions = [];
$wizardSelectedServer = null;
foreach ($wizardServers as $wizardServer) {
    $wizardId = $wizardText($wizardServer['id'] ?? '');
    if ($wizardId === '') {
        continue;
    }
    $wizardIsLocal = strtolower($wizardText($wizardServer['kind'] ?? '')) === 'local';
    $wizardServerName = $wizardText($wizardServer['name'] ?? '');
    $wizardServerName = $wizardServerName !== '' ? $wizardServerName : $wizardId;
    $wizardServerDomain = $wizardText($wizardServer['domain'] ?? '');
    $wizardServerEnabled = !empty($wizardServer['enabled']);
    $wizardServerStatus = strtolower($wizardText($wizardServer['status'] ?? ''));
    $wizardServerStatus = $wizardServerStatus !== '' ? $wizardServerStatus : 'unknown';

    $wizardOptionLabel = $wizardServerName . ' — ' . ($wizardIsLocal ? 'lokal' : 'agent');
    if ($wizardServerDomain !== '') {
        $wizardOptionLabel .= ' · ' . $wizardServerDomain;
    }
    if (!$wizardServerEnabled) {
        $wizardOptionLabel .= ' (nonaktif)';
    }

    $wizardOption = [
        'id' => $wizardId,
        'label' => $wizardOptionLabel,
        'name' => $wizardServerName,
        'domain' => $wizardServerDomain,
        'local' => $wizardIsLocal,
        'enabled' => $wizardServerEnabled,
        'status' => $wizardServerStatus,
        'badge' => $wizardServerStatus === 'online'
            ? 'badge-running'
            : ($wizardServerStatus === 'offline' ? 'badge-error' : 'badge-unknown'),
        // Catatan kesiapan hanya untuk agent: server lokal tidak punya status
        // koneksi (selalu dipakai dari dashboard ini).
        'note' => !$wizardIsLocal && (!$wizardServerEnabled || $wizardServerStatus !== 'online'),
    ];
    $wizardServerOptions[] = $wizardOption;
    if ($wizardId === $wizardSelectedServerId) {
        $wizardSelectedServer = $wizardOption;
    }
}
// Proyeksi server lokal (turunan murni, tanpa logika bisnis): nilai aman untuk
// catatan read-only saat identitas server terpilih tidak boleh/tidak bisa
// ditampilkan.
$wizardLocalServerProjection = [
    'id' => \app\library\Storage\ServerStore::LOCAL_ID,
    'label' => 'lokal',
    'name' => 'lokal',
    'domain' => '',
    'local' => true,
    'enabled' => true,
    'status' => 'unknown',
    'badge' => 'badge-unknown',
    'note' => false,
];
if ($wizardSelectedServer === null) {
    // `$servers` kosong/absen (varian render lama): tetap aman — catatan
    // read-only tanpa nama server asing, dan tanpa selektor.
    $wizardSelectedServer = $wizardLocalServerProjection;
}
if (!$wizardCanSelectServer && !$wizardSelectedServer['local']) {
    // Payload di luar kontrak (`canSelectServer=false` + `selectedServerId`
    // menunjuk server agent): selektor tidak dirender, jadi catatan read-only
    // juga tidak boleh memuat nama/domain server non-lokal. Pertahanan berlapis
    // di sisi view — server tetap memvalidasi ulang `server_id` saat POST
    // (`resolveCreateServer()`).
    $wizardSelectedServer = $wizardLocalServerProjection;
}

$breadcrumbs = [
    ['label' => 'Apps', 'href' => '/apps'],
    ['label' => 'Buat App', 'href' => null],
];
?>
<?php include app_path() . '/view/partials/header.php'; ?>

<div class="page-head mb-4">
  <div>
    <h1 class="h3 mb-1">Create App</h1>
    <p class="text-muted mb-0">Pilih sumber app: clone repo Git, paste/upload <code>docker-compose.yml</code>, pakai template siap-pakai<?= $folderAvailable ? ', atau daftarkan folder project yang sudah ada di server' : '' ?>.</p>
  </div>
</div>

<nav aria-label="Mode create app">
<ul class="nav nav-pills tab-scroll mb-3">
  <li class="nav-item">
    <a class="nav-link <?= $mode === 'template' ? 'active' : '' ?>" href="<?= e($wizardNavUrl('/apps/create?mode=template')) ?>" <?= $mode === 'template' ? 'aria-current="page"' : '' ?>>Template</a>
  </li>
  <li class="nav-item">
    <a class="nav-link <?= $mode === 'git' ? 'active' : '' ?>" href="<?= e($wizardNavUrl('/apps/create')) ?>" <?= $mode === 'git' ? 'aria-current="page"' : '' ?>>Clone repo Git</a>
  </li>
  <li class="nav-item">
    <a class="nav-link <?= $mode === 'compose' ? 'active' : '' ?>" href="<?= e($wizardNavUrl('/apps/create?mode=compose')) ?>" <?= $mode === 'compose' ? 'aria-current="page"' : '' ?>>Compose (paste / upload)</a>
  </li>
  <?php // Tab folder paling kanan dan hanya dirender bila allowlist folder aktif. ?>
  <?php if ($folderAvailable): ?>
  <li class="nav-item">
    <a class="nav-link <?= $mode === 'folder' ? 'active' : '' ?>" href="<?= e($wizardNavUrl('/apps/create?mode=folder')) ?>" <?= $mode === 'folder' ? 'aria-current="page"' : '' ?>>Folder project</a>
  </li>
  <?php endif; ?>
</ul>
</nav>

<?php if ($mode === 'compose'): ?>
<div class="card form-card">
  <div class="card-body p-4">
    <p class="text-muted small">
      Mode ini untuk mendeploy app yang <strong>tidak butuh build image custom</strong> — seluruh service
      memakai <code>image:</code> prebuilt (mis. <code>nginx:alpine</code>). Sistem menulis file ke
      <code>apps/{nama}</code>, mendeteksi port, lalu menampilkan konfirmasi sebelum deploy.
    </p>

    <?php if ($composeError): ?>
    <div class="alert alert-warning" role="alert">
      <strong>Compose ditolak:</strong> <?= e($composeError) ?>
    </div>
    <?php endif; ?>

    <form method="post" action="/apps/create/compose" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <?php if ($wizardShowServerSelect): ?>
      <div class="mb-3">
        <label class="form-label" for="compose-server-id">Server tujuan</label>
        <select class="form-select" name="server_id" id="compose-server-id" style="max-width:420px;">
          <?php foreach ($wizardServerOptions as $wizardServerOption): ?>
          <option value="<?= e($wizardServerOption['id']) ?>"<?= $wizardServerOption['id'] === $wizardSelectedServerId ? ' selected' : '' ?><?= $wizardServerOption['enabled'] ? '' : ' disabled' ?>><?= e($wizardServerOption['label']) ?></option>
          <?php endforeach; ?>
        </select>
        <div class="form-text">
          App dibangun &amp; dijalankan di server ini — <strong>lokal</strong> = dashboard ini,
          <strong>agent</strong> = server terdaftar. Server app tidak bisa dipindah setelah app dibuat.
        </div>
        <?php foreach ($wizardServerOptions as $wizardServerOption): ?>
        <?php if (!$wizardServerOption['note']) { continue; } ?>
        <div class="form-text">
          Server <strong><?= e($wizardServerOption['name']) ?></strong>
          <?php if (!$wizardServerOption['enabled']): ?><span class="badge badge-stopped">nonaktif</span><?php endif; ?>
          <?php if ($wizardServerOption['status'] !== 'online'): ?><span class="badge <?= e($wizardServerOption['badge']) ?>"><?= e($wizardServerOption['status']) ?></span><?php endif; ?>
          <?php if (!$wizardServerOption['enabled']): ?>— aktifkan dulu di halaman Servers.<?php endif; ?>
          <?php if ($wizardServerOption['status'] !== 'online'): ?>Agent belum online — jalankan Test connection di halaman Servers sebelum memilihnya.<?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <div class="mb-3">
        <label class="form-label">Server tujuan</label>
        <p class="form-text mb-0">
          App akan dibuat di server <strong><?= e($wizardSelectedServer['name']) ?></strong><?php if (!$wizardSelectedServer['local']): ?> <span class="badge <?= e($wizardSelectedServer['badge']) ?>"><?= e($wizardSelectedServer['status']) ?></span><?php endif; ?>.
        </p>
      </div>
      <?php endif; ?>
      <div class="mb-3">
        <label class="form-label" for="compose-name">Nama app (slug)</label>
        <input type="text" class="form-control" id="compose-name" name="name" placeholder="myapp" value="<?= e($formName) ?>" required>
        <div class="form-text">Hanya huruf kecil a-z, angka, dan strip (-). Dipakai sebagai nama project compose, nama direktori, dan subdomain default.</div>
      </div>

      <div class="mb-3">
        <label class="form-label" for="compose-subdomain">Subdomain <span class="text-muted small">(opsional)</span></label>
        <input type="text" class="form-control mono" id="compose-subdomain" name="subdomain" value="<?= e($formSubdomain) ?>"
               placeholder="myapp-7k2x9p" pattern="[a-z0-9](?:[a-z0-9-]*[a-z0-9])?" maxlength="63" autocomplete="off"
               title="Huruf kecil a-z, angka, dan strip (-) saja; tidak boleh diawali/diakhiri strip; maksimal 63 karakter."
               style="max-width:360px;">
        <div class="form-text">
          Kosongkan = pakai nama app. Huruf kecil a-z, angka, dan strip (-) saja; harus unik antar app.
          Dipakai untuk vhost Nginx &amp; sertifikat SSL (<span class="mono">{subdomain}.<?= e((string) config('deploy.app_domain')) ?></span>).
          Terisi otomatis saat Anda mengetik nama app — boleh diubah.
        </div>
      </div>

      <div class="mb-3">
        <label class="form-label" for="compose-content">Isi <code>docker-compose.yml</code></label>
        <textarea class="form-control mono" id="compose-content" name="compose" rows="14" placeholder="services:&#10;  web:&#10;    image: nginx:alpine&#10;    ports:&#10;      - &quot;8080:80&quot;"><?= e($formCompose) ?></textarea>
        <div class="form-text">
          Tempel isi compose di sini, <em>atau</em> unggah filenya pada kolom di bawah (pilih salah satu).
        </div>
      </div>

      <div class="mb-3">
        <label class="form-label" for="compose-files">Upload file (opsional)</label>
        <input type="file" class="form-control" id="compose-files" name="files[]" multiple>
        <div class="form-text">
          Unggah <code>docker-compose.yml</code> (bila tidak menempel isinya di atas) beserta file pendukung
          lain yang di-bind mount ke container (mis. <code>nginx.conf</code>). Maks 1 MB per file.
          Bila ada, unggah juga <code>.env.example</code> — kunci &amp; nilai contohnya dipakai untuk mengisi
          form environment variable di langkah konfirmasi.
          File override yang dikelola dashboard (<code>docker-compose.override*</code>) tidak boleh diunggah.
        </div>
      </div>

      <div class="alert alert-secondary small" role="alert">
        Service <strong>wajib</strong> punya <code>image:</code> dan <strong>tidak boleh</strong> memakai
        <code>build:</code> — mode ini tidak punya source/build context. Untuk app yang di-build dari source,
        gunakan mode <a href="<?= e($wizardNavUrl('/apps/create')) ?>">Clone repo Git</a>.
        Setelah dibuat, compose masih bisa diubah lewat tab <strong>Compose</strong> di halaman detail app.
      </div>

      <div class="d-flex gap-2">
        <button type="submit" class="btn btn-primary">Lanjut ke Konfirmasi</button>
        <a class="btn btn-outline-secondary" href="/apps">Batal</a>
      </div>
    </form>
  </div>
</div>

<?php elseif ($mode === 'template'): ?>
<div class="mb-3">
  <p class="text-muted small mb-0">
    Template adalah app <strong>docker-ready</strong> yang sudah disiapkan (image prebuilt, port, dan
    variabel environment-nya). Host port otomatis dicari yang bebas, nama container otomatis berprefix nama app, dan app tetap
    muncul di daftar seperti app biasa (bisa Stop/Rebuild/Delete, atur domain, terminal, dll).
  </p>
</div>

<?php if ($templates === []): ?>
<div class="card form-card">
  <div class="card-body p-4">
    <div class="alert alert-secondary mb-0" role="alert">
      Belum ada template di folder <code>templates/</code>. Tambahkan satu direktori per template berisi
      <code>template.yml</code> (metadata), <code>docker-compose.yml</code> (image prebuilt, tanpa <code>build:</code>),
      dan folder <code>files/</code> bila ada file pendukung yang di-bind mount.
    </div>
  </div>
</div>
<?php else: ?>
<?php
// Peta logo diturunkan sekali per render lewat helper `template_logo_map()`
// (satu sumber, dipakai juga tab Template halaman Config & form deploy).
$logoMap = template_logo_map();
?>
<div class="template-grid">
  <?php $templateIndex = 0; foreach ($templates as $t): $modalId = 'template-detail-' . $templateIndex++; ?>
  <?php $slug = is_string($t['slug'] ?? null) ? $t['slug'] : ''; $logoExtension = preg_match('/\A[a-z0-9-]+\z/D', $slug) === 1 ? ($logoMap[$slug] ?? '') : ''; $hasLogo = $logoExtension !== ''; ?>
  <button type="button" class="template-tile" data-bs-toggle="modal" data-bs-target="#<?= e($modalId) ?>" aria-haspopup="dialog" aria-controls="<?= e($modalId) ?>" aria-label="Detail template <?= e($t['title']) ?>">
    <span class="template-tile-media">
      <?php if ($hasLogo): ?>
      <img class="template-tile-logo" src="/images/templates/<?= e($slug) ?>.<?= e($logoExtension) ?>" alt="<?= e($t['title']) ?>" loading="lazy">
      <?php else: ?>
      <span class="template-tile-fallback" aria-hidden="true"><?= template_icon(is_string($t['icon'] ?? null) ? trim((string) $t['icon']) : '', 'icon-lg') ?></span>
      <?php endif; ?>
    </span>
    <span class="template-tile-name"><?= e($t['title']) ?></span>
    <span class="template-tile-category"><?= e($t['category']) ?></span>
  </button>
  <?php endforeach; ?>
</div>

<?php $templateIndex = 0; foreach ($templates as $t): $modalId = 'template-detail-' . $templateIndex++; $docsUrl = is_string($t['docs_url'] ?? null) ? trim($t['docs_url']) : ''; $docsUrlParts = $docsUrl !== '' ? parse_url($docsUrl) : false; $docsUrlIsSafe = filter_var($docsUrl, FILTER_VALIDATE_URL) !== false && is_array($docsUrlParts) && in_array(strtolower((string) ($docsUrlParts['scheme'] ?? '')), ['http', 'https'], true); ?>
<div class="modal fade" id="<?= e($modalId) ?>" tabindex="-1" aria-labelledby="<?= e($modalId) ?>-title" aria-describedby="<?= e($modalId) ?>-description" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <div class="me-3">
          <h2 class="modal-title h5 mb-1" id="<?= e($modalId) ?>-title">
            <?php $modalSlug = is_string($t['slug'] ?? null) ? $t['slug'] : ''; $modalLogoExtension = preg_match('/\A[a-z0-9-]+\z/D', $modalSlug) === 1 ? ($logoMap[$modalSlug] ?? '') : ''; ?>
            <?php if ($modalLogoExtension !== ''): ?>
            <img class="template-logo-inline me-1" src="/images/templates/<?= e($modalSlug) ?>.<?= e($modalLogoExtension) ?>" alt="">
            <?php else: ?>
            <span class="me-1" aria-hidden="true"><?= template_icon(is_string($t['icon'] ?? null) ? trim((string) $t['icon']) : '') ?></span>
            <?php endif ?><?= e($t['title']) ?>
          </h2>
          <span class="badge text-bg-secondary"><?= e($t['category']) ?></span>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
      </div>
      <div class="modal-body">
        <p class="text-muted" id="<?= e($modalId) ?>-description"><?= ($t['description'] ?? '') !== '' ? e($t['description']) : 'Tidak ada deskripsi.' ?></p>

        <?php if ($t['valid']): ?>
        <div class="alert alert-success py-2" role="status">Template valid dan siap di-deploy.</div>
        <?php else: ?>
        <div class="alert alert-danger" role="alert">
          <strong>Template tidak valid.</strong>
          <?php if (($t['error'] ?? '') !== ''): ?><div><?= e((string) $t['error']) ?></div><?php endif; ?>
        </div>
        <?php endif; ?>

        <ul class="nav nav-tabs mb-3" id="<?= e($modalId) ?>-tabs" role="tablist">
          <li class="nav-item" role="presentation">
            <button class="nav-link active" id="<?= e($modalId) ?>-tab-detail" data-bs-toggle="tab" data-bs-target="#<?= e($modalId) ?>-pane-detail" type="button" role="tab" aria-controls="<?= e($modalId) ?>-pane-detail" aria-selected="true">Detail</button>
          </li>
          <li class="nav-item" role="presentation">
            <button class="nav-link" id="<?= e($modalId) ?>-tab-guide" data-bs-toggle="tab" data-bs-target="#<?= e($modalId) ?>-pane-guide" type="button" role="tab" aria-controls="<?= e($modalId) ?>-pane-guide" aria-selected="false">Panduan</button>
          </li>
        </ul>
        <div class="tab-content">
          <div class="tab-pane fade show active" id="<?= e($modalId) ?>-pane-detail" role="tabpanel" aria-labelledby="<?= e($modalId) ?>-tab-detail">
            <dl class="row small mb-0">
              <?php if (($t['image'] ?? '') !== ''): ?>
              <dt class="col-sm-4">Image</dt><dd class="col-sm-8 mono text-break"><?= e($t['image']) ?></dd>
              <?php endif; ?>
              <dt class="col-sm-4">Port</dt>
              <dd class="col-sm-8 mono"><?= ($t['ports'] ?? []) !== [] ? e(implode(', ', array_map('strval', $t['ports']))) : 'Tidak ada' ?></dd>
              <dt class="col-sm-4">Domain</dt>
              <dd class="col-sm-8 mono"><?= ($t['primary']['service'] ?? '') !== '' ? e($t['primary']['service'] . ':' . $t['primary']['port']) : 'Tidak disetel' ?></dd>
              <dt class="col-sm-4">Variabel environment</dt>
              <dd class="col-sm-8"><?= e((string) count($t['env'] ?? [])) ?></dd>
              <dt class="col-sm-4">File pendukung</dt>
              <dd class="col-sm-8">
                <?php if (($t['files'] ?? []) === []): ?>Tidak ada
                <?php else: ?>
                <ul class="mb-0 ps-3">
                  <?php foreach ($t['files'] as $file): ?><li class="mono text-break"><?= e($file) ?></li><?php endforeach; ?>
                </ul>
                <?php endif; ?>
              </dd>
              <?php if (($t['docs_url'] ?? '') !== ''): ?>
              <dt class="col-sm-4">Dokumentasi</dt>
              <dd class="col-sm-8"><?php if ($docsUrlIsSafe): ?><a href="<?= e($docsUrl) ?>" target="_blank" rel="noopener">Buka dokumentasi</a><?php else: ?><?= e($docsUrl) ?><?php endif; ?></dd>
              <?php endif; ?>
            </dl>
          </div>
          <div class="tab-pane fade" id="<?= e($modalId) ?>-pane-guide" role="tabpanel" aria-labelledby="<?= e($modalId) ?>-tab-guide">
            <?php if ((string) ($t['guide_html'] ?? '') === ''): ?>
            <p class="text-muted small mb-0"><?= e('Panduan belum tersedia untuk template ini.') ?></p>
            <?php else: ?>
            <?php // HTML hasil sanitasi Markdown::toHtml() — sengaja dirender tanpa e(). ?>
            <div class="guide-content"><?= $t['guide_html'] ?></div>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <?php if ($t['valid']): ?>
        <a class="btn btn-primary" href="<?= e($wizardNavUrl('/apps/create/template/' . $t['slug'])) ?>">Deploy</a>
        <?php else: ?>
        <button type="button" class="btn btn-primary" disabled>Deploy</button>
        <?php endif; ?>
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Tutup</button>
      </div>
    </div>
  </div>
</div>
<?php endforeach; ?>
<?php endif; ?>

<?php elseif ($mode === 'folder'): ?>
<div class="card form-card">
  <div class="card-body p-4">
    <p class="text-muted small">
      Daftarkan project <strong>docker compose yang sudah ada di folder server lokal ini</strong>. Rames
      menjalankan <code>docker compose</code> langsung di folder tersebut (<em>in-place</em>) lalu mengelola
      port, domain, SSL, env, dan limit resource lewat berkas override-nya sendiri.
    </p>

    <?php if ($folderError !== null): ?>
    <div class="alert alert-warning" role="alert">
      <strong>Folder ditolak:</strong> <?= e($folderError) ?>
    </div>
    <?php endif; ?>

    <div class="mb-3">
      <label class="form-label">Server tujuan</label>
      <p class="form-text mb-0">
        Hanya server <strong>lokal</strong> — folder project harus terlihat oleh dashboard ini. Untuk app di
        server lain, gunakan mode <a href="<?= e($wizardNavUrl('/apps/create')) ?>">Clone repo Git</a>.
      </p>
    </div>

    <form method="post" action="/apps/create/folder">
      <?= csrf_field() ?>

      <div class="mb-3">
        <label class="form-label" for="folder-name">Nama app (slug)</label>
        <input type="text" class="form-control" id="folder-name" name="name" placeholder="myapp" value="<?= e($formName) ?>" required>
        <div class="form-text">
          Hanya huruf kecil a-z, angka, dan strip (-). Dipakai sebagai nama <strong>project compose</strong>
          (bukan nama folder) dan subdomain default.
        </div>
      </div>

      <div class="mb-3">
        <label class="form-label" for="folder-subdomain">Subdomain <span class="text-muted small">(opsional)</span></label>
        <input type="text" class="form-control mono" id="folder-subdomain" name="subdomain" value="<?= e($formSubdomain) ?>"
               placeholder="myapp-7k2x9p" pattern="[a-z0-9](?:[a-z0-9-]*[a-z0-9])?" maxlength="63" autocomplete="off"
               title="Huruf kecil a-z, angka, dan strip (-) saja; tidak boleh diawali/diakhiri strip; maksimal 63 karakter."
               style="max-width:360px;">
        <div class="form-text">
          Kosongkan = pakai nama app. Dipakai untuk vhost Nginx &amp; sertifikat SSL
          (<span class="mono">{subdomain}.<?= e((string) config('deploy.app_domain')) ?></span>).
          Terisi otomatis saat Anda mengetik nama app — boleh diubah.
        </div>
      </div>

      <div class="mb-3">
        <label class="form-label" for="folder-path">Path folder project</label>
        <div class="d-flex flex-wrap align-items-start gap-2">
          <input type="text" class="form-control mono" id="folder-path" name="folder" value="<?= e($formFolder) ?>"
                 placeholder="/srv/projects/myapp" required autocomplete="off" spellcheck="false"
                 aria-describedby="folder-path-help" style="max-width:520px;">
          <?php // Tombol hanya jalan pintas: tanpa JS, path absolut bisa diketik langsung. ?>
          <button type="button" class="btn btn-outline-secondary" id="folder-browse"
                  aria-haspopup="dialog" aria-controls="folder-picker-modal"
                  title="Telusuri folder di server" aria-label="Telusuri folder di server"><?= svg_icon('folder') ?> Telusuri</button>
        </div>
        <div class="form-text" id="folder-path-help">
          Path <strong>absolut</strong> folder yang berisi <code>docker-compose.yml</code> di level teratas folder
          itu. Boleh diketik langsung; tombol <em>Telusuri</em> hanya membantu memilih.
        </div>
        <?php if ($folderRoots !== []): ?>
        <div class="form-text">
          Folder yang diizinkan (allowlist server):
          <ul class="mb-0 ps-3">
            <?php foreach ($folderRoots as $folderRoot): ?>
            <li class="mono text-break"><?= e($folderRoot) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
        <?php endif; ?>
      </div>

      <div class="alert alert-secondary small" role="alert">
        <ul class="mb-0 ps-3">
          <li><code>docker-compose.yml</code> dibaca di <strong>root folder</strong> — sub-folder tidak dicari.</li>
          <li><code>build:</code> didukung: image di-build in-place dari konteks di folder ini.</li>
          <li>Rames menulis berkas override ke <span class="mono">&lt;folder&gt;/.rames/</span>; berkas compose milik Anda tidak ditimpa.</li>
          <li>Project compose memakai <strong>nama app</strong> di atas, jadi container lama dengan nama project lain tidak dipakai ulang.</li>
          <li>Folder project <strong>tidak dihapus</strong> saat app dihapus dari Rames (hanya record &amp; konfigurasi Rames yang dilepas).</li>
        </ul>
      </div>

      <div class="d-flex gap-2">
        <button type="submit" class="btn btn-primary">Daftarkan Folder</button>
        <a class="btn btn-outline-secondary" href="/apps">Batal</a>
      </div>
    </form>
  </div>
</div>

<?php else: ?>
<div class="card form-card">
  <div class="card-body p-4">
    <p class="text-muted small">Sistem akan clone repo, memeriksa <code>docker-compose.yml</code>, mendeteksi port, lalu menampilkan konfirmasi sebelum deploy.</p>

    <?php if ($previewError): ?>
    <div class="alert alert-warning" role="alert">
      <strong>Analisis repo gagal:</strong> <?= e($previewError) ?>
    </div>
    <?php endif; ?>

    <?php if ($sshPubkey): ?>
    <div class="alert alert-warning" role="alert">
      <div class="fw-semibold mb-1">Tambahkan SSH deploy key ini ke repo Anda, lalu klik <em>Analisis Repo</em> lagi.</div>
      <div class="small mb-2">GitHub: <em>Settings → Deploy keys → Add deploy key</em> (read-only cukup). GitLab: <em>Settings → Repository → Deploy keys</em>. Kunci akan dipakai ulang otomatis.</div>
      <textarea id="ssh-pubkey-form" class="form-control mono form-control-sm" rows="3" readonly><?= e($sshPubkey) ?></textarea>
      <button type="button" class="btn btn-outline-secondary btn-sm mt-2" onclick="copyFormKey()">Salin public key</button>
    </div>
    <?php endif; ?>

    <form method="post" action="/apps/create">
      <?= csrf_field() ?>
      <?php if ($wizardShowServerSelect): ?>
      <div class="mb-3">
        <label class="form-label" for="git-server-id">Server tujuan</label>
        <select class="form-select" name="server_id" id="git-server-id" style="max-width:420px;">
          <?php foreach ($wizardServerOptions as $wizardServerOption): ?>
          <option value="<?= e($wizardServerOption['id']) ?>"<?= $wizardServerOption['id'] === $wizardSelectedServerId ? ' selected' : '' ?><?= $wizardServerOption['enabled'] ? '' : ' disabled' ?>><?= e($wizardServerOption['label']) ?></option>
          <?php endforeach; ?>
        </select>
        <div class="form-text">
          App dibangun &amp; dijalankan di server ini — <strong>lokal</strong> = dashboard ini,
          <strong>agent</strong> = server terdaftar (repo di-clone di server itu). Server app tidak bisa dipindah setelah app dibuat.
        </div>
        <?php foreach ($wizardServerOptions as $wizardServerOption): ?>
        <?php if (!$wizardServerOption['note']) { continue; } ?>
        <div class="form-text">
          Server <strong><?= e($wizardServerOption['name']) ?></strong>
          <?php if (!$wizardServerOption['enabled']): ?><span class="badge badge-stopped">nonaktif</span><?php endif; ?>
          <?php if ($wizardServerOption['status'] !== 'online'): ?><span class="badge <?= e($wizardServerOption['badge']) ?>"><?= e($wizardServerOption['status']) ?></span><?php endif; ?>
          <?php if (!$wizardServerOption['enabled']): ?>— aktifkan dulu di halaman Servers.<?php endif; ?>
          <?php if ($wizardServerOption['status'] !== 'online'): ?>Agent belum online — jalankan Test connection di halaman Servers sebelum memilihnya.<?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <div class="mb-3">
        <label class="form-label">Server tujuan</label>
        <p class="form-text mb-0">
          App akan dibuat di server <strong><?= e($wizardSelectedServer['name']) ?></strong><?php if (!$wizardSelectedServer['local']): ?> <span class="badge <?= e($wizardSelectedServer['badge']) ?>"><?= e($wizardSelectedServer['status']) ?></span><?php endif; ?>.
        </p>
      </div>
      <?php endif; ?>
      <div class="mb-3">
        <label class="form-label" for="name">Nama app (slug)</label>
        <input type="text" class="form-control" id="name" name="name" placeholder="myapp" value="<?= e($formName) ?>" required>
        <div class="form-text">Hanya huruf kecil a-z, angka, dan strip (-). Dipakai sebagai nama direktori &amp; subdomain default.</div>
      </div>

      <div class="mb-3">
        <label class="form-label" for="subdomain">Subdomain <span class="text-muted small">(opsional)</span></label>
        <input type="text" class="form-control mono" id="subdomain" name="subdomain" value="<?= e($formSubdomain) ?>"
               placeholder="myapp-7k2x9p" pattern="[a-z0-9](?:[a-z0-9-]*[a-z0-9])?" maxlength="63" autocomplete="off"
               title="Huruf kecil a-z, angka, dan strip (-) saja; tidak boleh diawali/diakhiri strip; maksimal 63 karakter."
               style="max-width:360px;">
        <div class="form-text">
          Kosongkan = pakai nama app. Huruf kecil a-z, angka, dan strip (-) saja; harus unik antar app.
          Dipakai untuk vhost Nginx &amp; sertifikat SSL (<span class="mono">{subdomain}.<?= e((string) config('deploy.app_domain')) ?></span>).
          Terisi otomatis saat Anda mengetik nama app — boleh diubah.
        </div>
      </div>

      <div class="mb-3">
        <label class="form-label" for="repo_url">URL repo Git</label>
        <input type="text" class="form-control" id="repo_url" name="repo_url" placeholder="https://github.com/user/myapp.git" value="<?= e($formRepoUrl) ?>" required>
        <div class="form-text">Repo publik: <code>https://...</code>. Repo private via SSH deploy key: <code>git@github.com:user/repo.git</code> atau <code>ssh://git@host/user/repo.git</code>.</div>
      </div>

      <div class="mb-3">
        <label class="form-label">Akses repo</label>
        <div class="form-check">
          <input class="form-check-input" type="radio" name="auth_method" id="auth-none" value="none" <?= $authMethod === 'none' ? 'checked' : '' ?>>
          <label class="form-check-label" for="auth-none">Publik — clone anonim</label>
        </div>
        <div class="form-check">
          <input class="form-check-input" type="radio" name="auth_method" id="auth-ssh" value="ssh" <?= $authMethod === 'ssh' ? 'checked' : '' ?>>
          <label class="form-check-label" for="auth-ssh">Private — SSH deploy key</label>
        </div>
        <div class="form-text">Repo private akan dibekali <strong>deploy key</strong> (pasangan kunci SSH yang dibuat sistem). Public key-nya ditampilkan di sini / halaman konfirmasi untuk ditambahkan ke repo (<em>Settings → Deploy keys</em>).</div>
      </div>

      <div class="mb-3">
        <label class="form-label" for="branch">Branch</label>
        <input type="text" class="form-control" id="branch" name="branch" value="<?= e($formBranch) ?>" required>
      </div>

      <div class="d-flex gap-2">
        <button type="submit" class="btn btn-primary">Analisis Repo</button>
        <a class="btn btn-outline-secondary" href="/apps">Batal</a>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<?php if ($mode === 'folder'): ?>
<!-- Pemilih folder project: daftar direktori dari GET /api/local-projects (dibatasi
     allowlist server). Logika di /js/local-folder.js; semua teks dari server
     dirender lewat textContent/createTextNode (anti-XSS), ikon via ramesIconNode(). -->
<div class="modal fade" id="folder-picker-modal" tabindex="-1" aria-labelledby="folder-picker-title" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h2 class="modal-title h5 mb-0" id="folder-picker-title"><?= svg_icon('folder') ?> Pilih folder project</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
      </div>
      <div class="modal-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
          <button type="button" class="btn btn-outline-secondary btn-sm" id="folder-picker-up"
                  title="Naik ke folder induk" aria-label="Naik ke folder induk" disabled><?= svg_icon('arrow-up') ?> Naik</button>
          <nav aria-label="Lokasi folder" class="flex-grow-1" style="min-width:0;">
            <ol class="breadcrumb mb-0 small flex-nowrap" id="folder-picker-breadcrumb" style="overflow-x:auto;"></ol>
          </nav>
          <button type="button" class="btn btn-outline-secondary btn-sm" id="folder-picker-refresh"
                  title="Muat ulang daftar folder" aria-label="Muat ulang daftar folder"><?= svg_icon('refresh') ?> Muat ulang</button>
        </div>
        <div class="d-flex flex-wrap gap-2 mb-2" id="folder-picker-roots"></div>
        <div id="folder-picker-alert" class="alert alert-danger py-2 small d-none" role="alert"></div>
        <ul class="list-group list-group-flush" id="folder-picker-entries" aria-label="Daftar sub-folder" tabindex="-1"></ul>
        <p class="text-muted small mb-0 mt-2" id="folder-picker-status" role="status" aria-live="polite"></p>
      </div>
      <div class="modal-footer">
        <span class="me-auto small text-muted mono text-break" id="folder-picker-current"></span>
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
        <button type="button" class="btn btn-primary" id="folder-picker-choose" disabled>Pilih folder ini</button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
function copyFormKey() {
  var t = document.getElementById('ssh-pubkey-form');
  if (!t) return;
  t.select();
  t.setSelectionRange(0, 99999);
  try { navigator.clipboard.writeText(t.value); } catch (e) {}
  try { document.execCommand('copy'); } catch (e) {}
}

// Isi otomatis field subdomain dari nama app: `{nama}-{6 karakter acak}`.
// - hanya saat user mengetik nama (tidak ada prefill saat halaman dimuat) →
//   nilai dari server / nama yang dipertahankan setelah validasi gagal aman;
// - flag "dirty" per-form: begitu user menyentuh field subdomain, isian
//   otomatis berhenti sampai halaman dimuat ulang.
// Hasil selalu lolos `pattern` (batas server `app_subdomain_valid()`):
// `[a-z0-9](?:[a-z0-9-]*[a-z0-9])?`, maksimal 63 karakter.
(function () {
  var MAX_LENGTH = 63;
  var SUFFIX_LENGTH = 6;

  function randomSuffix() {
    var s = Math.random().toString(36).slice(2, 8);
    while (s.length < SUFFIX_LENGTH) { s += Math.floor(Math.random() * 36).toString(36); }
    return s.slice(0, SUFFIX_LENGTH);
  }

  function slugify(value) {
    return String(value || '').trim().toLowerCase().replace(/[^a-z0-9-]+/g, '-').replace(/^-+|-+$/g, '');
  }

  // `{nama}-{rand6}`: bagian acak tidak pernah dipotong — nama yang dipangkas
  // lebih dulu (sisakan ruang '-' + 6 karakter) lalu strip ekor dibuang.
  function buildSubdomain(nameValue) {
    var base = slugify(nameValue);
    if (base === '') return '';
    var suffix = randomSuffix();
    base = base.slice(0, MAX_LENGTH - 1 - suffix.length).replace(/-+$/g, '');
    return base === '' ? suffix : base + '-' + suffix;
  }

  function wire(nameId, subdomainId) {
    var name = document.getElementById(nameId);
    var sub = document.getElementById(subdomainId);
    if (!name || !sub) return;
    var dirty = sub.value !== '';
    name.addEventListener('input', function () {
      if (dirty) return;
      sub.value = buildSubdomain(name.value);
    });
    sub.addEventListener('input', function () { dirty = true; });
  }

  wire('name', 'subdomain');
  wire('compose-name', 'compose-subdomain');
  wire('folder-name', 'folder-subdomain');
})();
</script>

<?php if ($mode === 'folder'): ?>
<script src="/js/local-folder.js?v=1"></script>
<?php endif; ?>

<?php include app_path() . '/view/partials/footer.php'; ?>
