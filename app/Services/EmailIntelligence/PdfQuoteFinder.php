<?php

namespace App\Services\EmailIntelligence;

/**
 * Finds labelled amounts in PDF text. An unlabelled amount is not an annual premium.
 */
class PdfQuoteFinder
{
    public function __construct(private PdfTextExtractor $extractor) {}

    /**
     * @return array{scanned: bool, candidates: list<array{kind: string, amount: string, page: int, excerpt: string, attachment: string}>}
     */
    public function inspect(string $name, string $binary): array
    {
        $extracted = $this->extractor->extract($binary);
        $candidates = [];

        foreach ($extracted['pages'] as $page) {
            foreach ($this->amounts($page['text'], (int) $page['number'], $name) as $candidate) {
                $candidates[] = $candidate;
            }
        }

        return ['scanned' => $extracted['scanned'], 'candidates' => $candidates];
    }

    /**
     * @return list<array{kind: string, amount: string, page: int, excerpt: string, attachment: string}>
     */
    private function amounts(string $text, int $page, string $name): array
    {
        $found = [];

        if (preg_match_all('/[^.\n]{0,80}£\s*([0-9][0-9,]*(?:\.\d{2})?)/u', $text, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }

        foreach ($matches[0] as $index => $full) {
            $sentence = trim(preg_replace('/\s+/', ' ', (string) $full[0]) ?? '');
            $amount = $this->money((string) $matches[1][$index][0]);

            if ($amount === null) {
                continue;
            }

            $kind = $this->kind($sentence);

            if ($kind === null) {
                continue;
            }

            $found[] = [
                'kind' => $kind,
                'amount' => $amount,
                'page' => $page,
                'excerpt' => mb_substr($sentence, 0, 180),
                'attachment' => $name,
            ];
        }

        return $found;
    }

    private function kind(string $sentence): ?string
    {
        $lower = strtolower($sentence);

        if (preg_match('/instalment|per month|monthly|vehicle value|worth|market value/i', $lower) === 1) {
            return str_contains($lower, 'month') || str_contains($lower, 'instal') ? 'instalment' : 'vehicle';
        }

        if (str_contains($lower, 'excess')) {
            return 'excess';
        }

        if (str_contains($lower, 'ipt') && ! str_contains($lower, 'premium')) {
            return 'ipt';
        }

        if (preg_match('/annual premium|premium payable|total premium|our premium|premium including|gross premium/i', $lower) === 1) {
            return 'annual';
        }

        return null;
    }

    private function money(string $amount): ?string
    {
        $normalised = str_replace(',', '', $amount);

        if (! is_numeric($normalised)) {
            return null;
        }

        $value = (float) $normalised;

        if ($value <= 1 || $value === 9999.0) {
            return null;
        }

        return number_format($value, 2, '.', '');
    }
}
