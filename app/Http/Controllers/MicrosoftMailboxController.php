<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerResponseExtraction;
use App\Models\MailboxMessage;
use App\Models\MicrosoftMailboxConnection;
use App\Models\Quotation;
use App\Models\UnderwriterDocument;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Ai\AiTransmissionPolicy;
use App\Services\Microsoft\MailboxMessageMatcher;
use App\Services\Microsoft\MailboxReplyFiler;
use App\Services\Microsoft\Microsoft365MailboxService;
use App\Services\Microsoft\MicrosoftGraphException;
use App\Services\Underwriting\InsurerResponseApproval;
use App\Services\Underwriting\InsurerResponseExtractor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MicrosoftMailboxController extends Controller
{
    public function show(Request $request, Microsoft365MailboxService $mailboxes, MailboxMessageMatcher $matcher): View
    {
        $user = $this->viewer($request);
        $brand = $this->brand($user);
        $present = $mailboxes->present($brand, $request->getHost());
        $messages = $user->hasPermission('integrations.manage')
            ? MailboxMessage::query()->with(['attachments', 'suggestedQuotation', 'suggestedEntry', 'quotation', 'entry'])->latest('received_at')->limit(30)->get()
            : collect();
        $detected = $messages->mapWithKeys(fn (MailboxMessage $message): array => [$message->id => $matcher->subject((string) $message->subject)]);

        return view('integrations.microsoft-365', [
            'brand' => $brand,
            'present' => $present,
            'messages' => $messages,
            'detected' => $detected,
            'detectedInsurers' => $this->detectedInsurers($detected),
            'canManage' => $user->hasPermission('integrations.manage'),
        ]);
    }

    public function message(Request $request, MailboxMessage $message, MailboxMessageMatcher $matcher, AiTransmissionPolicy $transmission): View
    {
        $user = $this->manager($request);
        $this->brand($user);
        $message->load(['attachments.document', 'suggestedQuotation', 'suggestedEntry', 'quotation', 'entry', 'linkedBy', 'underwriterSubmission.organisation', 'responseExtraction.decider']);
        $parsed = $matcher->subject((string) $message->subject);
        $reference = (string) $request->query('reference', is_array($parsed) ? ($parsed['reference'] ?? '') : '');
        $code = is_array($parsed) ? ($parsed['code'] ?? null) : null;
        $detectedEntry = is_string($code)
            ? InsurerMatrixEntry::query()->where('product_code', 'private_car')->where('email_code', $code)->first()
            : null;
        $quotation = $reference !== ''
            ? Quotation::query()->where('reference', $reference)->first()
            : null;
        $enquiries = $quotation instanceof Quotation
            ? UnderwriterSubmission::query()->where('quotation_id', $quotation->id)->with('organisation')->orderBy('created_at')->get()
            : collect();

        return view('integrations.microsoft-message', [
            'message' => $message,
            'detected' => $parsed,
            'detectedEntry' => $detectedEntry,
            'reference' => $reference,
            'quotation' => $quotation,
            'enquiries' => $enquiries,
            'extractionReady' => $transmission->mayExtractInsurerResponse(),
            'extractionRequirement' => $transmission->extractionRequirement(),
        ]);
    }

    public function link(Request $request, MailboxMessage $message, MailboxReplyFiler $filer, Microsoft365MailboxService $mailboxes): RedirectResponse
    {
        $user = $this->manager($request);
        $brand = $this->brand($user);
        abort_unless($message->brand_id === $brand->id, 404);
        $validated = $request->validate([
            'reference' => ['required', 'string', 'max:40'],
            'underwriter_submission_id' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
        ]);
        $quotation = Quotation::query()->where('reference', $validated['reference'])->first();
        $submission = UnderwriterSubmission::query()->find($validated['underwriter_submission_id']);

        if (! $quotation instanceof Quotation || ! $submission instanceof UnderwriterSubmission) {
            return redirect()->route('integrations.microsoft.message', ['message' => $message, 'reference' => $validated['reference']])
                ->withErrors(['reference' => 'Choose an All Sport quotation and one of its enquiries.']);
        }

        try {
            $connection = $message->connection;
            abort_unless($connection instanceof MicrosoftMailboxConnection, 404);
            $filer->link($connection, $message, $quotation, $submission, $user, $validated['reason'], $mailboxes);
        } catch (MicrosoftGraphException $exception) {
            return redirect()->route('integrations.microsoft.message', $message)->with('status', $exception->getMessage());
        }

        return redirect()->route('integrations.microsoft.message', $message)->with('status', 'The email was manually linked. The sender was not added as an insurer contact, and the quotation price was not changed.');
    }

    public function retryAttachments(Request $request, MailboxMessage $message, MailboxReplyFiler $filer, Microsoft365MailboxService $mailboxes): RedirectResponse
    {
        $user = $this->manager($request);
        abort_unless($message->brand_id === $this->brand($user)->id, 404);
        $connection = $message->connection;
        abort_unless($connection instanceof MicrosoftMailboxConnection, 404);
        $filer->retryAttachments($connection, $message, $mailboxes);

        return redirect()->route('integrations.microsoft.message', $message)->with('status', 'Attachment download was attempted again.');
    }

    public function extract(Request $request, MailboxMessage $message, InsurerResponseExtractor $extractor): RedirectResponse
    {
        $user = $this->manager($request);
        abort_unless($message->brand_id === $this->brand($user)->id, 404);
        $result = $extractor->prepare($message, $user);

        return redirect()->route('integrations.microsoft.message', $message)->with(
            'status',
            $result['extraction'] instanceof InsurerResponseExtraction
                ? 'The reply was read for review. The insurer quotation was not changed.'
                : ($result['note'] ?? 'The reply was not read.'),
        );
    }

    public function reread(Request $request, MailboxMessage $message, InsurerResponseExtractor $extractor): RedirectResponse
    {
        $user = $this->manager($request);
        abort_unless($message->brand_id === $this->brand($user)->id, 404);
        $result = $extractor->reread($message, $user);

        return redirect()->route('integrations.microsoft.message', $message)->with(
            'status',
            $result['note'] ?? 'The reply was read again. The insurer quotation was not changed.',
        );
    }

    public function reviseExtraction(Request $request, MailboxMessage $message, InsurerResponseExtractor $extractor): RedirectResponse
    {
        $user = $this->manager($request);
        abort_unless($message->brand_id === $this->brand($user)->id, 404);
        $extraction = $message->responseExtraction;
        abort_unless($extraction instanceof InsurerResponseExtraction, 404);
        $validated = $request->validate([
            'response_type' => ['nullable', 'string', 'max:40'],
            'firmness' => ['nullable', 'string', 'max:40'],
            'options' => ['nullable', 'array', 'max:6'],
            'options.*.label' => ['nullable', 'string', 'max:120'],
            'options.*.insurer_premium' => ['nullable', 'string', 'max:20'],
            'options.*.ipt_treatment' => ['nullable', 'string', 'max:20'],
            'options.*.ipt_amount' => ['nullable', 'string', 'max:20'],
            'options.*.ipt_basis' => ['nullable', 'string', 'max:20'],
            'options.*.insurer_fee' => ['nullable', 'string', 'max:20'],
            'options.*.annual_total' => ['nullable', 'string', 'max:20'],
            'options.*.compulsory_excess' => ['nullable', 'string', 'max:20'],
            'options.*.voluntary_excess' => ['nullable', 'string', 'max:20'],
            'options.*.total_excess' => ['nullable', 'string', 'max:20'],
            'options.*.cover_type' => ['nullable', 'string', 'max:80'],
            'options.*.insurer_reference' => ['nullable', 'string', 'max:80'],
            'options.*.conditions' => ['nullable', 'string', 'max:2000'],
            'options.*.exclusions' => ['nullable', 'string', 'max:2000'],
            'options.*.valid_until' => ['nullable', 'date_format:Y-m-d'],
            'options.*.requirements' => ['nullable', 'string', 'max:2000'],
            'review_notes' => ['nullable', 'string', 'max:2000'],
            'decision' => ['nullable', 'string', 'max:40'],
        ]);
        $extractor->revise($extraction, $user, $validated);

        return redirect()->route('integrations.microsoft.message', $message)->with('status', 'The pending review was saved. The insurer quotation was not changed.');
    }

    public function approveExtraction(Request $request, MailboxMessage $message, InsurerResponseApproval $approval): RedirectResponse
    {
        $user = $this->manager($request);
        abort_unless($message->brand_id === $this->brand($user)->id, 404);
        $approval->approve($message, $user, $this->review($request, true));

        return redirect()->route('integrations.microsoft.message', $message)->with('status', 'The insurer response was approved. The selected insurer was not changed and cover was not bound.');
    }

    public function recordManually(Request $request, MailboxMessage $message, InsurerResponseApproval $approval, ActivityRecorder $activity): RedirectResponse
    {
        $user = $this->manager($request);
        abort_unless($message->brand_id === $this->brand($user)->id, 404);
        $draft = $request->input('intent') === 'draft';
        $validated = $request->validate([
            'status' => ['required', Rule::in(['quoted', 'declined', 'referred', 'information_requested'])],
            'premium' => ['nullable', 'numeric', 'min:0', Rule::requiredIf(! $draft && $request->input('status') === 'quoted')],
            'ipt' => ['nullable', 'numeric', 'min:0'],
            'ipt_treatment' => ['nullable', Rule::in(['included', 'excluded'])],
            'compulsory_excess' => ['nullable', 'numeric', 'min:0'],
            'voluntary_excess' => ['nullable', 'numeric', 'min:0'],
            'total_excess' => ['nullable', 'numeric', 'min:0'],
            'cover_type' => ['nullable', 'string', 'max:80'],
            'conditions' => ['nullable', 'string', 'max:4000'],
            'exclusions' => ['nullable', 'string', 'max:4000'],
            'valid_until' => ['nullable', 'date'],
            'underwriter_reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'terms_checked' => [Rule::excludeIf($draft), 'accepted'],
            'insurer_verified' => ['nullable', 'boolean'],
            'current_offer_verified' => ['nullable', 'boolean'],
            'verification_evidence' => ['nullable', 'string', 'max:2000'],
            'document' => ['nullable', 'file', 'max:10240'],
        ], [
            'terms_checked.accepted' => 'Confirm that you checked this response against the email before saving it.',
            'premium.required' => 'Annual premium is required for a Quoted response.',
        ]);
        if ($draft) {
            $approval->saveDraft($message, $user, $validated);

            return redirect()->route('integrations.microsoft.message', $message)->with('status', 'The reading was saved as a draft. No insurer quotation was created.');
        }
        $file = $request->file('document');

        if ($file !== null) {
            $extension = strtolower($file->getClientOriginalExtension());
            $mime = (string) $file->getMimeType();

            if (! in_array($extension, ['pdf', 'eml', 'png', 'jpg', 'jpeg', 'webp', 'txt', 'doc', 'docx'], true) || in_array($mime, ['text/html', 'image/svg+xml', 'application/x-php', 'text/x-php'], true)) {
                return back()->withErrors(['document' => 'Upload a PDF, email file, image, or text document.'])->withInput();
            }
        }

        $approval->recordManual($message, $user, $validated);
        $this->storeEnquiryFile($request, $message, $activity);

        return redirect()->route('integrations.microsoft.message', $message)->with('status', 'The insurer response was recorded. The selected insurer was not changed and cover was not bound.');
    }

    public function correctExtraction(Request $request, MailboxMessage $message, InsurerResponseApproval $approval): RedirectResponse
    {
        $user = $this->manager($request);
        abort_unless($message->brand_id === $this->brand($user)->id, 404);
        $approval->correct($message, $user, $this->review($request, true));

        return redirect()->route('integrations.microsoft.message', $message)->with('status', 'The correction was saved. The selected insurer was not changed and cover was not bound.');
    }

    public function rejectExtraction(Request $request, MailboxMessage $message, InsurerResponseApproval $approval): RedirectResponse
    {
        $user = $this->manager($request);
        abort_unless($message->brand_id === $this->brand($user)->id, 404);
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);
        $approval->reject($message, $user, $validated['reason'] ?? null);

        return redirect()->route('integrations.microsoft.message', $message)->with('status', 'The extraction was dismissed. No insurer quotation was created.');
    }

    /**
     * @return array<string, mixed>
     */
    private function review(Request $request, bool $decision): array
    {
        return $request->validate([
            'decision' => $decision
                ? ['required', 'in:quoted,declined,referred,information_requested']
                : ['nullable', 'string', 'max:40'],
            'firmness' => ['nullable', 'in:firm,indicative,conditional'],
            'review_notes' => ['nullable', 'string', 'max:2000'],
            'terms_checked' => ['nullable', 'boolean'],
            'insurer_verified' => ['nullable', 'boolean'],
            'current_offer_verified' => ['nullable', 'boolean'],
            'verification_evidence' => ['nullable', 'string', 'max:2000'],
            'options' => ['nullable', 'array', 'max:6'],
            'options.*.label' => ['nullable', 'string', 'max:120'],
            'options.*.insurer_premium' => ['nullable', 'numeric', 'min:0'],
            'options.*.ipt_treatment' => ['nullable', 'in:included,excluded'],
            'options.*.ipt_amount' => ['nullable', 'numeric', 'min:0'],
            'options.*.ipt_basis' => ['nullable', 'in:stated,calculated'],
            'options.*.insurer_fee' => ['nullable', 'numeric', 'min:0'],
            'options.*.annual_total' => ['nullable', 'numeric', 'min:0'],
            'options.*.compulsory_excess' => ['nullable', 'numeric', 'min:0'],
            'options.*.voluntary_excess' => ['nullable', 'numeric', 'min:0'],
            'options.*.total_excess' => ['nullable', 'numeric', 'min:0'],
            'options.*.cover_type' => ['nullable', 'string', 'max:80'],
            'options.*.insurer_reference' => ['nullable', 'string', 'max:80'],
            'options.*.conditions' => ['nullable', 'string', 'max:2000'],
            'options.*.exclusions' => ['nullable', 'string', 'max:2000'],
            'options.*.valid_until' => ['nullable', 'date_format:Y-m-d'],
            'options.*.requirements' => ['nullable', 'string', 'max:2000'],
        ], [
            'decision.required' => 'Choose Quoted, Declined, Referred, or More information requested.',
        ]);
    }

    public function connect(Request $request, Microsoft365MailboxService $mailboxes): RedirectResponse
    {
        $user = $this->manager($request);

        try {
            $url = $mailboxes->authorizationUrl($user, $this->brand($user), $request->getHost());
        } catch (MicrosoftGraphException $exception) {
            return $this->back($exception);
        }

        return redirect()->away($url);
    }

    public function callback(Request $request, Microsoft365MailboxService $mailboxes): RedirectResponse
    {
        $user = $this->manager($request);

        try {
            $mailboxes->callback($user, $this->brand($user), $request->query(), $request->getHost());
        } catch (MicrosoftGraphException $exception) {
            return $this->back($exception);
        }

        return redirect()->route('integrations.microsoft')->with('status', 'All Sport mailbox connected. No messages were changed in Outlook.');
    }

    public function disconnect(Request $request, Microsoft365MailboxService $mailboxes): RedirectResponse
    {
        $user = $this->manager($request);
        $connection = $this->connection($user);
        $mailboxes->disconnect($connection);

        return redirect()->route('integrations.microsoft')->with('status', 'The mailbox was disconnected in Eòlas. Remove the app in the Microsoft account to revoke consent there.');
    }

    public function test(Request $request, Microsoft365MailboxService $mailboxes): RedirectResponse
    {
        $user = $this->manager($request);

        try {
            $mailboxes->test($this->connection($user));
        } catch (MicrosoftGraphException $exception) {
            return $this->back($exception);
        }

        return redirect()->route('integrations.microsoft')->with('status', 'Microsoft Graph accepted the mailbox connection.');
    }

    public function sync(Request $request, Microsoft365MailboxService $mailboxes): RedirectResponse
    {
        $user = $this->manager($request);

        try {
            $mailboxes->synchronise($this->connection($user));
        } catch (MicrosoftGraphException $exception) {
            return $this->back($exception);
        }

        return redirect()->route('integrations.microsoft')->with('status', 'Inbox synchronisation finished. Outlook messages were not changed.');
    }

    /**
     * @param  Collection<string, array{reference: string, code: string}|null>  $detected
     * @return Collection<string, InsurerMatrixEntry>
     */
    private function detectedInsurers(Collection $detected): Collection
    {
        $codes = $detected
            ->map(fn (?array $found): ?string => is_array($found) ? ($found['code'] ?? null) : null)
            ->filter()
            ->unique()
            ->values();

        return InsurerMatrixEntry::query()
            ->where('product_code', 'private_car')
            ->whereIn('email_code', $codes)
            ->get()
            ->keyBy(fn (InsurerMatrixEntry $entry): string => strtoupper((string) $entry->email_code));
    }

    private function viewer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasPermission('integrations.view'), 403);

        return $user;
    }

    private function manager(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasPermission('integrations.manage'), 403);

        return $user;
    }

    private function brand(User $user): Brand
    {
        $brandId = Context::get('brand_id', $user->current_brand_id);
        $brand = is_string($brandId) ? Brand::query()->find($brandId) : null;
        abort_unless($brand instanceof Brand && $user->canAccessBrand($brand), 404);

        return $brand;
    }

    private function connection(User $user): MicrosoftMailboxConnection
    {
        $connection = MicrosoftMailboxConnection::query()->where('brand_id', $this->brand($user)->id)->first();
        abort_unless($connection instanceof MicrosoftMailboxConnection, 404);

        return $connection;
    }

    private function storeEnquiryFile(Request $request, MailboxMessage $message, ActivityRecorder $activity): void
    {
        if (! $request->hasFile('document')) {
            return;
        }

        $submission = $message->underwriterSubmission;
        $quotation = $message->quotation;

        if (! $submission instanceof UnderwriterSubmission || ! $quotation instanceof Quotation) {
            return;
        }

        $file = $request->file('document');
        $extension = strtolower((string) $file?->getClientOriginalExtension());
        $allowed = ['pdf', 'eml', 'png', 'jpg', 'jpeg', 'webp', 'txt', 'doc', 'docx'];

        if (! in_array($extension, $allowed, true)) {
            return;
        }

        $mime = (string) $file?->getMimeType();

        if (in_array($mime, ['text/html', 'image/svg+xml', 'application/x-php', 'text/x-php'], true)) {
            return;
        }

        $name = Str::ulid().'.'.$extension;
        $path = $file->storeAs('underwriter-enquiries/'.$submission->id, $name, 'local');
        UnderwriterDocument::query()->create([
            'brand_id' => $quotation->brand_id,
            'underwriter_submission_id' => $submission->id,
            'quotation_id' => $quotation->id,
            'uploaded_by' => $request->user()?->id,
            'original_name' => $file->getClientOriginalName(),
            'disk' => 'local',
            'path' => $path,
            'mime' => $mime,
            'size' => $file->getSize() ?: 0,
        ]);
        $activity->record($quotation, 'submission.document', 'Correspondence was stored on the underwriter enquiry.', $quotation->customer_id, [
            'email_sent' => false,
            'original_name' => $file->getClientOriginalName(),
        ]);
    }

    private function back(MicrosoftGraphException $exception): RedirectResponse
    {
        return redirect()->route('integrations.microsoft')->with('status', $exception->getMessage());
    }
}
