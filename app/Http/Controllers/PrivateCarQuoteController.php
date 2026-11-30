<?php

namespace App\Http\Controllers;

use App\Enums\RecordStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\Quotation;
use App\Models\UnderwriterContact;
use App\Models\User;
use App\Services\Insurance\AllSportNewBusinessDocuments;
use App\Services\Intelligence\VerifiedUnderwriterStatistics;
use App\Services\Motor\MotorListOptions;
use App\Services\Motor\MotorRiskCatalogue;
use App\Services\Motor\MotorRiskProfile;
use App\Services\Motor\MotorRiskRecorder;
use App\Services\Motor\PrivateCarMarketJourney;
use App\Services\Motor\PrivateCarVersionComparison;
use App\Services\Motor\PrivateCarWorkflow;
use App\Services\Quotes\PrivateCarContinuation;
use App\Services\Quotes\PrivateCarInterventionQueue;
use App\Services\Quotes\PrivateCarRequote;
use App\Services\Rating\PrivateCarQuoteChannel;
use App\Services\Underwriting\InsurerDocumentSelection;
use App\Services\Underwriting\SubmissionEvidence;
use App\Services\Underwriting\UnderwriterEmailDraft;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;

class PrivateCarQuoteController extends Controller
{
    /**
     * @var array<string, string>
     */
    public const SECTIONS = [
        'overview' => 'Risk Overview',
        'vehicle' => 'Vehicle & Drivers',
        'requote' => 'Re-quote',
        'history' => 'History',
        'comparison' => 'Market Comparison',
        'intelligence' => 'Underwriter Intelligence',
        'submissions' => 'Submissions',
        'responses' => 'Responses & Terms',
        'recommendation' => 'Customer Recommendation',
        'documents' => 'Documents',
        'communications' => 'Communications',
        'activity' => 'Activity',
    ];

    public function queue(PrivateCarInterventionQueue $queue): View
    {
        $brandId = Context::get('brand_id');
        $brand = is_string($brandId) ? Brand::query()->find($brandId) : null;
        abort_unless($brand instanceof Brand && $queue->online($brand), 404);

        return view('quotations.intervention', [
            'groups' => $queue->groups($brand),
            'counts' => $queue->counts($brand),
        ]);
    }

