<section class="card studio-panel" aria-label="Referrals">
    <div class="studio-card-head">
        <div>
            <h2>Referrals</h2>
            <p>Open broker referrals for {{ $currentBrand->name }}. Approving a referral does not override an insurer decline or a brokerage exclusion, and it does not bind cover.</p>
        </div>
    </div>
    <div class="table-wrap">
        <table class="studio-table">
            <thead>
                <tr>
                    <th>Quotation</th>
                    <th>Reason</th>
                    <th>Status</th>
                    <th>Assigned</th>
                    <th>History</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($referrals as $referral)
                    <tr>
                        <td><a href="{{ route('quotations.show', ['quotation' => $referral->quotation_id, 'section' => 'results']) }}">{{ $referral->quotation?->reference }}</a></td>
                        <td>{{ $referral->reason }}</td>
                        <td>{{ str_replace('_', ' ', $referral->status) }}</td>
                        <td>{{ $referral->assignee?->name ?? 'Unassigned' }}</td>
                        <td>
                            @foreach ($referral->events as $event)
                                <span>{{ $event->action }} {{ $event->created_at?->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</span>
                            @endforeach
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5">No referrals are open for this brand.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
