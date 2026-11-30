<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Services\Motor\MotorJourneyAnswers;
use App\Services\Motor\PrivateCarProvider;
use App\Services\Quotes\PublicCarJourney;
use App\Services\Quotes\PublicQuoteJourney;
use App\Services\Quotes\TaxiFormCatalogue;
use App\Services\Sales\BrokerReferralService;
use App\Support\PaymentTerms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PublicQuoteController extends Controller
{
    public function home(PublicQuoteJourney $journey): View
    {
        $brand = Brand::query()->where('code', config('quote.brand_code', 'RIV'))->first();

        $journeys = array_intersect_key($journey->catalogue(), array_flip(['private_car', 'taxi']));

        return view('quote.home', [
            'products' => $journeys,
            ...$this->journeyColours($brand),
            'brandName' => $brand?->name ?? 'Riviera Insurance',
            ...$this->quoteIdentity($brand),
        ]);
    }

    public function allSportHome(): View
    {
        $brand = Brand::query()->where('code', 'HBR')->where('status', 'active')->first();

        if (! $brand instanceof Brand || ! $brand->products()->where('products.code', 'private_car')->wherePivot('is_active', true)->exists()) {
            abort(404);
        }

        return view('quote.all-sport-home', [
            ...$this->journeyColours($brand),
            ...$this->quoteIdentity($brand),
        ]);
    }

    public function got2Home(): View
    {
        $brand = $this->got2();

        return view('quote.g2i-home', [
            ...$this->journeyColours($brand),
            'exitUrl' => route('quote.g2i.home'),
            ...$this->quoteIdentity($brand),
        ]);
    }

    public function got2Show(PublicQuoteJourney $journey): View
    {
        return $this->privateCarShow($this->onlineCarBrand('G2I'), route('quote.g2i.home'), route('quote.g2i.private-car.store'), $journey);
    }

    public function got2Store(Request $request, PublicQuoteJourney $journey): RedirectResponse
    {
        return $this->privateCarStore($request, $this->onlineCarBrand('G2I'), $journey);
    }

    public function rivieraShow(PublicQuoteJourney $journey): View
    {
        return $this->privateCarShow($this->onlineCarBrand('RIV'), route('quote.home'), route('quote.riviera.private-car.store'), $journey);
    }

    public function rivieraStore(Request $request, PublicQuoteJourney $journey): RedirectResponse
    {
        return $this->privateCarStore($request, $this->onlineCarBrand('RIV'), $journey);
    }

    public function allSportShow(PublicQuoteJourney $journey): View
    {
        return $this->privateCarShow($this->onlineCarBrand('HBR'), route('quote.all-sport.home'), route('quote.all-sport.private-car.store'), $journey);
    }

    public function allSportStore(Request $request, PublicQuoteJourney $journey): RedirectResponse
    {
        return $this->privateCarStore($request, $this->onlineCarBrand('HBR'), $journey);
    }

    public function show(string $product, PublicQuoteJourney $journey, TaxiFormCatalogue $catalogue): View|RedirectResponse
    {
        $definition = $journey->definition($product);

        if (is_string($definition['external_url'] ?? null) && $definition['external_url'] !== '') {
            return redirect()->away($definition['external_url']);
        }

        $definition = $this->present($product, $definition);
        $steps = $journey->visibleSteps($definition, []);
        $stepKey = (string) array_key_first($steps);
        $definition = $product === 'taxi' ? $catalogue->apply($definition, $stepKey) : $definition;
        $steps = $journey->visibleSteps($definition, []);
        $brand = Brand::query()->where('code', config('quote.brand_code', 'RIV'))->first();

        return view('quote.step', [
            'definition' => $definition,
            'product' => $product,
            'stepKey' => $stepKey,
            'step' => $steps[$stepKey],
            'steps' => $steps,
            'answers' => [],
            'token' => null,
            'quotation' => null,
            ...$this->journeyColours($brand),
            ...$this->quoteIdentity($brand),
        ]);
    }

    public function store(Request $request, string $product, PublicQuoteJourney $journey): RedirectResponse
    {
        $definition = $journey->definition($product);
        $steps = array_keys($definition['steps']);
        $this->guard($request);
        $answers = $request->validate($this->rules($definition['steps'][$steps[0]], $request));
        $this->guardMileage($answers, $product);
        $token = $journey->begin($product, $answers);

        return redirect()->route('quote.resume', $token)->with('status', 'Your answers have been saved.');
    }

    public function resume(string $token, PublicQuoteJourney $journey, TaxiFormCatalogue $catalogue, BrokerReferralService $referrals): View|Response
    {
        try {
            $quotation = $journey->resume($token);
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() === 410) {
                return response()->view('quote.expired', $this->journeyColours(), 410);
            }

            throw $exception;
        }

        $definition = $this->present($quotation->product->code, $journey->definition($quotation->product->code));
        $proposal = $quotation->latestVersion?->proposal_data ?? [];
        $steps = $journey->visibleSteps($definition, $journey->answersFor($quotation), is_array($proposal) ? $proposal : []);
        $stepKey = array_key_exists($quotation->current_step, $steps)
            ? $quotation->current_step
            : (string) array_key_first($steps);

        if ($quotation->product->code === 'taxi') {
            $quotation = $journey->ensureRated($quotation);
            $proposal = $quotation->latestVersion?->proposal_data ?? [];
            $definition = $catalogue->apply($definition, $stepKey);
            $steps = $journey->visibleSteps($definition, $journey->answersFor($quotation), is_array($proposal) ? $proposal : []);
        }
        if ($stepKey === 'summary') {
            $referrals->sync($quotation);
        }

        $stored = $quotation->latestVersion?->proposal_data['answers'][$stepKey] ?? [];

        $brand = $quotation->brand;
        $exit = match ($brand?->code) {
            'G2I' => route('quote.g2i.home'),
            'HBR' => route('quote.all-sport.home'),
            default => route('quote.home'),
        };

        $lookupJourney = $quotation->product?->code === 'private_car'
            ? app(PublicCarJourney::class)->lookupRoute($quotation->brand)
            : null;

        return view('quote.step', [
            'definition' => $definition,
            'product' => $quotation->product->code,
            'terms' => PaymentTerms::forBrand($quotation->brand_id),
            'canBuy' => $journey->canBuy($quotation),
            'stepKey' => $stepKey,
            'step' => $steps[$stepKey],
            'steps' => $steps,
            'answers' => is_array($stored) ? $stored : [],
            'token' => $token,
            'quotation' => $quotation,
            ...$this->journeyColours($brand),
            'exitUrl' => $exit,
            'vehicleLookupUrl' => is_string($lookupJourney) ? route('quote.private-car.vehicle.brand', ['journey' => $lookupJourney]) : null,
            'nvtVehicleLookup' => $quotation->product?->code === 'private_car' && $brand instanceof Brand && app(PrivateCarProvider::class)->usesNvtVehicle($brand),
            ...$this->quoteIdentity($brand),
        ]);
    }

    public function update(Request $request, string $token, PublicQuoteJourney $journey): RedirectResponse
    {
        $quotation = $journey->resume($token);
        $definition = $journey->definition($quotation->product->code);
        $step = $definition['steps'][$quotation->current_step] ?? null;

        if (! is_array($step)) {
            abort(404);
        }

        $this->guard($request);

        if ($request->input('direction') === 'select') {
            $journey->selectResult($quotation, (int) $request->input('result'));

            return redirect()->route('quote.resume', $token);
        }

        if ($request->input('direction') === 'buy') {
            $journey->beginPurchase($quotation);

            return redirect()->route('quote.resume', $token);
        }

        if ($request->input('direction') === 'pay') {
            $validated = $request->validate([
                'frequency' => ['required', 'in:annual,monthly'],
                'cardholder' => ['required', 'string', 'max:80'],
                'card_last4' => ['required', 'digits:4'],
                'understood' => ['accepted'],
            ]);
            $premium = (string) ($quotation->latestVersion?->proposal_data['selection']['premium'] ?? '0');
            $terms = PaymentTerms::forBrand($quotation->brand_id);
            $payable = $validated['frequency'] === 'monthly' ? $terms->monthly($premium)['total'] : $terms->annualTotal($premium);
            $journey->recordSimulatedPurchase($quotation, [
                'frequency' => $validated['frequency'],
                'cardholder' => $validated['cardholder'],
                'card_last4' => $validated['card_last4'],
                'payable' => $payable,
            ]);

            return redirect()
                ->route('quote.resume', $token)
                ->with('status', 'Simulated payment recorded. Nothing was sent to Worldpay or Open GI, and no cover was issued.');
        }

        if ($request->input('direction') === 'reserve') {
            $journey->reserve($quotation);

            return redirect()
                ->route('quote.resume', $token)
                ->with('status', 'Your quotation has been saved and a callback requested. This is not a bound insurance policy.');
        }

        $direction = $request->input('direction') === 'previous' ? 'previous' : 'next';
        $answers = $direction === 'previous'
            ? $request->only(array_column($step['fields'], 'name'))
            : $request->validate($this->rules($step, $request));

        if ($direction === 'next') {
            $this->guardMileage($answers, (string) $quotation->product?->code);
        }

        $journey->advance($quotation, $answers, $direction);

        return redirect()->route('quote.resume', $token)->with('status', 'Your answers have been saved.');
    }

    public function move(Request $request, string $token, PublicQuoteJourney $journey): RedirectResponse
    {
        $quotation = $journey->resume($token);
        $journey->moveTo($quotation, (string) $request->input('step'));

        return redirect()->route('quote.resume', $token);
    }

    /**
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>
     */
    private function rules(array $step, Request $request): array
    {
        $rules = [];

        foreach ($step['fields'] ?? [] as $field) {
            if (isset($field['show_when']) && ! $this->answerShown($request->input($field['show_when']['field']), (string) $field['show_when']['value'])) {
                continue;
            }

            $showFields = $field['show_when_fields'] ?? [];
            $showValues = $field['show_when_values'] ?? [];

            if ($showFields !== [] && ! $this->anyAnswerShown($request, $showFields, $showValues)) {
                continue;
            }

            $rules[$field['name']] = $field['rules'];

            if (isset($field['max_vehicle_age'])) {
                $limit = (int) $field['max_vehicle_age'];
                $rules[$field['name']][] = function (string $attribute, mixed $value, \Closure $fail) use ($limit): void {
                    if ($value !== null && $value !== '' && ((int) date('Y') - (int) $value) > $limit) {
                        $fail('The vehicle cannot be more than '.$limit.' years old.');
                    }
                };
            }
        }

        return $rules;
    }

    /**
     * @param  list<string>  $fields
     * @param  list<string>  $values
     */
    private function anyAnswerShown(Request $request, array $fields, array $values): bool
    {
        foreach ($fields as $field) {
            $chosen = $request->input($field);

            foreach ($values as $value) {
                if ($this->answerShown($chosen, (string) $value)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function guard(Request $request): void
    {
        if ($request->filled('company_website')) {
            throw ValidationException::withMessages([
                'company_website' => 'The quotation could not be saved.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private function present(string $product, array $definition): array
    {
        if ($product !== 'taxi' || ! (bool) config('integrations.providers.nvt.enabled', false)) {
            return $definition;
        }

        $definition['notice'] = 'The price comes back from the insurer panel and is saved in Eòlas. This page does not take payment or issue cover.';
        $definition['steps']['vehicle']['intro'] = 'Search the registration. Confirm the vehicle, or enter the details yourself.';
        $definition['steps']['cover']['intro'] = 'Choose the cover from the insurer lists.';

        return $definition;
    }

    /**
     * @return array{quoteLogo?: string, quoteLogoAlt?: string, quoteLogoWide?: bool}
     */
    private function quoteIdentity(?Brand $brand): array
    {
        if (! is_string($brand?->logo_path) || $brand->logo_path === '') {
            return [];
        }

        return [
            'quoteLogo' => $brand->logo_path,
            'quoteLogoAlt' => $brand->name,
            'quoteLogoWide' => true,
        ];
    }

    /**
     * @return array{brandColour: string, quoteButtonColour: ?string}
     */
    private function journeyColours(?Brand $brand = null): array
    {
        return [
            'brandColour' => $this->colour($brand),
            'quoteButtonColour' => $this->quoteButton($brand),
        ];
    }

    private function quoteButton(?Brand $brand = null): ?string
    {
        $brand ??= Brand::query()->where('code', config('quote.brand_code', 'RIV'))->first();
        $colour = $brand?->quote_button_colour;

        return is_string($colour) && preg_match('/^#[0-9A-Fa-f]{6}$/', $colour) === 1 ? $colour : null;
    }

    private function colour(?Brand $brand = null): string
    {
        $brand ??= Brand::query()->where('code', config('quote.brand_code', 'RIV'))->first();

        return safe_hex($brand?->primary_colour);
    }

    private function got2(): Brand
    {
        return $this->onlineCarBrand('G2I');
    }

    private function onlineCarBrand(string $code): Brand
    {
        $brand = Brand::query()->where('code', $code)->where('status', 'active')->first();

        if (! $brand instanceof Brand || ! $brand->products()->where('products.code', 'private_car')->wherePivot('is_active', true)->exists()) {
            abort(404);
        }

        return $brand;
    }

    private function privateCarShow(Brand $brand, string $exitUrl, string $formAction, PublicQuoteJourney $journey): View
    {
        Context::add('brand_id', $brand->id);
        $lookupJourney = app(PublicCarJourney::class)->lookupRoute($brand);
        $definition = $journey->definition('private_car');
        $steps = $journey->visibleSteps($definition, []);
        $stepKey = (string) array_key_first($steps);

        return view('quote.step', [
            'definition' => $definition,
            'product' => 'private_car',
            'stepKey' => $stepKey,
            'step' => $steps[$stepKey],
            'steps' => $steps,
            'answers' => [],
            'token' => null,
            'quotation' => null,
            ...$this->journeyColours($brand),
            'exitUrl' => $exitUrl,
            'formAction' => $formAction,
            'vehicleLookupUrl' => is_string($lookupJourney) ? route('quote.private-car.vehicle.brand', ['journey' => $lookupJourney]) : route('quote.private-car.vehicle'),
            'nvtVehicleLookup' => app(PrivateCarProvider::class)->usesNvtVehicle($brand),
            ...$this->quoteIdentity($brand),
        ]);
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function guardMileage(array $answers, string $product): void
    {
        if (! in_array($product, ['private_car', 'taxi'], true)) {
            return;
        }

        $mileage = app(MotorJourneyAnswers::class)->mileageErrors($answers, '', $product);

        if ($mileage !== []) {
            throw ValidationException::withMessages($mileage);
        }
    }

    private function answerShown(mixed $actual, string $expected): bool
    {
        $actual = is_string($actual) ? $actual : '';

        return $actual === $expected || ($expected === 'yes' && $actual === 'Y');
    }

    private function privateCarStore(Request $request, Brand $brand, PublicQuoteJourney $journey): RedirectResponse
    {
        Context::add('brand_id', $brand->id);
        $definition = $journey->definition('private_car');
        $steps = array_keys($definition['steps']);
        $this->guard($request);
        $answers = $request->validate($this->rules($definition['steps'][$steps[0]], $request));
        $this->guardMileage($answers, 'private_car');
        $token = $journey->begin('private_car', $answers);

        return redirect()->route('quote.resume', $token)->with('status', 'Your answers have been saved.');
    }
}
