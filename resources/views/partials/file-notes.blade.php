<section class="card card-pad file-notes">
    <h2>Notes</h2>
    @forelse ($notes as $note)
        <article class="note-preview">
            <p>{{ $note->body }}</p>
            <small>{{ $note->author?->name ?: 'Eòlas' }} · Recorded {{ uk_datetime($note->recorded_at) }}</small>
        </article>
    @empty
        <p class="file-empty">No notes recorded.</p>
    @endforelse
    @if (auth()->user()->hasPermission('quotes.create') || auth()->user()->hasPermission('customers.update') || auth()->user()->hasPermission('renewals.manage') || auth()->user()->hasPermission('tasks.manage'))
        <form method="post" action="{{ $action }}">
            @csrf
            <h3>Add note</h3>
            <p class="note-recorded">Recorded {{ uk_datetime(now()) }}. This time is saved with the note and cannot be changed.</p>
            <div class="field">
                <label for="file-note-body">Note</label>
                <textarea id="file-note-body" name="body" rows="4" maxlength="5000" required>{{ old('body') }}</textarea>
            </div>
            <button class="btn btn-primary" type="submit">Save note</button>
        </form>
    @endif
</section>
