/**
 * Panel Restic & S3 pada form server (repo migrasi antar-server).
 *
 * Tombol "Terapkan & uji repo" / "Inisialisasi repo" memanggil endpoint admin
 * (`POST /servers/{id}/restic/{test|init}`) yang mendorong konfigurasi tersimpan
 * ke agent lalu memprobe/menginisialisasi repo. Nilai rahasia tidak pernah
 * dikirim balik ke browser.
 *
 * Data pengguna hanya ditulis lewat `textContent` (tanpa innerHTML).
 */
(function () {
  'use strict';

  var panel = document.getElementById('server-restic-panel');
  if (panel === null) return;

  var serverId = panel.getAttribute('data-server-id') || '';
  var isEdit = panel.getAttribute('data-is-edit') === '1';
  if (!isEdit || serverId === '') return;

  var testBtn = document.getElementById('restic-test-btn');
  var initBtn = document.getElementById('restic-init-btn');
  var statusEl = document.getElementById('restic-action-status');

  function csrfToken() {
    var input = document.querySelector('input[name="_token"]');
    return input ? input.value : '';
  }

  function setStatus(message, isError) {
    if (statusEl === null) return;
    statusEl.textContent = message || '';
    statusEl.classList.toggle('text-danger', !!isError);
    statusEl.classList.toggle('text-success', !isError && message !== '');
  }

  function run(action) {
    var buttons = [testBtn, initBtn];
    buttons.forEach(function (btn) {
      if (btn) btn.disabled = true;
    });
    setStatus(action === 'init' ? 'Menginisialisasi repo …' : 'Menerapkan konfigurasi & menguji repo …', false);

    var body = new FormData();
    body.append('_token', csrfToken());

    window.fetch('/servers/' + encodeURIComponent(serverId) + '/restic/' + action, {
      method: 'POST',
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: body
    }).then(function (response) {
      return response.json().catch(function () { return {}; });
    }).then(function (data) {
      buttons.forEach(function (btn) {
        if (btn) btn.disabled = false;
      });

      if (data && data.code === 0) {
        if (action === 'init') {
          setStatus('Repo siap: ' + (data.repository || ''), false);
        } else {
          var count = typeof data.snapshots === 'number' ? data.snapshots : 0;
          setStatus('Repo dapat diakses — ' + count + ' snapshot.', false);
        }
        return;
      }

      setStatus((data && data.error) || 'Aksi gagal dijalankan.', true);
    }).catch(function () {
      buttons.forEach(function (btn) {
        if (btn) btn.disabled = false;
      });
      setStatus('Gagal menghubungi server. Coba lagi.', true);
    });
  }

  if (testBtn) {
    testBtn.addEventListener('click', function () { run('test'); });
  }
  if (initBtn) {
    initBtn.addEventListener('click', function () { run('init'); });
  }
})();
