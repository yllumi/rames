<?php
/**
 * Halaman `/domains` — dua tab tanpa JS:
 *  - **Semua Domain** (`?tab=all`): tabel gabungan domain app + domain parkir
 *    berikut status & aksi SSL per baris (satu-satunya tabel ber-`data-ssl-row`);
 *  - **Domain Parkir** (`?tab=parking`, admin saja): CRUD entri parkir.
 *
 * Kontrak payload dari `DomainController::index()` (jangan diubah dari view):
 *   $rows         — baris terdekorasi: kind(app|parked), id, domain, app_id,
 *                   app_name, source, role(serve|redirect|parkir), is_custom,
 *                   mode, ssl_status, ssl_message, ssl_expires_at, ssl_error,
 *                   ssl_error_summary (ringkasan pendek untuk kolom Aksi),
 *                   can_ssl, form_url, ajax_url (tanpa objek app); baris
 *                   parkir juga membawa `server_id`, `server_label`, dan
 *                   `can_write` (false = entri legacy read-only);
 *   $domains      — entri parkir untuk tab CRUD (`[]` untuk non-admin);
 *   $isAdmin      — bool;
 *   $tab          — `all`|`parking` (non-admin selalu `all`);
 *   $active       — `'domains'`;
 *   $maxHtmlBytes — batas isi HTML domain parkir (byte);
 *   $appDomain    — domain dasar dashboard (petunjuk, boleh kosong);
 *   $errors       — array pesan galat siap tampil;
 *   $sslSupported — bool (ada domain publik ⇒ Let's Encrypt bisa dipakai);
 *   $filter       — kata kunci filter efektif (trim + lowercase, boleh kosong);
 *   $filterActive — bool (filter `?domain=` sedang aktif);
 *   $servers      — daftar server **agent** untuk target domain parkir
 *                   (proyeksi aman: id/nama/domain/status/capabilities);
 *   $hasAgent     — bool (ada server agent ⇒ registrasi domain parkir mungkin).
 *
 * View hanya merender. Menyembunyikan tab/aksi bukan pengamanan: controller
 * tetap menyaring baris app (`AppAccess::visible()`), membuang baris parkir
 * untuk non-admin, dan menolak aksi tanpa hak (404).
 *
 * Tabel "Semua Domain" memakai `public/js/ssl.js` (`data-ssl-*`) untuk
 * memperbarui status tanpa reload. Tab "Domain Parkir" sengaja **tanpa**
 * `data-ssl-row` agar tidak ikut dipetakan polling (kunci barisnya berbeda).
 */
$pageTitle = 'Domains';
$active = 'domains';

