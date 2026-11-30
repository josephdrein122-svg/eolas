@php
    $selectedName = strtolower(trim((string) ($quoteSelection?->insurer_name ?? '')));
    $selectionSnapshot = is_array($quoteSelection?->snapshot ?? null) ? $quoteSelection->snapshot : [];
    $selectedOptionId = (string) ($quoteSelection?->insurer_quote_option_id ?? '');
    $selectedSubmissionId = (string) ($selectionSnapshot['submission_id'] ?? '');
    $briefRows = collect($sourcing['brief']['rows'] ?? [])->filter(function (array $row): bool {
        return ((int) ($row['quoted'] ?? 0) + (int) ($row['declined'] ?? 0)) > 0
            || ($row['indicative'] ?? null) !== null;
    })->take(4);
    $recommendations = collect($sourcing['brief']['recommendations'] ?? [])->filter(function (array $row): bool {
        return (int) ($row['quoted'] ?? 0) > 0
            || (int) ($row['declined'] ?? 0) > 0
            || ($row['indicative'] ?? null) !== null
            || (int) ($row['provisional_count'] ?? 0) > 0;
    })->take(4);
    $indicatives = $briefRows->pluck('indicative')->merge($recommendations->pluck('indicative'))->filter(fn (mixed $price): bool => is_numeric($price));
    $suggested = $indicatives->isNotEmpty() ? $indicatives->median() : null;
    $insight = function (array $row): string {
        if (is_numeric($row['indicative'] ?? null)) {
            return 'Indicative '.money((string) $row['indicative']).' from verified comparable cases.';
        }

        $quoted = (int) ($row['quoted'] ?? 0);
        $declined = (int) ($row['declined'] ?? 0);
        $note = $quoted.' quoted, '.$declined.' declined in stored records.';

        if (is_numeric($row['provisional_low'] ?? null) && is_numeric($row['provisional_high'] ?? null)) {
            $note .= ' Unverified range '.money((string) $row['provisional_low']).'–'.money((string) $row['provisional_high']).'.';
        }

        return $note.' Not enough matched cases for a price.';
    };
    $draftMail = $sourcing['submissions']->first(fn ($submission) => $submission->submitted_on === null && filled($submission->contact?->email));
@endphp

@if (($sourcingPart ?? 'all') !== 'enquiries')
@php
    $boardRegistration = trim((string) ($answers['vehicle']['registration'] ?? ($quotation->latestVersion?->proposal_data['motor_risk']['values']['registration'] ?? '')));
