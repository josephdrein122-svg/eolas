<?php

namespace App\Services\EmailIntelligence;

/**
 * Reads an underwriter's own words. A price the broker asked for is not an offer.
 */
class CorrespondenceInterpreter
{
    /**
     * @return array{
     *     outcome: string,
     *     premium: ?string,
     *     compulsory_excess: ?string,
     *     voluntary_excess: ?string,
     *     vehicle_value: ?string,
     *     sporting_profession: ?string,
     *     product_code: ?string,
     *     confidence: string,
     *     excerpt: ?string
     * }
     */
    public function interpret(string $subject, string $body): array
    {
        $text = trim($subject."\n".$body);
        $profession = $this->profession($text);
        $product = $this->product($text);
        $vehicleValue = $this->amountAfter($text, '/\bworth\b[^£\n]{0,24}£\s*([0-9][0-9,]*(?:\.\d{2})?)/i');
        $compulsory = $this->amountAfter($text, '/compulsory excess(?: of| is|:)?\s*£\s*([0-9][0-9,]*(?:\.\d{2})?)/i');
        $voluntary = $this->amountAfter($text, '/voluntary excess(?: of| is|:)?\s*£\s*([0-9][0-9,]*(?:\.\d{2})?)/i');
        $offers = $this->offers($text);
        $declined = preg_match('/\b(?:unable to quote|unable to offer|we decline|cannot offer|not able to quote|outside of our appetite)\b/i', $text) === 1;
        $referred = preg_match('/\b(?:has been referred|referred to underwriting|case is referred)\b/i', $text) === 1;
        $information = preg_match('/\b(?:please provide|please send|further information|more information required)\b/i', $text) === 1;
        $revised = preg_match('/\b(?:revised premium|revised quote|revised our)\b/i', $subject.' '.$text) === 1;

        $result = [
            'outcome' => 'unrelated',
            'premium' => null,
            'compulsory_excess' => $compulsory,
            'voluntary_excess' => $voluntary,
            'vehicle_value' => $vehicleValue,
            'sporting_profession' => $profession,
            'product_code' => $product,
            'vehicle' => $this->labelled($text, 'Vehicle'),
            'driver_age' => $this->age($text),
            'ncb_years' => $this->ncb($text),
            'annual_mileage' => $this->mileage($text),
            'cover_type' => $this->cover($text),
            'business_use' => $this->yesNo($text, 'Business use'),
            'claims' => $this->yesNo($text, 'Claims'),
            'convictions' => $this->yesNo($text, 'Convictions'),
            'driving_experience' => $this->experience($text),
            'location_area' => $this->location($text),
            'exclusions' => $this->labelled($text, 'Exclusions'),
            'confidence' => 'review',
            'excerpt' => null,
        ];

        if (count($offers) > 1) {
            $result['outcome'] = 'unrelated';
            $result['excerpt'] = 'More than one offered amount was found, so none was stored as the premium.';

            return $result;
        }

        if (count($offers) === 1 && $declined) {
            $result['excerpt'] = 'The message both offers an amount and declines, so the amount was not stored.';

            return $result;
        }

        if (count($offers) === 1) {
            $result['outcome'] = $revised ? 'revised' : 'quoted';
            $result['premium'] = $offers[0]['amount'];
            $result['excerpt'] = $offers[0]['excerpt'];
            $result['confidence'] = 'high';

            return $result;
        }

        if ($declined) {
            $result['outcome'] = 'declined';
            $result['confidence'] = 'high';
            $result['excerpt'] = 'The underwriter declined to quote.';

            return $result;
        }

        if ($referred) {
            $result['outcome'] = 'referred';
            $result['confidence'] = 'high';
            $result['excerpt'] = 'The underwriter referred the risk.';

            return $result;
        }

        if ($information) {
            $result['outcome'] = 'information';
            $result['confidence'] = 'high';
            $result['excerpt'] = 'The underwriter asked for more information.';

            return $result;
        }

        return $result;
    }

