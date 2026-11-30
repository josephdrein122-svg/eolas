<article class="quote-panel" id="insurer-appetite">
    <header class="panel-head">
        <div>
            <h2>Insurer appetite</h2>
            <p>Checked against the active All Sport Private Car matrix. A clear result means the approved rules did not conflict. It is not an offer of cover.</p>
        </div>
        @if (auth()->user()?->hasPermission('underwriters.view'))
            <a class="quote-text-button" href="{{ route('underwriters.matrix.index') }}">Open the insurer matrix</a>
        @endif
    </header>
    @if ($appetite === [])
        <p class="hint">No insurer appetite schemes are active for All Sport Private Car. Imported matrix entries stay inactive until a manager reviews them.</p>
    @else
        <div class="appetite-list">
            @foreach ($appetite as $row)
                <div class="appetite-row">
                    <div>
                        <strong>{{ $row['name'] }}</strong>
                        <p @class(['appetite-status', 'is-clear' => $row['status'] === 'clear', 'is-check' => $row['status'] === 'not_checked'])>{{ $row['headline'] }}</p>
                    </div>
                    @if ($row['status'] === 'outside')
                        <details class="appetite-warning">
                            <summary class="appetite-flag is-outside" aria-label="Outside stated appetite">!</summary>
                            <ul>
                                @foreach ($row['warnings'] as $warning)
                                    <li>{{ $warning }}</li>
                                @endforeach
                                @foreach ($row['unchecked'] as $warning)
                                    <li>Not checked: {{ $warning }}</li>
                                @endforeach
                            </ul>
                        </details>
                    @elseif ($row['status'] === 'refer' || $row['status'] === 'advisory')
                        <details class="appetite-warning">
                            <summary class="appetite-flag is-refer" aria-label="{{ $row['headline'] }}">!</summary>
                            <ul>
                                @foreach ($row['warnings'] as $warning)
                                    <li>{{ $warning }}</li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</article>