@endphp
<article class="quote-panel quote-board" id="insurer-quotations">
    <header class="quote-board-head">
        <div>
            <h2>Insurer quotations (Open GI &amp; Panel)</h2>
            <p>Available quotes for this {{ $quotation->product?->name ?? 'Private Car' }} risk @if ($boardRegistration !== '')({{ $boardRegistration }}) @endif.</p>
        </div>
        <div class="quote-board-tools">
            <label class="quote-board-sort">Sort
                <select data-quote-sort data-plain aria-label="Sort quotations">
                    <option value="premium">Lowest premium</option>
                    <option value="insurer">Insurer</option>
                    <option value="excess">Total excess</option>
                </select>
            </label>
            <a class="quote-board-refresh" href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => 'results']) }}">Refresh rate</a>
        </div>
    </header>
    @if (($sourcing['comparison'] ?? []) === [])
        <p class="hint">No prices are stored on this quotation yet.</p>
    @else
        <table class="sourcing-table quote-board-table">
            <thead>
                <tr><th>Source</th><th>Insurer &amp; scheme</th><th>Annual premium</th><th>Total excess</th><th>Status</th><th></th></tr>
            </thead>
            <tbody>
                @foreach ($sourcing['comparison'] as $row)
                    @php
                        $choice = is_array($row['select'] ?? null) ? $row['select'] : null;
                        $chosen = is_array($choice) && (
                            ($choice['kind'] === 'option' && $selectedOptionId !== '' && $selectedOptionId === $choice['id'])
                            || ($choice['kind'] === 'direct' && ($selectionSnapshot['source'] ?? '') === 'direct' && (
                                (filled($choice['response'] ?? null) && ($selectionSnapshot['response_id'] ?? '') === $choice['response'])
                                || (! filled($choice['response'] ?? null) && $selectedSubmissionId === $choice['id'])
                            ))
                        );
                        $highlighted = $chosen || ($selectedName !== '' && $selectedSubmissionId === '' && strtolower((string) $row['insurer']) === $selectedName && ($choice['kind'] ?? '') !== 'direct');
                    @endphp
                    <tr @class(['is-selected' => $highlighted]) @if ($loop->index >= 5) hidden @endif data-premium="{{ is_numeric($row['premium'] ?? null) ? $row['premium'] : '' }}" data-insurer="{{ $row['insurer'] }}" data-excess="{{ is_numeric($row['excess'] ?? null) ? $row['excess'] : '' }}">
                        <td><span class="quote-source">{{ $row['source'] }}</span></td>
                        <td>
                            <strong>{{ $row['insurer'] }}</strong>
                            @if (filled($row['scheme'] ?? null))
                                <small>{{ $row['scheme'] }}</small>
                            @endif
                        </td>
                        <td>
                            {{ $row['premium'] !== null ? money((string) $row['premium']) : '—' }}
                            @if (filled($row['adjustment_label'] ?? null))
                                <small class="price-original">Insurer price {{ money((string) $row['insurer_premium']) }}</small>
                                <small class="price-adjustment">{{ $row['adjustment_label'] }}</small>
                            @endif
                            @if (filled($row['price_note'] ?? null))<div class="muted">{{ $row['price_note'] }}</div>@endif
                        </td>
                        <td>{{ $row['excess'] !== null ? money((string) $row['excess']) : '—' }}</td>
                        <td><span @class(['status-pill', 'is-provider' => $row['status'] === 'Provider quoted', 'is-agent' => $row['status'] === 'Agent recorded', 'is-wait' => $row['status'] === 'Awaiting response', 'is-quoted' => $row['status'] === 'Quoted', 'is-declined' => $row['status'] === 'Declined'])>{{ $row['status'] }}</span></td>
                        <td>
                            @if ($chosen)
                                <span class="status-pill quote-status is-selected">Selected</span>
                            @elseif (is_array($choice) && auth()->user()?->hasPermission('quotes.create'))
                                <form method="post" action="{{ $choice['kind'] === 'direct' ? route('quotations.submissions.select', [$quotation, $choice['id']]) : route('quotations.select-quote', $quotation) }}">
                                    @csrf
                                    @if ($choice['kind'] === 'option')
                                        <input type="hidden" name="option" value="{{ $choice['id'] }}">
                                    @elseif (filled($choice['response'] ?? null))
                                        <input type="hidden" name="response" value="{{ $choice['response'] }}">
                                    @endif
                                    <button class="btn" type="submit">Use this quote</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if (count($sourcing['comparison']) > 5)
            <nav class="quote-board-pages" aria-label="Insurer quotation pages">
                <button type="button" data-quote-page="previous" disabled>Previous</button>
                <span data-quote-page-status>1 of {{ (int) ceil(count($sourcing['comparison']) / 5) }}</span>
                <button type="button" data-quote-page="next">Next</button>
            </nav>
        @endif
    @endif

    <div class="insight-strip">
        <span class="insight-mark" aria-hidden="true">✦</span>
        <div>
            <strong>Ask Eòlas</strong>
            <p>
                @if ($suggested !== null)
                    Suggested price {{ money((string) $suggested) }}. Historical observation, not a bound insurer quotation.
                @else
                    Historical market analysis available — view underwriter insights.
                @endif
            </p>
        </div>
        @if (request()->filled('analysis') || is_array($sourcing['brief']['rows'] ?? null))
            <button class="btn insight-details" type="button" data-insight-open>View insight</button>
        @else
            <a class="btn insight-details" href="{{ request()->fullUrlWithQuery(['analysis' => 'comparable']) }}">View insight</a>
        @endif
    </div>
</article>

