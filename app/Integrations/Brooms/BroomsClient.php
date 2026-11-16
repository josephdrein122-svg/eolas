<?php

namespace App\Integrations\Brooms;

interface BroomsClient
{
    /**
     * @return array{status: string, missing: list<string>, response: array{result: string, status: string, policy_reference: string}, redacted_request: string}
     */
    public function submit(string $xml): array;
}
