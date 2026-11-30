@if (($insurerEmailHistory ?? []) !== [])
    <h2>Insurer email history</h2>
    @foreach ($insurerEmailHistory as $entry)
        <article>
            <h3>{{ $entry['name'] }}</h3>
            <p>Scheme {{ $entry['scheme_id'] }} · {{ $entry['status'] }}</p>
            @if ($entry['prepared_at'])
                <p>Draft prepared {{ uk_datetime($entry['prepared_at']) }}@if ($entry['prepared_by']) by {{ $entry['prepared_by'] }}@endif.@if ($entry['edited_at']) Last edited {{ uk_datetime($entry['edited_at']) }}.@endif</p>
            @endif
            @forelse ($entry['attempts'] as $attempt)
                <section>
                    <p>{{ $attempt['status'] }} · {{ $attempt['method'] }} · {{ uk_datetime($attempt['at']) }}@if ($attempt['by']) · {{ $attempt['by'] }}@endif</p>
                    @if (($attempt['from'] ?? '') !== '')
                        <p>From: {{ $attempt['from'] }}</p>
                    @endif
                    <p>To: {{ $attempt['to'] }}@if ($attempt['cc'] !== '') · CC: {{ $attempt['cc'] }}@endif</p>
                    <p>Subject: {{ $attempt['subject'] }}</p>
                    <p style="white-space: pre-wrap;">{{ $attempt['body'] }}</p>
                    <p>Attachments: {{ $attempt['documents'] === [] ? 'None' : implode(', ', $attempt['documents']) }}</p>
                    @if ($attempt['provider_message_id'])
                        <p>Provider message ID: {{ $attempt['provider_message_id'] }}. {{ $attempt['delivery_note'] }}</p>
                    @endif
                    @if ($attempt['error'])
                        <p>{{ $attempt['status'] === 'Failed' ? 'Error' : 'Note' }}: {{ $attempt['error'] }}</p>
                    @endif
                </section>
            @empty
                <p>No handoff or submission has been recorded for this draft.</p>
            @endforelse
        </article>
    @endforeach
@endif
