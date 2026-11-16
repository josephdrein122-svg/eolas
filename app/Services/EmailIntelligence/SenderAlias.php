<?php

namespace App\Services\EmailIntelligence;

/**
 * Maps a parsed From address onto a canonical underwriter.
 * The message body is never consulted.
 */
class SenderAlias
{
    /**
     * @return array{underwriter: ?string, sender: ?string, ambiguous: bool}
     */
    public function resolve(?string $email, ?string $displayName): array
    {
        $domain = $this->domain($email);
        $matched = null;

        foreach ($this->aliases() as $alias) {
            foreach ($alias['domains'] as $candidate) {
                if ($domain !== null && ($domain === $candidate || str_ends_with($domain, '.'.$candidate))) {
                    $matched = $alias;
                    break 2;
                }
            }
        }

        $display = strtolower(trim((string) $displayName));

        if ($matched === null) {
            $named = $display === '' ? null : $this->aliasNamedIn($display);

            return [
                'underwriter' => null,
                'sender' => null,
                'ambiguous' => $named !== null,
            ];
        }

        $other = $this->aliasNamedIn($display, $matched['underwriter']);

        return [
            'underwriter' => $other === null ? $matched['underwriter'] : null,
            'sender' => $matched['sender'],
            'ambiguous' => $other !== null,
        ];
    }

    /**
     * @return list<array{domains: list<string>, underwriter: string, sender: string}>
     */
    private function aliases(): array
    {
        $aliases = [];

        foreach (config('eolas_ai.sender_aliases', []) as $alias) {
            if (! is_array($alias)) {
                continue;
            }

            $domains = array_values(array_filter(array_map(
                fn (mixed $domain): string => strtolower(trim((string) $domain)),
                is_array($alias['domains'] ?? null) ? $alias['domains'] : [],
            )));

            $underwriter = trim((string) ($alias['underwriter'] ?? ''));
            $sender = trim((string) ($alias['sender'] ?? $underwriter));

            if ($domains === [] || $underwriter === '') {
                continue;
            }

            $aliases[] = ['domains' => $domains, 'underwriter' => $underwriter, 'sender' => $sender];
        }

        return $aliases;
    }

    private function domain(?string $email): ?string
    {
        $email = strtolower(trim((string) $email));

        if (preg_match('/@([a-z0-9.-]+\.[a-z]{2,})$/', $email, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    private function aliasNamedIn(string $display, ?string $exceptUnderwriter = null): ?string
    {
        if ($display === '') {
            return null;
        }

        foreach ($this->aliases() as $alias) {
            if ($exceptUnderwriter !== null && strcasecmp($alias['underwriter'], $exceptUnderwriter) === 0) {
                continue;
            }

            if (preg_match('/\b'.preg_quote(strtolower($alias['sender']), '/').'\b/', $display) === 1) {
                return $alias['underwriter'];
            }
        }

        return null;
    }
}
