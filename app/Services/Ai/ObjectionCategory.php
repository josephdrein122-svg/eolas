<?php

namespace App\Services\Ai;

/**
 * Local classification of an agent's typed objection. Only the category leaves Eòlas.
 */
class ObjectionCategory
{
    /**
     * @var array<string, array{label: string, use: list<string>}>
     */
    public const CATEGORIES = [
        'premium_too_expensive' => [
            'label' => 'Premium too expensive',
            'use' => ['premium', 'alternatives', 'discount_authority'],
        ],
        'cheaper_competitor' => [
            'label' => 'Cheaper competitor quotation',
            'use' => ['premium', 'alternatives'],
        ],
        'renewal_increase' => [
            'label' => 'Renewal increase',
            'use' => ['premium', 'status'],
        ],
        'high_compulsory_excess' => [
            'label' => 'High compulsory excess',
            'use' => ['compulsory_excess'],
        ],
        'high_voluntary_excess' => [
            'label' => 'High voluntary excess',
            'use' => ['voluntary_excess'],
        ],
        'high_excess' => [
            'label' => 'High excess',
            'use' => ['compulsory_excess', 'voluntary_excess'],
        ],
        'broker_fee' => [
            'label' => 'Broker fee objection',
            'use' => ['broker_fee', 'discount_authority'],
        ],
        'cover_differences' => [
            'label' => 'Cover differences',
            'use' => ['cover_type', 'conditions', 'exclusions', 'alternatives'],
        ],
        'needs_time' => [
            'label' => 'Customer needs time to decide',
            'use' => ['status'],
        ],
        'questions_exclusion' => [
            'label' => 'Customer questions an exclusion',
            'use' => ['exclusions', 'conditions', 'cover_type'],
        ],
        'unavailable_discount' => [
            'label' => 'Customer wants an unavailable discount',
            'use' => ['discount_authority', 'premium'],
        ],
        'other' => [
            'label' => 'Other stored comparison',
            'use' => ['premium', 'status'],
        ],
    ];

    /**
     * @return list<string>
     */
    public static function slugs(): array
    {
        return array_keys(self::CATEGORIES);
    }

    public static function label(string $category): string
    {
        return self::CATEGORIES[$category]['label'] ?? 'Other stored comparison';
    }

    public static function classify(string $objection): string
    {
        $text = strtolower($objection);

        return match (true) {
            str_contains($text, 'exclu') || str_contains($text, 'not covered') => 'questions_exclusion',
            str_contains($text, 'cheap') || str_contains($text, 'competitor') || str_contains($text, 'elsewhere') || str_contains($text, 'another broker') || str_contains($text, 'another quote') => 'cheaper_competitor',
            str_contains($text, 'fee') => 'broker_fee',
            str_contains($text, 'discount') || str_contains($text, 'reduc') => 'unavailable_discount',
            str_contains($text, 'voluntary') && str_contains($text, 'excess') => 'high_voluntary_excess',
            (str_contains($text, 'compulsory') || str_contains($text, 'mandatory')) && str_contains($text, 'excess') => 'high_compulsory_excess',
            str_contains($text, 'excess') => 'high_excess',
            str_contains($text, 'renewal') || str_contains($text, 'gone up') || str_contains($text, 'increased') => 'renewal_increase',
            str_contains($text, 'cover') || str_contains($text, 'benefit') => 'cover_differences',
            str_contains($text, 'think') || str_contains($text, 'decide') || str_contains($text, 'time') || str_contains($text, 'call back') || str_contains($text, 'callback') => 'needs_time',
            str_contains($text, 'price') || str_contains($text, 'premium') || str_contains($text, 'expensive') || str_contains($text, 'too much') || str_contains($text, 'too high') => 'premium_too_expensive',
            default => 'other',
        };
    }

    /**
     * @return array{category: string, label: string, use: list<string>}
     */
    public static function details(string $objection): array
    {
        $category = self::classify($objection);

        return [
            'category' => $category,
            'label' => self::label($category),
            'use' => self::CATEGORIES[$category]['use'],
        ];
    }

    public static function question(string $category): string
    {
        return match ($category) {
            'premium_too_expensive' => 'Is it the overall price, the broker fee, or the excess that feels too high?',
            'cheaper_competitor' => 'Which insurer was that with, and was the cover the same?',
            'renewal_increase' => 'Which previous price are you comparing this with?',
            'high_compulsory_excess' => 'Is the compulsory excess the part you would like me to look at first?',
            'high_voluntary_excess' => 'Would you like me to talk through the voluntary excess that is stored?',
            'high_excess' => 'Are you thinking of the compulsory excess, or the voluntary excess?',
            'broker_fee' => 'Is it the broker fee you would like me to explain, or the insurer premium?',
            'cover_differences' => 'Which part of the cover looks different from what you were expecting?',
            'needs_time' => 'When would be a good time for me to call you back?',
            'questions_exclusion' => 'Which part of the cover are you unsure about?',
            'unavailable_discount' => 'Would it help to look at the stored total, or at another option already on the quotation?',
            default => 'What would you like me to compare this with?',
        };
    }

    public static function caution(string $category): string
    {
        return match ($category) {
            'unavailable_discount', 'broker_fee' => 'Do not offer a discount or a fee reduction that is not published below.',
            'questions_exclusion', 'cover_differences' => 'Do not describe a benefit or an exclusion that is not stored on the quotation.',
            'cheaper_competitor', 'premium_too_expensive', 'renewal_increase' => 'Do not invent a premium or agree a competitor price that is not stored.',
            'high_compulsory_excess', 'high_voluntary_excess', 'high_excess' => 'Do not quote an excess that is not stored.',
            'needs_time' => 'Do not offer a discount because the customer wants time to decide.',
            default => 'Do not invent a price, a benefit, or a discount.',
        };
    }
}
