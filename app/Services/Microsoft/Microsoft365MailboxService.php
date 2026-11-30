<?php

namespace App\Services\Microsoft;

use App\Models\Brand;
use App\Models\MailboxAttachment;
use App\Models\MailboxMessage;
use App\Models\MicrosoftMailboxConnection;
use App\Models\MicrosoftOauthState;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class Microsoft365MailboxService
{
    public function __construct(
        private MailHtmlSanitizer $html,
        private MailboxMessageMatcher $matcher,
    ) {}

    /**
     * @return array{configured: bool, missing: list<string>, redirect_uri: string, mailbox: string, host_ready: bool, connection: ?MicrosoftMailboxConnection}
     */
    public function present(Brand $brand, string $requestHost): array
    {
        $redirect = (string) config('microsoft.graph.redirect_uri');

        return [
            'configured' => $this->configured(),
            'missing' => $this->missing(),
            'redirect_uri' => $redirect,
            'mailbox' => (string) config('microsoft.graph.mailbox'),
            'host_ready' => $this->hostMatches($requestHost),
            'connection' => MicrosoftMailboxConnection::query()->where('brand_id', $brand->id)->first(),
        ];
    }

    public function authorizationUrl(User $user, Brand $brand, string $requestHost): string
    {
        $this->guardBrand($brand);
        $this->guardConfigured();

        if (! $this->hostMatches($requestHost)) {
            throw new MicrosoftGraphException('Open Eòlas at the registered localhost address before connecting. Microsoft accepts http://localhost and does not accept http://127.0.0.1.');
        }

        $verifier = Str::random(64);
        $state = Str::random(40);
        MicrosoftOauthState::query()->create([
            'brand_id' => $brand->id,
            'user_id' => $user->id,
            'state' => $state,
            'code_verifier' => $verifier,
            'expires_at' => now()->addMinutes(10),
        ]);
        session(['microsoft_oauth_state' => $state]);

        $existing = MicrosoftMailboxConnection::query()->where('brand_id', $brand->id)->first();
        $query = http_build_query([
            'client_id' => config('microsoft.graph.client_id'),
            'response_type' => 'code',
            'redirect_uri' => config('microsoft.graph.redirect_uri'),
            'response_mode' => 'query',
            'scope' => config('microsoft.graph.scopes'),
            'state' => $state,
            'code_challenge' => $this->challenge($verifier),
            'code_challenge_method' => 'S256',
            'prompt' => $existing instanceof MicrosoftMailboxConnection && $existing->mailSendGranted() ? 'select_account' : 'consent',
        ]);

        return $this->authorizeEndpoint().'?'.$query;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public function callback(User $user, Brand $brand, array $query, string $requestHost): MicrosoftMailboxConnection
    {
        $this->guardBrand($brand);

        if (! $this->hostMatches($requestHost)) {
            throw new MicrosoftGraphException('The Microsoft callback host does not match the registered redirect URI.');
        }

        if (filled($query['error'] ?? null)) {
            throw new MicrosoftGraphException('Microsoft did not authorise the mailbox.');
        }

        $state = $this->consumeState($user, $brand, (string) ($query['state'] ?? ''));
        $token = $this->tokenRequest([
            'client_id' => config('microsoft.graph.client_id'),
            'client_secret' => config('microsoft.graph.client_secret'),
            'grant_type' => 'authorization_code',
            'code' => (string) ($query['code'] ?? ''),
            'redirect_uri' => config('microsoft.graph.redirect_uri'),
            'code_verifier' => $state->code_verifier,
            'scope' => config('microsoft.graph.scopes'),
        ]);
        $tenant = $this->tenantFromIdToken((string) ($token['id_token'] ?? ''));

        if ($tenant === null || ! hash_equals((string) config('microsoft.graph.tenant_id'), $tenant)) {
            throw new MicrosoftGraphException('The Microsoft account is not in the configured All Sport tenant.');
        }

        $profile = $this->profile((string) $token['access_token']);
        $mailbox = strtolower((string) config('microsoft.graph.mailbox'));
        $actual = strtolower((string) ($profile['mail'] ?: $profile['userPrincipalName']));

        if ($actual === '' || $actual !== $mailbox) {
            throw new MicrosoftGraphException('The signed-in mailbox is not the All Sport mailbox.');
        }

        $connection = MicrosoftMailboxConnection::withoutGlobalScopes()->firstOrNew(['brand_id' => $brand->id]);
        $connection->fill([
            'brand_id' => $brand->id,
            'mailbox' => $mailbox,
            'tenant_id' => $tenant,
            'microsoft_user_id' => (string) $profile['id'],
            'access_token' => (string) $token['access_token'],
            'refresh_token' => (string) ($token['refresh_token'] ?? $connection->refresh_token),
            'granted_scopes' => $this->scopesFrom($token) ?? $connection->granted_scopes,
            'access_token_expires_at' => now()->addSeconds(max(60, (int) ($token['expires_in'] ?? 3600) - 60)),
            'status' => 'connected',
            'last_error' => null,
            'connected_by' => $user->id,
            'disconnected_at' => null,
        ]);
        $connection->save();

        return $connection;
    }

    public function disconnect(MicrosoftMailboxConnection $connection): void
    {
        $connection->fill([
            'access_token' => null,
            'refresh_token' => null,
            'access_token_expires_at' => null,
            'delta_link' => null,
            'microsoft_user_id' => null,
            'status' => 'disconnected',
            'last_error' => null,
            'disconnected_at' => now(),
        ])->save();
    }

    public function test(MicrosoftMailboxConnection $connection): void
    {
        $connection->last_attempted_at = now();

        try {
            $token = $this->accessToken($connection);
            $profile = $this->profile($token);
            $mailbox = strtolower((string) config('microsoft.graph.mailbox'));
            $actual = strtolower((string) ($profile['mail'] ?: $profile['userPrincipalName']));

            if ($actual !== $mailbox || strtolower((string) $connection->mailbox) !== $mailbox) {
                throw new MicrosoftGraphException('The connected account is not the All Sport mailbox.');
            }

            $folder = $this->graph($token, 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox?$select=id');

            if (! filled($folder['id'] ?? null)) {
                throw new MicrosoftGraphException('Microsoft Graph did not return the inbox.');
            }

            $connection->last_error = null;
            $connection->status = 'connected';
            $connection->save();
        } catch (MicrosoftGraphException $exception) {
            $connection->status = 'error';
            $connection->last_error = $exception->getMessage();
            $connection->save();

            throw $exception;
        }
    }

    /**
     * Sends one quotation invitation from the connected All Sport mailbox.
     * HTTP 202 means Microsoft 365 accepted the request. It does not confirm delivery.
     *
     * @return array{status: string, http_status: int, delivered: bool}
     */
    public function sendQuotationInvitation(MicrosoftMailboxConnection $connection, string $recipient, string $subject, string $plainText): array
    {
        $mailbox = strtolower((string) config('microsoft.graph.mailbox'));
        $recipient = strtolower(trim($recipient));
        $subject = trim($subject);
        $plainText = str_replace("\0", '', $plainText);

        if (! $connection->connected() || strtolower((string) $connection->mailbox) !== $mailbox) {
            throw new MicrosoftGraphException('The All Sport mailbox is not connected.');
        }

        if (! $connection->mailSendGranted()) {
            throw new MicrosoftGraphException('Reconnect Microsoft 365 and grant Mail.Send before a customer email can be sent. Incoming mail is unchanged.');
        }

        if (preg_match('/[\r\n]/', $subject) === 1 || $subject === '' || strlen($subject) > 180) {
            throw new MicrosoftGraphException('The email subject cannot be sent.');
        }

        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\r\n,;]/', $recipient) === 1) {
            throw new MicrosoftGraphException('The recipient email address is not valid.');
        }

        if (trim($plainText) === '' || strlen($plainText) > 20000) {
            throw new MicrosoftGraphException('The email body cannot be sent.');
        }

        $limit = 'microsoft-graph-send:'.$connection->id;

        if (RateLimiter::tooManyAttempts($limit, 8)) {
            throw new MicrosoftGraphException('Microsoft 365 sending is paused because the mailbox reached the send limit. The email was not accepted.', 429);
        }

        RateLimiter::hit($limit, 60);
        $response = $this->postSend($connection, [
            'message' => [
                'subject' => $subject,
                'body' => [
                    'contentType' => 'HTML',
                    'content' => $this->htmlBody($plainText),
                ],
                'toRecipients' => [[
                    'emailAddress' => ['address' => $recipient],
                ]],
                'replyTo' => [[
                    'emailAddress' => ['address' => $mailbox],
                ]],
            ],
            'saveToSentItems' => true,
        ]);

        if ($response->status() === 403) {
            throw new MicrosoftGraphException('Reconnect Microsoft 365 and grant Mail.Send before a customer email can be sent. Incoming mail is unchanged.', 403);
        }

        if ($response->status() !== 202) {
            throw new MicrosoftGraphException('Microsoft 365 did not accept the email. Delivery was not confirmed.', $response->status());
        }

        return [
            'status' => 'accepted_by_microsoft_365',
            'http_status' => 202,
            'delivered' => false,
        ];
    }

    public function synchronise(MicrosoftMailboxConnection $connection): void
    {
        if (! $connection->canSync() || strtolower((string) $connection->mailbox) !== strtolower((string) config('microsoft.graph.mailbox'))) {
            $connection->last_attempted_at = now();
            $connection->last_error = 'The All Sport mailbox is not connected.';
            $connection->save();

            throw new MicrosoftGraphException('The All Sport mailbox is not connected.');
        }

        $connection->last_attempted_at = now();
        $connection->save();
        $url = filled($connection->delta_link) ? (string) $connection->delta_link : $this->initialDeltaUrl();
        $pages = 0;
        $limit = max(1, (int) config('microsoft.graph.page_limit'));
        $restarted = false;

        while ($url !== '' && $pages < $limit) {
            try {
                $payload = $this->graphAuthorised($connection, $url);
            } catch (MicrosoftGraphException $exception) {
                if ($exception->status === 410 && ! $restarted && filled($connection->delta_link)) {
                    $connection->delta_link = null;
                    $connection->save();
                    $url = $this->initialDeltaUrl();
                    $restarted = true;

                    continue;
                }

                $connection->status = 'error';
                $connection->last_error = $exception->getMessage();
                $connection->save();

                throw $exception;
            }

            $this->storePage($connection, $payload);
            $pages++;
            $next = $payload['@odata.nextLink'] ?? null;
            $delta = $payload['@odata.deltaLink'] ?? null;

            if (is_string($next) && $next !== '') {
                $this->guardGraphUrl($next);
                $connection->delta_link = $next;
                $connection->save();
                $url = $next;

                continue;
            }

            if (is_string($delta) && $delta !== '') {
                $this->guardGraphUrl($delta);
                $connection->delta_link = $delta;
                $connection->status = 'connected';
                $connection->last_error = null;
                $connection->last_synced_at = now();
                $connection->save();

                return;
            }

            break;
        }
    }

    public function configured(): bool
    {
        return $this->missing() === [];
    }

    /**
     * @return list<string>
     */
    public function missing(): array
    {
        $missing = [];

        foreach ([
            'MICROSOFT_GRAPH_TENANT_ID' => config('microsoft.graph.tenant_id'),
            'MICROSOFT_GRAPH_CLIENT_ID' => config('microsoft.graph.client_id'),
            'MICROSOFT_GRAPH_CLIENT_SECRET' => config('microsoft.graph.client_secret'),
            'MICROSOFT_GRAPH_REDIRECT_URI' => config('microsoft.graph.redirect_uri'),
            'MICROSOFT_GRAPH_MAILBOX' => config('microsoft.graph.mailbox'),
        ] as $name => $value) {
            if (! is_string($value) || trim($value) === '') {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    private function consumeState(User $user, Brand $brand, string $state): MicrosoftOauthState
    {
        $stored = MicrosoftOauthState::query()->where('state', $state)->first();
        $session = (string) session()->pull('microsoft_oauth_state');

        if (! $stored instanceof MicrosoftOauthState || ! $stored->usable() || strlen($session) !== strlen($stored->state) || ! hash_equals($stored->state, $session) || $stored->user_id !== $user->id || $stored->brand_id !== $brand->id) {
            throw new MicrosoftGraphException('The Microsoft sign-in could not be verified.');
        }

        $stored->consumed_at = now();
        $stored->save();

        return $stored;
    }

    /**
     * @param  array<string, string>  $form
     * @return array<string, mixed>
     */
    private function tokenRequest(array $form): array
    {
        try {
            $response = Http::asForm()
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->post($this->tokenEndpoint(), $form);
        } catch (ConnectionException) {
            throw new MicrosoftGraphException('Microsoft sign-in could not be reached.');
        }

        if ($response->failed()) {
            $error = (string) $response->json('error');

            if (in_array($error, ['invalid_grant', 'interaction_required', 'consent_required'], true)) {
                throw new MicrosoftGraphException('Reconnect Microsoft 365. The mailbox needs consent again. No email was sent and incoming mail was not changed.', $response->status());
            }

            throw new MicrosoftGraphException('Microsoft did not issue a mailbox token.', $response->status());
        }

        $payload = $response->json();

        if (! is_array($payload) || ! filled($payload['access_token'] ?? null)) {
            throw new MicrosoftGraphException('Microsoft did not issue a mailbox token.');
        }

        return $payload;
    }

    private function accessToken(MicrosoftMailboxConnection $connection): string
    {
        if (filled($connection->access_token) && $connection->access_token_expires_at?->isFuture()) {
            return (string) $connection->access_token;
        }

        if (! filled($connection->refresh_token)) {
            throw new MicrosoftGraphException('The mailbox connection has no refresh token.');
        }

        $token = $this->tokenRequest([
            'client_id' => (string) config('microsoft.graph.client_id'),
            'client_secret' => (string) config('microsoft.graph.client_secret'),
            'grant_type' => 'refresh_token',
            'refresh_token' => (string) $connection->refresh_token,
            'scope' => (string) config('microsoft.graph.scopes'),
        ]);
        $connection->access_token = (string) $token['access_token'];
        $connection->refresh_token = (string) ($token['refresh_token'] ?? $connection->refresh_token);
        $connection->granted_scopes = $this->scopesFrom($token) ?? $connection->granted_scopes;
        $connection->access_token_expires_at = now()->addSeconds(max(60, (int) ($token['expires_in'] ?? 3600) - 60));
        $connection->save();

        return (string) $connection->access_token;
    }

    /**
     * @return array{id: string, mail: ?string, userPrincipalName: ?string}
     */
    private function profile(string $accessToken): array
    {
        $payload = $this->graph($accessToken, 'https://graph.microsoft.com/v1.0/me?$select=id,mail,userPrincipalName');
        $id = (string) ($payload['id'] ?? '');

        if ($id === '') {
            throw new MicrosoftGraphException('Microsoft Graph did not identify the signed-in mailbox.');
        }

        return [
            'id' => $id,
            'mail' => is_string($payload['mail'] ?? null) ? $payload['mail'] : null,
            'userPrincipalName' => is_string($payload['userPrincipalName'] ?? null) ? $payload['userPrincipalName'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function graphAuthorised(MicrosoftMailboxConnection $connection, string $url): array
    {
        try {
            return $this->graph($this->accessToken($connection), $url);
        } catch (MicrosoftGraphException $exception) {
            if ($exception->status !== 401) {
                throw $exception;
            }

            $connection->access_token_expires_at = now()->subMinute();
            $connection->save();

            return $this->graph($this->accessToken($connection), $url);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function graph(string $accessToken, string $url): array
    {
        $this->guardGraphUrl($url);

        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->withHeaders(['Prefer' => 'IdType="ImmutableId", odata.maxpagesize=25'])
                ->connectTimeout(5)
                ->timeout(20)
                ->get($url);
        } catch (ConnectionException) {
            throw new MicrosoftGraphException('Microsoft Graph could not be reached.');
        }

        return $this->payload($response);
    }

    /**
     * @return array<string, mixed>
     */
    public function fileAttachment(MicrosoftMailboxConnection $connection, string $messageId, string $attachmentId): array
    {
        return $this->graphAuthorised(
            $connection,
            'https://graph.microsoft.com/v1.0/me/messages/'.rawurlencode($messageId).'/attachments/'.rawurlencode($attachmentId),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Response $response): array
    {
        if ($response->status() === 429) {
            $retry = $response->header('Retry-After');

            throw new MicrosoftGraphException('Microsoft Graph asked Eòlas to wait before reading the mailbox again.', 429, is_numeric($retry) ? (int) $retry : 60);
        }

        if ($response->status() === 401 || $response->status() === 410) {
            throw new MicrosoftGraphException('Microsoft Graph did not accept the mailbox token.', $response->status());
        }

        if ($response->serverError() || $response->failed()) {
            throw new MicrosoftGraphException('Microsoft Graph could not be reached.', $response->status());
        }

        $payload = $response->json();

        return is_array($payload) ? $payload : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function storePage(MicrosoftMailboxConnection $connection, array $payload): void
    {
        foreach ($payload['value'] ?? [] as $item) {
            if (! is_array($item) || ! filled($item['id'] ?? null)) {
                continue;
            }

            if (isset($item['@removed'])) {
                MailboxMessage::withoutGlobalScopes()
                    ->where('microsoft_mailbox_connection_id', $connection->id)
                    ->where('graph_message_id', (string) $item['id'])
                    ->whereNull('removed_at')
                    ->update(['removed_at' => now()]);

                continue;
            }

            $message = $this->storeMessage($connection, $this->withHeaders($connection, $item));
            $this->storeAttachments($connection, $message, $item);
            $this->matcher->classify($connection, $message);

            try {
                app(MailboxReplyFiler::class)->fileAutomatic($connection, $message, $this);
            } catch (MicrosoftGraphException $exception) {
                $message->review_note = 'The message was matched, but filing did not finish. '.$exception->getMessage();
                $message->save();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function withHeaders(MicrosoftMailboxConnection $connection, array $item): array
    {
        if (is_array($item['internetMessageHeaders'] ?? null) || $this->matcher->subject((string) ($item['subject'] ?? '')) === null) {
            return $item;
        }

        try {
            $detail = $this->graphAuthorised(
                $connection,
                'https://graph.microsoft.com/v1.0/me/messages/'.rawurlencode((string) $item['id']).'?$select=internetMessageHeaders',
            );
        } catch (MicrosoftGraphException) {
            return $item;
        }

        if (is_array($detail['internetMessageHeaders'] ?? null)) {
            $item['internetMessageHeaders'] = $detail['internetMessageHeaders'];
        }

        return $item;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function storeMessage(MicrosoftMailboxConnection $connection, array $item): MailboxMessage
    {
        $graphId = (string) $item['id'];
        $internetId = $this->limited($item['internetMessageId'] ?? null, 255);
        $message = MailboxMessage::withoutGlobalScopes()
            ->where('microsoft_mailbox_connection_id', $connection->id)
            ->where('graph_message_id', $graphId)
            ->first();

        if (! $message instanceof MailboxMessage && $internetId !== null) {
            $message = MailboxMessage::withoutGlobalScopes()
                ->where('microsoft_mailbox_connection_id', $connection->id)
                ->where('internet_message_id', $internetId)
                ->first();
        }

        if (! $message instanceof MailboxMessage) {
            $message = new MailboxMessage([
                'brand_id' => $connection->brand_id,
                'microsoft_mailbox_connection_id' => $connection->id,
                'graph_message_id' => $graphId,
            ]);
        }

        $headers = $this->headers(is_array($item['internetMessageHeaders'] ?? null) ? $item['internetMessageHeaders'] : []);
        $body = is_array($item['body'] ?? null) ? $item['body'] : [];
        $content = is_string($body['content'] ?? null) ? $body['content'] : '';
        $contentType = is_string($body['contentType'] ?? null) ? $body['contentType'] : 'text';
        $from = is_array($item['from']['emailAddress'] ?? null) ? $item['from']['emailAddress'] : [];

        $message->fill([
            'graph_message_id' => $graphId,
            'internet_message_id' => $internetId,
            'graph_conversation_id' => $this->limited($item['conversationId'] ?? null, 255),
            'in_reply_to' => $headers['in-reply-to'] ?? null,
            'references_header' => $headers['references'] ?? null,
            'from_name' => $this->limited($from['name'] ?? null, 255),
            'from_address' => $this->limited($from['address'] ?? null, 255),
            'to_addresses' => $this->recipients($item['toRecipients'] ?? []),
            'cc_addresses' => $this->recipients($item['ccRecipients'] ?? []),
            'subject' => $this->limited($item['subject'] ?? null, 255),
            'received_at' => filled($item['receivedDateTime'] ?? null) ? $item['receivedDateTime'] : null,
            'body_text' => $this->html->text($content, $contentType),
            'body_html' => str_contains(strtolower($contentType), 'html') ? $this->html->sanitise($content) : null,
            'has_attachments' => ($item['hasAttachments'] ?? false) === true,
            'removed_at' => null,
        ])->save();

        return $message;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function storeAttachments(MicrosoftMailboxConnection $connection, MailboxMessage $message, array $item): void
    {
        if (($item['hasAttachments'] ?? false) !== true) {
            return;
        }

        $payload = $this->graphAuthorised(
            $connection,
            'https://graph.microsoft.com/v1.0/me/messages/'.rawurlencode((string) $item['id']).'/attachments?$select=id,name,contentType,size,isInline',
        );

        foreach ($payload['value'] ?? [] as $attachment) {
            if (! is_array($attachment) || ! filled($attachment['id'] ?? null)) {
                continue;
            }

            MailboxAttachment::query()->updateOrCreate(
                [
                    'mailbox_message_id' => $message->id,
                    'graph_attachment_id' => (string) $attachment['id'],
                ],
                [
                    'name' => $this->limited($attachment['name'] ?? null, 255),
                    'content_type' => $this->limited($attachment['contentType'] ?? null, 255),
                    'size' => is_numeric($attachment['size'] ?? null) ? (int) $attachment['size'] : null,
                    'is_inline' => ($attachment['isInline'] ?? false) === true,
                ],
            );
        }
    }

    /**
     * @param  list<mixed>  $headers
     * @return array<string, string>
     */
    private function headers(array $headers): array
    {
        $mapped = [];

        foreach ($headers as $header) {
            if (! is_array($header) || ! is_string($header['name'] ?? null) || ! is_string($header['value'] ?? null)) {
                continue;
            }

            $name = strtolower($header['name']);

            if (in_array($name, ['in-reply-to', 'references'], true)) {
                $mapped[$name] = mb_substr($header['value'], 0, 5000);
            }
        }

        return $mapped;
    }

    /**
     * @return list<string>
     */
    private function recipients(mixed $recipients): array
    {
        if (! is_array($recipients)) {
            return [];
        }

        $addresses = [];

        foreach ($recipients as $recipient) {
            $address = $recipient['emailAddress']['address'] ?? null;

            if (is_string($address) && filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $addresses[] = strtolower($address);
            }
        }

        return array_values(array_unique($addresses));
    }

    private function initialDeltaUrl(): string
    {
        $since = now()->subDays(max(1, (int) config('microsoft.graph.lookback_days')))->utc()->toIso8601ZuluString();
        $select = 'id,internetMessageId,conversationId,subject,from,toRecipients,ccRecipients,receivedDateTime,body,hasAttachments';

        return 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages/delta?$select='.rawurlencode($select).'&$filter='.rawurlencode('receivedDateTime ge '.$since);
    }

    private function tenantFromIdToken(string $idToken): ?string
    {
        $parts = explode('.', $idToken);

        if (count($parts) < 2) {
            return null;
        }

        $payload = json_decode($this->base64Url($parts[1]), true);
        $tenant = is_array($payload) ? ($payload['tid'] ?? null) : null;

        return is_string($tenant) && $tenant !== '' ? $tenant : null;
    }

    private function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private function base64Url(string $value): string
    {
        $value = strtr($value, '-_', '+/');
        $remainder = strlen($value) % 4;

        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($value, true);

        return is_string($decoded) ? $decoded : '';
    }

    private function hostMatches(string $requestHost): bool
    {
        $expected = parse_url((string) config('microsoft.graph.redirect_uri'), PHP_URL_HOST);

        return is_string($expected) && strcasecmp($expected, $requestHost) === 0;
    }

    private function guardBrand(Brand $brand): void
    {
        if ($brand->code !== 'HBR') {
            throw new MicrosoftGraphException('This mailbox connection is only available for All Sport.');
        }
    }

    private function guardConfigured(): void
    {
        if (! $this->configured()) {
            throw new MicrosoftGraphException('Microsoft 365 is not configured.');
        }
    }

    private function guardGraphUrl(string $url): void
    {
        $parts = parse_url($url);

        if (($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'graph.microsoft.com') {
            throw new MicrosoftGraphException('The mailbox request was not sent to Microsoft Graph.');
        }
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postSend(MicrosoftMailboxConnection $connection, array $body): Response
    {
        $token = $this->accessToken($connection);
        $attempt = 0;

        while ($attempt < 2) {
            $attempt++;

            try {
                $response = Http::withToken($token)
                    ->acceptJson()
                    ->connectTimeout(5)
                    ->timeout(20)
                    ->post('https://graph.microsoft.com/v1.0/me/sendMail', $body);
            } catch (ConnectionException) {
                if ($attempt < 2) {
                    continue;
                }

                throw new MicrosoftGraphException('Microsoft 365 could not be reached. The email was not accepted.');
            }

            if ($response->status() === 401 && $attempt < 2) {
                $connection->access_token_expires_at = now()->subMinute();
                $connection->save();
                $token = $this->accessToken($connection);

                continue;
            }

            if (in_array($response->status(), [429, 503, 504], true) && $attempt < 2) {
                $retry = (int) $response->header('Retry-After');

                if ($response->status() !== 429 || $retry <= 2) {
                    continue;
                }

                throw new MicrosoftGraphException('Microsoft 365 asked Eòlas to wait before sending again. The email was not accepted.', 429, $retry);
            }

            return $response;
        }

        throw new MicrosoftGraphException('Microsoft 365 did not accept the email. Delivery was not confirmed.');
    }

    private function htmlBody(string $plainText): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $plainText) ?: [];

        return '<div>'.implode('<br>', array_map(
            fn (string $line): string => e($line) === '' ? '<br>' : e($line),
            $lines,
        )).'</div>';
    }

    /**
     * @param  array<string, mixed>  $token
     */
    private function scopesFrom(array $token): ?string
    {
        $scope = trim((string) ($token['scope'] ?? ''));

        return $scope === '' ? null : $scope;
    }

    private function authorizeEndpoint(): string
    {
        return 'https://login.microsoftonline.com/'.$this->tenantPath().'/oauth2/v2.0/authorize';
    }

    private function tokenEndpoint(): string
    {
        return 'https://login.microsoftonline.com/'.$this->tenantPath().'/oauth2/v2.0/token';
    }

    private function tenantPath(): string
    {
        $tenant = (string) config('microsoft.graph.tenant_id');

        if (preg_match('/^[A-Za-z0-9.\-]+$/', $tenant) !== 1) {
            throw new MicrosoftGraphException('The Microsoft tenant id is not valid.');
        }

        return rawurlencode($tenant);
    }

    private function limited(mixed $value, int $length): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, $length);
    }
}