    public function continuation(Quotation $quotation, PrivateCarContinuation $continuation): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()->hasPermission('quotes.create'), 403);

        $url = $continuation->issue($quotation);

        return redirect()
            ->route('quotations.show', ['quotation' => $quotation, 'section' => 'history'])
            ->with('continuation_url', $url);
    }

    public function workspace(Quotation $quotation, MotorRiskCatalogue $catalogue, PrivateCarWorkflow $workflow, PrivateCarVersionComparison $comparison, MotorListOptions $lists): View
    {
        $quotation->loadMissing(['customer', 'product', 'latestVersion', 'brand']);
        $mode = $quotation->brand ? $workflow->mode($quotation->brand) : 'underwriter_panel';
        $sections = self::SECTIONS;
        $marketJourney = app(PrivateCarMarketJourney::class);
        $market = $marketJourney->enabled($quotation) ? $marketJourney->present($quotation) : null;

        if ($market !== null) {
            $sections = ['overview' => $sections['overview'], 'market' => 'Sale journey'] + $sections;
        }

        if ($mode === 'online') {
            unset($sections['submissions'], $sections['responses'], $sections['recommendation'], $sections['intelligence']);
        }
        $proposal = $quotation->latestVersion?->proposal_data ?? [];
        $profile = MotorRiskProfile::fromProposal('private_car', $proposal);
        $section = request()->string('section')->toString();

        return view('quotations.private-car', [
            'quotation' => $quotation,
            'section' => array_key_exists($section, $sections) ? $section : 'overview',
            'sections' => $sections,
            'workflow' => $mode,
            'fields' => $this->fields($quotation, $catalogue, $lists),
            'profile' => $profile,
            'completeness' => $profile->completeness($catalogue),
            'catalogue' => $catalogue,
            'enquiry' => is_array($proposal['private_car_price_enquiry'] ?? null) ? $proposal['private_car_price_enquiry'] : null,
            'assessment' => app(UnderwriterEmailDraft::class)->assess($quotation),
            'submissions' => $quotation->underwriterSubmissions()->with(['organisation.appetites.product', 'contact', 'assignee', 'responses', 'version'])->latest()->get(),
            'summaries' => $quotation->quotationSummaries()->with(['response.submission.organisation', 'response.submission.contact'])->latest()->get(),
            'underwriterContacts' => UnderwriterContact::query()
                ->with('organisation')
                ->where('status', RecordStatus::Active)
                ->whereHas('organisation', fn ($query) => $query->where('status', RecordStatus::Active)->whereHas('products', fn ($products) => $products->where('code', 'private_car')))
                ->orderBy('name')
                ->get(),
            'evidence' => app(SubmissionEvidence::class)->recorded(),
            'historicalIntelligence' => app(VerifiedUnderwriterStatistics::class)->forQuotation($quotation),
            'canReadEmailEvidence' => auth()->user()->hasPermission('email_intelligence.view'),
            'activities' => Activity::query()
                ->where('subject_type', Quotation::class)
                ->where('subject_id', $quotation->id)
                ->latest('occurred_at')
                ->limit(20)
                ->get(),
            'versions' => $quotation->versions()->reorder()->orderBy('version_number')->get(),
            'comparison' => $comparison->between($quotation),
            'market' => $market,
            'quoteFiles' => $section === 'documents'
                ? $quotation->documents()->with('uploader')->latest()->get()
                : collect(),
            'saleDocuments' => $section === 'documents'
                ? app(AllSportNewBusinessDocuments::class)->present(
                    $quotation->policy,
                    request()->string('doc')->toString() ?: null,
                    request()->string('state')->toString() ?: null,
                    request()->string('q')->toString() ?: null,
                )
                : null,
        ]);
    }

    public function update(Request $request, Quotation $quotation, MotorRiskCatalogue $catalogue, MotorRiskRecorder $recorder, PrivateCarRequote $requote, MotorListOptions $lists): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()->hasPermission('quotes.create'), 403);
        abort_unless($quotation->product?->code === 'private_car', 404);

        $rules = ['drivers' => ['nullable', 'array', 'max:4']];
        $rules['drivers.*.name'] = ['nullable', 'string', 'max:80'];
        $rules['drivers.*.first_name'] = ['nullable', 'string', 'max:40'];
        $rules['drivers.*.surname'] = ['nullable', 'string', 'max:40'];
        $rules['drivers.*.date_of_birth'] = ['nullable', 'date'];

        foreach ($this->fields($quotation, $catalogue, $lists) as $field) {
            $rules['risk.'.$field['name']] = $field['rules'];
        }

        $validated = $request->validate($rules);
        $values = is_array($validated['risk'] ?? null) ? $validated['risk'] : [];
        $drivers = is_array($validated['drivers'] ?? null) ? $validated['drivers'] : [];
        $choice = $request->string('additional_driver_choice')->toString();
        $driverChoice = in_array($choice, ['yes', 'no'], true) ? $choice : null;
        $removeDrivers = $request->boolean('remove_additional_drivers');

        if ($request->input('intent') === 'version') {
            $requote->store($quotation, $values, $drivers, $driverChoice, $removeDrivers);

            return redirect()
                ->route('quotations.show', ['quotation' => $quotation, 'section' => 'overview'])
                ->with('status', 'A new quote version was saved. The earlier answers and any underwriter replies are still on the quotation. No insurer was contacted.');
        }

        $recorder->save($quotation, $values, $drivers, $driverChoice, $removeDrivers);

        return redirect()
            ->route('quotations.show', ['quotation' => $quotation, 'section' => 'overview'])
            ->with('status', 'Risk details saved. No insurer was contacted and the quotation total was not changed.');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fields(Quotation $quotation, MotorRiskCatalogue $catalogue, MotorListOptions $lists): array
    {
        $quotation->loadMissing('brand');
        $fields = $catalogue->fields('private_car');

        if (! $quotation->brand instanceof Brand) {
            return $fields;
        }

        $lists->preload($quotation->brand, $fields);

        return array_values(array_filter(array_map(
            fn (array $field): array => $lists->apply($quotation->brand, $field),
            $fields,
        ), fn (array $field): bool => ($field['requires_provider_field'] ?? false) !== true || ($field['field_list'] ?? false) === true));
    }

    public function enquire(Quotation $quotation, PrivateCarQuoteChannel $channel): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()->hasPermission('quotes.create'), 403);

        $result = $channel->enquire($quotation);

        return redirect()
            ->route('quotations.show', ['quotation' => $quotation, 'section' => 'overview'])
            ->with('status', $result['reason']);
    }

    public function storeInsurerDocuments(Request $request, Quotation $quotation, InsurerDocumentSelection $selection): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);
        abort_unless($quotation->brand?->code === 'HBR' && $quotation->product?->code === 'private_car', 404);

        $validated = $request->validate([
            'document_ids' => ['required', 'array', 'min:1'],
            'document_ids.*' => ['required', 'ulid'],
        ], [
            'document_ids.required' => 'Select at least one insurer document.',
            'document_ids.min' => 'Select at least one insurer document.',
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $documents = $selection->issue($quotation, $validated['document_ids'], $user);

        return redirect()
            ->route('quotations.show', ['quotation' => $quotation, 'section' => 'overview'])
            ->with('status', $documents->count().' insurer '.($documents->count() === 1 ? 'document' : 'documents').' stored on this quotation. Nothing was emailed.');
    }
}
