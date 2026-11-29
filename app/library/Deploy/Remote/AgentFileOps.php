<?php
declare(strict_types=1);

namespace app\library\Deploy\Remote;

use app\library\Agent\AgentError;

/**
 * Operasi berkas container **di server agent** (`/files/*`): validasi bentuk
 * path/nama container sebelum HTTP, envelope respons agent dikembalikan apa
 * adanya supaya UI memetakannya sama dengan jalur lokal.
 *
 * Hasil pemecahan `AgentDeployer` (facade `app\library\Deploy\AgentDeployer`).
 */
final class AgentFileOps extends AgentService
{
    /**
     * Batas besar transfer berkas per respons/permintaan (byte) di jalur agent —
     * satu sumber kontrak ini dengan `AgentFilesController` di agent.
     */
    public const MAX_TRANSFER_BYTES = 67108864; // 64 MiB

    /**
     * Bentuk path absolut yang boleh dikirim ke agent (sudah dinormalkan
     * `PathGuard` control plane): diawali `/`, tanpa baris baru/NUL.
     */
    private const PATH_PATTERN = '#^/[^\r\n\0]*$#';

    /** Bentuk nama entri yang boleh dikirim ke agent (tanpa `/`, tak diawali `-`). */
    private const NAME_PATTERN = '/^[^\r\n\0\/\\\\][^\r\n\0\/\\\\]{0,254}$/';

    /**
     * Daftar isi direktori **di server agent** (`GET /files/list`) — daftar
     * container hidup dan seluruh operasi berkas dijalankan di sana; Docker
     * Engine host control plane tidak pernah disentuh untuk app server agent.
     *
     * Envelope respons agent (`{code:0,data:…}` / `{code:<status>,msg}`)
     * dikembalikan **apa adanya** supaya `FileController` bisa memetakannya ke
     * bentuk UI yang sama dengan jalur lokal (termasuk 409 container berhenti,
     * 413 terlalu besar, 415 biner) — jalur ini bukan tempat kedua yang
     * menerjemahkan galat.
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     * @throws AgentError transport/HTTP ke agent (galat domain agent TIDAK melempar)
     */
    public function fileList(array $app, string $container, string $path): array
    {
        return $this->fileGet('membaca daftar berkas', '/files/list', $app, $container, [
            'path' => $this->assertPath($path),
        ]);
    }

    /**
     * Isi berkas teks **di server agent** (`GET /files/read`).
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     * @throws AgentError
     */
    public function fileRead(array $app, string $container, string $path): array
    {
        return $this->fileGet('membaca berkas', '/files/read', $app, $container, [
            'path' => $this->assertPath($path),
        ]);
    }

    /**
     * Buka aliran unduhan berkas **dari agent** (`GET /files/download`) —
     * byte diteruskan control plane apa adanya, tanpa di-buffer di memori.
     *
     * Jalur ini memakai `AgentClient::openStreamEnvelope()`: galat domain agent
     * (mis. 409 container berhenti, 413 terlalu besar, 404 berkas hilang)
     * dikembalikan di kunci `error` sebagai envelope `{code,msg}` **tanpa**
     * mengalirkan body galat sebagai isi berkas — pemanggil meneruskan `code`-nya
     * ke UI (sama seperti jalur lokal).
     *
     * @param array<string,mixed> $app
     * @return array{status:int,headers:array<string,string>,read:callable():?string,close:callable():void,error:?array<string,mixed>}
     * @throws AgentError transport/konfigurasi server (agent tidak bisa dihubungi)
     */
    public function fileDownload(array $app, string $container, string $path): array
    {
        $id = $this->appId($app);

        return $this->short('mengunduh berkas', fn (): array => $this->ctx->client->openStreamEnvelope('/files/download', [
            'app_id' => $id,
            'container' => $this->assertContainer($container),
            'path' => $this->assertPath($path),
        ]));
    }

    /**
     * Simpan isi berkas teks **di server agent** (`POST /files/write`) — batas
     * 2 MiB editor tetap milik library agent (`TextContent`).
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     * @throws AgentError
     */
    public function fileWrite(array $app, string $container, string $path, string $text): array
    {
        return $this->filePost('menyimpan berkas', '/files/write', $app, $container, [
            'path' => $this->assertPath($path),
            'text' => $text,
        ]);
    }

    /**
     * Buat direktori **di server agent** (`POST /files/mkdir`) — `$target` sudah
     * berupa path absolut hasil `FilesInput::mkdirTarget()` control plane.
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     * @throws AgentError
     */
    public function fileMkdir(array $app, string $container, string $target): array
    {
        return $this->filePost('membuat direktori', '/files/mkdir', $app, $container, [
            'target' => $this->assertPath($target),
        ]);
    }

    /**
     * Ganti nama/pindah path **di server agent** (`POST /files/rename`).
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     * @throws AgentError
     */
    public function fileRename(array $app, string $container, string $from, string $to): array
    {
        return $this->filePost('mengganti nama', '/files/rename', $app, $container, [
            'from' => $this->assertPath($from),
            'to' => $this->assertPath($to),
        ]);
    }

    /**
     * Hapus berkas/folder **di server agent** (`POST /files/delete`).
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     * @throws AgentError
     */
    public function fileDelete(array $app, string $container, string $path): array
    {
        return $this->filePost('menghapus berkas', '/files/delete', $app, $container, [
            'path' => $this->assertPath($path),
        ]);
    }

