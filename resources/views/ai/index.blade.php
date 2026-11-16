@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Ask Eòlas</h1><p>{{ app(\App\Services\Ai\AiTransmissionPolicy::class)->mayExplainOperations() ? 'Operational questions are explained from the stored counts for this broker. A missing figure is not estimated.' : 'Questions are answered from stored counts for this broker. An operational briefing is not sent until that category is approved.' }}</p></div></header>
    <div class="banner">Eòlas AI cannot issue policies, change prices, take payments, cancel policies or send customer communications. A reply on this page does not mean an operation was completed.</div>
    <form class="card card-pad" method="post" action="{{ route('ai.store') }}">
        @csrf
        <div class="field"><label for="prompt">Question</label><textarea id="prompt" name="prompt" rows="4" required>{{ old('prompt') }}</textarea></div>
        <button class="btn btn-primary" type="submit">Ask</button>
    </form>
    @foreach ($conversations as $conversation)
        <section class="card card-pad">
            <h2>{{ $conversation->title }}</h2>
            @foreach ($conversation->messages as $message)
                <p><strong>{{ ucfirst($message->role) }}:</strong> {{ $message->content }}</p>
                @if (is_array($message->metadata['transmission_preview'] ?? null))
                    <details>
                        <summary>What would be sent</summary>
                        <p>{{ ($message->metadata['transmission_sent'] ?? false) ? 'This de-identified packet was sent.' : 'This de-identified packet was not sent. The category is awaiting approval.' }}</p>
                        <pre>{{ json_encode($message->metadata['transmission_preview'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                    </details>
                @endif
            @endforeach
            @foreach ($conversation->proposedActions as $action)
                <p><span class="badge badge-danger">{{ $action->status->label() }}</span> {{ $action->action_type }} — {{ $action->decision_note }}</p>
            @endforeach
        </section>
    @endforeach
@endsection
