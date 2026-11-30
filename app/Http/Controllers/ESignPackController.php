<?php

namespace App\Http\Controllers;

use App\Enums\InsurerEmailStatus;
use App\Models\EmailMessage;
use App\Models\ESignPack;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Sales\CustomerOfferGate;
use App\Services\Underwriting\ESignPackBuilder;
use App\Services\Underwriting\ESignRequestDispatch;
use App\Services\Underwriting\ESignSigning;
use App\Services\Underwriting\InsurerQuoteConfirmationRecorder;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ESignPackController extends Controller
{
    public function __construct(
        private ESignPackBuilder $packs,
        private ESignSigning $signing,
        private ESignRequestDispatch $requests,
        private InsurerQuoteConfirmationRecorder $confirmations,
    ) {}

    public function confirmQuote(Request $request, Quotation $quotation): RedirectResponse
    {
        $this->guard($quotation);
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasPermission('quotes.create'), 403);

        $validated = $request->validate([
            'insurer_matrix_entry_id' => ['required', 'string'],
            'insurer_quote_option_id' => ['nullable', 'string'],
            'insurer_reference' => ['nullable', 'string', 'max:80'],
            'insurer_premium' => ['required', 'regex:/^\d+(\.\d{1,2})?$/'],
            'ipt' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/'],
            'insurer_fees' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/'],
            'customer_premium' => ['required', 'regex:/^\d+(\.\d{1,2})?$/'],
            'cover_start_date' => ['required', 'date'],
            'excess' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/'],
            'terms' => ['required', 'string', 'max:2000'],
            'document_id' => ['nullable', 'string'],
            'confirmation_file' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
            'agent_confirmation' => ['accepted'],
        ], [
            'insurer_matrix_entry_id.required' => 'Select the insurer that provided the quotation.',
            'terms.required' => 'Record the insurer terms that support this confirmation.',
            'agent_confirmation.accepted' => 'Confirm that the insurer provided this quotation.',
            'cover_start_date.required' => 'Record the proposed cover start date.',
        ]);

        $this->confirmations->confirm(
            $quotation,
            $user,
            $validated,
            $request->file('confirmation_file'),
        );

        return redirect()
            ->route('quotations.show', $quotation)
            ->with('status', 'Insurer Quote Confirmed. Cover has not been bound.');
    }

    public function show(Quotation $quotation): View
    {
        $this->guard($quotation);

        $presented = $this->packs->present($quotation);
        $options = [];

        foreach ($presented['packs'] as $saved) {
            $options[$saved['pack']->id] = $this->requests->preview($quotation, $saved['pack']);
        }

        return view('quotations.esign', [
            'quotation' => $quotation,
            'pack' => $presented,
            'title' => 'Prepare E-Sign Pack',
            'canPrepare' => auth()->user()?->hasPermission('quotes.create') === true,
            'sendOptions' => $options,
            'esignRequests' => $this->requests->history($quotation),
        ]);
    }

    public function store(Request $request, Quotation $quotation): RedirectResponse
    {
        $this->guard($quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);

        $validated = $request->validate([
            'ipid_ids' => ['nullable', 'array'],
            'ipid_ids.*' => ['string'],
            'include_sample' => ['nullable', 'boolean'],
        ]);

        $pack = $this->packs->save(
            $quotation,
            $request->user(),
            $validated['ipid_ids'] ?? [],
            (bool) ($validated['include_sample'] ?? false),
        );

        return redirect()
            ->route('quotations.esign.show', $quotation)
            ->with('status', 'Draft pack '.$pack->reference.' saved. Nothing was emailed or signed.');
    }

    public function request(Request $request, Quotation $quotation): RedirectResponse
    {
        $this->guard($quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);
        $validated = $request->validate([
            'recipient_email' => ['required', 'email', 'max:180'],
            'email_subject' => ['required', 'string', 'max:180'],
            'email_body' => ['required', 'string', 'max:8000'],
            'offered_customer_premium' => ['nullable', 'regex:/^\d+(\.\d{1,2})?$/'],
            'proposed_cover_start' => ['nullable', 'date'],
        ]);
        $pack = $this->packs->prepareRequest(
            $quotation,
            $request->user(),
            $validated['recipient_email'],
            $validated['email_subject'],
            $validated['email_body'],
            $validated['offered_customer_premium'] ?? null,
            $validated['proposed_cover_start'] ?? null,
        );
        $delivery = (string) $request->input('delivery', 'customer');
        abort_unless(in_array($delivery, ['customer', 'graph_test'], true), 404);

        if ($delivery === 'graph_test') {
            abort_unless(app()->environment('local'), 404);
            abort_unless($request->user()?->hasPermission('integrations.manage') === true, 403);

            try {
                $result = $this->requests->sendGraphTest($quotation, $pack, $request->user());
            } catch (ValidationException $exception) {
                return redirect()
                    ->route('quotations.show', $quotation)
                    ->withErrors($exception->errors())
                    ->with('esign_open', $pack->id);
            }

            return redirect()
                ->route('quotations.show', $quotation)
                ->with('status', 'Microsoft 365 accepted the TEST ONLY email for '.$pack->reference.'. Delivery is not confirmed. Open the localhost link on this computer. No verification code is required.')
                ->with('esign_open', $pack->id)
                ->with('signing_delivery', 'graph_test')
                ->with('signing_pack', $pack->id);
        }

        $preview = $this->requests->preview($quotation, $pack);
        $prepared = $this->packs->sampleAllowed()
            ? 'Quotation Proposal, Statement of Fact and Test IPID prepared for '.$pack->reference.'.'
            : 'Quotation Proposal and Statement of Fact prepared for '.$pack->reference.'. A genuine insurer IPID is required before a customer request can be sent.';

        if (! $preview['can_send']) {
            return redirect()
                ->route('quotations.show', $quotation)
                ->with('status', $prepared.' The signing request was not delivered. '.$preview['reason'])
                ->with('esign_open', $pack->id);
        }

        $result = $this->requests->send($quotation, $pack, $request->user());

        return redirect()
            ->route('quotations.show', $quotation)
            ->with('status', $prepared.' '.$this->acceptedStatus($result))
            ->with('esign_open', $pack->id)
            ->with('signing_delivery', $result['mode'])
            ->with('signing_pack', $pack->id);
    }

    public function link(Request $request, Quotation $quotation, ESignPack $pack): RedirectResponse
    {
        $this->guard($quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);
        abort_unless($pack->quotation_id === $quotation->id, 404);
        $issued = $this->signing->issue($pack, $request->user());

        return redirect()
            ->route('quotations.esign.show', $quotation)
            ->with('status', 'Signing link created for '.$pack->reference.'. Nothing was emailed.')
            ->with('signing_url', $issued['url'])
            ->with('signing_pack', $pack->id);
    }

    public function send(Request $request, Quotation $quotation, ESignPack $pack, CustomerOfferGate $offers): RedirectResponse
    {
        $this->guard($quotation);
        $offers->assertSettled($quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);
        abort_unless($pack->quotation_id === $quotation->id, 404);
        $request->validate([
            'confirm_recipient' => ['accepted'],
        ]);
        $result = $this->requests->send($quotation, $pack, $request->user());
        $redirect = redirect()
            ->route('quotations.esign.show', $quotation)
            ->with('status', $this->acceptedStatus($result, $pack->reference));

        if ($result['mode'] === 'test') {
            $redirect->with('signing_delivery', 'test')->with('signing_pack', $pack->id);
        }

        return $redirect;
    }

    public function resend(Request $request, Quotation $quotation, ESignPack $pack, CustomerOfferGate $offers): RedirectResponse
    {
        $this->guard($quotation);
        $offers->assertSettled($quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);
        abort_unless($pack->quotation_id === $quotation->id, 404);
        $result = $this->requests->resend($quotation, $pack, $request->user());

        $status = $result['message']->status === InsurerEmailStatus::AcceptedByMicrosoft365->value
            ? 'Microsoft 365 accepted the resent invitation for '.$pack->reference.'. Delivery is not confirmed.'
            : $this->acceptedStatus($result, $pack->reference);

        return redirect()
            ->route('quotations.esign.show', $quotation)
            ->with('status', $status)
            ->with('signing_delivery', $result['mode'])
            ->with('signing_pack', $pack->id);
    }

    public function revoke(Request $request, Quotation $quotation, ESignPack $pack): RedirectResponse
    {
        $this->guard($quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);
        abort_unless($pack->quotation_id === $quotation->id, 404);
        $this->signing->revoke($pack, $request->user());

        return redirect()
            ->route('quotations.esign.show', $quotation)
            ->with('status', 'The signing link for '.$pack->reference.' was revoked.');
    }

    /**
     * @param  array{message: EmailMessage, code: ?string, mode: string}  $result
     */
    private function acceptedStatus(array $result, ?string $reference = null): string
    {
        $for = $reference !== null ? ' for '.$reference : '';

        if ($result['message']->status === InsurerEmailStatus::AcceptedByMicrosoft365->value) {
            return 'Microsoft 365 accepted the signing request'.$for.'. Delivery is not confirmed.';
        }

        return $result['mode'] === 'live'
            ? 'The mail service accepted the signing request'.$for.'. Delivery is not confirmed.'
            : 'Test submitted'.$for.'. The application mailer recorded the signing link and did not deliver it.';
    }

    private function guard(Quotation $quotation): void
    {
        $this->authorize('view', $quotation);
        $quotation->loadMissing(['brand', 'product']);
        abort_unless($quotation->brand?->code === 'HBR' && $quotation->product?->code === 'private_car', 404);
    }
}
