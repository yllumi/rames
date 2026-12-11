<?php
declare(strict_types=1);

namespace Tests;

use app\library\Agent\AgentJobStore;
use app\library\Deploy\DeployWorkerLauncher;
use app\library\Support\ProcessRunner;
use app\library\Template\TemplateCatalog;
use app\library\Template\TemplatePullState;
use app\library\Update\AgentVersionGate;
use app\library\Update\UpdateService;
use PHPUnit\Framework\TestCase;

/**
 * Op **tingkat server** (F4 lanjutan) di worker `cli/deploy.php`:
 * `template_pull` (tarik image template di server tempat worker berjalan) dan
 * `self_update` (self-update agen lewat helper container — **di agen**, bukan di
 * control plane).
 *
 * Yang dikunci:
 *  1. `template_pull` menjalankan mekanisme pull yang **sama** dengan jalur
 *     lokal (`cli/pull.php`: `TemplateCatalog` + `docker pull` per image) secara
 *     sinkron di server ini, menandai job `done`, dan mencerminkan log pull ke
 *     log job; slug tak dikenal ⇒ fail-fast, job `error`, **tanpa** `docker pull`;
 *  2. `self_update` hanya berlaku di mode runtime `agent` (di dashboard ada jalur
 *     Config → Update) dan menolak control plane yang terlalu tua
 *     ({@see AgentVersionGate::assertControlPlaneCompatibleWithAgent()});
 *  3. update dijalankan oleh runner **di server ini** (`RAMES_SELF_UPDATE_CLASS`
 *     palsu di uji) ⇒ control plane tidak pernah menjalankan update untuk agen.
 *
 * Worker dijalankan sebagai subproses dengan env path temp & runner palsu —
 * tanpa Docker, tanpa jaringan, tanpa helper container nyata.
 */
class CliDeployServerOpsTest extends TestCase
{
    private const SLUG = 'outline';

    /** Id entri domain parkir semu (op `parked_*`, fase 5c). */
    private const PARKED_ID = 'pd_0123456789ab';

    private string $root;

    private string $workDir;

