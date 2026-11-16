<?php

namespace Tests\Unit;

use App\Services\Ai\ObjectionCategory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ObjectionCategoryTest extends TestCase
{
    #[DataProvider('objections')]
    public function test_an_objection_is_classified_locally(string $objection, string $category): void
    {
        $details = ObjectionCategory::details($objection);

        $this->assertSame($category, $details['category']);
        $this->assertSame(ObjectionCategory::label($category), $details['label']);
        $this->assertStringNotContainsString($objection, json_encode($details));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function objections(): array
    {
        return [
            'premium' => ['The premium is too expensive.', 'premium_too_expensive'],
            'competitor' => ['I found a cheaper quote elsewhere.', 'cheaper_competitor'],
            'renewal' => ['The renewal has gone up.', 'renewal_increase'],
            'compulsory' => ['The compulsory excess is too high.', 'high_compulsory_excess'],
            'voluntary' => ['The voluntary excess is high.', 'high_voluntary_excess'],
            'excess' => ['The excess is too high.', 'high_excess'],
            'fee' => ['The broker fee is too much.', 'broker_fee'],
            'cover' => ['The cover is different.', 'cover_differences'],
            'time' => ['I need time to decide.', 'needs_time'],
            'exclusion' => ['What does this exclusion mean?', 'questions_exclusion'],
            'exclude' => ['Does this policy exclude driving other cars?', 'questions_exclusion'],
            'discount' => ['Can you give me a discount?', 'unavailable_discount'],
        ];
    }
}
