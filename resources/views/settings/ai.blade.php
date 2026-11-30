@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>AI configuration <x-info-tip>The secret key is read from the environment and is not shown on this page.</x-info-tip></h1>
            <p>The secret key is read from the environment and is not shown on this page.</p>
        </div>
    </header>
    <section class="card card-pad">
        <p>Provider: {{ config('eolas_ai.provider') }}</p>
        <p>Model: {{ config('eolas_ai.model') }}</p>
        <p>Replacement key stored: {{ $transmission->keyStored() ? 'Yes' : 'No' }}</p>
        <p>Provider approved: {{ $transmission->providerApproved() ? 'Yes' : 'No' }}</p>
        <p>External transmission: {{ config('eolas_ai.transmit') === 'none' ? 'Off' : config('eolas_ai.transmit') }}</p>
        <p>Approved data categories: {{ implode(', ', config('eolas_ai.approved_categories')) ?: 'None' }}</p>
        <p>Permitted brands: {{ implode(', ', config('eolas_ai.permitted_brands')) ?: 'None until the provider is approved' }}</p>
        <p>Monthly limit: {{ config('eolas_ai.monthly_limit_gbp') ?: 'Not set' }}</p>
        <p>Estimated cost this month: £{{ $usageCost }}. Tokens recorded: {{ $usageTokens }}. The estimate uses the configured model rates and is not an invoice.</p>
        <p>Daily request limit: {{ config('eolas_ai.daily_request_limit') }}. Monthly limit: £{{ number_format((float) config('eolas_ai.monthly_limit_gbp'), 2) }}.</p>
        <p>Emergency stop: {{ $transmission->emergencyStopped() ? 'On' : 'Off' }}</p>
        <p>{{ $transmission->status() }}</p>
        <h2>Categories awaiting approval</h2>
        <p>Approvals are off until an administrator records one. An approval applies to one category and to {{ $brand?->name ?? 'the selected broker' }}@if ($brand?->code) ({{ $brand->code }})@endif only. Another broker needs its own approval. Withdrawal takes effect immediately. The emergency stop blocks every request for this broker even when a category stays marked approved.</p>
        <p>Try a prepared fictional quotation before a customer quotation. Approving a category then applies to customer quotations for this broker as well.</p>
        @forelse ($fictional as $quotation)
            <p><a href="{{ route('quotations.show', $quotation) }}">{{ $quotation->reference }}</a> is a prepared fictional quotation.</p>
        @empty
            <p>No prepared fictional quotation is stored for this broker yet.</p>
        @endforelse
        <h3>Never included</h3>
        <ul>
            @foreach ($excluded as $item)
                <li>{{ $item }}</li>
            @endforeach
        </ul>
        @foreach (\App\Services\Ai\AiTransmissionPolicy::PREPARED as $category => $description)
            <p><strong>{{ $category }}</strong> for {{ $brand?->name ?? 'this broker' }}@if ($brand?->code) ({{ $brand->code }})@endif — {{ $description }}</p>
            <p>{{ $transmission->categoryGranted($category) ? 'Approved for this broker.' : 'Not approved. Nothing in this category is sent.' }}</p>
            <ul>
                @foreach ($packets[$category] as $field => $meaning)
                    <li><strong>{{ $field }}</strong> — {{ $meaning }}</li>
                @endforeach
            </ul>
            @if ($canTest)
                <form method="post" action="{{ route('settings.ai.category') }}">
                    @csrf
                    <input type="hidden" name="category" value="{{ $category }}">
                    <input type="hidden" name="approved" value="{{ $transmission->categoryGranted($category) ? '0' : '1' }}">
                    <button class="btn btn-secondary" type="submit">{{ $transmission->categoryGranted($category) ? 'Withdraw approval' : 'Approve for this broker' }}</button>
                </form>
            @endif
        @endforeach
        @if ($canTest)
            <form method="post" action="{{ route('settings.ai.emergency') }}">
                @csrf
                <input type="hidden" name="stopped" value="{{ $transmission->emergencyStopped() ? '0' : '1' }}">
                <button class="btn btn-danger" type="submit">{{ $transmission->emergencyStopped() ? 'Clear emergency stop' : 'Emergency stop' }}</button>
            </form>
            <form method="post" action="{{ route('settings.ai.test') }}">
                @csrf
                <button class="btn btn-secondary" type="submit">Run synthetic connection check</button>
            </form>
            <p>The check sends the words "Reply with the single word ready." It does not send a customer, quotation, policy, or email. It does not run until a replacement key, provider approval, and the connection-test category are all recorded.</p>
        @endif
    </section>
    <section class="card">
        <div class="card-pad"><h2>Recent connection checks</h2></div>
        <table>
            <thead><tr><th>When</th><th>Purpose</th><th>Outcome</th><th>Sent</th></tr></thead>
            <tbody>
                @forelse ($events as $event)
                    <tr>
                        <td>{{ uk_datetime($event->occurred_at) }}</td>
                        <td>{{ $event->metadata['purpose'] ?? $event->event }}</td>
                        <td>{{ $event->outcome }}</td>
                        <td>{{ ($event->metadata['sent'] ?? false) ? 'Yes' : 'No' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4">No model request has been recorded for this broker. A provider error is recorded here as its purpose and outcome, without the request text.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
@endsection
