<?php
declare(strict_types=1);

namespace app\library\Agent;

/**
 * Draf job app yang **sudah tervalidasi** (`POST /jobs` jalur app) — hasil
 * {@see AgentJobRequestService::prepare()}, dieksekusi
 * {@see AgentJobRequestService::start()}.
 *
 * Objek ini hanya hidup selama satu request (tidak di-cache, tidak statik):
 * nilainya adalah hasil validasi payload + perakitan `jobPayload` yang nanti
 * dicatat {@see AgentJobStore}. Proyeksi app tetap dilakukan controller
 * (`AgentAppProjection::upsert()`) di antara kedua langkah itu supaya urutan
 * efek samping tidak berubah.
 */
final class AgentJobDraft
{
    /**
     * @param array<string,mixed> $app        dokumen app dari payload (belum diproyeksikan)
     * @param array<string,mixed> $artifacts  artefak tervalidasi (`AgentArtifactMaterializer::validate()`)
     * @param array<string,mixed> $jobPayload payload job yang dicatat (whitelist, tanpa rahasia)
     */
    public function __construct(
        public readonly string $op,
        public readonly string $appId,
        public readonly array $app,
        public readonly array $artifacts,
        public readonly string $ref,
        public readonly string $actorId,
        public readonly array $jobPayload,
    ) {
    }
}
