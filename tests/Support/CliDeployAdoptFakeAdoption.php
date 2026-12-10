<?php
declare(strict_types=1);

namespace Tests\Support;

/**
 * Adopsi tiruan untuk subproses `cli/deploy.php` (seam `RAMES_ADOPTION_CLASS`,
 * pola `RAMES_BACKUP_RUNNER_CLASS`): meniru hasil `AgentAdoption::adopt()` saat
 * Engine tidak terbaca — **tanpa** menyentuh Docker/Engine nyata.
 *
 * Berada di berkas sendiri (PSR-4 `Tests\Support\`) supaya dapat di-autoload
 * proses worker yang menjalankan `vendor/autoload.php`.
 */
final class CliDeployAdoptFakeAdoption
{
    /** @var array<int,array<string,mixed>> */
    public array $calls = [];

    /**
     * @param array<string,mixed> $app
     * @param array<string,mixed> $artifacts
     * @return array{observed:bool,status:?string,message:string,containers:?array,host_ports:?array}
     */
    public function adopt(array $app, array $artifacts = []): array
    {
        $this->calls[] = ['app' => $app, 'artifacts' => $artifacts];

        return [
            'observed' => false,
            'status' => 'running',
            'message' => 'App diadopsi (uji); Engine tidak dibaca.',
            'containers' => null,
            'host_ports' => null,
        ];
    }
}
