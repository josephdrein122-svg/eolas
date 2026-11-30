@extends('layouts.app')
@section('content')
    @php
        $total = $products->count();
        $withSchemes = $products->where('schemes_count', '>', 0)->count();
        $withoutSchemes = $total - $withSchemes;
    @endphp
    <div class="product-desk" data-product-desk>
        <header class="page-header">
            <div>
                <h1>Product Control Centre</h1>
                <p>Product setup for this brand.</p>
            </div>
            <button type="button" class="btn btn-primary product-configure" data-product-focus>
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Configure product
            </button>
        </header>

        <section class="product-filters" aria-label="Filter products">
            <div class="product-pills">
                <button type="button" class="is-active" data-product-filter="all">All products ({{ $total }})</button>
                <button type="button" data-product-filter="with">With stored schemes ({{ $withSchemes }})</button>
                <button type="button" data-product-filter="zero">0 stored schemes ({{ $withoutSchemes }})</button>
            </div>
            <input type="search" data-product-search placeholder="Filter by product or key..." aria-label="Filter by product or key">
        </section>

        <section class="product-grid" aria-label="Brand products">
            @forelse ($products as $product)
                <article class="product-card" data-product-card data-name="{{ strtolower($product->name) }}" data-code="{{ strtolower($product->code) }}" data-schemes="{{ $product->schemes_count }}">
                    <div class="product-top">
                        <div>
                            <h2>{{ $product->name }}</h2>
                            <p>{{ $product->code }}</p>
                        </div>
                        <span class="product-chip">
                            <span class="work-dot {{ $product->schemes_count > 0 ? 'is-green' : 'is-slate' }}"></span>
                            {{ $product->schemes_count === 1 ? '1 stored scheme' : $product->schemes_count.' stored schemes' }}
                        </span>
                    </div>
                    <div class="product-foot">
                        <div class="product-icons">
                            <a class="product-icon" data-action="schemes" href="{{ route('product-control.show', ['product' => $product, 'tab' => 'schemes']) }}" data-tooltip="View schemes" aria-label="View schemes for {{ $product->name }}">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            </a>
                            <a class="product-icon" data-action="rules" href="{{ route('product-control.show', ['product' => $product, 'tab' => 'pricing']) }}" data-tooltip="Edit product rules" aria-label="Edit rules for {{ $product->name }}">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                            </a>
                        </div>
                        <a class="btn btn-primary product-manage" href="{{ route('product-control.show', $product) }}">Manage</a>
                    </div>
                </article>
            @empty
                <p class="product-empty">No products are assigned to this brand.</p>
            @endforelse
            <p class="product-empty" data-product-empty hidden>No matching products.</p>
        </section>
        <p class="product-note" data-product-note></p>
    </div>
    <script>
        (() => {
            const root = document.querySelector('[data-product-desk]');
            if (!root) return;
            const cards = [...root.querySelectorAll('[data-product-card]')];
            const search = root.querySelector('[data-product-search]');
            const empty = root.querySelector('[data-product-empty]');
            const note = root.querySelector('[data-product-note]');
            let filter = 'all';

            const apply = () => {
                const query = search.value.trim().toLowerCase();
                let shown = 0;
                cards.forEach((card) => {
                    const schemes = Number(card.dataset.schemes);
                    const text = `${card.dataset.name} ${card.dataset.code}`;
                    const matchesText = query === '' || text.includes(query);
                    const matchesFilter = filter === 'all'
                        || (filter === 'with' && schemes > 0)
                        || (filter === 'zero' && schemes === 0);
                    const visible = matchesText && matchesFilter;
                    card.hidden = !visible;
                    if (visible) shown += 1;
                });
                if (empty) empty.hidden = shown > 0 || cards.length === 0;
            };

            root.querySelectorAll('[data-product-filter]').forEach((button) => {
                button.addEventListener('click', () => {
                    root.querySelectorAll('[data-product-filter]').forEach((item) => item.classList.remove('is-active'));
                    button.classList.add('is-active');
                    filter = button.dataset.productFilter;
                    apply();
                });
            });
            search.addEventListener('input', apply);
            root.querySelector('[data-product-focus]')?.addEventListener('click', () => {
                search.focus();
                note.textContent = 'Choose a product below. Setup stays inside this brand.';
            });
        })();
    </script>
@endsection
