<?php
/**
 * Form provisioning server agent lewat Ansible (opsi B) — admin-only.
 *
 * Kontrak payload dari `ProvisionController::form()`/`store()` (jangan diubah
 * dari sisi view):
 *   $defaults — nilai awal form (name '' … ssh_user 'root', ssh_port 22,
 *               port_range dari config, agent_port 8443, bind '0.0.0.0:8443',
 *               playbooks = daftar kunci playbook yang diizinkan);
 *   $values   — input lama setelah validasi gagal (field scalar; form tidak lagi
 *               meminta kunci privat), boleh kosong;
 *   $agent_key — status kunci provisioning bersama `rames-agent-key`
 *               (`exists`, `slot`, `public_key`, `fingerprint`, `public_path`):
 *               HANYA public key — private key tidak pernah sampai ke view;
 *   $errors   — daftar pesan galat siap tampil;
 *   $active   — `'servers'` (penanda menu aktif).
 *
 * View hanya merender: validasi/normalisasi ada di `ProvisionInput`, job di
 * `ProvisionJobStore`, dan pengiriman form + polling status ditangani
 * `public/js/provision.js` (POST `/servers/provision`, GET
 * `/servers/provision/status?job=&offset=`, POST `/servers/provision/cancel`).
 *
 * CSRF: `csrf_field()` di dalam form (middleware hanya membaca body). Tombol
 * Batal mengirim `_token` dari field tersembunyi yang sama lewat `FormData`.
 */
$defaults = is_array($defaults ?? null) ? $defaults : [];
$values = is_array($values ?? null) ? $values : [];
$errors = is_array($errors ?? null) ? array_values(array_filter($errors, 'is_scalar')) : [];
$active = 'servers';

$pageTitle = 'Provision Server';

/** Nilai field: input lama > default controller > fallback. */
$field = static function (string $key, string $fallback = '') use ($defaults, $values): string {
    $value = array_key_exists($key, $values) ? $values[$key] : ($defaults[$key] ?? $fallback);

    return is_scalar($value) ? (string) $value : $fallback;
};

$playbooks = is_array($defaults['playbooks'] ?? null) ? array_values($defaults['playbooks']) : ['provision-agent'];
$playbookLabels = [
    'provision-agent' => 'Pasang agent (provision-agent.yml)',
    'verify-agent' => 'Verifikasi agent (verify-agent.yml)',
];

$controlPlaneIps = $defaults['control_plane_ips'] ?? '';
if (is_array($controlPlaneIps)) {
    $controlPlaneIps = implode(', ', array_map(static fn ($ip): string => is_scalar($ip) ? trim((string) $ip) : '', $controlPlaneIps));
}
$controlPlaneIpsValue = array_key_exists('control_plane_ips', $values)
    ? (string) $values['control_plane_ips']
    : (string) $controlPlaneIps;

$allowIdentityChange = !in_array(strtolower(trim($field('allow_identity_change', '0'))), ['', '0', 'false', 'no', 'off'], true);
$resetHostKey = !in_array(strtolower(trim($field('reset_host_key', '0'))), ['', '0', 'false', 'no', 'off'], true);
$manageFirewall = !in_array(strtolower(trim($field('manage_firewall', '1'))), ['', '0', 'false', 'no', 'off'], true);

$sslChallenges = [
    '' => 'Ikuti default role',
    'http' => 'HTTP-01 (port 80)',
    'dns-cloudflare' => 'DNS-01 Cloudflare',
];
$sslCaServers = [
    '' => 'Ikuti default role',
    'production' => 'Production (sertifikat nyata)',
    'staging' => 'Staging (uji, tidak dipercaya browser)',
];

// Status kunci provisioning bersama (payload `agent_key` dari controller).
// Defensif: payload minimal tetap menghasilkan halaman yang bisa dirender.
$agentKey = is_array($agent_key ?? null) ? $agent_key : [];
$agentKeyExists = !empty($agentKey['exists']);
$agentKeySlot = (string) ($agentKey['slot'] ?? 'rames-agent-key');
$agentKeyPublic = (string) ($agentKey['public_key'] ?? '');
$agentKeyFingerprint = (string) ($agentKey['fingerprint'] ?? '');

