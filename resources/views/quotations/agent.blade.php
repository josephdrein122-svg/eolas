@extends(request()->header('X-Eolas-Fragment') === 'quote' ? 'layouts.quote-fragment' : 'layouts.app')
@section('content')
    <div data-quote-workspace data-quote-url="{{ $workspaceUrl }}">
    @php
        $stepOrder = ! empty($guidedSteps) ? array_keys($guidedSteps) : [];
        $stepIndex = array_search($guidedStep ?? '', $stepOrder, true);
        $stepNext = is_int($stepIndex) && isset($stepOrder[$stepIndex + 1]) ? $stepOrder[$stepIndex + 1] : '';
        $stepPrev = is_int($stepIndex) && $stepIndex > 0 ? $stepOrder[$stepIndex - 1] : '';
    @endphp
    @if (session('status'))
        <p class="quote-save" role="status">{{ session('status') }}</p>
    @endif
    @php
        $summaryName = $quotation->customer?->display_name ?? 'Customer not recorded';
        $sportValues = is_array($quotation->latestVersion?->proposal_data['motor_risk']['values'] ?? null)
            ? $quotation->latestVersion->proposal_data['motor_risk']['values']
            : [];
        $sportLabel = trim((string) ($sportValues['sporting_profession'] ?? ''));

        if (strtolower($sportLabel) === 'other') {
            $sportLabel = trim((string) ($sportValues['sporting_profession_other'] ?? ''));
            $sportLabel = $sportLabel !== '' ? $sportLabel : 'Other';
        }

        $clubLabel = trim((string) ($sportValues['team_club'] ?? ''));
        $showRiskCount = true;
        $allSportDesk = $quotation->brand?->code === 'HBR';
        $quoteStatus = $quotation->workflowLabel();

        if (filled($quotation->purchased_broker_reference)) {
            $quoteStatus = 'Payment successful';
        }
        $summaryInitials = $quotation->customer?->initials() ?? '';
    @endphp
    <header @class(['quote-summary', 'is-command' => empty($guided)])>
        @if (empty($guided))
            
        <style>
p.placement-banner.is-info {
    display: none;
}
.quote-command-main {
    position: relative;
    padding-right: 130px;
}
img.action.menu {
    width: 20px;
    vertical-align: bottom;
}
details.quote-menu.circle summary {
    border-radius: 50px;
    border: 1.5px solid #00a9a5;
}
.quote-edit-risk-btn {
    position: absolute;
    top: 0;
    right: 0;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    white-space: nowrap;
    text-decoration: none;
}

.quote-edit-risk-icon {
    width: 16px;
    height: 16px;
    object-fit: contain;
    flex-shrink: 0;
}

@media (max-width: 768px) {
    .quote-command-main {
        padding-right: 0;
        display: flex;
        flex-direction: column;
        align-items: flex-start;
    }

    .quote-edit-risk-btn {
        position: static;
        align-self: flex-end;
        margin-bottom: 12px;
    }
}

        </style>

<div class="quote-command-main">

    <a class="btn quote-edit-risk-btn"
       href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'customer']) }}">
        <img src="{{ asset('brand/aonad-icons/edit.svg') }}"
             alt=""
             class="quote-edit-risk-icon">
        <span>Edit risk</span>
    </a>

    <h1>
        <span class="quote-code">{{ $quotation->reference }} — {{ $summaryName }}</span>
        <span @class(['status-pill', 'is-selected' => $quoteSelection && empty($selectionNeedsReview)])>{{ $quoteStatus }}</span>
        <x-info-tip>Opening this page does not contact an insurer. Cover starts when the policy is issued.</x-info-tip>
    </h1>

    <div class="quote-meta-row">
        @include('quotations.partials.open-gi-copy')
        <span>Version {{ $quotation->latestVersion?->version_number ?? '—' }} · Updated {{ uk_datetime($quotation->updated_at) }}</span>
        <span class="is-blue">{{ $quotation->brand?->name ?? 'No brand' }} · {{ $quotation->product?->name ?? 'No product' }}</span>
        @if ($showRiskCount)
            <span class="is-amber">{{ $filled }}/{{ $total }} risk fields recorded</span>
        @endif
        @if ($allSportDesk && $sportLabel !== '')
            <span class="is-pink">{{ $sportLabel }}@if ($clubLabel !== '') · {{ $clubLabel }}@endif</span>
        @endif
    </div>

