<?php

namespace App\Services\Organisation;

use Illuminate\Support\Facades\DB;

/**
 * Marks the Private Car quotation created while checking the workspace.
 * A matching reference alone is not enough: the customer email must match too.
 */
class DemonstrationRecord
{
    public const REFERENCE = 'QTE-HBR-000001';

    public const EMAIL = 'owen.blake@example.com';

    public function markWorkspaceCheck(): void
    {
        $quotation = DB::table('quotations')->where('reference', self::REFERENCE)->first();

        if ($quotation === null) {
            return;
        }

        $customer = DB::table('customers')->where('id', $quotation->customer_id)->first();

        if ($customer === null || $customer->email !== self::EMAIL) {
            return;
        }

        $version = DB::table('quote_versions')
            ->where('quotation_id', $quotation->id)
            ->orderByDesc('version_number')
            ->first();

        if ($version === null) {
            return;
        }

        $proposal = json_decode((string) $version->proposal_data, true);
        $proposal = is_array($proposal) ? $proposal : [];
        $proposal['sample_record'] = true;
        $proposal['sample_note'] = 'Created while checking the Private Car workspace. Not a genuine customer enquiry.';

        DB::table('quote_versions')->where('id', $version->id)->update([
            'proposal_data' => json_encode($proposal),
            'updated_at' => now(),
        ]);
    }
}
