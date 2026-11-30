@extends('layouts.app')
@section('content')
    <div class="brand-desk">
        <header class="page-header">
            <div>
                <h1>Brands <x-info-tip>Brands and legal entities.</x-info-tip></h1>
                <p>Brands and the legal entity they belong to.</p>
            </div>
        </header>

        <section class="card" aria-label="Brands directory">
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Brand</th>
                            <th>Legal entity</th>
                            <th>Code</th>
                            <th>Branches</th>
                            <th>Products</th>
                            <th>Manage</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($brands as $brand)
                            @php
                                $enabled = $brand->products->filter(fn ($product) => $product->pivot->is_active !== false);
                            @endphp
                            <tr data-brand-row="brand-{{ $brand->id }}">
                                <td><strong>{{ $brand->name }}</strong></td>
                                <td>{{ $brand->legalEntity?->name }}</td>
                                <td><span class="product-chip">{{ $brand->code }}</span></td>
                                <td>
                                    @forelse ($brand->branches as $branch)
                                        <span class="product-chip"><span class="work-dot is-slate"></span>{{ $branch->name }}{{ $branch->postcode ? ' · '.$branch->postcode : '' }}</span>
                                    @empty
                                        <span class="is-muted">No branches</span>
                                    @endforelse
                                </td>
                                <td><span class="product-chip"><span class="work-dot is-green"></span>{{ $enabled->count() }} {{ $enabled->count() === 1 ? 'product' : 'products' }}</span></td>
                                <td><button class="btn brand-manage" type="button" data-open-brand="brand-{{ $brand->id }}">Manage</button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        @foreach ($brands as $brand)
            @php
                $editing = session('brand_modal') === $brand->id;
                $pick = fn (string $key, mixed $fallback): mixed => $editing ? old($key, $fallback) : $fallback;
                $setting = fn (string $key): array => $brand->settings->firstWhere('key', $key)?->value ?? [];
                $official = $setting('official_details');
                $prefix = (string) ($setting('quotation_reference_prefix')['prefix'] ?? $brand->code);
                $journey = (bool) ($setting('private_car_market_journey')['enabled'] ?? false);
                $retention = $setting('email_retention');
                $approvals = $setting('ai_category_approvals');
                $footer = (string) ($setting('document_footer')['text'] ?? '');
                $address = trim(implode(', ', array_filter([$brand->address_line_1, $brand->address_line_2, $brand->city, $brand->county, $brand->postcode])));
                $enabledIds = $brand->products->filter(fn ($product) => $product->pivot->is_active !== false)->pluck('id')->all();
                $selectedProducts = $editing ? (array) old('product_ids', $enabledIds) : $enabledIds;
            @endphp
            <dialog class="brand-modal" id="brand-{{ $brand->id }}" @if ($editing) data-open="1" @endif>
                <form method="post" action="{{ route('brands.update', $brand) }}">
                    @csrf
                    @method('PUT')
                    <div class="brand-modal-head">
                        <div>
                            <h2>{{ $brand->name }} <span class="product-chip">{{ $brand->code }}</span></h2>
                            <p>{{ $brand->legalEntity?->name }} · {{ $brand->code }}</p>
                        </div>
                        <button class="brand-close" type="button" data-close-brand aria-label="Close">×</button>
                    </div>
                    <div class="brand-modal-body">
                        @if (($official['status'] ?? '') === 'unconfirmed' && filled($official['text'] ?? null))
                            <div class="brand-notice"><strong>Official details notice:</strong> {{ $official['text'] }}</div>
                        @endif
                        <section class="brand-section">
                            <h3>Brand identity &amp; official details</h3>
                            <div class="brand-grid-3">
                                <label>Brand name<input name="name" value="{{ $pick('name', $brand->name) }}" @disabled(! $canManage) required></label>
                                <label>Legal entity<input name="legal_entity" value="{{ $pick('legal_entity', $brand->legalEntity?->name) }}" @disabled(! $canManage) required></label>
                                <label>Brand code<input name="code" value="{{ $pick('code', $brand->code) }}" @disabled(! $canManage) required></label>
                                <label>Official FCA number<input name="fca_number" value="{{ $pick('fca_number', $brand->legalEntity?->fca_number) }}" placeholder="Not supplied" @disabled(! $canManage)></label>
                                <label>Telephone<input name="phone" value="{{ $pick('phone', $brand->phone) }}" placeholder="Not supplied" @disabled(! $canManage)></label>
                                <label>Official email<input name="email" type="email" value="{{ $pick('email', $brand->email) }}" placeholder="Not supplied" @disabled(! $canManage)></label>
                                <label class="is-wide">Registered address<input name="address" value="{{ $pick('address', $address) }}" placeholder="Not supplied" @disabled(! $canManage)></label>
                                <label>Logo asset / URL<input name="logo_path" value="{{ $pick('logo_path', $brand->logo_path) }}" placeholder="Not supplied" @disabled(! $canManage)></label>
                            </div>
                        </section>
                        <section class="brand-section">
                            <h3>Appearance</h3>
                            <p class="brand-appearance-note">The sidebar colour is the staff navigation. The quote button colour is used on the customer Quote &amp; Buy journey.</p>
                            <div class="brand-appearance">
                                <label class="brand-colour">Sidebar
                                    <input name="sidebar_colour" type="color" value="{{ $pick('sidebar_colour', $brand->sidebar_colour ?: '#15252b') }}" @disabled(! $canManage)>
                                </label>
                                <label class="product-chip">
                                    <input type="checkbox" name="sidebar_colour_enabled" value="1" @checked($editing ? old('sidebar_colour_enabled') : filled($brand->sidebar_colour)) @disabled(! $canManage)>
                                    Use a custom sidebar colour
                                </label>
                                <label class="brand-colour">Quote &amp; Buy buttons
                                    <input name="quote_button_colour" type="color" value="{{ $pick('quote_button_colour', $brand->quote_button_colour ?: '#0a5769') }}" @disabled(! $canManage)>
                                </label>
                                <label class="product-chip">
                                    <input type="checkbox" name="quote_button_colour_enabled" value="1" @checked($editing ? old('quote_button_colour_enabled') : filled($brand->quote_button_colour)) @disabled(! $canManage)>
                                    Use a custom Quote &amp; Buy button colour
                                </label>
                            </div>
                        </section>
                        <div class="brand-grid-2">
                            <section class="brand-section">
                                <h3>Branches</h3>
                                <div class="brand-chips">
                                    @forelse ($brand->branches as $branch)
                                        <span class="product-chip"><span class="work-dot is-green"></span>{{ $branch->name }}{{ $branch->postcode ? ' · '.$branch->postcode : '' }}</span>
                                    @empty
                                        <span class="is-muted">No branches recorded.</span>
                                    @endforelse
                                </div>
                            </section>
                            <section class="brand-section">
                                <h3>Teams</h3>
                                <div class="brand-chips">
                                    @forelse ($brand->teams as $team)
                                        <span class="product-chip"><span class="work-dot is-slate"></span>{{ $team->name }}</span>
                                    @empty
                                        <span class="is-muted">No teams assigned yet.</span>
                                    @endforelse
                                </div>
                            </section>
                        </div>
                        <section class="brand-section">
                            <h3>Enabled products</h3>
                            <div class="brand-chips">
                                @foreach ($products as $product)
                                    <label class="product-chip">
                                        <input type="checkbox" name="product_ids[]" value="{{ $product->id }}" @checked(in_array($product->id, $selectedProducts, true)) @disabled(! $canManage)>
                                        <span>{{ $product->name }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </section>
                        <section class="brand-section">
                            <h3>Brand settings</h3>
                            <div class="brand-grid-3">
                                <label>quotation_reference_prefix<input name="prefix" value="{{ $pick('prefix', $prefix) }}" @disabled(! $canManage) required></label>
                                <label>private_car_market_journey
                                    <select name="private_car_market_journey" @disabled(! $canManage)>
                                        <option value="1" @selected((string) $pick('private_car_market_journey', $journey ? '1' : '0') === '1')>Enabled (true)</option>
                                        <option value="0" @selected((string) $pick('private_car_market_journey', $journey ? '1' : '0') === '0')>Disabled (false)</option>
                                    </select>
                                </label>
                                <label>email_retention (period_days)<input name="email_retention_days" type="number" value="{{ $pick('email_retention_days', $retention['period_days'] ?? '') }}" @disabled(! $canManage || $retention === [])></label>
                            </div>
                            <div class="brand-chips">
                                <label class="product-chip"><input type="checkbox" name="ai_operational_brief" value="1" @checked($editing ? old('ai_operational_brief') : ($approvals['operational_brief'] ?? false)) @disabled(! $canManage)> operational_brief</label>
                                <label class="product-chip"><input type="checkbox" name="ai_real_quotation_coaching" value="1" @checked($editing ? old('ai_real_quotation_coaching') : ($approvals['real_quotation_coaching'] ?? false)) @disabled(! $canManage)> real_quotation_coaching</label>
                                <label class="product-chip"><input type="checkbox" name="ai_insurer_response_extraction" value="1" @checked($editing ? old('ai_insurer_response_extraction') : ($approvals['insurer_response_extraction'] ?? false)) @disabled(! $canManage)> insurer_response_extraction</label>
                            </div>
                            <label class="brand-footer">document_footer<textarea name="document_footer" @disabled(! $canManage)>{{ $pick('document_footer', $footer) }}</textarea></label>
                            <div class="brand-json">quotation_reference_prefix: {{ json_encode(['prefix' => $prefix]) }} · private_car_market_journey: {{ json_encode(['enabled' => $journey]) }} · ai_category_approvals: {{ json_encode($approvals) }}</div>
                        </section>
                    </div>
                    <div class="brand-modal-foot">
                        <button class="btn" type="button" data-close-brand>Cancel</button>
                        @if ($canManage)
                            <button class="btn product-configure" type="submit">Save brand changes</button>
                        @endif
                    </div>
                </form>
            </dialog>
        @endforeach
    </div>
@endsection
