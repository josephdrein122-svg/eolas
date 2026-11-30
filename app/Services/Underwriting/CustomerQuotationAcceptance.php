<?php

namespace App\Services\Underwriting;

use App\Enums\InsurerOutcome;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\MailboxMessage;
use App\Models\Quotation;
use App\Models\UnderwriterResponse;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Services\Quotes\OfferedMotorQuote;
use App\Services\Sales\CustomerOfferGate;

/**
 * Reads the selected insurer quotation for customer acceptance.
 * This is not insurer confirmation, purchase, or cover binding.
 */
class CustomerQuotationAcceptance
{
    public function __construct(
        private QuotedCustomerPrice $prices,
        private CustomerOfferGate $offers,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function offer(Quotation $quotation): array
    {
        $quotation->loadMissing('currentSelection.option');
        $selection = $quotation->currentSelection;
        $empty = $this->blank();

        if (! $selection instanceof InsurerQuoteSelection || ! is_numeric($selection->annual_premium)) {
            return $empty;
        }

        $snapshot = is_array($selection->snapshot) ? $selection->snapshot : [];
        $response = $this->response($snapshot);
        $option = $selection->option;
        $offer = [
            'journey' => 'customer_quotation_acceptance',
            'selected' => true,
            'genuine' => false,
            'blocked' => false,
            'block_reason' => null,
            'insurer' => trim((string) $selection->insurer_name),
            'insurer_premium' => number_format((float) $selection->annual_premium, 2, '.', ''),
            'customer_premium' => null,
            'customer_premium_missing' => true,
            'excess' => is_numeric($selection->excess) ? number_format((float) $selection->excess, 2, '.', '') : null,
            'cover_start' => null,
            'insurer_reference' => $this->text($snapshot['quote_reference'] ?? $response?->underwriter_reference),
            'terms' => $this->text($response?->conditions),
            'selection_id' => $selection->id,
            'response_id' => $response?->id,
            'option_id' => $option?->id,
            'source' => $this->text($snapshot['source'] ?? null) ?? ($option instanceof InsurerQuoteOption ? 'rated' : 'recorded'),
        ];

        if ($selection->needsReview()) {
            return $this->block($offer, 'This premium is not a genuine insurer offer and cannot be sent for customer acceptance.');
        }

        if ($response instanceof UnderwriterResponse) {
            return $this->fromResponse($offer, $response);
        }

        if ($option instanceof InsurerQuoteOption) {
            return $this->fromOption($offer, $option);
        }

        return $this->block($offer, 'This premium is not a genuine insurer offer and cannot be sent for customer acceptance.');
    }

    /**
     * @param  array<string, mixed>  $offer
     */
    public function termsHash(array $offer): string
    {
        return hash('sha256', json_encode([
            'selection_id' => $offer['selection_id'] ?? null,
            'response_id' => $offer['response_id'] ?? null,
            'option_id' => $offer['option_id'] ?? null,
            'insurer' => $offer['insurer'] ?? null,
            'insurer_premium' => $offer['insurer_premium'] ?? null,
            'excess' => $offer['excess'] ?? null,
            'cover_start' => $offer['cover_start'] ?? null,
            'insurer_reference' => $offer['insurer_reference'] ?? null,
            'terms' => $offer['terms'] ?? null,
            'genuine' => $offer['genuine'] ?? false,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function response(array $snapshot): ?UnderwriterResponse
    {
        $id = $snapshot['response_id'] ?? null;

        if (! is_string($id) || $id === '') {
            return null;
        }

        return UnderwriterResponse::query()->find($id);
    }

    /**
     * @param  array<string, mixed>  $offer
     * @return array<string, mixed>
     */
    private function fromResponse(array $offer, UnderwriterResponse $response): array
    {
        if (! in_array($response->status, [UnderwriterSubmissionStatus::Quoted, UnderwriterSubmissionStatus::Accepted], true) || ! is_numeric($response->premium)) {
            return $this->block($offer, 'This premium is not a genuine insurer offer and cannot be sent for customer acceptance.');
        }

        $offer['insurer_premium'] = number_format((float) $response->premium, 2, '.', '');
        $offer['excess'] = is_numeric($response->total_excess) ? number_format((float) $response->total_excess, 2, '.', '') : $offer['excess'];
        $offer['insurer_reference'] = $this->text($response->underwriter_reference) ?? $offer['insurer_reference'];
        $offer['terms'] = $this->text($response->conditions);
        $offer['source'] = 'direct';

        if ($response->verification === 'agent_verified' || $this->unverifiedMailbox($response)) {
            return $this->block($offer, 'This quotation comes from an unverified insurer email and cannot be sent for customer acceptance.');
        }

        $offer['genuine'] = true;

        return $offer;
    }

    /**
     * @param  array<string, mixed>  $offer
     * @return array<string, mixed>
     */
    private function fromOption(array $offer, InsurerQuoteOption $option): array
    {
        $data = is_array($option->response_data) ? $option->response_data : [];
        $indicative = ($data['firmness'] ?? null) === 'indicative'
            || ! in_array($option->result_source, ['uat', 'production'], true)
            || $option->outcome !== InsurerOutcome::Quoted
            || ! OfferedMotorQuote::allows($option);

        if ($indicative) {
            return $this->block($offer, 'This quotation is indicative or historical and cannot be sent for customer acceptance.');
        }

        if ($this->offers->unresolved($option)) {
            return $this->block($offer, 'This quotation cannot be accepted yet.');
        }

        $price = $this->prices->explain($option);
        $offer['source'] = (string) $option->result_source;
        $offer['genuine'] = true;

        if (is_numeric($option->gross_premium)) {
            $offer['insurer_premium'] = number_format((float) $option->gross_premium, 2, '.', '');
        }

        if (($price['applied'] ?? false) === true && $price['customer_total'] !== '') {
            $offer['customer_premium'] = $price['customer_total'];
            $offer['customer_premium_missing'] = false;
        }

        return $offer;
    }

    private function unverifiedMailbox(UnderwriterResponse $response): bool
    {
        if ($response->mailbox_message_id === null) {
            return false;
        }

        $message = MailboxMessage::query()->find($response->mailbox_message_id);

        return ! $message instanceof MailboxMessage || ! $message->senderIsVerified();
    }

    /**
     * @param  array<string, mixed>  $offer
     * @return array<string, mixed>
     */
    private function block(array $offer, string $reason): array
    {
        $offer['genuine'] = false;
        $offer['blocked'] = true;
        $offer['block_reason'] = $reason;

        return $offer;
    }

    /**
     * @return array<string, mixed>
     */
    private function blank(): array
    {
        return [
            'journey' => null,
            'selected' => false,
            'genuine' => false,
            'blocked' => false,
            'block_reason' => null,
            'insurer' => null,
            'insurer_premium' => null,
            'customer_premium' => null,
            'customer_premium_missing' => false,
            'excess' => null,
            'cover_start' => null,
            'insurer_reference' => null,
            'terms' => null,
            'selection_id' => null,
            'response_id' => null,
            'option_id' => null,
            'source' => null,
        ];
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