// Daftar job provisioning (payload `jobs` + `active_job`) supaya status tetap
// terlihat setelah halaman direfresh / dibuka dari tautan `/servers`.
$provisionJobs = is_array($jobs ?? null) ? array_values(array_filter($jobs, 'is_array')) : [];
$activeJob = is_array($active_job ?? null) ? $active_job : [];
$activeJobId = (string) ($activeJob['id'] ?? '');
$jobStatusLabel = [
    'queued' => 'menunggu',
    'running' => 'berjalan',
    'done' => 'selesai',
    'error' => 'gagal',
    'cancelled' => 'dibatalkan',
];
$jobStatusBadge = [
    'queued' => 'text-bg-secondary',
    'running' => 'text-bg-primary',
    'done' => 'text-bg-success',
    'error' => 'text-bg-danger',
    'cancelled' => 'text-bg-warning',
];

$breadcrumbs = [
    ['label' => 'Apps', 'href' => '/apps'],
    ['label' => 'Servers', 'href' => '/servers'],
    ['label' => 'Provision', 'href' => null],
];
?>
<?php include app_path() . '/view/partials/header.php'; ?>

<div class="page-head d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
  <div>
    <h1 class="h3 mb-1">Provision Server</h1>
    <p class="text-muted mb-0">
      Pasang <strong>rames-agent</strong> di server tujuan lewat Ansible yang dijalankan control plane
      (helper container). Server baru mendaftar sendiri setelah playbook selesai.
    </p>
  </div>
  <a class="btn btn-outline-secondary" href="/servers">Kembali ke Servers</a>
</div>

<div class="alert alert-warning" role="alert">
  <p class="mb-2"><strong>Sebelum mengirim:</strong></p>
  <ul class="mb-0 small">
    <li>
      <strong>Tidak ada kunci privat yang ditempel di form.</strong> Control plane membuat satu pasangan
      kunci <span class="mono">rames-agent-key</span> (private <span class="mono">0600</span>, tidak pernah
      keluar dari server ini) dan menampilkan <strong>public key</strong>-nya. Salin public key itu ke
      <span class="mono">~/.ssh/authorized_keys</span> user SSH di server tujuan (atau field <em>SSH key</em>
      saat membuat VM) <strong>sebelum</strong> menjalankan provisioning.
    </li>
    <li>
      <strong>Host key server dipin TOFU</strong> saat worker mulai: kunci SSH host dibaca sekali lalu
      disimpan. Fingerprint <span class="mono">SHA256:…</span> muncul di log status — bandingkan manual
      dengan server tujuan. Bila kunci berubah, job digagalkan (tidak ada penimpaan otomatis).
    </li>
    <li>
      Control plane butuh <strong>egress internet</strong> untuk menarik image helper Ansible
      (<span class="mono">docker pull</span>) dan akses SSH ke server tujuan (port SSH harus terbuka).
    </li>
    <li>
      Proses berjalan di latar belakang; halaman ini memantau status tiap 2 detik. Menutup tab
      <strong>tidak</strong> menghentikan job — buka halaman ini lagi untuk memantau job berikutnya.
    </li>
  </ul>
</div>