</div>

        @else
            <h1 class="sr-only">{{ $quotation->reference }} — {{ $summaryName }}</h1>
        @endif
        <div class="quote-summary-grid context-strip">
            <div class="quote-summary-group">
                <span class="quote-summary-kicker">Customer</span>
                <div class="quote-summary-person">
                    <span class="quote-avatar" aria-hidden="true">{{ $summaryInitials !== '' ? $summaryInitials : '—' }}</span>
                    <div>
                        <p class="quote-summary-heading">
                            @if ($quotation->customer)
                                <a href="{{ route('customers.show', $quotation->customer) }}">{{ $summaryName }}</a>
                            @else
                                {{ $summaryName }}
                            @endif
                        </p>
                        <p>{{ $quotation->customer?->reference ?? 'No customer reference' }}</p>
                    </div>
                </div>
            </div>
            <div class="quote-summary-group">
                <span class="quote-summary-kicker">Product</span>
                <p class="quote-summary-title">{{ $quotation->product?->name ?? 'Quotation' }}</p>
                <p>{{ $quotation->brand?->name ?? 'Brand not recorded' }}</p>
                @if ($sportLabel !== '')
                    <p class="quote-specialist">{{ $sportLabel }}@if ($clubLabel !== '') · {{ $clubLabel }}@endif</p>
                @endif
            </div>
            <div class="quote-summary-group">
                <span class="quote-summary-kicker">Quotation</span>
                <div class="quote-summary-title quote-code" id="quote-reference">{{ $quotation->reference }}@include('quotations.partials.open-gi-copy')</div>
                <p>Version {{ $quotation->latestVersion?->version_number ?? '—' }} · Updated {{ uk_datetime($quotation->updated_at) }}
                    @if ($showRiskCount)
                        · {{ $filled }}/{{ $total }} risk fields
                    @endif
                </p>
            </div>
            <div class="quote-summary-group quote-summary-status">
                <span class="quote-summary-kicker">Status <x-info-tip>Opening this page does not contact an insurer. Cover starts when the policy is issued.</x-info-tip></span>
                <p @class(['status-pill', 'is-selected' => $quoteSelection && empty($selectionNeedsReview)])>{{ $quoteStatus }}</p>
                <p>{{ $quotation->creator?->name ?? 'Unassigned' }}</p>
            </div>
            <details class="quote-menu circle">
                <summary>
                    <img src="{{ asset('brand/aonad-icons/dots.svg') }}" alt="" class="action menu">
                </summary>
                <div>
                    @if ($quotation->customer)
                        <a href="{{ route('customers.show', $quotation->customer) }}">Customer record</a>
                    @endif
                    @if (! empty($guided))
                        <a href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => 'overview']) }}" data-quote-nav>Open the quotation workspace</a>
                    @elseif ($quotation->product?->code === 'private_car')
                        <a href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'customer']) }}" data-quote-nav>External Quote</a>
                    @endif
                    <a href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => 'versions']) }}" data-quote-nav>Quote history</a>
                    <a href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => 'activity']) }}" data-quote-nav>Activity</a>
                    @if (isset($productSections[$section]) && auth()->user()->hasPermission('quotes.create'))
                        <button form="quote-section-form" type="submit" name="intent" value="version">Save as a new version</button>
                    @endif
                    @if ($quotation->product?->code === 'private_car')
                        @php $customerJourney = public_car_journey($quotation->brand); @endphp
                        @if (is_string($customerJourney))
                            <a href="{{ $customerJourney }}" target="_blank" rel="noopener">Customer quotation</a>
                        @endif
                        @include('quotations.partials.ionad-code-button')
                    @endif
                </div>
            </details>
        </div>
        @if (empty($guided) && $section === 'overview')
            <div class="quote-command-actions">
                @include('quotations.partials.ionad-code-button')
                @include('quotations.partials.open-gi-action', ['label' => 'Send to Broker', 'class' => 'btn quote-btn-dark'])
                @if ($quoteSelection)
                    <a class="btn btn-primary" href="{{ route('quotations.purchase', $quotation) }}">Continue to purchase</a>
                @endif
            </div>
        @endif
    </header>
    @if (empty($guided) && $section === 'overview')
        @if (is_array($availability ?? null) && str_contains((string) ($availability['detail'] ?? ''), 'No quotation request is sent.'))
            <p class="hint">{{ $availability['detail'] }}</p>
        @endif
    @endif
    @include('quotations.partials.open-gi-send-dialog')
    @if (! empty($guided) && ! empty($guidedSteps))
        <nav class="journey-steps" aria-label="Quotation steps">
            <ol>
                @foreach ($guidedSteps as $key => $label)
                    @php
                        $journeyState = ($guidedStep ?? '') === $key
                            ? ($errors->any() ? 'error' : 'current')
                            : (! empty($sectionComplete[$key]) ? 'complete' : 'upcoming');
                    @endphp
                    <li @class(['is-complete' => $journeyState === 'complete', 'is-current' => $journeyState === 'current', 'is-upcoming' => $journeyState === 'upcoming', 'is-error' => $journeyState === 'error'])>
                        <a href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => $key]) }}" data-quote-nav @if ($journeyState === 'current') aria-current="step" @endif>
                            <span class="journey-mark" aria-hidden="true">@if ($journeyState === 'complete')✓@else{{ $loop->iteration }}@endif</span>
                            <span class="journey-name">{{ $label }}</span>
                        </a>
                    </li>
                @endforeach
            </ol>
        </nav>
    @endif
    @if (empty($guided))
            <nav class="tabs quote-sections quote-sections-compact" aria-label="Quotation sections">
                @foreach (['overview' => 'Overview', 'results' => 'Insurer results', 'documents' => 'Documents', 'activity' => 'Activity', 'notes' => 'Notes'] as $key => $label)
                    <a href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => $key]) }}" data-quote-nav @class(['active' => $section === $key])>{{ $label }}</a>
                @endforeach
                <a href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'customer']) }}">Edit quotation</a>
                <details class="quote-more">
                    <summary>More</summary>
                    <div>
                        @foreach ($tabs as $key => $label)
                            @if (! in_array($key, ['overview', 'results', 'activity', 'documents', 'notes'], true))
                                <a href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => $key]) }}" data-quote-nav>
                                    <x-icon :name="['customer' => 'users', 'vehicle' => 'car', 'address' => 'building', 'drivers' => 'team', 'cover' => 'policy', 'market' => 'finance', 'specialist' => 'sliders', 'versions' => 'file'][$key] ?? 'quote'" />
                                    {{ $label }}
                                </a>
                            @endif
                        @endforeach
                    </div>
                </details>
            </nav>
    @endif

    @if ($section === 'customer')
        <section class="quote-stage">
            @include('quotations.partials.call-script', ['script' => 'customer', 'plain' => true])
            <article class="quote-panel customer-card">
                <header class="customer-card-head">
                    <div>
                        <p class="quote-kicker">Customer</p>
                        <h2>{{ $quotation->customer?->display_name ?? 'Customer not recorded' }}</h2>
                    </div>
                    <dl class="customer-meta">
                        <div><dt>Reference</dt><dd>{{ $quotation->customer?->reference ?? 'No customer reference' }}</dd></div>
                        <div><dt>Brand</dt><dd>{{ $quotation->brand?->name ?? 'Not recorded' }}</dd></div>
                        <div><dt>Product</dt><dd>{{ $quotation->product?->name ?? 'Not recorded' }}</dd></div>
                    </dl>
                </header>
                @if ($quotation->customer && auth()->user()->hasPermission('quotes.create'))
                    <form id="quote-customer-form" class="form-grid" method="post" action="{{ route('quotations.agent.customer', $quotation) }}" data-quote-save data-wait="Saving the customer">
                        @csrf
                        @method('PUT')
                        @if (! empty($guided))
                            <input type="hidden" name="journey" value="guided">
                        @endif
                        @php
                            $savedTitle = trim((string) old('title', $quotation->customer->title));

                            if ($savedTitle === '') {
                                $savedTitle = trim((string) ($answers['driver']['title'] ?? ''));
                            }
                            $titleMatched = false;
                        @endphp
                        <div class="field">
                            <label for="customer_title">Title</label>
                            @if (($customerTitles ?? []) !== [])
                                <select id="customer_title" name="title" data-searchable>
                                    <option value="">Select</option>
                                    @foreach ($customerTitles as $code => $label)
                                        @php
                                            $chosen = strcasecmp($savedTitle, (string) $code) === 0 || strcasecmp($savedTitle, (string) $label) === 0;
                                            $titleMatched = $titleMatched || $chosen;
                                        @endphp
                                        <option value="{{ $code }}" @selected($chosen)>{{ $label }}</option>
                                    @endforeach
                                    @if ($savedTitle !== '' && ! $titleMatched)
                                        <option value="{{ $savedTitle }}" selected>{{ $savedTitle }}</option>
                                    @endif
                                </select>
                            @else
                                <input id="customer_title" name="title" value="{{ $savedTitle }}" maxlength="40" autocomplete="honorific-prefix">
                            @endif
                            <span class="field-tick" data-field-tick hidden>
                                <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="8"/><path d="M4.2 8.2 6.7 10.6 11.6 5.6" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                <span class="sr-only">Completed</span>
                            </span>
                        </div>
                        <div class="field">
                            <label for="customer_first_name">First name</label>
                            <input id="customer_first_name" name="first_name" value="{{ old('first_name', $quotation->customer->first_name) }}" required maxlength="80" autocomplete="given-name">
                            @error('first_name')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="customer_last_name">Surname</label>
                            <input id="customer_last_name" name="last_name" value="{{ old('last_name', $quotation->customer->last_name) }}" required maxlength="80" autocomplete="family-name">
                            @error('last_name')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="customer_email">Email address</label>
                            <input id="customer_email" name="email" type="email" value="{{ old('email', $quotation->customer->email) }}" maxlength="255" autocomplete="email">
                            @error('email')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="customer_phone">Telephone number</label>
                            <input id="customer_phone" name="phone" type="tel" value="{{ old('phone', $quotation->customer->phone ?: $quotation->customer->mobile) }}" maxlength="30" autocomplete="tel">
                            @error('phone')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                    </form>
                @endif
            </article>
            @if (! empty($guided) && $stepNext !== '')
                <div class="quote-dock-clearance" aria-hidden="true"></div>
                <div class="quote-dock">
                    @if ($quotation->customer && auth()->user()->hasPermission('quotes.create'))
                        <button class="btn btn-primary" type="submit" form="quote-customer-form">Save and continue</button>
                    @endif
                    <a class="btn" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => $stepNext]) }}" data-quote-nav>Continue</a>
                </div>
            @endif
        </section>
    @elseif (isset($productSections[$section]))
        @if ($section === 'vehicle' && $quotation->product?->code === 'private_car' && ($vehicleProvider ?? '') === 'nvt')
            @include('quotations.partials.vehicle-verification-status')
        @endif
        @if ($section === 'vehicle' && $quotation->product?->code === 'private_car' && ($vehicleProvider ?? '') === 'open_gi' && auth()->user()->hasPermission('quotes.create'))
            <form id="open-gi-vehicle-specification" method="post" action="{{ route('quotations.agent.vehicle-specification', $quotation) }}" data-quote-save data-wait="Confirming the vehicle specification">
                @csrf
                @if (! empty($guided))
                    <input type="hidden" name="journey" value="guided">
                    <input type="hidden" name="step" value="vehicle">
                @endif
            </form>
        @endif
        <form id="quote-section-form" class="quote-stage" method="post" action="{{ route('quotations.agent.update', $quotation) }}" data-quote-save data-product="{{ $quotation->product?->code }}" data-wait="Saving the quotation">
            @csrf
            @method('PUT')
            <input type="hidden" name="section" value="{{ $section }}">
            @if (! empty($guided))
                <input type="hidden" name="journey" value="guided">
                <input type="hidden" name="next" value="{{ $stepNext }}">
            @endif
            @if ($section === 'vehicle' && $profile && filled($profile->values['usage'] ?? null) && ($vehicleProvider ?? '') === 'open_gi')
                <p class="hint">An earlier vehicle-usage answer is kept with this quotation. The six questions below are the answers prepared for Open GI. Continue does not depend on the earlier answer.</p>
            @elseif ($section === 'vehicle' && $profile && filled($profile->values['usage'] ?? null))
                <p class="hint">An earlier vehicle-usage answer is kept with this quotation. Continue does not depend on that earlier answer.</p>
            @endif
            @foreach ($productSections[$section]['fields'] as $field)
                @if (($field['type'] ?? '') === 'hidden')
                    <input type="hidden" name="risk[{{ $field['name'] }}]" value="{{ old('risk.'.$field['name'], $answers[$section][$field['name']] ?? '') }}" data-vehicle-meta="{{ $field['name'] }}">
                @endif
            @endforeach
            @php
                $groupPlans = [
                    'vehicle' => [
                        ['Vehicle registration', ['registration']],
                        ['Vehicle details', ['make', 'model', 'year', 'engine_size', 'seats', 'fuel', 'vehicle_value']],
                        ['Ownership and keeping', ['permitted_drivers', 'owner', 'keeper', 'daytime_parking', 'overnight_parking']],
                        ['Vehicle usage', ['commuting', 'personal_business', 'employer_business', 'another_business', 'carriage_of_goods', 'extended_use']],
                        ['Mileage', ['annual_mileage', 'private_mileage', 'business_mileage']],
                        ['Additional information', ['vehicle_modified', 'modification_details']],
                    ],
                    'driver' => [
                        ['Personal information', ['title', 'gender', 'date_of_birth', 'marital_status']],
                        ['Occupation and employment', ['employment_status', 'occupation', 'employers_business', 'industry', 'employer_business_type', 'occupation_full_time', 'sporting_profession', 'sporting_profession_other', 'team_club', 'homeowner']],
                        ['Driving licence', ['licence_type', 'licence_date', 'licence_held', 'licence_unit', 'licence_country', 'uk_resident_since_birth', 'uk_resident_since', 'licence_number', 'ncb_years', 'ncb_protected', 'ncb_country', 'ncb_type']],
                        ['Claims and convictions', ['convictions', 'conviction_details', 'conviction_date', 'claims', 'claim_details', 'claim_date', 'claim_value']],
                        ['Medical disclosures', ['medical_condition', 'medical_details']],
                    ],
                    'address' => [
                        ['Address lookup', ['postcode', 'address_line_1', 'address_line_2', 'city', 'vehicle_kept_at_address', 'overnight_postcode']],
                    ],
                    'cover' => [
                        ['Cover requirements', ['cover_type', 'voluntary_excess', 'household_vehicles']],
                        ['Policy start', ['inception_date']],
                        ['Previous insurance', ['previous_insurer']],
                        ['Refusals and cancellations', ['insurance_refused', 'insurance_cancelled']],
                        ['Underwriting disclosures', ['disclosures']],
                    ],
                ];
                $visibleFields = array_values(array_filter($productSections[$section]['fields'], fn ($field) => ($field['type'] ?? '') !== 'hidden'));
                $usedNames = [];
                $panels = [];
                foreach ($groupPlans[$section] ?? [] as [$panelTitle, $panelNames]) {
                    $matched = array_values(array_filter($visibleFields, fn ($field) => in_array($field['name'], $panelNames, true)));
                    if ($matched !== []) {
                        $panels[] = ['title' => $panelTitle, 'fields' => $matched];
                        foreach ($matched as $matchedField) {
                            $usedNames[] = $matchedField['name'];
                        }
                    }
                }
                $remainingFields = array_values(array_filter($visibleFields, fn ($field) => ! in_array($field['name'], $usedNames, true)));
                if ($remainingFields !== []) {
                    $panels[] = ['title' => $productSections[$section]['label'], 'fields' => $remainingFields];
                }
            @endphp
            <div class="quote-layout quote-layout-single">
                <div class="quote-main">
                    @foreach ($panels as $panel)
                        <section class="quote-panel" id="panel-{{ \Illuminate\Support\Str::slug($panel['title']) }}">
                            @if (in_array($section, ['history', 'convictions'], true) && $loop->first)
                                @include('quotations.partials.call-script', ['script' => 'history', 'label' => 'Script'])
                            @endif
                            @if ($section === 'driver' && $panel['title'] === 'Claims and convictions')
                                @include('quotations.partials.call-script', ['script' => 'history', 'label' => 'Script'])
                            @endif
                            @if (collect($panel['fields'])->contains(fn (array $field): bool => str_starts_with((string) ($field['name'] ?? ''), 'ncb_')))
                                @include('quotations.partials.call-script', ['script' => 'ncb', 'label' => 'No-claims bonus'])
                            @endif
                            @if ($section === 'driver' && $panel['title'] === 'Personal information')
                                <h2>Main driver — {{ $quotation->customer?->display_name ?: 'Proposer' }}</h2>
                                <p class="hint">Driving and personal information for the person applying for this insurance.</p>
                            @else
                                <h2>{{ $panel['title'] }}</h2>
                            @endif
                            @if ($loop->first && $quotation->product?->code !== 'private_car')
                                <p class="hint">{{ $productSections[$section]['note'] }}</p>
                            @endif
                            @if ($section === 'address' && $panel['title'] === 'Address lookup' && filled($answers['address']['address_line_1'] ?? null))
                                <div class="address-selected">
                                    <p>{{ collect([$answers['address']['address_line_1'] ?? null, $answers['address']['address_line_2'] ?? null, $answers['address']['city'] ?? null, $answers['address']['postcode'] ?? null])->filter(fn ($line) => filled($line))->implode(', ') }}</p>
                                    <button class="btn btn-secondary" type="button" data-address-edit>Edit address</button>
                                </div>
                            @endif
                            <div class="form-grid">
                                @foreach ($panel['fields'] as $field)
                                    @if ($section === 'driver' && $field['name'] === 'title')
                                        @continue
                                    @endif
                                    @include('quotations.partials.quote-field', ['field' => $field, 'section' => $section])
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                    @if ($quotation->product?->code === 'private_car' && $section === 'driver' && $profile)
                        <section class="quote-panel" id="panel-additional-drivers">
                            @include('quotations.partials.additional-drivers')
                        </section>
                    @endif
                </div>
            </div>
            @if ($errors->any())
                <div class="banner">{{ $errors->first() }}</div>
            @endif
            @if (auth()->user()->hasPermission('quotes.create'))
                <div class="quote-dock-clearance" aria-hidden="true"></div>
                <div class="quote-dock">
                    @if (! empty($guided) && $stepPrev !== '')
                        <a class="btn" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => $stepPrev]) }}" data-quote-nav>Back</a>
                    @endif
                    @if ($quotation->product?->code === 'private_car' && $section === 'vehicle' && ($vehicleProvider ?? 'nvt') === 'open_gi')
                        <button class="btn" type="submit" name="intent" value="identify">Identify with Open GI</button>
                    @endif
                    <button class="btn" type="submit" name="intent" value="save">Save draft</button>
                    @if (! empty($guided))
                        <button class="btn btn-primary" type="submit" name="intent" value="continue">Continue</button>
                    @endif
                </div>
            @endif
        </form>
    @elseif ($section === 'review')
        <section class="quote-stage">
            <header class="quote-panel quote-page-head">
                <h2>Review your quotation</h2>
                <p>Check the information below before requesting insurer prices.</p>
            </header>
            @php
                $storedSelections = $quotation->latestVersion?->proposal_data['motor_risk']['selections'] ?? [];
                $reviewValue = function (string $group, string $name) use ($answers, $productSections, $storedSelections): string {
                    $value = trim((string) ($answers[$group][$name] ?? ''));
                    $storedLabel = is_array($storedSelections[$name] ?? null) ? trim((string) ($storedSelections[$name]['label'] ?? '')) : '';
                    if ($storedLabel !== '') {
                        return $storedLabel;
                    }
                    if ($value === '') {
                        return 'Not recorded';
                    }
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
                        return \Illuminate\Support\Carbon::parse($value)->format('d/m/Y');
                    }
                    foreach ($productSections[$group]['fields'] ?? [] as $field) {
                        if (($field['name'] ?? '') === $name && isset($field['options'][$value]) && is_string($field['options'][$value])) {
                            return $field['options'][$value];
                        }
                    }
                    return $value;
                };
                $reviewRegistration = strtoupper(preg_replace('/\s+/', '', (string) ($answers['vehicle']['registration'] ?? '')) ?? '');
                if (preg_match('/^[A-Z]{2}\d{2}[A-Z]{3}$/', $reviewRegistration) === 1) {
                    $reviewRegistration = substr($reviewRegistration, 0, 4).' '.substr($reviewRegistration, 4);
                }
                if ($quotation->product?->code === 'private_car') {
                    $reviewCards = [
                        'customer' => ['Customer', $quotation->customer?->display_name ?? 'Not recorded', array_filter([$quotation->customer?->email, $quotation->customer?->phone, $quotation->customer?->reference]), 'M12 12a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM6 18a6 6 0 0 1 12 0'],
                        'vehicle' => ['Vehicle', trim($reviewValue('vehicle', 'make').' '.($answers['vehicle']['model'] ?? '')) ?: 'Not recorded', array_filter([$reviewRegistration, $reviewValue('vehicle', 'fuel')]), 'M3 13l2-5h14l2 5M5 16h2M17 16h2'],
                        'driver' => ['Drivers', $reviewValue('driver', 'occupation'), [$reviewValue('driver', 'date_of_birth'), $reviewValue('driver', 'licence_type')], 'M4 7h16v10H4zM8 11h4'],
                        'address' => ['Address', $reviewValue('address', 'postcode'), array_filter([$answers['address']['address_line_1'] ?? null, $answers['address']['city'] ?? null]), 'M12 21s7-6 7-11a7 7 0 1 0-14 0c0 5 7 11 7 11z'],
                        'cover' => ['Cover', $reviewValue('cover', 'cover_type'), [$reviewValue('cover', 'inception_date'), $reviewValue('cover', 'voluntary_excess')], 'M6 6h12v12H6zM9 12h6'],
                    ];
                } else {
                    $reviewCards = [
                        'customer' => ['Customer', $quotation->customer?->display_name ?? 'Not recorded', array_filter([$quotation->customer?->email, $quotation->customer?->phone, $quotation->customer?->reference]), 'M12 12a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM6 18a6 6 0 0 1 12 0'],
                    ];
                    foreach ($productSections as $reviewKey => $reviewSection) {
                        $reviewLines = [];
                        foreach (array_slice($reviewSection['fields'] ?? [], 0, 3) as $reviewField) {
                            if (($reviewField['type'] ?? '') === 'hidden') {
                                continue;
                            }
                            $reviewLines[] = $reviewValue($reviewKey, (string) $reviewField['name']);
                        }
                        $reviewCards[$reviewKey] = [$reviewSection['label'], $reviewLines[0] ?? 'Not recorded', array_slice($reviewLines, 1), 'M6 6h12v12H6zM9 12h6'];
                    }
                }
            @endphp
            <div class="review-grid">
                @foreach ($reviewCards as $key => [$title, $headline, $lines, $icon])
                    <article class="quote-panel review-card">
                        <header>
                            <span class="review-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="{{ $icon }}" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                            <h3>{{ $title }}</h3>
                            <span @class(['review-state', 'is-complete' => ! empty($sectionComplete[$key])])>{{ ! empty($sectionComplete[$key]) ? 'Complete' : 'Needs attention' }}</span>
                        </header>
                        <p class="review-headline">{{ $headline }}</p>
                        <div class="review-lines">
                            @foreach ($lines as $line)
                                @if (filled($line) && $line !== 'Not recorded')
                                    <p>{{ $line }}</p>
                                @endif
                            @endforeach
                        </div>
                        @if (! empty($guided))
                            <a class="review-edit" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => $key]) }}" data-quote-nav>Edit</a>
                        @endif
                    </article>
                @endforeach
            </div>
            @if ($quotation->product?->code === 'private_car')
                @php
                    $reviewGroups = [
                        'Vehicle usage' => ['vehicle', ['commuting', 'personal_business', 'employer_business', 'another_business', 'carriage_of_goods', 'extended_use', 'vehicle_modified']],
                        'Driver history' => ['driver', ['claims', 'convictions', 'ncb_protected', 'residency_period', 'residency_unit']],
                    ];
                    $reviewLabel = function (string $group, string $name) use ($productSections): string {
                        foreach ($productSections[$group]['fields'] ?? [] as $field) {
                            if (($field['name'] ?? '') === $name) {
                                return (string) ($field['label'] ?? $name);
                            }
                        }

                        return $name;
                    };
                @endphp
                <details class="quote-accordion">
                    <summary>
                        <span>
                            <strong>Usage and history</strong>
                            <small>Review the vehicle-use declarations and driving history.</small>
                        </span>
                    </summary>
                    <div class="quote-accordion-body">
                    @foreach ($reviewGroups as $groupTitle => [$group, $names])
                        <h3>{{ $groupTitle }}</h3>
                        <dl class="answer-list">
                            @foreach ($names as $name)
                                @php
                                    $reviewAnswer = $reviewValue($group, $name);
                                    $reviewName = match ($name) {
                                        'residency_period' => 'Years resident in the UK',
                                        'residency_unit' => 'Residency',
                                        default => $reviewLabel($group, $name),
                                    };
                                    if ($name === 'residency_unit' && in_array(strtoupper((string) $reviewAnswer), ['Y', 'YEARS', 'YEAR'], true)) {
                                        $reviewAnswer = 'Years';
                                    }
                                    $reviewMissing = ! filled($reviewAnswer) || $reviewAnswer === 'Not recorded';
                                @endphp
                                <div><dt>{{ $reviewName }}</dt><dd>{{ $reviewMissing ? (empty($sectionComplete[$group]) ? 'Needs attention' : 'Not answered') : $reviewAnswer }}</dd></div>
                            @endforeach
                        </dl>
                    @endforeach
                    </div>
                </details>
            @endif
            @php
                $missingSource = $quotation->product?->code === 'private_car'
                    ? ['customer' => 'Customer', 'vehicle' => 'Vehicle', 'driver' => 'Drivers', 'address' => 'Address', 'cover' => 'Cover']
                    : array_filter($guidedSteps ?? [], fn ($label, $key) => ! in_array($key, ['review', 'results'], true), ARRAY_FILTER_USE_BOTH);
                $missingSections = array_filter($missingSource, fn ($label, $key) => empty($sectionComplete[$key]), ARRAY_FILTER_USE_BOTH);
                $ratingInDock = true;
            @endphp
            <div class="review-scripts">
                @include('quotations.partials.call-script', ['script' => 'consent', 'label' => 'Data consent'])
                @include('quotations.partials.call-script', ['script' => 'credit', 'label' => 'Credit checks'])
            </div>
            @if ($missingSections !== [])
                <section class="quote-panel readiness-panel">
                    <h2>Still needed</h2>
                    <ul class="readiness-links">
                        @foreach ($missingSections as $key => $label)
                            <li><a href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => $key]) }}" data-quote-nav>{{ $label }}</a></li>
                        @endforeach
                    </ul>
                </section>
            @endif
            @include('quotations.partials.private-car-rating-gate')
            @if (! empty($quoteSelection))
                <p class="banner">Selected: {{ $quoteSelection->insurer_name }} — {{ money((string) $quoteSelection->annual_premium) }} annual premium.</p>
            @endif
            @if ($stepPrev !== '')
                <div class="quote-dock-clearance" aria-hidden="true"></div>
                <div class="quote-dock">
                    <a class="btn" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => $stepPrev]) }}" data-quote-nav>Back</a>
                    @if ($quotation->product?->code === 'private_car')
                        @include('quotations.partials.rating-action')
                    @elseif ($quotation->product?->code === 'taxi' && auth()->user()->hasPermission('quotes.create'))
                        <form method="post" action="{{ route('quotations.agent.rate', $quotation) }}" data-wait="Requesting insurer quotations">
                            @csrf
                            <button class="btn btn-primary" type="submit">Get insurer quotes</button>
                        </form>
                    @endif
                </div>
            @endif
        </section>
    @elseif ($section === 'results')
        <section class="quote-stage" style="display:none;">
            @php
                $diagnosticResults = false;
                foreach ($results as $storedResult) {
                    if (($storedResult->response_data['diagnostic'] ?? false) === true) {
                        $diagnosticResults = true;
                    }
                }
            @endphp
            @if (is_array(session('rating_missing')) && session('rating_missing') !== [])
                <div class="banner">No request was sent. These answers are still required: {{ implode(', ', session('rating_missing')) }}.</div>
            @endif
            @if ($errors->any())
                <div class="banner">{{ $errors->first() }}</div>
            @endif
            @if ($quotation->product?->code === 'taxi' && is_array($readiness ?? null))
                @php
                    $readinessNote = trim((string) ($readiness['detail'] ?? ''));
                    $unplacedAnswers = is_array($readiness['unplaced'] ?? null) ? $readiness['unplaced'] : [];

                    if ($readinessNote === trim((string) ($readiness['headline'] ?? ''))) {
                        $readinessNote = '';
                    }
                @endphp
                <p class="results-status">
                    {{ $readiness['headline'] }}
                    @if ($readinessNote !== '' || $unplacedAnswers !== [])
                        <x-info-tip>
                            {{ $readinessNote }}
                            @if ($unplacedAnswers !== [])
                                These answers are stored on the quotation and are not in the confirmed NewBusinessQuote request: {{ implode(', ', $unplacedAnswers) }}.
                            @endif
                        </x-info-tip>
                    @endif
                </p>
                @if (($readiness['missing'] ?? []) !== [])
                    <div class="banner">These answers are still required: {{ implode(', ', $readiness['missing']) }}.</div>
                @endif
            @endif
            @if (auth()->user()->hasPermission('quotes.create') && ($readiness['state'] ?? '') === 'ready_to_rate' && $quotation->product?->code === 'taxi' && in_array($quotation->status, [\App\Enums\QuoteStatus::Draft, \App\Enums\QuoteStatus::Referred], true))
                <form method="post" action="{{ route('quotations.agent.rate', $quotation) }}" data-wait="Requesting insurer quotations">
                    @csrf
                    <button class="btn btn-primary" type="submit">Get Insurer Quotes</button>
                </form>
            @endif
            @if ((bool) config('eolas.quote_fixtures', false) && auth()->user()->hasPermission('quotes.create') && in_array($quotation->status, [\App\Enums\QuoteStatus::Draft, \App\Enums\QuoteStatus::Referred], true))
                <form method="post" action="{{ route('quotations.agent.fixtures', $quotation) }}" data-wait="Loading labelled test results">
                    @csrf
                    <button class="btn" type="submit">Load labelled test results</button>
                </form>
            @endif
        </section>
        <section class="quote-stage results-workspace" data-quote-results>
            <div class="results-main">
            <header class="results-head">
                <div>
                    <h2>Insurer Results</h2>
                    <p>Live quotes from your panel of insurers.</p>
                </div>
                <div class="results-actions">
                    @if (! empty($guided))
                        <a class="btn results-action" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']) }}" data-quote-nav>
                            <img src="{{ asset('brand/aonad-icons/history.svg') }}" alt="" width="16" height="16">
                            Re-Run
                        </a>
                        <a class="btn results-action" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'vehicle']) }}" data-quote-nav>
                            <img src="{{ asset('brand/aonad-icons/edit.svg') }}" alt="" width="16" height="16">
                            Edit
                        </a>
                    @endif
                </div>
            </header>
            @if (! empty($ratingAttemptHistorical))
                <p class="banner">These results are from rating attempt {{ $ratingAttempt?->attempt_number }}. They are not the latest run.</p>
            @endif
            @if (($quotation->latestVersion?->proposal_data['insurer_results_stale'] ?? false) === true)
                <p class="banner">The vehicle has changed since these insurer results were stored. The prices below belong to the earlier vehicle. Search and confirm the registration again before requesting a new price.</p>
            @endif
            @php
                $offeredQuote = function ($result): bool {
                    if ($result->outcome?->value !== 'quoted' || ! is_numeric($result->total)) {
                        return false;
                    }

                    $total = (float) $result->total;
                    $beforeIpt = $result->response_data['pre_ipt_premium'] ?? null;
                    $placeholder = $total === 1.0 || $total === 9999.0 || (is_numeric($beforeIpt) && (float) $beforeIpt === 1.0);

                    return ! $placeholder;
                };
                $customerPrices = app(\App\Services\Commercial\QuotedCustomerPrice::class);
                $customerPrices->prepare($results);
                $rankedResults = $results->sortBy(fn ($result) => $offeredQuote($result) ? $customerPrices->display($result)['amount'] : '999999999.99')->values();
                $quotedResults = $rankedResults->filter($offeredQuote)->values();
                $referredResults = $rankedResults->filter(fn ($result) => $result->outcome?->value === 'referred')->values();
                $declinedResults = $rankedResults->filter(fn ($result) => $result->outcome?->value === 'declined')->values();
                $otherResults = $rankedResults->reject(fn ($result) => $offeredQuote($result) || in_array($result->outcome?->value, ['referred', 'declined'], true))->values();
                $recommendedResultId = $quotedResults->first()?->id;
                $nvtQuoteId = $rankedResults->first(fn ($result) => filled($result->response_data['nvt_quote_id'] ?? null))?->response_data['nvt_quote_id'] ?? null;
                $nvtTransactionId = $rankedResults->first(fn ($result) => filled($result->response_data['transaction_id'] ?? null))?->response_data['transaction_id'] ?? null;
            @endphp
            @if (filled($nvtQuoteId))
                <p class="hint">NVT quote {{ $nvtQuoteId }}@if (filled($nvtTransactionId)), transaction {{ $nvtTransactionId }}@endif.</p>
            @endif
            @if ($quotedResults->isNotEmpty())
                @php
                    $coverFilters = $quotedResults
                        ->map(fn ($result) => trim((string) ($result->cover_type ?? '')))
                        ->filter(fn (string $cover): bool => $cover !== '')
                        ->unique()
                        ->values();
                @endphp
                <div class="results-toolbar">
                    <div class="results-filters">
                        <button class="filter-pill is-active" type="button" data-cover-filter="">All quotes</button>
                        @foreach ($coverFilters as $coverFilter)
                            <button class="filter-pill" type="button" data-cover-filter="{{ $coverFilter }}">{{ $coverFilter }}</button>
                        @endforeach
                    </div>
                    <label>Sort by annual premium
                        <select data-results-sort>
                            <option value="premium">Annual premium</option>
                            <option value="insurer">Insurer</option>
                            <option value="excess">Excess</option>
                        </select>
                    </label>
                    <div class="results-views">
                        <button class="btn is-active" type="button" data-results-view="cards">Cards</button>
                        <button class="btn" type="button" data-results-view="table">Table</button>
                    </div>
                </div>
            @endif
            @if ($quotedResults->isEmpty() && $rankedResults->isNotEmpty())
                @php
                    $approachedInsurers = $rankedResults
                        ->map(fn ($result) => $result->response_data['insurer_name'] ?? $result->insurer?->name)
                        ->filter(fn (mixed $name): bool => is_string($name) && $name !== '')
                        ->unique()
                        ->count();
                    $schemeResponses = $rankedResults->count();
                    $validationFailures = $rankedResults->filter(fn ($result) => $result->outcome?->value === 'validation_error')->count();
                    $validationReason = $rankedResults->first(fn ($result) => filled($result->reason_text))?->reason_text;
                @endphp
                <section class="quote-panel results-empty">
                    <h3>No insurer quotations available</h3>
                    @if ($validationFailures > 0)
                        <p>The insurer request was not accepted.{{ is_string($validationReason) && $validationReason !== '' ? ' '.$validationReason : '' }}</p>
                    @elseif ($declinedResults->count() === $rankedResults->count())
                        <p>{{ $schemeResponses }} scheme {{ $schemeResponses === 1 ? 'response was' : 'responses were' }} returned for {{ $approachedInsurers }} {{ $approachedInsurers === 1 ? 'insurer' : 'insurers' }}. All declined this risk.</p>
                    @else
                        <p>{{ $schemeResponses }} scheme {{ $schemeResponses === 1 ? 'response was' : 'responses were' }} returned for {{ $approachedInsurers }} {{ $approachedInsurers === 1 ? 'insurer' : 'insurers' }}. {{ $declinedResults->count() }} declined, {{ $referredResults->count() }} referred, {{ $otherResults->count() }} unavailable.</p>
                    @endif
                    @if (! empty($guided))
                        <a class="btn btn-secondary" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']) }}" data-quote-nav>Review the saved risk</a>
                    @endif
                </section>
            @endif
            <div class="insurer-results" data-results-cards>
                @forelse ($quotedResults as $result)
                    @include('quotations.partials.insurer-results-card-overview', ['recommended' => $quotedResults->count() > 1 && $result->id === $recommendedResultId, 'selectable' => empty($ratingAttemptHistorical)])
                @empty
                    @if ($rankedResults->isEmpty())
                        <section class="quote-panel results-empty">
                            <h3>No insurer quotations available</h3>
                            <p>{{ $historicalVersions->isNotEmpty() ? 'This version has no insurer results. Earlier results stay on the previous version.' : 'Insurer rating has not returned a price for this version.' }}</p>
                        </section>
                    @endif
                @endforelse
            </div>
            @if ($referredResults->isNotEmpty() || $declinedResults->isNotEmpty() || $otherResults->isNotEmpty())
                <details class="quote-integration other-responses">
                    <summary>Other insurer responses</summary>
            @foreach (['Referrals' => $referredResults, 'Declined' => $declinedResults, 'Unavailable or incomplete responses' => $otherResults] as $responseTitle => $responseRows)
                @if ($responseRows->isNotEmpty())
                    <section class="quote-panel response-group">
                        <h3>{{ $responseTitle }}</h3>
                        @foreach ($responseRows as $result)
                            <details class="response-row">
                                <summary>
                                    <span>{{ $result->response_data['insurer_name'] ?? ($result->insurer?->name ?? 'Not recorded') }}</span>
                                    <span>{{ $result->outcome?->label() ?? 'Not recorded' }}</span>
                                    <span>{{ $result->reason_text ?: ($result->outcome?->value === 'declined' ? 'Declined — no reason supplied by insurer.' : 'No reason supplied') }}</span>
                                </summary>
                                @if ($result->outcome?->value === 'declined' && blank($result->reason_text))
                                    <p>Declined — no reason supplied by insurer.</p>
                                @endif
                                @include('quotations.partials.insurer-result-row')
                            </details>
                        @endforeach
                    </section>
                @endif
            @endforeach
                </details>
            @endif
            @if ($quotedResults->isNotEmpty())
                <div class="table-wrap" data-results-table hidden>
                    <table>
                        <thead><tr><th>Insurer</th><th>Scheme</th><th>Status</th><th>Annual premium</th><th>Excess</th><th>Reference</th><th>Reason</th></tr></thead>
                        <tbody>
                        @foreach ($rankedResults as $result)
                            @php $rowPrice = $customerPrices->display($result); @endphp
                            <tr data-result-row data-status="{{ $result->outcome?->value }}" data-insurer="{{ $result->response_data['insurer_name'] ?? ($result->insurer?->name ?? '') }}" data-premium="{{ $result->outcome?->value === 'quoted' ? $rowPrice['amount'] : '' }}" data-excess="{{ $result->excess }}">
                                <td>{{ $result->response_data['insurer_name'] ?? ($result->insurer?->name ?? 'Not recorded') }}</td>
                                <td>{{ $result->response_data['scheme'] ?? 'Not supplied' }}</td>
                                <td>{{ $result->outcome?->label() ?? 'Not recorded' }}</td>
                                <td>
                                    {{ $result->outcome?->value === 'quoted' ? money($rowPrice['amount']) : 'Not returned' }}
                                    @if ($result->outcome?->value === 'quoted' && $rowPrice['applied'])
                                        <small class="price-original">Insurer price {{ money($rowPrice['original']) }}</small>
                                        <small class="price-adjustment">{{ $rowPrice['label'] }}</small>
                                    @endif
                                </td>
                                <td>{{ $result->excess !== null ? money($result->excess) : '—' }}</td>
                                <td>{{ $result->external_reference ?: 'Not supplied' }}</td>
                                <td>{{ $result->reason_text ?: '—' }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="compare-panel" data-compare-panel hidden>
                    <h3>Comparison</h3>
                    <p class="hint">Up to three quoted prices. Declined, referred and unavailable results cannot be selected.</p>
                    <div data-compare-grid></div>
                </div>
            @endif
            </div>
            <aside class="results-rail">
                <section class="quote-panel">
                    <h2>Risk Summary</h2>
                    @php
                        $storedSelections = $quotation->latestVersion?->proposal_data['motor_risk']['selections'] ?? [];
                        $summaryLabel = function (string $name, string $fallback = '') use ($storedSelections): string {
                            $label = is_array($storedSelections[$name] ?? null) ? trim((string) ($storedSelections[$name]['label'] ?? '')) : '';

                            return $label !== '' ? $label : $fallback;
                        };
                        $summaryMake = $summaryLabel('make', (string) ($answers['vehicle']['make'] ?? ''));
                    @endphp
                    <dl class="risk-summary">
                        <div><dt>Vehicle</dt><dd>{{ trim($summaryMake.' '.($answers['vehicle']['model'] ?? '')) ?: 'Not recorded' }}</dd></div>
                        <div><dt>Registration</dt><dd>{{ $answers['vehicle']['registration'] ?? 'Not recorded' }}</dd></div>
                        <div><dt>Requested cover</dt><dd>{{ $summaryLabel('cover_type', (string) ($answers['cover']['cover_type'] ?? '')) ?: 'Not recorded' }}</dd></div>
                        @php
                            $useLabels = ['commuting' => 'Commuting', 'personal_business' => 'Personal business', 'employer_business' => 'Employer business', 'another_business' => 'Another business', 'carriage_of_goods' => 'Carriage of goods', 'extended_use' => 'Extended use'];
                            $selectedUse = [];
                            $declinedUse = 0;
                            foreach ($useLabels as $useKey => $useLabel) {
                                $useValue = strtolower(trim((string) ($answers['vehicle'][$useKey] ?? '')));
                                if (in_array($useValue, ['yes', 'y'], true)) {
                                    $selectedUse[] = $useLabel;
                                } elseif (in_array($useValue, ['no', 'n'], true)) {
                                    $declinedUse++;
                                }
                            }
                            $useSummary = $selectedUse !== []
                                ? implode(', ', $selectedUse)
                                : ($declinedUse === count($useLabels) ? 'Private use' : 'Not recorded');
                        @endphp
                        <div><dt>Use</dt><dd>{{ $useSummary }}</dd></div>
                        <div><dt>Cover start</dt><dd>{{ filled($answers['cover']['inception_date'] ?? null) ? $answers['cover']['inception_date'] : 'Not recorded' }}</dd></div>
                        <div><dt>Main driver</dt><dd>{{ $quotation->customer?->display_name ?? 'Not recorded' }}</dd></div>
                        @if ($quotation->brand?->code === 'HBR')
                            @php
                                $summarySport = trim((string) ($answers['driver']['sporting_profession'] ?? ''));
                                if (strtolower($summarySport) === 'other') {
                                    $summarySport = trim((string) ($answers['driver']['sporting_profession_other'] ?? ''));
                                    $summarySport = $summarySport !== '' ? $summarySport : 'Other';
                                }
                            @endphp
                            <div><dt>Sporting profession</dt><dd>{{ $summarySport !== '' ? $summarySport : 'Not recorded' }}</dd></div>
                            <div><dt>Team / club</dt><dd>{{ filled($answers['driver']['team_club'] ?? null) ? $answers['driver']['team_club'] : 'Not recorded' }}</dd></div>
                        @endif
                        @if (filled($answers['driver']['ncb_years'] ?? null))
                            <div><dt>No claims</dt><dd>{{ $answers['driver']['ncb_years'] }} years</dd></div>
                        @endif
                    </dl>
                </section>
                <section class="quote-panel">
                    <h2>Quote Activity</h2>
                    <dl class="risk-summary">
                        <div><dt>Last rating run</dt><dd>{{ $ratingAttempt?->created_at ? uk_datetime($ratingAttempt->created_at) : 'No rating run is stored' }}</dd></div>
                        <div><dt>Priced quotations</dt><dd>{{ $quotedResults->count() }}</dd></div>
                        <div><dt>Declined or referred</dt><dd>{{ $declinedResults->count() + $referredResults->count() }}</dd></div>
                        <div><dt>Attempt</dt><dd>{{ $ratingAttempt?->attempt_number ? 'Attempt '.$ratingAttempt->attempt_number.($ratingAttemptHistorical ? ' — earlier run' : '') : 'Latest stored responses' }}</dd></div>
                    </dl>
                </section>
                <section class="quote-panel">
                    <h2>Next action</h2>
                    @if (! empty($quoteSelection))
                        <p>{{ $quoteSelection->insurer_name }} is selected at {{ money((string) $quoteSelection->annual_premium) }}.</p>
                        @php
                            $selectedOption = $quoteSelection->option;
                            $selectedLive = $selectedOption ? $customerPrices->display($selectedOption) : null;
                            $priceLocked = $customerPrices->isAccepted($quotation);
                        @endphp
                        @if (is_array($selectedLive) && $selectedLive['amount'] !== (string) $quoteSelection->annual_premium)
                            <p class="hint">The selected customer price is still {{ money((string) $quoteSelection->annual_premium) }}. The current calculation is {{ money($selectedLive['amount']) }}.</p>
                            @if (! $priceLocked && auth()->user()?->hasPermission('quotes.create'))
                                <form method="post" action="{{ route('quotations.recalculate-price', $quotation) }}">
                                    @csrf
                                    <button class="btn" type="submit">Recalculate price</button>
                                </form>
                            @elseif ($priceLocked)
                                <p class="hint">This accepted price stays as recorded.</p>
                            @endif
                        @endif
                    @else
                        <p>No insurer is selected. You can still prepare a broker handoff from the bar below.</p>
                    @endif
                    <p class="hint">Selecting a quotation does not bind cover, take payment, or issue a policy.</p>
                </section>
                @if (auth()->user()?->hasPermission('integrations.uat-rate'))
                    <details class="quote-panel">
                        <summary>Rating record</summary>
                        @php $ratingCompact = true; $ratingInDock = true; @endphp
                        @include('quotations.partials.private-car-rating-gate')
                        @include('quotations.partials.open-gi-quote-diagnostics')
                        @include('quotations.partials.provider-response-record')
                        <details>
                            <summary>Administrator rating record</summary>
                            @if ($quotation->product?->code === 'private_car')
                                <p>{{ $filled }} of {{ $total }} required details are filled in. {{ ($privateCarProvider ?? '') === 'nvt' ? 'That count is the form. It is separate from the NVT product settings and any stored insurer result.' : 'That count is the form. It is separate from provider mapping, Open GI authorisation, and any stored insurer result.' }}</p>
                            @endif
                            @if ($readiness)
                                <p><strong>{{ $readiness['headline'] }}</strong></p>
                                <p>{{ $readiness['detail'] }}</p>
                                @if ($readiness['missing'] !== [])
                                    <div class="banner">These answers are still required: {{ implode(', ', $readiness['missing']) }}.</div>
                                @endif
                                @if (($readiness['unplaced'] ?? []) !== [])
                                    <p>These answers are stored on the quotation and are not in the confirmed NewBusinessQuote request: {{ implode(', ', $readiness['unplaced']) }}.</p>
                                @endif
                            @elseif ($availability)
                                <p>{{ $availability['provider'] }} · {{ $availability['detail'] }}</p>
                            @endif
                            <p>A stored test or mock result is not an insurer price and must not be offered to a customer.</p>
                        </details>
                    </details>
                @endif
            </aside>
        </section>
        @if ($historicalVersions->isNotEmpty())
            <details class="quote-integration">
                <summary>Earlier versions</summary>
        @foreach ($historicalVersions as $version)
            <section class="card">
                <div class="card-pad">
                    <h2>Version {{ $version->version_number }} — not current</h2>
                    <p>These results belong to an earlier risk version. They were not replaced, and they are not the current quotation.</p>
                </div>
                <div class="card-pad insurer-results">
                    @foreach ($version->options as $result)
                        @include('quotations.partials.insurer-result-card', ['recommended' => false])
                    @endforeach
                </div>
            </section>
        @endforeach
            </details>
        @endif
        @include('quotations.partials.quote-handoff-dock')
    @elseif ($section === 'specialist')
        <div class="banner">These are manually prepared specialist underwriting drafts. They are not API results.</div>
        @include('quotations.partials.underwriter-submissions')
        @if ($profile && $catalogue)
            @include('quotations.partials.underwriter-responses')
        @endif
    @elseif ($section === 'market' && ! empty($market))
        @include('quotations.partials.private-car-market')
    @elseif ($section === 'versions')
        <section class="card">
            <div class="card-pad"><h2>Quotation history</h2></div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Version</th><th>Status</th><th>Insurer results</th><th>Recorded</th></tr></thead>
                    <tbody>
                    @foreach ($versions as $version)
                        <tr>
                            <td>{{ $version->version_number }}</td>
                            <td>{{ $version->status->label() }}</td>
                            <td>{{ $version->options->count() }}</td>
                            <td>{{ uk_datetime($version->created_at) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
        @if ($comparison)
            @include('quotations.partials.private-car-comparison')
        @endif
    @elseif ($section === 'activity')
        @include('quotations.partials.activity-timeline')
        @include('quotations.partials.insurer-email-history')
    @elseif ($section === 'notes')
        @include('partials.notes-desk', [
            'notes' => $quotationNotes,
            'authors' => $noteAuthors,
            'action' => route('quotations.notes.store', $quotation),
            'placeholder' => 'Write a note for '.$quotation->reference.'...',
            'canWrite' => auth()->user()->hasPermission('quotes.create') || auth()->user()->hasPermission('customers.update') || auth()->user()->hasPermission('renewals.manage') || auth()->user()->hasPermission('tasks.manage'),
            'followUp' => true,
        ])
    @elseif ($section === 'documents')
        @include('quotations.partials.quotation-documents')
    @else
        @include('quotations.partials.ask-eolas-analysis')
        @include('quotations.partials.quotation-profile')
        @if (($workflow ?? '') === 'online' && $quotation->source === 'quote_buy' && $quotation->product?->code === 'private_car' && auth()->user()->hasPermission('quotes.create') && in_array($quotation->status->value, ['draft', 'referred', 'expired'], true))
            <form method="post" action="{{ route('quotations.continuation', $quotation) }}" data-wait="Generating the continuation link">
                @csrf
                <button class="btn" type="submit">Issue a customer continuation link</button>
            </form>
        @endif
    @endif
    </div>
    @include('quotations.partials.dpa-check')
    @include('quotations.partials.premium-delivery')
@endsection
