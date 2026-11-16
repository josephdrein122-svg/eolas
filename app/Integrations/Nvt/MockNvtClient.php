<?php

namespace App\Integrations\Nvt;

use App\Support\Money;

/**
 * Returns every mocked insurer response for a NewBusinessQuote request.
 * No live NVT call is made, and no bind or purchase action is provided.
 */
class MockNvtClient
{
    /**
     * @param  array<string, mixed>  $request
     * @return list<array<string, string>>
     */
    public function newBusinessQuote(array $request): array
    {
        if (($request['message'] ?? null) !== 'NewBusinessQuote') {
            return [];
        }

        return [
            $this->option('DEMO-N', 'quoted', '900.00', '108.00'),
            $this->option('DEMO-S', 'referred', '950.00', '114.00'),
            $this->option('DEMO-N', 'declined', '700.00', '84.00'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function option(string $insurer, string $status, string $net, string $ipt): array
    {
        return [
            'insurer_code' => $insurer,
            'status' => $status,
            'net' => Money::of($net) ?? '0.00',
            'commission' => '0.00',
            'ipt' => Money::of($ipt) ?? '0.00',
            'fees' => '0.00',
            'discount' => '0.00',
            'total' => Money::sum($net, $ipt),
            'note' => 'Mocked NVT response. This is not an insurer quotation.',
        ];
    }
}
