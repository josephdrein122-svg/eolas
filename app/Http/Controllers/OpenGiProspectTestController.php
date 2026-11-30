<?php

namespace App\Http\Controllers;

use App\Integrations\OpenGi\OpenGiHistoryLookup;
use App\Integrations\OpenGi\OpenGiProspectLookup;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OpenGiProspectTestController extends Controller
{
    public function create(
        Request $request,
        OpenGiHistoryLookup $history
    ): View {
        abort_unless(
            $request->user()?->hasPermission('integrations.manage') === true,
            403
        );

        return $this->render($history, [
            'broker_ref' => strtoupper(
                trim((string) $request->query('broker_ref', 'TEAX001'))
            ),
            'policy_ref' => strtoupper(
                trim((string) $request->query('policy_ref', 'TEAX001PC1'))
            ),
        ]);
    }

    public function testExport(
        Request $request,
        OpenGiHistoryLookup $history,
        OpenGiProspectLookup $lookup,
    ): View {
        abort_unless(
            $request->user()?->hasPermission('integrations.manage') === true,
            403
        );

        abort_unless(app()->environment('local', 'testing'), 403);

        $data = $request->validate([
            'broker_ref' => [
                'required',
                'string',
                'max:30',
                'regex:/^[A-Za-z0-9-]+$/',
            ],
            'policy_ref' => [
                'required',
                'string',
                'max:40',
                'regex:/^[A-Za-z0-9-]+$/',
            ],
            'intent' => [
                'required',
                'in:preview,send',
            ],
            'confirm_send' => [
                'sometimes',
                'accepted',
            ],
        ]);

        $brokerRef = strtoupper(trim($data['broker_ref']));
        $policyRef = strtoupper(trim($data['policy_ref']));

        $xml = $lookup->xml($brokerRef, $policyRef);
        $result = null;
        $error = null;

        if ($data['intent'] === 'send') {
            if (config('integrations.providers.open_gi_export_test.enabled') !== true) {
                $error = 'Live export testing is disabled.';
            } elseif (! $request->boolean('confirm_send')) {
                $error = 'Confirm the test request before sending.';
            } else {
                $lookupResult = $lookup->lookup($brokerRef, $policyRef, true);
                $result = [
                    'called' => true,
                    'branch' => $lookupResult['branch'] ?? $lookup->branch(),
                    'action' => 'export-apm',
                    'response' => $lookupResult['raw'] ?? '',
                ];

                if (($lookupResult['ok'] ?? false) !== true) {
                    $error = (string) ($lookupResult['message'] ?? 'The Open GI export request failed.');
                }
            }
        }

        return $this->render($history, [
            'broker_ref' => $brokerRef,
            'policy_ref' => $policyRef,
            'request_xml' => $xml,
            'result' => $result,
            'lookupError' => $error,
        ]);
    }

    private function render(
        OpenGiHistoryLookup $history,
        array $extra = []
    ): View {
        return view('integrations.open-gi-test', array_merge([
            'history' => $history->report(),
            'prospectBranch' => (string) config(
                'integrations.providers.open_gi_interchange.branch'
            ),
            'lookupBranch' => (string) config('integrations.providers.open_gi_lookup.branch'),
            'broker_ref' => 'TEAX001',
            'policy_ref' => 'TEAX001PC1',
            'request_xml' => null,
            'result' => null,
            'lookupError' => null,
            'exportEnabled' => config(
                'integrations.providers.open_gi_export_test.enabled'
            ) === true,
        ], $extra));
    }
}
