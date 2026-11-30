<?php

namespace App\Http\Controllers;

use App\Enums\RecordStatus;
use App\Models\InsurerAppetiteRule;
use App\Models\InsurerMatrixAudit;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerMatrixNote;
use App\Models\InsurerQuoteRecipient;
use App\Models\InsurerSchemeDocument;
use App\Models\LeadSourceGuide;
use App\Models\Quotation;
use App\Services\Underwriting\InsurerDocumentSelection;
use App\Services\Underwriting\LinkableInsurers;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InsurerMatrixController extends Controller
{
    /**
     * @var array<string, string>
     */
    private array $sections = [
        'overview' => 'Overview',
        'appetite' => 'Risk appetite',
        'contacts' => 'Contacts',
        'terms' => 'Policy terms',
        'documents' => 'Documents',
        'notes' => 'Notes',
    ];

    public function index(Request $request): View
    {
        abort_unless($request->user()?->hasPermission('underwriters.view') === true, 403);

        $status = $request->string('status')->toString();
        $review = $request->string('review')->toString();
        $product = $request->string('product')->toString();
        $search = trim($request->string('q')->toString());
        $canManage = $request->user()->hasPermission('underwriters.manage');

        $entries = InsurerMatrixEntry::query()
            ->with('updatedBy')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('insurer_label', 'like', '%'.$search.'%')
                        ->orWhere('scheme_label', 'like', '%'.$search.'%');
                });
            })
            ->when(in_array($status, ['active', 'inactive'], true), fn ($query) => $query->where('status', $status))
            ->when(in_array($review, ['pending_review', 'approved'], true), fn ($query) => $query->where('review_status', $review))
            ->when($product !== '', fn ($query) => $query->where('product_code', $product))
            ->orderBy('name')
            ->paginate(PageSize::from($request))
            ->withQueryString();

        $panel = $request->string('panel')->toString() === 'reference' ? 'reference' : 'schemes';

        return view('underwriters.matrix.index', [
            'entries' => $entries,
            'canManage' => $canManage,
            'notes' => $panel === 'reference' ? InsurerMatrixNote::query()->orderBy('source_key')->get() : collect(),
            'leadSources' => $panel === 'reference' ? LeadSourceGuide::query()->orderBy('source')->get() : collect(),
            'panel' => $panel,
            'summary' => [
                'total' => InsurerMatrixEntry::query()->count(),
                'active' => InsurerMatrixEntry::query()->where('status', 'active')->count(),
                'review' => InsurerMatrixEntry::query()->where('review_status', 'pending_review')->count(),
                'approved' => InsurerMatrixEntry::query()->where('review_status', 'approved')->count(),
            ],
            'filters' => ['q' => $search, 'status' => $status, 'review' => $review, 'product' => $product],
        ]);
    }

    public function show(Request $request, InsurerMatrixEntry $entry, LinkableInsurers $insurers): View
    {
        abort_unless($request->user()?->hasPermission('underwriters.view') === true, 403);

        $section = $request->string('section')->toString();
        $section = array_key_exists($section, $this->sections) ? $section : 'overview';
        $canManage = $request->user()->hasPermission('underwriters.manage');
        $entry->load([
            'rules' => fn ($query) => $query->orderBy('category')->orderBy('operator'),
            'audits.user',
            'insurer',
            'updatedBy',
            'quoteRecipients' => fn ($query) => $query->orderBy('email'),
            'schemeDocuments' => fn ($query) => $query->with('uploader')->orderBy('category')->orderBy('name'),
        ]);

        return view('underwriters.matrix.show', [
            'entry' => $entry,
            'section' => $section,
            'sections' => $this->sections,
            'canManage' => $canManage,
            'canChoose' => $request->user()->hasPermission('quotes.create'),
            'categories' => $this->categories(),
            'documentCategories' => InsurerSchemeDocument::CATEGORIES,
            'insurerOptions' => $insurers->options($entry->insurer_id),
            'quoteRecipients' => $canManage
                ? $entry->quoteRecipients
                : $entry->quoteRecipients->filter(fn (InsurerQuoteRecipient $recipient): bool => $recipient->status === RecordStatus::Active)->values(),
            'schemeDocuments' => $canManage
                ? $entry->schemeDocuments
                : $entry->schemeDocuments->filter(fn (InsurerSchemeDocument $document): bool => $document->status === RecordStatus::Active)->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'insurer_label' => ['nullable', 'string', 'max:160'],
            'scheme_label' => ['nullable', 'string', 'max:160'],
            'product_code' => ['required', Rule::in(['private_car'])],
            'setup_instruction' => ['nullable', 'string', 'max:80'],
            'processing' => ['nullable', 'string', 'max:80'],
        ]);
        $entry = InsurerMatrixEntry::query()->create([
            ...$validated,
            'brand_id' => Context::get('brand_id'),
            'review_status' => 'pending_review',
            'status' => RecordStatus::Inactive,
            'updated_by' => $request->user()->id,
            'review_notes' => ['Added in Eòlas. It is not active guidance until it is reviewed.'],
            'details' => [],
        ]);
        $this->audit($entry, null, 'created', 'Scheme added for manager review.', null, ['name' => $entry->name]);

        return redirect()->route('underwriters.matrix.show', $entry)->with('status', 'Scheme added. It stays inactive until you review it.');
    }

    public function update(Request $request, InsurerMatrixEntry $entry, LinkableInsurers $insurers): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);

        $section = $request->string('section')->toString();
        if ($section === 'overview') {
            $code = $request->input('email_code');
            $request->merge([
                'email_code' => is_string($code) && trim($code) !== '' ? strtoupper(trim($code)) : null,
            ]);
        }
        abort_unless(array_key_exists($section, $this->sections), 404);
        $before = $entry->only(['name', 'insurer_id', 'insurer_label', 'scheme_label', 'email_code', 'setup_instruction', 'processing', 'benefits', 'status', 'review_status', 'contact_numbers', 'contact_emails', 'contacts_restricted', 'override_notes', 'commission', 'details']);

        if ($section === 'overview') {
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:160'],
                'insurer_label' => ['nullable', 'string', 'max:160'],
                'scheme_label' => ['nullable', 'string', 'max:160'],
                'email_code' => ['nullable', 'regex:/^[A-Za-z]{3}$/', Rule::unique('insurer_matrix_entries', 'email_code')->ignore($entry->id)->where('brand_id', $entry->brand_id)],
                'setup_instruction' => ['nullable', 'string', 'max:80'],
                'processing' => ['nullable', 'string', 'max:80'],
                'benefits' => ['nullable', 'string', 'max:5000'],
                'commission' => ['nullable', 'string', 'max:80'],
                'override_notes' => ['nullable', 'string', 'max:5000'],
                'review_status' => ['required', Rule::in(['pending_review', 'approved'])],
                'status' => ['nullable', Rule::in(['active', 'inactive'])],
                'insurer_id' => ['nullable', 'string', 'max:200'],
            ]);
            $status = $validated['status'] ?? null;
            unset($validated['status']);
            $validated['email_code'] = filled($validated['email_code'] ?? null) ? strtoupper((string) $validated['email_code']) : null;
            $validated['insurer_id'] = $insurers->resolve($validated['insurer_id'] ?? null, $entry->insurer_id);
            $entry->fill($validated);

            if (is_string($status) && $status !== '') {
                $entry->status = $status;
            }
        } elseif ($section === 'contacts') {
            $validated = $request->validate([
                'contact_numbers' => ['nullable', 'string', 'max:5000'],
                'contact_emails' => ['nullable', 'string', 'max:5000'],
                'contacts_restricted' => ['nullable', 'boolean'],
            ]);
            $entry->fill([
                'contact_numbers' => $validated['contact_numbers'] ?? null,
                'contact_emails' => $validated['contact_emails'] ?? null,
                'contacts_restricted' => $request->boolean('contacts_restricted'),
            ]);
        } elseif (in_array($section, ['appetite', 'terms', 'documents', 'notes'], true)) {
            $validated = $request->validate([
                'items' => ['array'],
                'items.*.label' => ['nullable', 'string', 'max:160'],
                'items.*.value' => ['nullable', 'string', 'max:5000'],
            ]);
            $items = [];

            foreach ($validated['items'] ?? [] as $item) {
                $label = trim((string) ($item['label'] ?? ''));
                $value = trim((string) ($item['value'] ?? ''));

                if ($label === '' && $value === '') {
                    continue;
                }

                if ($label === '') {
                    throw ValidationException::withMessages(['items' => 'Give each note a label.']);
                }

                $items[] = ['label' => $label, 'value' => $value];
            }

            $details = is_array($entry->details) ? $entry->details : [];
            $details[$section] = $items;
            $entry->details = $details;
        }

        if ($section === 'notes') {
            $notes = $request->validate(['review_notes' => ['nullable', 'string', 'max:5000']]);
            $entry->review_notes = filled($notes['review_notes'] ?? null)
                ? preg_split("/\r\n|\n|\r/", trim((string) $notes['review_notes']))
                : [];
        }

        $entry->updated_by = $request->user()->id;
        $entry->save();
        $this->audit($entry, null, 'updated', $this->sections[$section].' updated.', $before, $entry->only(array_keys($before)));

        return redirect()->route('underwriters.matrix.show', ['entry' => $entry, 'section' => $section])
            ->with('status', $this->sections[$section].' saved.');
    }

    public function status(Request $request, InsurerMatrixEntry $entry): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);

        $validated = $request->validate(['status' => ['required', Rule::in(['active', 'inactive'])]]);
        $before = $entry->status->value;
        $entry->status = $validated['status'];
        $entry->updated_by = $request->user()->id;
        $entry->save();
        $this->audit($entry, null, 'status', 'Scheme marked '.$entry->status->label().'.', ['status' => $before], ['status' => $entry->status->value]);

        $message = 'Scheme marked '.$entry->status->label().'.';

        if ($request->input('return') === 'matrix') {
            return redirect()->route('underwriters.matrix.index')->with('status', $message);
        }

        return redirect()->route('underwriters.matrix.show', $entry)->with('status', $message);
    }

    public function storeRule(Request $request, InsurerMatrixEntry $entry): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);

        $validated = $this->ruleData($request);
        $rule = $entry->rules()->create([
            ...$validated,
            'brand_id' => $entry->brand_id,
            'product_code' => $entry->product_code,
            'review_status' => 'pending_review',
            'status' => RecordStatus::Inactive,
            'updated_by' => $request->user()->id,
        ]);
        $entry->forceFill(['updated_by' => $request->user()->id])->save();
        $this->audit($entry, $rule, 'rule_added', 'Appetite rule added for review.', null, $rule->only(['category', 'operator', 'value', 'outcome']));

        return redirect()->route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'appetite'])
            ->with('status', 'Rule added. It is not used until you approve it.');
    }

    public function updateRule(Request $request, InsurerMatrixEntry $entry, InsurerAppetiteRule $rule): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);
        abort_unless($rule->insurer_matrix_entry_id === $entry->id, 404);

        $before = $rule->only(['category', 'operator', 'value', 'outcome', 'explanation', 'source_text', 'effective_on']);
        $rule->fill($this->ruleData($request));
        $rule->review_status = 'pending_review';
        $rule->status = RecordStatus::Inactive;
        $rule->updated_by = $request->user()->id;
        $rule->save();
        $entry->forceFill(['updated_by' => $request->user()->id])->save();
        $this->audit($entry, $rule, 'rule_updated', 'Appetite rule edited and returned to review.', $before, $rule->only(array_keys($before)));

        return redirect()->route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'appetite'])
            ->with('status', 'Rule saved. Approve it again before it is used.');
    }

    public function approveRule(Request $request, InsurerMatrixEntry $entry, InsurerAppetiteRule $rule): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);
        abort_unless($rule->insurer_matrix_entry_id === $entry->id, 404);

        $rule->review_status = 'approved';
        $rule->status = RecordStatus::Active;
        $rule->updated_by = $request->user()->id;
        $rule->save();
        $entry->forceFill(['updated_by' => $request->user()->id])->save();
        $this->audit($entry, $rule, 'rule_approved', 'Appetite rule approved for use.', null, ['status' => 'active', 'review_status' => 'approved']);

        return redirect()->route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'appetite'])
            ->with('status', 'Rule approved. It will be used on active schemes.');
    }

    public function deactivateRule(Request $request, InsurerMatrixEntry $entry, InsurerAppetiteRule $rule): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);
        abort_unless($rule->insurer_matrix_entry_id === $entry->id, 404);

        $rule->status = RecordStatus::Inactive;
        $rule->updated_by = $request->user()->id;
        $rule->save();
        $entry->forceFill(['updated_by' => $request->user()->id])->save();
        $this->audit($entry, $rule, 'rule_deactivated', 'Appetite rule deactivated.', null, ['status' => 'inactive']);

        return redirect()->route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'appetite'])
            ->with('status', 'Rule deactivated. It will be ignored.');
    }

    public function storeQuoteRecipient(Request $request, InsurerMatrixEntry $entry): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:180'],
        ]);

        $recipient = $entry->quoteRecipients()->create([
            'brand_id' => $entry->brand_id,
            'name' => $validated['name'] ?? null,
            'email' => $validated['email'],
            'status' => RecordStatus::Active,
        ]);
        $this->audit($entry, null, 'quote_email_added', 'Quote email added for this brand and scheme.', null, [
            'email' => $recipient->email,
            'name' => $recipient->name,
        ]);

        return redirect()->route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'contacts'])
            ->with('status', 'Quote email saved for this brand.');
    }

    public function updateQuoteRecipient(Request $request, InsurerMatrixEntry $entry, InsurerQuoteRecipient $recipient): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);
        abort_unless($recipient->insurer_matrix_entry_id === $entry->id, 404);

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:180'],
        ]);
        $before = $recipient->only(['name', 'email']);
        $recipient->fill([
            'name' => $validated['name'] ?? null,
            'email' => $validated['email'],
        ])->save();
        $this->audit($entry, null, 'quote_email_updated', 'Quote email updated for this brand and scheme.', $before, $recipient->only(['name', 'email']));

        return redirect()->route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'contacts'])
            ->with('status', 'Quote email updated.');
    }

    public function destroyQuoteRecipient(Request $request, InsurerMatrixEntry $entry, InsurerQuoteRecipient $recipient): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);
        abort_unless($recipient->insurer_matrix_entry_id === $entry->id, 404);

        $email = $recipient->email;
        $recipient->delete();
        $this->audit($entry, null, 'quote_email_removed', 'Quote email removed for this brand and scheme.', ['email' => $email], null);

        return redirect()->route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'contacts'])
            ->with('status', 'Quote email removed.');
    }

    public function updateQuoteRecipientStatus(Request $request, InsurerMatrixEntry $entry, InsurerQuoteRecipient $recipient): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);
        abort_unless($recipient->insurer_matrix_entry_id === $entry->id, 404);

        $status = $request->string('status')->toString();
        abort_unless(in_array($status, [RecordStatus::Active->value, RecordStatus::Inactive->value], true), 422);

        $recipient->status = RecordStatus::from($status);
        $recipient->save();
        $this->audit($entry, null, 'quote_email_status', 'Quote email status changed.', null, [
            'email' => $recipient->email,
            'status' => $status,
        ]);

        return redirect()->route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'contacts'])
            ->with('status', $status === RecordStatus::Active->value ? 'Quote email activated.' : 'Quote email deactivated.');
    }

    public function storeDocument(Request $request, InsurerMatrixEntry $entry): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);

        $details = $this->documentAttributes($request, true);
        $file = $request->file('file');
        $path = $file->store('insurer-documents/'.$entry->brand_id.'/'.$entry->id, 'local');

        $document = $entry->schemeDocuments()->create([
            'brand_id' => $entry->brand_id,
            ...$details,
            'status' => RecordStatus::Active,
            'uploaded_by' => $request->user()->id,
            'original_name' => $file->getClientOriginalName(),
            'disk' => 'local',
            'path' => $path,
            'mime' => $file->getClientMimeType(),
            'size' => $file->getSize(),
        ]);
        $this->audit($entry, null, 'document_uploaded', 'Insurer document uploaded.', null, [
            'name' => $document->name,
            'category' => $document->category,
        ]);

        return redirect()->route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'documents'])
            ->with('status', 'Document stored privately.');
    }

    public function updateDocument(Request $request, InsurerMatrixEntry $entry, InsurerSchemeDocument $schemeDocument): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);
        abort_unless($schemeDocument->insurer_matrix_entry_id === $entry->id, 404);

        $details = $this->documentAttributes($request, false);
        $before = $this->documentSnapshot($schemeDocument);
        $schemeDocument->fill($details)->save();
        $this->audit($entry, null, 'document_updated', 'Insurer document details updated. The stored file was kept.', $before, $this->documentSnapshot($schemeDocument));

        return redirect()->route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'documents'])
            ->with('status', 'Document details updated. The stored file was kept.');
    }

    public function updateDocumentStatus(Request $request, InsurerMatrixEntry $entry, InsurerSchemeDocument $schemeDocument): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);
        abort_unless($schemeDocument->insurer_matrix_entry_id === $entry->id, 404);

        $status = $request->string('status')->toString();
        abort_unless(in_array($status, [RecordStatus::Active->value, RecordStatus::Inactive->value], true), 422);

        $schemeDocument->status = RecordStatus::from($status);
        $schemeDocument->save();
        $this->audit($entry, null, 'document_status', 'Insurer document status changed. The file was kept.', null, [
            'name' => $schemeDocument->name,
            'status' => $status,
        ]);

        return redirect()->route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'documents'])
            ->with('status', $status === RecordStatus::Active->value
                ? 'Document activated.'
                : 'Document deactivated. The file is kept, and copies already stored on a quotation stay available.');
    }

    public function downloadDocument(Request $request, InsurerMatrixEntry $entry, InsurerSchemeDocument $schemeDocument): StreamedResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.view') === true, 403);
        abort_unless($schemeDocument->insurer_matrix_entry_id === $entry->id, 404);
        abort_unless(
            $request->user()->hasPermission('underwriters.manage') || $schemeDocument->status === RecordStatus::Active,
            403,
        );
        abort_unless(Storage::disk($schemeDocument->disk)->exists($schemeDocument->path), 404);

        return Storage::disk($schemeDocument->disk)->download($schemeDocument->path, $schemeDocument->original_name);
    }

    public function chooseDocuments(Request $request, InsurerMatrixEntry $entry, InsurerDocumentSelection $selection): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);

        $validated = $request->validate([
            'reference' => ['required', 'string', 'max:40'],
            'document_ids' => ['required', 'array', 'min:1'],
            'document_ids.*' => ['required', 'ulid'],
        ]);
        $quotation = Quotation::query()->with('product')->where('reference', $validated['reference'])->first();

        if ($quotation === null) {
            throw ValidationException::withMessages([
                'reference' => 'Quotation was not found for this brand.',
            ]);
        }

        $documents = $selection->choose($quotation, $entry, $validated['document_ids'], $request->user());

        return redirect()->route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'documents'])
            ->with('status', $documents->count().' '.($documents->count() === 1 ? 'document' : 'documents').' stored on the quotation. Nothing was emailed.');
    }

    /**
     * @return array{name: string, category: string, product_code: ?string, version: ?string, effective_on: ?string}
     */
    private function documentAttributes(Request $request, bool $requiresFile): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:180'],
            'category' => ['required', Rule::in(array_keys(InsurerSchemeDocument::CATEGORIES))],
            'product_code' => ['nullable', 'string', 'max:40'],
            'version' => ['nullable', 'string', 'max:40'],
            'effective_on' => ['nullable', 'date'],
        ];

        if ($requiresFile) {
            $rules['file'] = ['required', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'];
        }

        $validated = $request->validate($rules);

        return [
            'name' => $validated['name'],
            'category' => $validated['category'],
            'product_code' => filled($validated['product_code'] ?? null) ? $validated['product_code'] : null,
            'version' => filled($validated['version'] ?? null) ? $validated['version'] : null,
            'effective_on' => $validated['effective_on'] ?? null,
        ];
    }

    /**
     * @return array{name: string, category: string, product_code: ?string, version: ?string, effective_on: ?string}
     */
    private function documentSnapshot(InsurerSchemeDocument $schemeDocument): array
    {
        return [
            'name' => $schemeDocument->name,
            'category' => $schemeDocument->category,
            'product_code' => $schemeDocument->product_code,
            'version' => $schemeDocument->version,
            'effective_on' => $schemeDocument->effective_on?->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ruleData(Request $request): array
    {
        $categories = array_keys($this->categories());
        $validated = $request->validate([
            'category' => ['required', Rule::in($categories)],
            'operator' => ['required', 'string', 'max:40'],
            'value' => ['required', 'string', 'max:80'],
            'outcome' => ['required', Rule::in(['outside_appetite', 'refer', 'advisory'])],
            'explanation' => ['required', 'string', 'max:500'],
            'source_text' => ['nullable', 'string', 'max:2000'],
            'effective_on' => ['nullable', 'date'],
            'applies_field' => ['nullable', Rule::in(['sporting_profession'])],
            'applies_value' => ['nullable', 'string', 'max:120'],
        ]);
        $operators = $this->categories()[$validated['category']]['operators'];
        abort_unless(in_array($validated['operator'], $operators, true), 422);
        $this->assertValue($validated['category'], $validated['operator'], $validated['value']);
        $applies = null;

        if (filled($validated['applies_field'] ?? null) && filled($validated['applies_value'] ?? null)) {
            $applies = ['field' => $validated['applies_field'], 'value' => $validated['applies_value']];
        }

        return [
            'category' => $validated['category'],
            'operator' => $validated['operator'],
            'value' => $validated['value'],
            'outcome' => $validated['outcome'],
            'explanation' => $validated['explanation'],
            'source_text' => $validated['source_text'] ?? null,
            'effective_on' => $validated['effective_on'] ?? null,
            'applies_when' => $applies,
        ];
    }

    private function assertValue(string $category, string $operator, string $value): void
    {
        $numeric = in_array($category, ['age', 'vehicle_value', 'mileage', 'residency', 'tracker', 'experience'], true);

        if ($numeric && ! is_numeric($value)) {
            abort(422, 'Enter a number for this rule.');
        }

        if ($operator === 'not_accepted' && ! in_array($value, ['provisional', 'international'], true)) {
            abort(422, 'Choose a licence category.');
        }

        if ($operator === 'excluded_prefix' && ! preg_match('/^[A-Z]{1,4}$/', strtoupper($value))) {
            abort(422, 'Enter a postcode prefix.');
        }
    }

    /**
     * @return array<string, array{label: string, operators: array<int, string>}>
     */
    private function categories(): array
    {
        return [
            'age' => ['label' => 'Age', 'operators' => ['minimum', 'maximum']],
            'vehicle_value' => ['label' => 'Vehicle value', 'operators' => ['minimum', 'maximum']],
            'licence' => ['label' => 'Licence', 'operators' => ['not_accepted']],
            'geography' => ['label' => 'Geography', 'operators' => ['excluded_prefix']],
            'mileage' => ['label' => 'Mileage', 'operators' => ['maximum']],
            'occupation' => ['label' => 'Sporting profession', 'operators' => ['excluded_value']],
            'residency' => ['label' => 'Residency', 'operators' => ['minimum']],
            'tracker' => ['label' => 'Tracker', 'operators' => ['required_above']],
            'experience' => ['label' => 'Driving experience', 'operators' => ['minimum_months']],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function audit(InsurerMatrixEntry $entry, ?InsurerAppetiteRule $rule, string $action, string $summary, ?array $before, ?array $after): void
    {
        InsurerMatrixAudit::query()->create([
            'brand_id' => $entry->brand_id,
            'insurer_matrix_entry_id' => $entry->id,
            'insurer_appetite_rule_id' => $rule?->id,
            'user_id' => auth()->id(),
            'action' => $action,
            'summary' => $summary,
            'before' => $before,
            'after' => $after,
        ]);
    }
}
