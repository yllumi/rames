  <!-- ============ Tab: Domain & SSL ============ -->
  <div class="tab-pane fade" id="tab-domain" role="tabpanel" aria-labelledby="tab-domain-btn">
  <?php
  // App legacy lokal: semua aksi tulis domain/SSL (subdomain, custom domain,
  // domain tambahan, rute proxy, batas unggah, terbitkan SSL) berujung pada
  // penulisan vhost Nginx / apply ulang — server menolak lewat PlacementPolicy
  // (`assertWorkerMode()`). View hanya menyelaraskan tampilan: kontrol tulis
  // dinonaktifkan, status domain/SSL tetap dibaca apa adanya.
  // `$isLegacyLocal` dihitung detail-setup.php; fallback false untuk render mandiri.
  $isLegacyLocal = (bool) ($isLegacyLocal ?? false);
  $legacyWriteTitle = 'App legacy lokal: perubahan domain/SSL tidak tersedia — pindahkan app ke server agent';
  ?>
  <?php if ($isLegacyLocal): ?>
  <div class="alert alert-warning py-2 small" role="alert" id="domain-legacy-notice">
    <?= svg_icon('move') ?>
    <strong>App legacy lokal — domain &amp; SSL hanya dapat dilihat.</strong>
    Mengubah subdomain, custom domain, domain tambahan, rute proxy, batas unggah, atau menerbitkan SSL
    berarti menulis ulang vhost Nginx, jadi dinonaktifkan. <strong>Pindahkan app ke server agent</strong> untuk mengubahnya.
  </div>
  <?php endif; ?>
  <?php if ($hasHostPort): ?>
  <?php
  // Editor subdomain app. `apps.json.subdomain` menyimpan label; FQDN efektif
  // dirakit server (`app_subdomain_of()`). Semua validasi tetap di server —
  // view hanya merender + mengirim POST ke /apps/{id}/subdomain (ability `domain`).
  $subdomainLabel = (string) ($app['subdomain_label'] ?? '');
  $subdomainCustom = (bool) ($app['subdomain_custom'] ?? false);
  $subdomainNameFallback = app_subdomain((string) ($app['name'] ?? ''));
  // Field kosong = pakai nama app; jadi hanya diisi label saat app memang
  // memakai subdomain eksplisit (label efektif = nama app pada mode fallback).
  $subdomainInput = $subdomainCustom ? $subdomainLabel : '';
  ?>
    <section class="card mb-4">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Subdomain</h2>
        <?php if ($customDomain): ?>
        <span class="text-muted small">redirect ke custom domain <?= e($customDomain) ?></span>
        <?php endif; ?>
      </div>
      <div class="card-body">
        <dl class="app-info mb-3">
          <div class="app-info-item">
            <dt class="k">Subdomain aktif</dt>
            <dd class="v mb-0">
              <a id="subdomain-current-link" class="mono" href="http://<?= e($app['subdomain']) ?>" target="_blank" rel="noopener"><span id="subdomain-current"><?= e($app['subdomain']) ?></span></a>
              <span class="badge text-bg-secondary ms-1" id="subdomain-source"><?= $subdomainCustom && $subdomainLabel !== '' ? 'label: ' . e($subdomainLabel) : 'dari nama app' ?></span>
            </dd>
          </div>
        </dl>
        <?php if (!$canDomain): ?>
        <p class="text-muted small mb-0">Anda tidak punya hak mengubah domain app ini.</p>
        <?php else: ?>
        <form id="subdomain-form" method="post" action="/apps/<?= e($app['id']) ?>/subdomain" class="row g-2 align-items-center"<?= $isLegacyLocal ? ' onsubmit="return false;"' : '' ?>>
          <?= csrf_field() ?>
          <div class="col-12 col-md-auto flex-grow-1">
            <label class="visually-hidden" for="subdomain-label">Subdomain (label)</label>
            <input type="text" class="form-control form-control-sm mono" id="subdomain-label" name="subdomain"
                   value="<?= e($subdomainInput) ?>" pattern="[a-z0-9](?:[a-z0-9-]*[a-z0-9])?" maxlength="63"
                   autocomplete="off" spellcheck="false"
                   title="<?= $isLegacyLocal ? e($legacyWriteTitle) : 'Huruf kecil a-z, angka, dan strip (-) saja; tidak boleh diawali/diakhiri strip; maksimal 63 karakter; kosongkan = pakai nama app.' ?>"
                   placeholder="kosong = <?= e((string) ($app['name'] ?? '')) ?>" style="max-width:360px;"<?= $isLegacyLocal ? ' readonly aria-disabled="true"' : '' ?>>
          </div>
          <div class="col-12 col-md-auto">
            <button class="btn btn-primary btn-sm" id="subdomain-submit"<?= $isLegacyLocal ? ' disabled aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>>
              <span class="spinner-border spinner-border-sm d-none" id="subdomain-spinner" role="status" aria-hidden="true"></span>
              Ubah Subdomain
            </button>
          </div>
          <div class="col-12">
            <div class="form-text">
              Kosongkan = kembali memakai nama app (<span class="mono"><?= e($subdomainNameFallback) ?></span>).
              Huruf kecil a-z, angka, dan strip (-) saja; harus unik antar app.
              Dipakai untuk vhost Nginx &amp; sertifikat SSL (<span class="mono">{subdomain}.<?= e((string) config('deploy.app_domain')) ?></span>).
            </div>
          </div>
        </form>
        <?php if ($isLegacyLocal): ?>
          <p class="text-muted small mt-2 mb-0">Dinonaktifkan — app legacy lokal hanya bisa dilihat.</p>
        <?php endif; ?>
        <div id="subdomain-alert" class="alert d-none mt-3 mb-0 py-2 small" role="alert"></div>
        <p class="text-muted small mb-0 mt-2">
          Sertifikat SSL lama tidak lagi cocok untuk domain baru — terbitkan ulang di halaman <a href="/domains">Domains</a> bila app memakai HTTPS.
          <?php if (is_admin()): ?>Bila Nginx host belum mereload config baru, muat ulang di halaman <a href="/nginx">Nginx</a>.<?php endif; ?>
        </p>
        <?php endif; ?>
      </div>
    </section>
  <?php if ($canDomain && !$isLegacyLocal): ?>
  <script>
  // Ubah subdomain via AJAX (tanpa reload). Server menegakkan validasi; view
  // hanya menampilkan pesan hasil + memperbarui FQDN yang ditampilkan.
  (function () {
    var form = document.getElementById('subdomain-form');
    if (!form) return;
    var input = document.getElementById('subdomain-label');
    var btn = document.getElementById('subdomain-submit');
    var spinner = document.getElementById('subdomain-spinner');
    var alertBox = document.getElementById('subdomain-alert');
    var current = document.getElementById('subdomain-current');
    var currentLink = document.getElementById('subdomain-current-link');
    var source = document.getElementById('subdomain-source');
    var meta = document.querySelector('meta[name="csrf-token"]');
    var token = meta ? meta.getAttribute('content') : '';

    function show(kind, msg) {
      if (!alertBox) return;
      alertBox.className = 'alert alert-' + kind + ' mt-3 mb-0 py-2 small';
      alertBox.textContent = msg;
    }

    function busy(on) {
      if (btn) btn.disabled = on;
      if (spinner) spinner.classList.toggle('d-none', !on);
    }

    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (alertBox) alertBox.className = 'alert d-none mt-3 mb-0 py-2 small';
      busy(true);

      var body = new URLSearchParams();
      body.append('_token', token);
      body.append('subdomain', input ? input.value : '');

      fetch(form.action, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
        },
        body: body.toString()
      }).then(function (r) {
        return r.json().then(function (d) {
          return { ok: r.ok, status: r.status, data: d };
        }).catch(function () {
          return { ok: r.ok, status: r.status, data: null };
        });
      }).then(function (res) {
        var d = res.data;
        if (!d || typeof d !== 'object') {
          show('danger', 'Respons tidak valid dari server (HTTP ' + res.status + '). Muat ulang halaman lalu coba lagi.');
          return;
        }
        if (d.subdomain && current) current.textContent = d.subdomain;
        if (d.subdomain && currentLink) currentLink.href = 'http://' + d.subdomain;
        if (d.code === 419) {
          show('danger', 'Sesi kedaluwarsa — muat ulang halaman lalu coba lagi.');
          return;
        }
        if (d.code === 0) {
          if (source && input) {
            var label = input.value.trim();
            source.textContent = label === '' ? 'dari nama app' : 'label: ' + label;
          }
          show('success', d.message || 'Subdomain diperbarui.');
          return;
        }
        // gagal / rollback: tampilkan domain efektif yang masih berlaku
        show('danger', d.error || d.msg || 'Gagal mengubah subdomain.');
      }).catch(function () {
        show('danger', 'Gagal terhubung ke server. Periksa koneksi lalu coba lagi.');
      }).then(function () {
        busy(false);
      });
    });
  })();
  </script>
  <?php endif; ?>
  <?php endif; ?>

    <section class="card mb-4">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Custom Domain</h2>
    <?php if ($customDomain): ?>
      <a class="btn btn-outline-secondary btn-sm" href="/domains">Kelola SSL &rarr;</a>
    <?php endif; ?>
  </div>
  <div class="card-body">
  <?php
  // Target DNS custom domain. `$serverAddress` (IP publik server pemilik app)
  // dikirim controller dan boleh kosong bila alamatnya tak bisa dipastikan;
  // nilai mentah apa pun tetap di-escape saat dirender. Label server memakai
  // `$serverName` dari controller, fallback turunan `detail-setup.php`
  // (`lokal` untuk server lokal, id server untuk app remote).
  $domainServerAddress = trim((string) ($serverAddress ?? ''));
  $domainServerLabel = trim((string) ($serverName ?? ''));
  if ($domainServerLabel === '') {
      $domainServerLabel = trim((string) ($appServerName ?? ''));
  }
  if ($domainServerLabel === '') {
      $domainServerLabel = 'lokal';
  }
  // Jenis record DNS (`A` untuk IPv4/hostname, `AAAA` untuk IPv6) diturunkan
  // dari alamat di atas lewat helper `ServerAddress::recordType()`. Alamat
  // kosong = alamat belum pasti ⇒ teks generik `A/AAAA`. Helper bisa tak
  // tersedia saat partial dirender di luar autoload penuh (smoke test), jadi
  // `class_exists()` + fallback `A` menjaga partial tetap aman.
  $domainRecordType = 'A';
  if ($domainServerAddress !== '' && class_exists(\app\library\Deploy\ServerAddress::class)) {
      try {
          $domainRecordType = \app\library\Deploy\ServerAddress::recordType($domainServerAddress);
      } catch (\Throwable) {
          $domainRecordType = 'A';
      }
  }
  ?>
    <?php if ($customDomain): ?>
      <dl class="app-info mb-3">
        <div class="app-info-item">
          <dt class="k">Domain</dt>
          <dd class="v mb-0"><a href="<?= $customSslActive ? 'https' : 'http' ?>://<?= e($customDomain) ?>" target="_blank" rel="noopener"><?= e($customDomain) ?></a></dd>
        </div>
        <div class="app-info-item">
          <dt class="k">Status SSL</dt>
          <dd class="v mb-0">
            <span class="badge badge-<?= $customSslActive ? 'running' : ($customSslPending ? 'deploying' : ($customSslFailed ? 'error' : 'stopped')) ?>"><?= e($customSslStatus) ?></span>
            <?php if ($customSslExpiresAt): ?>
              <span class="text-muted small"> &middot; kedaluwarsa <?= e($customSslExpiresAt) ?></span>
            <?php endif; ?>
          </dd>
        </div>
        <div class="app-info-item">
          <dt class="k">Subdomain bawaan</dt>
          <dd class="v mb-0 small"><span class="text-muted">redirect ke custom domain</span></dd>
        </div>
      </dl>
      <?php if ($canDomain && !$customSslActive && !$isLegacyLocal): ?>
      <div class="alert alert-info py-2 small" role="alert">
        <?php if ($domainServerAddress !== ''): ?>
        Arahkan DNS <strong><?= e($domainRecordType) ?></strong> record <span class="mono"><?= e($customDomain) ?></span> ke <span class="mono"><?= e($domainServerAddress) ?></span> (server: <em><?= e($domainServerLabel) ?></em>) sebelum mengaktifkan SSL — Let's Encrypt memvalidasi domain pada IP itu.
        <?php else: ?>
        Arahkan DNS <strong>A/AAAA</strong> record <span class="mono"><?= e($customDomain) ?></span> ke IP publik server tempat app ini berjalan (server: <em><?= e($domainServerLabel) ?></em>) sebelum mengaktifkan SSL. Periksa alamat server di halaman <a href="/servers">Servers</a> (admin) bila tidak yakin.
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <?php if ($customSslError): ?>
        <div class="alert alert-danger py-2 small"><?= e($customSslError) ?></div>
      <?php endif; ?>
      <div class="d-flex flex-wrap gap-2 align-items-center">
        <?php if (!$canDomain): ?>
          <span class="text-muted small">Anda tidak punya hak mengubah domain app ini.</span>
        <?php else: ?>
        <?php if ($customSslActive): ?>
          <span class="text-muted small">SSL aktif</span>
        <?php elseif ($customSslPending): ?>
          <span class="text-muted small">proses penerbitan SSL ...</span>
        <?php elseif ($isLegacyLocal): ?>
          <?php if ($sslSupported && $canSsl): ?>
            <button type="button" class="btn btn-outline-secondary btn-sm" disabled aria-disabled="true"
                    title="<?= e($legacyWriteTitle) ?>"><?= $customSslFailed ? svg_icon('refresh') . ' Retry SSL' : 'Aktifkan SSL' ?></button>
          <?php else: ?>
            <span class="text-muted small">SSL tidak didukung untuk APP_DOMAIN saat ini</span>
          <?php endif; ?>
        <?php elseif ($sslSupported && $canSsl): ?>
          <form method="post" action="/ssl/<?= e($app['id']) ?>/enable" class="d-inline">
            <?= csrf_field() ?>
            <input type="hidden" name="domain" value="<?= e($customDomain) ?>">
            <button class="btn btn-<?= $customSslFailed ? 'outline-danger' : 'primary' ?> btn-sm">
              <?= $customSslFailed ? svg_icon('refresh') . ' Retry SSL' : 'Aktifkan SSL' ?>
            </button>
          </form>
        <?php else: ?>
          <span class="text-muted small">SSL tidak didukung untuk APP_DOMAIN saat ini</span>
        <?php endif; ?>
        <form method="post" action="/apps/<?= e($app['id']) ?>/domain/remove"
              <?php if ($isLegacyLocal): ?>onsubmit="return false;"<?php else: ?>onsubmit="return confirm('Hapus custom domain <?= e($customDomain) ?>? Sertifikat SSL-nya (bila ada) akan di-revoke.');"<?php endif; ?>>
          <?= csrf_field() ?><button class="btn btn-outline-danger btn-sm"<?= $isLegacyLocal ? ' disabled aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>><?= svg_icon('trash') ?> Hapus domain</button>
        </form>
        <?php endif; ?>
      </div>
    <?php elseif (!$hasHostPort): ?>
      <p class="text-muted small mb-0">
        App ini tidak mem-publish port host, sehingga tidak ada yang bisa di-proxy ke domain — subdomain &amp; SSL tidak berlaku.
        Tambahkan <span class="mono">ports:</span> pada compose app (tab Compose) lalu <strong>Deploy Ulang</strong> bila app perlu diakses lewat domain.
      </p>
    <?php elseif (!$canDomain): ?>
      <p class="text-muted small mb-0">Belum ada custom domain. Anda tidak punya hak mengubahnya.</p>
    <?php else: ?>
      <form method="post" action="/apps/<?= e($app['id']) ?>/domain/set" class="row g-2 align-items-center"<?= $isLegacyLocal ? ' onsubmit="return false;"' : '' ?>>
        <?= csrf_field() ?>
        <div class="col-auto flex-grow-1">
          <input type="text" name="domain" class="form-control form-control-sm mono" placeholder="mis. example.org" required<?= $isLegacyLocal ? ' readonly aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>>
        </div>
        <div class="col-auto">
          <button class="btn btn-primary btn-sm"<?= $isLegacyLocal ? ' disabled aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>>Set Custom Domain</button>
        </div>
      </form>
      <?php if ($isLegacyLocal): ?>
        <p class="text-muted small mt-2 mb-0">Dinonaktifkan — app legacy lokal hanya bisa dilihat.</p>
      <?php else: ?>
      <p class="text-muted small mb-0 mt-2">
        Setelah diset, subdomain bawaan akan redirect (301) ke custom domain.
        <?php if ($domainServerAddress !== ''): ?>
        Arahkan DNS <strong><?= e($domainRecordType) ?></strong> record domain tersebut ke <span class="mono"><?= e($domainServerAddress) ?></span> (server: <em><?= e($domainServerLabel) ?></em>), lalu aktifkan SSL-nya.
        <?php else: ?>
        Arahkan DNS <strong>A/AAAA</strong> record domain tersebut ke IP publik server tempat app ini berjalan, lalu aktifkan SSL-nya.
        <?php endif; ?>
      </p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</section>

    <section class="card mb-4" id="alias-domains-card">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Domain Tambahan</h2>
        <span class="text-muted small">alias &middot; melayani app langsung</span>
      </div>
      <div class="card-body">
        <?php
        // Domain tambahan (`apps.json.custom_domains[]`) — alias yang melayani
        // app **langsung** (tanpa redirect 301), kebalikan dari subdomain yang
        // dialihkan ke domain utama. Daftar sudah tersanitasi controller
        // (`AppDomains::aliases()`, kosong bila user tak ber-ability `domain`);
        // view hanya merender dan mengirim POST ke /apps/{id}/domains(+ /remove)
        // serta /ssl/{id}/enable (field `domain`). Validasi FQDN tetap di server.
        $aliasDomains = is_array($customDomains ?? null)
            ? array_values(array_filter($customDomains, 'is_array'))
            : [];
        $aliasMax = class_exists(\app\library\Domain\AppDomains::class)
            ? \app\library\Domain\AppDomains::MAX_ALIASES
            : 20;
        $aliasFormFull = count($aliasDomains) >= $aliasMax;

        // Pilihan tujuan proxy domain tambahan (`target_host_port` = host port
        // app, target `proxy_pass` Nginx). Kosong = primary service. Hanya host
        // port yang benar-benar dipublikasikan app yang ditawarkan — server
        // tetap menolak port lain; `$appPorts`/`$portContext` dihitung
        // detail-setup.php.
        $aliasTargetOptions = [];
        foreach ((array) ($appPorts ?? []) as $aliasPortEntry) {
            if (!is_array($aliasPortEntry)) {
                continue;
            }
            $aliasPortHost = (int) ($aliasPortEntry['host'] ?? 0);
            if ($aliasPortHost <= 0 || isset($aliasTargetOptions[$aliasPortHost])) {
                continue;
            }
            $aliasPortService = trim((string) ($aliasPortEntry['service'] ?? ''));
            $aliasPortContainer = (int) ($aliasPortEntry['container'] ?? 0);
            $aliasTargetOptions[$aliasPortHost] = ($aliasPortService !== '' ? $aliasPortService : 'container')
                . ($aliasPortContainer > 0 ? ' (container ' . $aliasPortContainer . ')' : '')
                . ' → host ' . $aliasPortHost;
        }
        $aliasPrimaryHostPort = 0;
        try {
            $aliasPrimaryHostPort = \app\library\Docker\AppPorts::primaryHostPort(is_array($portContext ?? null) ? $portContext : []);
        } catch (\Throwable) {
            $aliasPrimaryHostPort = 0;
        }
        $aliasPrimaryLabel = 'Primary service' . ($aliasPrimaryHostPort > 0 ? ' (host ' . $aliasPrimaryHostPort . ')' : '');
        ?>
        <?php if (!$hasHostPort): ?>
          <p class="text-muted small mb-0">
            App ini tidak mem-publish port host, sehingga tidak ada yang bisa di-proxy ke domain — domain tambahan tidak berlaku.
            Tambahkan <span class="mono">ports:</span> pada compose app (tab Compose) lalu <strong>Deploy Ulang</strong> bila app perlu diakses lewat domain.
          </p>
        <?php elseif (!$canDomain): ?>
          <p class="text-muted small mb-0">tanpa hak</p>
        <?php else: ?>
          <div class="table-responsive mb-3">
            <table class="table align-middle mb-0">
              <thead>
                <tr>
                  <th scope="col">Domain</th>
                  <th scope="col">Tujuan proxy</th>
                  <th scope="col">Status SSL</th>
                  <th scope="col" class="text-end">Aksi</th>
                </tr>
              </thead>
              <tbody>
                <?php if ($aliasDomains === []): ?>
                  <tr><td colspan="4" class="text-muted small">Belum ada domain tambahan.</td></tr>
                <?php else: ?>
                  <?php foreach ($aliasDomains as $aliasIndex => $alias): ?>
                    <?php
                    $aliasDomain = (string) ($alias['domain'] ?? '');
                    $aliasStatus = strtolower(trim((string) ($alias['ssl_status'] ?? 'disabled')));
                    if ($aliasStatus === '') {
                        $aliasStatus = 'disabled';
                    }
                    $aliasActive = $aliasStatus === 'active';
                    $aliasPending = $aliasStatus === 'pending';
                    $aliasFailed = $aliasStatus === 'failed';
                    $aliasExpires = trim((string) ($alias['ssl_expires_at'] ?? ''));
                    $aliasError = trim((string) ($alias['ssl_error'] ?? ''));
                    $aliasBadge = $aliasActive ? 'running' : ($aliasPending ? 'deploying' : ($aliasFailed ? 'error' : 'stopped'));
                    $aliasTargetPort = (int) ($alias['target_host_port'] ?? 0);
                    $aliasTargetKnown = $aliasTargetPort > 0 && isset($aliasTargetOptions[$aliasTargetPort]);
                    ?>
                    <tr data-alias-domain="<?= e($aliasDomain) ?>">
                      <td class="mono text-break">
                        <?php if ($aliasDomain !== ''): ?>
                          <a href="<?= $aliasActive ? 'https' : 'http' ?>://<?= e($aliasDomain) ?>" target="_blank" rel="noopener"><?= e($aliasDomain) ?></a>
                        <?php else: ?>
                          -
                        <?php endif; ?>
                      </td>
                      <td>
                        <?php if ($aliasTargetPort > 0 && !$aliasTargetKnown): ?>
                          <div class="text-warning small mb-1">
                            host <?= e((string) $aliasTargetPort) ?> tidak lagi dipublikasikan app — sementara diarahkan ke <?= e($aliasPrimaryLabel) ?>.
                          </div>
                        <?php endif; ?>
                        <form method="post" action="/apps/<?= e($app['id']) ?>/domains/target" class="d-flex flex-wrap gap-1 align-items-center"<?= $isLegacyLocal ? ' onsubmit="return false;"' : '' ?>>
                          <?= csrf_field() ?>
                          <input type="hidden" name="domain" value="<?= e($aliasDomain) ?>">
                          <label class="visually-hidden" for="alias-target-<?= e((string) $aliasIndex) ?>">Tujuan proxy <?= e($aliasDomain) ?></label>
                          <select class="form-select form-select-sm mono" id="alias-target-<?= e((string) $aliasIndex) ?>"
                                  name="target_host_port" style="max-width:240px;"<?= $isLegacyLocal ? ' disabled aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>>
                            <option value=""<?= $aliasTargetPort === 0 ? ' selected' : '' ?>><?= e($aliasPrimaryLabel) ?></option>
                            <?php foreach ($aliasTargetOptions as $aliasOptionPort => $aliasOptionLabel): ?>
                              <option value="<?= e((string) $aliasOptionPort) ?>"<?= $aliasTargetPort === $aliasOptionPort ? ' selected' : '' ?>><?= e($aliasOptionLabel) ?></option>
                            <?php endforeach; ?>
                          </select>
                          <button class="btn btn-outline-secondary btn-sm"<?= $isLegacyLocal ? ' disabled aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>>Simpan</button>
                        </form>
                      </td>
                      <td>
                        <span class="badge badge-<?= e($aliasBadge) ?>"><?= e($aliasStatus) ?></span>
                        <?php if ($aliasExpires !== ''): ?>
                          <span class="text-muted small"> &middot; kedaluwarsa <?= e($aliasExpires) ?></span>
                        <?php endif; ?>
                        <?php if ($aliasFailed && $aliasError !== ''): ?>
                          <div class="alert alert-danger py-1 px-2 small mt-2 mb-0"><?= e($aliasError) ?></div>
                        <?php endif; ?>
                      </td>
                      <td>
                        <div class="d-flex flex-wrap gap-2 align-items-center justify-content-end">
                          <?php if ($aliasActive): ?>
                            <span class="text-muted small">SSL aktif</span>
                          <?php elseif ($aliasPending): ?>
                            <span class="text-muted small">proses penerbitan SSL ...</span>
                          <?php elseif ($isLegacyLocal): ?>
                            <?php if ($sslSupported && $canSsl): ?>
                              <button type="button" class="btn btn-outline-secondary btn-sm" disabled aria-disabled="true"
                                      title="<?= e($legacyWriteTitle) ?>"><?= $aliasFailed ? svg_icon('refresh') . ' Retry SSL' : 'Aktifkan SSL' ?></button>
                            <?php else: ?>
                              <span class="text-muted small">SSL tidak didukung untuk APP_DOMAIN saat ini</span>
                            <?php endif; ?>
                          <?php elseif ($sslSupported && $canSsl): ?>
                            <form method="post" action="/ssl/<?= e($app['id']) ?>/enable" class="d-inline">
                              <?= csrf_field() ?>
                              <input type="hidden" name="domain" value="<?= e($aliasDomain) ?>">
                              <button class="btn btn-<?= $aliasFailed ? 'outline-danger' : 'primary' ?> btn-sm">
                                <?= $aliasFailed ? svg_icon('refresh') . ' Retry SSL' : 'Aktifkan SSL' ?>
                              </button>
                            </form>
                          <?php elseif (!$canSsl): ?>
                            <span class="text-muted small">tanpa hak SSL</span>
                          <?php else: ?>
                            <span class="text-muted small">SSL tidak didukung untuk APP_DOMAIN saat ini</span>
                          <?php endif; ?>
                          <form method="post" action="/apps/<?= e($app['id']) ?>/domains/remove" class="d-inline"
                                <?php if ($isLegacyLocal): ?>onsubmit="return false;"<?php else: ?>onsubmit="return confirm('Hapus domain tambahan <?= e($aliasDomain) ?>? Sertifikat SSL-nya (bila ada) akan di-revoke.');"<?php endif; ?>>
                            <?= csrf_field() ?>
                            <input type="hidden" name="domain" value="<?= e($aliasDomain) ?>">
                            <button class="btn btn-outline-danger btn-sm"<?= $isLegacyLocal ? ' disabled aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>><?= svg_icon('trash') ?> Hapus</button>
                          </form>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
          <?php if ($aliasFormFull): ?>
            <p class="text-muted small mb-0">
              Batas <strong><?= e((string) $aliasMax) ?></strong> domain tambahan sudah tercapai — hapus salah satu domain di atas untuk menambah yang lain.
            </p>
          <?php else: ?>
            <form method="post" action="/apps/<?= e($app['id']) ?>/domains" class="row g-2 align-items-center"<?= $isLegacyLocal ? ' onsubmit="return false;"' : '' ?>>
              <?= csrf_field() ?>
              <div class="col-12 col-md-auto flex-grow-1">
                <label class="visually-hidden" for="alias-domain-input">Domain tambahan (FQDN)</label>
                <input type="text" class="form-control form-control-sm mono" id="alias-domain-input" name="domain"
                       placeholder="mis. site2.example.org" required autocomplete="off" spellcheck="false"
                       style="max-width:420px;"<?= $isLegacyLocal ? ' readonly aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>>
              </div>
              <div class="col-12 col-md-auto">
                <label class="visually-hidden" for="alias-target-input">Tujuan proxy domain tambahan</label>
                <select class="form-select form-select-sm mono" id="alias-target-input" name="target_host_port"
                        style="max-width:240px;" title="Service/port tujuan proxy domain ini; kosongkan untuk primary service app."<?= $isLegacyLocal ? ' disabled aria-disabled="true"' : '' ?>>
                  <option value=""><?= e($aliasPrimaryLabel) ?></option>
                  <?php foreach ($aliasTargetOptions as $aliasOptionPort => $aliasOptionLabel): ?>
                    <option value="<?= e((string) $aliasOptionPort) ?>"><?= e($aliasOptionLabel) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-12 col-md-auto">
                <button class="btn btn-primary btn-sm"<?= $isLegacyLocal ? ' disabled aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>><?= svg_icon('plus') ?> Tambah Domain</button>
              </div>
            </form>
            <?php if ($isLegacyLocal): ?>
              <p class="text-muted small mt-2 mb-0">Dinonaktifkan — app legacy lokal hanya bisa dilihat.</p>
            <?php endif; ?>
          <?php endif; ?>
          <p class="text-muted small mb-0 mt-2">
            Maksimal <strong><?= e((string) $aliasMax) ?></strong> domain tambahan per app. Domain tambahan melayani app yang sama
            <strong>tanpa redirect</strong> (app memutuskan sendiri dari header <span class="mono">Host</span>); subdomain bawaan tetap
            redirect ke domain utama. Tulis FQDN tanpa <span class="mono">http://</span> dan tanpa path.
            Tiap domain bisa diarahkan ke <strong>service/port lain milik app ini</strong> (mis. web + API terpisah);
            kosongkan pilihan tujuan untuk memakai <span class="mono">primary</span> service app. Pilihan hanya memuat port yang
            dipublikasikan app (<span class="mono">ports:</span> compose); ubah port di tab Container bila belum ada.
            <?php if ($domainServerAddress !== ''): ?>
            Arahkan DNS <strong><?= e($domainRecordType) ?></strong> record tiap domain ke <span class="mono"><?= e($domainServerAddress) ?></span> (server: <em><?= e($domainServerLabel) ?></em>) sebelum mengaktifkan SSL — Let's Encrypt memvalidasi domain pada IP itu.
            <?php else: ?>
            Arahkan DNS <strong>A/AAAA</strong> record tiap domain ke IP publik server tempat app ini berjalan (server: <em><?= e($domainServerLabel) ?></em>) sebelum mengaktifkan SSL. Periksa alamat server di halaman <a href="/servers">Servers</a> (admin) bila tidak yakin.
            <?php endif; ?>
          </p>
        <?php endif; ?>
      </div>
    </section>

    <section class="card mb-4">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Rute Proxy Tambahan</h2>
      </div>
      <div class="card-body">
        <?php if (!$hasHostPort): ?>
          <p class="text-muted small mb-0">
            App ini tidak mem-publish port host, sehingga tidak ada vhost yang bisa di-proxy — rute proxy tambahan tidak berlaku.
            Tambahkan <span class="mono">ports:</span> pada compose app (tab Compose) lalu <strong>Deploy Ulang</strong> bila app perlu diakses lewat domain.
          </p>
        <?php else: ?>
          <p class="text-muted small">
            Tiap rute dirender Nginx sebagai <span class="mono">location ^~ &lt;path&gt;</span> yang mem-proxy ke <span class="mono">&lt;target&gt;</span>.
            Tulis satu rute per baris dengan format <span class="mono">&lt;path&gt; &lt;target&gt;</span>, mis. <span class="mono">/api/ http://127.0.0.1:3001</span>.
            Maksimal <strong>20 rute</strong>; prefix <span class="mono">/.well-known</span> dicadangkan sistem.
            <span class="mono">target</span> boleh berupa hostname, tetapi hostname harus bisa di-resolve dari host Nginx — bila tidak, <span class="mono">nginx -t</span> gagal dan penyimpanan otomatis dibatalkan.
          </p>
          <p class="text-muted small">
            Rute dipasang seperti <strong>subpath</strong>: prefix <span class="mono">&lt;path&gt;</span> dilepas sebelum request diteruskan
            (mis. <span class="mono">/dashboard/app.js</span> → <span class="mono">/app.js</span>) dan prefix dikirim ke upstream sebagai
            <span class="mono">X-Forwarded-Prefix: /dashboard</span>. URL yang dikembalikan upstream (header
            <span class="mono">Location</span>/redirect — termasuk yang absolut ke host target) di-rewrite kembali ke prefix,
            sehingga aset &amp; link tetap berada di bawah rute — app di belakang proxy tidak perlu tahu prefix-nya.
          </p>
          <div class="table-responsive mb-3">
            <table class="table align-middle mb-0">
              <thead><tr><th>Path</th><th>Target</th></tr></thead>
              <tbody>
                <?php if (empty($appRoutes)): ?>
                  <tr><td colspan="2" class="text-muted small">Belum ada rute tambahan.</td></tr>
                <?php else: ?>
                  <?php foreach ($appRoutes as $r): ?>
                    <tr>
                      <td class="mono"><?= e((string) ($r['path'] ?? '')) ?></td>
                      <td class="mono"><?= e((string) ($r['target'] ?? '')) ?></td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
          <?php if (!$canRoutes): ?>
            <p class="text-muted small mb-0">Anda tidak punya hak mengubah rute proxy app ini.</p>
          <?php else: ?>
            <form method="post" action="/apps/<?= e($app['id']) ?>/routes" class="mb-3"<?= $isLegacyLocal ? ' onsubmit="return false;"' : '' ?>>
              <?= csrf_field() ?>
              <textarea name="routes" class="form-control form-control-sm mono" rows="4" spellcheck="false"<?= $isLegacyLocal ? ' readonly aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>><?= e(\app\library\Nginx\NginxRoutes::toText($appRoutes)) ?></textarea>
              <div class="d-flex flex-wrap gap-2 align-items-center mt-2">
                <button class="btn btn-primary btn-sm"<?= $isLegacyLocal ? ' disabled aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>>Simpan &amp; Terapkan</button>
                <span class="text-muted small">Menyimpan akan menulis ulang config Nginx app ini, mengujinya dengan <span class="mono">nginx -t</span>, lalu me-reload Nginx host. Bila uji gagal, rute dikembalikan ke kondisi sebelumnya.</span>
              </div>
            </form>
            <?php if (!empty($appRoutes)): ?>
              <form method="post" action="/apps/<?= e($app['id']) ?>/routes"
                    <?php if ($isLegacyLocal): ?>onsubmit="return false;"<?php else: ?>onsubmit="return confirm('Hapus semua rute proxy tambahan app ini?');"<?php endif; ?>>
                <?= csrf_field() ?>
                <input type="hidden" name="routes" value="">
                <button class="btn btn-outline-danger btn-sm"<?= $isLegacyLocal ? ' disabled aria-disabled="true" title="' . e($legacyWriteTitle) . '"' : '' ?>>Hapus semua rute</button>
              </form>
            <?php endif; ?>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </section>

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
  </div>
