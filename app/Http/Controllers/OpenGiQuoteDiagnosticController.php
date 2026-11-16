<?php

namespace App\Http\Controllers;

use App\Models\MotorQuoteAttempt;
use App\Models\Quotation;
use App\Services\Motor\OpenGiQuoteDiagnostics;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class OpenGiQuoteDiagnosticController extends Controller
{
    public function __invoke(Request $request, Quotation $quotation, MotorQuoteAttempt $attempt, OpenGiQuoteDiagnostics $diagnostics): Response
    {
        $this->authorize('view', $quotation);
        abort_unless($request->user()?->hasPermission('integrations.uat-rate') === true, 403);
        abort_unless($attempt->quotation_id === $quotation->id, 404);
        $redacted = $request->boolean('redacted');
        $filename = $quotation->reference.'-attempt-'.$attempt->attempt_number.($redacted ? '-redacted' : '').'.txt';

        return response($diagnostics->report($quotation, $attempt, $redacted), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
