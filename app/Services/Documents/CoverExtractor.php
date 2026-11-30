<?php

namespace App\Services\Documents;

use App\Models\CoverStatement;
use App\Models\ProviderSchemeDocument;

class CoverExtractor
{
    /** @var array<string, string> */
    public const FEATURES = [
        'benefits' => 'main benefits',
        'exclusions' => 'exclusion',
        'compulsory_excess' => 'compulsory excess',
        'voluntary_excess' => 'voluntary excess',
        'windscreen' => 'windscreen',
        'courtesy_car' => 'courtesy car',
        'driving_other_cars' => 'driving other cars',
        'permitted_drivers' => 'permitted driver',
        'business_use' => 'business use',
        'territorial_limits' => 'territorial',
        'breakdown' => 'breakdown',
        'legal_expenses' => 'legal expenses',
        'conditions' => 'condition',
    ];

    public function extract(ProviderSchemeDocument $document): int
    {
        $document->coverStatements()->where('review_status', 'pending')->delete();
        $text = trim((string) $document->excerpt);

        if ($text === '') {
            return 0;
        }

        $sentences = preg_split('/(?<=[.!?])\s+/u', $text) ?: [];
        $created = 0;

        foreach (self::FEATURES as $feature => $needle) {
            $match = null;
            $index = 0;

            foreach ($sentences as $position => $sentence) {
                if (stripos($sentence, $needle) !== false) {
                    $match = trim($sentence);
                    $index = $position + 1;
                    break;
                }
            }

            if ($match === null) {
                continue;
            }

            $verdict = $this->verdict($match);
            CoverStatement::query()->create([
                'brand_id' => $document->brand_id,
                'provider_scheme_document_id' => $document->id,
                'feature' => $feature,
                'verdict' => $verdict,
                'statement' => $verdict === 'not_verified'
                    ? 'Not verified from the available documentation.'
                    : $match,
                'source_label' => $document->name.' · sentence '.$index,
                'review_status' => 'pending',
            ]);
            $created++;
        }

        return $created;
    }

    private function verdict(string $sentence): string
    {
        $lower = strtolower($sentence);

        if (preg_match('/\b(not included|does not include|is not covered|excluded|exclusion applies)\b/', $lower) === 1) {
            return 'not_included';
        }

        if (preg_match('/\b(included|is covered|cover includes|we will cover|optional)\b/', $lower) === 1) {
            return str_contains($lower, 'optional') || str_contains($lower, 'if you') ? 'conditional' : 'verified';
        }

        return 'not_verified';
    }
}
