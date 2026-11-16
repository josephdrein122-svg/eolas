<?php

namespace App\Services\EmailIntelligence;

/**
 * Reads text operators from a PDF. A file with no text is treated as a scan.
 */
class PdfTextExtractor
{
    /**
     * @return array{pages: list<array{number: int, text: string}>, scanned: bool}
     */
    public function extract(string $binary): array
    {
        if (! str_starts_with($binary, '%PDF')) {
            return ['pages' => [], 'scanned' => false];
        }

        $pages = [];
        $number = 0;

        foreach ($this->streams($binary) as $stream) {
            $text = trim($this->operators($stream));

            if ($text === '') {
                continue;
            }

            $number++;
            $pages[] = ['number' => $number, 'text' => $text];
        }

        $scanned = $pages === [] && (str_contains($binary, '/Image') || str_contains($binary, '/XObject'));

        return ['pages' => $pages, 'scanned' => $scanned];
    }

    /**
     * @return list<string>
     */
    private function streams(string $binary): array
    {
        $streams = [];

        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $binary, $matches) < 1) {
            return [];
        }

        foreach ($matches[1] as $index => $stream) {
            $headerStart = strrpos(substr($binary, 0, (int) strpos($binary, $matches[0][$index])), '<<');
            $header = $headerStart === false ? '' : substr($binary, $headerStart, 500);

            if (preg_match('/FontFile|Type1|CIDFont|\/Subtype\s*\/Image|\/Metadata|\/XML/i', $header) === 1) {
                continue;
            }

            $decoded = $stream;

            if (str_contains($header, '/FlateDecode')) {
                $inflated = @gzuncompress($stream) ?: @gzinflate($stream);
                $decoded = is_string($inflated) && $inflated !== '' ? $inflated : $stream;
            }

            $streams[] = $decoded;
        }

        return $streams;
    }

    private function operators(string $stream): string
    {
        $pattern = '/\((?:\\\\.|[^\\\\)]){1,}\)\s*Tj|<(?:[0-9A-Fa-f]{2})+>\s*Tj|\[(?:[^\[\]]|\\\\.)*\]\s*TJ/s';

        if (preg_match_all($pattern, $stream, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return '';
        }

        $text = '';
        $cursor = 0;

        foreach ($matches[0] as $match) {
            $gap = substr($stream, $cursor, $match[1] - $cursor);

            if ($text !== '' && preg_match('/T[dD*]|\'|"/', $gap) === 1) {
                $text .= ' ';
            }

            $text .= $this->shown($match[0]);
            $cursor = $match[1] + strlen($match[0]);
        }

        return $text;
    }

    private function shown(string $operator): string
    {
        if (str_starts_with($operator, '<')) {
            return $this->hexadecimal($operator);
        }

        if (str_starts_with($operator, '[')) {
            $text = '';

            if (preg_match_all('/\((?:\\\\.|[^\\\\)]){1,}\)|<(?:[0-9A-Fa-f]{2})+>/s', $operator, $parts) > 0) {
                foreach ($parts[0] as $part) {
                    $text .= str_starts_with($part, '<') ? $this->hexadecimal($part) : $this->literal($part);
                }
            }

            return $text;
        }

        return $this->literal($operator);
    }

    private function hexadecimal(string $operator): string
    {
        if (preg_match('/<([0-9A-Fa-f]+)>/', $operator, $match) !== 1) {
            return '';
        }

        $bytes = hex2bin($match[1]);

        if (! is_string($bytes) || $bytes === '') {
            return '';
        }

        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }

        $decoded = @iconv('UTF-16BE', 'UTF-8//IGNORE', $bytes);

        return is_string($decoded) ? $decoded : '';
    }

    private function literal(string $operator): string
    {
        if (preg_match('/\((.*)\)/s', $operator, $match) !== 1) {
            return '';
        }

        $value = stripcslashes($match[1]);

        return mb_check_encoding($value, 'UTF-8') ? $value : '';
    }
}
