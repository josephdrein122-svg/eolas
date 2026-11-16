@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>Email intelligence</h1>
            <p>Imported underwriting correspondence for this broker. An extracted figure stays provisional until a reviewer verifies it. Ask Eòlas can show that provisional evidence separately, with a warning. It is not a confirmed historical price.</p>
        </div>
    </header>
    @if ($errors->any())
        <div class="banner" role="alert">{{ $errors->first() }}</div>
    @endif
    <nav class="tabs" aria-label="Email intelligence">
        @foreach ($sections as $key => $label)
            <a href="{{ route('email-intelligence.index', ['section' => $key]) }}" @class(['active' => $section === $key])>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($section === 'overview')
        <section class="stat-grid">
            <article class="card card-pad"><h2>{{ $counts['imported'] }}</h2><p>Imported messages</p></article>
            <article class="card card-pad"><h2>{{ $counts['awaiting'] }}</h2><p>Awaiting review</p></article>
            <article class="card card-pad"><h2>{{ $counts['verified'] }}</h2><p>Verified messages</p></article>
            <article class="card card-pad"><h2>{{ $counts['rejected'] }}</h2><p>Rejected messages</p></article>
            <article class="card card-pad"><h2>{{ $counts['premiums'] }}</h2><p>Verified premiums</p></article>
        </section>
        <section class="card card-pad">
            <h2>What this screen can show</h2>
            <p>A reviewer can import a selected message, or the sanitised sample set, and check the suggested classification. A premium is counted as confirmed only after a person verifies it. A text figure in a PDF stays linked to that file and is not verified automatically. A retention period has not been confirmed, so imported messages are kept until an authorised policy is recorded.</p>
        </section>
    @endif

    @if ($section === 'imports')
        <section class="card card-pad">
            <h2>Providers</h2>
            <table>
                <thead><tr><th>Provider</th><th>Status</th><th>Note</th></tr></thead>
                <tbody>
                    @foreach ($providers as $provider)
                        <tr>
                            <td>{{ $provider->name() }}</td>
                            <td>{{ $provider->available() ? 'Available for selected files' : 'Not connected' }}</td>
                            <td>{{ $provider->unavailableReason() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($canReview)
                <h2>Retention</h2>
                @if ($retention)
                    <p>Imported files are kept for {{ $retention['period_days'] }} days. Scope: {{ $retention['scope'] }} Recorded {{ $retention['acknowledged_at'] }}. This period is provisional until privacy and records management approve it.</p>
                @else
                    <p>No retention policy is recorded for this broker. Historical files cannot be uploaded until one is saved. A mailbox is not connected.</p>
                @endif
                <form method="post" action="{{ route('email-intelligence.retention') }}">
                    @csrf
                    <div class="form-grid">
                        <label class="field">Keep imported files for (days)<input type="number" name="period_days" min="30" max="3650" value="{{ old('period_days', $retention['period_days'] ?? 2190) }}" required></label>
                        <label class="field">Note<input name="note" value="{{ old('note') }}" placeholder="Why this period was chosen"></label>
                    </div>
                    <div class="form-actions"><button class="btn btn-secondary" type="submit">Record retention policy</button></div>
                </form>
                <form method="post" action="{{ route('email-intelligence.retention.delete') }}">
                    @csrf
                    <button class="btn btn-danger" type="submit">Delete messages past their retention date</button>
                </form>
                <h2>Configured historical folder</h2>
                <p>This reads the folder configured for this application. It is not a public upload location, and the original files are left unchanged.</p>
                <form method="post" action="{{ route('email-intelligence.mailbox') }}">
                    @csrf
                    <div class="form-actions"><button class="btn" type="submit">Import historical correspondence</button></div>
                </form>
                <h2>Upload historical files</h2>
                <p>Choose .eml files, an .mbox archive, or a .zip of those files. Outlook .msg files are counted as unsupported. The files are stored for this broker only and are not executed.</p>
                <form method="post" action="{{ route('email-intelligence.upload') }}" enctype="multipart/form-data">
                    @csrf
                    <label class="dropzone">Drop email files here, or choose them
                        <input type="file" name="files[]" multiple accept=".eml,.mbox,.zip,.msg" required>
                    </label>
                    <label class="field">Product context, optional<input name="product_code" value="{{ old('product_code') }}" placeholder="private_car"></label>
                    <div class="form-actions"><button class="btn" type="submit">Queue selected files</button></div>
                </form>
                @if ($batches->isNotEmpty())
                    <table>
                        <thead><tr><th>When</th><th>Status</th><th>Uploaded</th><th>Processed</th><th>Review</th><th>Duplicates</th><th>Unsupported</th><th>Errors</th></tr></thead>
                        <tbody>
                            @foreach ($batches as $batch)
                                <tr>
                                    <td>{{ uk_datetime($batch->created_at) }}</td>
                                    <td>{{ $batch->status }}</td>
                                    <td>{{ $batch->uploaded }}</td>
                                    <td>{{ $batch->processed }}</td>
                                    <td>{{ $batch->needs_review }}</td>
                                    <td>{{ $batch->duplicates }}</td>
                                    <td>{{ $batch->unsupported }}</td>
                                    <td>{{ $batch->errors }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @foreach ($batches as $batch)
                        @foreach ($batch->notes ?? [] as $note)
                            <p>{{ $note }}</p>
                        @endforeach
                    @endforeach
                @endif
                <form method="post" action="{{ route('email-intelligence.samples') }}" class="form-actions">
                    @csrf
                    <button class="btn btn-secondary" type="submit">Import sanitised samples</button>
                </form>
                <p>The sample set is invented correspondence for review practice. It is not All Sport's quotation history.</p>
                <h2>Import one message</h2>
                <form method="post" action="{{ route('email-intelligence.import') }}">
                    @csrf
                    <div class="form-grid">
                        <label class="field">Message identifier<input name="external_message_id" value="{{ old('external_message_id') }}" required></label>
                        <label class="field">Thread identifier<input name="thread_id" value="{{ old('thread_id') }}"></label>
                        <label class="field">Direction
                            <select name="direction">
                                <option value="inbound">Inbound, from an underwriter</option>
                                <option value="outbound">Outbound, from the broker</option>
                            </select>
                        </label>
                        <label class="field">Sender email<input type="email" name="sender_email" value="{{ old('sender_email') }}" required></label>
                        <label class="field">Sender name<input name="sender_name" value="{{ old('sender_name') }}"></label>
                        <label class="field">Recipients<input name="recipients" value="{{ old('recipients') }}" placeholder="one@example.com, two@example.com"></label>
                        <label class="field">Subject<input name="subject" value="{{ old('subject') }}" required></label>
                        <label class="field">Sent<input type="datetime-local" name="sent_at" value="{{ old('sent_at') }}"></label>
                        <label class="field">Attachment name<input name="attachment_name" value="{{ old('attachment_name') }}" placeholder="Metadata only"></label>
                    </div>
                    <label class="field">Message<textarea name="body" rows="8" required>{{ old('body') }}</textarea></label>
                    <div class="form-actions"><button class="btn" type="submit">Import message</button></div>
                </form>
            @else
                <p>You can read this queue. Importing a message needs the review permission.</p>
            @endif
        </section>
    @endif

    @if ($section === 'review')
        <section class="card">
            <div class="card-pad"><h2>Awaiting review</h2><p>Open a message to see the original text, the suggestion, and any conflict. Verifying is a separate action.</p></div>
            <table>
                <thead><tr><th>Sent</th><th>Direction</th><th>From</th><th>Subject</th><th></th></tr></thead>
                <tbody>
                    @forelse ($queue as $message)
                        <tr>
                            <td>{{ $message->sent_at ? uk_datetime($message->sent_at) : 'Not recorded' }}</td>
                            <td>{{ $message->direction === 'outbound' ? 'Broker' : 'Underwriter' }}</td>
                            <td>{{ $message->sender_email }}</td>
                            <td>{{ $message->subject }}</td>
                            <td><a href="{{ route('email-intelligence.index', ['section' => 'review', 'message' => $message->id]) }}">Review</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="5">No messages are waiting for review.</td></tr>
                    @endforelse
                </tbody>
            </table>
            {{ $queue->links() }}
        </section>
        @if ($selected)
            <section class="card card-pad">
                <h2>{{ $selected->subject }}</h2>
                <p>{{ $selected->direction === 'outbound' ? 'Sent by the broker' : 'Received from an underwriter' }} · {{ $selected->sender_name }} · {{ $selected->sender_email }} · {{ $selected->import_source === 'sample' ? 'Sanitised sample' : 'Selected import' }}</p>
                @if ($selected->contains_instruction)
                    <div class="banner" role="status">This message contains instructions. They were not followed.</div>
                @endif
                <button class="btn btn-secondary" type="button" data-open="email-evidence">Open source evidence</button>
                <h3>Suggested classification</h3>
                <ul>
                    @foreach ($selected->classifications as $classification)
                        <li>{{ $classification->category->label() }} · {{ $classification->validation_status }}@if ($classification->reviewer) · {{ $classification->reviewer->name }} {{ uk_datetime($classification->reviewed_at) }}@endif</li>
                    @endforeach
                </ul>
                <h3>Extracted fields</h3>
                <table>
                    <thead><tr><th>Field</th><th>Value</th><th>Status</th><th>Source</th></tr></thead>
                    <tbody>
                        @forelse ($selected->extractions as $extraction)
                            <tr>
                                <td>{{ str_replace('_', ' ', $extraction->field) }}</td>
                                <td>{{ $extraction->value ?? 'Not found' }}</td>
                                <td>{{ $extraction->validation_status }}</td>
                                <td>{{ $extraction->source_excerpt ?? 'No source line' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4">No underwriting fields were found in this message.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <p>
                    Suggested quotation:
                    @if ($selected->suggestedQuotation)
                        {{ $selected->suggestedQuotation->reference }}
                    @else
                        Not found
                    @endif
                    · Confirmed quotation:
                    @if ($selected->quotation)
                        {{ $selected->quotation->reference }}
                    @else
                        Not confirmed
                    @endif
                    · Underwriter:
                    {{ $selected->organisation->name ?? 'Not resolved' }}
                </p>
                @if ($canReview && $selected->import_status === 'imported')
                    <form method="post" action="{{ route('email-intelligence.correct', $selected) }}">
                        @csrf
                        <div class="form-grid">
                            <label class="field">Field
                                <select name="field">
                                    @foreach (['premium', 'ipt', 'insurer_fee', 'broker_fee', 'quotation_reference', 'insurer', 'underwriter', 'cover_type', 'conditions', 'exclusions'] as $field)
                                        <option value="{{ $field }}">{{ str_replace('_', ' ', $field) }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="field">Corrected value<input name="value"></label>
                        </div>
                        <div class="form-actions"><button class="btn btn-secondary" type="submit">Correct field</button></div>
                    </form>
                    @if ($selected->suggestedQuotation && ! $selected->quotation_id)
                        <form method="post" action="{{ route('email-intelligence.confirm', $selected) }}">
                            @csrf
                            <input type="hidden" name="quotation_id" value="{{ $selected->suggested_quotation_id }}">
                            <button class="btn btn-secondary" type="submit">Confirm quotation match</button>
                        </form>
                    @endif
                    @if ($organisations->isNotEmpty())
                        <form method="post" action="{{ route('email-intelligence.resolve', $selected) }}">
                            @csrf
                            <label class="field">Underwriter organisation
                                <select name="underwriter_organisation_id">
                                    @foreach ($organisations as $organisation)
                                        <option value="{{ $organisation->id }}">{{ $organisation->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <div class="form-actions"><button class="btn btn-secondary" type="submit">Resolve underwriter</button></div>
                        </form>
                    @endif
                    <form method="post" action="{{ route('email-intelligence.verify', $selected) }}" class="form-actions">
                        @csrf
                        <button class="btn" type="submit">Mark verified</button>
                    </form>
                    <form method="post" action="{{ route('email-intelligence.reject', $selected) }}">
                        @csrf
                        <button class="btn btn-danger" type="submit">Reject as unrelated</button>
                    </form>
                @endif
            </section>
            <div class="modal" id="email-evidence">
                <div class="modal-card modal-wide">
                    <header><h2>Source evidence</h2><button type="button" data-close aria-label="Close">×</button></header>
                    <p>{{ $selected->subject }} · {{ $selected->sender_email }} · {{ $selected->sent_at ? uk_datetime($selected->sent_at) : 'Sent date not recorded' }}</p>
                    <pre class="evidence">{{ $selected->body }}</pre>
                    @if ($selected->attachments)
                        <ul>
                            @foreach ($selected->attachments as $attachment)
                                <li>{{ $attachment['name'] }}@if (! empty($attachment['bytes'])) · {{ $attachment['bytes'] }} bytes @endif · contents not stored</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        @endif
    @endif

    @if ($section === 'quotations')
        @include('email-intelligence.quotations')
    @endif

    @if ($section === 'verified')
        <section class="card">
            <div class="card-pad"><h2>Verified market responses</h2><p>Each row is one verified reply. A revised premium is a later row, and the original row stays as it was.</p></div>
            <table>
                <thead><tr><th>Date</th><th>Insurer</th><th>Underwriter</th><th>Outcome</th><th>Revision</th><th>Premium</th><th>Broker fee</th><th>Evidence</th></tr></thead>
                <tbody>
                    @forelse ($responses as $response)
                        <tr>
                            <td>{{ $response->quoted_on ? uk_date($response->quoted_on) : 'Not recorded' }}</td>
                            <td>{{ $response->insurer_name ?? 'Not recorded' }}</td>
                            <td>{{ $response->underwriter_name ?? 'Not recorded' }}</td>
                            <td>{{ $response->outcome }}</td>
                            <td>{{ $response->sequence === 1 ? 'Original' : 'Revision '.($response->sequence - 1) }}</td>
                            <td>{{ money($response->premium) }}</td>
                            <td>{{ money($response->broker_fee) }}</td>
                            <td><a href="{{ route('email-intelligence.index', ['section' => 'review', 'message' => $response->imported_email_id]) }}">Source</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="8">No verified premium or outcome is stored.</td></tr>
                    @endforelse
                </tbody>
            </table>
            {{ $responses->links() }}
        </section>
    @endif

    @if ($section === 'directory')
        <section class="card card-pad">
            <h2>Underwriters named in verified replies</h2>
            <p>This list counts stored replies. It does not rank a market or describe an appetite that has not been recorded. The directory itself is maintained separately.</p>
            <p><a href="{{ route('underwriters.index') }}">Open the underwriter directory</a></p>
            <table>
                <thead><tr><th>Insurer</th><th>Verified replies</th></tr></thead>
                <tbody>
                    @forelse ($insurerCounts as $row)
                        <tr><td>{{ $row->insurer_name }}</td><td>{{ $row->replies }}</td></tr>
                    @empty
                        <tr><td colspan="2">No verified reply names an insurer yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    @endif

    @if ($section === 'quality')
        <section class="card card-pad">
            <h2>Data quality</h2>
            <p>{{ $uncertain }} extraction{{ $uncertain === 1 ? '' : 's' }} have conflicting values. {{ $missingReferences }} quote-like message{{ $missingReferences === 1 ? '' : 's' }} have no quotation reference. Missing values stay empty. They are not filled with a default.</p>
            <p>{{ $counts['quotes'] }} historical quotation{{ $counts['quotes'] === 1 ? '' : 's' }} and {{ $counts['premiums'] }} verified premium{{ $counts['premiums'] === 1 ? '' : 's' }} are stored. Unverified extractions are excluded from those premiums.</p>
            @foreach ($quotes as $quote)
                <h3>{{ $quote->thread_id ?? 'Message without a thread' }}</h3>
                <ul>
                    @foreach ($quote->risk as $key => $value)
                        <li>{{ str_replace('_', ' ', $key) }}: {{ $value ?? 'Not recorded' }}</li>
                    @endforeach
                </ul>
            @endforeach
            {{ $quotes->links() }}
        </section>
    @endif

    @if ($section === 'history')
        <section class="card">
            <div class="card-pad"><h2>Processing history</h2></div>
            <table>
                <thead><tr><th>When</th><th>Event</th><th>Detail</th><th>Staff</th></tr></thead>
                <tbody>
                    @forelse ($events as $event)
                        <tr>
                            <td>{{ uk_datetime($event->created_at) }}</td>
                            <td>{{ str_replace('_', ' ', $event->event) }}</td>
                            <td>{{ $event->description }}</td>
                            <td>{{ $event->actor->name ?? 'System' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4">No correspondence has been processed.</td></tr>
                    @endforelse
                </tbody>
            </table>
            {{ $events->links() }}
        </section>
    @endif
@endsection
