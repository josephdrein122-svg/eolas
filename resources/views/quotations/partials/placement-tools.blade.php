@php
    $allSportDesk = ($quotation->brand?->code ?? '') === 'HBR';
    $marketCount = (int) ($quotedOptionCount ?? 0);
    $enquiryDraftCount = 0;
@endphp
<div class="placement-workspace" data-placement-tabs>
    <div class="placement-tablist" role="tablist" aria-label="Placement workspace">
        <button type="button" data-placement-tab="quotes" aria-selected="{{ $placementTab === 'quotes' ? 'true' : 'false' }}">Market quotes <span class="tab-count">{{ $marketCount }}</span></button>
        @if ($allSportDesk)
            <button type="button" data-placement-tab="enquiries" aria-selected="{{ $placementTab === 'enquiries' ? 'true' : 'false' }}">Underwriter enquiries @if ($enquiryDraftCount > 0)<span class="tab-count">{{ $enquiryDraftCount }} {{ \Illuminate\Support\Str::plural('draft', $enquiryDraftCount) }}</span>@endif</button>
        @endif
        <button type="button" data-placement-tab="opengi" aria-selected="false">Open GI</button>
        <button type="button" data-placement-tab="risk" aria-selected="false">Risk summary @if ($showRiskCount)<span class="tab-count">{{ $filled }}/{{ $total }}</span>@endif</button>
        @if (auth()->user()?->hasPermission('quotes.create'))
            <button type="button" data-placement-tab="outcome" aria-selected="false">Not taken up @if ($quotation->lostReason)<span class="tab-count">{{ $quotation->lostReason->reason->label() }}</span>@endif</button>
        @endif
    </div>
    <div data-placement-panel="quotes" @if ($placementTab !== 'quotes') hidden @endif>
        <div data-placement-src="{{ route('quotations.panel', ['quotation' => $quotation, 'panel' => 'quotes']) }}">
            <div class="placement-pending" role="status">
                <span class="placement-spinner" aria-hidden="true"></span>
                <span class="sr-only">Loading insurer quotations.</span>
            </div>
        </div>
        @if (is_array($insurerConfirmation ?? null))
            @include('quotations.partials.insurer-confirmation')
        @endif
        @if (($esignPack ?? null) instanceof \App\Models\ESignPack && $esignPack->status === \App\Enums\ESignPackStatus::NeedsCorrection)
            <p role="status">{{ $esignPack->reference }} needs correction. The customer stopped signing this version. Update the quotation and prepare a new pack version. This version cannot be signed.</p>
        @endif
        @if (is_array($insurerDocuments ?? null))
            <details class="quote-panel profile-disclosure esign-fold">
                <summary>
                    <span>E-signature and proposal</span>
                    <small>Signing pack and insurer documents</small>
                </summary>
                @include('quotations.partials.insurer-documents')
            </details>
        @endif
        <p class="hint">{{ $filled }} of {{ $total }} required details.</p>
        @if ($quotation->product?->code === 'home' && is_array($availability ?? null) && filled($availability['detail'] ?? null))
            <p class="hint">{{ $availability['detail'] }}</p>
        @endif
    </div>
    @if ($allSportDesk)
        <div data-placement-panel="enquiries" data-placement-src="{{ route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries', 'shortlist' => request('shortlist')]) }}" @if ($placementTab !== 'enquiries') hidden @endif>
            <div class="placement-pending" role="status">
                <span class="placement-spinner" aria-hidden="true"></span>
                <span class="sr-only">Loading underwriter enquiries.</span>
            </div>
        </div>
    @endif
    <div data-placement-panel="opengi" data-placement-src="{{ route('quotations.panel', ['quotation' => $quotation, 'panel' => 'opengi']) }}" hidden>
        <div class="placement-pending" role="status">
            <span class="placement-spinner" aria-hidden="true"></span>
            <span class="sr-only">Loading Open GI.</span>
        </div>
    </div>
    <div data-placement-panel="risk" hidden>
        <div class="profile-cards">
            <div>
                <h3>Customer and address</h3>
                <dl class="risk-summary">
                    <div><dt>Name</dt><dd>{{ $quotation->customer?->display_name ?? 'Not recorded' }}</dd></div>
                    <div><dt>Email</dt><dd>{{ $quotation->customer?->email ?: 'Not recorded' }}</dd></div>
                    <div><dt>Phone</dt><dd>{{ $quotation->customer?->phone ?: 'Not recorded' }}</dd></div>
                    <div><dt>Customer reference</dt><dd class="quote-code">{{ $quotation->customer?->reference ?? 'Not recorded' }}</dd></div>
                </dl>
            </div>
            <div>
                <h3>{{ ($productCode ?? '') === 'home' ? 'Property' : 'Vehicle and security' }}</h3>
                <dl class="risk-summary">
                    <div><dt>{{ ($productCode ?? '') === 'home' ? 'Property' : 'Vehicle' }}</dt><dd>{{ $vehicleName !== '' ? $vehicleName : 'Not recorded' }}</dd></div>
                    @if (($productCode ?? '') !== 'home')
                        <div><dt>Registration</dt><dd class="quote-code">{{ ($registration ?? '') !== '' ? $registration : 'Not recorded' }}</dd></div>
                    @endif
                    <div><dt>Cover</dt><dd>{{ ($coverLabel ?? '') !== '' ? $coverLabel : 'Not recorded' }}</dd></div>
                    <div><dt>Cover start</dt><dd>{{ filled($coverStart ?? null) ? $coverStart : 'Not recorded' }}</dd></div>
                </dl>
            </div>
            @if (($productCode ?? '') !== 'home')
                <div>
                    <h3>Driver and no-claims history</h3>
                    <dl class="risk-summary">
                        <div><dt>Main driver</dt><dd>{{ $quotation->customer?->display_name ?? 'Not recorded' }}</dd></div>
                        <div><dt>No claims</dt><dd>{{ filled($ncbYears ?? null) ? $ncbYears.' years' : 'Not recorded' }}</dd></div>
                    </dl>
                </div>
            @endif
            @if ($quotation->brand?->code === 'HBR')
                <div>
                    <h3>Specialist sport</h3>
                    <dl class="risk-summary">
                        <div><dt>Sporting profession</dt><dd>{{ $sportingProfession !== '' ? $sportingProfession : 'Not recorded' }}</dd></div>
                        <div><dt>Team / club</dt><dd>{{ $teamClub !== '' ? $teamClub : 'Not recorded' }}</dd></div>
                    </dl>
                </div>
            @endif
        </div>
        <a class="quote-text-button" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'customer']) }}">Edit risk</a>
        @include('quotations.partials.quotation-facts')
    </div>
    @if (auth()->user()?->hasPermission('quotes.create'))
        <div data-placement-panel="outcome" hidden>
            @include('quotations.partials.lost-reason')
        </div>
    @endif
</div>
