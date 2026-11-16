@if (auth()->user()->hasPermission('intelligence.view'))
    <section class="card card-pad" id="sales-coach">
        <h2>AI Sales Coach</h2>
        @if (! empty($quotation) && ($quotation->latestVersion->proposal_data['sample_record'] ?? false) === true)
            <p>This is a prepared fictional quotation. Use it to try the coaching packet before opening a customer quotation.</p>
        @endif
        @if (app(\App\Services\Ai\AiTransmissionPolicy::class)->mayDraftSyntheticCoaching())
            <p>Type the objection as the customer said it. Eòlas classifies it locally. The customer's words are not sent. A prepared fictional quotation can use the practice category. A customer quotation shows the packet and is not sent until real quotation coaching is approved for this broker. The draft is not an insurer quotation. Start Call Assistance is not available, and a browser microphone cannot hear the other person on a telephone call.</p>
        @else
            <p>Type the customer's objection. The reply uses the record on this page. A model has not written this reply. Live call transcription is off, and nothing is recorded from a microphone or a phone line.</p>
        @endif
        <form method="post" action="{{ route('sales-coach.store') }}">
            @csrf
            <input type="hidden" name="quotation_id" value="{{ $quotation->id ?? '' }}">
            @if (! empty($policy ?? null))
                <input type="hidden" name="policy_id" value="{{ $policy->id }}">
            @endif
            @if (! empty($customer ?? null) && empty($quotation ?? null))
                <input type="hidden" name="customer_id" value="{{ $customer->id }}">
            @endif
            <div class="field">
                <label for="quotation_query">Find a quotation</label>
                <input id="quotation_query" type="search" data-quotation-search maxlength="80" autocomplete="off" placeholder="Quote reference, name, or postcode">
                <div class="ai-search-results" data-quotation-results hidden></div>
                <p class="ai-search-summary" data-quotation-summary @if (empty($quotation ?? null)) hidden @endif>@if (! empty($quotation ?? null))Using {{ $quotation->reference }}.@endif</p>
            </div>
            <div class="field">
                <label for="objection">What did the customer say?</label>
                <textarea id="objection" name="objection" rows="3" maxlength="500" required placeholder="The premium is too high.">{{ old('objection') }}</textarea>
            </div>
            <button class="btn btn-primary" type="submit">Ask assistant</button>
        </form>
        @if (is_array(session('coach')))
            @php
                $coach = session('coach');
                $response = $coach['suggested_response'] ?? '';
                $local = $coach['sayable'] ?? '';
                $spoken = trim((string) ($response !== '' ? $response : $local));
                $ask = trim((string) ($coach['question'] ?? ''));
                $copy = $ask !== '' ? $spoken."\n\n".$ask : $spoken;
            @endphp
            <h3>{{ $coach['headline'] }}</h3>
            @if (! empty($coach['objection_label']))
                <p>Classified as {{ $coach['objection_label'] }}. The customer's words stay in Eòlas.</p>
            @endif
            @if ($spoken !== '')
                <div class="field">
                    <label for="coach-sayable">Suggested wording</label>
                    <textarea id="coach-sayable" readonly rows="5">{{ $copy }}</textarea>
                    <button class="btn btn-secondary" type="button" data-copy="coach-sayable">Copy wording</button>
                </div>
                <p>Copy this for the call. The facts and warnings below stay with you.</p>
            @else
                <p>There is no figure on this record that can be read back to the customer.</p>
            @endif
            @if (! empty($coach['knowledge']))
                <h3>Approved guidance used</h3>
                @foreach ($coach['knowledge'] as $article)
                    <p>{{ $article['title'] }}</p>
                    <p>{{ $article['body'] }}</p>
                    <p>Source: {{ $article['source'] }}. Version {{ $article['version'] }}.</p>
                @endforeach
            @endif
            <h3>Supporting facts</h3>
            @foreach ($coach['facts'] as $fact)
                <p>{{ $fact }}</p>
            @endforeach
            <h3>Follow-up question</h3>
            <p>{{ $coach['question'] }}</p>
            <h3>Available approved alternatives</h3>
            @foreach ($coach['alternatives'] as $alternative)
                <p>{{ $alternative }}</p>
            @endforeach
            @foreach ($coach['authority'] as $line)
                <p>{{ $line }}</p>
            @endforeach
            <h3>Relevant warnings</h3>
            @foreach ($coach['warnings'] as $warning)
                <p>{{ $warning }}</p>
            @endforeach
            @if (($coach['model_backed'] ?? false) === true)
                <form method="post" action="{{ route('sales-coach.feedback') }}">
                    @csrf
                    <p>Was this suggested wording useful?</p>
                    <button class="btn btn-secondary" type="submit" name="helpful" value="1">Helpful</button>
                    <button class="btn btn-secondary" type="submit" name="helpful" value="0">Not helpful</button>
                    <div class="field">
                        <label for="coach-feedback-note">Why it was not useful (optional)</label>
                        <textarea id="coach-feedback-note" name="note" rows="2" maxlength="240"></textarea>
                    </div>
                </form>
            @endif
            <details>
                <summary>Detailed explanation</summary>
                <h3>Approved wording</h3>
                @foreach ($coach['guidance'] as $line)
                    <p>{{ $line }}</p>
                @endforeach
                @if (is_array($coach['transmission_preview'] ?? null))
                    <h3>What would be sent</h3>
                    <p>This preview is for {{ $coach['transmission_category'] }}. @if (($coach['model_backed'] ?? false) === true)The structured packet was sent. The customer's words were not included.@else It was not sent.@endif</p>
                    <pre>{{ json_encode($coach['transmission_preview'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                @endif
                @foreach ($coach['sources'] as $source)
                    <p><a href="{{ $source['href'] }}">{{ $source['label'] }}</a></p>
                @endforeach
            </details>
        @endif
    </section>
@endif
