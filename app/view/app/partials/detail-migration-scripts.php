<?php
$canMigrate = (bool) ($canMigrate ?? false);
$migration = is_array($migration ?? null) ? $migration : null;
?>
<?php if ($canMigrate || $migration !== null): ?>
<script>
(function () {
  var panel = document.getElementById('migration-progress');
  var form = document.getElementById('migrate-form');
  var modalEl = document.getElementById('migrate-modal');
  var errorBox = document.getElementById('migrate-form-error');
  var stageEl = document.getElementById('migration-stage');
  var msgEl = document.getElementById('migration-message');
  var errEl = document.getElementById('migration-error');
  var warnEl = document.getElementById('migration-warnings');
  var bar = document.getElementById('migration-progress-bar');
  var timer = null;
  var ticks = 0;
  var busy = false;

  var STAGE_PERCENT = {
    queued: 3, stop: 8, push: 20, switch: 35, deploy: 55,
    'stop-target': 65, pull: 75, 'start-target': 88, state: 94,
    backup: 96, done: 100, error: 100
  };

  function setStage(stage, message) {
    if (stageEl) stageEl.textContent = stage || '...';
    if (msgEl) msgEl.textContent = message || '';
    if (bar) {
      var pct = STAGE_PERCENT[stage] !== undefined ? STAGE_PERCENT[stage] : 50;
      bar.style.width = pct + '%';
      bar.setAttribute('aria-valuenow', String(pct));
      bar.classList.toggle('progress-bar-animated', pct < 100);
      bar.classList.toggle('progress-bar-striped', pct < 100);
    }
  }

  function showError(message) {
    if (!errEl) return;
    errEl.textContent = message || '';
    errEl.classList.toggle('d-none', !message);
  }

  function showWarnings(warnings) {
    if (!warnEl) return;
    warnEl.replaceChildren();
    var list = Array.isArray(warnings) ? warnings : [];
    list.forEach(function (warning) {
      if (!warning) return;
      var li = document.createElement('li');
      li.textContent = String(warning);
      warnEl.appendChild(li);
    });
    warnEl.classList.toggle('d-none', list.length === 0);
  }

  function stop() {
    if (timer) {
      clearInterval(timer);
      timer = null;
    }
    busy = false;
  }

  function reloadPage() {
    window.location.reload();
  }

  function poll() {
    if (!panel) return;
    var url = panel.getAttribute('data-status-url');
    if (!url) return;
    fetch(url, { headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        var m = d && d.migration;
        if (!m) {
          stop();
          return;
        }
        setStage(m.stage || m.status, m.message || '');
        showError(m.error || '');
        showWarnings(m.warnings || []);
        if (m.status !== 'queued' && m.status !== 'running') {
          stop();
          setTimeout(reloadPage, 900);
        }
      })
      .catch(function () {});
  }

  function start() {
    if (!panel || busy) return;
    busy = true;
    ticks = 0;
    poll();
    timer = setInterval(function () {
      if (document.hidden) return;
      ticks++;
      if (ticks > 600) {
        stop();
        showError('Waktu tunggu habis. Muat ulang halaman untuk melihat status terakhir.');
        return;
      }
      poll();
    }, 3000);
  }

  if (panel && panel.getAttribute('data-busy') === '1') {
    start();
  }

  if (panel && panel.getAttribute('data-busy') === '1') {
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) start();
    });
    window.addEventListener('pagehide', stop);
  }

  if (form) {
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (errorBox) {
        errorBox.textContent = '';
        errorBox.classList.add('d-none');
      }
      var btn = form.querySelector('button[type="submit"]');
      if (btn) btn.disabled = true;

      fetch(form.action, {
        method: 'POST',
        headers: {
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: new FormData(form)
      }).then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (d) {
          return { ok: r.ok, data: d };
        });
      }).then(function (res) {
        if (res.ok && res.data && res.data.code === 0) {
          if (modalEl && window.bootstrap) {
            var instance = window.bootstrap.Modal.getInstance(modalEl);
            if (instance) instance.hide();
          }
          reloadPage();
          return;
        }
        var message = res.data && res.data.error ? res.data.error : 'Migrasi gagal dimulai.';
        if (errorBox) {
          errorBox.textContent = message;
          errorBox.classList.remove('d-none');
        }
        if (btn) btn.disabled = false;
      }).catch(function () {
        if (errorBox) {
          errorBox.textContent = 'Gagal menghubungi server. Coba lagi.';
          errorBox.classList.remove('d-none');
        }
        if (btn) btn.disabled = false;
      });
    });
  }
})();
</script>
<?php endif; ?>
