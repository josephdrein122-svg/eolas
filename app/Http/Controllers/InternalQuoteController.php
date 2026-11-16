<?php

namespace App\Http\Controllers;

use App\Enums\RecordStatus;
use App\Integrations\HostedQuotes\HostedQuotesRatingAdapter;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\MotorQuoteAttempt;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuoteHandoff;
use App\Models\UnderwriterContact;
use App\Models\User;
use App\Services\Commercial\BrandProductChannels;
use App\Services\Customers\CustomerService;
use App\Services\Motor\MotorDiagnosticQuote;
use App\Services\Motor\MotorListOptions;
use App\Services\Motor\MotorRiskCatalogue;
use App\Services\Motor\MotorRiskProfile;
use App\Services\Motor\OpenGiQuoteDiagnostics;
use App\Services\Motor\OpenGiVehicleDiscovery;
use App\Services\Motor\OpenGiVehicleSelection;
use App\Services\Motor\PrivateCarMarketJourney;
use App\Services\Motor\PrivateCarNvtQuote;
use App\Services\Motor\PrivateCarProvider;
use App\Services\Motor\PrivateCarVersionComparison;
use App\Services\Motor\PrivateCarWorkflow;
use App\Services\Quotes\InsurerQuoteSelector;
use App\Services\Quotes\InsurerResultFixtures;
use App\Services\Quotes\InternalQuoteSections;
use App\Services\Quotes\InternalQuoteWriter;
use App\Services\Quotes\QuoteHandoffSimulator;
use App\Services\Quotes\QuoteSectionCompletion;
use App\Services\Quotes\RatingAvailability;
use App\Services\Quotes\RatingReadiness;
use App\Services\Quotes\TaxiFormCatalogue;
use App\Services\Quotes\TaxiQuoteRating;
use App\Services\Underwriting\UnderwriterEmailDraft;
use App\Support\PageSize;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class InternalQuoteController extends Controller
{
    public function __construct(
        private InternalQuoteSections $sections,
        private RatingAvailability $availability,
        private RatingReadiness $readiness,
        private PrivateCarWorkflow $workflow,
        private PrivateCarVersionComparison $comparison,
        private UnderwriterEmailDraft $draft,
        private BrandProductChannels $channels,
        private TaxiFormCatalogue $taxiCatalogue,
        private QuoteSectionCompletion $completion,
    ) {}

    public function create(Request $request): View
    {
        $this->authorize('create', Quotation::class);
        $products = $this->products();
        $selectedId = old('customer_id', $request->query('customer'));
        $productCode = $request->query('product');
        $selectedProduct = is_string($productCode) ? $products->firstWhere('code', $productCode) : null;

        return view('quotations.new', [
            'selectedCustomer' => is_string($selectedId) && $selectedId !== '' ? Customer::query()->find($selectedId) : null,
            'selectedProductId' => old('product_id', $selectedProduct?->id),
            'products' => $products,
            'productStates' => $this->productStates($products),
            'matches' => session('matches', []),
        ]);
    }

    public function customers(Request $request): JsonResponse
    {
        $this->authorize('create', Quotation::class);
        abort_unless(is_string(Context::get('brand_id')) && Context::get('brand_id') !== '', 404);

        $term = trim($request->string('q')->toString());

        if (mb_strlen($term) < 4 || mb_strlen($term) > 80) {
            return response()->json([
                'customers' => [],
                'message' => 'Type at least four characters.',
            ]);
        }

        $safe = str_replace(['%', '_'], '', $term);

        if (mb_strlen($safe) < 4) {
            return response()->json([
                'customers' => [],
                'message' => 'Type at least four characters.',
            ]);
        }

        $page = max(1, min(20, $request->integer('page', 1)));
        $prefix = $safe.'%';
        $postcode = strtoupper(str_replace(' ', '', $safe)).'%';
        $rows = Customer::query()
            ->select(['id', 'display_name', 'reference', 'email'])
            ->with('addresses:id,customer_id,postcode,city')
            ->where(function ($query) use ($prefix, $postcode): void {
                $query->where('display_name', 'like', $prefix)
                    ->orWhere('reference', 'like', $prefix)
                    ->orWhere('email', 'like', $prefix)
                    ->orWhereHas('addresses', function ($addresses) use ($prefix, $postcode): void {
                        $addresses->where('postcode', 'like', $prefix)
                            ->orWhere('postcode', 'like', $postcode);
                    });
            })
            ->orderBy('display_name')
            ->skip(($page - 1) * 8)
            ->take(9)
            ->get();
        $more = $rows->count() > 8;

        return response()->json([
            'customers' => $rows->take(8)->map(function (Customer $customer): array {
                $address = $customer->addresses->first();

                return [
                    'id' => $customer->id,
                    'name' => $customer->display_name,
                    'reference' => $customer->reference,
                    'email' => $customer->email,
                    'postcode' => $address?->postcode,
                    'city' => $address?->city,
                ];
            })->values(),
            'page' => $page,
            'more' => $more,
        ]);
    }

    public function store(Request $request, CustomerService $customers, InternalQuoteWriter $writer): RedirectResponse
    {
        $this->authorize('create', Quotation::class);
        $data = $request->validate([
            'product_id' => ['required', 'string'],
            'customer_id' => ['nullable', 'string'],
            'first_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'confirm_not_duplicate' => ['nullable', 'boolean'],
        ]);
        $product = $this->products()->firstWhere('id', $data['product_id']);
        abort_if($product === null, 404);

        if (is_string($data['customer_id'] ?? null) && $data['customer_id'] !== '') {
            $customer = Customer::query()->findOrFail($data['customer_id']);
        } else {
            $request->validate([
                'first_name' => ['required', 'string', 'max:80'],
                'last_name' => ['required', 'string', 'max:80'],
                'email' => ['required', 'email', 'max:150'],
            ]);
            $result = $customers->create([
                'type' => 'individual',
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'confirm_not_duplicate' => $request->boolean('confirm_not_duplicate'),
            ]);

            if ($result->needsConfirmation || $result->customer === null) {
                return back()->withInput()->with('matches', $result->matches->map(fn (array $match): array => [
                    'id' => $match['customer']->id,
                    'name' => $match['customer']->display_name,
                    'reference' => $match['customer']->reference,
                    'email' => $match['customer']->email,
                ])->values()->all());
            }

            $customer = $result->customer;
        }

        $quotation = $writer->start($customer, $product);
        $guided = $product->code === 'private_car';

        return redirect()->route('quotations.show', $guided ? [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'customer',
        ] : $quotation)->with('status', 'Quotation started. No insurer was contacted.');
    }

    public function update(Request $request, Quotation $quotation, InternalQuoteWriter $writer, OpenGiVehicleDiscovery $vehicles): RedirectResponse|View
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()->hasPermission('quotes.create'), 403);

        $section = $request->string('section')->toString();
        $choice = $request->string('additional_driver_choice')->toString();
        $fragment = $request->header('X-Eolas-Fragment') === 'quote';

        try {
            $writer->save(
                $quotation,
                $section,
                $request->input('risk', []),
                $request->input('drivers', []),
                $request->input('intent') === 'version',
                $section === 'driver' && in_array($choice, ['yes', 'no'], true) ? $choice : null,
                $section === 'driver' && $request->boolean('remove_additional_drivers'),
                $request->input('intent') === 'continue',
            );
        } catch (ValidationException $exception) {
            if (! $fragment) {
                throw $exception;
            }

            return $this->workspace($quotation, $section, $request->string('journey')->toString() === 'guided' ? 'guided' : 'workspace')
                ->withErrors($exception->errors());
        }

        $quotation->unsetRelation('latestVersion');
        $quotation->load('latestVersion');

        if ($section === 'vehicle' && $request->input('intent') === 'identify' && $quotation->product?->code === 'private_car') {
            $user = auth()->user();
            abort_unless($user instanceof User, 403);
            $status = app(PrivateCarProvider::class)->usesNvtVehicle($quotation->brand)
                ? 'Open GI vehicle identification is inactive. NVT supplies the Private Car vehicle and ABI code. No Open GI request was sent.'
                : $vehicles->identify($quotation, $user);
            $quotation->unsetRelation('latestVersion');

            if ($fragment) {
                session()->flash('status', $status);

                return $this->workspace($quotation, 'vehicle', $request->string('journey')->toString() === 'guided' ? 'guided' : 'workspace');
            }

            return $this->guidedRedirect($quotation, 'vehicle', $status);
        }

        $specificationRequired = $section === 'vehicle'
            && $request->input('intent') === 'continue'
            && $quotation->product?->code === 'private_car'
            && $this->vehicleSpecificationRequired($quotation);
        $guided = $request->string('journey')->toString() === 'guided';
        $next = $request->string('next')->toString();
        $target = $guided && $request->input('intent') === 'continue' && $next !== '' ? $next : $section;

        return $this->afterSectionSave($request, $quotation, $fragment, $guided, $target, $specificationRequired);
    }

    public function updateCustomer(Request $request, Quotation $quotation, InternalQuoteWriter $writer): RedirectResponse|View
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()->hasPermission('quotes.create'), 403);
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:40'],
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
        ]);
        $writer->updateCustomer($quotation, $validated);
        $fragment = $request->header('X-Eolas-Fragment') === 'quote';
        $quotation->unsetRelation('customer');
        $quotation->load('customer');

        if ($fragment) {
            session()->flash('status', 'Customer details saved. No insurer was contacted.');

            return $this->workspace($quotation, $request->string('journey')->toString() === 'guided' ? 'vehicle' : 'customer', $request->string('journey')->toString() === 'guided' ? 'guided' : 'workspace');
        }

        $guided = $request->string('journey')->toString() === 'guided';

        return redirect()->route('quotations.show', $guided ? [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'vehicle',
        ] : [
            'quotation' => $quotation,
            'section' => 'customer',
        ])->with('status', 'Customer details saved. No insurer was contacted.');
    }

    private function afterSectionSave(Request $request, Quotation $quotation, bool $fragment, bool $guided, string $target, bool $specificationRequired): RedirectResponse|View
    {
        $status = $request->input('intent') === 'version'
            ? 'A new version was saved. Earlier insurer results stay on the previous version.'
            : 'Draft saved. No insurer was contacted.';

        if ($specificationRequired) {
            $status = 'The vehicle draft is saved. Confirm the Open GI specification before continuing.';

            if ($fragment) {
                session()->flash('status', $status);

                return $this->workspace($quotation, 'vehicle', $guided ? 'guided' : 'workspace')
                    ->withErrors(['vehicle_specification' => 'Confirm the Open GI vehicle specification before continuing. The draft is saved and no rating request was sent.']);
            }

            throw ValidationException::withMessages([
                'vehicle_specification' => 'Confirm the Open GI vehicle specification before continuing. The draft is saved and no rating request was sent.',
            ]);
        }

        if ($fragment) {
            session()->flash('status', $status);

            return $this->workspace($quotation, $target, $guided ? 'guided' : 'workspace');
        }

        return redirect()
            ->route('quotations.show', $guided ? [
                'quotation' => $quotation,
                'journey' => 'guided',
                'step' => $target,
            ] : ['quotation' => $quotation, 'section' => $target])
            ->with('status', $status);
    }

    public function authoriseMotorQuote(Quotation $quotation, MotorDiagnosticQuote $quotes): RedirectResponse
    {
        $this->authorize('view', $quotation);
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $result = $quotes->authorise($quotation, $user);

        return $this->guidedRedirect($quotation, 'review', $result['message']);
    }

    public function confirmVehicleSpecification(Request $request, Quotation $quotation, OpenGiVehicleSelection $vehicles): RedirectResponse|View
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()?->hasPermission('quotes.create') === true, 403);
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $fragment = $request->header('X-Eolas-Fragment') === 'quote';
        $guided = $request->string('journey')->toString() === 'guided';

        if (app(PrivateCarProvider::class)->usesNvtVehicle($quotation->brand)) {
            $message = 'Open GI vehicle identification is inactive. NVT supplies the Private Car vehicle and ABI code. No Open GI request was sent.';

            if ($fragment) {
                session()->flash('status', $message);

                return $this->workspace($quotation, 'vehicle', $guided ? 'guided' : 'workspace');
            }

            return $this->guidedRedirect($quotation, 'vehicle', $message);
        }

        $identifier = $request->string('identifier')->toString();

        try {
            $vehicles->confirm($quotation, $user, $identifier, 'agent', $request->boolean('accept_vehicle_conflict'));
        } catch (ValidationException $exception) {
            if (! $fragment) {
                throw $exception;
            }

            return $this->workspace($quotation, 'vehicle', $guided ? 'guided' : 'workspace')
                ->withErrors($exception->errors());
        }

        $quotation->unsetRelation('latestVersion');
        $message = 'The Open GI vehicle specification is confirmed for this version. No rating request was sent.';

        if ($fragment) {
            session()->flash('status', $message);

            return $this->workspace($quotation, 'vehicle', $guided ? 'guided' : 'workspace');
        }

        if ($guided) {
            return $this->guidedRedirect($quotation, 'vehicle', $message);
        }

        return redirect()
            ->route('quotations.show', ['quotation' => $quotation, 'section' => 'vehicle'])
            ->with('status', $message);
    }

    public function retrieveVehicleModels(Quotation $quotation, OpenGiVehicleDiscovery $vehicles): RedirectResponse
    {
        $this->authorize('view', $quotation);
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        if (app(PrivateCarProvider::class)->usesNvtVehicle($quotation->brand)) {
            return $this->guidedRedirect($quotation, 'vehicle', 'Open GI vehicle identification is inactive. NVT supplies the Private Car vehicle and ABI code. No Open GI request was sent.');
        }

        return $this->guidedRedirect($quotation, 'vehicle', $vehicles->retrieveModels($quotation, $user));
    }

    public function retrieveVehicleSpecifications(Request $request, Quotation $quotation, OpenGiVehicleDiscovery $vehicles): RedirectResponse
    {
        $this->authorize('view', $quotation);
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        if (app(PrivateCarProvider::class)->usesNvtVehicle($quotation->brand)) {
            return $this->guidedRedirect($quotation, 'vehicle', 'Open GI vehicle identification is inactive. NVT supplies the Private Car vehicle and ABI code. No Open GI request was sent.');
        }

        return $this->guidedRedirect($quotation, 'vehicle', $vehicles->retrieveSpecifications($quotation, $user, $request->string('model')->toString()));
    }

    public function markMotorSynthetic(Quotation $quotation, MotorDiagnosticQuote $quotes): RedirectResponse
    {
        $this->authorize('view', $quotation);
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $result = $quotes->markSynthetic($quotation, $user);

        return $this->guidedRedirect($quotation, 'review', $result['message']);
    }

    public function nvtTestPreset(Quotation $quotation, PrivateCarNvtQuote $quotes): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()?->hasPermission('quotes.create') === true, 403);
        $applied = $quotes->applyTestPreset($quotation);

        return $this->guidedRedirect(
            $quotation,
            'driver',
            $applied
                ? 'NVT test data preset applied. These are example answers, not this customer\'s details. Review them before requesting a price. Nothing was sent to NVT.'
                : 'The NVT test data preset is not available for this quotation. Nothing was changed.',
        );
    }

    public function motorQuote(Request $request, Quotation $quotation, MotorDiagnosticQuote $quotes, PrivateCarNvtQuote $nvtQuotes, PrivateCarProvider $providers): RedirectResponse
    {
        $this->authorize('view', $quotation);
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $brand = $quotation->brand;
        $provider = $quotation->product?->code === 'private_car' ? $providers->rating($brand) : 'open_gi';
        $result = match (true) {
            $provider === 'nvt' && $providers->ratingEnabled($brand) => $nvtQuotes->submit($quotation, $user),
            $provider === 'nvt' => ['message' => 'NVT Private Car rating is not available for this branch. The saved quotation is kept. No insurer was contacted.'],
            $provider === 'open_gi' => $quotes->submit($quotation, $user, $request->boolean('confirm_without_abi')),
            default => ['message' => 'Private Car rating is not configured for this branch. No insurer was contacted.'],
        };

        return $this->guidedRedirect($quotation, 'results', $result['message']);
    }

    public function rate(Quotation $quotation, TaxiQuoteRating $rating): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless(auth()->user()?->hasPermission('quotes.create') === true, 403);

        $result = $rating->request($quotation);

        return redirect()
            ->route('quotations.show', ['quotation' => $quotation, 'section' => 'results'])
            ->with('status', $result['message'])
            ->with('rating_missing', $result['missing']);
    }

    public function fixtures(Quotation $quotation, InsurerResultFixtures $fixtures): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless((bool) config('eolas.quote_fixtures', false), 404);
        abort_unless(auth()->user()?->hasPermission('quotes.create') === true, 403);
        $created = $fixtures->load($quotation);

        return redirect()
            ->route('quotations.show', ['quotation' => $quotation, 'section' => 'results'])
            ->with('status', $created === 0
                ? 'Test results are already stored on this version. They were not replaced.'
                : 'Labelled test results were stored. No insurer was contacted.');
    }

    public function workspace(Quotation $quotation, ?string $forcedSection = null, ?string $journeyMode = null): View
    {
        $quotation->loadMissing(['customer', 'product', 'brand', 'creator', 'latestVersion']);
        $productCode = (string) $quotation->product?->code;
        $guidedSteps = [
            'customer' => 'Customer',
            'vehicle' => 'Vehicle',
            'driver' => 'Drivers',
            'address' => 'Address',
            'cover' => 'Cover',
            'review' => 'Review',
            'results' => 'Insurer results',
        ];
        $guided = $productCode === 'private_car' && (
            $journeyMode === 'guided'
            || ($journeyMode === null && request()->string('journey')->toString() === 'guided')
        );
        $guidedStep = array_key_exists($forcedSection ?? request()->string('step')->toString(), $guidedSteps)
            ? ($forcedSection ?? request()->string('step')->toString())
            : 'customer';
        $requested = $forcedSection ?? request()->string('section')->toString();

        if ($guided) {
            $requested = $guidedStep;
        }

        $productSections = $this->sections->forProduct(
            $productCode,
            $quotation->brand,
            $productCode === 'private_car' ? $requested : null,
        );
        $mode = $quotation->brand ? $this->workflow->mode($quotation->brand) : 'underwriter_panel';
        $specialist = $productCode === 'private_car' && $mode === 'underwriter_panel';
        $tabs = ['overview' => 'Overview', 'customer' => 'Customer'];

        foreach ($productSections as $key => $section) {
            $tabs[$key] = $section['label'];
        }

        $tabs['results'] = 'Insurer Results';

        $marketJourney = app(PrivateCarMarketJourney::class);
        $marketEnabled = $marketJourney->enabled($quotation);

        if ($marketEnabled) {
            $tabs['market'] = 'Sale journey';
        }

        if ($specialist) {
            $tabs['specialist'] = 'Specialist underwriting';
        }

        $tabs['versions'] = 'Quote history';
        $tabs['activity'] = 'Activity';
        $section = $guided ? $requested : ($forcedSection ?? request()->string('section')->toString());

        if (in_array($section, ['history', 'requote'], true) && ! array_key_exists($section, $productSections)) {
            $section = 'versions';
        }

        if ($productCode === 'taxi' && array_key_exists($section, $productSections)) {
            $productSections = $this->withConfirmedTaxiLists($productSections, $section);
        }
        $proposal = $quotation->latestVersion?->proposal_data ?? [];
        $profile = $productCode === 'private_car' ? MotorRiskProfile::fromProposal('private_car', $proposal) : null;
        $filled = 0;
        $total = 0;
        $answers = [];
        $sectionComplete = [];

        foreach ($productSections as $key => $definition) {
            foreach ($definition['fields'] as $field) {
                $answers[$key][$field['name']] = $this->value($quotation, $key, $field['name']);
            }

            [$done, $required] = $this->completion->counts($definition['fields'], $answers[$key]);
            $filled += $done;
            $total += $required;
            $sectionComplete[$key] = $this->completion->complete($definition['fields'], $answers[$key]);
        }

        $sectionComplete['customer'] = filled($quotation->customer?->display_name) && filled($quotation->customer?->email);

        $latestNumber = $quotation->latestVersion?->version_number ?? 1;
        $current = $guided && $requested === 'review'
            ? 'review'
            : (array_key_exists($section, $tabs) ? $section : 'overview');
        $showResults = in_array($current, ['results', 'versions'], true);
        $showReadiness = in_array($current, ['overview', 'results'], true);
        $quotation->loadMissing($showResults
            ? ['latestVersion.options.insurer', 'latestVersion.options.scheme']
            : ['latestVersion.options']);

        if ($showResults) {
            $versions = $quotation->versions()->reorder()->orderBy('version_number')->with(['options.insurer', 'options.scheme'])->get();
            $historicalVersions = $versions->filter(fn ($version) => $version->version_number < $latestNumber && $version->options->isNotEmpty());
            $hasEarlierResults = $historicalVersions->isNotEmpty();
        } else {
            $versions = collect();
            $historicalVersions = collect();
            $hasEarlierResults = $latestNumber > 1 && $quotation->versions()->where('version_number', '<', $latestNumber)->whereHas('options')->exists();
        }

        $resultSet = $this->ratingResults($quotation, $showResults);

        $quotation->loadMissing(['creator', 'policy']);
        $quoteSelection = $productCode === 'private_car'
            ? InsurerQuoteSelection::query()->where('quotation_id', $quotation->id)->whereNull('superseded_at')->latest('selected_at')->first()
            : null;
        $latestAttemptId = $quoteSelection instanceof InsurerQuoteSelection
            ? MotorQuoteAttempt::query()->where('quotation_id', $quotation->id)->orderByDesc('attempt_number')->value('id')
            : null;
        $capturedAttempt = $quoteSelection instanceof InsurerQuoteSelection ? ($quoteSelection->snapshot['attempt_id'] ?? null) : null;

        $workspaceUrl = route('quotations.show', $guided ? [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => $guidedStep,
        ] : [
            'quotation' => $quotation,
            'section' => $current,
        ]);

        return view('quotations.agent', [
            'quotation' => $quotation,
            'section' => $current,
            'tabs' => $tabs,
            'productSections' => $productSections,
            'capture' => $this->sections->capture($productCode),
            'availability' => $showReadiness && $quotation->brand ? $this->availability->forProduct($quotation->brand, $productCode) : null,
            'readiness' => $showReadiness ? $this->readiness->assess($quotation) : null,
            'filled' => $filled,
            'total' => $total,
            'sectionComplete' => $sectionComplete,
            'answers' => $answers,
            'profile' => $profile,
            'catalogue' => $productCode === 'private_car' ? app(MotorRiskCatalogue::class) : null,
            'results' => $resultSet['results'],
            'ratingAttempt' => $resultSet['attempt'],
            'ratingAttemptHistorical' => $resultSet['historical'],
            'customerTitles' => $current === 'customer' ? $this->customerTitles($quotation) : [],
            'versions' => $versions,
            'historicalVersions' => $historicalVersions,
            'hasEarlierResults' => $hasEarlierResults,
            'comparison' => $current === 'versions' && $productCode === 'private_car' ? $this->comparison->between($quotation) : null,
            'activities' => $current === 'activity'
                ? Activity::query()->where('subject_type', Quotation::class)->where('subject_id', $quotation->id)->latest('occurred_at')->paginate(PageSize::from(request()))->withQueryString()
                : collect(),
            'specialist' => $specialist,
            'workflow' => $mode,
            'assessment' => $current === 'specialist' && $specialist ? $this->draft->assess($quotation) : null,
            'submissions' => $current === 'specialist' && $specialist
                ? $quotation->underwriterSubmissions()->with(['organisation.appetites.product', 'contact', 'assignee', 'responses', 'version'])->latest()->paginate(PageSize::from(request()))->withQueryString()
                : collect(),
            'market' => $marketEnabled && in_array($current, ['overview', 'market'], true) ? $marketJourney->present($quotation) : null,
            'guided' => $guided,
            'guidedSteps' => $guidedSteps,
            'guidedStep' => $guided ? $guidedStep : null,
            'workspaceUrl' => $workspaceUrl,
            'privateCarProvider' => $productCode === 'private_car' ? app(PrivateCarProvider::class)->rating($quotation->brand) : null,
            'vehicleProvider' => $productCode === 'private_car' ? app(PrivateCarProvider::class)->vehicle($quotation->brand) : null,
            'nvtVehicle' => $productCode === 'private_car' && is_array($proposal['nvt_vehicle'] ?? null) ? $proposal['nvt_vehicle'] : null,
            'motorGate' => $productCode === 'private_car' && app(PrivateCarProvider::class)->rating($quotation->brand) === 'open_gi' && $quotation->brand instanceof Brand && in_array($current, ['results', 'review'], true)
                ? app(HostedQuotesRatingAdapter::class)->motor($quotation->brand)
                : null,
            'motorDiagnostic' => $this->motorDiagnostic($quotation, $productCode, $current),
            'openGiDiagnostics' => $showResults
                && $productCode === 'private_car'
                && app(PrivateCarProvider::class)->rating($quotation->brand) === 'open_gi'
                && auth()->user()?->hasPermission('integrations.uat-rate') === true
                ? app(OpenGiQuoteDiagnostics::class)->present($quotation)
                : null,
            'vehicleSpecifications' => $productCode === 'private_car' && ! app(PrivateCarProvider::class)->usesNvtVehicle($quotation->brand) && in_array($current, ['vehicle', 'review', 'results'], true)
                ? app(OpenGiVehicleSelection::class)->present(
                    $proposal,
                    is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [],
                    is_array($proposal['motor_risk']['selections'] ?? null) ? $proposal['motor_risk']['selections'] : [],
                )
                : null,
            'vehicleDiscovery' => $productCode === 'private_car' && ! app(PrivateCarProvider::class)->usesNvtVehicle($quotation->brand) && $current === 'vehicle'
                ? app(OpenGiVehicleDiscovery::class)->present($quotation, auth()->user() instanceof User ? auth()->user() : null)
                : null,
            'quoteSelection' => $quoteSelection,
            'quoteHandoff' => $productCode === 'private_car'
                ? QuoteHandoff::query()->where('quotation_id', $quotation->id)->whereNull('superseded_at')->latest('occurred_at')->first()
                : null,
            'selectionNeedsReview' => $quoteSelection instanceof InsurerQuoteSelection && (
                ($proposal['insurer_results_stale'] ?? false) === true
                || (is_string($latestAttemptId) && $capturedAttempt !== $latestAttemptId)
            ),
            'simulateHandoff' => app(QuoteHandoffSimulator::class)->allowed(),
            'recentActivities' => $current === 'overview'
                ? Activity::query()->with('causer')->where('subject_type', Quotation::class)->where('subject_id', $quotation->id)->latest('occurred_at')->limit(8)->get()
                : collect(),
            'underwriterContacts' => $current === 'specialist' && $specialist ? UnderwriterContact::query()
                ->with('organisation')
                ->where('status', RecordStatus::Active)
                ->whereHas('organisation', fn ($query) => $query->where('status', RecordStatus::Active)->whereHas('products', fn ($products) => $products->where('code', 'private_car')))
                ->orderBy('name')
                ->get() : collect(),
        ]);
    }

    public function selectInsurerQuote(Request $request, Quotation $quotation, InsurerQuoteSelector $selector): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);
        $validated = $request->validate(['option' => ['required', 'string']]);
        $option = InsurerQuoteOption::query()->findOrFail($validated['option']);
        $selector->select($quotation, $option, $request->user());

        return redirect()->route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'results',
        ])->with('status', 'Insurer quotation selected. Cover has not been bound and no insurer was contacted.');
    }

    public function clearInsurerQuote(Request $request, Quotation $quotation, InsurerQuoteSelector $selector): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);
        $selector->clear($quotation);

        return redirect()->route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'results',
        ])->with('status', 'The insurer selection was cleared. Cover has not been bound.');
    }

    public function simulateHandoff(Request $request, Quotation $quotation, QuoteHandoffSimulator $handoffs): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);
        $validated = $request->validate([
            'kind' => ['required', 'in:selected_insurer,no_insurer'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $selection = null;

        if ($validated['kind'] === 'selected_insurer') {
            $selection = InsurerQuoteSelection::query()
                ->where('quotation_id', $quotation->id)
                ->whereNull('superseded_at')
                ->latest('selected_at')
                ->first();

            if (! $selection instanceof InsurerQuoteSelection) {
                throw ValidationException::withMessages([
                    'kind' => 'Select an insurer quotation before this handoff.',
                ]);
            }
        }

        $handoffs->simulate($quotation, $selection, $request->user());

        return redirect()->route('quotations.show', $quotation)
            ->with('status', 'Simulated broker handoff recorded. Open GI was not contacted.');
    }

    public function purchase(Quotation $quotation): View
    {
        $this->authorize('view', $quotation);
        $selection = InsurerQuoteSelection::query()
            ->where('quotation_id', $quotation->id)
            ->whereNull('superseded_at')
            ->latest('selected_at')
            ->first();
        abort_unless($selection instanceof InsurerQuoteSelection, 404);

        return view('quotations.purchase', [
            'quotation' => $quotation,
            'selection' => $selection,
        ]);
    }

    /**
     * @return array{results: Collection<int, mixed>, attempt: ?MotorQuoteAttempt, historical: bool}
     */
    private function ratingResults(Quotation $quotation, bool $showResults): array
    {
        $options = $quotation->latestVersion?->options ?? collect();

        if (! $showResults || $options->isEmpty()) {
            return ['results' => $options, 'attempt' => null, 'historical' => false];
        }

        $attemptIds = $options
            ->map(fn ($result) => $result->response_data['attempt_id'] ?? null)
            ->filter(fn (mixed $id): bool => is_string($id) && $id !== '')
            ->unique()
            ->values();
        $attempts = $attemptIds->isEmpty()
            ? collect()
            : MotorQuoteAttempt::query()->where('quotation_id', $quotation->id)->whereIn('id', $attemptIds)->orderByDesc('attempt_number')->get();
        $latest = $attempts->first();
        $requested = request()->string('attempt')->toString();
        $selected = $attempts->firstWhere('id', $requested) ?? $latest;

        if (! $selected instanceof MotorQuoteAttempt) {
            return ['results' => $options, 'attempt' => null, 'historical' => false];
        }

        return [
            'results' => $options->filter(fn ($result): bool => ($result->response_data['attempt_id'] ?? null) === $selected->id)->values(),
            'attempt' => $selected,
            'historical' => $latest instanceof MotorQuoteAttempt && $selected->id !== $latest->id,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function customerTitles(Quotation $quotation): array
    {
        if ($quotation->product?->code !== 'private_car' || ! $quotation->brand instanceof Brand) {
            return [];
        }

        $field = collect(app(MotorRiskCatalogue::class)->fields('private_car'))->firstWhere('name', 'title');

        if (! is_array($field)) {
            return [];
        }

        $applied = app(MotorListOptions::class)->apply($quotation->brand, $field);
        $options = $applied['options'] ?? [];

        return is_array($options) ? $options : [];
    }

    private function motorDiagnostic(Quotation $quotation, ?string $productCode, string $current): ?array
    {
        if ($productCode !== 'private_car' || ! in_array($current, ['results', 'review'], true)) {
            return null;
        }

        $providers = app(PrivateCarProvider::class);
        $user = auth()->user() instanceof User ? auth()->user() : null;
        $rating = $providers->rating($quotation->brand);

        if ($rating === 'nvt' && $providers->ratingEnabled($quotation->brand)) {
            return app(PrivateCarNvtQuote::class)->present($quotation, $user);
        }

        if ($rating === 'nvt') {
            return $providers->unavailable('pending');
        }

        if ($rating === 'open_gi') {
            return app(MotorDiagnosticQuote::class)->present($quotation, $user);
        }

        return $providers->unavailable('unconfigured');
    }

    private function vehicleSpecificationRequired(Quotation $quotation): bool
    {
        if (app(PrivateCarProvider::class)->usesNvtVehicle($quotation->brand)) {
            return false;
        }

        $proposal = $quotation->latestVersion?->proposal_data ?? [];
        $presentation = app(OpenGiVehicleSelection::class)->present(
            is_array($proposal) ? $proposal : [],
            is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [],
            is_array($proposal['motor_risk']['selections'] ?? null) ? $proposal['motor_risk']['selections'] : [],
        );

        return $presentation['candidates'] !== [] && $presentation['confirmed'] === null;
    }

    private function guidedRedirect(Quotation $quotation, string $step, string $message): RedirectResponse
    {
        return redirect()
            ->route('quotations.show', [
                'quotation' => $quotation,
                'journey' => 'guided',
                'step' => $step,
            ])
            ->with('status', $message);
    }

    public function value(Quotation $quotation, string $section, string $name): string
    {
        $proposal = $quotation->latestVersion?->proposal_data ?? [];

        if ($quotation->product?->code === 'private_car') {
            $values = is_array($proposal['motor_risk']['values'] ?? null) ? $proposal['motor_risk']['values'] : [];

            return trim((string) ($values[$name] ?? ''));
        }

        if ($quotation->product?->code === 'home') {
            $values = is_array($proposal['home_risk']['values'] ?? null) ? $proposal['home_risk']['values'] : [];

            return trim((string) ($values[$name] ?? ''));
        }

        $answers = is_array($proposal['answers'][$section] ?? null) ? $proposal['answers'][$section] : [];

        return trim((string) ($answers[$name] ?? ''));
    }

    /**
     * @param  array<string, array{label: string, note: string, fields: list<array<string, mixed>>}>  $sections
     * @return array<string, array{label: string, note: string, fields: list<array<string, mixed>>}>
     */
    private function withConfirmedTaxiLists(array $sections, string $section): array
    {
        $applied = $this->taxiCatalogue->apply([
            'steps' => [
                $section => ['fields' => $sections[$section]['fields']],
            ],
        ], $section);
        $fields = $applied['steps'][$section]['fields'] ?? null;

        if (is_array($fields)) {
            $sections[$section]['fields'] = $fields;
        }

        return $sections;
    }

    /**
     * @return Collection<int, Product>
     */
    private function products(): Collection
    {
        $brandId = Context::get('brand_id');
        $ids = is_string($brandId) ? $this->channels->agentIds($brandId) : [];

        return Product::query()
            ->where('status', 'active')
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array<string, array{provider: string, state: string, detail: string}>
     */
    private function productStates(Collection $products): array
    {
        $brandId = Context::get('brand_id');
        $brand = is_string($brandId) ? Brand::query()->find($brandId) : null;
        $states = [];

        foreach ($products as $product) {
            $states[$product->id] = $brand instanceof Brand
                ? $this->availability->forProduct($brand, $product->code)
                : ['provider' => 'None', 'state' => 'unavailable', 'detail' => 'Rating is not connected.'];
        }

        return $states;
    }
}
