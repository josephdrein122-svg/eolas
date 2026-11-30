<?php

namespace App\Integrations\OpenGi;

use App\Models\HostedQuoteList;
use App\Models\HostedQuoteValue;
use App\Models\OpenGiProspectTest;
use App\Models\Scopes\BrandScope;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Sends one diagnostic create-apm prospect through the working transport.
 *
 * The test is stored separately from customers, quotations, and policies.
 */
class OpenGiProspectTestService
{
    public function __construct(
        private OpenGiInterchangeMessage $messages,
        private OpenGiInterchangeTransport $transport,
        private OpenGiInterchangeService $interchange,
    ) {}

    /**
     * @return array<string, string>
     */
    public function defaults(): array
    {
        return [
            'title' => 'Mr',
            'first_name' => 'Adrian',
            'surname' => 'Testbridge',
            'date_of_birth' => '01/01/1980',
            'email' => 'adrian.testbridge@example.com',
            'telephone' => '07700900123',
            'address_line_1' => '1 Example Street',
            'address_line_2' => '',
            'town' => 'Exampletown',
            'county' => '',
            'postcode' => 'ZZ99 9ZZ',
            'registration' => 'TESTREG',
            'cover_date' => '01/12/2026',
            'private_mileage' => '5000',
            'business_mileage' => '',
            'ncb_years' => '5',
            'ncb_type' => 'PC',
            'owner' => 'P',
            'keeper' => 'P',
            'insurer' => '',
        ];
    }

    /**
     * @return array<string, list<array{code: string, label: string}>>
     */
    public function options(): array
    {
        return [
            'title' => $this->codes('uQRTL'),
            'ncb_type' => $this->codes('UQR44'),
            'owner' => $this->codes('UQR08'),
            'keeper' => $this->codes('UQR08'),
        ];
    }

    /**
     * @return Collection<int, OpenGiProspectTest>
     */
    public function history(): Collection
    {
        return OpenGiProspectTest::query()->latest()->limit(5)->get();
    }

    public function unknown(): ?OpenGiProspectTest
    {
        return OpenGiProspectTest::query()->where('state', 'unknown')->latest()->first();
    }

    /**
     * @param  array<string, string>  $input
     * @return array{xml: string, notes: list<string>, missing: list<string>}
     */
    public function preview(array $input): array
    {
        $message = $this->messages->prospect($input);

        return [
            'xml' => $message['xml'],
            'notes' => $message['notes'],
            'missing' => $message['missing'],
        ];
    }

    /**
     * @param  array<string, string>  $input
     */
    public function send(array $input, User $user, string $token): OpenGiProspectTest
    {
        $existing = OpenGiProspectTest::query()->where('submission_token', $token)->first();

        if ($existing instanceof OpenGiProspectTest) {
            return $existing;
        }

        $unknown = $this->unknown();

        if ($unknown instanceof OpenGiProspectTest) {
            throw ValidationException::withMessages([
                'open_gi' => 'An earlier test did not finish. Reconcile it before sending another prospect. No request was sent.',
            ]);
        }

        $message = $this->messages->prospect($input);
        $readiness = $this->interchange->readiness();

        if ($message['missing'] !== [] || $readiness['ready'] !== true || ($readiness['branch'] ?? '') !== '1') {
            $reasons = $message['missing'];

            if ($readiness['ready'] !== true) {
                $reasons[] = 'Transmission is not authorised. No Open GI request was sent.';
            }

            if (($readiness['branch'] ?? '') !== '1') {
                $reasons[] = 'Transmission is limited to Open GI test branch 1.';
            }

            throw ValidationException::withMessages([
                'open_gi' => implode(' ', array_unique($reasons)),
            ]);
        }

        try {
            $test = OpenGiProspectTest::query()->create([
                'submission_token' => $token,
                'state' => 'pending',
                'customer_name' => trim($input['first_name'].' '.$input['surname']),
                'request_xml' => $message['xml'],
                'initiated_by' => $user->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            return OpenGiProspectTest::query()->where('submission_token', $token)->firstOrFail();
        }

        try {
            $body = $this->transport->processMessage($message['envelope']);
        } catch (OpenGiInterchangeTimeout) {
            $test->update([
                'state' => 'unknown',
                'message' => 'Transfer outcome unknown — requires reconciliation. It was not sent again.',
            ]);

            return $test->refresh();
        } catch (OpenGiInterchangeException $exception) {
            $test->update([
                'state' => 'failed',
                'message' => $exception->getMessage(),
            ]);

            return $test->refresh();
        }

        $parsed = OpenGiInterchangeResponse::parse($body);
        $diagnostics = OpenGiInterchangeResponse::diagnostics($body);
        $confirmed = $parsed->outcome === 'confirmed' && is_string($parsed->reference) && $parsed->reference !== '';
        $test->update([
            'state' => $confirmed ? 'confirmed' : ($parsed->outcome === 'unknown' ? 'unknown' : 'failed'),
            'result' => $diagnostics['result'],
            'broker_reference' => $confirmed ? $parsed->reference : null,
            'policy_reference' => $confirmed ? $parsed->policyReference : null,
            'message' => $confirmed ? 'Prospect created successfully' : $parsed->message,
            'response_xml' => $this->messages->redact($body),
            'errors' => [
                'errors' => $diagnostics['errors'],
                'warnings' => $diagnostics['warnings'],
            ],
        ]);

        return $test->refresh();
    }

    public function reconcile(OpenGiProspectTest $test): void
    {
        if ($test->state !== 'unknown') {
            return;
        }

        $test->update([
            'state' => 'reconciled',
            'message' => 'Reconciled without another Open GI request.',
        ]);
    }

    /**
     * @return list<array{code: string, label: string}>
     */
    private function codes(string $listName): array
    {
        $listIds = HostedQuoteList::query()
            ->withoutGlobalScope(BrandScope::class)
            ->where('list_name', $listName)
            ->where('fetch_status', 'success')
            ->pluck('id');

        return HostedQuoteValue::query()
            ->whereIn('hosted_quote_list_id', $listIds)
            ->where('vt_code', '!=', '')
            ->orderBy('vt_code')
            ->get(['vt_code', 'vt_description'])
            ->unique('vt_code')
            ->map(fn (HostedQuoteValue $value): array => [
                'code' => $value->vt_code,
                'label' => filled($value->vt_description) ? $value->vt_description.' ('.$value->vt_code.')' : $value->vt_code,
            ])
            ->values()
            ->all();
    }
}
