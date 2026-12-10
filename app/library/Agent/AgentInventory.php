<?php
declare(strict_types=1);

namespace app\library\Agent;

use app\library\Docker\ComposeDiscovery;
use app\library\Docker\DockerClient;

/**
 * Inventaris project compose **server ini** untuk control plane (fase 3
 * relokasi: memetakan app lama yang masih berjalan ke record app).
 *
 * Sumber data = label compose di Docker Engine server ini
 * ({@see ComposeDiscovery}, satu-satunya pemilik aturan penemuan project:
 * project kosong, project dashboard sendiri — `ComposeDiscovery::EXCLUDED_PROJECTS`,
 * termasuk helper yang berjalan sebagai container `docker run` tanpa label
 * compose — tidak pernah muncul). Read-only: tidak memanggil `docker compose`,
 * tidak menulis apa pun, dan tidak pernah mengembalikan env/secret/token/PEM —
 * hanya metadata project yang sudah ada di label Engine.
 *
 * Batas jumlah project (200) menjaga respons tetap kecil; pemotongan dilaporkan
 * lewat `truncated` supaya pemanggil tahu daftarnya tidak lengkap.
 *
 * `working_dir`/`config_files` **sengaja** ikut walau berupa path host: endpoint
 * ini hanya untuk control plane (admin, lewat CLI `relocate.php inventory`) dan
 * path itu justru yang dipakai operator untuk mencocokkan project dengan app —
 * bukan untuk UI user. Nilai env/secret tetap tidak pernah ikut.
 *
 * Instance karena Engine API dapat disuntikkan (seam uji), pola
 * `AgentDockerController`; tanpa state lintas-request.
 */
final class AgentInventory
{
    /** Batas jumlah project yang dikirim (sisanya ⇒ `truncated: true`). */
    public const MAX_PROJECTS = 200;

    /**
     * Field yang keluar per project — whitelist sempit, bukan salinan baris
     * discovery (yang juga memuat image/service/port; tidak ada yang rahasia,
     * tetapi kontrak inventaris sengaja kecil & stabil).
     *
     * @var array<int,string>
     */
    public const PROJECT_FIELDS = ['project', 'working_dir', 'config_files', 'containers', 'state'];

    private readonly ?DockerClient $docker;

    public function __construct(?DockerClient $docker = null)
    {
        $this->docker = $docker;
    }

    /**
     * Daftar project compose server ini (urut nama project).
     *
     * @param int $limit batas jumlah project (>0, di-cap {@see self::MAX_PROJECTS})
     * @return array{projects:array<int,array{project:string,working_dir:string,config_files:array<int,string>,containers:int,state:string}>,truncated:bool}
     * @throws \RuntimeException Engine tidak bisa dibaca
     */
    public function projects(int $limit = self::MAX_PROJECTS): array
    {
        $limit = max(1, min(self::MAX_PROJECTS, $limit));

        // `apps = []`: inventaris tidak memutuskan bentrok nama app (itu urusan
        // create/claim di control plane) — hanya project yang benar-benar ada.
        $rows = (new ComposeDiscovery($this->docker()))->projects([]);

        $projects = [];
        foreach ($rows as $row) {
            $projects[] = [
                'project' => (string) ($row['project'] ?? ''),
                'working_dir' => (string) ($row['working_dir'] ?? ''),
                'config_files' => array_values(array_map('strval', (array) ($row['config_files'] ?? []))),
                'containers' => (int) ($row['containers'] ?? 0),
                'state' => (string) ($row['state'] ?? ''),
            ];
        }

        return [
            'projects' => array_slice($projects, 0, $limit),
            'truncated' => count($projects) > $limit,
        ];
    }

    private function docker(): DockerClient
    {
        return $this->docker ?? new DockerClient((string) config('deploy.docker_socket', '/var/run/docker.sock'));
    }
}
