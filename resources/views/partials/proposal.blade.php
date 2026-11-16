@foreach ($data as $key => $value)
    @continue(in_array($key, ['insurer_results', 'answers', 'rating_request_hash', 'rating_notice', 'panel_addons', 'simulated_payment'], true))
    @if (is_array($value))
        <h3>{{ ucfirst(str_replace('_', ' ', (string) $key)) }}</h3>
        <dl>
            @foreach ($value as $childKey => $child)
                @if (is_scalar($child) || $child === null)
                    <div>
                        <dt>{{ ucfirst(str_replace('_', ' ', (string) $childKey)) }}</dt>
                        <dd>{{ $child === null || $child === '' ? '—' : $child }}</dd>
                    </div>
                @endif
            @endforeach
        </dl>
    @elseif (is_scalar($value) || $value === null)
        <dl>
            <div>
                <dt>{{ ucfirst(str_replace('_', ' ', (string) $key)) }}</dt>
                <dd>{{ $value === null || $value === '' ? '—' : $value }}</dd>
            </div>
        </dl>
    @endif
@endforeach