@if (($quotation->brand?->code ?? '') === 'HBR')
<article class="quote-panel">
    <header class="panel-head">
        <div>
            <h2>External quotations — Aggregator</h2>
            <p>Agent recorded, not API-verified.</p>
        </div>
    </header>
    <div class="agg-cards">
        @foreach ($sourcing['external'] as $quote)
            @php
                $markParts = collect(preg_split('/\s+/', trim($quote->displayInsurer())) ?: [])->filter()->values();
                $markFirst = (string) ($markParts->first() ?? '');
                $mark = strlen($markFirst) <= 4 ? strtoupper($markFirst) : $markParts->take(2)->map(fn (string $part): string => strtoupper(substr($part, 0, 1)))->implode('');
            @endphp
            <section class="agg-card">
                <span class="insurer-mark" aria-hidden="true">{{ $mark !== '' ? $mark : 'AG' }}</span>
                <div>
                    <h3>{{ $quote->displayInsurer() }}</h3>
                    <p>Recorded quotation</p>
                </div>
                <dl>
                    <div><dt>Annual premium</dt><dd>{{ money((string) $quote->annual_premium) }}</dd></div>
                    <div><dt>Total excess</dt><dd>{{ $quote->total_excess !== null ? money((string) $quote->total_excess) : '—' }}</dd></div>
                    <div><dt>Quotation date</dt><dd>{{ $quote->quoted_on ? uk_date($quote->quoted_on) : '—' }}</dd></div>
                </dl>
                <details class="row-menu">
                    <summary aria-label="Quotation actions">···</summary>
                    <div>
                        <details>
                            <summary>View details</summary>
                            <p>Source {{ $quote->sourceLabel() }}. Cover {{ \App\Support\MotorCoverType::label($quote->cover_type) }}. Reference {{ $quote->quote_reference ?: 'not supplied' }}.</p>
                            <p>Compulsory {{ $quote->compulsory_excess !== null ? money((string) $quote->compulsory_excess) : '—' }}, voluntary {{ $quote->voluntary_excess !== null ? money((string) $quote->voluntary_excess) : '—' }}.</p>
                            @if ($quote->valid_until)
                                <p>Valid until {{ uk_date($quote->valid_until) }}.</p>
                            @endif
                            <p>{{ $quote->exclusions ?: 'No exclusions were recorded.' }}</p>
                            <p>{{ $quote->notes ?: 'No notes were recorded.' }}</p>
                            <p class="sourcing-note">Recorded by {{ $quote->recorder?->name ?: 'an agent' }}.</p>
                        </details>
                        @if (auth()->user()?->hasPermission('quotes.create'))
                            <details>
                                <summary>Edit quotation</summary>
                                <form method="post" action="{{ route('quotations.external-quotes.update', [$quotation, $quote]) }}">
                                    @csrf
                                    @method('PUT')
                                    @include('quotations.partials.external-quote-fields', ['quote' => $quote, 'slots' => []])
                                    <button class="btn btn-primary" type="submit">Save quotation</button>
                                </form>
                            </details>
                        @endif
                        <a href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => 'activity']) }}">View history</a>
                    </div>
                </details>
            </section>
        @endforeach
    </div>
    @if (auth()->user()?->hasPermission('quotes.create') && $sourcing['external']->count() < 3)
        <details class="add-disclosure">
            <summary>Add Aggregator Quote</summary>
            <form method="post" action="{{ route('quotations.external-quotes.store', $quotation) }}">
                @csrf
                @include('quotations.partials.external-quote-fields', [
                    'quote' => null,
                    'slots' => collect([1, 2, 3])->reject(fn (int $slot): bool => $sourcing['external']->contains(fn ($quote) => (int) $quote->slot === $slot))->values()->all(),
                ])
                <button class="btn btn-primary" type="submit">Save quotation</button>
            </form>
        </details>
    @endif