    /**
     * Pindahkan berkas/folder **di server agent** (`POST /files/move`).
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     * @throws AgentError
     */
    public function fileMove(array $app, string $container, string $path, string $dir, ?string $name = null): array
    {
        $payload = [
            'path' => $this->assertPath($path),
            'dest' => $this->assertPath($dir),
        ];
        if ($name !== null && $name !== '') {
            $payload['name'] = $this->assertName($name);
        }

        return $this->filePost('memindahkan berkas', '/files/move', $app, $container, $payload);
    }

    /**
     * Unggah satu berkas local→container **di server agent** (`POST /files/upload`).
     *
     * Isi berkas dikirim sebagai body mentah **streaming dari disk**
     * (`AgentClient::postFile()`), jadi berkas besar tidak pernah dimuat ke
     * memori worker control plane; field kecil (`app_id`/`container`/`dir`/`name`)
     * di query string.
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     * @throws AgentError
     */
    public function fileUpload(array $app, string $container, string $dir, string $localPath, string $name): array
    {
        $id = $this->appId($app);
        $query = [
            'app_id' => $id,
            'container' => $this->assertContainer($container),
            'dir' => $this->assertPath($dir),
            'name' => $this->assertName($name),
        ];

        return $this->envelope('mengunggah berkas', fn (): array => $this->ctx->client->postFile('/files/upload', $localPath, $query));
    }

    /**
     * Ekstrak arsip **di server agent** (`POST /files/extract`) — proteksi
     * zip-slip tetap milik library agent (`ArchiveGuard`), tidak disalin ke sini.
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     * @throws AgentError
     */
    public function fileExtract(array $app, string $container, string $dir, string $name, ?string $dest = null): array
    {
        $payload = [
            'dir' => $this->assertPath($dir),
            'name' => $this->assertName($name),
        ];
        if ($dest !== null && trim($dest) !== '') {
            $payload['dest'] = $this->assertPath($dest);
        }

        return $this->filePost('mengekstrak arsip', '/files/extract', $app, $container, $payload);
    }

    /**
     * `GET {path}?{query}` endpoint berkas agent + validasi container/path
     * (tanpa I/O) sebelum HTTP apa pun.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     * @throws AgentError
     */
    private function fileGet(string $what, string $path, array $app, string $container, array $query): array
    {
        $id = $this->appId($app);
        $query = ['app_id' => $id, 'container' => $this->assertContainer($container)] + $query;

        return $this->envelope($what, fn (): array => $this->ctx->client->getWithQuery($path, $query));
    }

    /**
     * `POST {path}` endpoint berkas agent + validasi container (tanpa I/O).
     *
     * @param array<string,mixed>  $app
     * @param array<string,mixed>  $payload
     * @return array<string,mixed>
     * @throws AgentError
     */
    private function filePost(string $what, string $path, array $app, string $container, array $payload): array
    {
        $id = $this->appId($app);
        $payload = ['app_id' => $id, 'container' => $this->assertContainer($container)] + $payload;

        return $this->envelope($what, fn (): array => $this->ctx->client->post($path, $payload));
    }

    /**
     * Panggilan pendek yang mengembalikan **envelope berpasangan** agent
     * (`{code:0,data:…}` atau `{code:<status>,msg:…}`) apa adanya.
     *
     * Berbeda dari {@see self::ok()} yang menganggap `code != 0` sebagai galat
     * transport: di jalur berkas, `code` adalah **kode domain** (400/404/409/413/
     * 415/500) yang justru harus diteruskan ke UI supaya bentuk responsnya sama
     * dengan jalur lokal (container berhenti = 409, dst.).
     *
     * @param callable():array $call
     * @return array<string,mixed>
     * @throws AgentError transport/HTTP ke agent
     */
    private function envelope(string $what, callable $call): array
    {
        try {
            $data = $call();
        } catch (AgentError $e) {
            throw new AgentError(
                $this->label() . ': gagal ' . $what . ' di server agent: ' . $this->sanitize($e->getMessage()),
                $e->reason
            );
        }

        if (!is_array($data)) {
            throw AgentError::badResponse($this->label() . ': respons agent bukan JSON objek saat ' . $what . '.');
        }

        return $data;
    }

    /**
     * Path absolut yang boleh masuk query/body agent — validasi control plane
     * (tanpa I/O) **sebelum** HTTP apa pun; agent tetap menormalkan ulang lewat
     * `PathGuard` (pertahanan berlapis).
     *
     * @throws AgentError bentuk path tidak sah
     */
    private function assertPath(string $path): string
    {
        if (preg_match(self::PATH_PATTERN, $path) !== 1) {
            throw new AgentError($this->label() . ': path berkas tidak sah.', AgentError::BAD_RESPONSE);
        }

        return $path;
    }

    /**
     * Nama entri yang boleh dikirim ke agent (tanpa separator, tak diawali `-`).
     *
     * @throws AgentError bentuk nama tidak sah
     */
    private function assertName(string $name): string
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1 || str_starts_with($name, '-')) {
            throw new AgentError($this->label() . ': nama entri berkas tidak sah.', AgentError::BAD_RESPONSE);
        }

        return $name;
    }
}
