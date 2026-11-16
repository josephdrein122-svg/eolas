<?php

namespace App\Services\Ingestion;

interface ProductIngestion
{
    public function code(): string;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function proposal(array $payload): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    public function vehicleAttributes(array $payload): ?array;

    public function submitsToBrooms(): bool;
}
