<?php

namespace App\Services\Microsoft;

class MailHtmlSanitizer
{
    public function text(?string $content, ?string $contentType): string
    {
        $content = (string) $content;

        if (str_contains(strtolower((string) $contentType), 'html')) {
            $content = $this->sanitise($content);
        }

        $text = trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $content)), ENT_QUOTES));

        return mb_substr($text, 0, 200000);
    }

    public function sanitise(?string $html): string
    {
        $html = (string) $html;
        $html = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $html) ?? '';
        $html = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', $html) ?? '';
        $html = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? '';
        $html = preg_replace('/\s(?:href|src)\s*=\s*([\'"])\s*(?:javascript|data):[^\'"]*\1/i', '', $html) ?? '';
        $html = strip_tags($html, '<p><br><div><span><strong><em><b><i><ul><ol><li><a><table><thead><tbody><tr><td><th><h1><h2><h3><blockquote>');

        return mb_substr($html, 0, 200000);
    }
}
