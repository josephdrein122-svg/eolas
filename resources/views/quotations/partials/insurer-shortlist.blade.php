@php
    $canMove = auth()->user()?->hasPermission('quotes.create') === true;
@endphp
<article class="quote-panel approach-panel" id="insurer-shortlist">
    <header class="panel-head">
        <div>
            <h2>Insurer approaches</h2>
            <p>Schemes you can contact for this risk. An appetite warning does not remove an insurer, and this is not an offer of cover. Prepared and sent emails are listed below.</p>
        </div>
    </header>
    @if ($shortlist['send'] === [] && $shortlist['unused'] === [])
        <p class="hint">No insurer appetite schemes are active for All Sport Private Car. Imported matrix entries stay inactive until a manager reviews them.</p>
    @else
        <nav class="approach-tabs" aria-label="Insurer shortlist">
            <button type="button" data-shortlist-tab="send" @class(['is-current' => $shortlist['tab'] === 'send'])>Send List</button>
            <button type="button" data-shortlist-tab="unused" @class(['is-current' => $shortlist['tab'] === 'unused'])>Not Used</button>
        </nav>
        @foreach (['send' => $shortlist['send'], 'unused' => $shortlist['unused']] as $tab => $rows)
        <div data-shortlist-panel="{{ $tab }}" @if ($shortlist['tab'] !== $tab) hidden @endif>
        @if ($rows === [])
            <p class="hint">{{ $tab === 'unused' ? 'No insurers have been removed from the send list.' : 'The send list is empty.' }}</p>
        @else
            <ul class="approach-list">
                @foreach ($rows as $row)
                    <li @class(['approach-row', 'has-draft' => $row['has_draft']])>
                        <div>
                            <strong>{{ $row['name'] }}</strong>
                            <div class="approach-meta">
                                <span @class(['appetite-status', 'is-clear' => $row['status'] === 'clear', 'is-check' => $row['status'] === 'not_checked'])>{{ $row['headline'] }}</span>
                                @if (($row['quote_emails'] ?? []) !== [])
                                    <span>Quote email: {{ implode(', ', $row['quote_emails']) }}</span>
                                @endif
                                @if ($row['email'] !== '')
                                    <span>{{ $row['email'] }}</span>
                                @elseif (($row['quote_emails'] ?? []) === [])
                                    <span>No quote email is configured</span>
                                @endif
                                <span>{{ $row['communication_status'] ?? ($row['has_draft'] ? 'Draft prepared' : 'No draft') }}</span>
                            </div>
                            @if ($row['has_draft'])
                                <p class="hint">Email draft retained for this insurer.</p>
                            @endif
                            @if ($tab === 'unused' && filled($row['reason']))
                                <p class="hint">Removed: {{ $row['reason'] }}</p>
                            @endif
                        </div>
                        <div class="approach-actions">
                            @if ($row['status'] === 'outside')
                                <details class="appetite-warning">
                                    <summary class="appetite-flag is-outside" aria-label="Outside stated appetite">!</summary>
                                    <ul>
                                        @foreach ($row['warnings'] as $warning)
                                            <li>{{ $warning }}</li>
                                        @endforeach
                                        @foreach ($row['unchecked'] as $warning)
                                            <li>Not checked: {{ $warning }}</li>
                                        @endforeach
                                    </ul>
                                </details>
                            @elseif ($row['status'] === 'refer' || $row['status'] === 'advisory')
                                <details class="appetite-warning">
                                    <summary class="appetite-flag is-refer" aria-label="{{ $row['headline'] }}">!</summary>
                                    <ul>
                                        @foreach ($row['warnings'] as $warning)
                                            <li>{{ $warning }}</li>
                                        @endforeach
                                    </ul>
                                </details>
                            @endif
                            @if ($canMove)
                                <button class="btn" type="button" data-open="insurer-draft-{{ $row['id'] }}" data-quote-emails="{{ implode(',', $row['quote_emails'] ?? []) }}">{{ $row['has_draft'] ? 'Edit email' : 'Prepare email' }}</button>
                            @else
                                <button class="btn" type="button" disabled data-quote-emails="{{ implode(',', $row['quote_emails'] ?? []) }}">Prepare email</button>
                            @endif
                            @if ($canMove && $tab === 'send')
                                <details class="approach-remove">
                                    <summary class="btn">Not using this insurer</summary>
                                    <form method="post" action="{{ route('quotations.shortlist.move', [$quotation, $row['id']]) }}">
                                        @csrf
                                        <input type="hidden" name="placement" value="not_used">
                                        <label class="field">Reason
                                            <input name="removal_reason" maxlength="500" aria-label="Reason for removing {{ $row['name'] }}">
                                        </label>
                                        <button class="btn" type="submit" aria-label="Remove {{ $row['name'] }} from the send list">Move to Not Used</button>
                                    </form>
                                </details>
                            @elseif ($canMove)
                                <form method="post" action="{{ route('quotations.shortlist.move', [$quotation, $row['id']]) }}">
                                    @csrf
                                    <input type="hidden" name="placement" value="send_list">
                                    <button class="btn" type="submit" aria-label="Restore {{ $row['name'] }} to the send list">Put back on the send list</button>
                                </form>
                            @endif
                        </div>
                        @include('quotations.partials.insurer-email-draft', ['row' => $row, 'quotation' => $quotation, 'canMove' => $canMove])
                    </li>
                @endforeach
            </ul>
        @endif
        </div>
        @endforeach
    @endif
</article>
