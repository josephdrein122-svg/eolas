<?php

namespace App\Support;

use App\Models\BrandSetting;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Context;

class PaymentTerms
{
    public function __construct(
        public int $depositPercent = 20,
        public int $instalmentCount = 10,
        public string $feePercent = '10.00',
        public string $extraFee = '0.00',
        public string $salesScript = '',
        public string $directDebitScript = '',
    ) {}

    public static function defaults(): self
    {
        return new self(
            salesScript: 'Demonstration script. Confirm the price, the excess, and what the customer is buying. Say that this payment screen is a simulation: it does not take a card payment and it does not start cover. Replace this with the firm’s approved wording before it is read to a customer.',
            directDebitScript: 'Demonstration direct debit script. Explain the deposit, how many monthly payments will be collected, and the total amount payable. Replace this with the firm’s approved direct debit wording before it is read to a customer.',
        );
    }

    public static function forBrand(?string $brandId = null): self
    {
        $brandId ??= Context::get('brand_id');
        $defaults = self::defaults();

        if (! is_string($brandId) || $brandId === '') {
            return $defaults;
        }

        $stored = BrandSetting::query()->where('brand_id', $brandId)->where('key', 'payment.terms')->value('value');

        if (! is_array($stored)) {
            return $defaults;
        }

        return new self(
            depositPercent: max(0, min(100, (int) ($stored['deposit_percent'] ?? $defaults->depositPercent))),
            instalmentCount: max(1, min(12, (int) ($stored['instalment_count'] ?? $defaults->instalmentCount))),
            feePercent: Money::of($stored['fee_percent'] ?? $defaults->feePercent) ?? $defaults->feePercent,
            extraFee: Money::of($stored['extra_fee'] ?? $defaults->extraFee) ?? $defaults->extraFee,
            salesScript: is_string($stored['sales_script'] ?? null) && $stored['sales_script'] !== '' ? $stored['sales_script'] : $defaults->salesScript,
            directDebitScript: is_string($stored['direct_debit_script'] ?? null) && $stored['direct_debit_script'] !== '' ? $stored['direct_debit_script'] : $defaults->directDebitScript,
        );
    }

    public static function canManage(User $user): bool
    {
        if ($user->hasPermission('settings.manage')) {
            return true;
        }

        return $user->roles()->whereIn('slug', ['branch-manager', 'sales-manager'])->exists();
    }

    /**
     * @return array{deposit: string, instalment: string, count: int, fee: string, extra: string, total: string}
     */
    public function monthly(string $annual): array
    {
        $annualAmount = BigDecimal::of($annual);
        $deposit = $annualAmount->multipliedBy($this->depositPercent)->dividedBy(100, 2, RoundingMode::HalfUp);
        $extra = BigDecimal::of($this->extraFee);
        $balance = $annualAmount->minus($deposit);
        $fee = $balance->multipliedBy($this->feePercent)->dividedBy(100, 2, RoundingMode::HalfUp);
        $financed = $balance->plus($fee);
        $count = max(1, $this->instalmentCount);
        $instalment = $financed->dividedBy($count, 2, RoundingMode::HalfUp);
        $total = $deposit->plus($extra)->plus($instalment->multipliedBy($count));

        return [
            'deposit' => (string) $deposit->toScale(2, RoundingMode::HalfUp),
            'instalment' => (string) $instalment->toScale(2, RoundingMode::HalfUp),
            'count' => $count,
            'fee' => (string) $fee->toScale(2, RoundingMode::HalfUp),
            'extra' => (string) $extra->toScale(2, RoundingMode::HalfUp),
            'total' => (string) $total->toScale(2, RoundingMode::HalfUp),
        ];
    }

    public function annualTotal(string $annual): string
    {
        return Money::sum($annual, $this->extraFee);
    }

    /**
     * @param  array{deposit_percent: int, instalment_count: int, fee_percent: string, extra_fee: string, sales_script: string, direct_debit_script: string}  $data
     */
    public static function store(string $brandId, array $data): void
    {
        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $brandId, 'key' => 'payment.terms'],
            ['value' => [
                'deposit_percent' => (int) $data['deposit_percent'],
                'instalment_count' => (int) $data['instalment_count'],
                'fee_percent' => Money::of($data['fee_percent']) ?? '0.00',
                'extra_fee' => Money::of($data['extra_fee']) ?? '0.00',
                'sales_script' => $data['sales_script'],
                'direct_debit_script' => $data['direct_debit_script'],
            ]],
        );
    }
}