<?php if ($errors !== []): ?>
<section class="alert alert-danger" role="alert">
  <p class="mb-2"><strong>Provisioning belum bisa dimulai:</strong></p>
  <ul class="mb-0 small">
    <?php foreach ($errors as $__error): ?>
      <li><?= e($__error) ?></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<section class="card mb-4">
  <div class="card-header">
    <h2 class="h6 mb-0">Detail server tujuan &amp; agent</h2>
  </div>
  <div class="card-body">
    <form id="provision-form" method="post" action="/servers/provision" autocomplete="off"
          data-provision-active-job="<?= e($activeJobId) ?>">
      <?= csrf_field() ?>

      <div class="row g-3">
        <div class="col-md-6">
          <label class="form-label" for="provision-name">Nama server</label>
          <input class="form-control mono" id="provision-name" name="name" required maxlength="64"
                 pattern="[a-z0-9](?:[a-z0-9-]*[a-z0-9])?" value="<?= e($field('name')) ?>"
                 placeholder="vps-jakarta" autocomplete="off">
          <div class="form-text">Huruf kecil, angka, dan strip. Menjadi nama host inventori &amp; slot kunci SSH.</div>
        </div>
        <div class="col-md-6">
          <label class="form-label" for="provision-host">Host / IP server</label>
          <input class="form-control mono" id="provision-host" name="host" required maxlength="253"
                 value="<?= e($field('host')) ?>" placeholder="203.0.113.10 atau vps.contoh.id" autocomplete="off">
          <div class="form-text">IPv4 atau FQDN yang bisa dijangkau control plane.</div>
        </div>

        <div class="col-md-6">
          <label class="form-label" for="provision-ssh-user">User SSH</label>
          <input class="form-control mono" id="provision-ssh-user" name="ssh_user" required maxlength="32"
                 value="<?= e($field('ssh_user', 'root')) ?>" placeholder="root" autocomplete="off">
        </div>
        <div class="col-md-6">
          <label class="form-label" for="provision-ssh-port">Port SSH</label>
          <input class="form-control mono" id="provision-ssh-port" name="ssh_port" type="number" min="1" max="65535"
                 required value="<?= e($field('ssh_port', '22')) ?>" placeholder="22">
        </div>

        <div class="col-12">
          <div class="border rounded p-3" data-provision-key>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
              <label class="form-label mb-0" for="provision-pubkey">
                Kunci SSH provisioning — <code><?= e($agentKeySlot) ?></code>
              </label>
              <?php if (!$agentKeyExists): ?>
                <span class="badge text-bg-warning">belum dibuat</span>
              <?php else: ?>
                <span class="badge text-bg-success">siap</span>
              <?php endif; ?>
            </div>

            <textarea class="form-control mono" id="provision-pubkey" rows="3" readonly
                      spellcheck="false" data-provision-pubkey
                      placeholder="Klik &quot;Buat kunci&quot; untuk membuat pasangan kunci di control plane."><?= e($agentKeyPublic) ?></textarea>

            <div class="form-text">
              <strong>Public key</strong> ini yang dipasang di server tujuan (baris baru di
              <code>~/.ssh/authorized_keys</code> user SSH, atau field <em>SSH key</em> saat membuat VM).
              Kunci privat tetap di control plane (0600) dan tidak pernah dikirim ke browser.
              Fingerprint: <span class="mono" data-provision-fingerprint><?= e($agentKeyFingerprint !== '' ? $agentKeyFingerprint : '—') ?></span>
            </div>

            <div class="d-flex flex-wrap gap-2 mt-2">
              <button type="button" class="btn btn-outline-primary btn-sm" data-provision-keygen>
                <?= svg_icon('plus') ?> <span data-provision-keygen-label><?= $agentKeyExists ? 'Pastikan kunci ada' : 'Buat kunci' ?></span>
              </button>
              <button type="button" class="btn btn-outline-secondary btn-sm" data-provision-keycopy
                      <?= $agentKeyExists ? '' : 'disabled' ?>>
                <?= svg_icon('code') ?> Salin public key
              </button>
            </div>
            <div class="small mt-2" data-provision-keymsg aria-live="polite"></div>
          </div>
        </div>

        <div class="col-md-6">
          <label class="form-label" for="provision-domain">Domain server</label>
          <input class="form-control mono" id="provision-domain" name="domain" required maxlength="253"
                 value="<?= e($field('domain')) ?>" placeholder="vps.contoh.id" autocomplete="off">
        </div>
        <div class="col-md-6">
          <label class="form-label" for="provision-email">Email (Let's Encrypt)</label>
          <input class="form-control mono" id="provision-email" name="email" type="email" required maxlength="254"
                 value="<?= e($field('email')) ?>" placeholder="ops@contoh.id" autocomplete="off">
        </div>

        <div class="col-md-3">
          <label class="form-label" for="provision-range-start">Rentang port — mulai</label>
          <input class="form-control mono" id="provision-range-start" name="port_range_start" type="number"
                 min="1" max="65535" required value="<?= e($field('port_range_start', '30000')) ?>">
        </div>
        <div class="col-md-3">
          <label class="form-label" for="provision-range-end">Rentang port — selesai</label>
          <input class="form-control mono" id="provision-range-end" name="port_range_end" type="number"
                 min="1" max="65535" required value="<?= e($field('port_range_end', '30999')) ?>">
          <div class="form-text">Harus lebih besar dari port mulai. Rentang <strong>boleh sama</strong> dengan server lain (port host milik masing-masing server); hanya di host yang sama rentang wajib dibedakan.</div>
        </div>
        <div class="col-md-3">
          <label class="form-label" for="provision-agent-port">Port agent</label>
          <input class="form-control mono" id="provision-agent-port" name="agent_port" type="number"
                 min="1" max="65535" required value="<?= e($field('agent_port', '8443')) ?>">
        </div>
        <div class="col-md-3">
          <label class="form-label" for="provision-bind">Bind agent</label>
          <input class="form-control mono" id="provision-bind" name="bind" maxlength="64"
                 value="<?= e($field('bind', '0.0.0.0:8443')) ?>" placeholder="0.0.0.0:8443" autocomplete="off">
        </div>

        <div class="col-md-6">
          <label class="form-label" for="provision-ip">IP agent (opsional)</label>
          <input class="form-control mono" id="provision-ip" name="ip" maxlength="15"
                 value="<?= e($field('ip')) ?>" placeholder="biarkan kosong bila sama dengan host" autocomplete="off">
          <div class="form-text">Dipakai untuk SAN sertifikat &amp; URL onboarding.</div>
        </div>
        <div class="col-md-6">
          <label class="form-label" for="provision-control-plane-ips">IP control plane (wajib bila firewall dikelola)</label>
          <input class="form-control mono" id="provision-control-plane-ips" name="control_plane_ips"
                 value="<?= e($controlPlaneIpsValue) ?>" placeholder="10.0.0.1, 10.0.0.2" autocomplete="off">
          <div class="form-text">
            Pisahkan dengan koma — alamat yang boleh memanggil API agent (IP host dashboard ini
            <strong>seperti terlihat dari server tujuan</strong>). Wajib selama &ldquo;Kelola firewall&rdquo;
            dicentang; port <code>8443</code> tidak boleh terbuka untuk publik.
          </div>
        </div>

        <div class="col-md-6">
          <label class="form-label" for="provision-playbook">Playbook</label>
          <select class="form-select" id="provision-playbook" name="playbook" required>
            <?php foreach ($playbooks as $__playbook): ?>
              <?php $__playbook = (string) $__playbook; ?>
              <option value="<?= e($__playbook) ?>" <?= $field('playbook', 'provision-agent') === $__playbook ? 'selected' : '' ?>>
                <?= e($playbookLabels[$__playbook] ?? $__playbook) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-6 d-flex align-items-end">
          <div class="form-check mb-2">
            <input type="hidden" name="manage_firewall" value="0">
            <input class="form-check-input" type="checkbox" id="provision-manage-firewall"
                   name="manage_firewall" value="1" <?= $manageFirewall ? 'checked' : '' ?>>
            <label class="form-check-label" for="provision-manage-firewall">
              Kelola firewall di server tujuan (UFW) agar port agent terbuka
            </label>
          </div>
        </div>

        <div class="col-12">
          <div class="form-check mb-2">
            <input type="hidden" name="allow_identity_change" value="0">
            <input class="form-check-input" type="checkbox" id="provision-allow-identity"
                   name="allow_identity_change" value="1" <?= $allowIdentityChange ? 'checked' : '' ?>>
            <label class="form-check-label" for="provision-allow-identity">
              Izinkan perubahan identitas server (domain / rentang port / bind)
            </label>
          </div>
          <div class="form-text">
            Centang hanya bila server ini memang diubah identitasnya. Tanpa centang, role menolak menimpa
            <span class="mono">secrets/agent.env</span> yang sudah terpasang (perlindungan agar rerun tidak
            diam-diam memindahkan port/domain). Bila server sudah terdaftar di dashboard, perbarui juga
            baris server itu setelahnya.
          </div>
        </div>

        <div class="col-12">
          <div class="form-check mb-2">
            <input type="hidden" name="reset_host_key" value="0">
            <input class="form-check-input" type="checkbox" id="provision-reset-host-key"
                   name="reset_host_key" value="1" <?= $resetHostKey ? 'checked' : '' ?>>
            <label class="form-check-label" for="provision-reset-host-key">
              Percayai host key baru — lupakan pin lama untuk host ini
            </label>
          </div>
          <div class="form-text">
            Centang <strong>hanya</strong> setelah Anda membandingkan fingerprint di log job dengan server tujuan
            (<span class="mono">ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub</span>), mis. karena VM dipasang ulang.
            Pin lama dihapus lalu host key dipin ulang (TOFU) saat job berjalan — jangan centang bila tidak yakin,
            karena itu melemahkan verifikasi MITM.
          </div>
        </div>

        <div class="col-md-6">
          <label class="form-label" for="provision-ssl-challenge">Tantangan SSL (opsional)</label>
          <select class="form-select" id="provision-ssl-challenge" name="ssl_challenge">
            <?php foreach ($sslChallenges as $__value => $__label): ?>
              <option value="<?= e($__value) ?>" <?= $field('ssl_challenge') === (string) $__value ? 'selected' : '' ?>><?= e($__label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-6">
          <label class="form-label" for="provision-ssl-ca">CA Let's Encrypt (opsional)</label>
          <select class="form-select" id="provision-ssl-ca" name="ssl_ca_server">
            <?php foreach ($sslCaServers as $__value => $__label): ?>
              <option value="<?= e($__value) ?>" <?= $field('ssl_ca_server') === (string) $__value ? 'selected' : '' ?>><?= e($__label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div class="border rounded p-3 mt-4">
        <div class="fw-semibold mb-1">Update agen (self-update)</div>
        <div class="form-check">
          <input type="hidden" name="update_allow_root" value="0">
          <input class="form-check-input" type="checkbox" value="1" id="provision-update-allow-root"
                 name="update_allow_root" <?= $field('update_allow_root') === '1' ? 'checked' : '' ?>>
          <label class="form-check-label" for="provision-update-allow-root">
            Izinkan self-update berjalan sebagai <span class="mono">root</span>
          </label>
          <div class="form-text">
            Centang bila instalasi ini seluruhnya dijalankan sebagai root (repo + <span class="mono">.git</span>
            milik <span class="mono">root:root</span>) — tanpa ini update agen dari dashboard ditolak.
          </div>
        </div>
      </div>

      <div class="border rounded p-3 mt-4">
        <div class="fw-semibold mb-1">Restic &amp; S3 — repo migrasi <span class="text-muted small fw-normal">(opsional)</span></div>
        <p class="text-muted small mb-3">
          Isi bila fitur <strong>pindahkan app antar-server</strong> akan dipakai. Nilai dikirim ke agent
          <strong>setelah server terdaftar</strong> (tidak disimpan di inventaris Ansible maupun rekaman job).
          Repo harus <strong>sama</strong> untuk semua server yang ikut migrasi.
        </p>
        <div class="mb-3">
          <label class="form-label" for="provision-restic-repository">Repository</label>
          <input type="text" class="form-control mono" id="provision-restic-repository" name="restic_repository"
                 value="<?= e($field('restic_repository')) ?>" autocomplete="off" spellcheck="false"
                 placeholder="s3:https://<endpoint>/<bucket>/rames/migration">
        </div>
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label" for="provision-restic-region">Region S3</label>
            <input type="text" class="form-control mono" id="provision-restic-region" name="restic_region"
                   value="<?= e($field('restic_region')) ?>" autocomplete="off" spellcheck="false" placeholder="sg-sgp-1">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="provision-restic-passphrase">Passphrase repo</label>
            <input type="password" class="form-control mono" id="provision-restic-passphrase" name="restic_passphrase"
                   value="" autocomplete="new-password" spellcheck="false">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="provision-restic-access">Access key ID</label>
            <input type="password" class="form-control mono" id="provision-restic-access" name="restic_access_key_id"
                   value="" autocomplete="new-password" spellcheck="false">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="provision-restic-s3-access">Secret access key</label>
            <input type="password" class="form-control mono" id="provision-restic-s3-access" name="restic_s3_access_key"
                   value="" autocomplete="new-password" spellcheck="false">
          </div>
        </div>
        <div class="form-text">
          Repository + passphrase wajib bila bagian ini diisi. Repo harus sudah di-<span class="mono">init</span>
          (bisa dilakukan di halaman edit server setelah provisioning).
        </div>
      </div>

      <div class="d-flex flex-wrap gap-2 mt-4">
        <button class="btn btn-primary" type="submit" data-provision-submit>
          <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true" data-provision-spinner></span>
          Jalankan provisioning
        </button>
        <a class="btn btn-outline-secondary" href="/servers">Batal &amp; kembali</a>
      </div>
    </form>
  </div>
</section>

<?php if ($provisionJobs !== []): ?>
<section class="card mb-4" data-provision-history>
  <?php
  $__jobStatuses = array_map(static fn (array $j): string => (string) ($j['status'] ?? ''), $provisionJobs);
  $__hasFailed = array_intersect($__jobStatuses, ['error', 'cancelled']) !== [];
  $__hasDone = in_array('done', $__jobStatuses, true);
  $__hasTerminal = array_intersect($__jobStatuses, ['error', 'cancelled', 'done']) !== [];
  $__hasActive = array_intersect($__jobStatuses, ['queued', 'running']) !== [];
  ?>
  <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <h2 class="h6 mb-0">Job provisioning terakhir</h2>
    <div class="d-flex flex-wrap align-items-center gap-2">
      <span class="text-muted small">status tetap tersedia setelah halaman direfresh</span>
      <?php if ($__hasFailed): ?>
        <button type="button" class="btn btn-outline-danger btn-sm" data-provision-purge="failed">
          <?= svg_icon('trash') ?> Hapus yang gagal
        </button>
      <?php endif; ?>
      <?php if ($__hasDone): ?>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-provision-purge="done">
          <?= svg_icon('trash') ?> Hapus yang selesai
        </button>
      <?php endif; ?>
      <?php if ($__hasTerminal && !$__hasActive): ?>
        <button type="button" class="btn btn-outline-danger btn-sm" data-provision-purge="finished">
          <?= svg_icon('trash') ?> Hapus semua riwayat
        </button>
      <?php endif; ?>
    </div>
  </div>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0">
      <thead>
        <tr>
          <th scope="col">Server</th>
          <th scope="col">Tahap</th>
          <th scope="col">Status</th>
          <th scope="col">Pesan / galat</th>
          <th scope="col">Dibuat</th>
          <th scope="col" class="text-end">Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($provisionJobs as $__job): ?>
          <?php
          $__jobId = (string) ($__job['id'] ?? '');
          $__jobStatus = (string) ($__job['status'] ?? '');
          $__jobMessage = trim((string) ($__job['error'] ?? ''));
          if ($__jobMessage === '') {
              $__jobMessage = trim((string) ($__job['message'] ?? ''));
          }
          ?>
          <tr>
            <td class="mono small"><?= e((string) ($__job['name'] ?? '')) ?> → <?= e((string) ($__job['host'] ?? '')) ?></td>
            <td class="small"><?= e((string) ($__job['stage'] ?? '')) ?></td>
            <td>
              <span class="badge <?= e($jobStatusBadge[$__jobStatus] ?? 'text-bg-secondary') ?>">
                <?= e($jobStatusLabel[$__jobStatus] ?? $__jobStatus) ?>
              </span>
            </td>
            <td class="small text-muted"><?= e($__jobMessage !== '' ? $__jobMessage : '—') ?></td>
            <td class="small text-muted"><?= e((string) ($__job['created_at'] ?? '—')) ?></td>
            <td class="text-end">
              <?php if ($__jobId !== ''): ?>
                <div class="d-inline-flex gap-1">
                  <a class="btn btn-outline-primary btn-sm"
                     href="/servers/provision?job=<?= e(rawurlencode($__jobId)) ?>">Pantau</a>
                  <?php if (!in_array($__jobStatus, ['queued', 'running'], true)): ?>
                    <button type="button" class="btn btn-outline-danger btn-sm"
                            data-provision-delete="<?= e($__jobId) ?>"
                            title="Hapus job ini beserta log-nya">
                      <?= svg_icon('trash') ?>
                    </button>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="card-body py-2" data-provision-history-msg aria-live="polite"></div>
</section>
<?php endif; ?>

<section class="card mb-4" data-provision-panel hidden>
  <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <h2 class="h6 mb-0">Status provisioning</h2>
    <div class="d-flex align-items-center gap-2">
      <span class="small text-muted" data-provision-job></span>
      <button type="button" class="btn btn-outline-danger btn-sm" data-provision-cancel>Batal</button>
    </div>
  </div>
  <div class="card-body">
    <p class="mb-2" data-provision-status aria-live="polite">Menunggu job …</p>
    <div class="small text-muted mb-1">Log terbaru (8–200 baris terakhir):</div>
    <pre class="small bg-body-tertiary border rounded p-2 mb-0" data-provision-log
         style="max-height: 22rem; overflow: auto; white-space: pre-wrap;"></pre>
  </div>
</section>

<script src="/js/provision.js?v=4"></script>

<?php include app_path() . '/view/partials/footer.php'; ?>
