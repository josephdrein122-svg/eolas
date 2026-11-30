@extends('layouts.app')
@section('content')
    <div class="settings-desk">
        <header class="page-header">
            <div>
                <h1>Settings <x-info-tip>Secrets stay in the environment file.</x-info-tip></h1>
                <p>Settings for this installation.</p>
            </div>
        </header>

        <div class="settings-stack">
            <section class="card" aria-label="Installation settings">
                <div class="settings-card-head">
                    <div>
                        <h2>Installation overview</h2>
                        <p>Core platform and environment configuration for this installation.</p>
                    </div>
                    <span class="product-chip"><span class="work-dot is-green"></span>Environment: {{ config('app.env') }}</span>
                </div>
                <div class="settings-kv">
                    <article><span>Platform name</span><strong>{{ config('eolas.name') }}</strong></article>
                    <article><span>Primary colour</span><strong><i class="settings-swatch" style="background: {{ config('eolas.branding.primary') }}"></i>{{ config('eolas.branding.primary') }}</strong></article>
                    <article><span>Display timezone</span><strong>{{ config('eolas.display_timezone') }}</strong></article>
                    <article><span>Renewal horizon</span><strong>{{ config('eolas.renewal_horizon_days') }} days</strong></article>
                    <article><span>Duplicate warning threshold</span><strong>{{ config('eolas.duplicate_threshold') }}</strong></article>
                    <article><span>Queue connection</span><strong>{{ config('queue.default') }}</strong></article>
                    <article><span>Integrations environment</span><strong>{{ config('integrations.environment') }}</strong></article>
                    <article>
                        <span>AI configuration</span>
                        <strong><a class="product-chip" href="{{ route('settings.ai') }}"><span class="work-dot is-slate"></span>{{ $aiConfigured ? 'Configured' : 'Not configured' }}</a></strong>
                    </article>
                </div>
            </section>

            <section class="card" aria-label="Quotation references">
                <div class="settings-card-head">
                    <div>
                        <h2>Quotation references</h2>
                        <p>New quotations for this broker use <strong>{{ $quotationPrefix }}</strong>. Customer, policy and claim numbers are unchanged. Existing quotation references are not rewritten.</p>
                    </div>
                </div>
                @if ($canManagePrefix)
                    <form class="settings-prefix" method="post" action="{{ route('settings.quotation-prefix') }}">
                        @csrf
                        @method('PUT')
                        <label for="prefix">Prefix for future quotations
                            <input id="prefix" name="prefix" value="{{ old('prefix', $quotationPrefix) }}" required maxlength="6" pattern="[A-Za-z0-9]{2,6}">
                        </label>
                        <button class="btn product-configure" type="submit">Save prefix</button>
                    </form>
                @endif
            </section>

            @if ($canManageTerms)
                <section class="card" aria-label="Payment terms">
                    <div class="settings-card-head">
                        <div>
                            <h2>Payment terms <x-info-tip>Replace the scripts with the wording the firm wants agents to read.</x-info-tip></h2>
                            <p>Deposit, instalment fee, extra payments, and the scripts agents read.</p>
                        </div>
                    </div>
                    <form method="post" action="{{ route('settings.payment-terms') }}">
                        @csrf
                        @method('PUT')
                        <div class="settings-grid-4">
                            <label for="deposit_percent">Deposit percent<input id="deposit_percent" name="deposit_percent" type="number" min="0" max="100" step="1" value="{{ old('deposit_percent', $terms->depositPercent) }}"></label>
                            <label for="instalment_count">Number of monthly payments<input id="instalment_count" name="instalment_count" type="number" min="1" max="12" step="1" value="{{ old('instalment_count', $terms->instalmentCount) }}"></label>
                            <label for="fee_percent">Instalment fee percent<input id="fee_percent" name="fee_percent" type="number" min="0" max="100" step="0.01" value="{{ old('fee_percent', $terms->feePercent) }}"></label>
                            <label for="extra_fee">Extra payment (£)<input id="extra_fee" name="extra_fee" type="number" min="0" max="1000" step="0.01" value="{{ old('extra_fee', $terms->extraFee) }}"></label>
                        </div>
                        <div class="settings-grid-2">
                            <label for="sales_script">Script to read before payment<textarea id="sales_script" name="sales_script">{{ old('sales_script', $terms->salesScript) }}</textarea></label>
                            <label for="direct_debit_script">Direct debit script<textarea id="direct_debit_script" name="direct_debit_script">{{ old('direct_debit_script', $terms->directDebitScript) }}</textarea></label>
                        </div>
                        <div class="settings-actions">
                            <button class="btn product-configure" type="submit">Save payment terms</button>
                        </div>
                    </form>
                </section>
            @endif

            @if ($canManageScripts ?? false)
                <section class="card" aria-label="Call scripts">
                    <div class="settings-card-head">
                        <div>
                            <h2>Call scripts</h2>
                            <p>The words agents read on a quotation. A blank script is hidden. Use a token where the quotation should fill in a value.</p>
                        </div>
                    </div>
                    <div class="script-tokens" aria-label="Script tokens">
                        @foreach ($callScriptTokens as $token => $meaning)
                            <button type="button" data-script-token="{{ $token }}" title="{{ $meaning }}"><code>&#123;&#123;{{ $token }}&#125;&#125;</code> {{ $meaning }}</button>
                        @endforeach
                    </div>
                    <form method="post" action="{{ route('settings.call-scripts') }}">
                        @csrf
                        @method('PUT')
                        <div class="settings-grid-2">
                            @foreach ($callScriptLabels as $key => $label)
                                <label for="script-{{ $key }}">{{ $label }}
                                    <textarea id="script-{{ $key }}" name="scripts[{{ $key }}]" rows="8" maxlength="8000" data-script-field>{{ old('scripts.'.$key, $callScripts[$key] ?? '') }}</textarea>
                                </label>
                            @endforeach
                        </div>
                        <div class="settings-actions">
                            <button class="btn product-configure" type="submit">Save call scripts</button>
                        </div>
                    </form>
                </section>
            @endif

            @if ($canManageNavigation ?? false)
                <section class="card" aria-label="Visible sections">
                    <div class="settings-card-head">
                        <div>
                            <h2>Visible sections</h2>
                            <p>Hidden sections stay out of the menu for everyone on this brand. The pages are still there. Policies stays hidden until you show it.</p>
                        </div>
                    </div>
                    <form method="post" action="{{ route('settings.navigation') }}">
                        @csrf
                        @method('PUT')
                        <div class="settings-grid-2">
                            @foreach ($navigationChoices as $choice)
                                <label>
                                    <input type="checkbox" name="shown[]" value="{{ $choice['route'] }}" @checked(! in_array($choice['route'], $hiddenNavigation, true))>
                                    {{ $choice['group'] }} · {{ $choice['label'] }}
                                </label>
                            @endforeach
                        </div>
                        <div class="settings-actions">
                            <button class="btn product-configure" type="submit">Save visible sections</button>
                        </div>
                    </form>
                </section>
            @endif
        </div>
    </div>
@endsection
