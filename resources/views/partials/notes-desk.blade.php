@php
    $canWrite = $canWrite ?? false;
    $followUp = $followUp ?? false;
    $placeholder = $placeholder ?? 'Write a note...';
    $authors = $authors ?? collect();
    $total = $notes instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator ? $notes->total() : $notes->count();
@endphp
<div class="notes-desk">
    <section class="card" aria-label="Notes">
        <div class="notes-desk-head">
            <h2>Notes ({{ $total }})</h2>
        </div>
        <form class="notes-filters" method="get">
            @foreach (request()->except(['page', 'note', 'noted_from', 'noted_to', 'author']) as $name => $value)
                @if (is_string($value))
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endif
            @endforeach
            <div class="notes-filter-row">
                <label>Note
                    <input class="notes-filter" type="search" name="note" value="{{ request('note') }}" placeholder="Filter notes..." aria-label="Filter notes">
                </label>
                <label>Author
                    <select class="notes-input" name="author" data-plain aria-label="Note author">
                        <option value="">Anyone</option>
                        @foreach ($authors as $author)
                            <option value="{{ $author['id'] }}" @selected(request('author') === $author['id'])>{{ $author['name'] }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <div class="notes-filter-row">
                <label>From
                    <input class="notes-input" type="date" name="noted_from" data-plain value="{{ request('noted_from') }}" aria-label="Notes from">
                </label>
                <label>To
                    <input class="notes-input" type="date" name="noted_to" data-plain value="{{ request('noted_to') }}" aria-label="Notes to">
                </label>
            </div>
            <div class="notes-filter-actions">
                <button class="btn btn-secondary" type="submit">Filter</button>
            </div>
        </form>
        <div>
            @forelse ($notes as $note)
                @php
                    $author = $note->author?->name ?: 'Eòlas';
                    $when = uk_datetime($note->recorded_at ?? $note->created_at);
                @endphp
                <article class="note-item">
                    <div class="note-body">{{ $note->body }}</div>
                    <div class="note-meta">{{ $author }} · {{ $when }}</div>
                </article>
            @empty
                <p class="note-item note-empty">{{ request()->hasAny(['note', 'noted_from', 'noted_to', 'author']) ? 'No matching notes.' : 'No notes recorded.' }}</p>
            @endforelse
        </div>
        @if ($notes instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator && $total > 0)
            <div class="notes-foot">
                <nav class="pager" aria-label="Note pages">
                    <p>{{ $total }} {{ \Illuminate\Support\Str::plural('record', $total) }} · page {{ $notes->currentPage() }} of {{ $notes->lastPage() }}</p>
                    <p class="pager-links">
                        @if ($notes->onFirstPage())
                            <span class="btn" aria-disabled="true">Previous</span>
                        @else
                            <a class="btn" href="{{ $notes->previousPageUrl() }}">Previous</a>
                        @endif
                        @foreach ($notes->getUrlRange(max(1, $notes->currentPage() - 2), min($notes->lastPage(), $notes->currentPage() + 2)) as $page => $url)
                            @if ($page === $notes->currentPage())
                                <span class="btn is-current" aria-current="page">{{ $page }}</span>
                            @else
                                <a class="btn" href="{{ $url }}">{{ $page }}</a>
                            @endif
                        @endforeach
                        @if ($notes->hasMorePages())
                            <a class="btn btn-navy" href="{{ $notes->nextPageUrl() }}">Next</a>
                        @else
                            <span class="btn" aria-disabled="true">Next</span>
                        @endif
                    </p>
                </nav>
            </div>
        @endif
    </section>
    @if ($canWrite)
        <section class="card" aria-label="Add note">
            <div class="notes-desk-head">
                <h2>Add note</h2>
            </div>
            <form class="notes-form" id="note-form" method="post" action="{{ $action }}">
                @csrf
                <div>
                    <label class="notes-label" for="note-body">Note</label>
                    <textarea id="note-body" class="notes-text" name="body" placeholder="{{ $placeholder }}" maxlength="5000" required>{{ old('body') }}</textarea>
                    <p class="note-recorded">Recorded {{ uk_datetime(now()) }}. This time is saved with the note and cannot be changed.</p>
                </div>
                @if ($followUp)
                    <div class="task-toggle-box">
                        <label class="notes-check">
                            <input type="checkbox" name="follow_up" value="1" @checked(old('follow_up'))>
                            <span>Also create a follow-up task</span>
                        </label>
                        <div class="task-fields">
                            <div>
                                <label class="notes-label" for="follow-up-title">Task title</label>
                                <input id="follow-up-title" class="notes-input" name="follow_up_title" value="{{ old('follow_up_title') }}" placeholder="Follow up">
                            </div>
                            <div>
                                <label class="notes-label" for="follow-up-due">Due</label>
                                <input id="follow-up-due" class="notes-input" type="datetime-local" name="follow_up_due" value="{{ old('follow_up_due') }}">
                            </div>
                        </div>
                    </div>
                @endif
                <div class="notes-form-foot">
                    <button class="btn btn-primary" type="submit">Save note</button>
                </div>
            </form>
        </section>
    @endif
</div>
