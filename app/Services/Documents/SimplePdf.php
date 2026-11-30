<?php

namespace App\Services\Documents;

/**
 * Small printable PDF writer for branded drafts.
 * Text is stored uncompressed so a saved file can be checked without another library.
 */
class SimplePdf
{
    /**
     * @param  list<string>  $lines
     * @param  array{width: int, height: int, rgb: string}|null  $image
     */
    public function render(string $title, array $lines, string $colour = '#1F4B5A', string $footer = 'Private document', ?array $image = null): string
    {
        $wrapped = [];

        foreach ($lines as $line) {
            foreach ($this->wrap($line) as $row) {
                $wrapped[] = $row;
            }
        }

        $chunks = $wrapped === [] ? [[]] : array_chunk($wrapped, 46);
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
        ];
        $kids = [];
        $number = 5;
        $imageId = null;

        if (is_array($image) && ($image['rgb'] ?? '') !== '') {
            $imageId = $number++;
            $hex = strtoupper(bin2hex($image['rgb'])).'>';
            $objects[$imageId] = '<< /Type /XObject /Subtype /Image /Width '.$image['width'].' /Height '.$image['height'].' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /ASCIIHexDecode /Length '.strlen($hex)." >>\nstream\n".$hex."\nendstream";
        }

        $count = count($chunks) + ($imageId === null ? 0 : 1);

        foreach ($chunks as $index => $chunk) {
            $contentId = $number++;
            $pageId = $number++;
            $content = $this->page($title, $chunk, $footer, $colour, $index + 1, $count);
            $objects[$contentId] = "<< /Length ".strlen($content)." >>\nstream\n".$content."\nendstream";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$contentId} 0 R >>";
            $kids[] = $pageId.' 0 R';
        }

        if ($imageId !== null) {
            $contentId = $number++;
            $pageId = $number++;
            $content = $this->signaturePage($title, $footer, $colour, $count, $image);
            $objects[$contentId] = "<< /Length ".strlen($content)." >>\nstream\n".$content."\nendstream";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> /XObject << /Im1 {$imageId} 0 R >> >> /Contents {$contentId} 0 R >>";
            $kids[] = $pageId.' 0 R';
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$count.' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id." 0 obj\n".$body."\nendobj\n";
        }

        $start = strlen($pdf);
        $size = count($objects) + 1;
        $pdf .= "xref\n0 {$size}\n";
        $pdf .= "0000000000 65535 f \n";

        for ($id = 1; $id < $size; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        $pdf .= "trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$start}\n%%EOF";

        return $pdf;
    }

    /**
     * @param  list<string>  $lines
     */
    private function page(string $title, array $lines, string $footer, string $colour, int $page, int $pages): string
    {
        $stream = "q\n".$this->rgb($colour)." rg\n0 800 595 42 re f\nQ\n";
        $stream .= "BT\n/F2 12 Tf\n1 1 1 rg\n48 816 Td\n".$this->text($title)." Tj\nET\n";
        $stream .= "BT\n/F1 10 Tf\n0 0 0 rg\n48 780 Td\n";

        foreach (array_values($lines) as $index => $line) {
            if ($index > 0) {
                $stream .= "0 -14 Td\n";
            }

            $stream .= $this->text($line)." Tj\n";
        }

        $stream .= "ET\n";
        $stream .= "BT\n/F1 8 Tf\n0.35 0.35 0.35 rg\n48 36 Td\n".$this->text($footer.'  Page '.$page.' of '.$pages)." Tj\nET\n";

        return $stream;
    }

    /**
     * @param  array{width: int, height: int, rgb: string}  $image
     */
    private function signaturePage(string $title, string $footer, string $colour, int $pages, array $image): string
    {
        $width = max(1, (int) $image['width']);
        $height = max(1, (int) $image['height']);
        $displayWidth = 460.0;
        $displayHeight = min(180.0, $displayWidth * ($height / $width));
        $stream = "q\n".$this->rgb($colour)." rg\n0 800 595 42 re f\nQ\n";
        $stream .= "BT\n/F2 12 Tf\n1 1 1 rg\n48 816 Td\n".$this->text($title)." Tj\nET\n";
        $stream .= "BT\n/F1 11 Tf\n0 0 0 rg\n48 760 Td\n".$this->text('Handwritten signature')." Tj\nET\n";
        $stream .= sprintf("q\n%.2F 0 0 %.2F 48 560 cm\n/Im1 Do\nQ\n", $displayWidth, $displayHeight);
        $stream .= "BT\n/F1 8 Tf\n0.35 0.35 0.35 rg\n48 36 Td\n".$this->text($footer.'  Page '.$pages.' of '.$pages)." Tj\nET\n";

        return $stream;
    }

    /**
     * @return list<string>
     */
    private function wrap(string $line, int $width = 90): array
    {
        $line = trim(str_replace(["\r\n", "\r", "\n"], ' ', $line));

        if ($line === '') {
            return [''];
        }

        $words = preg_split('/\s+/', $line) ?: [$line];
        $rows = [];
        $current = '';

        foreach ($words as $word) {
            while (strlen($word) > $width) {
                if ($current !== '') {
                    $rows[] = $current;
                    $current = '';
                }

                $rows[] = substr($word, 0, $width);
                $word = substr($word, $width);
            }

            $next = $current === '' ? $word : $current.' '.$word;

            if (strlen($next) > $width) {
                $rows[] = $current;
                $current = $word;
            } else {
                $current = $next;
            }
        }

        if ($current !== '') {
            $rows[] = $current;
        }

        return $rows === [] ? [''] : $rows;
    }

    private function text(string $value): string
    {
        $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);
        $encoded = $encoded === false ? preg_replace('/[^\x20-\x7E]/', '?', $value) : $encoded;
        $encoded = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], (string) $encoded);

        return '('.$encoded.')';
    }

    private function rgb(string $hex): string
    {
        $hex = ltrim($hex, '#');

        if (strlen($hex) !== 6 || ! ctype_xdigit($hex)) {
            $hex = '1F4B5A';
        }

        return sprintf(
            '%.3F %.3F %.3F',
            hexdec(substr($hex, 0, 2)) / 255,
            hexdec(substr($hex, 2, 2)) / 255,
            hexdec(substr($hex, 4, 2)) / 255,
        );
    }
}
