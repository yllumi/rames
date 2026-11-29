/* Pemilih folder project untuk mode "Folder project" di /apps/create.
 *
 * Sumber data: GET /api/local-projects?path=<path absolut|kosong> →
 *   { code: 0, path, parent, roots, entries: [{ name, path, has_compose }], truncated }
 *   { code: 1, error }
 * Path divalidasi ulang di server terhadap allowlist (containment realpath);
 * JS tidak pernah menebak isi filesystem dan tidak pernah mengirim path relatif.
 *
 * Keamanan/XSS: semua teks dari server masuk DOM lewat textContent /
 * createTextNode, ikon lewat ramesIconNode() (Node SVG) — tidak ada innerHTML
 * dengan data pengguna dan tidak ada emoji/glif sebagai ikon.
 * Tanpa JS pun form tetap bisa dipakai: path absolut boleh diketik langsung;
 * tombol "Telusuri" hanya jalan pintas.
 */
(function () {
  'use strict';

  var ENDPOINT = '/api/local-projects';

  function el(id) { return document.getElementById(id); }

  var modal = el('folder-picker-modal');
  if (!modal) return;

  var input = el('folder-path');
  var browseBtn = el('folder-browse');
  var upBtn = el('folder-picker-up');
  var refreshBtn = el('folder-picker-refresh');
  var breadcrumb = el('folder-picker-breadcrumb');
  var rootsBox = el('folder-picker-roots');
  var entriesBox = el('folder-picker-entries');
  var alertBox = el('folder-picker-alert');
  var statusBox = el('folder-picker-status');
  var currentBox = el('folder-picker-current');
  var chooseBtn = el('folder-picker-choose');

  var ST = {
    path: '',      // path folder yang sedang dibuka (dari server; '' = daftar root)
    parent: null,  // path induk (dari server; null = tidak bisa naik)
    roots: [],
    seq: 0,        // penanda request: respons lama diabaikan
    ctrl: null     // AbortController request yang berjalan
  };

  // ---------------------------------------------------------------- util UI

  function parseJson(text) {
    try { return text ? JSON.parse(text) : null; } catch (e) { return null; }
  }

  function setStatus(text) {
    if (statusBox) statusBox.textContent = text || '';
  }

  function clearAlert() {
    if (!alertBox) return;
    alertBox.textContent = '';
    alertBox.classList.add('d-none');
  }

  function showAlert(text) {
    if (!alertBox) return;
    alertBox.textContent = text || 'Gagal memuat folder.';
    alertBox.classList.remove('d-none');
  }

  function abort() {
    if (!ST.ctrl) return;
    try { ST.ctrl.abort(); } catch (e) { /* diabaikan */ }
    ST.ctrl = null;
  }

  /** Item daftar `<li class="list-group-item">` untuk pesan teks polos. */
  function messageItem(text) {
    var li = document.createElement('li');
    li.className = 'list-group-item text-muted small';
    li.textContent = text;
    return li;
  }

  // ------------------------------------------------------------ breadcrumb

  function renderBreadcrumb(path, roots) {
    if (!breadcrumb) return;
    breadcrumb.textContent = '';

    function addCrumb(label, target) {
      var li = document.createElement('li');
      li.className = 'breadcrumb-item';
      if (target === null) {
        li.textContent = label;
        li.setAttribute('aria-current', 'page');
      } else {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-link btn-sm p-0 mono text-decoration-none';
        b.textContent = label;
        b.title = 'Buka ' + target;
        b.setAttribute('aria-label', 'Buka folder ' + target);
        b.addEventListener('click', function () { load(target); });
        li.appendChild(b);
      }
      breadcrumb.appendChild(li);
    }

    // Akar allowlist terdekat (root terpanjang yang memuat path) dipakai sebagai
    // label pertama supaya user sadar batas penelusuran.
    var root = '';
    (roots || []).forEach(function (r) {
      if ((path === r || String(path).indexOf(r + '/') === 0) && r.length > root.length) {
        root = r;
      }
    });

    if (root === '') {
      // Daftar root: hanya satu crumb (posisi sekarang), tanpa tautan.
      addCrumb('Root', path === '' ? null : '');
      return;
    }

    addCrumb(root, root === path ? null : root);
    if (root === path) return;

    var rest = String(path).slice(root.length).split('/').filter(function (p) { return p !== ''; });
    var acc = root;
    rest.forEach(function (p, i) {
      acc += '/' + p;
      addCrumb(p, i === rest.length - 1 ? null : acc);
    });
  }

  // ----------------------------------------------------------------- roots

  function renderRoots(roots, path) {
    if (!rootsBox) return;
    rootsBox.textContent = '';
    var list = Array.isArray(roots) ? roots : [];
    rootsBox.classList.toggle('d-none', list.length === 0);

    list.forEach(function (root) {
      if (typeof root !== 'string' || root === '') return;
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'btn btn-outline-secondary btn-sm mono' + (root === path ? ' active' : '');
      b.appendChild(ramesIconNode('folder'));
      b.appendChild(document.createTextNode(' ' + root));
      b.title = 'Buka ' + root;
      b.setAttribute('aria-label', 'Buka folder akar ' + root);
      b.addEventListener('click', function () { load(root); });
      rootsBox.appendChild(b);
    });
  }

  // --------------------------------------------------------------- entries

  function childPath(name) {
    var base = ST.path || '';
    if (base === '' || base === '/') return '/' + name;
    return base.replace(/\/+$/, '') + '/' + name;
  }

  function renderEntries(entries) {
    if (!entriesBox) return;
    entriesBox.textContent = '';

    var list = Array.isArray(entries) ? entries : [];
    if (list.length === 0) {
      entriesBox.appendChild(messageItem('Tidak ada sub-folder di sini.'));
      return;
    }

    list.forEach(function (entry) {
      var name = String(entry && entry.name != null ? entry.name : '');
      if (name === '') return;
      var target = entry && typeof entry.path === 'string' ? entry.path : '';

      var li = document.createElement('li');
      li.className = 'list-group-item d-flex align-items-center gap-2';

      // Direktori: tombol untuk masuk ke folder tersebut.
      var open = document.createElement('button');
      open.type = 'button';
      open.className = 'btn btn-link btn-sm p-0 mono text-decoration-none text-start flex-grow-1';
      open.appendChild(ramesIconNode('folder'));
      open.appendChild(document.createTextNode(' ' + name));
      open.title = 'Buka folder ' + (target !== '' ? target : name);
      open.setAttribute('aria-label', 'Buka folder ' + name);
      open.addEventListener('click', function () {
        load(target !== '' ? target : childPath(name));
      });
      li.appendChild(open);

      if (entry && entry.has_compose) {
        var badge = document.createElement('span');
        badge.className = 'badge badge-running';
        badge.textContent = 'compose';
        badge.title = 'Folder ini berisi docker-compose.yml dan bisa dipilih';
        li.appendChild(badge);
      }

      entriesBox.appendChild(li);
    });
  }

  // ---------------------------------------------------------------- render

  function render(data) {
    ST.path = typeof data.path === 'string' ? data.path : '';
    ST.parent = typeof data.parent === 'string' && data.parent !== '' ? data.parent : null;
    ST.roots = Array.isArray(data.roots)
      ? data.roots.filter(function (r) { return typeof r === 'string' && r !== ''; })
      : [];

    renderBreadcrumb(ST.path, ST.roots);
    renderRoots(ST.roots, ST.path);
    renderEntries(data.entries);

    var canUp = ST.parent !== null && ST.parent !== ST.path;
    if (upBtn) {
      upBtn.disabled = !canUp;
      upBtn.setAttribute('aria-disabled', canUp ? 'false' : 'true');
    }

    if (currentBox) {
      currentBox.textContent = ST.path !== '' ? ST.path : 'Belum ada folder dipilih';
    }
    if (chooseBtn) {
      var canChoose = ST.path !== '';
      chooseBtn.disabled = !canChoose;
      chooseBtn.setAttribute('aria-disabled', canChoose ? 'false' : 'true');
    }

    var count = Array.isArray(data.entries) ? data.entries.length : 0;
    setStatus(count + ' folder' + (data.truncated ? ' — daftar dipotong, buka sub-folder untuk melihat sisanya.' : ''));

    // Fokus ke daftar setelah render: tombol folder yang barusan diklik sudah
    // dihapus dari DOM, jadi tanpa ini fokus keyboard jatuh ke <body>.
    if (entriesBox) {
      try { entriesBox.focus({ preventScroll: true }); } catch (e) { entriesBox.focus(); }
    }
  }

  // ------------------------------------------------------------------ load

  function load(path) {
    var seq = ++ST.seq;
    abort();
    ST.ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;

    clearAlert();
    setStatus('Memuat daftar folder ...');
    if (chooseBtn) chooseBtn.disabled = true;

    var url = ENDPOINT + '?path=' + encodeURIComponent(String(path || ''));
    var opts = {
      headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin'
    };
    if (ST.ctrl) opts.signal = ST.ctrl.signal;

    fetch(url, opts).then(function (r) {
      return r.text().then(function (t) {
        return { ok: r.ok, status: r.status, body: t };
      });
    }).then(function (res) {
      if (seq !== ST.seq) return;
      var data = parseJson(res.body);
      if (!data || typeof data !== 'object') {
        showAlert('Respon tidak valid dari server (HTTP ' + res.status + ').');
        setStatus('');
        return;
      }
      if (data.code !== 0) {
        showAlert(typeof data.error === 'string' && data.error !== '' ? data.error : 'Gagal memuat folder.');
        setStatus('');
        return;
      }
      render(data);
    }).catch(function (err) {
      if (seq !== ST.seq) return;
      if (err && err.name === 'AbortError') return;
      showAlert('Gagal terhubung ke server.');
      setStatus('');
    });
  }

  // ----------------------------------------------------------------- wiring

  function showModal() {
    if (!window.bootstrap || !window.bootstrap.Modal) {
      // Bootstrap tidak tersedia: biarkan user mengetik path langsung.
      if (input) input.focus();
      return;
    }
    window.bootstrap.Modal.getOrCreateInstance(modal).show();
  }

  function hideModal() {
    if (!window.bootstrap || !window.bootstrap.Modal) return;
    window.bootstrap.Modal.getOrCreateInstance(modal).hide();
  }

  if (browseBtn) {
    browseBtn.addEventListener('click', showModal);
  }

  if (upBtn) {
    upBtn.addEventListener('click', function () {
      if (ST.parent === null || ST.parent === ST.path) return;
      load(ST.parent);
    });
  }

  if (refreshBtn) {
    refreshBtn.addEventListener('click', function () { load(ST.path); });
  }

  if (chooseBtn) {
    chooseBtn.addEventListener('click', function () {
      if (ST.path === '' || !input) return;
      // Isi input lalu umumkan perubahan supaya listener lain (bila ada) ikut tahu.
      input.value = ST.path;
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
      hideModal();
      input.focus();
    });
  }

  modal.addEventListener('shown.bs.modal', function () {
    // Mulai dari path yang sudah diketik user (bila absolut), selain itu daftar root.
    var start = '';
    if (input && typeof input.value === 'string') {
      var typed = input.value.trim();
      if (typed.charAt(0) === '/') start = typed;
    }
    load(start);
  });

  modal.addEventListener('hidden.bs.modal', function () {
    // Batalkan request yang masih berjalan; state dibiarkan agar buka ulang murah,
    // tetapi ditandai lewat `seq` supaya respons lama tidak menimpa tampilan.
    ++ST.seq;
    abort();
  });

  // Halaman ditinggalkan: hentikan request yang belum selesai.
  function onLeave() {
    ++ST.seq;
    abort();
  }
  window.addEventListener('pagehide', onLeave);
  window.addEventListener('beforeunload', onLeave);
})();
