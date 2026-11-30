<?php

namespace App\Http\Controllers;

use App\Enums\ESignPackStatus;
use App\Enums\QuoteStatus;
use App\Enums\QuoteWorkflowState;
use App\Http\Requests\StoreQuotationRequest;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\Insurer;
use App\Models\InsurerInstruction;
use App\Models\Product;
use App\Models\Quotation;
use App\Services\Insurance\QuotationService;
use App\Services\Motor\MotorListOptions;
use App\Services\Motor\MotorRiskCatalogue;
use App\Services\Motor\PrivateCarVersionComparison;
use App\Services\Motor\PrivateCarWorkflow;
use App\Services\Quotes\PublicQuoteJourney;
use App\Services\Sales\CustomerOfferGate;
use App\Support\Money;
use App\Support\PageSize;
use App\Support\PaymentTerms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;

class QuotationController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Quotation::class);
        $sortable = ['reference' => 'reference', 'status' => 'status', 'created_at' => 'created_at'];
        $sort = $sortable[$request->string('sort')->toString()] ?? 'created_at';
        $direction = $request->string('dir')->toString() === 'asc' ? 'asc' : 'desc';

        $quotations = Quotation::query()
            ->with(['customer', 'product', 'latestVersion', 'currentSelection'])
            ->when($request->filled('q'), function ($query) use ($request): void {
                $term = '%'.$request->string('q')->toString().'%';
                $compact = '%'.preg_replace('/\s+/', '', $request->string('q')->toString()).'%';
                $query->where(function ($query) use ($term, $compact): void {
                    $query->where('reference', 'like', $term)
                        ->orWhere('source_website', 'like', $term)
                        ->orWhereHas('customer', fn ($customer) => $customer->where('display_name', 'like', $term))
                        ->orWhereHas('customer.addresses', function ($address) use ($term, $compact): void {
                            $address->where('postcode', 'like', $term)
                                ->orWhereRaw("replace(postcode, ' ', '') like ?", [$compact]);
                        })
                        ->orWhereHas('versions', fn ($version) => $version->where('proposal_data->aggregator->reference', 'like', $term))
                        ->orWhereHas('currentSelection', fn ($selection) => $selection->where('insurer_name', 'like', $term));
                });
            })
            ->when($request->filled('insurer'), function ($query) use ($request): void {
                $query->whereHas('currentSelection', fn ($selection) => $selection->where('insurer_name', 'like', '%'.$request->string('insurer')->toString().'%'));
            })
            ->when($request->filled('quoted_on'), function ($query) use ($request): void {
                $query->whereDate('created_at', $request->date('quoted_on'));
            })
            ->when($request->filled('status'), function ($query) use ($request): void {
                $status = $request->string('status')->toString();

                if (str_starts_with($status, 'workflow:')) {
                    $query->where('workflow_state', substr($status, 9));
                } else {
                    $query->where('status', $status);
                }
            })
            ->when($request->string('esign')->toString() === 'awaiting', function ($query): void {
                $query->whereHas('esignPacks', function ($packs): void {
                    $packs->where('status', ESignPackStatus::AwaitingSignature->value)
                        ->whereRaw('esign_packs.version_number = (select max(latest.version_number) from esign_packs as latest where latest.quotation_id = esign_packs.quotation_id)');
                });
            })
            ->orderBy($sort, $direction)
            ->orderBy('id')
            ->paginate(PageSize::from($request))
            ->withQueryString();

        return view('quotations.index', [
            'quotations' => $quotations,
            'statuses' => QuoteStatus::cases(),
            'workflows' => QuoteWorkflowState::cases(),
            'esignFilter' => Brand::query()->whereKey(Context::get('brand_id'))->value('code') === 'HBR',
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Quotation::class);

        return view('quotations.create', [
            'customers' => Customer::query()->orderBy('display_name')->limit(200)->get(),
            'products' => Product::query()
                ->where('status', 'active')
                ->whereHas('brands', fn ($query) => $query->where('brands.id', Context::get('brand_id'))->where('brand_product.is_active', true))
                ->brokerCatalogue()
                ->get(),
            'insurers' => Insurer::query()->with('schemes')->orderBy('name')->get(),
            'selectedCustomer' => request('customer'),
        ]);
    }

    public function store(StoreQuotationRequest $request, QuotationService $quotations): RedirectResponse
    {
        $customer = Customer::query()->findOrFail($request->validated('customer_id'));
        $quotation = $quotations->create($customer, $request->validated());

        return redirect()->route('quotations.show', $quotation)->with('status', 'Demonstration quotation created. No insurer was contacted.');
    }

    public function show(Quotation $quotation, PrivateCarQuoteController $privateCar, MotorRiskCatalogue $catalogue, PrivateCarWorkflow $workflow, PrivateCarVersionComparison $comparison, InternalQuoteController $agentQuote): View
    {
        $this->authorize('view', $quotation);

        $onlinePrivateCar = $quotation->source === 'quote_buy'
            && $quotation->product?->code === 'private_car'
            && $quotation->brand
            && $workflow->mode($quotation->brand) === 'online';
        $onlineHome = $quotation->source === 'quote_buy' && $quotation->product?->code === 'home';

        if ($quotation->source === 'agent' || $onlinePrivateCar || $onlineHome) {
            return $agentQuote->workspace($quotation);
        }

        if ($quotation->product?->code === 'private_car') {
            return $privateCar->workspace($quotation, $catalogue, $workflow, $comparison, app(MotorListOptions::class));
        }

        $quotation->load(['customer', 'product', 'versions.options.insurer', 'versions.options.scheme', 'policy']);
        $section = $this->section($quotation);

        return view('quotations.show', [
            'quotation' => $quotation,
            'insurers' => $section === 'quotation' ? Insurer::query()->orderBy('name')->get() : collect(),
            'section' => $section,
            'terms' => $section === 'payment' ? PaymentTerms::forBrand($quotation->brand_id) : null,
            'premiums' => $section === 'payment' ? $this->premiums($quotation) : [],
            'canManageTerms' => $section === 'payment' && PaymentTerms::canManage(auth()->user()),
            'answerSteps' => $section === 'answers' ? $this->answerSteps($quotation) : [],
            'instructions' => InsurerInstruction::query()
                ->with('acknowledgements')
                ->where('product_id', $quotation->product_id)
                ->where('pinned', true)
                ->visible()
                ->latest()
                ->get(),
        ]);
    }

    public function updateAnswers(Request $request, Quotation $quotation, PublicQuoteJourney $journey): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()->hasPermission('quotes.create'), 403);

        $steps = $this->answerSteps($quotation);
        abort_if($steps === [], 404);

        if ((string) $request->input('answers.convictions') !== 'yes') {
            unset($steps['convictions']);
        }

        $rules = [];

        foreach ($steps as $step) {
            foreach ($step['fields'] as $field) {
                $rules['answers.'.$field['name']] = $field['rules'] ?? ['nullable'];
            }
        }

        $validated = $request->validate($rules);
        $incoming = is_array($validated['answers'] ?? null) ? $validated['answers'] : [];
        $version = $quotation->latestVersion;
        abort_if($version === null, 404);

        $proposal = $version->proposal_data ?? [];
        $stored = is_array($proposal['answers'] ?? null) ? $proposal['answers'] : [];

        foreach ($steps as $stepKey => $step) {
            foreach ($step['fields'] as $field) {
                $name = $field['name'];

                if (! array_key_exists($name, $incoming)) {
                    continue;
                }

                $stored[$stepKey][$name] = $incoming[$name];
            }
        }

        $proposal['answers'] = $stored;
        unset($proposal['rating_request_hash']);
        $version->proposal_data = $proposal;
        $version->save();

        if ($quotation->product?->code === 'taxi') {
            set_time_limit(120);
            $quotation = $journey->rerate($quotation);
        }

        $part = $request->string('part')->toString();
        $notice = $quotation->latestVersion?->proposal_data['rating_notice'] ?? null;
        $status = is_string($notice) && $notice !== ''
            ? 'Answers saved. '.$notice.' The previous results are still shown. No payment was taken and nothing was sent to Open GI.'
            : 'Answers saved. The insurer panel was asked again. No payment was taken and nothing was sent to Open GI.';

        return redirect()->route('quotations.show', [
            'quotation' => $quotation,
            'section' => 'answers',
            'part' => isset($this->answerSteps($quotation)[$part]) ? $part : array_key_first($steps),
        ])->with('status', $status);
    }

    public function updatePaymentTerms(Request $request, Quotation $quotation): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless(PaymentTerms::canManage(auth()->user()), 403);

        PaymentTerms::store($quotation->brand_id, $this->termData($request));

        return redirect()->route('quotations.show', ['quotation' => $quotation, 'section' => 'payment'])
            ->with('status', 'Payment terms saved for this brand.');
    }

    public function simulatePayment(Request $request, Quotation $quotation, CustomerOfferGate $offers): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()->hasPermission('quotes.create'), 403);
        $offers->assertSettled($quotation);

        $premiums = $this->premiums($quotation);
        abort_if($premiums === [], 422, 'There is no price to collect.');

        $validated = $request->validate([
            'premium_key' => ['required', 'in:'.implode(',', array_keys($premiums))],
            'frequency' => ['required', 'in:annual,monthly'],
            'script_confirmed' => ['accepted'],
            'cardholder' => ['required', 'string', 'max:80'],
            'card_last4' => ['required', 'digits:4'],
        ]);

        $version = $quotation->latestVersion;
        abort_if($version === null, 404);

        $amount = $premiums[$validated['premium_key']]['amount'];
        $terms = PaymentTerms::forBrand($quotation->brand_id);
        $payable = $validated['frequency'] === 'monthly' ? $terms->monthly($amount)['total'] : $terms->annualTotal($amount);
        $proposal = $version->proposal_data ?? [];
        $proposal['simulated_payment'] = [
            'provider' => 'worldpay_simulation',
            'status' => 'simulated_accepted',
            'frequency' => $validated['frequency'],
            'premium' => $amount,
            'payable' => $payable,
            'cardholder' => $validated['cardholder'],
            'card_last4' => $validated['card_last4'],
            'open_gi' => 'not_sent',
            'recorded_at' => now()->toIso8601String(),
        ];
        $version->proposal_data = $proposal;
        $version->save();

        return redirect()->route('quotations.show', ['quotation' => $quotation, 'section' => 'payment'])
            ->with('status', 'Simulated payment recorded. Nothing was sent to Worldpay or Open GI, and no cover was issued.');
    }

    private function section(Quotation $quotation): string
    {
        $section = request()->string('section')->toString();

        if ($section === '' && $quotation->source === 'quote_buy' && $quotation->product?->code === 'taxi') {
            return 'answers';
        }

        return in_array($section, ['quotation', 'answers', 'payment'], true) ? $section : 'quotation';
    }

    /**
     * @return array<string, array{label: string, amount: string}>
     */
    private function premiums(Quotation $quotation): array
    {
        $premiums = [];

        foreach ($quotation->latestVersion?->proposal_data['insurer_results'] ?? [] as $index => $result) {
            if (! is_array($result) || ($result['status'] ?? '') !== 'quoted') {
                continue;
            }

            $amount = Money::of($result['premium'] ?? null);

            if ($amount === null || (float) $amount <= 0) {
                continue;
            }

            $premiums['result-'.$index] = [
                'label' => trim(($result['insurer'] ?? 'Insurer').' '.($result['scheme'] ?? '')),
                'amount' => $amount,
            ];
        }

        $total = Money::of($quotation->latestVersion?->total);

        if ($premiums === [] && $total !== null && (float) $total > 0) {
            $premiums['stored'] = ['label' => 'Stored quotation total', 'amount' => $total];
        }

        return $premiums;
    }

    /**
     * @return array<string, array{label: string, fields: list<array<string, mixed>>}>
     */
    private function answerSteps(Quotation $quotation): array
    {
        if ($quotation->product?->code !== 'taxi' || $quotation->source !== 'quote_buy') {
            return [];
        }

        $steps = config('quote.products.taxi.steps');

        if (! is_array($steps)) {
            return [];
        }

        $prepared = [];

        foreach ($steps as $key => $step) {
            if ($key === 'summary' || ! is_array($step)) {
                continue;
            }

            $fields = [];

            foreach ($step['fields'] ?? [] as $field) {
                if (! is_array($field) || ($field['type'] ?? '') === 'hidden') {
                    continue;
                }

                $fields[] = $field;
            }

            if ($fields !== []) {
                $prepared[$key] = ['label' => (string) ($step['label'] ?? $key), 'fields' => $fields];
            }
        }

        return $prepared;
    }

    /**
     * @return array{deposit_percent: int, instalment_count: int, fee_percent: string, extra_fee: string, sales_script: string, direct_debit_script: string}
     */
    private function termData(Request $request): array
    {
        $validated = $request->validate([
            'deposit_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'instalment_count' => ['required', 'integer', 'min:1', 'max:12'],
            'fee_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'extra_fee' => ['required', 'numeric', 'min:0', 'max:1000'],
            'sales_script' => ['required', 'string', 'max:5000'],
            'direct_debit_script' => ['required', 'string', 'max:5000'],
        ]);

        return [
            'deposit_percent' => (int) $validated['deposit_percent'],
            'instalment_count' => (int) $validated['instalment_count'],
            'fee_percent' => (string) $validated['fee_percent'],
            'extra_fee' => (string) $validated['extra_fee'],
            'sales_script' => $validated['sales_script'],
            'direct_debit_script' => $validated['direct_debit_script'],
        ];
    }
}
