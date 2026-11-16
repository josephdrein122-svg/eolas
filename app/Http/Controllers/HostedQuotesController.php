<?php

namespace App\Http\Controllers;

use App\Integrations\HostedQuotes\HostedQuotesAccountRecords;
use App\Integrations\HostedQuotes\HostedQuotesClient;
use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\HostedQuotes\HostedQuotesException;
use App\Integrations\HostedQuotes\HostedQuotesRatingAdapter;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Models\HostedQuoteScheme;
use App\Services\Home\HomeMappingReadiness;
use App\Services\Motor\MotorEnumerationCatalogue;
use App\Services\Motor\MotorEnumerationRetrieval;
use App\Services\Motor\MotorFieldMap;
use App\Services\Motor\MotorListRequestPreview;
use App\Services\Motor\MotorQuotePreparation;
use App\Services\Motor\MotorRatingReadiness;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class HostedQuotesController extends Controller
{
    public function show(
        Request $request,
        HostedQuotesSettings $settings,
        HostedQuotesRatingAdapter $rating,
        HomeMappingReadiness $mapping,
        MotorEnumerationCatalogue $enumerations,
        HostedQuotesEnumerationService $storedLists,
        MotorQuotePreparation $motor,
        MotorRatingReadiness $ratingReadiness,
        MotorFieldMap $fields,
        MotorListRequestPreview $preview,
        HostedQuotesAccountRecords $records,
    ): View {
        abort_unless($request->user()->hasPermission('integrations.view'), 403);
        $brand = $request->user()->currentBrand;
        $sharedAccount = $brand !== null && $settings->accountKey($brand) !== null;

        return view('integrations.hosted-quotes', [
            'brand' => $brand,
            'sharedAccount' => $sharedAccount,
            'environment' => $settings->environment(),
            'requestorConfigured' => $brand !== null && $settings->requestorId($brand) !== '',
            'brokerReferenceConfigured' => $brand !== null && $settings->brokerReference($brand) !== '',
            'externalCalls' => $settings->externalCallsAuthorised(),
            'blockers' => $brand !== null ? $rating->blockers($brand) : [],
            'schemaGaps' => $mapping->missingSchema(),
            'lists' => $brand === null
                ? collect()
                : $records->lists($brand)->with('values')->orderBy('ogi_product')->orderBy('list_name')->get(),
            'schemes' => ($brand === null
                ? collect()
                : $records->schemes($brand)->orderBy('scheme_reference')->get())
                ->filter(fn (HostedQuoteScheme $scheme): bool => ($scheme->metadata['source'] ?? '') !== 'provider')
                ->values(),
            'providerSchemes' => ($brand === null
                ? collect()
                : $records->schemes($brand)->where('status', 'active')->orderBy('vt')->get())
                ->filter(fn (HostedQuoteScheme $scheme): bool => ($scheme->metadata['source'] ?? '') === 'provider')
                ->values(),
            'motorLists' => $brand !== null ? $enumerations->status($brand, $storedLists) : [],
            'retrievalQueue' => $brand !== null ? $enumerations->retrievalQueue($brand, $storedLists) : [],
            'motorChecklist' => $brand !== null ? $motor->checklist($brand) : [],
            'motorReadiness' => $brand !== null ? $ratingReadiness->present($brand) : null,
            'motorFields' => $fields->rows(),
            'enumerationRetrieval' => $settings->enumerationRetrievalAuthorised(),
            'listPreview' => $brand !== null ? $preview->forList($brand, 'UQR08') : null,
            'pendingPreviews' => $brand !== null
                ? array_map(fn (string $name): array => $preview->forList($brand, $name), $enumerations->pendingRetrievals())
                : [],
            'canManage' => $request->user()->hasPermission('integrations.manage'),
            'requestorSetting' => $brand !== null ? $settings->requestorSetting($brand) : null,
        ]);
    }

    public function retrieveMotorEnumerations(Request $request, MotorEnumerationRetrieval $retrieval, MotorEnumerationCatalogue $catalogue): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('integrations.manage'), 403);
        $brand = $request->user()->currentBrand;
        abort_unless($brand !== null, 404);
        $validated = $request->validate([
            'list_name' => ['required', 'string', Rule::in($catalogue->names())],
        ]);
        $result = $retrieval->retrieve($brand, $validated['list_name']);

        return back()->with('status', $result['reason'] ?? 'Motor list values were stored.');
    }

    public function refreshFixtures(Request $request, HostedQuotesEnumerationService $enumerations): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('integrations.manage'), 403);
        $brand = $request->user()->currentBrand;
        abort_unless($brand !== null, 404);

        $enumerations->importRecordedFixtures($brand);

        return back()->with('status', 'Recorded Open GI fixtures were stored. No external request was sent.');
    }

    public function authorisedMotorListNames(
        Request $request,
        HostedQuotesClient $client,
        HostedQuotesEnumerationService $enumerations,
    ): RedirectResponse {
        abort_unless($request->user()->hasPermission('integrations.manage'), 403);
        $brand = $request->user()->currentBrand;
        abort_unless($brand !== null, 404);

        try {
            $xml = $client->getListNames($brand, 'Motor');
            $enumerations->storeVerifiedListNames($brand, 'Motor', $xml);
        } catch (HostedQuotesException $exception) {
            return back()->with('status', $exception->getMessage());
        }

        return back()->with('status', 'Motor list names were stored from Open GI.');
    }
}
