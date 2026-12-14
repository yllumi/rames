// Backup volume → S3 via restic — halaman /backups (PLAN_VOLUME_BACKUP.md §5.4).
//
// Halaman ini hanya merender kerangka; seluruh data volume + status datang dari
// `GET /api/backups/status` dan dimuat/di-refresh dari sini. Polling sengaja
// LAMBAT (>= 15 detik) karena satu run restic bisa panjang — interval dijeda saat
// tab tidak terlihat dan dimatikan saat halaman ditinggalkan (pagehide/
// beforeunload), jadi tidak ada permintaan latar belakang.
//
// Sumber data per kolom (jangan disamaratakan di UI):
//   - "Status container": LIVE — server menyegarkan `container_state` dari Docker
//     Engine pada tiap polling; Engine tak terjangkau ⇒ nilai cache terakhir.
//   - "Snapshot" / "Backup terakhir": CACHE ringkasan (`data.cached_at`) — baru
//     akurat setelah run backup atau "Segarkan status" (admin).
// Footer karena itu menyebut dua penanda terpisah: "status container live" dan
// "cache ringkasan per <cached_at>".
//
// Kontrak yang dikonsumsi (JANGAN diubah dari sisi UI):
//   GET  /api/backups/status                 → {code:0,data:{running,cached_at,status,volumes:[…]}}
//   POST /backups/refresh                    (form: _token) → bentuk sama seperti status
//   POST /backups/schedule                   (form: _token, volume, scheduled, server_id) — hak `backup` (owner/operator)
//   POST /backups/mode                       (form: _token, volume, mode, server_id)
//        → {code:0,data:{volume,server_id,mode}} — hak `backup`, TANPA gerbang kredit
//   GET  /api/backups/snapshots?volume=<n>&server_id=<id> → {code:0,data:{volume,snapshots:[…]}}
//   POST /backups/run                        (form: _token, volume, server_id)
//   POST /backups/restore                    (form: _token, volume, snapshot, confirm, server_id)
//   GET  /backups/dump/sql?volume=<n>&server_id=<id>  → unduhan berkas `.sql`
//        (hanya volume server agent berstrategi `dump`; unduhan = navigasi biasa,
//        tanpa CSRF karena GET read-only)
// Penolakan akses = 404; kredit kurang saat menyalakan berkala = 402
// (`{code:402,error}`); error validasi = 422; error Engine/restic = 500.
(function () {
  'use strict';

  var page = document.getElementById('backup-page');
  if (!page) return;

  var ENABLED = page.getAttribute('data-enabled') === '1';
  var IS_ADMIN = page.getAttribute('data-is-admin') === '1';
  var BILLING_ENABLED = page.getAttribute('data-billing-enabled') !== '0';
  var BACKUP_RATE = Number(page.dataset.backupRate || 0);
  var BACKUP_MIN_GB = Number(page.dataset.backupMinGb || 0);
  var INTERVAL = parseInt(page.getAttribute('data-interval'), 10);
  if (isNaN(INTERVAL) || INTERVAL < 15000) INTERVAL = 20000;

  var EMPTY = '—';

  var metaCsrf = document.querySelector('meta[name="csrf-token"]');
  var CSRF = metaCsrf ? (metaCsrf.getAttribute('content') || '') : '';

  var rowsEl = document.getElementById('backup-rows');
  var footerEl = document.getElementById('backup-footer');
  var errorEl = document.getElementById('backup-error');
  var runningEl = document.getElementById('backup-running');
  var lastRunEl = document.getElementById('backup-last-run');
  var refreshBtn = document.getElementById('backup-refresh');
  var refreshStatusBtn = document.getElementById('backup-refresh-status');
  var filterVolumeEl = document.getElementById('backup-filter-volume');
  var filterServerEl = document.getElementById('backup-filter-server');
  var filterClearBtn = document.getElementById('backup-filter-clear');

  var runForm = document.getElementById('backup-run-form');
  var runVolumeInput = document.getElementById('backup-run-volume');
  var runServerInput = document.getElementById('backup-run-server');

  var snapshotsEls = {
    modal: document.getElementById('snapshots-modal'),
    volume: document.getElementById('snapshots-volume'),
    loading: document.getElementById('snapshots-loading'),
    error: document.getElementById('snapshots-error'),
    empty: document.getElementById('snapshots-empty'),
    wrap: document.getElementById('snapshots-table-wrap'),
    rows: document.getElementById('snapshots-rows')
  };

  var restoreEls = {
    modal: document.getElementById('restore-modal'),
    form: document.getElementById('restore-form'),
    volume: document.getElementById('restore-volume'),
    serverId: document.getElementById('restore-server'),
    volumeLabel: document.getElementById('restore-volume-label'),
    snapshot: document.getElementById('restore-snapshot'),
    snapshotNote: document.getElementById('restore-snapshot-note'),
    confirm: document.getElementById('restore-confirm'),
    confirmHint: document.getElementById('restore-confirm-hint'),
    submit: document.getElementById('restore-submit'),
    error: document.getElementById('restore-error')
  };

  // Tab "Arsip" (admin-only): elemen ada hanya bila view dirender untuk admin.
  // Semua referensi dijaga null-check — non-admin menjalankan skrip yang sama.
  var archiveRowsEl = document.getElementById('backup-archive-rows');
  var archiveEmptyEl = document.getElementById('backup-archive-empty');
  var archiveCountEl = document.getElementById('archive-count');

  var archiveSnapshotsEls = {
    modal: document.getElementById('archive-snapshots-modal'),
    volume: document.getElementById('archive-snapshots-volume'),
    loading: document.getElementById('archive-snapshots-loading'),
    error: document.getElementById('archive-snapshots-error'),
    empty: document.getElementById('archive-snapshots-empty'),
    wrap: document.getElementById('archive-snapshots-table-wrap'),
    rows: document.getElementById('archive-snapshots-rows')
  };

  var archiveRestoreEls = {
    modal: document.getElementById('archive-restore-modal'),
    form: document.getElementById('archive-restore-form'),
    volume: document.getElementById('archive-restore-volume'),
    serverId: document.getElementById('archive-restore-server'),
    volumeLabel: document.getElementById('archive-restore-volume-label'),
    snapshot: document.getElementById('archive-restore-snapshot'),
    target: document.getElementById('archive-target-name'),
    error: document.getElementById('archive-restore-error'),
    submit: document.getElementById('archive-restore-submit')
  };

  // Modal detail error backup per volume (pesan panjang tidak dirender inline).
  var errorModalEls = {
    modal: document.getElementById('backup-error-modal'),
    volume: document.getElementById('backup-error-volume'),
    meta: document.getElementById('backup-error-meta'),
    message: document.getElementById('backup-error-message')
  };

  var toastContainer = document.getElementById('backup-toasts');

  var snapshotCache = {};
  // Peta pesan error terakhir per volume — dibangun saat render, TIDAK pernah
  // ditulis ke atribut HTML (pesan bisa panjang & berisi karakter sensitif).
  var lastErrorByVolume = {};
  // Peta baris arsip terakhir per nama volume (dipakai modal snapshot/restore).
  var archiveByVolume = {};
  // Data terakhir dari polling — dipakai untuk render ulang tabel saat filter
  // berubah tanpa fetch baru.
  var latestData = null;
  var busy = false;
  var timer = null;

  // ---------------------------------------------------------------- helper

  function esc(value) {
    return String(value === null || value === undefined ? '' : value)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  // BEGIN PURE dump-sql block (diextrak tes `node` — jangan hapus penanda)
  // Blok murni (tanpa DOM/jaringan) untuk tautan **"Unduh .sql"** volume server
  // agent. Aturannya HARUS tetap sinkron dengan
  // `BackupDbController::downloadDumpSql()` (`GET /backups/dump/sql`, ability
  // `backup`):
  //  - hanya volume **server agent** (`server_id` diisi & bukan `local`) —
  //    volume server lokal diperlakukan seperti sebelumnya (tanpa kontrol baru);
  //  - hanya strategi `dump` (strategi `snapshot` tidak punya berkas `.sql`);
  //  - hanya untuk user yang berhak backup (`can_schedule` = hasil
  //    `BackupAccess::can('backup', …)` per baris dari server).
  // Server tetap sumber kebenaran: tautan ini hanya lapisan kedua.
  var LOCAL_SERVER_ID = 'local';

  // Normalisasi id server: baris lokal yang tidak membawa `server_id` (atau
  // kosong) diperlakukan/dikirim sebagai `local`, BUKAN string kosong — backend
  // menolak `server_id` kosong sebagai ambigu saat nama volume ada di beberapa
  // server. `isAgentVolume` tetap hanya true untuk id selain `local`.
  function normalizeServerId(value) {
    if (value === null || value === undefined) return LOCAL_SERVER_ID;
    var id = String(value).trim();
    return id === '' ? LOCAL_SERVER_ID : id;
  }

  function volumeServerId(row) {
    if (!row || typeof row !== 'object') return LOCAL_SERVER_ID;
    return normalizeServerId(row.server_id);
  }

  function isAgentVolume(row) {
    return volumeServerId(row) !== LOCAL_SERVER_ID;
  }

  // Kunci komposit server + volume untuk cache/peta di UI: volume bernama sama
  // di server lokal & server agent tidak boleh saling menimpa.
  function volumeKey(serverId, volume) {
    var name = (volume === null || volume === undefined) ? '' : String(volume);
    return normalizeServerId(serverId) + '\u0000' + name;
  }

  function dumpSqlItem(row) {
    if (!isAgentVolume(row)) return null;
    if (String(row.strategy || '') !== 'dump') return null;
    if (row.can_schedule !== true) return null;
    var name = row.name === null || row.name === undefined ? '' : String(row.name).trim();
    if (name === '') return null;
    var serverId = volumeServerId(row);
    return {
      url: '/backups/dump/sql?volume=' + encodeURIComponent(name) + '&server_id=' + encodeURIComponent(serverId),
      label: 'Unduh .sql — server ' + serverId
    };
  }

  // Item menu "Unduh .sql" (string HTML) — `''` bila baris tidak layak unduh.
  // `escapeFn` disuntikkan supaya blok ini tetap murni (tanpa DOM).
  function dumpSqlItemHtml(row, escapeFn) {
    var item = dumpSqlItem(row);
    if (item === null) return '';
    return '<li><a class="dropdown-item" href="' + escapeFn(item.url) + '"' +
      ' title="Unduh berkas .sql hasil dump terakhir — berkas dibaca dari server agent pemilik volume">' +
      escapeFn(item.label) + '</a></li>';
  }

  // Nama server yang ditampilkan di bawah nama volume: `local` untuk volume
  // server lokal, atau `server_name` (fallback `server_id`) untuk volume server
  // agent. Sengaja tanpa kata/badge `agent` — cukup nama servernya.
  function serverDisplayName(row) {
    if (!isAgentVolume(row)) return LOCAL_SERVER_ID;
    var serverName = (row && row.server_name !== null && row.server_name !== undefined)
      ? String(row.server_name).trim()
      : '';
    return serverName === '' ? volumeServerId(row) : serverName;
  }

  // Label server non-badge di baris baru di bawah nama volume (kolom Volume).
  // Nilai dinamis di-escape lewat `escapeFn` yang disuntikkan.
  function serverLabelHtml(row, escapeFn) {
    return ' <span class="d-block small text-muted mono">' + escapeFn(serverDisplayName(row)) + '</span>';
  }

  function normalizeFilterQuery(value) {
    return String(value === null || value === undefined ? '' : value).trim().toLowerCase();
  }

  // Filter tampilan tabel volume: cocokkan nama volume dan nama server
  // (label tampil: nama server / fallback id server / `local`) dengan substring
  // case-insensitive. Hanya memengaruhi tampilan — data baris untuk aksi tetap utuh.
  function volumeMatchesFilter(row, volumeQuery, serverQuery) {
    if (!row || typeof row !== 'object') return false;
    var vq = normalizeFilterQuery(volumeQuery);
    if (vq !== '') {
      var name = String(row.name === null || row.name === undefined ? '' : row.name).toLowerCase();
      if (name.indexOf(vq) === -1) return false;
    }
    var sq = normalizeFilterQuery(serverQuery);
    if (sq !== '') {
      var label = serverDisplayName(row).toLowerCase();
      var serverId = volumeServerId(row).toLowerCase();
      if (label.indexOf(sq) === -1 && serverId.indexOf(sq) === -1) return false;
    }
    return true;
  }

  // Item arsip "Unduh SQL" (tab Arsip, admin-only). Volume server **lokal**
  // memakai tautan lama apa adanya; arsip server **agent** TIDAK punya jalur
  // unduh dari dashboard (berkas dump hidup di server itu — endpoint arsip
  // menolak target agent), jadi ditampilkan sebagai keterangan non-klik alih-alih
  // tautan yang pasti gagal.
  function archiveDumpSqlHtml(row, escapeFn) {
    if (String(row.strategy || '') !== 'dump' || !row.last_snapshot) return '';
    if (isAgentVolume(row)) {
      return '<li><span class="dropdown-item-text small text-muted"' +
        ' title="Berkas dump arsip ada di server agent — unduh dijalankan di server itu">' +
        'Unduh SQL: di server ' + escapeFn(volumeServerId(row)) + '</span></li>';
    }
    return '<li><a class="dropdown-item" rel="noopener" href="' + escapeFn(
      '/backups/archive/sql?volume=' + encodeURIComponent(String(row.name)) +
      '&snapshot=' + encodeURIComponent(String(row.last_snapshot))
    ) + '">Unduh SQL</a></li>';
  }
  // END PURE dump-sql block

  // Basis 1000, konsisten dengan `docker system df` & halaman lain.
  function fmtBytes(bytes) {
    if (bytes === null || bytes === undefined || isNaN(bytes)) return EMPTY;
    var n = Number(bytes);
    if (n <= 0) return '0B';
    if (n < 1000) return n + 'B';
    var units = ['kB', 'MB', 'GB', 'TB', 'PB'];
    var i = -1;
    do { n = n / 1000; i++; } while (n >= 1000 && i < units.length - 1);
    var dec = n < 10 ? 2 : (n < 100 ? 1 : 0);
    return n.toFixed(dec) + units[i];
  }

  function fmtTime(value) {
    if (!value) return EMPTY;
    var d = new Date(value);
    if (isNaN(d.getTime())) return String(value);
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) +
      ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
  }

  // Angka tarif/floor biaya backup untuk tooltip (tanpa memaksa desimal bila bulat).
  function fmtNumber(value) {
    var n = Number(value);
    if (!isFinite(n)) return '0';
    return n.toLocaleString('id-ID', { maximumFractionDigits: 2 });
  }

  function showError(message) {
    if (!errorEl) return;
    errorEl.textContent = message;
    errorEl.classList.remove('d-none');
  }

  function clearError() {
    if (!errorEl) return;
    errorEl.textContent = '';
    errorEl.classList.add('d-none');
  }

  function showModal(modal) {
    if (!modal || typeof bootstrap === 'undefined' || !bootstrap.Modal) return;
    bootstrap.Modal.getOrCreateInstance(modal).show();
  }

  function hideModal(modal) {
    if (!modal || typeof bootstrap === 'undefined' || !bootstrap.Modal) return;
    bootstrap.Modal.getOrCreateInstance(modal).hide();
  }

  // Notifikasi aksi (Backup/Restore) memakai Bootstrap toast. Pesan diset via
  // textContent (bukan innerHTML) agar aman-XSS; auto-dismiss & bisa ditumpuk.
  function toast(message, variant) {
    if (!toastContainer || typeof bootstrap === 'undefined' || !bootstrap.Toast) return;
    var v = variant || 'secondary';

    var el = document.createElement('div');
    el.className = 'toast align-items-center text-bg-' + v + ' border-0';
    el.setAttribute('role', 'alert');
    el.setAttribute('aria-live', 'assertive');
    el.setAttribute('aria-atomic', 'true');

    var body = document.createElement('div');
    body.className = 'd-flex';

    var text = document.createElement('div');
    text.className = 'toast-body';
    text.textContent = String(message === null || message === undefined ? '' : message);

    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'btn-close btn-close-white me-2 m-auto';
    close.setAttribute('data-bs-dismiss', 'toast');
    close.setAttribute('aria-label', 'Tutup');

    body.appendChild(text);
    body.appendChild(close);
    el.appendChild(body);

    el.addEventListener('hidden.bs.toast', function () {
      if (el.parentNode) el.parentNode.removeChild(el);
    });

    toastContainer.appendChild(el);
    bootstrap.Toast.getOrCreateInstance(el, { delay: 6000 }).show();
  }

  function postForm(form) {
    return fetch(form.getAttribute('action'), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: new URLSearchParams(new FormData(form))
    }).then(function (r) {
      return r.json().catch(function () {
        return { code: r.status || 400, msg: 'Respons server tidak valid.' };
      });
    });
  }

  // ---------------------------------------------------------------- render

  var STATE_BADGES = {
    running: ['badge-running', 'jalan'],
    stopped: ['badge-stopped', 'berhenti'],
    none: ['badge-unknown', 'tidak ada'],
    mixed: ['badge-error', 'campuran']
  };

  function strategyCell(row) {
    if (row.strategy === 'dump') {
      return '<span class="badge text-bg-info" title="Dump logis dari container DB — container tetap hidup">dump</span>';
    }
    if (row.strategy === 'snapshot') {
      return '<span class="badge text-bg-secondary" title="Snapshot filesystem restic — container berhenti saat snapshot">snapshot</span>';
    }
    return '<span class="text-muted">' + EMPTY + '</span>';
  }

  function stateCell(row) {
    var s = STATE_BADGES[row.container_state];
    if (!s) return '<span class="badge badge-unknown">' + esc(row.container_state || 'tidak diketahui') + '</span>';
    return '<span class="badge ' + s[0] + '">' + esc(s[1]) + '</span>';
  }

  function lastBackupCell(row) {
    if (!row.last_run_at) {
      return '<span class="text-muted small">belum pernah</span>';
    }
    var badge = row.last_ok
      ? '<span class="badge badge-running">ok</span>'
      : '<span class="badge badge-error">gagal</span>';
    var html = badge + ' <span class="small text-muted">' + esc(fmtTime(row.last_run_at)) + '</span>';
    if (!row.last_ok && row.last_message) {
      // Pesan lengkap TIDAK dirender inline — cukup tautan "Detail" ke modal.
      html += ' <button type="button" class="btn btn-link btn-sm p-0 backup-error-detail"' +
        ' data-volume="' + esc(row.name) + '"' +
        ' data-server-id="' + esc(volumeServerId(row)) + '"' +
        ' title="Lihat detail error">Detail</button>';
    }
    return html;
  }

  // Buka modal detail error untuk sebuah volume. Semua teks diisi via
  // `textContent` (bukan innerHTML) — pesan bisa berasal dari restic/Docker.
  function openErrorDetail(volume, serverId) {
    if (!errorModalEls.modal) return;
    var info = lastErrorByVolume[volumeKey(serverId, volume)];
    if (!info) return;

    if (errorModalEls.volume) errorModalEls.volume.textContent = volume;
    if (errorModalEls.meta) {
      var parts = [];
      if (info.server_id) parts.push('server: ' + info.server_id);
      if (info.time) parts.push('waktu: ' + fmtTime(info.time));
      if (info.strategy) parts.push('strategi: ' + info.strategy);
      if (info.project) parts.push('project: ' + info.project);
      if (info.app_name) {
        parts.push('app: ' + info.app_name);
      } else if (info.orphaned) {
        parts.push('app: yatim (app pemilik sudah dihapus)');
      }
      errorModalEls.meta.textContent = parts.join(' · ');
    }
    if (errorModalEls.message) {
      errorModalEls.message.textContent = String(info.message === null || info.message === undefined ? '' : info.message);
    }
    showModal(errorModalEls.modal);
  }

  function actionsCell(row) {
    var name = esc(row.name);
    var serverId = esc(volumeServerId(row));
    // Dropdown "Aksi" menampung ketiga aksi agar kolom tidak melebar. Kelas
    // `.backup-*-btn` + `data-volume` + `data-server-id` WAJIB tetap ada
    // (delegasi klik bergantung padanya). Biarkan default Popper Bootstrap
    // (`boundary: "clippingParents"`) agar menu tidak terpotong oleh scroll
    // container `.table-responsive`: di BS 5.3 `strategy` BUKAN opsi Dropdown
    // (diabaikan) dan `boundary=viewport` justru membiarkan menu keluar dari
    // ancestor overflow.
    var html = '<div class="dropdown d-inline-block">' +
      '<button type="button" class="btn btn-outline-secondary btn-sm dropdown-toggle"' +
      ' data-bs-toggle="dropdown"' +
      ' aria-expanded="false" aria-label="Aksi untuk ' + name + '">Aksi</button>' +
      '<ul class="dropdown-menu dropdown-menu-end">';
    if (ENABLED) {
      html += '<li><button type="button" class="dropdown-item backup-run-btn" data-volume="' + name + '"' +
        ' data-server-id="' + serverId + '">Backup sekarang</button></li>';
      // Unduh hasil `db_dump` volume server agent (fitur backup hidup). Volume
      // lokal tidak mendapat item ini — unduhan lokal dibaca di host ini.
      html += dumpSqlItemHtml(row, esc);
    }
    html += '<li><button type="button" class="dropdown-item backup-snapshots-btn" data-volume="' + name + '"' +
      ' data-server-id="' + serverId + '">Snapshot</button></li>' +
      '<li><hr class="dropdown-divider"></li>' +
      '<li><button type="button" class="dropdown-item text-danger backup-restore-btn" data-volume="' + name + '"' +
      ' data-server-id="' + serverId + '">Restore</button></li>' +
      '</ul></div>';
    return html;
  }

  // Kolom "Berkala": toggle interaktif hanya bila server menandai `can_schedule`
  // (hak `backup` = owner/operator app pemilik volume; volume yatim = admin);
  // selain itu badge read-only. Default OFF bila field absen (volume yang belum
  // pernah dibackup). Server tetap sumber kebenaran dan selalu mengirim
  // `scheduled` + `can_schedule` per baris.
  function scheduleCostTitle(row) {
    if (!BILLING_ENABLED) {
      return 'Ikut backup harian (berkala).';
    }

    // Tarif per server (bila ada & valid) menang atas tarif global `data-backup-rate`.
    var rate = Number(row && row.backup_rate);
    if (!isFinite(rate) || rate <= 0) {
      rate = BACKUP_RATE;
    }

    return 'Ikut backup harian (berkala). Biaya ' + fmtNumber(rate) + ' kredit/GB/bulan, minimum '
      + fmtNumber(BACKUP_MIN_GB) + ' GB per app.';
  }

  function scheduleCell(row) {
    var scheduled = (row.scheduled === undefined || row.scheduled === null) ? false : !!row.scheduled;
    var name = esc(row.name);
    // `can_schedule` selalu dikirim server; bila absen (respons lama) jatuh ke
    // badge read-only (bukan menganggap admin).
    if (row.can_schedule === true) {
      return '<div class="form-check form-switch mb-0">' +
        '<input type="checkbox" class="form-check-input backup-schedule-toggle" data-volume="' + name + '"' +
        ' data-server-id="' + esc(volumeServerId(row)) + '"' +
        (scheduled ? ' checked' : '') +
        ' aria-label="Backup berkala untuk ' + name + '"' +
        ' title="' + esc(scheduleCostTitle(row)) + '">' +
        '</div>';
    }
    var title = esc('Anda tidak berhak mengubah backup berkala volume ini');
    return scheduled
      ? '<span class="badge text-bg-success" title="' + title + '">on</span>'
      : '<span class="badge text-bg-secondary" title="' + title + '">off</span>';
  }

  // Kolom "Mode" (retensi snapshot): `snapshot` = versioning harian + pekanan,
  // `sync` = hanya 1 snapshot terbaru. Server selalu mengirim `mode` per baris
  // (default `snapshot` untuk entri lama/absen). Select hanya dirender bila
  // `can_schedule === true` (hak `backup` = owner/operator); selain itu badge
  // read-only. Server tetap sumber kebenaran — `POST /backups/mode` menolak
  // dengan 404 bila tidak berhak.
  var MODE_TITLE = 'snapshot: versioning harian + pekanan; '
    + 'sync: hanya 1 snapshot terbaru (cocok untuk volume uploads besar)';

  function normalizeMode(value) {
    return String(value === null || value === undefined ? '' : value).trim() === 'sync'
      ? 'sync'
      : 'snapshot';
  }

  function modeCell(row) {
    var name = esc(row.name);
    var serverId = esc(volumeServerId(row));
    var mode = normalizeMode(row.mode);

    if (row.can_schedule === true) {
      return '<select class="form-select form-select-sm w-auto backup-mode-select"' +
        ' data-volume="' + name + '" data-server-id="' + serverId + '"' +
        ' data-prev-mode="' + mode + '"' +
        ' aria-label="Mode backup untuk ' + name + '"' +
        ' title="' + esc(MODE_TITLE) + '">' +
        '<option value="snapshot"' + (mode === 'snapshot' ? ' selected' : '') +
        ' title="Versioning harian + pekanan — bisa restore versi lama">Snapshot</option>' +
        '<option value="sync"' + (mode === 'sync' ? ' selected' : '') +
        ' title="Hanya 1 snapshot terbaru — file yang dihapus ikut hilang">Sync</option>' +
        '</select>';
    }

    var title = esc('Anda tidak berhak mengubah mode volume ini');
    return mode === 'sync'
      ? '<span class="badge text-bg-info" title="' + title + '">Sync</span>'
      : '<span class="badge text-bg-secondary" title="' + title + '">Snapshot</span>';
  }

  // Penanda server pada baris volume (multi-server F4): nama server tampil di
  // baris baru di bawah nama volume (`server_name` fallback `server_id`; `local`
  // untuk server lokal) — lihat `serverLabelHtml()` di blok murni.
  function rowHtml(row) {
    var appLabel;
    if (row.app_name) {
      appLabel = esc(row.app_name);
    } else if (row.orphaned) {
      appLabel = '<span class="badge badge-error" title="Volume yatim: app pemiliknya sudah dihapus">yatim</span>';
    } else {
      appLabel = '<span class="text-muted">' + EMPTY + '</span>';
    }
    var appId = row.app_id ? ' <span class="text-muted small mono">' + esc(row.app_id) + '</span>' : '';

    return '<tr>' +
      '<td><span class="mono">' + esc(row.name) + '</span>' + serverLabelHtml(row, esc) + '</td>' +
      '<td><span class="mono small">' + esc(row.project) + '</span></td>' +
      '<td class="small">' + appLabel + appId + '</td>' +
      '<td>' + strategyCell(row) + '</td>' +
      '<td>' + stateCell(row) + '</td>' +
      '<td class="small">' + lastBackupCell(row) + '</td>' +
      '<td class="text-end small">' + (row.snapshots ? Number(row.snapshots) : 0) + '</td>' +
      '<td>' + scheduleCell(row) + '</td>' +
      '<td>' + modeCell(row) + '</td>' +
      '<td class="text-end text-nowrap">' + actionsCell(row) + '</td>' +
      '</tr>';
  }

  // ---------------------------------------------------------------- arsip
  //
  // Tab "Arsip" (admin-only) menampilkan volume yang sudah tidak ada di Docker
  // tetapi masih punya riwayat backup. Aksi: lihat snapshot, restore ke volume
  // BARU, dan (untuk strategi dump) unduh berkas .sql. Server menolak non-admin
  // dengan 404 — UI hanya lapisan kedua.

  function archiveActionsCell(row) {
    var name = esc(row.name);
    var serverId = esc(volumeServerId(row));
    var items = '';
    if (Number(row.snapshots) > 0) {
      items += '<li><button type="button" class="dropdown-item archive-snapshots-btn" data-volume="' + name + '"' +
        ' data-server-id="' + serverId + '">Lihat snapshot</button></li>';
    }
    if (row.restorable) {
      items += '<li><button type="button" class="dropdown-item archive-restore-btn" data-volume="' + name + '"' +
        ' data-server-id="' + serverId + '">Restore ke volume baru…</button></li>';
    }
    if (row.strategy === 'dump' && row.last_snapshot) {
      // Tautan (arsip server lokal) atau keterangan (arsip server agent) — lihat
      // `archiveDumpSqlHtml()` di blok murni.
      items += archiveDumpSqlHtml(row, esc);
    }
    if (items === '') {
      items = '<li><span class="dropdown-item-text text-muted small">Tidak ada aksi</span></li>';
    }

    return '<div class="dropdown d-inline-block">' +
      '<button type="button" class="btn btn-outline-secondary btn-sm dropdown-toggle"' +
      ' data-bs-toggle="dropdown" aria-expanded="false"' +
      ' aria-label="Aksi arsip untuk ' + name + '">Aksi</button>' +
      '<ul class="dropdown-menu dropdown-menu-end">' + items + '</ul></div>';
  }

  function archiveRowHtml(row) {
    var appLabel = row.app_name
      ? esc(row.app_name)
      : '<span class="text-muted">' + EMPTY + '</span>';
    var appId = row.app_id ? ' <span class="text-muted small mono">' + esc(row.app_id) + '</span>' : '';

    return '<tr>' +
      '<td><span class="mono">' + esc(row.name) + '</span>' + serverLabelHtml(row, esc) + '</td>' +
      '<td><span class="mono small">' + esc(row.project) + '</span></td>' +
      '<td class="small">' + appLabel + appId + '</td>' +
      '<td>' + strategyCell(row) + '</td>' +
      '<td class="small">' + esc(fmtTime(row.last_backed_up_at)) + '</td>' +
      '<td class="text-end small">' + (row.snapshots ? Number(row.snapshots) : 0) + '</td>' +
      '<td class="text-end small">' + esc(fmtBytes(row.bytes)) + '</td>' +
      '<td class="text-end text-nowrap">' + archiveActionsCell(row) + '</td>' +
      '</tr>';
  }

  function renderArchive(archived) {
    archiveByVolume = {};
    archived.forEach(function (r) {
      if (r && r.name) archiveByVolume[volumeKey(volumeServerId(r), r.name)] = r;
    });

    if (archiveCountEl) {
      archiveCountEl.textContent = String(archived.length);
      archiveCountEl.classList.toggle('d-none', archived.length === 0);
    }

    if (!archiveRowsEl) return;
    // Seperti tabel aktif: jangan timpa baris saat dropdown "Aksi" sedang terbuka.
    if (archiveRowsEl.querySelector('.dropdown-menu.show') !== null) return;

    if (!archived.length) {
      archiveRowsEl.innerHTML = '';
      if (archiveEmptyEl) archiveEmptyEl.classList.remove('d-none');
      return;
    }
    if (archiveEmptyEl) archiveEmptyEl.classList.add('d-none');
    archiveRowsEl.innerHTML = archived.map(archiveRowHtml).join('');
  }

  function archiveSnapshotsLoading() {
    archiveSnapshotsEls.loading.classList.remove('d-none');
    archiveSnapshotsEls.error.classList.add('d-none');
    archiveSnapshotsEls.empty.classList.add('d-none');
    archiveSnapshotsEls.wrap.classList.add('d-none');
    archiveSnapshotsEls.error.textContent = '';
  }

  function archiveSnapshotsError(message) {
    archiveSnapshotsEls.loading.classList.add('d-none');
    archiveSnapshotsEls.empty.classList.add('d-none');
    archiveSnapshotsEls.wrap.classList.add('d-none');
    archiveSnapshotsEls.error.textContent = message;
    archiveSnapshotsEls.error.classList.remove('d-none');
  }

  function archiveSnapshotRow(snapshot, volume, strategy) {
    var tags = (snapshot.tags || []).map(function (t) {
      return '<span class="badge text-bg-light border me-1">' + esc(t) + '</span>';
    }).join('');
    var action = '<span class="text-muted">' + EMPTY + '</span>';
    if (strategy === 'dump') {
      var url = '/backups/archive/sql?volume=' + encodeURIComponent(volume) +
        '&snapshot=' + encodeURIComponent(snapshot.id);
      action = '<a class="btn btn-outline-secondary btn-sm" rel="noopener" href="' + esc(url) + '">Unduh SQL</a>';
    }
    return '<tr>' +
      '<td><span class="mono small">' + esc(snapshot.id) + '</span></td>' +
      '<td class="small">' + esc(fmtTime(snapshot.time)) + '</td>' +
      '<td class="text-end small">' + esc(fmtBytes(snapshot.size)) + '</td>' +
      '<td class="small">' + (tags || '<span class="text-muted">' + EMPTY + '</span>') + '</td>' +
      '<td class="text-end text-nowrap">' + action + '</td>' +
      '</tr>';
  }

  function loadArchiveSnapshots(volume, serverId) {
    var url = '/api/backups/archive/snapshots?volume=' + encodeURIComponent(volume) +
      '&server_id=' + encodeURIComponent(normalizeServerId(serverId));
    return fetch(url, {
      headers: { 'Accept': 'application/json' }
    }).then(function (r) {
      return r.json().catch(function () {
        return { code: r.status || 400, msg: 'Respons server tidak valid.' };
      });
    }).then(function (d) {
      if (!d || d.code !== 0 || !d.data) {
        var msg = (d && d.code === 404)
          ? 'Hanya admin yang dapat mengakses arsip.'
          : ((d && d.msg) ? d.msg : 'Gagal memuat snapshot arsip.');
        throw new Error(msg);
      }
      return d.data.snapshots || [];
    });
  }

  function openArchiveSnapshots(volume, serverId) {
    if (!archiveSnapshotsEls.modal) return;
    var sid = normalizeServerId(serverId);
    var row = archiveByVolume[volumeKey(sid, volume)] || {};
    var strategy = row.strategy || '';

    archiveSnapshotsEls.volume.textContent = volume;
    archiveSnapshotsLoading();
    showModal(archiveSnapshotsEls.modal);

    loadArchiveSnapshots(volume, sid).then(function (list) {
      if (!list.length) {
        archiveSnapshotsEls.loading.classList.add('d-none');
        archiveSnapshotsEls.empty.classList.remove('d-none');
        return;
      }
      archiveSnapshotsEls.rows.innerHTML = list.map(function (s) {
        return archiveSnapshotRow(s, volume, strategy);
      }).join('');
      archiveSnapshotsEls.loading.classList.add('d-none');
      archiveSnapshotsEls.wrap.classList.remove('d-none');
    }).catch(function (err) {
      archiveSnapshotsError((err && err.message) ? err.message : 'Gagal memuat snapshot arsip.');
    });
  }

  function updateArchiveSubmit() {
    if (!archiveRestoreEls.submit) return;
    var target = (archiveRestoreEls.target.value || '').trim();
    var valid = archiveRestoreEls.snapshot.value !== '' &&
      /^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/.test(target);
    archiveRestoreEls.submit.disabled = !valid;
  }

  function archiveRestoreError(message) {
    archiveRestoreEls.error.textContent = message;
    archiveRestoreEls.error.classList.remove('d-none');
  }

  function clearArchiveRestoreError() {
    archiveRestoreEls.error.textContent = '';
    archiveRestoreEls.error.classList.add('d-none');
  }

  function openArchiveRestore(volume, serverId) {
    if (!archiveRestoreEls.modal) return;
    var sid = normalizeServerId(serverId);
    var row = archiveByVolume[volumeKey(sid, volume)] || {};

    archiveRestoreEls.volume.value = volume;
    if (archiveRestoreEls.serverId) archiveRestoreEls.serverId.value = sid;
    archiveRestoreEls.volumeLabel.textContent = volume;
    archiveRestoreEls.target.value = volume; // prefill nama asli
    archiveRestoreEls.snapshot.disabled = true;
    archiveRestoreEls.snapshot.innerHTML = '<option value="">Memuat snapshot …</option>';
    archiveRestoreEls.submit.disabled = true;
    clearArchiveRestoreError();
    showModal(archiveRestoreEls.modal);

    loadArchiveSnapshots(volume, sid).then(function (list) {
      if (!list.length) {
        archiveRestoreEls.snapshot.innerHTML = '<option value="">Tidak ada snapshot</option>';
        archiveRestoreEls.snapshot.disabled = true;
        return;
      }
      var preferred = row.last_snapshot || '';
      archiveRestoreEls.snapshot.innerHTML = list.map(function (s) {
        var selected = preferred ? (s.id === preferred) : false;
        var label = (s.id || '?') + ' · ' + fmtTime(s.time) + (s.size ? ' · ' + fmtBytes(s.size) : '');
        return '<option value="' + esc(s.id) + '"' + (selected ? ' selected' : '') + '>' + esc(label) + '</option>';
      }).join('');
      archiveRestoreEls.snapshot.disabled = false;
      updateArchiveSubmit();
    }).catch(function (err) {
      archiveRestoreEls.snapshot.innerHTML = '<option value="">Gagal memuat</option>';
      archiveRestoreError((err && err.message) ? err.message : 'Gagal memuat snapshot arsip.');
    });
  }

  function renderLastRun(data) {
    if (!lastRunEl) return;
    var st = (data.status && typeof data.status === 'object') ? data.status : {};

    if (data.running) {
      lastRunEl.className = 'alert alert-info py-2 small mb-3';
      lastRunEl.textContent = 'Backup sedang berjalan …';
      lastRunEl.classList.remove('d-none');
      return;
    }
    if (st.finished_at) {
      var ok = st.status === 'ok';
      lastRunEl.className = 'alert py-2 small mb-3 ' + (ok ? 'alert-success' : 'alert-warning');
      // `data.status` dari server hanya berisi kunci aman (tanpa `error`); rincian
      // kegagalan per volume tampil di kolom "Backup terakhir".
      lastRunEl.textContent = 'Run terakhir ' + (ok ? 'berhasil' : 'bermasalah') +
        ' · pemicu ' + (st.trigger || '-') +
        ' · selesai ' + fmtTime(st.finished_at);
      lastRunEl.classList.remove('d-none');
      return;
    }
    lastRunEl.classList.add('d-none');
  }

  // Filter aktif dari input DOM (nilai tidak pernah di-reset saat polling).
  function activeFilters() {
    return {
      volume: filterVolumeEl ? filterVolumeEl.value : '',
      server: filterServerEl ? filterServerEl.value : ''
    };
  }

  function filteredVolumes(rows, filters) {
    var f = filters || activeFilters();
    return rows.filter(function (r) {
      return volumeMatchesFilter(r, f.volume, f.server);
    });
  }

  // Render isi tabel volume aktif. `force` = render ulang walau dropdown "Aksi"
  // sedang terbuka (dipakai interaksi filter, bukan polling).
  function renderTable(force) {
    if (!rowsEl || !latestData) return;
    var data = latestData;
    var rows = Array.isArray(data.volumes) ? data.volumes : [];

    // Jangan render ulang tabel saat ada dropdown "Aksi" terbuka: polling yang
    // menimpa innerHTML akan menghancurkan menu tepat saat user berinteraksi.
    // Status/footer tetap diperbarui; tabel menyusul pada poll berikutnya.
    if (!force && rowsEl.querySelector('.dropdown-menu.show') !== null) return;

    if (!rows.length) {
      var emptyMsg;
      if (!data.cached_at) {
        // Tombol "Segarkan status" admin-only — jangan arahkan non-admin ke tombol tersembunyi.
        emptyMsg = IS_ADMIN
          ? 'Belum ada data — klik <strong>Segarkan status</strong>.'
          : 'Belum ada data — status dimuat otomatis.';
      } else {
        emptyMsg = 'Tidak ada volume backup yang bisa Anda lihat.' +
          (IS_ADMIN ? '' : ' Anda hanya melihat volume app yang boleh Anda akses.');
      }
      rowsEl.innerHTML = '<tr><td colspan="10" class="text-muted small">' + emptyMsg + '</td></tr>';
      return;
    }

    var shown = filteredVolumes(rows);
    if (!shown.length) {
      rowsEl.innerHTML = '<tr><td colspan="10" class="text-muted small">Tidak ada volume yang cocok dengan filter.</td></tr>';
      return;
    }
    rowsEl.innerHTML = shown.map(rowHtml).join('');
  }

  function updateFooter(data) {
    if (!footerEl) return;
    var rows = Array.isArray(data.volumes) ? data.volumes : [];
    var f = activeFilters();
    var filterActive = normalizeFilterQuery(f.volume) !== '' || normalizeFilterQuery(f.server) !== '';
    var shownCount = filteredVolumes(rows, f).length;

    var okCount = 0;
    var failCount = 0;
    rows.forEach(function (r) {
      if (r.last_run_at) { if (r.last_ok) { okCount++; } else { failCount++; } }
    });

    var note = rows.length + ' volume';
    if (filterActive) {
      note += ' · ' + shownCount + ' cocok filter';
    }
    if (okCount || failCount) {
      note += ' · ' + okCount + ' ok' + (failCount ? ', ' + failCount + ' gagal' : '');
    }
    // Kolom "Status container" dibaca live tiap polling, sedangkan Snapshot &
    // Backup terakhir dari cache ringkasan — pisahkan kedua penandanya.
    note += ' · status container live';
    if (data.cached_at) {
      note += ' · cache ringkasan per ' + fmtTime(data.cached_at);
    } else {
      note += IS_ADMIN
        ? ' · Belum ada cache ringkasan — klik "Segarkan status".'
        : ' · Belum ada cache ringkasan.';
    }
    note += ' · otomatis tiap ' + Math.round(INTERVAL / 1000) + ' detik.';
    footerEl.textContent = note;
  }

  function render(data) {
    if (runningEl) {
      runningEl.classList.toggle('d-none', !data.running);
    }
    renderLastRun(data);

    var rows = Array.isArray(data.volumes) ? data.volumes : [];

    // Bangun peta pesan error (hanya baris gagal yang punya pesan) sebelum HTML
    // tabel dibuat, agar tautan "Detail" punya data saat diklik.
    lastErrorByVolume = {};
    rows.forEach(function (r) {
      if (!r.last_ok && r.last_message) {
        lastErrorByVolume[volumeKey(volumeServerId(r), r.name)] = {
          message: r.last_message,
          server_id: volumeServerId(r),
          time: r.last_run_at,
          strategy: r.strategy,
          project: r.project,
          app_name: r.app_name,
          orphaned: r.orphaned
        };
      }
    });

    latestData = data;
    renderTable(false);
    updateFooter(data);

    renderArchive(Array.isArray(data.archived) ? data.archived : []);
  }

  // Re-render tabel + footer dari data terakhir saat filter diubah user.
  function rerenderFromFilter() {
    renderTable(true);
    if (latestData) updateFooter(latestData);
  }

  function onFilterInput() {
    rerenderFromFilter();
  }

  if (filterVolumeEl) filterVolumeEl.addEventListener('input', onFilterInput);
  if (filterServerEl) filterServerEl.addEventListener('input', onFilterInput);
  if (filterClearBtn) {
    filterClearBtn.addEventListener('click', function () {
      if (filterVolumeEl) filterVolumeEl.value = '';
      if (filterServerEl) filterServerEl.value = '';
      rerenderFromFilter();
    });
  }

  // ---------------------------------------------------------------- status

  function load() {
    if (busy) return;
    busy = true;
    if (refreshBtn) refreshBtn.disabled = true;

    fetch('/api/backups/status', { headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || d.code !== 0 || !d.data) {
          throw new Error((d && d.msg) ? d.msg : 'Gagal memuat status backup.');
        }
        render(d.data);
        clearError();
      })
      .catch(function (err) {
        showError((err && err.message) ? err.message : 'Gagal memuat status backup.');
        footerEl.textContent = 'Gagal memuat status — coba "Muat ulang".';
      })
      .then(function () {
        busy = false;
        if (refreshBtn) refreshBtn.disabled = false;
      });
  }

  // ---------------------------------------------------------------- snapshots

  function loadSnapshots(volume, serverId) {
    var sid = normalizeServerId(serverId);
    var cacheKey = volumeKey(sid, volume);
    if (snapshotCache[cacheKey]) {
      return Promise.resolve(snapshotCache[cacheKey]);
    }
    var url = '/api/backups/snapshots?volume=' + encodeURIComponent(volume) +
      '&server_id=' + encodeURIComponent(sid);
    return fetch(url, {
      headers: { 'Accept': 'application/json' }
    })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || d.code !== 0 || !d.data) {
          throw new Error((d && d.msg) ? d.msg : 'Gagal memuat snapshot.');
        }
        var list = d.data.snapshots || [];
        snapshotCache[cacheKey] = list;
        return list;
      });
  }

  function snapshotsLoading() {
    snapshotsEls.loading.classList.remove('d-none');
    snapshotsEls.error.classList.add('d-none');
    snapshotsEls.empty.classList.add('d-none');
    snapshotsEls.wrap.classList.add('d-none');
    snapshotsEls.error.textContent = '';
  }

  function snapshotsError(message) {
    snapshotsEls.loading.classList.add('d-none');
    snapshotsEls.empty.classList.add('d-none');
    snapshotsEls.wrap.classList.add('d-none');
    snapshotsEls.error.textContent = message;
    snapshotsEls.error.classList.remove('d-none');
  }

  function snapshotsRows(list) {
    return list.map(function (s) {
      var tags = (s.tags || []).map(function (t) {
        return '<span class="badge text-bg-light border me-1">' + esc(t) + '</span>';
      }).join('');
      return '<tr>' +
        '<td><span class="mono small">' + esc(s.id) + '</span></td>' +
        '<td class="small">' + esc(fmtTime(s.time)) + '</td>' +
        '<td class="text-end small">' + esc(fmtBytes(s.size)) + '</td>' +
        '<td class="small">' + (tags || '<span class="text-muted">' + EMPTY + '</span>') + '</td>' +
        '</tr>';
    }).join('');
  }

  function openSnapshots(volume, serverId) {
    var sid = normalizeServerId(serverId);
    snapshotsEls.volume.textContent = volume;
    openCachedSnapshots(volume, sid);
    showModal(snapshotsEls.modal);
  }

  function openCachedSnapshots(volume, serverId) {
    var sid = normalizeServerId(serverId);
    snapshotsLoading();
    loadSnapshots(volume, sid).then(function (list) {
      if (!list.length) {
        snapshotsEls.loading.classList.add('d-none');
        snapshotsEls.empty.classList.remove('d-none');
        return;
      }
      snapshotsEls.rows.innerHTML = snapshotsRows(list);
      snapshotsEls.loading.classList.add('d-none');
      snapshotsEls.wrap.classList.remove('d-none');
    }).catch(function (err) {
      snapshotsError((err && err.message) ? err.message : 'Gagal memuat snapshot.');
    });
  }

  // ---------------------------------------------------------------- restore

  function updateRestoreSubmit() {
    if (!restoreEls.submit) return;
    var ready = restoreEls.snapshot.value !== '' &&
      restoreEls.confirm.value === restoreEls.volume.value;
    restoreEls.submit.disabled = !ready;
  }

  function restoreError(message) {
    restoreEls.error.textContent = message;
    restoreEls.error.classList.remove('d-none');
  }

  function clearRestoreError() {
    restoreEls.error.textContent = '';
    restoreEls.error.classList.add('d-none');
  }

  function openRestore(volume, serverId) {
    var sid = normalizeServerId(serverId);
    restoreEls.volume.value = volume;
    if (restoreEls.serverId) restoreEls.serverId.value = sid;
    restoreEls.volumeLabel.textContent = volume;
    restoreEls.confirmHint.textContent = volume;
    restoreEls.confirm.value = '';
    restoreEls.confirm.disabled = true;
    restoreEls.snapshot.disabled = true;
    restoreEls.snapshot.innerHTML = '<option value="">Memuat snapshot …</option>';
    restoreEls.snapshotNote.textContent = '';
    restoreEls.submit.disabled = true;
    clearRestoreError();
    showModal(restoreEls.modal);

    loadSnapshots(volume, sid).then(function (list) {
      restoreEls.confirm.disabled = false;
      if (!list.length) {
        restoreEls.snapshot.innerHTML = '<option value="">Tidak ada snapshot</option>';
        restoreEls.snapshot.disabled = true;
        restoreEls.snapshotNote.textContent = 'Belum ada snapshot untuk volume ini — jalankan backup dulu.';
        return;
      }
      restoreEls.snapshot.innerHTML = list.map(function (s, i) {
        var label = (s.id || '?') + ' · ' + fmtTime(s.time) + (s.size ? ' · ' + fmtBytes(s.size) : '');
        return '<option value="' + esc(s.id) + '"' + (i === 0 ? ' selected' : '') + '>' + esc(label) + '</option>';
      }).join('');
      restoreEls.snapshot.disabled = false;
      restoreEls.snapshotNote.textContent = list.length + ' snapshot tersedia (terbaru di atas bila ada).';
      updateRestoreSubmit();
    }).catch(function (err) {
      restoreEls.snapshot.innerHTML = '<option value="">Gagal memuat</option>';
      restoreError((err && err.message) ? err.message : 'Gagal memuat snapshot.');
    });
  }

  // ---------------------------------------------------------------- events

  if (refreshBtn) {
    refreshBtn.addEventListener('click', function () { load(); });
  }

  // Tombol "Segarkan status": hitung live (Engine + snapshot) lalu tulis cache.
  // Bisa lambat → tombol disabled + spinner selama proses.
  if (refreshStatusBtn) {
    refreshStatusBtn.addEventListener('click', function () {
      if (refreshStatusBtn.disabled) return;
      var original = refreshStatusBtn.textContent;
      refreshStatusBtn.disabled = true;
      refreshStatusBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Menyegarkan …';

      fetch('/backups/refresh', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: new URLSearchParams({ _token: CSRF })
      }).then(function (r) {
        return r.json().catch(function () {
          return { code: r.status || 400, msg: 'Respons server tidak valid.' };
        });
      }).then(function (d) {
        if (!d || d.code !== 0 || !d.data) {
          throw new Error((d && d.msg) ? d.msg : 'Gagal menyegarkan status.');
        }
        render(d.data);
        clearError();
        toast('Status disegarkan.', 'success');
      }).catch(function (err) {
        toast((err && err.message) ? err.message : 'Gagal menyegarkan status.', 'danger');
      }).then(function () {
        refreshStatusBtn.disabled = false;
        refreshStatusBtn.textContent = original;
      });
    });
  }

  // Ubah "Mode" retensi (`snapshot`/`sync`) — delegasi, tabel di-render ulang
  // tiap poll. Tanpa gerbang kredit (server tidak menyalakan backup di sini).
  // Select dinonaktifkan selama request; gagal ⇒ nilai lama dikembalikan.
  rowsEl.addEventListener('change', function (ev) {
    var target = ev.target;
    if (!target || typeof target.closest !== 'function') return;
    var modeSelect = target.closest('.backup-mode-select');
    if (!modeSelect) return;

    var volume = modeSelect.getAttribute('data-volume') || '';
    var serverId = normalizeServerId(modeSelect.getAttribute('data-server-id'));
    var mode = normalizeMode(modeSelect.value);
    var previous = normalizeMode(modeSelect.getAttribute('data-prev-mode'));
    modeSelect.disabled = true;

    fetch('/backups/mode', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: new URLSearchParams({
        _token: CSRF,
        volume: volume,
        mode: mode,
        server_id: serverId
      })
    }).then(function (r) {
      return r.json().catch(function () {
        return { code: r.status || 400, msg: 'Respons server tidak valid.' };
      });
    }).then(function (d) {
      if (!d || d.code !== 0) {
        var msg;
        if (d && d.code === 404) {
          msg = 'Anda tidak berhak mengubah mode volume ini.';
        } else {
          msg = (d && (d.msg || d.error)) ? String(d.msg || d.error) : 'Gagal menyimpan mode backup.';
        }
        modeSelect.value = previous;
        toast(msg, 'danger');
        return;
      }
      var saved = normalizeMode(d.data ? d.data.mode : mode);
      modeSelect.value = saved;
      modeSelect.setAttribute('data-prev-mode', saved);
      toast('Mode backup ' + saved + ': ' + volume, 'success');
    }).catch(function () {
      modeSelect.value = previous;
      toast('Gagal menghubungi server.', 'danger');
    }).then(function () {
      modeSelect.disabled = false;
    });
  });

  // Toggle "Berkala" (delegasi — tabel di-render ulang tiap poll). Otorisasi hak
  // `backup` & gerbang kredit ditegakkan server; checkbox dinonaktifkan selama
  // request untuk mencegah dobel klik.
  rowsEl.addEventListener('change', function (ev) {
    var target = ev.target;
    if (!target || typeof target.closest !== 'function') return;
    var toggle = target.closest('.backup-schedule-toggle');
    if (!toggle) return;

    var volume = toggle.getAttribute('data-volume') || '';
    var serverId = normalizeServerId(toggle.getAttribute('data-server-id'));
    var scheduled = !!toggle.checked;
    var previous = !scheduled;
    toggle.disabled = true;

    fetch('/backups/schedule', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: new URLSearchParams({
        _token: CSRF,
        volume: volume,
        scheduled: scheduled ? '1' : '0',
        server_id: serverId
      })
    }).then(function (r) {
      return r.json().catch(function () {
        return { code: r.status || 400, msg: 'Respons server tidak valid.' };
      });
    }).then(function (d) {
      if (!d || d.code !== 0) {
        var msg;
        if (d && d.code === 402) {
          // Kredit kurang: pesan dari server + arahkan ke halaman kredit.
          var need = (d.error && String(d.error).trim()) ? String(d.error).trim()
            : 'Saldo kredit tidak mencukupi.';
          msg = need + ' Buka /credits untuk menambah saldo.';
        } else if (d && d.code === 404) {
          msg = 'Anda tidak berhak mengubah backup berkala volume ini.';
        } else {
          msg = (d && d.msg) ? d.msg : 'Gagal menyimpan pengaturan berkala.';
        }
        toggle.checked = previous;
        toast(msg, 'danger');
        return;
      }
      var on = (d.data && d.data.scheduled !== undefined) ? !!d.data.scheduled : scheduled;
      toggle.checked = on;
      toast('Backup berkala ' + (on ? 'ON' : 'OFF') + ': ' + volume, 'success');
    }).catch(function () {
      toggle.checked = previous;
      toast('Gagal menghubungi server.', 'danger');
    }).then(function () {
      toggle.disabled = false;
    });
  });

  if (restoreEls.confirm) {
    restoreEls.confirm.addEventListener('input', updateRestoreSubmit);
  }
  if (restoreEls.snapshot) {
    restoreEls.snapshot.addEventListener('change', updateRestoreSubmit);
  }

  // Aksi baris (delegasi — tabel di-render ulang tiap poll).
  rowsEl.addEventListener('click', function (ev) {
    var target = ev.target;
    if (!target || typeof target.closest !== 'function') return;

    var runBtn = target.closest('.backup-run-btn');
    if (runBtn) {
      if (!ENABLED || !runForm) return;
      var runServerId = normalizeServerId(runBtn.getAttribute('data-server-id'));
      runVolumeInput.value = runBtn.getAttribute('data-volume') || '';
      if (runServerInput) runServerInput.value = runServerId;
      runBtn.disabled = true;
      clearError();
      postForm(runForm).then(function (d) {
        runBtn.disabled = false;
        if (!d || d.code !== 0) {
          toast((d && d.msg) ? d.msg : 'Gagal menjalankan backup.', 'danger');
          return;
        }
        toast('Backup dijalankan — ' + runVolumeInput.value + '. Status diperbarui otomatis.', 'success');
        delete snapshotCache[volumeKey(runServerId, runVolumeInput.value)];
        load();
      }).catch(function () {
        runBtn.disabled = false;
        toast('Gagal menghubungi server.', 'danger');
      });
      return;
    }

    var snapBtn = target.closest('.backup-snapshots-btn');
    if (snapBtn) {
      openSnapshots(
        snapBtn.getAttribute('data-volume') || '',
        snapBtn.getAttribute('data-server-id')
      );
      return;
    }

    var detailBtn = target.closest('.backup-error-detail');
    if (detailBtn) {
      ev.preventDefault();
      openErrorDetail(
        detailBtn.getAttribute('data-volume') || '',
        detailBtn.getAttribute('data-server-id')
      );
      return;
    }

    var restoreBtn = target.closest('.backup-restore-btn');
    if (restoreBtn) {
      openRestore(
        restoreBtn.getAttribute('data-volume') || '',
        restoreBtn.getAttribute('data-server-id')
      );
    }
  });

  // Konfirmasi restore: POST lewat fetch agar pesan error in-modal (422/500).
  restoreEls.form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (restoreEls.submit.disabled) return;
    var volume = restoreEls.volume.value;
    var restoreServerId = normalizeServerId(restoreEls.serverId ? restoreEls.serverId.value : '');
    restoreEls.submit.disabled = true;
    clearRestoreError();
    postForm(restoreEls.form).then(function (d) {
      if (!d || d.code !== 0) {
        restoreError((d && d.msg) ? d.msg : 'Restore gagal dijalankan.');
        updateRestoreSubmit();
        return;
      }
      delete snapshotCache[volumeKey(restoreServerId, volume)];
      hideModal(restoreEls.modal);
      toast('Restore dijalankan untuk ' + volume + ' — container dinyalakan kembali setelah selesai.', 'success');
      load();
    }).catch(function () {
      restoreError('Gagal menghubungi server.');
      updateRestoreSubmit();
    });
  });

  // ------------------------------------------------------------ events arsip

  // Aksi baris arsip (delegasi — tabel di-render ulang tiap poll). Elemen hanya
  // ada untuk admin; non-admin melewati seluruh blok ini.
  if (archiveRowsEl) {
    archiveRowsEl.addEventListener('click', function (ev) {
      var target = ev.target;
      if (!target || typeof target.closest !== 'function') return;

      var snapBtn = target.closest('.archive-snapshots-btn');
      if (snapBtn) {
        openArchiveSnapshots(
          snapBtn.getAttribute('data-volume') || '',
          snapBtn.getAttribute('data-server-id')
        );
        return;
      }
      var restoreBtn = target.closest('.archive-restore-btn');
      if (restoreBtn) {
        openArchiveRestore(
          restoreBtn.getAttribute('data-volume') || '',
          restoreBtn.getAttribute('data-server-id')
        );
      }
    });
  }

  if (archiveRestoreEls.target) {
    archiveRestoreEls.target.addEventListener('input', updateArchiveSubmit);
  }
  if (archiveRestoreEls.snapshot) {
    archiveRestoreEls.snapshot.addEventListener('change', updateArchiveSubmit);
  }

  // Submit restore arsip: POST lewat fetch agar pesan error tampil DI modal.
  if (archiveRestoreEls.form) {
    archiveRestoreEls.form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (archiveRestoreEls.submit.disabled) return;
      archiveRestoreEls.submit.disabled = true;
      clearArchiveRestoreError();

      postForm(archiveRestoreEls.form).then(function (d) {
        if (!d || d.code !== 0) {
          var msg;
          if (d && d.code === 404) {
            msg = 'Hanya admin yang dapat melakukan restore arsip.';
          } else {
            msg = (d && d.msg) ? d.msg : 'Restore arsip gagal dijalankan.';
          }
          archiveRestoreError(msg);
          toast(msg, 'danger');
          updateArchiveSubmit();
          return;
        }
        hideModal(archiveRestoreEls.modal);
        toast('Restore arsip dijalankan — volume baru akan dibuat.', 'success');
        load();
      }).catch(function () {
        archiveRestoreError('Gagal menghubungi server.');
        toast('Gagal menghubungi server.', 'danger');
        updateArchiveSubmit();
      });
    });
  }

  if (archiveRestoreEls.modal) {
    archiveRestoreEls.modal.addEventListener('hidden.bs.modal', function () {
      if (archiveRestoreEls.target) archiveRestoreEls.target.value = '';
      if (archiveRestoreEls.serverId) archiveRestoreEls.serverId.value = 'local';
      if (archiveRestoreEls.submit) archiveRestoreEls.submit.disabled = true;
      clearArchiveRestoreError();
    });
  }

  if (archiveSnapshotsEls.modal) {
    archiveSnapshotsEls.modal.addEventListener('hidden.bs.modal', function () {
      if (archiveSnapshotsEls.rows) archiveSnapshotsEls.rows.innerHTML = '';
    });
  }

  // Poll lambat: hanya hidup selama halaman terbuka.
  function startPolling() {
    if (INTERVAL <= 0 || timer) return;
    timer = setInterval(function () {
      if (!document.hidden) load();
    }, INTERVAL);
  }

  function stopPolling() {
    if (timer) { clearInterval(timer); timer = null; }
  }

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      stopPolling();
    } else {
      load();
      startPolling();
    }
  });
  window.addEventListener('pagehide', stopPolling);
  window.addEventListener('beforeunload', stopPolling);

  // Modal restore memuat snapshot saat dibuka; bersihkan cache saat ditutup agar
  // hitungan snapshot tetap segar tanpa memuat ulang halaman.
  if (restoreEls.modal) {
    restoreEls.modal.addEventListener('hidden.bs.modal', function () {
      restoreEls.confirm.value = '';
      if (restoreEls.serverId) restoreEls.serverId.value = 'local';
      restoreEls.submit.disabled = true;
    });
  }

  // Bersihkan isi modal detail error saat ditutup (kebersihan + hindari pesan
  // lama tampil sekilas saat modal dibuka berikutnya).
  if (errorModalEls.modal) {
    errorModalEls.modal.addEventListener('hidden.bs.modal', function () {
      if (errorModalEls.volume) errorModalEls.volume.textContent = '—';
      if (errorModalEls.meta) errorModalEls.meta.textContent = '';
      if (errorModalEls.message) errorModalEls.message.textContent = '';
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    load();
    startPolling();
  });
})();
