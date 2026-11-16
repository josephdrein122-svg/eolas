<?php

namespace App\Http\Controllers;

use App\Jobs\ImportHistoricalMailbox;
use App\Jobs\ProcessEmailImportBatch;
use App\Models\EmailExtraction;
use App\Models\EmailImportBatch;
use App\Models\HistoricalMarketQuote;
use App\Models\HistoricalMarketResponse;
use App\Models\ImportedEmail;
use App\Models\ImportedEmailEvent;
use App\Models\UnderwriterOrganisation;
use App\Services\EmailIntelligence\EmailIntelligenceService;
use App\Services\EmailIntelligence\MailboxCatalogue;
use App\Services\EmailIntelligence\QuotationVerification;
use App\Services\EmailIntelligence\RetentionPolicy;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EmailIntelligenceController extends Controller
{
    public function index(Request $request, MailboxCatalogue $mailboxes, RetentionPolicy $retention): View
    {
        abort_unless($request->user()->hasPermission('email_intelligence.view'), 403);

        $section = $request->string('section')->toString();
        $sections = [
            'overview' => 'Overview',
            'imports' => 'Imports',
            'review' => 'Review Queue',
            'quotations' => 'Quotation verification',
            'verified' => 'Verified Records',
            'directory' => 'Underwriter Directory',
            'quality' => 'Data Quality',
            'history' => 'History',
        ];

        if (! array_key_exists($section, $sections)) {
            $section = 'overview';
        }

        $selected = null;
        $observation = null;
        $thread = collect();

        if ($section === 'quotations' && $request->filled('observation')) {
            $observation = HistoricalMarketResponse::query()
                ->with(['email.events.actor', 'quote.responses.email', 'organisation'])
                ->findOrFail($request->string('observation')->toString());
            $threadId = $observation->email?->thread_id;
            $thread = $threadId === null
                ? collect([$observation->email])->filter()
                : ImportedEmail::query()->where('thread_id', $threadId)->orderBy('sent_at')->get(['id', 'subject', 'sent_at', 'direction']);
        }

        if ($request->filled('message')) {
            $selected = ImportedEmail::query()
                ->with(['classifications.reviewer', 'extractions.reviewer', 'suggestedQuotation', 'quotation', 'organisation', 'events.actor'])
                ->findOrFail($request->string('message')->toString());
        }

        $size = PageSize::from($request);

        return view('email-intelligence.index', [
            'section' => $section,
            'sections' => $sections,
            'providers' => $mailboxes->providers(),
            'canReview' => $request->user()->hasPermission('email_intelligence.review'),
            'counts' => [
                'imported' => ImportedEmail::query()->count(),
                'awaiting' => ImportedEmail::query()->where('import_status', 'imported')->count(),
                'verified' => ImportedEmail::query()->where('import_status', 'verified')->count(),
                'rejected' => ImportedEmail::query()->where('import_status', 'rejected')->count(),
                'premiums' => HistoricalMarketResponse::query()->where('confirmation', 'verified')->whereNotNull('premium')->count(),
                'quotes' => HistoricalMarketQuote::query()->count(),
            ],
            'queue' => $section === 'review'
                ? ImportedEmail::query()->where('import_status', 'imported')->latest('sent_at')->paginate($size)->withQueryString()
                : collect(),
            'selected' => $selected,
            'responses' => $section === 'verified'
                ? HistoricalMarketResponse::query()->where('confirmation', 'verified')->with('email')->orderBy('quoted_on')->orderBy('sequence')->paginate($size)->withQueryString()
                : collect(),
            'observations' => $section === 'quotations'
                ? HistoricalMarketResponse::query()->with(['email', 'organisation'])->latest('quoted_on')->paginate($size)->withQueryString()
                : collect(),
            'observation' => $observation,
            'thread' => $thread,
            'insurerCounts' => $section === 'directory'
                ? HistoricalMarketResponse::query()
                    ->selectRaw("coalesce(nullif(insurer_name, ''), 'Not recorded') as insurer_name, count(*) as replies")
                    ->groupBy('insurer_name')
                    ->orderBy('insurer_name')
                    ->get()
                : collect(),
            'quotes' => $section === 'quality'
                ? HistoricalMarketQuote::query()->with('responses')->latest()->paginate($size)->withQueryString()
                : collect(),
            'organisations' => $section === 'review'
                ? UnderwriterOrganisation::query()->orderBy('name')->get()
                : collect(),
            'uncertain' => EmailExtraction::query()->where('validation_status', 'uncertain')->count(),
            'missingReferences' => EmailExtraction::query()->where('field', 'quotation_reference')->where('validation_status', 'not_found')->count(),
            'events' => $section === 'history'
                ? ImportedEmailEvent::query()->with('actor')->latest()->paginate($size)->withQueryString()
                : collect(),
            'retention' => $retention->current(),
            'batches' => EmailImportBatch::query()->latest()->limit(10)->get(),
        ]);
    }

    public function import(Request $request, EmailIntelligenceService $intelligence): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);

        $validated = $request->validate([
            'external_message_id' => ['required', 'string', 'max:120'],
            'thread_id' => ['nullable', 'string', 'max:120'],
            'direction' => ['required', Rule::in(['inbound', 'outbound'])],
            'sender_name' => ['nullable', 'string', 'max:120'],
            'sender_email' => ['required', 'email', 'max:160'],
            'recipients' => ['nullable', 'string', 'max:1000'],
            'subject' => ['required', 'string', 'max:200'],
            'sent_at' => ['nullable', 'date'],
            'received_at' => ['nullable', 'date'],
            'body' => ['required', 'string', 'max:20000'],
            'attachment_name' => ['nullable', 'string', 'max:160'],
        ]);

        $recipients = collect(preg_split('/\s*,\s*/', (string) ($validated['recipients'] ?? '')) ?: [])
            ->filter()
            ->values()
            ->all();

        $validated['recipients'] = $recipients;
        $attachment = $validated['attachment_name'] ?? null;
        $validated['attachments'] = $attachment
            ? [['name' => $attachment, 'type' => null, 'bytes' => null]]
            : [];

        $email = $intelligence->import($validated, 'manual', $request->user());

        return redirect()
            ->route('email-intelligence.index', ['section' => 'review', 'message' => $email->id])
            ->with('status', 'The selected message was imported. No mailbox was contacted.');
    }

    public function upload(Request $request, RetentionPolicy $retention): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);

        if (! $retention->allowsFileImport()) {
            return back()->withErrors([
                'files' => 'Record the retention policy for this broker before uploading historical files. No mailbox is read.',
            ]);
        }

        $validated = $request->validate([
            'files' => ['required', 'array', 'max:'.config('eolas_ai.import.max_files')],
            'files.*' => ['file', 'max:'.config('eolas_ai.import.max_kilobytes')],
            'product_code' => ['nullable', 'string', 'max:40'],
        ]);

        $brandId = (string) Context::get('brand_id');
        $directory = 'email-imports/'.$brandId.'/'.Str::ulid();
        $stored = 0;

        foreach ($validated['files'] as $file) {
            $extension = strtolower($file->getClientOriginalExtension());

            if (! in_array($extension, ['eml', 'mbox', 'zip', 'msg'], true)) {
                return back()->withErrors(['files' => 'Only .eml, .mbox, .zip and .msg files can be selected.']);
            }

            $file->storeAs($directory, Str::ulid().'.'.$extension, 'local');
            $stored++;
        }

        $batch = EmailImportBatch::query()->create([
            'brand_id' => $brandId,
            'user_id' => $request->user()->id,
            'status' => 'queued',
            'product_code' => $validated['product_code'] ?? null,
            'stored_path' => $directory,
            'uploaded' => $stored,
            'notes' => ['The selected product is recorded on the batch only. It is not written onto a message as a fact.'],
        ]);

        ProcessEmailImportBatch::dispatch($batch->id, $brandId);

        return redirect()
            ->route('email-intelligence.index', ['section' => 'imports'])
            ->with('status', 'The selected files were queued. No mailbox was contacted.');
    }

    public function mailbox(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);

        $brandId = Context::get('brand_id');

        if (! is_string($brandId) || $brandId === '') {
            return back()->withErrors(['mailbox' => 'Select a broker before importing correspondence.']);
        }

        ImportHistoricalMailbox::dispatch($brandId, $request->user()->id);

        return redirect()
            ->route('email-intelligence.index', ['section' => 'imports'])
            ->with('status', 'The configured historical folder was queued. The original files were not changed, and no email was sent.');
    }

    public function retain(Request $request, RetentionPolicy $retention): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);

        $validated = $request->validate([
            'period_days' => ['required', 'integer', 'min:30', 'max:3650'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $retention->acknowledge($request->user(), (int) $validated['period_days'], $validated['note'] ?? null);

        return redirect()
            ->route('email-intelligence.index', ['section' => 'imports'])
            ->with('status', 'The retention policy was recorded for this broker. It does not connect a mailbox.');
    }

    public function deleteExpired(Request $request, RetentionPolicy $retention): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);

        $deleted = $retention->deleteExpired($request->user());

        return redirect()
            ->route('email-intelligence.index', ['section' => 'imports'])
            ->with('status', $deleted.' imported message'.($deleted === 1 ? '' : 's').' past the retention date were deleted for this broker.');
    }

    public function importSamples(Request $request, EmailIntelligenceService $intelligence): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);

        $result = $intelligence->importSamples($request->user());

        return redirect()
            ->route('email-intelligence.index', ['section' => 'review'])
            ->with('status', $result['imported'].' sanitised samples imported. '.$result['duplicates'].' duplicates were left as they were. These are not All Sport\'s quotation history.');
    }

    public function correct(Request $request, ImportedEmail $importedEmail, EmailIntelligenceService $intelligence): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);

        $validated = $request->validate([
            'field' => ['required', 'string', 'max:80'],
            'value' => ['nullable', 'string', 'max:500'],
        ]);

        $intelligence->correct($importedEmail, $validated['field'], $validated['value'] ?? null, $request->user());

        return $this->back($importedEmail, 'The field was corrected. The original message was not changed, and the figure is not in the premium statistics until it is verified.');
    }

    public function confirm(Request $request, ImportedEmail $importedEmail, EmailIntelligenceService $intelligence): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);

        $validated = $request->validate([
            'quotation_id' => ['required', 'string'],
        ]);

        $intelligence->confirmMatch($importedEmail, $validated['quotation_id'], $request->user());

        return $this->back($importedEmail, 'The quotation match was confirmed.');
    }

    public function reject(Request $request, ImportedEmail $importedEmail, EmailIntelligenceService $intelligence): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);

        $intelligence->reject($importedEmail, $request->user());

        return redirect()
            ->route('email-intelligence.index', ['section' => 'review'])
            ->with('status', 'The message was rejected. It was not added to the premium history.');
    }

    public function verify(Request $request, ImportedEmail $importedEmail, EmailIntelligenceService $intelligence): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);

        $intelligence->verify($importedEmail, $request->user());

        return $this->back($importedEmail, 'The extraction was verified.');
    }

    public function resolve(Request $request, ImportedEmail $importedEmail, EmailIntelligenceService $intelligence): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);

        $validated = $request->validate([
            'underwriter_organisation_id' => ['required', 'string'],
        ]);

        $intelligence->resolveInsurer($importedEmail, $validated['underwriter_organisation_id'], $request->user());

        return $this->back($importedEmail, 'The underwriter identity was recorded. Premiums were not changed.');
    }

    public function verifyObservation(Request $request, HistoricalMarketResponse $historicalMarketResponse, QuotationVerification $verification): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);
        $verification->verify($historicalMarketResponse, $request->user());

        return $this->observationBack($historicalMarketResponse, 'The quotation was verified.');
    }

    public function rejectObservation(Request $request, HistoricalMarketResponse $historicalMarketResponse, QuotationVerification $verification): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);
        $verification->reject($historicalMarketResponse, $request->user());

        return $this->observationBack($historicalMarketResponse, 'The observation was rejected.');
    }

    public function reviewObservation(Request $request, HistoricalMarketResponse $historicalMarketResponse, QuotationVerification $verification): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);
        $verification->markForReview($historicalMarketResponse, $request->user());

        return $this->observationBack($historicalMarketResponse, 'The observation was marked for further review.');
    }

    public function editObservation(Request $request, HistoricalMarketResponse $historicalMarketResponse, QuotationVerification $verification): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('email_intelligence.review'), 403);

        $validated = $request->validate([
            'premium' => ['nullable', 'string', 'max:20'],
            'compulsory_excess' => ['nullable', 'string', 'max:20'],
            'voluntary_excess' => ['nullable', 'string', 'max:20'],
            'cover_type' => ['nullable', 'string', 'max:80'],
            'exclusions' => ['nullable', 'string', 'max:500'],
            'outcome' => ['required', Rule::in(['quoted', 'revised', 'declined', 'referred'])],
            'sporting_profession' => ['nullable', 'string', 'max:80'],
        ]);

        $verification->edit($historicalMarketResponse, $validated, $request->user());

        return $this->observationBack($historicalMarketResponse, 'The extracted details were updated and the change was audited.');
    }

    private function observationBack(HistoricalMarketResponse $response, string $status): RedirectResponse
    {
        return redirect()
            ->route('email-intelligence.index', ['section' => 'quotations', 'observation' => $response->id])
            ->with('status', $status);
    }

    private function back(ImportedEmail $email, string $status): RedirectResponse
    {
        return redirect()
            ->route('email-intelligence.index', ['section' => 'review', 'message' => $email->id])
            ->with('status', $status);
    }
}
