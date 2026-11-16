<?php

namespace App\Services\EmailIntelligence;

use App\Models\Brand;
use Illuminate\Support\Facades\Context;

class EmailFileParser
{
    /**
     * @return array<string, mixed>
     */
    public function parseEml(string $raw): array
    {
        $raw = str_replace("\r\n", "\n", $raw);
        [$headerBlock, $body] = array_pad(explode("\n\n", $raw, 2), 2, '');
        $headers = $this->headers($headerBlock);
        $contentType = $headers['content-type'] ?? 'text/plain';
        $attachments = [];

        if (stripos($contentType, 'multipart/') !== false) {
            [$body, $attachments] = $this->multipart($body, $contentType);
        } else {
            $body = $this->decode((string) $body, $headers['content-transfer-encoding'] ?? null);
            $body = $this->visibleText($body, $contentType);
        }

        $messageId = $this->token($headers['message-id'] ?? null) ?: hash('sha256', $raw);
        $parent = $this->token($headers['in-reply-to'] ?? null) ?: $this->token($headers['references'] ?? null);
        [$name, $email] = $this->address($headers['from'] ?? '');

        return [
            'external_message_id' => $messageId,
            'thread_id' => $parent ?: $messageId,
            'direction' => $this->direction($email),
            'sender_name' => $name,
            'sender_email' => $email ?: 'unknown@example.com',
            'recipients' => $this->recipients($headers['to'] ?? ''),
            'subject' => $this->decodeHeader($headers['subject'] ?? '(no subject)'),
            'sent_at' => $this->date($headers['date'] ?? null),
            'received_at' => $this->date($headers['date'] ?? null),
            'body' => trim($body),
            'attachments' => $attachments,
            'forwarded' => isset($headers['resent-from']) || preg_match('/begin forwarded message|-{5,}\s*forwarded message/i', $body) === 1,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function parseMbox(string $raw): array
    {
        $chunks = preg_split("/\n(?=From )/", str_replace("\r\n", "\n", $raw)) ?: [];
        $messages = [];

        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }

            $chunk = preg_replace('/^From .*\n/', '', $chunk) ?? $chunk;
            if (! str_contains($chunk, 'Subject:') && ! str_contains($chunk, 'From:')) {
                continue;
            }

            $messages[] = $this->parseEml($chunk);
        }

        return $messages;
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $block): array
    {
        $block = preg_replace("/\n[ \t]+/", ' ', $block) ?? $block;
        $headers = [];

        foreach (explode("\n", $block) as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }

            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }

