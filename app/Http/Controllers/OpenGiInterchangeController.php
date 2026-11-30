<?php

namespace App\Http\Controllers;

use App\Integrations\OpenGi\OpenGiInterchangeService;
use App\Models\OpenGiFieldCheck;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class OpenGiInterchangeController extends Controller
{
    public function show(OpenGiInterchangeService $interchange): View
    {
        abort_unless(auth()->user()->hasPermission('integrations.view'), 403);

        return view('integrations.open-gi', [
            'readiness' => $interchange->readiness(),
        ]);
    }

    public function store(Request $request, Quotation $quotation, OpenGiInterchangeService $transfers): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);
        $quotation->loadMissing('product');
        abort_unless(in_array($quotation->product?->code, ['private_car', 'taxi'], true), 404);

        $validated = $request->validate([
            'kind' => ['required', 'in:selected_insurer,no_insurer'],
            'confirmed' => ['required', 'accepted'],
        ], [
            'confirmed.required' => 'Please confirm that you wish to send this prospect to Open GI.',
            'confirmed.accepted' => 'Please confirm that you wish to send this prospect to Open GI.',
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $result = $transfers->transmit($quotation, $user, $validated['kind']);

        if ($result['outcome'] === 'confirmed') {
            return redirect()
                ->route('quotations.show', $quotation)
                ->with('status', 'Prospect created in Open GI. Broker reference '.$quotation->refresh()->provider_broker_reference.'.');
        }

        throw ValidationException::withMessages([
            'open_gi' => $result['message'],
        ]);
    }

    public function previewProbe(Request $request, Quotation $quotation, OpenGiInterchangeService $transfers): RedirectResponse
    {
        $this->uatQuotation($request, $quotation);

        if ($request->boolean('comprehensive') !== true) {
            abort_unless($request->user()?->hasPermission('integrations.open-gi-uat') === true, 403);
        }

        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $choice = $this->uatChoice($request);
        $probe = $transfers->previewProbe($quotation, $choice['frames'], $choice['fields'], $choice['include_unverified'], $choice['exclude']);
        $preview = $transfers->rememberPreview($quotation, $user, $probe);
        $stored = ['preview_id' => $preview->id, 'quotation_id' => $quotation->id] + $probe;
        session(['open_gi_comprehensive' => $stored]);

        return redirect()
            ->to(route('quotations.show', $quotation).'#open-gi-transfer')
            ->with('open_gi_uat', $stored);
    }

    public function transmitProbe(Request $request, Quotation $quotation, OpenGiInterchangeService $transfers): RedirectResponse
    {
        $this->uatQuotation($request, $quotation);
        $request->validate([
            'confirmed' => ['required', 'accepted'],
            'preview_id' => ['sometimes', 'string'],
        ], [
            'confirmed.required' => 'Confirm that this comprehensive Open GI transfer should be sent. Nothing was sent.',
            'confirmed.accepted' => 'Confirm that this comprehensive Open GI transfer should be sent. Nothing was sent.',
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $stored = session('open_gi_comprehensive');
        $resolved = $transfers->findPreview($quotation, $user, $request->input('preview_id'), is_array($stored) ? $stored : null);

        if (isset($resolved['message'])) {
            throw ValidationException::withMessages([
                'open_gi_uat' => $resolved['message'],
            ]);
        }

        $result = $transfers->transmitStored($quotation, $user, $resolved['preview']);

        if ($result['outcome'] === 'confirmed') {
            session()->forget('open_gi_comprehensive');

            return redirect()
                ->to(route('quotations.show', $quotation).'#open-gi-transfer')
                ->with('status', 'Prospect created in Open GI. An accepted response does not confirm that each additional field was stored. Check the Open GI record before marking a field verified. Broker reference '.$quotation->refresh()->provider_broker_reference.'.');
        }

        throw ValidationException::withMessages([
            'open_gi_uat' => $result['message'],
        ]);
    }

    public function verifyProbe(Request $request, Quotation $quotation): RedirectResponse
    {
        $this->uatQuotation($request, $quotation);
        $validated = $request->validate([
            'checks' => ['required', 'array', 'min:1'],
            'checks.*' => ['string'],
            'confirmed_record' => ['required', 'accepted'],
        ], [
            'confirmed_record.required' => 'Confirm that you have checked the Open GI record. Nothing was marked verified.',
            'confirmed_record.accepted' => 'Confirm that you have checked the Open GI record. Nothing was marked verified.',
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $updated = OpenGiFieldCheck::query()
            ->where('quotation_id', $quotation->id)
            ->whereIn('id', $validated['checks'])
            ->where('api_state', 'accepted_response')
            ->whereNull('verified_at')
            ->update([
                'verified_at' => now(),
                'verified_by' => $user->id,
                'note' => 'Checked on the Open GI record after the accepted response.',
            ]);

        return redirect()
            ->route('quotations.panel', ['quotation' => $quotation, 'panel' => 'opengi'])
            ->with('status', $updated === 0
                ? 'No field was marked verified. Only a field from an accepted response can be verified after the Open GI record has been checked.'
                : $updated.' field'.($updated === 1 ? '' : 's').' marked verified from the Open GI record.');
    }

    private function uatQuotation(Request $request, Quotation $quotation): void
    {
        $this->authorize('view', $quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);
        $quotation->loadMissing('product');
        abort_unless(in_array($quotation->product?->code, ['private_car', 'taxi'], true), 404);
    }

    /**
     * @return array{frames: list<string>, fields: list<string>, exclude: list<string>, include_unverified: bool}
     */
    private function uatChoice(Request $request): array
    {
        $validated = $request->validate([
            'comprehensive' => ['sometimes', 'boolean'],
            'include_unverified' => ['sometimes', 'boolean'],
            'frames' => ['sometimes', 'array'],
            'frames.*' => ['in:PC,CF,NEGX,EC'],
            'fields' => ['sometimes', 'array'],
            'fields.*' => ['regex:/^(PC|CF|NEGX|EC)\/[A-Za-z0-9.-]+$/'],
            'preview_id' => ['sometimes', 'string'],
            'exclude' => ['sometimes', 'array'],
            'exclude.*' => ['regex:/^(PC|CF|NEGX|EC)\/[A-Za-z0-9.-]+$/'],
        ]);

        if ($request->boolean('comprehensive')) {
            return [
                'frames' => ['PC', 'CF', 'NEGX', 'EC'],
                'fields' => [],
                'exclude' => array_values(array_unique(array_merge(
                    ['CF/years.ncb'],
                    $validated['exclude'] ?? [],
                ))),
                'include_unverified' => true,
            ];
        }

        return [
            'frames' => array_values($validated['frames'] ?? []),
            'fields' => array_values($validated['fields'] ?? []),
            'exclude' => array_values($validated['exclude'] ?? []),
            'include_unverified' => $request->boolean('include_unverified'),
        ];
    }
}