    /**
     * @return list<array{amount: string, excerpt: string}>
     */
    private function offers(string $text): array
    {
        $patterns = [
            '/\b(?:i can offer|we can offer|pleased to quote|pleased to offer|our premium is|annual premium(?: is| of)?)\b[^.\n]{0,80}£\s*([0-9][0-9,]*(?:\.\d{2})?)/i',
            '/(?<!target )(?<!target)\bpremium of\b[^.\n]{0,40}£\s*([0-9][0-9,]*(?:\.\d{2})?)/i',
        ];
        $found = [];

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) !== false) {
                foreach ($matches[0] as $index => $full) {
                    $sentence = $this->sentenceAt($text, (int) $full[1]);

                    if ($this->isTarget($sentence)) {
                        continue;
                    }

                    $amount = $this->money((string) $matches[1][$index][0]);

                    if ($amount === null) {
                        continue;
                    }

                    $found[$amount] = ['amount' => $amount, 'excerpt' => $this->clip($sentence)];
                }
            }
        }

        return array_values($found);
    }

    private function isTarget(string $sentence): bool
    {
        return preg_match('/would you be happy|would you be interested|happy to match|online rate|are quoting|target premium|looking for|worth £/i', $sentence) === 1;
    }

    private function sentenceAt(string $text, int $offset): string
    {
        $start = strrpos(substr($text, 0, $offset), '.');
        $start = $start === false ? 0 : $start + 1;
        $end = strpos($text, '.', $offset);
        $end = $end === false ? strlen($text) : $end;

        return trim(substr($text, $start, $end - $start));
    }

    private function amountAfter(string $text, string $pattern): ?string
    {
        if (preg_match_all($pattern, $text, $matches) < 1) {
            return null;
        }

        $unique = array_values(array_unique($matches[1]));

        return count($unique) === 1 ? $this->money((string) $unique[0]) : null;
    }

    private function money(string $amount): ?string
    {
        $normalised = str_replace(',', '', $amount);

        if (preg_match('/^\d+(\.\d{1,2})?$/', $normalised) !== 1) {
            return null;
        }

        $value = (float) $normalised;

        if ($value <= 0 || $value === 1.0 || $value === 9999.0) {
            return null;
        }

        return number_format($value, 2, '.', '');
    }

    private function profession(string $text): ?string
    {
        $patterns = [
            'Football' => '/\b(?:footballer|professional football|football player)\b/i',
            'Rugby' => '/\b(?:rugby player|plays rugby)\b/i',
            'Golf' => '/\b(?:golfer|professional golf)\b/i',
            'Cricket' => '/\b(?:cricketer|cricket player)\b/i',
            'Tennis' => '/\btennis player\b/i',
        ];
        $found = [];

        foreach ($patterns as $profession => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $found[] = $profession;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    private function product(string $text): ?string
    {
        $privateCar = preg_match('/\bprivate car\b/i', $text) === 1;
        $other = preg_match('/\b(?:commercial vehicle|taxi|van insurance)\b/i', $text) === 1;

        if ($privateCar && ! $other) {
            return 'private_car';
        }

        if ($other && ! $privateCar) {
            return 'other';
        }

        return null;
    }

    private function labelled(string $text, string $label): ?string
    {
        if (preg_match('/^'.preg_quote($label, '/').':\s*(.+)$/mi', $text, $match) !== 1) {
            return null;
        }

        $value = trim($match[1]);

        return $value === '' ? null : mb_substr($value, 0, 80);
    }

    private function age(string $text): ?string
    {
        if (preg_match_all('/\b(?:aged|age)\s*:?\s*(\d{2})\b/i', $text, $matches) < 1) {
            return null;
        }

        $ages = array_values(array_unique(array_filter($matches[1], fn (string $age): bool => (int) $age >= 17 && (int) $age <= 99)));

        return count($ages) === 1 ? $ages[0] : null;
    }

    private function ncb(string $text): ?string
    {
        if (preg_match_all('/\b(\d{1,2})\s*years?\s+(?:ncb|no claims)\b/i', $text, $matches) < 1) {
            return null;
        }

        $years = array_values(array_unique($matches[1]));

        return count($years) === 1 ? $years[0] : null;
    }

    private function mileage(string $text): ?string
    {
        if (preg_match('/\bannual mileage\s*:?\s*([0-9][0-9,]{2,6})\b/i', $text, $match) !== 1) {
            return null;
        }

        return str_replace(',', '', $match[1]);
    }

    private function cover(string $text): ?string
    {
        if (preg_match('/\b(comprehensive|third party fire and theft|third party only)\s+cover\b/i', $text, $match) !== 1) {
            return null;
        }

        return strtolower($match[1]);
    }

    private function experience(string $text): ?string
    {
        if (preg_match('/\b(?:driving experience|licence held)\s*:?\s*(\d{1,2})\s*years?\b/i', $text, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    private function location(string $text): ?string
    {
        if (preg_match('/\b(?:risk location|postcode)\s*:\s*([A-Z]{1,2}\d[A-Z\d]?)/i', $text, $match) !== 1) {
            return null;
        }

        return strtoupper($match[1]);
    }

    private function yesNo(string $text, string $label): ?string
    {
        if (preg_match('/\b'.preg_quote($label, '/').'\s*:?\s*(yes|no|none)\b/i', $text, $match) !== 1) {
            return null;
        }

        $value = strtolower($match[1]);

        return $value === 'none' ? 'no' : $value;
    }

    private function clip(string $sentence): string
    {
        $sentence = trim(preg_replace('/\s+/', ' ', $sentence) ?? $sentence);

        return mb_substr($sentence, 0, 240);
    }
}