        return $headers;
    }

    /**
     * @return array{0: string, 1: list<array{name: string, type: ?string, bytes: int, review: string}>}
     */
    private function multipart(string $body, string $contentType): array
    {
        if (preg_match('/boundary="?([^";]+)"?/i', $contentType, $match) !== 1) {
            return [trim(strip_tags($body)), []];
        }

        $boundary = $match[1];
        $text = '';
        $attachments = [];

        foreach (explode('--'.$boundary, $body) as $part) {
            $part = trim($part, "\n");
            if ($part === '' || $part === '--') {
                continue;
            }

            [$headerBlock, $content] = array_pad(explode("\n\n", $part, 2), 2, '');
            $headers = $this->headers($headerBlock);
            $type = $headers['content-type'] ?? 'text/plain';
            $disposition = strtolower($headers['content-disposition'] ?? '');
            $decoded = $this->decode($content, $headers['content-transfer-encoding'] ?? null);

            if (stripos($type, 'multipart/') !== false) {
                [$nestedText, $nestedAttachments] = $this->multipart($decoded, $type);
                $attachments = array_merge($attachments, $nestedAttachments);

                if ($text === '' && $nestedText !== '') {
                    $text = $nestedText;
                }

                continue;
            }

            if (str_contains($disposition, 'attachment') || (stripos($type, 'text/plain') === false && stripos($type, 'text/html') === false)) {
                $media = strtolower(trim(strtok($type, ';') ?: $type));
                $attachments[] = [
                    'name' => $this->filename($disposition.' '.$type, $type) ?: 'attachment',
                    'type' => $media,
                    'bytes' => strlen($decoded),
                    'review' => 'manual_review',
                ];

                continue;
            }

            $visible = $this->visibleText($decoded, $type);

            if (stripos($type, 'text/plain') !== false || $text === '') {
                $text = $visible;
            }
        }

        return [$text, $attachments];
    }

    private function visibleText(string $decoded, string $type): string
    {
        $decoded = $this->toUtf8($decoded, $type);

        if (stripos($type, 'text/html') === false) {
            return trim($decoded);
        }

        $decoded = preg_replace('/<(style|script)\b[^>]*>.*?<\/\1>/is', ' ', $decoded) ?? $decoded;

        return trim(html_entity_decode(strip_tags($decoded)));
    }

    private function toUtf8(string $text, string $type): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        $charset = 'Windows-1252';

        if (preg_match('/charset="?([^";\s]+)/i', $type, $match) === 1) {
            $declared = strtoupper($match[1]);

            if (! in_array($declared, ['UTF-8', 'UTF8', 'US-ASCII', 'ASCII'], true)) {
                $charset = $declared;
            }
        }

        $converted = iconv($charset, 'UTF-8//IGNORE', $text);

        return is_string($converted) && $converted !== '' ? $converted : $text;
    }

    private function decode(string $content, ?string $encoding): string
    {
        $encoding = strtolower((string) $encoding);

        if ($encoding === 'quoted-printable') {
            return quoted_printable_decode($content);
        }

        if ($encoding === 'base64') {
            $decoded = base64_decode(preg_replace('/\s+/', '', $content) ?? '', true);

            return is_string($decoded) ? $decoded : '';
        }

        return $content;
    }

    private function decodeHeader(string $value): string
    {
        $decoded = iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        return is_string($decoded) && $decoded !== '' ? $decoded : $value;
    }

    private function token(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (preg_match('/<([^>]+)>/', $value, $match) === 1) {
            return trim($match[1]);
        }

        $first = strtok(trim($value), " \t");

        return $first !== false && $first !== '' ? trim($first, '<>') : null;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function address(string $value): array
    {
        if (preg_match('/^\s*"?([^"<]*)"?\s*<([^>]+)>/', $value, $match) === 1) {
            return [trim($match[1]) ?: null, strtolower(trim($match[2]))];
        }

        if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $value, $match) === 1) {
            return [null, strtolower($match[0])];
        }

        return [null, null];
    }

    /**
     * @return list<string>
     */
    private function recipients(string $value): array
    {
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $value, $matches);

        return array_values(array_unique(array_map(strtolower(...), $matches[0])));
    }

    /**
     * @return list<array{name: string, bytes: string}>
     */
    public function pdfAttachments(string $raw): array
    {
        $raw = str_replace("\r\n", "\n", $raw);
        [$headerBlock, $body] = array_pad(explode("\n\n", $raw, 2), 2, '');
        $headers = $this->headers($headerBlock);

        return $this->collectPdfs($body, $headers['content-type'] ?? 'text/plain', $headers['content-transfer-encoding'] ?? null);
    }

    /**
     * @return list<array{name: string, bytes: string}>
     */
    private function collectPdfs(string $body, string $type, ?string $encoding): array
    {
        if (stripos($type, 'multipart/') !== false && preg_match('/boundary="?([^";]+)"?/i', $type, $match) === 1) {
            $pdfs = [];

            foreach (explode('--'.$match[1], $body) as $part) {
                $part = trim($part, "\n");

                if ($part === '' || $part === '--') {
                    continue;
                }

                [$headerBlock, $content] = array_pad(explode("\n\n", $part, 2), 2, '');
                $headers = $this->headers($headerBlock);
                $partType = $headers['content-type'] ?? 'text/plain';
                $pdfs = array_merge($pdfs, $this->collectPdfs($content, $partType, $headers['content-transfer-encoding'] ?? null));
            }

            return $pdfs;
        }

        $disposition = strtolower($type);
        $decoded = $this->decode($body, $encoding);

        if (stripos($type, 'pdf') === false && ! str_contains($disposition, '.pdf') && ! str_starts_with($decoded, '%PDF')) {
            return [];
        }

        if (! str_starts_with($decoded, '%PDF')) {
            return [];
        }

        return [[
            'name' => $this->filename($type, $type) ?: 'quotation.pdf',
            'bytes' => $decoded,
        ]];
    }

    private function direction(?string $email): string
    {
        $brandId = Context::get('brand_id');
        $brand = is_string($brandId) ? Brand::query()->find($brandId) : null;

        if ($brand !== null && is_string($email) && strcasecmp((string) $brand->email, $email) === 0) {
            return 'outbound';
        }

        return 'inbound';
    }

    private function date(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $parsed = strtotime($value);

        return $parsed === false ? null : date('Y-m-d H:i:s', $parsed);
    }

    private function filename(string $disposition, string $type): ?string
    {
        if (preg_match('/filename="?([^";]+)"?/i', $disposition, $match) === 1) {
            return basename($match[1]);
        }

        if (preg_match('/name="?([^";]+)"?/i', $type, $match) === 1) {
            return basename($match[1]);
        }

        return null;
    }
}