// Normalisasi defensif: render harus tetap utuh bila payload tidak lengkap.
$__text = static function (mixed $value): string {
    if (is_string($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }
    if (is_bool($value)) {
        return $value ? '1' : '';
    }

    return '';
};
$__date = static function (mixed $value) use ($__text): string {
    $raw = trim($__text($value));
    if ($raw === '') {
        return '-';
    }
    $ts = strtotime($raw);

    return $ts === false ? $raw : date('Y-m-d H:i', $ts);
};

$rows = is_array($rows ?? null) ? array_values(array_filter($rows, 'is_array')) : [];
$domains = is_array($domains ?? null) ? array_values(array_filter($domains, 'is_array')) : [];
$isAdmin = !empty($isAdmin);
$errors = is_array($errors ?? null) ? array_values(array_filter($errors, 'is_scalar')) : [];
$appDomain = is_scalar($appDomain ?? null) ? trim((string) $appDomain) : '';
$sslSupported = !isset($sslSupported) || (bool) $sslSupported;
$maxHtmlBytes = is_numeric($maxHtmlBytes ?? null) ? (int) $maxHtmlBytes : 1048576;
if ($maxHtmlBytes <= 0) {
    $maxHtmlBytes = 1048576;
}
$maxHtmlLabel = $maxHtmlBytes === 1048576
    ? '1 MiB'
    : number_format($maxHtmlBytes / 1024, 1, ',', '.') . ' KiB';

// Filter domain (`?domain=`): nilai sudah efektif dari controller; view hanya
// merender & membawa nilainya pada tautan tab. Kosong = tidak aktif.
$filter = is_scalar($filter ?? null) ? trim((string) $filter) : '';
$filterActive = isset($filterActive) ? (bool) $filterActive : $filter !== '';
$filterSuffix = $filter !== '' ? '&' . rawurlencode('domain') . '=' . rawurlencode($filter) : '';

// Server **agent** (target domain parkir, fase 5c). Peta id → nama untuk kolom
// "Target"; server lokal tidak pernah menjadi target (entri `local` = legacy).
$servers = is_array($servers ?? null) ? array_values(array_filter($servers, 'is_array')) : [];
$hasAgent = isset($hasAgent) ? (bool) $hasAgent : $servers !== [];
$serverLabels = [];
foreach ($servers as $__serverOption) {
    $__serverId = $__text($__serverOption['id'] ?? '');
    if ($__serverId === '') {
        continue;
    }
    $__serverName = $__text($__serverOption['name'] ?? '');
    $serverLabels[$__serverId] = $__serverName !== '' ? $__serverName : $__serverId;
}

// Tab aktif: non-admin tidak pernah mendapat tab parkir (payload pun kosong).
$tab = is_scalar($tab ?? null) ? (string) $tab : 'all';
if (!$isAdmin || $tab !== 'parking') {
    $tab = 'all';
}

// Peta status → kelas badge dibaca JS dari `data-ssl-badge-map` (satu sumber,
// tidak diduplikasi di JS). `expired` disertakan agar payload lama tetap aman.
$sslBadges = [
    'active' => 'badge-running',
    'pending' => 'badge-deploying',
    'failed' => 'badge-error',
    'expired' => 'badge-error',
    'disabled' => 'badge-stopped',
];
$sslBadgeMapJson = json_encode($sslBadges);
if (!is_string($sslBadgeMapJson) || $sslBadgeMapJson === '') {
    $sslBadgeMapJson = '{}';
}

$roleLabels = ['serve' => 'Serve', 'redirect' => 'Redirect', 'parkir' => 'Parkir'];
$roleBadges = [
    'serve' => 'badge-running',
    'redirect' => 'badge-deploying',
    'parkir' => 'badge-stopped',
];

// Polling hanya dimulai otomatis bila sudah ada baris `pending` sejak render.
$anyPending = false;
foreach ($rows as $__pendingRow) {
    if ((string) ($__pendingRow['ssl_status'] ?? '') === 'pending') {
        $anyPending = true;
        break;
    }
}

$breadcrumbs = [
    ['label' => 'Apps', 'href' => '/apps'],
    ['label' => 'Domains', 'href' => null],
];
?>
<?php include app_path() . '/view/partials/header.php'; ?>

<div class="page-head mb-4">
  <h1 class="h3 mb-1">Domains</h1>
  <p class="text-muted mb-0">
    Domain app (subdomain/custom) dan domain parkir dalam satu tabel, lengkap dengan status SSL.
  </p>
</div>

<nav aria-label="Bagian domain">
  <ul class="nav nav-tabs mb-3">
    <li class="nav-item">
      <a class="nav-link <?= $tab === 'all' ? 'active' : '' ?>" href="/domains?tab=all<?= e($filterSuffix) ?>"<?= $tab === 'all' ? ' aria-current="page"' : '' ?>>Semua Domain</a>
    </li>
    <?php if ($isAdmin): ?>
      <li class="nav-item">
        <a class="nav-link <?= $tab === 'parking' ? 'active' : '' ?>" href="/domains?tab=parking<?= e($filterSuffix) ?>"<?= $tab === 'parking' ? ' aria-current="page"' : '' ?>>Domain Parkir</a>
      </li>
    <?php endif; ?>
  </ul>
</nav>

<?php // Filter berbasis query string (bukan JS state) — URL tetap bisa dibagikan,
      // dan `tab` dibawa sebagai hidden input agar "Terapkan" tidak berpindah tab. ?>
<form class="card mb-3" method="get" action="/domains" aria-label="Filter daftar domain">
  <div class="card-body py-3">
    <input type="hidden" name="tab" value="<?= e($tab) ?>">
    <div class="row g-2 g-md-3 align-items-end">
      <div class="col-12 col-md-6 col-xl-4">
        <label class="form-label small fw-semibold mb-1" for="domain-filter">Domain</label>
        <input class="form-control form-control-sm" type="search" id="domain-filter" name="domain"
               value="<?= e($filter) ?>" placeholder="mis. example.org" autocomplete="off">
      </div>
      <div class="col-12 col-xl-auto d-flex flex-wrap align-items-center gap-2">
        <button class="btn btn-primary btn-sm" type="submit">Terapkan</button>
        <?php if ($filterActive): ?>
          <a class="btn btn-outline-secondary btn-sm" href="/domains?tab=<?= e($tab) ?>">Reset</a>
        <?php endif; ?>
      </div>
    </div>
  </div>
</form>

<?php if ($errors !== []): ?>
<div class="alert alert-danger" role="alert">
  <strong>Ada masalah pada domain parkir:</strong>
  <ul class="mb-0 small">
    <?php foreach ($errors as $__error): ?>
      <li><?= e((string) $__error) ?></li>
    <?php endforeach; ?>
  </ul>
</div>
<?php endif; ?>

<?php if ($tab === 'all'): ?>
<section aria-labelledby="domains-all-heading">
  <h2 id="domains-all-heading" class="visually-hidden">Semua Domain</h2>

  <p class="text-muted small">
    SSL diterbitkan <strong>otomatis per domain</strong> (Let's Encrypt) untuk domain app maupun
    domain parkir. Klik <strong>Aktifkan SSL</strong> pada baris yang belum aktif; status
    <strong>proses ...</strong> akan diperbarui otomatis tanpa memuat ulang halaman.
    Prasyarat: record <strong>DNS A/AAAA</strong> domain sudah mengarah ke server ini.
  </p>

  <?php if (!$sslSupported): ?>
    <div class="alert alert-warning" role="alert">
      <strong>SSL dinonaktifkan.</strong> APP_DOMAIN
      (<span class="mono"><?= e($appDomain !== '' ? $appDomain : 'tidak diset') ?></span>) bukan domain publik,
      sehingga Let's Encrypt tidak bisa menerbitkan sertifikat. Set <code>APP_DOMAIN</code> ke domain publik
      (mis. <code>example.com</code>) untuk mengaktifkan fitur ini.
    </div>
  <?php endif; ?>

  <?php if ($filterActive && $rows !== []): ?>
    <p class="text-muted small mb-2">
      Menampilkan <?= count($rows) ?> domain yang cocok dengan filter
      <span class="mono"><?= e($filter) ?></span>.
    </p>
  <?php endif; ?>

  <div class="card">
    <?php if ($rows === []): ?>
      <div class="card-body">
        <?php if ($filterActive): ?>
          <p class="mb-1 fw-semibold">Tidak ada domain yang cocok dengan filter.</p>
          <p class="text-muted small mb-0">
            Filter <span class="mono"><?= e($filter) ?></span> tidak menemukan domain app maupun parkir.
            Longgarkan kata kunci atau <a href="/domains?tab=<?= e($tab) ?>">reset filter</a>.
          </p>
        <?php else: ?>
          <p class="mb-1 fw-semibold">Belum ada domain.</p>
          <p class="text-muted small mb-0">
            Deploy app dengan port terpublish agar subdomain/custom domain tampil di sini<?php if ($isAdmin): ?>,
            atau tambahkan <a href="/domains?tab=parking">domain parkir</a><?php endif; ?>.
          </p>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <?php /* Peta status → kelas badge dibaca JS (satu sumber, tanpa duplikasi di JS). */ ?>
        <table class="table table-hover align-middle mb-0"
               data-ssl-badge-map="<?= e($sslBadgeMapJson) ?>"
               data-ssl-supported="<?= $sslSupported ? '1' : '0' ?>"
               data-ssl-status-url="/api/domains/status"<?= $anyPending ? ' data-ssl-autostart="1"' : '' ?>>
          <caption class="visually-hidden">Semua domain app dan parkir beserta status SSL dan aksinya</caption>
          <thead>
            <tr>
              <th scope="col">Domain</th>
              <th scope="col">Sumber</th>
              <th scope="col">Peran</th>
              <th scope="col">Status SSL</th>
              <th scope="col">Kedaluwarsa</th>
              <th scope="col" class="text-end">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $__row): ?>
              <?php
                $__kind = strtolower(trim($__text($__row['kind'] ?? 'app')));
                if ($__kind !== 'parked') {
                    $__kind = 'app';
                }
                $__id = $__text($__row['id'] ?? '');
                $__appId = $__text($__row['app_id'] ?? '');
                $__domain = $__text($__row['domain'] ?? '');
                $__defaultRole = $__kind === 'parked' ? 'parkir' : 'serve';
                $__role = strtolower(trim($__text($__row['role'] ?? $__defaultRole)));
                if (!isset($roleLabels[$__role])) {
                    $__role = $__defaultRole;
                }
                // Kunci baris polling **unik per domain**: alias melayani app
                // langsung sehingga berbagi `role='serve'` dengan domain utama —
                // tanpa `domain` di kunci, dua baris app yang sama saling menimpa
                // (lihat `public/js/ssl.js`).
                $__key = $__kind . ':' . $__id . ':' . $__role . ':' . $__domain;
                $__source = $__text($__row['source'] ?? '');
                $__isAlias = !empty($__row['is_alias']);
                $__isCustom = !empty($__row['is_custom']);
                $__st = strtolower(trim($__text($__row['ssl_status'] ?? 'disabled')));
                if ($__st === '') {
                    $__st = 'disabled';
                }
                // Posisi antrean SSL (opsional, hanya saat `pending`). Field BEKU
                // dari controller: `ssl_queue_position` (1-based) & `ssl_queue_size`
                // (queued+running). Tanpa keduanya, catatan tetap `proses ...`.
                $__queuePosition = (int) ($__row['ssl_queue_position'] ?? 0);
                $__queueSize = (int) ($__row['ssl_queue_size'] ?? 0);
                $__pendingNote = $__st === 'pending' && $__queuePosition > 0 && $__queueSize > 0
                    ? 'antrean #' . $__queuePosition . ' dari ' . $__queueSize
                    : 'proses ...';
                $__message = trim($__text($__row['ssl_message'] ?? ''));
                $__error = trim($__text($__row['ssl_error'] ?? ''));
                // Kolom Aksi hanya memuat ringkasan; teks utuh dibuka lewat modal Log.
                // Bila controller tidak mengirim ringkasan (baris tak terdekorasi),
                // JANGAN menumpahkan teks utuh ke tabel — arahkan ke Log.
                $__errorSummary = trim($__text($__row['ssl_error_summary'] ?? ''));
                if ($__errorSummary === '') {
                    $__errorSummary = $__error !== '' ? 'SSL gagal — lihat Log' : '';
                }
                $__expires = trim($__text($__row['ssl_expires_at'] ?? ''));
                $__canSsl = !empty($__row['can_ssl']);
                // Alasan aksi tulis nonaktif (mis. entri parkir legacy `local`).
                $__policyNote = trim($__text($__row['policy_note'] ?? ''));
                $__formUrl = $__text($__row['form_url'] ?? '');
                $__ajaxUrl = $__text($__row['ajax_url'] ?? '');
                $__noteState = $__st === 'pending' || $__st === 'active';
                // Form dirender sebagai fallback tanpa JS; JS mencegat `submit`.
                // Visibilitas awal mengikuti state mesin JS (`can_ssl` + dukungan SSL).
                $__formVisible = $__canSsl && $sslSupported && !$__noteState
                    && $__formUrl !== '' && $__ajaxUrl !== '';
                $__dashVisible = $__canSsl && !$sslSupported && !$__noteState;
                $__noHakVisible = !$__canSsl && !$__noteState && $__policyNote === '';
                $__errorVisible = $__canSsl && $sslSupported && $__st === 'failed' && $__error !== '';
              ?>
              <tr data-ssl-row
                  data-domain-key="<?= e($__key) ?>"
                  data-app-id="<?= e($__appId) ?>"
                  data-domain="<?= e($__domain) ?>"
                  data-ssl-status="<?= e($__st) ?>"
                  data-ssl-can="<?= $__canSsl ? '1' : '0' ?>">
                <td>
                  <span class="mono text-break"><?= e($__domain !== '' ? $__domain : '-') ?></span>
                  <?php if ($__isAlias): ?><span class="text-muted small">(domain tambahan)</span><?php elseif ($__isCustom): ?><span class="text-muted small">(custom)</span><?php endif; ?>
                </td>
                <td class="small">
                  <?php if ($__kind === 'app' && $__appId !== ''): ?>
                    <a href="/apps/<?= e(rawurlencode($__appId)) ?>"><?= e($__source !== '' ? $__source : 'App') ?></a>
                  <?php else: ?>
                    <span class="text-muted"><?= e($__source !== '' ? $__source : ($__kind === 'parked' ? 'Domain parkir' : '-')) ?></span>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="badge <?= e($roleBadges[$__role] ?? 'badge-stopped') ?>"><?= e($roleLabels[$__role]) ?></span>
                </td>
                <td>
                  <span class="badge <?= e($sslBadges[$__st] ?? 'badge-stopped') ?>" data-ssl-badge><?= e($__st) ?></span>
                  <div class="text-muted small<?= $__message !== '' ? '' : ' d-none' ?>" data-ssl-message><?= e($__message) ?></div>
                </td>
                <td class="small text-nowrap">
                  <span data-ssl-expires<?= $__expires === '' ? ' class="text-muted"' : '' ?>><?= $__expires === '' ? '-' : e($__expires) ?></span>
                </td>
                <td class="text-end text-nowrap">
                  <?php /* Catatan & penanda non-form — default tersembunyi, JS yang menampilkan. */ ?>
                  <?php if ($__policyNote !== ''): ?>
                    <span class="text-muted small d-block mb-1" data-policy-note><?= e($__policyNote) ?></span>
                  <?php endif; ?>
                  <span class="text-muted small<?= $__noHakVisible ? '' : ' d-none' ?>" data-ssl-nohak="ability">tanpa hak</span>
                  <span class="text-muted small<?= $__dashVisible ? '' : ' d-none' ?>" data-ssl-nohak="unsupported">&mdash;</span>
                  <span class="text-muted small<?= $__st === 'pending' ? '' : ' d-none' ?>" data-ssl-note="pending"><?= e($__pendingNote) ?></span>
                  <span class="text-muted small<?= $__st === 'active' ? '' : ' d-none' ?>" data-ssl-note="active">aktif</span>
                  <?php if ($__canSsl && $__formUrl !== '' && $__ajaxUrl !== ''): ?>
                    <?php /* Fallback tanpa JS: form POST biasa; JS memakai `data-ssl-url`. */ ?>
                    <form method="post" action="<?= e($__formUrl) ?>" class="d-inline<?= $__formVisible ? '' : ' d-none' ?>"
                          data-ssl-form data-ssl-url="<?= e($__ajaxUrl) ?>">
                      <?= csrf_field() ?>
                      <input type="hidden" name="domain" value="<?= e($__domain) ?>">
                      <button type="submit" class="btn btn-<?= $__st === 'failed' ? 'outline-danger' : 'primary' ?> btn-sm" data-ssl-submit><?= $__st === 'failed' ? svg_icon('refresh') . ' Retry SSL' : 'Aktifkan SSL' ?></button>
                    </form>
                  <?php endif; ?>
                  <?php if ($__canSsl && $sslSupported): ?>
                    <?php /* Ringkasan pendek (satu baris) + tombol Log ⇒ modal berisi teks
                             utuh certbot. Teks utuh disimpan tersembunyi agar JS tidak
                             perlu menebak dari mana membacanya. */ ?>
                    <div class="text-danger small mt-1<?= $__errorVisible ? '' : ' d-none' ?>" data-ssl-error><?= e($__errorSummary) ?></div>
                    <button type="button" class="btn btn-link btn-sm p-0 mt-1<?= $__errorVisible ? '' : ' d-none' ?>"
                            data-ssl-error-log title="Tampilkan detail galat SSL">Log</button>
                    <div class="d-none" data-ssl-error-full><?= e($__error) ?></div>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <?php /* Status baris disegarkan lewat polling JSON `/api/domains/status`. */ ?>
  <?php if ($rows !== []): ?>
    <!-- Modal detail galat SSL (dibuka tombol "Log" di kolom Aksi). Isi diisi
         via textContent oleh ssl.js — jangan pernah innerHTML untuk pesan. -->
    <div class="modal fade" id="ssl-error-modal" tabindex="-1" aria-labelledby="ssl-error-modal-label" aria-hidden="true"
         data-ssl-error-modal>
      <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
          <div class="modal-header">
            <h2 class="modal-title fs-6" id="ssl-error-modal-label">
              Detail galat SSL — <span class="mono" data-ssl-error-modal-domain>—</span>
            </h2>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
          </div>
          <div class="modal-body">
            <pre class="mb-0 small" data-ssl-error-modal-text style="white-space:pre-wrap; word-break:break-word;"></pre>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Tutup</button>
          </div>
        </div>
      </div>
    </div>
    <script src="/js/ssl.js?v=6"></script>
  <?php endif; ?>
</section>
<?php else: ?>
<section aria-labelledby="domains-parking-heading">
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
    <div>
      <h2 id="domains-parking-heading" class="h5 mb-1">Domain Parkir</h2>
      <p class="text-muted small mb-0">
        FQDN di luar app: halaman statis (maksimum <?= e($maxHtmlLabel) ?>) atau redirect 301/302,
        dilayani di <strong>server agent</strong> yang dipilih.
        Status &amp; aktivasi SSL dikelola di tab <a href="/domains?tab=all">Semua Domain</a>.
      </p>
    </div>
    <?php if ($hasAgent): ?>
      <a class="btn btn-primary" href="/domains/create">+ Tambah Domain</a>
    <?php else: ?>
      <a class="btn btn-primary disabled" href="/domains/create" aria-disabled="true" tabindex="-1">+ Tambah Domain</a>
    <?php endif; ?>
  </div>

  <?php if (!$hasAgent): ?>
    <div class="alert alert-warning" role="alert">
      <strong>Belum ada server agent.</strong>
      Domain parkir dijalankan di server agent (dashboard hanya control plane), jadi registrasi baru
      belum bisa dilakukan. Tambahkan server agent di <a href="/servers">halaman Servers</a> lalu jalankan
      <em>Test connection</em> lebih dulu.
    </div>
  <?php endif; ?>

  <?php if ($appDomain !== ''): ?>
    <p class="small text-muted">
      Contoh penamaan: <span class="mono">parkir.<?= e($appDomain) ?></span> &mdash; tetap arahkan
      DNS-nya ke server ini, bukan ke subdomain app.
    </p>
  <?php endif; ?>

  <div class="card">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
      <h3 class="h6 mb-0">Daftar Domain Parkir</h3>
      <span class="text-muted small"><?= count($domains) ?> domain<?= $filterActive ? ' (difilter)' : '' ?></span>
    </div>

    <?php if ($domains === [] && $filterActive): ?>
      <div class="card-body">
        <p class="mb-1 fw-semibold">Tidak ada domain parkir yang cocok dengan filter.</p>
        <p class="text-muted small mb-0">
          Filter <span class="mono"><?= e($filter) ?></span> tidak menemukan domain parkir.
          <a href="/domains?tab=parking">Reset filter</a> untuk melihat semua.
        </p>
      </div>
    <?php elseif ($domains === []): ?>
      <div class="card-body">
        <p class="mb-1 fw-semibold">Belum ada domain parkir.</p>
        <p class="text-muted small mb-3">
          Tambahkan FQDN yang sudah diarahkan ke server ini, lalu pilih mode <strong>HTML</strong> (halaman
          statis) atau <strong>Redirect</strong> (alihkan ke URL lain). Varian <span class="mono">www</span>
          dibuat sebagai entri terpisah.
        </p>
        <a class="btn btn-primary btn-sm" href="/domains/create">+ Tambah Domain</a>
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <caption class="visually-hidden">Daftar domain parkir beserta mode, tujuan, status SSL, dan aksinya</caption>
          <thead>
            <tr>
              <th scope="col">Domain</th>
              <th scope="col">Server</th>
              <th scope="col">Mode</th>
              <th scope="col">Tujuan</th>
              <th scope="col">Kode</th>
              <th scope="col">Diperbarui</th>
              <th scope="col">Status SSL</th>
              <th scope="col" class="text-end">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($domains as $__domain): ?>
              <?php
                $__id = $__text($__domain['id'] ?? '');
                $__name = $__text($__domain['domain'] ?? '');
                $__mode = strtolower(trim($__text($__domain['mode'] ?? '')));
                $__isRedirect = $__mode === 'redirect';
                $__target = $__text($__domain['redirect_to'] ?? '');
                $__code = $__text($__domain['redirect_code'] ?? '');
                $__updated = $__date($__domain['updated_at'] ?? ($__domain['created_at'] ?? ''));
                $__parkedSsl = strtolower(trim($__text($__domain['ssl_status'] ?? 'disabled')));
                if ($__parkedSsl === '') {
                    $__parkedSsl = 'disabled';
                }
                // Target server (fase 5c): entri `local`/kosong = legacy
                // read-only — semua aksi tulis dinonaktifkan di sini dan tetap
                // ditolak server (`ParkedTargetPolicy`).
                $__serverId = $__text($__domain['server_id'] ?? '');
                $__legacy = $__serverId === '' || $__serverId === \app\library\Storage\ServerStore::LOCAL_ID;
                $__serverName = $__legacy
                    ? 'lokal (legacy)'
                    : ($serverLabels[$__serverId] ?? $__serverId);
                // Konfirmasi hapus berbeda untuk legacy: vhost host dashboard
                // tidak ikut dihapus (dashboard tidak lagi menulis Nginx).
                $__deleteConfirm = $__legacy
                    ? 'Hapus entri domain parkir legacy ini? Record dihapus, vhost Nginx di host dashboard TIDAK '
                        . 'ikut dihapus (bersihkan manual bila perlu).'
                    : 'Hapus domain parkir ini? Berkas konten dan config Nginx-nya di server agent ikut dihapus.';
              ?>
              <tr data-domain-row>
                <td>
                  <span class="mono text-break"><?= e($__name !== '' ? $__name : '-') ?></span>
                </td>
                <td class="small">
                  <span class="text-break"><?= e($__serverName) ?></span>
                  <?php if ($__legacy): ?>
                    <span class="badge badge-stopped d-block mt-1">read-only</span>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="badge <?= $__isRedirect ? 'badge-deploying' : 'badge-running text-uppercase' ?>">
                    <?= $__isRedirect ? 'Redirect' : 'HTML' ?>
                  </span>
                </td>
                <td>
                  <?php if ($__isRedirect): ?>
                    <?php if ($__target !== ''): ?>
                      <span class="mono text-break small"><?= e($__target) ?></span>
                    <?php else: ?>
                      <span class="text-muted">-</span>
                    <?php endif; ?>
                  <?php else: ?>
                    <span class="text-muted">Halaman statis</span>
                  <?php endif; ?>
                </td>
                <td class="small">
                  <?php if ($__isRedirect): ?>
                    <span class="mono"><?= e($__code !== '' ? $__code : '-') ?></span>
                  <?php else: ?>
                    <span class="text-muted">-</span>
                  <?php endif; ?>
                </td>
                <td class="small text-muted text-nowrap"><?= e($__updated) ?></td>
                <td class="small">
                  <?php /* Teks saja — tanpa `data-ssl-*` agar tidak ikut polling tab Semua Domain. */ ?>
                  <span class="badge <?= e($sslBadges[$__parkedSsl] ?? 'badge-stopped') ?>"><?= e($__parkedSsl) ?></span>
                </td>
                <td class="text-end text-nowrap">
                  <?php if ($__id !== ''): ?>
                    <?php if ($__legacy): ?>
                      <?php /* Entri legacy: ubah mode/konten & SSL dilarang kebijakan.
                               Hapus record tetap boleh (vhost host lama dibersihkan manual). */ ?>
                      <span class="text-muted small d-block mb-1">aksi tulis nonaktif — pindahkan ke server agent</span>
                    <?php else: ?>
                      <a class="btn btn-outline-secondary btn-sm" href="/domains/<?= e(rawurlencode($__id)) ?>/edit">Edit</a>
                    <?php endif; ?>
                    <form method="post" action="/domains/<?= e(rawurlencode($__id)) ?>/delete" class="d-inline"
                          onsubmit="return confirm(<?= e(json_encode($__deleteConfirm, JSON_UNESCAPED_UNICODE) ?: "''") ?>);">
                      <?= csrf_field() ?>
                      <button type="submit" class="btn btn-outline-danger btn-sm"
                              aria-label="Hapus domain parkir <?= e($__name !== '' ? $__name : $__id) ?>">Hapus</button>
                    </form>
                  <?php else: ?>
                    <span class="text-muted small">-</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php include app_path() . '/view/partials/footer.php'; ?>
