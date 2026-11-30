@extends('layouts.app')
@section('content')
    @php
        $outcomeLabel = ['outside_appetite' => 'Outside appetite', 'refer' => 'Refer', 'advisory' => 'Advisory'];
        $operatorLabel = ['minimum' => 'Minimum', 'maximum' => 'Maximum', 'not_accepted' => 'Not accepted', 'excluded_prefix' => 'Excluded postcode prefix', 'excluded_value' => 'Excluded value', 'required_above' => 'Required above', 'minimum_months' => 'Minimum months'];
        $items = is_array($entry->details[$section] ?? null) ? $entry->details[$section] : [];
        $initials = collect(preg_split('/\s+/', $entry->displayName()) ?: [])->filter()->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
        $appetiteGroups = [
            'Occupations' => ['occupation'],
            'Vehicles' => ['vehicle_value'],
            'Geographical restrictions' => ['geography'],
            'Underwriting requirements' => ['age', 'licence', 'mileage', 'residency', 'tracker', 'experience'],
        ];
        $noteGroup = function (string $label) use ($appetiteGroups): string {
            $text = strtolower($label);
            if (str_contains($text, 'occupation') || str_contains($text, 'sport') || str_contains($text, 'profession')) {
                return 'Occupations';
            }
            if (str_contains($text, 'vehicle')) {
                return 'Vehicles';
            }
            if (str_contains($text, 'geograph') || str_contains($text, 'postcode') || str_contains($text, 'area')) {
                return 'Geographical restrictions';
            }

            return 'Underwriting requirements';
        };
    @endphp
    <div class="uw">
        <p class="crumbs">
            <a href="{{ route('underwriters.index') }}">Insurers &amp; Underwriters</a>
            <span aria-hidden="true">/</span>
            <a href="{{ route('underwriters.matrix.index') }}">Insurer matrix</a>
            <span aria-hidden="true">/</span>
            <span>{{ $entry->displayName() }}</span>
        </p>
        <header class="customer-hero">
            <div class="customer-identity">
                <div class="customer-who">
                    <span class="customer-avatar">{{ $initials }}</span>
                    <div>
                        <h1>{{ $entry->displayName() }} <x-info-tip>Scheme details for this insurer. Saving does not send a quotation.</x-info-tip></h1>
                        <p class="customer-meta">
                            <span>{{ $entry->product_code === 'private_car' ? 'Private Car' : $entry->product_code }}</span>
                            <span>{{ $currentBrand->name }}</span>
                            <span @class(['status-pill', 'is-active' => $entry->status->value === 'active', 'is-muted' => $entry->status->value !== 'active'])>{{ $entry->status->label() }}</span>
                            <span @class(['status-pill', 'is-active' => $entry->review_status === 'approved', 'is-review' => $entry->review_status !== 'approved'])>{{ $entry->review_status === 'approved' ? 'Approved' : 'Needs review' }}</span>
                        </p>
                        <p class="hint">Last updated {{ uk_datetime($entry->updated_at) }}@if ($entry->updatedBy) by {{ $entry->updatedBy->name }}@endif. These records apply to {{ $currentBrand->name }} only. Approving the review leaves the scheme inactive until you activate it.</p>
                    </div>
                </div>
                <div class="uw-actions">
                    @if ($canManage)
                        <form method="post" action="{{ route('underwriters.matrix.status', $entry) }}">
                            @csrf
                            <input type="hidden" name="status" value="{{ $entry->status->value === 'active' ? 'inactive' : 'active' }}">
                            <button class="btn btn-navy" type="submit">{{ $entry->status->value === 'active' ? 'Deactivate scheme' : 'Activate scheme' }}</button>
                        </form>
                    @endif
                    <a class="uw-outline" href="{{ route('underwriters.matrix.index') }}">Back to matrix</a>
                </div>
            </div>
        </header>
        @if (session('status'))
            <div class="banner" role="status">{{ session('status') }}</div>
        @endif
        <nav class="customer-tabs" aria-label="Scheme sections">
            @foreach ($sections as $key => $label)
                <a @class(['is-current' => $section === $key]) href="{{ route('underwriters.matrix.show', ['entry' => $entry, 'section' => $key]) }}">{{ $label }}</a>
            @endforeach
        </nav>

        @if ($section === 'overview')
            <div class="uw-split">
                <section class="file-card">
                    <header>
                        <h2>Scheme overview</h2>
                    </header>
                    <p class="hint">Scheme status and review are separate. Setting the review to Approved does not make the scheme active.</p>
                    @if ($canManage)
                        <form method="post" action="{{ route('underwriters.matrix.update', $entry) }}">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="section" value="overview">
                            <div class="uw-fields">
                                <div class="field"><label for="name">Name</label><input id="name" name="name" value="{{ old('name', $entry->name) }}" required maxlength="160"></div>
                                <div class="field"><label for="insurer_label">Insurer label</label><input id="insurer_label" name="insurer_label" value="{{ old('insurer_label', $entry->insurer_label) }}" maxlength="160"></div>
                                <div class="field"><label for="insurer_id">Existing insurer record</label>
                                    <select id="insurer_id" name="insurer_id">
                                        <option value="">No linked insurer record</option>
                                        @foreach ($insurerOptions as $option)
                                            <option value="{{ $option['value'] }}" @selected((string) old('insurer_id', $entry->insurer_id) === (string) $option['value'])>{{ $option['label'] }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field"><label for="scheme_label">Scheme</label><input id="scheme_label" name="scheme_label" value="{{ old('scheme_label', $entry->scheme_label) }}" maxlength="160"></div>
                                <div class="field"><label for="email_code">Email code</label><input id="email_code" name="email_code" value="{{ old('email_code', $entry->email_code) }}" maxlength="3" pattern="[A-Za-z]{3}" placeholder="ERS"></div>
                                <div class="field is-wide"><label for="setup_instruction">Setup instruction</label><input id="setup_instruction" name="setup_instruction" value="{{ old('setup_instruction', $entry->setup_instruction) }}" maxlength="80"></div>
                                <div class="field"><label for="processing">EDI or manual</label><input id="processing" name="processing" value="{{ old('processing', $entry->processing) }}" maxlength="80"></div>
                                <div class="field"><label for="review_status">Review</label>
                                    <select id="review_status" name="review_status">
                                        <option value="pending_review" @selected(old('review_status', $entry->review_status) === 'pending_review')>Needs review</option>
                                        <option value="approved" @selected(old('review_status', $entry->review_status) === 'approved')>Approved</option>
                                    </select>
                                </div>
                                <div class="field"><label for="scheme_status">Scheme status</label>
                                    <select id="scheme_status" name="status">
                                        <option value="inactive" @selected(old('status', $entry->status->value) === 'inactive')>Inactive</option>
                                        <option value="active" @selected(old('status', $entry->status->value) === 'active')>Active</option>
                                    </select>
                                </div>
                                <div class="field"><label for="commission">Commission</label><input id="commission" name="commission" value="{{ old('commission', $entry->commission) }}" maxlength="80"></div>
                                <div class="field is-wide"><label for="benefits">Benefits</label><textarea id="benefits" name="benefits" rows="3">{{ old('benefits', $entry->benefits) }}</textarea></div>
                                <div class="field is-wide"><label for="override_notes">Override</label><textarea id="override_notes" name="override_notes" rows="3">{{ old('override_notes', $entry->override_notes) }}</textarea></div>
                            </div>
                            @if ($errors->any())
                                <div class="banner">{{ $errors->first() }}</div>
                            @endif
                            <button class="btn btn-navy" type="submit">Save overview</button>
                        </form>
                    @else
                        <dl class="detail-rows">
                            <div><dt>Insurer</dt><dd>{{ $entry->insurer_label ?: 'Not recorded' }}</dd></div>
                            <div><dt>Scheme</dt><dd>{{ $entry->scheme_label ?: 'Not recorded separately' }}</dd></div>
                            <div><dt>Email code</dt><dd>{{ $entry->email_code ?: 'Not recorded' }}</dd></div>
                            <div><dt>Setup</dt><dd>{{ $entry->setup_instruction ?: 'Not recorded' }}</dd></div>
                            <div><dt>Processing</dt><dd>{{ $entry->processing ?: 'Not recorded' }}</dd></div>
                            <div><dt>Benefits</dt><dd>{{ $entry->benefits ?: 'Not recorded' }}</dd></div>
                        </dl>
                    @endif
                    @if ($entry->insurer)
                        <p>Linked insurer record: {{ $entry->insurer->name }}.</p>
                    @endif
                </section>
                <aside class="file-card">
                    <header><h2>Change history</h2></header>
                    @include('underwriters.matrix.partials.history', ['entry' => $entry])
                </aside>
            </div>
        @elseif ($section === 'appetite')
            <div class="uw-stack">
                <p class="hint">Approved rules are the only automatic warnings. Original notes stay recorded until a manager reviews them.</p>
                @foreach ($appetiteGroups as $group => $categoriesInGroup)
                    @php
                        $groupRules = $entry->rules->whereIn('category', $categoriesInGroup);
                        if ($group === 'Underwriting requirements') {
                            $known = collect($appetiteGroups)->flatten()->all();
                            $groupRules = $groupRules->merge($entry->rules->whereNotIn('category', $known));
                        }
                        $groupNotes = collect($items)->filter(fn ($item) => $noteGroup((string) ($item['label'] ?? '')) === $group);
                    @endphp
                    <section class="file-card">
                        <h2>{{ $group }}</h2>
                        @forelse ($groupRules as $rule)
                            <article class="uw-rule">
                                <p><strong>{{ $categories[$rule->category]['label'] ?? $rule->category }}</strong> · {{ $operatorLabel[$rule->operator] ?? $rule->operator }} · {{ $rule->value }} · {{ $outcomeLabel[$rule->outcome] ?? $rule->outcome }}</p>
                                <p>{{ $rule->explanation }}</p>
                                <p>Source: {{ $rule->source_text ?: 'Added in Eòlas' }}. {{ $rule->review_status === 'approved' ? 'Approved' : 'Needs review' }}. {{ $rule->status->label() }}.@if ($rule->effective_on) Effective {{ uk_date($rule->effective_on) }}.@endif</p>
                                @if ($canManage)
                                    <details>
                                        <summary>Edit rule</summary>
                                        <form method="post" action="{{ route('underwriters.matrix.rules.update', [$entry, $rule]) }}">
                                            @csrf
                                            @method('PUT')
                                            <div class="uw-fields">
                                                <div class="field"><label>Category</label>
                                                    <select name="category" required>
                                                        @foreach ($categories as $value => $category)
                                                            <option value="{{ $value }}" @selected($rule->category === $value)>{{ $category['label'] }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <div class="field"><label>Condition</label>
                                                    <select name="operator" required>
                                                        @foreach ($categories[$rule->category]['operators'] ?? [$rule->operator] as $operator)
                                                            <option value="{{ $operator }}" @selected($rule->operator === $operator)>{{ $operatorLabel[$operator] ?? $operator }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <div class="field"><label>Value</label><input name="value" value="{{ $rule->value }}" required maxlength="80"></div>
                                                <div class="field"><label>Outcome</label>
                                                    <select name="outcome" required>
                                                        @foreach ($outcomeLabel as $value => $label)
                                                            <option value="{{ $value }}" @selected($rule->outcome === $value)>{{ $label }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <div class="field"><label>Effective date</label><input type="date" name="effective_on" value="{{ $rule->effective_on?->toDateString() }}"></div>
                                            </div>
                                            <input type="hidden" name="applies_field" value="{{ $rule->applies_when['field'] ?? '' }}">
                                            <input type="hidden" name="applies_value" value="{{ $rule->applies_when['value'] ?? '' }}">
                                            <div class="field"><label>Agent explanation</label><textarea name="explanation" rows="2" required maxlength="500">{{ $rule->explanation }}</textarea></div>
                                            <div class="field"><label>Source note</label><textarea name="source_text" rows="2" maxlength="2000">{{ $rule->source_text }}</textarea></div>
                                            <button class="btn" type="submit">Save rule</button>
                                        </form>
                                    </details>
                                    @if ($rule->review_status !== 'approved' || $rule->status->value !== 'active')
                                        <form method="post" action="{{ route('underwriters.matrix.rules.approve', [$entry, $rule]) }}">
                                            @csrf
                                            <button class="btn btn-navy" type="submit">Approve rule</button>
                                        </form>
                                    @endif
                                    @if ($rule->status->value === 'active')
                                        <form method="post" action="{{ route('underwriters.matrix.rules.deactivate', [$entry, $rule]) }}">
                                            @csrf
                                            <button class="btn" type="submit">Deactivate rule</button>
                                        </form>
                                    @endif
                                @endif
                            </article>
                        @empty
                            @if ($groupNotes->isEmpty())
                                <p>Not recorded</p>
                            @endif
                        @endforelse
                        @foreach ($groupNotes as $item)
                            <p><strong>{{ $item['label'] }}</strong> {{ $item['value'] }}</p>
                        @endforeach
                    </section>
                @endforeach
                <section class="file-card">
                    <h2>Appetite confirmation</h2>
                    <dl class="detail-rows">
                        <div><dt>Review</dt><dd>{{ $entry->review_status === 'approved' ? 'Approved' : 'Needs review' }}</dd></div>
                        <div><dt>Last updated</dt><dd>{{ uk_datetime($entry->updated_at) }}</dd></div>
                        <div><dt>Updated by</dt><dd>{{ $entry->updatedBy?->name ?: 'Not recorded' }}</dd></div>
                        <div><dt>Source</dt><dd>{{ $entry->rules->first()?->source_text ?: 'Not recorded' }}</dd></div>
                    </dl>
                </section>
                @if ($canManage)
                    <section class="file-card">
                        <h2>Add a rule</h2>
                        <form method="post" action="{{ route('underwriters.matrix.rules.store', $entry) }}">
                            @csrf
                            <div class="uw-fields">
                                <div class="field"><label for="category">Category</label>
                                    <select id="category" name="category" required>
                                        @foreach ($categories as $value => $category)
                                            <option value="{{ $value }}">{{ $category['label'] }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field"><label for="operator">Condition</label>
                                    <select id="operator" name="operator" required>
                                        @foreach ($operatorLabel as $value => $label)
                                            <option value="{{ $value }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field"><label for="value">Value</label><input id="value" name="value" required maxlength="80"></div>
                                <div class="field"><label for="outcome">Outcome</label>
                                    <select id="outcome" name="outcome" required>
                                        @foreach ($outcomeLabel as $value => $label)
                                            <option value="{{ $value }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field"><label for="effective_on">Effective date</label><input id="effective_on" type="date" name="effective_on"></div>
                                <div class="field"><label for="applies_field">Only when</label>
                                    <select id="applies_field" name="applies_field">
                                        <option value="">Always</option>
                                        <option value="sporting_profession">Sporting profession</option>
                                    </select>
                                </div>
                                <div class="field"><label for="applies_value">Matches</label><input id="applies_value" name="applies_value" maxlength="120"></div>
                            </div>
                            <div class="field"><label for="explanation">Agent explanation</label><textarea id="explanation" name="explanation" rows="2" required maxlength="500"></textarea></div>
                            <div class="field"><label for="source_text">Source note</label><textarea id="source_text" name="source_text" rows="2" maxlength="2000"></textarea></div>
                            <button class="btn btn-navy" type="submit">Add rule</button>
                        </form>
                        <form method="post" action="{{ route('underwriters.matrix.update', $entry) }}">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="section" value="appetite">
                            <h3>Original notes</h3>
                            @foreach ($items as $index => $item)
                                <div class="field"><label>Note</label><input name="items[{{ $index }}][label]" value="{{ $item['label'] }}" required maxlength="160"></div>
                                <div class="field"><textarea name="items[{{ $index }}][value]" rows="3">{{ $item['value'] }}</textarea></div>
                            @endforeach
                            <div class="field"><label>New note label</label><input name="items[{{ count($items) }}][label]" maxlength="160"></div>
                            <div class="field"><textarea name="items[{{ count($items) }}][value]" rows="2"></textarea></div>
                            <button class="btn" type="submit">Save notes</button>
                        </form>
                    </section>
                @endif
            </div>
        @elseif ($section === 'contacts')
            <section class="file-card">
                <header>
                    <h2>Contacts</h2>
                    @if ($canManage)
                        <button class="btn btn-navy" type="button" data-open="add-quote-email">Add quote email</button>
                    @endif
                </header>
                @if ($canManage)
                    <form method="post" action="{{ route('underwriters.matrix.update', $entry) }}">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="section" value="contacts">
                        <div class="uw-fields">
                            <div class="field"><label for="contact_numbers">Contact numbers</label><textarea id="contact_numbers" name="contact_numbers" rows="3">{{ $entry->contact_numbers }}</textarea></div>
                            <div class="field"><label for="contact_emails">Quote and underwriting emails</label><textarea id="contact_emails" name="contact_emails" rows="3">{{ $entry->contact_emails }}</textarea></div>
                        </div>
                        <label class="check-row"><input type="checkbox" name="contacts_restricted" value="1" @checked($entry->contacts_restricted)> Hide contact numbers from agents</label>
                        <button class="btn btn-navy" type="submit">Save contacts</button>
                    </form>
                @else
                    <p>Emails: {{ $entry->contact_emails ?: 'Not recorded' }}</p>
                    @if ($entry->contacts_restricted)
                        <p>Contact numbers are restricted because the workbook mixed them with override or agency details.</p>
                    @else
                        <p>Numbers: {{ $entry->contact_numbers ?: 'Not recorded' }}</p>
                    @endif
                @endif
                @foreach ($items as $item)
                    @if (! in_array($item['label'], ['Contact numbers', 'Contact emails'], true))
                        <p><strong>{{ $item['label'] }}</strong> {{ $item['value'] }}</p>
                    @endif
                @endforeach
                <div class="uw-scroll">
                    <table class="uw-table">
                        <thead>
                            <tr><th>Contact</th><th>Role</th><th>Email</th><th>Status</th><th>Last confirmed</th>@if ($canManage)<th></th>@endif</tr>
                        </thead>
                        <tbody>
                            @forelse ($quoteRecipients as $recipient)
                                <tr>
                                    <td>{{ $recipient->name ?: 'Not recorded' }}</td>
                                    <td>Quote email</td>
                                    <td>{{ $recipient->email }}</td>
                                    <td>
                                        <span @class(['status-pill', 'is-active' => $recipient->status->value === 'active', 'is-muted' => $recipient->status->value !== 'active'])>{{ $recipient->status->label() }}</span>
                                        @if ($canManage && $recipient->status->value !== 'active')
                                            <p>This quote email is inactive and is hidden from the send list.</p>
                                        @endif
                                    </td>
                                    <td>{{ $recipient->updated_at ? uk_datetime($recipient->updated_at) : 'Not confirmed' }}</td>
                                    @if ($canManage)
                                        <td><button class="btn" type="button" data-open="recipient-{{ $recipient->id }}">Edit</button></td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="{{ $canManage ? 6 : 5 }}">No quote email is configured.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="hint">These addresses are for {{ $currentBrand->name }} and this scheme. A recorded address is not confirmation that it may be used for submission.</p>
            </section>
            @if ($canManage)
                <div class="drawer" id="add-quote-email">
                    <div class="drawer-backdrop" data-close></div>
                    <form class="drawer-card is-wide" method="post" action="{{ route('underwriters.matrix.quote-emails.store', $entry) }}">
                        @csrf
                        <header class="drawer-head"><h2>Add quote email</h2><button class="btn" type="button" data-close>Close</button></header>
                        <div class="drawer-body">
                            <div class="uw-fields">
                                <div class="field"><label for="recipient_name">Underwriter name</label><input id="recipient_name" name="name" maxlength="120" value="{{ old('name') }}"></div>
                                <div class="field"><label for="recipient_email">Quote email</label><input id="recipient_email" name="email" type="email" required maxlength="180" value="{{ old('email') }}"></div>
                            </div>
                        </div>
                        <footer class="drawer-foot">
                            <button class="btn" type="button" data-close>Cancel</button>
                            <button class="btn btn-navy" type="submit">Add quote email</button>
                        </footer>
                    </form>
                </div>
                @foreach ($quoteRecipients as $recipient)
                    <div class="drawer" id="recipient-{{ $recipient->id }}">
                        <div class="drawer-backdrop" data-close></div>
                        <div class="drawer-card is-wide">
                            <header class="drawer-head"><h2>Edit quote email</h2><button class="btn" type="button" data-close>Close</button></header>
                            <div class="drawer-body">
                                <form method="post" action="{{ route('underwriters.matrix.quote-emails.update', [$entry, $recipient]) }}">
                                    @csrf
                                    @method('PUT')
                                    <div class="uw-fields">
                                        <div class="field"><label for="recipient_name_{{ $recipient->id }}">Underwriter name</label><input id="recipient_name_{{ $recipient->id }}" name="name" maxlength="120" value="{{ $recipient->name }}"></div>
                                        <div class="field"><label for="recipient_email_{{ $recipient->id }}">Quote email</label><input id="recipient_email_{{ $recipient->id }}" name="email" type="email" required maxlength="180" value="{{ $recipient->email }}"></div>
                                    </div>
                                    <button class="btn" type="submit">Save quote email</button>
                                </form>
                                <form method="post" action="{{ route('underwriters.matrix.quote-emails.status', [$entry, $recipient]) }}">
                                    @csrf
                                    <input type="hidden" name="status" value="{{ $recipient->status->value === 'active' ? 'inactive' : 'active' }}">
                                    <button class="btn" type="submit">{{ $recipient->status->value === 'active' ? 'Deactivate quote email' : 'Activate quote email' }}</button>
                                </form>
                                <form method="post" action="{{ route('underwriters.matrix.quote-emails.destroy', [$entry, $recipient]) }}" onsubmit="return confirm('Remove this quote email address?')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn" type="submit">Remove quote email</button>
                                </form>
                            </div>
                        </div>
                    </div>
                @endforeach
            @endif
        @elseif ($section === 'documents')
            <section class="file-card">
                <header><h2>Documents</h2></header>
                <p class="hint">Files stay in private storage. Deactivating a document removes it from the choices for a new pack and leaves the file, and any copy already stored on a quotation, in place.</p>
                <div class="uw-scroll">
                    <table class="uw-table">
                        <thead>
                            <tr>
                                <th>Document</th>
                                <th>Type</th>
                                <th>Uploaded</th>
                                <th>Status</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($schemeDocuments as $document)
                                <tr>
                                    <td>
                                        <strong>{{ $document->name }}</strong>
                                        <p class="uw-sub">{{ $document->original_name }}@if ($document->version) · {{ $document->version }}@endif @if ($document->product_code) · {{ $document->product_code }}@endif @if ($document->effective_on) · effective {{ uk_date($document->effective_on) }}@endif</p>
                                    </td>
                                    <td>{{ $document->categoryLabel() }}</td>
                                    <td>{{ uk_datetime($document->created_at) }}@if ($document->uploader) by {{ $document->uploader->name }}@endif</td>
                                    <td><span @class(['status-pill', 'is-active' => $document->status->value === 'active', 'is-muted' => $document->status->value !== 'active'])>{{ $document->status->label() }}</span></td>
                                    <td class="row-actions">
                                        <a href="{{ route('underwriters.matrix.documents.download', [$entry, $document]) }}">Download {{ $document->name }}</a>
                                        @if ($canManage)
                                            <button class="btn" type="button" data-open="document-{{ $document->id }}">Edit</button>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5">No insurer documents have been uploaded.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($canManage)
                    <h3>Upload document</h3>
                    <form method="post" action="{{ route('underwriters.matrix.documents.store', $entry) }}" enctype="multipart/form-data">
                        @csrf
                        <div class="uw-fields">
                            <div class="field"><label for="document_name">Document name</label><input id="document_name" name="name" required maxlength="180" value="{{ old('scheme_document_id') ? '' : old('name') }}"></div>
                            <div class="field">
                                <label for="document_category">Category</label>
                                <select id="document_category" name="category" required>
                                    @foreach ($documentCategories as $value => $label)
                                        <option value="{{ $value }}" @selected(! old('scheme_document_id') && old('category') === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field"><label for="document_product">Product</label><input id="document_product" name="product_code" maxlength="40" value="{{ old('scheme_document_id') ? $entry->product_code : old('product_code', $entry->product_code) }}"></div>
                            <div class="field"><label for="document_version">Version</label><input id="document_version" name="version" maxlength="40" value="{{ old('scheme_document_id') ? '' : old('version') }}"></div>
                            <div class="field"><label for="document_effective">Effective date</label><input id="document_effective" name="effective_on" type="date" value="{{ old('scheme_document_id') ? '' : old('effective_on') }}"></div>
                            <div class="field"><label for="document_file">File</label><input id="document_file" name="file" type="file" required></div>
                        </div>
                        <button class="btn btn-navy" type="submit">Upload document</button>
                    </form>
                @endif
                @if ($canChoose)
                    @php
                        $choices = $schemeDocuments->filter(fn ($document) => $document->status->value === 'active' && ($document->product_code === null || $document->product_code === $entry->product_code));
                    @endphp
                    @if ($choices->isNotEmpty())
                        <h3>Choose documents</h3>
                        <p>Tick the documents for this scheme, brand and product. Other active documents are not attached.</p>
                        <form method="post" action="{{ route('underwriters.matrix.documents.choose', $entry) }}">
                            @csrf
                            <div class="field"><label for="quotation_reference">Quotation reference</label><input id="quotation_reference" name="reference" required maxlength="40" value="{{ old('reference') }}"></div>
                            @foreach ($choices as $document)
                                <label class="check-row"><input type="checkbox" name="document_ids[]" value="{{ $document->id }}"> {{ $document->name }} ({{ $document->categoryLabel() }})</label>
                            @endforeach
                            <button class="btn" type="submit">Store the chosen documents</button>
                        </form>
                    @endif
                @endif
                <h3>Workbook requirements</h3>
                <p>The notes below are the document requirements copied from the workbook.</p>
                @forelse ($items as $item)
                    <p><strong>{{ $item['label'] }}</strong> {{ $item['value'] }}</p>
                @empty
                    <p>No document requirements were recorded.</p>
                @endforelse
                @if ($canManage && $items !== [])
                    <form method="post" action="{{ route('underwriters.matrix.update', $entry) }}">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="section" value="documents">
                        @foreach ($items as $index => $item)
                            <div class="field"><label>Requirement</label><input name="items[{{ $index }}][label]" value="{{ $item['label'] }}" required maxlength="160"></div>
                            <div class="field"><textarea name="items[{{ $index }}][value]" rows="3">{{ $item['value'] }}</textarea></div>
                        @endforeach
                        <button class="btn" type="submit">Save document notes</button>
                    </form>
                @endif
            </section>
            @if ($canManage)
                @foreach ($schemeDocuments as $document)
                    @php $editingDocument = (string) old('scheme_document_id') === (string) $document->id; @endphp
                    <div @class(['drawer', 'open' => $editingDocument && $errors->any()]) id="document-{{ $document->id }}">
                        <div class="drawer-backdrop" data-close></div>
                        <div class="drawer-card is-wide">
                            <header class="drawer-head"><h2>Edit document</h2><button class="btn" type="button" data-close>Close</button></header>
                            <div class="drawer-body">
                                <form method="post" action="{{ route('underwriters.matrix.documents.update', [$entry, $document]) }}">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="scheme_document_id" value="{{ $document->id }}">
                                    <div class="uw-fields">
                                        <div class="field"><label for="document_name_{{ $document->id }}">Document name</label><input id="document_name_{{ $document->id }}" name="name" required maxlength="180" value="{{ $editingDocument ? old('name') : $document->name }}"></div>
                                        <div class="field">
                                            <label for="document_category_{{ $document->id }}">Category</label>
                                            <select id="document_category_{{ $document->id }}" name="category" required>
                                                @foreach ($documentCategories as $value => $label)
                                                    <option value="{{ $value }}" @selected(($editingDocument ? old('category') : $document->category) === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="field"><label for="document_product_{{ $document->id }}">Product</label><input id="document_product_{{ $document->id }}" name="product_code" maxlength="40" value="{{ $editingDocument ? old('product_code') : $document->product_code }}"></div>
                                        <div class="field"><label for="document_version_{{ $document->id }}">Version</label><input id="document_version_{{ $document->id }}" name="version" maxlength="40" value="{{ $editingDocument ? old('version') : $document->version }}"></div>
                                        <div class="field"><label for="document_effective_{{ $document->id }}">Effective date</label><input id="document_effective_{{ $document->id }}" name="effective_on" type="date" value="{{ $editingDocument ? old('effective_on') : $document->effective_on?->toDateString() }}"></div>
                                    </div>
                                    <button class="btn" type="submit">Save document</button>
                                </form>
                                <form method="post" action="{{ route('underwriters.matrix.documents.status', [$entry, $document]) }}">
                                    @csrf
                                    <input type="hidden" name="status" value="{{ $document->status->value === 'active' ? 'inactive' : 'active' }}">
                                    <button class="btn" type="submit">{{ $document->status->value === 'active' ? 'Deactivate document' : 'Activate document' }}</button>
                                </form>
                            </div>
                        </div>
                    </div>
                @endforeach
            @endif
        @elseif ($section === 'terms')
            <section class="file-card">
                <header><h2>Policy terms</h2></header>
                @forelse ($items as $item)
                    <article class="uw-rule">
                        <h3>{{ $item['label'] }}</h3>
                        <p>{{ $item['value'] ?: 'Not recorded' }}</p>
                    </article>
                @empty
                    <p>No notes are stored in this section.</p>
                @endforelse
                @if ($canManage)
                    <form method="post" action="{{ route('underwriters.matrix.update', $entry) }}">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="section" value="terms">
                        @foreach ($items as $index => $item)
                            <div class="field"><label>Term</label><input name="items[{{ $index }}][label]" value="{{ $item['label'] }}" required maxlength="160"></div>
                            <div class="field"><textarea name="items[{{ $index }}][value]" rows="2">{{ $item['value'] }}</textarea></div>
                        @endforeach
                        <div class="field"><label>New term</label><input name="items[{{ count($items) }}][label]" maxlength="160"></div>
                        <div class="field"><textarea name="items[{{ count($items) }}][value]" rows="2"></textarea></div>
                        <button class="btn btn-navy" type="submit">Save policy terms</button>
                    </form>
                @endif
            </section>
        @else
            <section class="file-card">
                <header><h2>Notes</h2></header>
                @forelse ($items as $item)
                    <article class="uw-rule">
                        <p><strong>{{ $item['label'] }}</strong> {{ $item['value'] }}</p>
                    </article>
                @empty
                    <p>No notes are stored in this section.</p>
                @endforelse
                <h3>Review notes</h3>
                @forelse ($entry->review_notes ?? [] as $note)
                    <p>{{ $note }}</p>
                @empty
                    <p class="hint">No review notes are recorded.</p>
                @endforelse
                @if ($canManage)
                    <form method="post" action="{{ route('underwriters.matrix.update', $entry) }}">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="section" value="notes">
                        <div class="field"><label for="review_notes">Review notes, one on each line</label><textarea id="review_notes" name="review_notes" rows="5">{{ implode("\n", $entry->review_notes ?? []) }}</textarea></div>
                        @foreach ($items as $index => $item)
                            <input type="hidden" name="items[{{ $index }}][label]" value="{{ $item['label'] }}">
                            <input type="hidden" name="items[{{ $index }}][value]" value="{{ $item['value'] }}">
                        @endforeach
                        <button class="btn btn-navy" type="submit">Save review notes</button>
                    </form>
                @endif
            </section>
        @endif

        @if ($section !== 'overview')
            <section class="file-card">
                <header><h2>Change history</h2></header>
                @include('underwriters.matrix.partials.history', ['entry' => $entry])
            </section>
        @endif
    </div>
@endsection