</article>
@endif
@endif
@if (($sourcingPart ?? 'all') !== 'market' && ($quotation->brand?->code ?? '') === 'HBR')
<article class="quote-panel sourcing-enquiries">
    @php
        $openDraftCount = collect($sourcing['submissions'] ?? [])->filter(function ($submission): bool {
            $address = (string) ($submission->recipient_email ?: $submission->contact?->email);

            return $submission->submitted_on === null && $address !== '';
        })->count();
    @endphp
    <header class="panel-head enquiry-head">
        <div>
            <h2>Direct underwriter enquiries</h2>
            <p>Emails prepared or sent for this quotation. Preparing an email does not send it.</p>
        </div>
        <div class="enquiry-actions">
        @if ($openDraftCount > 1)
            <button type="button" class="btn btn-secondary" data-open-all-drafts data-open-all-url="{{ route('quotations.submissions.open-drafts', $quotation) }}" title="Opens each draft in your email app, including any changes still in the draft text. Opening does not mark them as sent.">Open all emails</button>
        @endif
        @if (($sourcing['panel'] ?? false) === true && auth()->user()?->hasPermission('quotes.create'))
            @if (app(\App\Support\AllSportMarkets::class)->applies($quotation))
                <details class="add-disclosure send-underwriter">
                    <summary class="btn btn-primary">Send to Underwriter</summary>
                    <form method="post" action="{{ route('quotations.submissions.store', $quotation) }}" data-market-picker>
                        @csrf
                        <h3>Choose underwriters</h3>
                        <div class="market-picker">
                            <input type="search" data-market-search placeholder="Search underwriters" aria-label="Search underwriters" autocomplete="off">
                            <div class="market-menu" data-market-menu>
                                @foreach (config('underwriters.all_sport.markets', []) as $market)
                                    <label data-market-option data-search="{{ strtolower($market) }}">
                                        <input type="checkbox" name="markets[]" value="{{ $market }}" data-market-choice>
                                        <span>{{ $market }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                        @foreach (config('underwriters.all_sport.markets', []) as $market)
                            @php
                                $knownAddresses = array_values(array_unique(array_merge(
                                    $sourcing['quote_emails'][$market] ?? [],
                                    $sourcing['suggestions'][$market] ?? [],
                                )));
                            @endphp
                            <div class="market-recipient" data-market-row="{{ $market }}" hidden>
                                <strong>{{ $market }}</strong>
                                <label>Email address
                                    <input type="email" name="recipients[{{ $market }}]" value="{{ $knownAddresses[0] ?? '' }}" maxlength="180" placeholder="underwriter@example.com" autocomplete="off" disabled @if ($knownAddresses !== []) list="known-{{ \Illuminate\Support\Str::slug($market) }}" data-market-address="{{ $knownAddresses[0] }}" @endif>
                                </label>
                            </div>
                            @if ($knownAddresses !== [])
                                <datalist id="known-{{ \Illuminate\Support\Str::slug($market) }}">
                                    @foreach ($knownAddresses as $address)
                                        <option value="{{ $address }}"></option>
                                    @endforeach
                                </datalist>
                            @endif
                        @endforeach
                        <button class="btn btn-primary" type="submit">Prepare email</button>
                    </form>
                </details>
            @elseif ($draftMail)
                <a class="btn btn-primary" href="mailto:{{ rawurlencode((string) $draftMail->contact?->email) }}?subject={{ rawurlencode((string) $draftMail->subject) }}&body={{ rawurlencode((string) $draftMail->body) }}">Send to Insurers</a>
            @else
                <details class="add-disclosure">
                    <summary class="btn btn-primary">Send to Insurers</summary>
                    <form method="post" action="{{ route('quotations.submissions.store', $quotation) }}">
                        @csrf
                        <p class="hint">Choose who should receive the prepared email. Eòlas opens it in your mail client and does not send it.</p>
                        <div class="field">
                            <label for="underwriter-contact">Underwriter</label>
                            <select id="underwriter-contact" name="contact_ids[]" required>
                                <option value="">Choose a directory contact</option>
                                @foreach ($sourcing['contacts'] as $contact)
                                    <option value="{{ $contact->id }}">{{ $contact->organisation?->name }} — {{ $contact->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <button class="btn" type="submit">Add underwriters</button>
                    </form>
                </details>
            @endif
        @endif
        </div>
    </header>
    @if (($sourcing['panel'] ?? false) !== true)
        <p class="hint">Underwriter drafts are not used on this product journey.</p>
    @endif
    @if ($sourcing['submissions']->isNotEmpty())
        <div class="enquiry-list">
    @endif
    @forelse ($sourcing['submissions'] as $submission)
        @php
            $latestResponse = $submission->responses->last();
            $recipient = (string) ($submission->recipient_email ?: $submission->contact?->email);
            $mailto = $recipient !== '' ? 'mailto:'.rawurlencode($recipient).'?subject='.rawurlencode((string) $submission->subject).'&body='.rawurlencode((string) $submission->body) : '';
            $sentLabel = 'Draft';
            $stamp = $submission->updated_at?->timezone('Europe/London')->format('d/m/Y H:i');

            if ($submission->submitted_on) {
                $sentLabel = $submission->submitted_on->toDateString() === now('Europe/London')->toDateString()
                    ? 'Sent today'
                    : 'Sent '.uk_date($submission->submitted_on);
                $stamp = uk_date($submission->submitted_on);
            }

            $followLabel = '';

            if ($submission->follow_up_on) {
                $followLabel = $submission->follow_up_on->toDateString() === now('Europe/London')->addDay()->toDateString()
                    ? 'Follow-up tomorrow'
                    : 'Follow-up '.uk_date($submission->follow_up_on);
            }

            $incoming = $submission->mailboxMessages;
            $responseLabel = match ($submission->status->value) {
                'declined' => 'Declined',
                'information_requested' => 'Further information required',
                default => $submission->status->label(),
            };

            if ($latestResponse && $latestResponse->premium !== null && in_array($submission->status->value, ['quoted', 'accepted'], true)) {
                $responseLabel = 'Quoted — '.money((string) $latestResponse->premium);
                $responseLabel .= $latestResponse->total_excess !== null ? ' — Excess '.money((string) $latestResponse->total_excess) : '';
            }
        @endphp
        <details class="enquiry-row" id="enquiry-{{ $submission->id }}" open @if ($submission->submitted_on === null && $recipient !== '') data-enquiry-draft data-recipient="{{ $recipient }}" @endif>
            <summary>
                <span class="enquiry-name">{{ $submission->organisation?->name }}</span>
                <span class="enquiry-status">
                    <span @class(['status-pill', $submission->status->tone()])>{{ $responseLabel }}</span>
                    @if ($incoming->isNotEmpty())
                        <span class="status-pill is-review">{{ $incoming->count() }} incoming {{ \Illuminate\Support\Str::plural('email', $incoming->count()) }}</span>
                    @endif
                </span>
                <span class="enquiry-recipient">{{ $recipient !== '' ? $recipient : 'No recipient entered' }}</span>
                <span class="enquiry-end">
                    @if ($incoming->isNotEmpty() && auth()->user()?->hasPermission('integrations.manage') && $incoming->first())
                        <a class="btn enquiry-review" href="{{ route('integrations.microsoft.message', $incoming->first()) }}" onclick="event.stopPropagation()">Review response</a>
                    @endif
                    <span class="enquiry-when">{{ $stamp }}</span>
                </span>
            </summary>
            <div class="enquiry-body">
                @if ($incoming->isNotEmpty())
                    @if ($incoming->contains(fn ($mail): bool => ! $mail->senderIsVerified()))
                        <p class="reply-note">Sender not recognised — check the original email before accepting.</p>
                    @endif
                    @foreach ($incoming as $mail)
                        <p>
                            {{ $mail->from_address ?: 'No address' }}
                            · {{ $mail->received_at ? uk_datetime($mail->received_at) : 'Not recorded' }}
                            @if (auth()->user()?->hasPermission('integrations.manage'))
                                · <a href="{{ route('integrations.microsoft.message', $mail) }}">Review response</a>
                            @endif
                        </p>
                    @endforeach
                @endif
                @if ($submission->submitted_on === null)
                    <div class="enquiry-toolbar">
                        @if ($mailto !== '')
                            <a class="btn btn-primary" href="{{ $mailto }}"><x-icon name="mail" width="16" height="16" /> Open email draft</a>
                        @endif
                        <button type="button" class="btn" data-copy="{{ $submission->subject }}&#10;&#10;{{ $submission->body }}"><x-icon name="copy" width="16" height="16" /> Copy</button>
                        @if (auth()->user()?->hasPermission('quotes.create'))
                            <details class="enquiry-disclosure">
                                <summary class="btn"><x-icon name="pencil" width="16" height="16" /> Edit</summary>
                                <form method="post" action="{{ route('quotations.submissions.update', [$quotation, $submission]) }}">
                                    @csrf
                                    @method('PUT')
                                    <div class="field"><label>Subject</label><input name="subject" value="{{ $submission->subject }}" maxlength="180" required></div>
                                    <div class="field"><label>Email</label><textarea name="body" rows="8" required>{{ $submission->body }}</textarea></div>
                                    <button class="btn" type="submit">Save draft</button>
                                </form>
                            </details>
                        @endif
                        <details class="enquiry-disclosure">
                            <summary class="btn"><x-icon name="eye" width="16" height="16" /> Preview</summary>
                            <div>
                                <p><strong>{{ $submission->subject }}</strong></p>
                                <pre class="evidence">{{ $submission->body }}</pre>
                            </div>
                        </details>
                        @if (auth()->user()?->hasPermission('quotes.create'))
                            <form method="post" action="{{ route('quotations.submissions.sent', [$quotation, $submission]) }}">
                                @csrf
                                <input type="hidden" name="submitted_on" value="{{ now('Europe/London')->toDateString() }}">
                                <button class="btn" type="submit"><x-icon name="send" width="16" height="16" /> Mark sent</button>
                            </form>
                        @endif
                    </div>
                    <p class="hint">Opening the email does not mark it as sent.</p>
                @elseif (auth()->user()?->hasPermission('quotes.create') && $submission->responses->isEmpty() && $submission->status->value !== 'closed_without_response')
                    <form method="post" action="{{ route('quotations.submissions.responses', [$quotation, $submission]) }}" data-response-form>
                        @csrf
                        <h3>Record response</h3>
                        <div data-response-panel>
                            <div class="field">
                                <label>Response</label>
                                <select name="status" data-response-status required>
                                    <option value="declined">Declined</option>
                                    <option value="quoted">Quoted</option>
                                    <option value="referred">Referred</option>
                                    <option value="information_requested">More information requested</option>
                                </select>
                            </div>
                            <div data-response-priced data-aggregator-form hidden>
                                <div class="agg-grid">
                                    <div class="field"><label>Annual premium</label><input name="premium" inputmode="decimal" data-response-premium></div>
                                    <div class="field">
                                        <label>Cover type</label>
                                        <select name="cover_type">
                                            <option value="">Choose cover type</option>
                                            @foreach (\App\Support\MotorCoverType::options() as $value => $label)
                                                <option value="{{ $value }}">{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="field"><label>Compulsory excess</label><input name="compulsory_excess" inputmode="decimal" data-excess="compulsory"></div>
                                    <div class="field"><label>Voluntary excess</label><input name="voluntary_excess" inputmode="decimal" data-excess="voluntary"></div>
                                    <div class="field"><label>Total excess</label><input name="total_excess" data-excess="total" readonly tabindex="-1"></div>
                                    <div class="field"><label>Reference</label><input name="underwriter_reference" maxlength="80"></div>
                                    <div class="field"><label>Exclusions / conditions</label><textarea name="exclusions" rows="2"></textarea></div>
                                    <div class="field"><label>Notes</label><textarea name="notes" rows="2"></textarea></div>
                                </div>
                            </div>
                            <input type="hidden" name="insurer_name" value="{{ $submission->organisation?->name }}">
                            <button class="btn btn-primary" type="submit">Save response</button>
                        </div>
                    </form>
                @elseif ($latestResponse)
                    @php
                        $editing = old('editing') === $latestResponse->id;
                        $canCorrect = auth()->user()?->hasPermission('quotes.create') === true && in_array($latestResponse->status->value, ['quoted', 'accepted'], true);
                    @endphp
                    <div class="price-line">
                        <p>Latest price {{ $latestResponse->premium !== null ? money((string) $latestResponse->premium) : 'No price recorded' }}. Excess {{ $latestResponse->total_excess !== null ? money((string) $latestResponse->total_excess) : '—' }}.</p>
                        @if ($canCorrect)
                            <button class="icon-button" type="button" data-edit-price aria-controls="price-editor-{{ $latestResponse->id }}" aria-label="Edit recorded price">
                                <x-icon name="pencil" width="16" height="16" />
                            </button>
                        @endif
                    </div>
                    @if ($canCorrect)
                        <form id="price-editor-{{ $latestResponse->id }}" class="price-editor" method="post" action="{{ route('quotations.submissions.responses.update', [$quotation, $submission, $latestResponse]) }}" @unless ($editing) hidden @endunless>
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="editing" value="{{ $latestResponse->id }}">
                            <div class="agg-grid">
                                <div class="field">
                                    <label>Annual premium</label>
                                    <input name="premium" inputmode="decimal" value="{{ $editing ? old('premium') : $latestResponse->premium }}" required>
                                </div>
                                <div class="field">
                                    <label>Cover type</label>
                                    <select name="cover_type">
                                        <option value="">Choose cover type</option>
                                        @foreach (\App\Support\MotorCoverType::options() as $value => $label)
                                            <option value="{{ $value }}" @selected(\App\Support\MotorCoverType::normalise($editing ? old('cover_type') : $latestResponse->cover_type) === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field">
                                    <label>Compulsory excess</label>
                                    <input name="compulsory_excess" inputmode="decimal" value="{{ $editing ? old('compulsory_excess') : $latestResponse->compulsory_excess }}">
                                </div>
                                <div class="field">
                                    <label>Voluntary excess</label>
                                    <input name="voluntary_excess" inputmode="decimal" value="{{ $editing ? old('voluntary_excess') : $latestResponse->voluntary_excess }}">
                                </div>
                                <div class="field">
                                    <label>Total excess</label>
                                    <input name="total_excess" inputmode="decimal" value="{{ $editing ? old('total_excess') : $latestResponse->total_excess }}">
                                </div>
                            </div>
                            <button class="btn btn-primary" type="submit">Save price</button>
                        </form>
                    @endif
                @endif
                @if ($submission->documents->isNotEmpty())
                    <ul class="enquiry-files">
                        @foreach ($submission->documents as $document)
                            <li><a href="{{ route('quotations.submissions.documents.show', [$quotation, $submission, $document]) }}">{{ $document->original_name }}</a></li>
                        @endforeach
                    </ul>
                @endif
                @if (auth()->user()?->hasPermission('quotes.create'))
                    <form class="enquiry-upload" method="post" action="{{ route('quotations.submissions.documents.store', [$quotation, $submission]) }}" enctype="multipart/form-data">
                        @csrf
                        <label class="file-picker">
                            <x-icon name="paperclip" width="16" height="16" />
                            <span>
                                <strong data-file-name>Choose file</strong>
                                <small>PDF, email, image, or text document</small>
                            </span>
                            <input type="file" name="document" accept=".pdf,.eml,.png,.jpg,.jpeg,.webp,.txt,.doc,.docx" required data-file-label>
                        </label>
                        <button class="btn" type="submit">Upload</button>
                    </form>
                @endif
                @if ($submission->task && $submission->task->completed_at === null)
                    <p class="enquiry-follow">
                        <strong>{{ $followLabel !== '' ? str_replace('Follow-up', 'Follow-up due', $followLabel) : 'Follow-up due' }}</strong>
                        <a href="{{ route('tasks.show', $submission->task) }}">Open task</a>
                    </p>
                @endif
            </div>
        </details>
    @empty
        @php
            $preparedSchemes = collect(array_merge(
                is_array($shortlist['send'] ?? null) ? $shortlist['send'] : [],
                is_array($shortlist['unused'] ?? null) ? $shortlist['unused'] : [],
            ))->filter(fn (array $row): bool => ($row['has_draft'] ?? false) === true);
        @endphp
        @if ($preparedSchemes->isNotEmpty())
            <ul class="approach-list">
                @foreach ($preparedSchemes as $row)
                    <li class="approach-row has-draft">
                        <div>
                            <strong>{{ $row['name'] }}</strong>
                            <div class="approach-meta">
                                <span>{{ $row['to'] !== '' ? $row['to'] : 'No recipient entered' }}</span>
                                <span>{{ $row['communication_status'] ?? 'Draft prepared' }}</span>
                            </div>
                        </div>
                        <div class="approach-actions">
                            <button class="btn" type="button" data-open="insurer-draft-{{ $row['id'] }}">Edit email</button>
                        </div>
                    </li>
                @endforeach
            </ul>
        @elseif ($sourcing['tasks']->isEmpty())
            <p class="hint">No email has been prepared for this quotation yet.</p>
        @endif
    @endforelse
    @if ($sourcing['submissions']->isNotEmpty())
        </div>
    @endif
</article>
@endif
