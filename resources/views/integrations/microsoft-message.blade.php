@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>{{ $message->subject ?: 'Mailbox message' }}</h1>
            <p>{{ $message->from_name ?: 'Sender' }} · {{ $message->from_address ?: 'No address' }}</p>
        </div>
        <div class="enquiry-end">
            @if ($message->quotation)
                <a class="btn" href="{{ route('quotations.show', $message->quotation) }}">Back to quotation</a>
            @endif
            <a class="btn" href="{{ route('integrations.microsoft') }}">Microsoft 365</a>
        </div>
    </header>

    @if (session('status'))
        <p class="banner">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <div class="banner" role="alert">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <div class="reply-review">
        <section class="card card-pad reply-letter">
            <div class="reply-kicker">Email</div>
            <dl class="reply-facts">
                <div><dt>From</dt><dd>{{ $message->from_name ?: 'Sender' }} · {{ $message->from_address ?: 'No address' }}</dd></div>
                <div><dt>Received</dt><dd>{{ $message->received_at ? uk_datetime($message->received_at) : 'Not recorded' }}</dd></div>
                @if ($message->quotation)
                    <div><dt>Quotation</dt><dd><a href="{{ route('quotations.show', $message->quotation) }}">{{ $message->quotation->reference }}</a></dd></div>
                    <div><dt>Insurer</dt><dd>{{ $message->entry?->displayName() ?: ($message->underwriterSubmission?->organisation?->name ?: 'Not recorded') }}</dd></div>
                @endif
            </dl>
            <div class="reply-body">{{ $message->body_text ?: 'No text body was stored.' }}</div>
            <h2>Attachments</h2>
            @if ($message->attachments->isEmpty())
                <p>No attachments were recorded.</p>
            @else
                <ul class="enquiry-files">
                    @foreach ($message->attachments as $attachment)
                        <li>
                            @if ($attachment->document)
                                <a href="{{ route('documents.download', $attachment->document) }}">{{ $attachment->name ?: 'Attachment' }}</a>
                            @else
                                {{ $attachment->name ?: 'Attachment' }} — {{ $attachment->download_error ?: 'Not downloaded' }}
                            @endif
                        </li>
                    @endforeach
                </ul>
                @if ($message->email_message_id)
                    <form method="post" action="{{ route('integrations.microsoft.attachments', $message) }}">
                        @csrf
                        <button class="btn" type="submit">Retry attachment download</button>
                    </form>
                @endif
            @endif
        </section>

        <div class="reply-side">
            @include('integrations.partials.insurer-extraction')
        </div>
    </div>

    @if (! $message->email_message_id)
        <section class="card card-pad">
            <h2>Link to quotation</h2>
            <p>Use this for a test email or an unusual reply. Linking does not add the sender to the insurer contacts and does not confirm insurer terms.</p>
            <form method="get" action="{{ route('integrations.microsoft.message', $message) }}">
                <label>Quotation reference
                    <input name="reference" value="{{ $reference }}" maxlength="40" required>
                </label>
                <button class="btn" type="submit">Find enquiries</button>
            </form>
            @if ($quotation)
                <form method="post" action="{{ route('integrations.microsoft.link', $message) }}">
                    @csrf
                    <input type="hidden" name="reference" value="{{ $quotation->reference }}">
                    <label>Insurer enquiry
                        <select name="underwriter_submission_id" required>
                            <option value="">Choose an enquiry</option>
                            @foreach ($enquiries as $enquiry)
                                <option value="{{ $enquiry->id }}">{{ $enquiry->organisation?->name ?: 'Insurer' }} · {{ $enquiry->status->label() }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Reason
                        <textarea name="reason" rows="3" maxlength="500" required placeholder="Test reply from my own address. The sender is not the insurer."></textarea>
                    </label>
                    <button class="btn btn-primary" type="submit">Link to quotation</button>
                </form>
            @elseif ($reference !== '')
                <p>No All Sport quotation was found for {{ $reference }}.</p>
            @endif
        </section>
    @endif
@endsection
