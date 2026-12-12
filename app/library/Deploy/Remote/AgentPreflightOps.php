<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Agent\AgentArtifactPackager;
use app\library\Agent\AgentError;
use app\library\Deploy\ComposeSource;
use RuntimeException;

/**
 * Preflight prasyarat server agent **sebelum** efek samping di control plane:
 * direktori config Nginx writable (`POST /nginx/check`) dan ketersediaan nama app
 * (`POST /apps/check`).
 *
 * Hasil pemecahan `AgentDeployer` (facade `app\library\Deploy\AgentDeployer`):
 * seluruh I/O ke agent lewat `AgentClient`, tanpa state lintas-pemakaian.
 */
final class AgentPreflightOps extends AgentService
{
    /**
     * Preflight prasyarat tulis config Nginx **di server agent**
     * (`POST /nginx/check`): agent memakai `NginxConfigGenerator::ensureWritable()`
     * miliknya sendiri. Direktori Nginx host control plane **tidak pernah**
     * diperiksa (dulu itu justru sumber kesalahan: app remote "lolos" karena
     * host ini writable, padahal vhost-nya dibuat di server lain).
     *
     * Endpoint ini sengaja **bukan** job: `DeployerInterface::ensureWritable()`
     * tidak membawa konteks app, sedangkan `POST /jobs` selalu butuh app
     * (proyeksi + log per-app). Pemeriksaan ini read-only dan ≤30 s, jadi tidak
     * ada pekerjaan panjang yang perlu di-spawn.
     *
     * @throws AgentError          transport/HTTP ke agent
     * @throws RuntimeException    server agent tanpa `domain` (kontrak F2 §5)
     */
    public function ensureWritable(): void
    {
        AgentNginxSslOps::assertDomainBase($this->ctx->server);

        try {
            $this->ctx->client->post('/nginx/check', []);
        } catch (AgentError $e) {
            throw new AgentError(
                $this->label() . ': prasyarat direktori Nginx server agent tidak terpenuhi: '
                . $this->sanitize($e->getMessage()),
                $e->reason
            );
        }
    }

    /**
     * Preflight ketersediaan nama app **di server agent** (`POST /apps/check`) —
     * dipakai `CreateDeployController::createAndDeploy()` **sebelum** record app ditulis di
     * control plane.
     *
     * Tanpa preflight ini nama yang bentrok dengan data tak dikenal di server itu
     * baru ditolak saat materialisasi artefak (`AgentArtifactMaterializer`), yaitu
     * **sesudah** record app ada di control plane — user melihatnya sebagai
     * "deploy gagal" padahal app itu tidak pernah bisa dibuat. Guard di jalur job
     * (`ensureOwnedDir()`/`dropStaleDir()`) tetap dipertahankan; endpoint ini hanya
     * memindahkan penolakannya ke depan.
     *
     * Payload sempit `{id,name}` + `repo_url` **hanya** bila app ini app repo
     * (`source` git/repo, bukan template, `repo_url` terisi) — predikat yang sama
     * dengan {@see \app\library\Agent\AgentArtifactMaterializer} saat memutuskan
     * clone. Field lain (`env`, `ssh_key`, token, kredensial) **tidak pernah**
     * ikut; agent memakai `repo_url` semata-mata untuk membandingkan remote
     * checkout yang sudah ada di sana (read-only), sehingga app repo hasil deploy
     * lama tidak dilaporkan "bentrok" hanya karena direktori itu tanpa penanda.
     *
     * Kontrak jawaban agent: `available=false` (state `blocked`) ⇒
     * **RuntimeException** yang menyebut server, nama app, tindakan yang bisa
     * ditempuh, dan pesan dari agent (pesan itu dibuat library kita sendiri,
     * bukan input user). `available=true` (state `free`/`owned`/`stale`) ⇒ kembali
     * tanpa efek samping — state `stale` tetap aman karena
     * `AgentArtifactMaterializer::dropStaleDir()` membuangnya saat job benar-benar
     * datang.
     *
     * **Fail-closed untuk respons yang tak terbaca** (Fix R-3): pada respons 2xx,
     * `available` **wajib** boolean. Absen/`0`/`"false"`/`null` ⇒ `AgentError`
     * (`bad_response`) ber-label + pesan aksi — **tidak** dilewati, sebab preflight
     * yang diam-diam dilewati mengembalikan persis masalah yang ingin dicegah
     * ("deploy gagal" sesudah record app lahir).
     *
     * **Degradasi yang disengaja**: agent versi lama belum punya endpoint ini ⇒
     * HTTP 404 (`AgentError::NOT_FOUND`) **dilewati**, bukan digagalkan. Create app
     * yang sebelumnya jalan tidak boleh mati hanya karena control plane lebih dulu
     * di-update; guard di jalur job tetap berlaku di sana. Galat lain
     * (transport/TLS/5xx) **tidak** dilewati — create dibatalkan karena
     * ketersediaan namanya tidak bisa dipastikan.
     *
     * @param array<string,mixed> $app
     * @throws AgentError       agent tidak bisa dihubungi, jawabannya tak terbaca,
     *                          atau responsnya cacat (selain 404)
     * @throws RuntimeException nama app tidak bisa dipakai di server agent itu
     */
    public function assertAppTargetAvailable(array $app): void
    {
        $appId = $this->appId($app);
        $name = trim((string) ($app['name'] ?? ''));

        $payload = ['id' => $appId, 'name' => $name];
        $repoUrl = self::repoUrlForPreflight($app);
        if ($repoUrl !== '') {
            $payload['repo_url'] = $repoUrl;
        }

        try {
            $result = $this->ctx->client->post('/apps/check', ['app' => $payload]);
        } catch (AgentError $e) {
            if ($e->reason === AgentError::NOT_FOUND) {
                return;
            }

            throw new AgentError(
                $this->label() . ': tidak bisa memastikan ketersediaan nama app di server agent ini: '
                . $this->sanitize($e->getMessage()),
                $e->reason
            );
        }

        $available = $result['available'] ?? null;
        if (!is_bool($available)) {
            // Fail-closed: preflight yang dilewati tanpa alasan = "deploy gagal"
            // sesudah record app dibuat, persis yang dicegah endpoint ini.
            throw new AgentError(
                $this->label() . ': agent tidak mengembalikan status ketersediaan nama app yang bisa dibaca — '
                . 'perbarui/periksa agent itu lalu coba lagi.',
                AgentError::BAD_RESPONSE
            );
        }

        if ($available) {
            return;
        }

        $note = trim((string) ($result['message'] ?? ''));
        throw new RuntimeException(
            $this->label() . ': nama app "' . $this->sanitize($name) . '" tidak bisa dipakai di server agent itu. '
            . 'Pindahkan/hapus direktori app itu di server tersebut, atau pakai nama app lain, lalu deploy ulang.'
            . ($note !== '' ? ' Catatan dari server agent: ' . $this->sanitize($note) : '')
        );
    }

    /**
     * `repo_url` yang boleh ikut payload preflight — predikat **sama** dengan
     * `AgentArtifactMaterializer::repoUrlOf()` yang memutuskan clone di agent
     * (app git/repo, bukan app template). Selain itu `''` (tidak dikirim).
     *
     * @param array<string,mixed> $app
     */
    private static function repoUrlForPreflight(array $app): string
    {
        if (!ComposeSource::isGit($app) || AgentArtifactPackager::templateSlug($app) !== '') {
            return '';
        }

        return is_scalar($app['repo_url'] ?? null) ? trim((string) $app['repo_url']) : '';
    }
}
