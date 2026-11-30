<form class="filters" method="post" action="{{ route('customers.open-gi-lookup') }}">
    @csrf
    <input name="reference" value="{{ request('q') }}" placeholder="Prospect reference" aria-label="Prospect reference" maxlength="40" required>
    <button class="btn btn-secondary" type="submit">Search</button>
</form>
<p class="hint">Enter an exact Open GI prospect reference.</p>

@if (is_array($openGiResult ?? null))
    <section class="card card-pad" style="margin-top:16px">
        @if (($openGiResult['ok'] ?? false) === true)
            <header class="page-header">
                <div>
                    <h2>{{ $openGiResult['name'] ?: 'Open GI prospect' }}</h2>
                    <p>{{ $openGiResult['summary'] ?? 'Open GI prospect' }}</p>
                </div>
                @can('create', App\Models\Customer::class)
                    @can('create', App\Models\Quotation::class)
                        <form method="post" action="{{ route('customers.open-gi-quote') }}">
                            @csrf
                            <input type="hidden" name="reference" value="{{ $openGiResult['reference'] ?? '' }}">
                            <button class="btn btn-primary" type="submit">New quote</button>
                        </form>
                    @endcan
                @endcan
            </header>
            <dl class="policy-facts">
                <div>
                    <dt>Broker reference</dt>
                    <dd>{{ $openGiResult['reference'] ?? '' }}</dd>
                </div>
                <div>
                    <dt>Policy reference</dt>
                    <dd>{{ $openGiResult['policy_reference'] ?? '' }}</dd>
                </div>
                <div>
                    <dt>Vehicle registration</dt>
                    <dd>{{ ($openGiResult['registration'] ?? '') !== '' ? $openGiResult['registration'] : 'Not recorded' }}</dd>
                </div>
                @foreach (($openGiResult['customer'] ?? []) as $label => $value)
                    @if (is_string($value) && trim($value) !== '' && ! in_array($label, ['Full name', 'Forenames'], true))
                        <div>
                            <dt>{{ $label }}</dt>
                            <dd>{{ $value }}</dd>
                        </div>
                    @endif
                @endforeach
            </dl>
        @else
            <h2>Open GI</h2>
            <p>{{ $openGiResult['message'] ?? 'Open GI lookup did not return a prospect.' }}</p>
        @endif
    </section>
@endif
