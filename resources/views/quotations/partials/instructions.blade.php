@foreach ($instructions as $instruction)
    <section class="banner" role="note">
        <strong>{{ $instruction->title }}</strong>
        <p>{{ $instruction->body }}</p>
        <p class="hint">Insurer instruction. It does not change the price returned by the insurer.</p>
        @if ($instruction->requires_acknowledgement && auth()->user()->hasPermission('insurer_instructions.acknowledge'))
            @if ($instruction->acknowledgements->contains('user_id', auth()->id()))
                <p>You have acknowledged this instruction.</p>
            @else
                <form method="post" action="{{ route('insurer-instructions.acknowledge', $instruction) }}">
                    @csrf
                    <button class="btn" type="submit">Acknowledge</button>
                </form>
            @endif
        @endif
    </section>
@endforeach
