<?php

namespace App\Services\Commercial;

use App\Models\InsurerQuoteOption;

/**
 * Separates the insurer's returned premium from the customer total.
 * IPT and insurer fees stay as returned. Only published local rules are added.
 */
class QuotedCustomerPrice
{
    public function __construct(private RuleResolver $rules) {}

    /**
     * @return array{applied: bool, insurer_premium: string, ipt: string, insurer_fees: string, broker_fees: string, discount: string, customer_total: string, note: string, lines: list<string>}
     */
    public function explain(InsurerQuoteOption $option): array
    {
        $blank = [
            'applied' => false,
            'insurer_premium' => $this->money($option->gross_premium),
            'ipt' => $this->money($option->ipt),
            'insurer_fees' => $this->money($option->fees),
            'broker_fees' => '0.00',
            'discount' => '0.00',
            'customer_total' => $this->money($option->total ?? $option->gross_premium),
            'note' => 'Commercial rules are not applied to a demonstration or test result.',
            'lines' => [],
        ];

        if (! in_array($option->result_source, ['uat', 'production'], true) || $option->gross_premium === null || $option->gross_premium === '') {
            return $blank;
        }

        $option->loadMissing('quoteVersion.quotation');
        $quotation = $option->quoteVersion?->quotation;

        if ($quotation === null) {
            return $blank;
        }

        $returned = $this->money($option->total ?? $option->gross_premium);
        $resolved = $this->rules->resolve(new RuleContext(
            brandId: (string) $quotation->brand_id,
            productId: $quotation->product_id,
            insurerId: $option->insurer_id,
            schemeId: $option->scheme_id,
            channel: $quotation->source === 'quote_buy' ? 'direct' : 'telephone',
            transactionType: 'new_business',
            sampleAmount: $returned,
        ));

        $brokerFees = '0.00';
        $lines = [];

        foreach ($resolved['fees'] as $fee) {
            if (! is_array($fee)) {
                continue;
            }

            $amount = $this->money($fee['amount'] ?? 0);
            $brokerFees = $this->money((float) $brokerFees + (float) $amount);
            $lines[] = (string) ($fee['name'] ?? 'Published fee').': '.$amount.'. '.(string) ($fee['reason'] ?? '');
        }

        $discount = '0.00';

        if (is_array($resolved['discount'] ?? null)) {
            $discount = $this->money($resolved['discount']['amount'] ?? 0);
            $lines[] = (string) ($resolved['discount']['name'] ?? 'Published discount').': '.$discount.'. The insurer premium is unchanged.';
        }

        foreach ($resolved['recorded'] ?? [] as $recorded) {
            if (is_array($recorded)) {
                $lines[] = (string) ($recorded['name'] ?? 'Recorded rule').': not deducted from the insurer premium.';
            }
        }

        foreach ($resolved['conflicts'] ?? [] as $conflict) {
            $lines[] = (string) $conflict;
        }

        $customer = $this->money(max(0, (float) $returned + (float) $brokerFees - (float) $discount));

        return [
            'applied' => true,
            'insurer_premium' => $returned,
            'ipt' => $this->money($option->ipt),
            'insurer_fees' => $this->money($option->fees),
            'broker_fees' => $brokerFees,
            'discount' => $discount,
            'customer_total' => $customer,
            'note' => 'IPT is the amount returned by the insurer and is not added again. The insurer premium is unchanged.',
            'lines' => $lines,
        ];
    }

    private function money(mixed $amount): string
    {
        return number_format(max(0, (float) $amount), 2, '.', '');
    }
}
