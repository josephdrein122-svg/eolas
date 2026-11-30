<div class="home-performance" data-perf>
    <div class="perf-tabs">
        <button type="button" data-perf-tab="broker" class="is-selected">Broker</button>
        <button type="button" data-perf-tab="insurers">Insurers</button>
        <button type="button" data-perf-tab="agents">Agents</button>
    </div>
    <div data-perf-panel="broker">
        <div class="home-perf-grid">
            <p><span>Draft quotations</span><strong>{{ (int) ($manager['volumes']['draft'] ?? 0) }}</strong></p>
            <p><span>Referred quotations</span><strong>{{ (int) ($manager['volumes']['referred'] ?? 0) }}</strong></p>
            <p><span>Written premium</span><strong>{{ money($manager['premium']) }}</strong></p>
            <p>
                <span>Conversion rate</span>
                @if ($manager['conversion'] === null)
                    <strong>—</strong>
                @else
                    <strong>{{ $manager['conversion'] }}%</strong>
                @endif
            </p>
        </div>
        @if ($manager['conversion'] === null)
            <small>Fewer than five quotations have left draft.</small>
        @endif
    </div>
    <div data-perf-panel="insurers" hidden>
        <h3>Insurer performance</h3>
        <p><span>Genuine provider responses</span><strong>{{ (int) ($manager['responses']['responses'] ?? 0) }}</strong></p>
        <p><span>Referrals</span><strong>{{ (int) ($manager['responses']['referrals'] ?? 0) }}</strong></p>
        <p><span>Declines</span><strong>{{ (int) ($manager['responses']['declines'] ?? 0) }}</strong></p>
        <small>{{ $manager['responses']['responses'] }} genuine provider responses are stored. Fixtures and mocks are excluded.</small>
        @forelse ($manager['insurers'] as $name => $total)
            <p><span>{{ $name }}</span><strong>{{ (int) $total }}</strong></p>
        @empty
            <small>No policy is stored, so there is no insurer distribution.</small>
        @endforelse
        <a href="{{ route('intelligence.index', ['section' => 'insurers']) }}">Open Eòlas Intelligence</a>
    </div>
    <div data-perf-panel="agents" hidden>
        <h3>Agent performance</h3>
        @forelse ($manager['agents'] as $agent)
            <p><span>{{ $agent['name'] }}</span><strong>{{ $agent['total'] }}</strong></p>
        @empty
            <small>No quotation is assigned to an agent.</small>
        @endforelse
    </div>
</div>