    /** @var array<string,string> */
    private array $env;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__);
        $this->workDir = sys_get_temp_dir() . '/rames-cli-srvops-' . bin2hex(random_bytes(6));
        foreach ([
            'database', 'jobs', 'pull', 'update', 'logs',
            // Path host domain parkir (op `parked_*`): semuanya di temp supaya
            // uji tidak pernah menyentuh Nginx/berkas nyata.
            'nginx/sites-available', 'nginx/sites-enabled', 'parked', 'webroot', 'letsencrypt',
        ] as $dir) {
            mkdir($this->workDir . '/' . $dir, 0777, true);
        }

        $this->env = [
            'DATABASE_PATH' => $this->workDir . '/database',
            'RAMES_DB_DIR' => $this->workDir . '/database',
            'RAMES_JOB_DIR' => $this->workDir . '/jobs',
            'TEMPLATES_PATH' => $this->root . '/templates',
            'TEMPLATE_PULL_RUN_DIR' => $this->workDir . '/pull',
            'TEMPLATE_PULL_TIMEOUT' => '5',
            'TEMPLATE_PULL_RUNNER_CLASS' => FakeTemplatePullRunner::class,
            'FAKE_TEMPLATE_PULL_CALLS' => $this->workDir . '/pull-calls.json',
            'DOCKER_BINARY' => 'docker-test',
            // Mode runtime `agent` menuntut bind + TLS (`config/process.php`
            // fail-closed) — disiapkan di temp; tidak ada listener yang benar-benar
            // dijalankan oleh worker CLI.
            'RAMES_MODE' => 'agent',
            'AGENT_BIND' => '0.0.0.0:9443',
            'UPDATE_PATH' => $this->workDir,
            'UPDATE_CHECK_FILE' => $this->workDir . '/update/check.json',
            'UPDATE_RUN_DIR' => $this->workDir . '/update/run',
            'RAMES_SELF_UPDATE_CLASS' => FakeSelfUpdateRunner::class,
            'FAKE_SELF_UPDATE_LOG' => $this->workDir . '/self-update-calls.json',
            // Op domain parkir: path host dari konfigurasi server ini (temp) dan
            // reloader palsu (tanpa `docker`/Nginx host).
            'NGINX_CONF_PATH' => $this->workDir . '/nginx/sites-available',
            'NGINX_ENABLED_PATH' => $this->workDir . '/nginx/sites-enabled',
            'RAMES_PARKED_NGINX_CONF_PATH' => $this->workDir . '/nginx/sites-available',
            'RAMES_PARKED_NGINX_ENABLED_PATH' => $this->workDir . '/nginx/sites-enabled',
            'PARKED_ROOT' => $this->workDir . '/parked',
            'SSL_WEBROOT' => $this->workDir . '/webroot',
            'LETSENCRYPT_PATH' => $this->workDir . '/letsencrypt',
            'RAMES_PARKED_RELOADER_CLASS' => FakeParkedReloader::class,
            'FAKE_PARKED_RELOAD_LOG' => $this->workDir . '/parked-reload-calls.json',
        ];

        [$cert, $key] = $this->makeCertPair();
        $this->env['AGENT_TLS_CERT'] = $cert;
        $this->env['AGENT_TLS_KEY'] = $key;
    }

    /**
     * Pasangan sertifikat/kunci self-signed di temp (prasyarat mode agent di
     * `config/process.php`) — tidak dipakai untuk koneksi apa pun.
     *
     * @return array{0:string,1:string}
     */
    private function makeCertPair(): array
    {
        $certPath = $this->workDir . '/agent.crt.pem';
        $keyPath = $this->workDir . '/agent.key.pem';

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'rames-agent'], $key, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $key, 825, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem);
        file_put_contents($certPath, (string) $certPem);
        file_put_contents($keyPath, (string) $keyPem);
        chmod($keyPath, 0600);

        return [$certPath, $keyPath];
    }

    protected function tearDown(): void
    {
        GitTestFixture::removeDir($this->workDir);
        // Log worker ditulis ke runtime/logs/deploy/{target}.log (runtime_path tidak
        // bisa di-override lewat env) — bersihkan seperti tes CLI yang lain.
        @unlink($this->root . '/runtime/logs/deploy/' . self::SLUG . '.log');
        @unlink($this->root . '/runtime/logs/deploy/' . DeployWorkerLauncher::AGENT_UPDATE_TARGET . '.log');
        @unlink($this->root . '/runtime/logs/deploy/' . self::PARKED_ID . '.log');
    }

    // ==================================================================
    // template_pull
    // ==================================================================

    public function testTemplatePullRunsHereAndMarksJobDone(): void
    {
        $job = $this->jobStore()->create('template_pull', self::SLUG, ['target' => self::SLUG]);

        $result = $this->worker(self::SLUG, DeployWorkerLauncher::SERVER_OPS[0], '', ['RAMES_JOB_ID' => (string) $job['id']]);

        $this->assertSame(0, $result['code'], 'stderr: ' . $result['stderr']);

        // Image ditarik di **server ini** lewat mekanisme `cli/pull.php` yang sama
        // (runner palsu menggantikan `docker pull`).
        $images = array_column($this->pullCalls(), 'command');
        $this->assertSame(
            array_map(static fn (string $ref): array => ['docker-test', 'pull', $ref], TemplateCatalog::images(
                (new TemplateCatalog($this->root . '/templates'))->find(self::SLUG) ?? []
            )),
            $images,
            'setiap image template ditarik lewat [docker_binary, pull, <ref>]'
        );

        // State pull server ini (jalur lokal yang sama) + job ditutup.
        $run = (new TemplatePullState($this->workDir . '/pull'))->run();
        $this->assertSame('success', $run['result']);
        $this->assertSame('finished', $run['stage']);

        $record = $this->jobStore()->find((string) $job['id']);
        $this->assertSame('done', $record['status']);
        $this->assertNotSame('', (string) $record['finished_at']);

        // Log job = log deploy `{target}.log` dan memuat keluaran pull (dicerminkan).
        $log = (string) file_get_contents($this->root . '/runtime/logs/deploy/' . self::SLUG . '.log');
        $this->assertStringContainsString('mode=template_pull', $log);
        $this->assertStringContainsString('docker pull ' . TemplateCatalog::images((new TemplateCatalog($this->root . '/templates'))->find(self::SLUG) ?? [])[0], $log);
    }

    public function testUnknownSlugFailsFastWithoutPullingAnything(): void
    {
        $job = $this->jobStore()->create('template_pull', 'tidak-ada', ['target' => 'tidak-ada']);

        $result = $this->worker('tidak-ada', 'template_pull', '', ['RAMES_JOB_ID' => (string) $job['id']]);

        $this->assertSame(1, $result['code']);
        $this->assertFileDoesNotExist($this->env['FAKE_TEMPLATE_PULL_CALLS'], 'slug tak dikenal tidak boleh menarik apa pun');

        $record = $this->jobStore()->find((string) $job['id']);
        $this->assertSame('error', $record['status']);
        $this->assertStringContainsString('tidak ditemukan', strtolower((string) $record['error']));

        @unlink($this->root . '/runtime/logs/deploy/tidak-ada.log');
    }

    // ==================================================================
    // self_update
    // ==================================================================

    public function testSelfUpdateRunsTheUpdaterOnThisServer(): void
    {
        $job = $this->jobStore()->create('self_update', DeployWorkerLauncher::AGENT_UPDATE_TARGET, [
            'target' => DeployWorkerLauncher::AGENT_UPDATE_TARGET,
            'update_mode' => 'update',
            'control_plane_version' => AgentVersionGate::CODEBASE_VERSION,
        ]);

        $result = $this->worker(
            DeployWorkerLauncher::AGENT_UPDATE_TARGET,
            DeployWorkerLauncher::AGENT_UPDATE_OP,
            '',
            ['RAMES_JOB_ID' => (string) $job['id']]
        );

        $this->assertSame(0, $result['code'], 'stderr: ' . $result['stderr']);
        $this->assertSame(
            [['preflight'], ['start', 'update', 'tester']],
            $this->selfUpdateCalls(),
            'update dijalankan runner DI server ini (helper container di sana), bukan di control plane'
        );

        $record = $this->jobStore()->find((string) $job['id']);
        $this->assertSame('done', $record['status']);
        $this->assertStringContainsString('self-update', strtolower((string) $record['message']));
    }

    public function testSelfUpdateRollbackModeIsForwarded(): void
    {
        $job = $this->jobStore()->create('self_update', DeployWorkerLauncher::AGENT_UPDATE_TARGET, [
            'update_mode' => 'rollback',
            'control_plane_version' => AgentVersionGate::CODEBASE_VERSION,
        ]);

        $result = $this->worker(
            DeployWorkerLauncher::AGENT_UPDATE_TARGET,
            DeployWorkerLauncher::AGENT_UPDATE_OP,
            '',
            ['RAMES_JOB_ID' => (string) $job['id']]
        );

        $this->assertSame(0, $result['code'], 'stderr: ' . $result['stderr']);
        $this->assertSame([['preflight'], ['start', 'rollback', 'tester']], $this->selfUpdateCalls());
    }

    public function testSelfUpdateRefusesOldControlPlane(): void
    {
        $job = $this->jobStore()->create('self_update', DeployWorkerLauncher::AGENT_UPDATE_TARGET, [
            'update_mode' => 'update',
            'control_plane_version' => '0.0.1',
        ]);

        $result = $this->worker(
            DeployWorkerLauncher::AGENT_UPDATE_TARGET,
            DeployWorkerLauncher::AGENT_UPDATE_OP,
            '',
            ['RAMES_JOB_ID' => (string) $job['id']]
        );

        $this->assertSame(1, $result['code']);
        $this->assertSame([], $this->selfUpdateCalls(), 'control plane terlalu tua ⇒ update tidak dijalankan');

        $record = $this->jobStore()->find((string) $job['id']);
        $this->assertSame('error', $record['status']);
        $this->assertStringContainsString('control plane', strtolower((string) $record['error']));
        $this->assertStringContainsString('0.0.1', (string) $record['error']);
    }

    public function testSelfUpdateIsRefusedOutsideAgentMode(): void
    {
        $job = $this->jobStore()->create('self_update', DeployWorkerLauncher::AGENT_UPDATE_TARGET, [
            'update_mode' => 'update',
            'control_plane_version' => AgentVersionGate::CODEBASE_VERSION,
        ]);

        $result = $this->worker(
            DeployWorkerLauncher::AGENT_UPDATE_TARGET,
            DeployWorkerLauncher::AGENT_UPDATE_OP,
            '',
            ['RAMES_JOB_ID' => (string) $job['id'], 'RAMES_MODE' => 'dashboard']
        );

        $this->assertSame(1, $result['code']);
        $this->assertSame([], $this->selfUpdateCalls(), 'dashboard TIDAK boleh di-update lewat op agen');
        $this->assertStringContainsString('Config', $result['stderr'] . (string) $this->jobStore()->find((string) $job['id'])['error']);
    }

    public function testSelfUpdatePreflightFailureIsReported(): void
    {
        $job = $this->jobStore()->create('self_update', DeployWorkerLauncher::AGENT_UPDATE_TARGET, [
            'update_mode' => 'update',
            'control_plane_version' => AgentVersionGate::CODEBASE_VERSION,
        ]);

        $result = $this->worker(
            DeployWorkerLauncher::AGENT_UPDATE_TARGET,
            DeployWorkerLauncher::AGENT_UPDATE_OP,
            '',
            ['RAMES_JOB_ID' => (string) $job['id'], 'FAKE_SELF_UPDATE_FAIL' => '1']
        );

        $this->assertSame(1, $result['code']);
        $this->assertSame([['preflight']], $this->selfUpdateCalls(), 'preflight gagal ⇒ start() tidak dipanggil');
        $this->assertStringContainsString('Prasyarat', (string) $this->jobStore()->find((string) $job['id'])['error']);
    }

    /** Daftar mode self-update = `UpdateService::MODES` (bukan salinan di worker). */
    public function testSelfUpdateModesMirrorTheService(): void
    {
        $this->assertSame(UpdateService::MODES, ['update', 'rollback']);
    }

    // ==================================================================
    // parked_* (domain parkir di server agent)
    // ==================================================================

    /**
     * Op domain parkir dikenali worker ini dan **payload-nya divalidasi lebih
     * dulu**: tanpa metadata entri, worker gagal dengan pesan jelas dan menandai
     * job `error` — tanpa menyentuh Nginx/certbot host ini.
     */
    public function testParkedOpRejectsIncompletePayloadBeforeTouchingHost(): void
    {
        $op = DeployWorkerLauncher::PARKED_OPS[0]; // parked_nginx_write
        $job = $this->jobStore()->create($op, self::PARKED_ID, ['target' => self::PARKED_ID]);

        $result = $this->worker(self::PARKED_ID, $op, '', ['RAMES_JOB_ID' => (string) $job['id']]);

        $this->assertSame(1, $result['code'], 'payload tanpa domain/mode wajib gagal');

        $stored = $this->jobStore()->find((string) $job['id']);
        $this->assertNotNull($stored);
        $this->assertSame('error', $stored['status']);
        $this->assertStringContainsString('domain', (string) ($stored['error'] ?? ''));
    }

    /**
     * Target op domain parkir wajib id entri (`pd_` + 12 hex) — bentuk lain
     * ditolak sebelum disk disentuh (anti path traversal).
     */
    public function testParkedOpRejectsUnsafeTarget(): void
    {
        $op = DeployWorkerLauncher::PARKED_OPS[1]; // parked_nginx_remove
        $job = $this->jobStore()->create($op, 'pd_tidakaman', ['target' => 'pd_tidakaman']);

        $result = $this->worker('pd_tidakaman', $op, '', ['RAMES_JOB_ID' => (string) $job['id']]);

        $this->assertSame(1, $result['code']);
        $stored = $this->jobStore()->find((string) $job['id']);
        $this->assertNotNull($stored);
        $this->assertSame('error', $stored['status']);
        $this->assertStringContainsString('pd_', (string) ($stored['error'] ?? ''));
    }

    /**
     * Regresi fase 5c: `parked_nginx_remove` **harus** berhasil dengan payload
     * kontraknya sendiri `{target, domain}` — tanpa `parked_mode`/redirect/HTML.
     *
     * Sebelum perbaikan, worker memanggil `ParkedJobPayload::entry()` untuk
     * semua op sehingga setiap hapus gagal "mode entri parkir wajib …" dan
     * `ParkedDomainManager::delete()` entri agent selalu menolak menghapus
     * record ("Gagal menghapus vhost …").
     *
     * Bukti eksekusi nyata: vhost `_parked_{id}.conf` + symlink enabled + berkas
     * konten yang disiapkan di sini **hilang** setelah job (jalur
     * `ParkedNginxOps::remove()` dijalankan), reloader palsu dipanggil, dan job
     * berstatus `done`.
     */
    public function testParkedRemoveDeletesVhostAndMarksJobDone(): void
    {
        $op = 'parked_nginx_remove';
        $domain = 'parkir.example.test';
        $confFile = $this->workDir . '/nginx/sites-available/_parked_' . self::PARKED_ID . '.conf';
        $linkFile = $this->workDir . '/nginx/sites-enabled/_parked_' . self::PARKED_ID . '.conf';
        $contentDir = $this->workDir . '/parked/' . self::PARKED_ID;

        file_put_contents($confFile, "server { listen 80; server_name {$domain}; }\n");
        $this->assertTrue(symlink($confFile, $linkFile));
        mkdir($contentDir, 0777, true);
        file_put_contents($contentDir . '/index.html', "<h1>Parkir</h1>\n");

        $job = $this->jobStore()->create($op, self::PARKED_ID, [
            'target' => self::PARKED_ID,
            'domain' => $domain,
        ]);

        $result = $this->worker(self::PARKED_ID, $op, '', ['RAMES_JOB_ID' => (string) $job['id']]);

        $record = $this->jobStore()->find((string) $job['id']);
        $this->assertNotNull($record);
        $this->assertSame('done', $record['status'], 'stderr: ' . $result['stderr'] . ' / error: ' . $record['error']);
        $this->assertSame(0, $result['code'], 'stderr: ' . $result['stderr']);
        $this->assertStringContainsString('dihapus', (string) $record['message']);

        // Vhost + symlink + konten benar-benar dihapus oleh `ParkedNginxOps::remove()`.
        $this->assertFileDoesNotExist($confFile);
        $this->assertFalse(is_link($linkFile) || file_exists($linkFile), 'symlink enabled ikut dibersihkan');
        $this->assertDirectoryDoesNotExist($contentDir);
        // Reload Nginx host ini dipanggil (palsu di uji — tanpa `docker`).
        $this->assertSame([['reload' => true]], $this->parkedReloadCalls());
        // Log worker menyebut domain yang dihapus (jejak operator).
        $log = (string) file_get_contents($this->root . '/runtime/logs/deploy/' . self::PARKED_ID . '.log');
        $this->assertStringContainsString('parked_nginx_remove untuk ' . $domain, $log);
    }

    /**
     * Op hapus tetap **memvalidasi** `domain`: payload `{target}` saja ditolak
     * sebelum vhost/reloader disentuh (kontrak `ParkedJobPayload::targetOnly()`).
     */
    public function testParkedRemoveWithoutDomainIsRefusedBeforeTouchingHost(): void
    {
        $op = 'parked_nginx_remove';
        $confFile = $this->workDir . '/nginx/sites-available/_parked_' . self::PARKED_ID . '.conf';
        file_put_contents($confFile, "server { listen 80; }\n");

        $job = $this->jobStore()->create($op, self::PARKED_ID, ['target' => self::PARKED_ID]);

        $result = $this->worker(self::PARKED_ID, $op, '', ['RAMES_JOB_ID' => (string) $job['id']]);

        $this->assertSame(1, $result['code']);
        $record = $this->jobStore()->find((string) $job['id']);
        $this->assertNotNull($record);
        $this->assertSame('error', $record['status']);
        $this->assertStringContainsString('domain', strtolower((string) $record['error']));
        $this->assertSame([], $this->parkedReloadCalls(), 'payload cacat ⇒ reload tidak dipanggil');
        $this->assertFileExists($confFile, 'vhost tidak boleh disentuh saat payload cacat');
    }

    /**
     * Regresi fase 5c (temuan Tinggi): `parked_ssl_revoke` **tidak** menulis
     * ulang vhost dan tidak me-reload Nginx — hanya operasi sertifikat.
     *
     * Kontraknya kini sama sempit dengan op hapus (`{target, domain}`), jadi
     * job tanpa `parked_mode`/redirect tetap sah. Bukti eksekusi nyata: berkas
     * `_parked_{id}.conf`, symlink enabled, dan berkas konten yang disiapkan di
     * sini **tetap ada dan byte-identik** sesudah job. Sertifikat tidak ada di
     * direktori LE temp ⇒ certbot dilewati (idempoten), job tetap `done`.
     */
    public function testParkedRevokeLeavesVhostIntactAndMarksJobDone(): void
    {
        $op = 'parked_ssl_revoke';
        $domain = 'parkir.example.test';
        $confFile = $this->workDir . '/nginx/sites-available/_parked_' . self::PARKED_ID . '.conf';
        $linkFile = $this->workDir . '/nginx/sites-enabled/_parked_' . self::PARKED_ID . '.conf';
        $contentDir = $this->workDir . '/parked/' . self::PARKED_ID;
        $vhost = "server { listen 80; server_name {$domain}; root {$contentDir}; }\n";

        file_put_contents($confFile, $vhost);
        $this->assertTrue(symlink($confFile, $linkFile));
        mkdir($contentDir, 0777, true);
        file_put_contents($contentDir . '/index.html', "<h1>Parkir</h1>\n");

        $job = $this->jobStore()->create($op, self::PARKED_ID, [
            'target' => self::PARKED_ID,
            'domain' => $domain,
        ]);

        $result = $this->worker(self::PARKED_ID, $op, '', ['RAMES_JOB_ID' => (string) $job['id']]);

        $record = $this->jobStore()->find((string) $job['id']);
        $this->assertNotNull($record);
        $this->assertSame('done', $record['status'], 'stderr: ' . $result['stderr'] . ' / error: ' . $record['error']);
        $this->assertSame(0, $result['code'], 'stderr: ' . $result['stderr']);
        $this->assertStringContainsString('tidak diubah', (string) $record['message']);

        // Vhost/symlink/konten TIDAK disentuh revoke (bug lama: ditulis ulang).
        $this->assertSame($vhost, (string) file_get_contents($confFile), 'vhost byte-identik sesudah revoke');
        $this->assertTrue(is_link($linkFile), 'symlink enabled tetap ada');
        $this->assertFileExists($contentDir . '/index.html', 'berkas konten tidak dihapus revoke');
        $this->assertSame([], $this->parkedReloadCalls(), 'revoke tidak mengubah config ⇒ tanpa reload');
    }

    /**
     * Op domain parkir hanya berlaku di server agent — dashboard tidak pernah
     * menulis vhost domain parkir (`RAMES_MODE=dashboard` ⇒ job `error`).
     */
    public function testParkedOpsAreRefusedOnControlPlane(): void
    {
        $op = 'parked_nginx_remove';
        $job = $this->jobStore()->create($op, self::PARKED_ID, [
            'target' => self::PARKED_ID,
            'domain' => 'parkir.example.test',
        ]);

        $result = $this->worker(self::PARKED_ID, $op, '', [
            'RAMES_JOB_ID' => (string) $job['id'],
            'RAMES_MODE' => 'dashboard',
        ]);

        $this->assertSame(1, $result['code']);
        $record = $this->jobStore()->find((string) $job['id']);
        $this->assertNotNull($record);
        $this->assertSame('error', $record['status']);
        $this->assertStringContainsString('agent', strtolower((string) $record['error']));
        $this->assertSame([], $this->parkedReloadCalls());
    }

    // ==================================================================
    // Helper
    // ==================================================================

    /**
     * @param array<string,string> $extra
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function worker(string $target, string $mode, string $ref = '', array $extra = []): array
    {
        $argv = [PHP_BINARY, $this->root . '/cli/deploy.php', $target, $mode];
        if ($ref !== '') {
            $argv[] = $ref;
        }
        // Aktor di slot argv[4] (ref selalu terisi lebih dulu) — pola launcher.
        $argv[] = '';
        $argv[] = 'tester';

        $result = (new ProcessRunner())->run($argv, $this->root, 60, array_merge($this->env, $extra));

        return [
            'code' => (int) $result['code'],
            'stdout' => (string) $result['stdout'],
            'stderr' => (string) $result['stderr'],
        ];
    }

    private function jobStore(): AgentJobStore
    {
        return new AgentJobStore($this->workDir . '/jobs');
    }

    /**
     * @return array<int,array{command:array<int,string>,cwd:?string,timeout:int}>
     */
    private function pullCalls(): array
    {
        $path = $this->env['FAKE_TEMPLATE_PULL_CALLS'];
        if (!is_file($path)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<int,array<int,string>>
     */
    private function selfUpdateCalls(): array
    {
        $path = $this->env['FAKE_SELF_UPDATE_LOG'];
        if (!is_file($path)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }

    /**
     * Panggilan reloader Nginx palsu (`FakeParkedReloader`).
     *
     * @return array<int,array<string,mixed>>
     */
    private function parkedReloadCalls(): array
    {
        $path = $this->env['FAKE_PARKED_RELOAD_LOG'];
        if (!is_file($path)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }
}
