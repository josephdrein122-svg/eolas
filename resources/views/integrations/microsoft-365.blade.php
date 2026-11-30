@extends('layouts.app')
@section('content')
    <div class="integration-desk">
    <p class="crumb"><a href="{{ route('integrations.index') }}">Integrations</a> › {{ $brand->name }} › Microsoft 365</p>
    <header class="page-header">
        <div>
            <h1>Microsoft 365 <x-info-tip>Eòlas reads incoming mail and can send a quotation acceptance from this mailbox. It does not move, delete, or mark messages in Outlook.</x-info-tip></h1>
            <p>Mailbox for {{ $brand->name }}.</p>
        </div>
        <div class="header-actions">
            <a class="btn" href="{{ route('integrations.index') }}">Integrations</a>
        </div>
    </header>

    @if (session('status'))
        <p class="banner">{{ session('status') }}</p>
    @endif

    <section class="card card-pad">
        <h2>Mailbox connection</h2>
        <dl class="answer-list">
            <div><dt>Microsoft 365</dt><dd>Microsoft Graph</dd></div>
            <div><dt>Brand</dt><dd>{{ $brand->name }}</dd></div>
            <div><dt>Mailbox</dt><dd>{{ $present['connection']?->mailbox ?: ($present['mailbox'] !== '' ? $present['mailbox'] : 'Not configured') }}</dd></div>
            <div><dt>Tenant</dt><dd>{{ $present['connection']?->tenant_id ?: 'Not connected' }}</dd></div>
            <div><dt>Connection</dt><dd>{{ $present['connection']?->connected() && blank($present['connection']->last_error) ? 'Connected' : ($present['connection']?->canSync() ? 'Needs attention' : 'Not connected') }}</dd></div>
            <div><dt>Last successful synchronisation</dt><dd>{{ $present['connection']?->last_synced_at ? uk_datetime($present['connection']->last_synced_at) : 'Not yet' }}</dd></div>
            <div><dt>Last attempted synchronisation</dt><dd>{{ $present['connection']?->last_attempted_at ? uk_datetime($present['connection']->last_attempted_at) : 'Not yet' }}</dd></div>
            <div><dt>Last error</dt><dd>{{ $present['connection']?->last_error ?: 'None' }}</dd></div>
            <div><dt>Mail.Send</dt><dd>{{ $present['connection']?->mailSendGranted() ? 'Granted' : 'Not granted' }}</dd></div>
        </dl>

        @if (! $present['configured'])
            <h2>Setup required</h2>
            <p>Add these environment values. Do not put the client secret in source control.</p>
            <ul>
                @foreach ($present['missing'] as $name)
                    <li><code>{{ $name }}</code></li>
                @endforeach
            </ul>
            <ol>
                <li>In Microsoft Entra, register an app for this tenant only.</li>
                <li>Add a Web redirect URI of <code>{{ $present['redirect_uri'] }}</code>. Microsoft accepts <code>http://localhost</code>. It does not accept <code>http://127.0.0.1</code>.</li>
                <li>Create a client secret and store it as <code>MICROSOFT_GRAPH_CLIENT_SECRET</code>.</li>
                <li>Add delegated Microsoft Graph permissions <code>Mail.Read</code>, <code>Mail.Send</code>, and <code>User.Read</code>. The sign-in also requests <code>offline_access</code> so a refresh token can run the scheduled read. Do not add <code>Mail.ReadWrite</code>, send-as, or application permissions.</li>
                <li>Open the project <code>.env</code> file and set <code>MICROSOFT_GRAPH_TENANT_ID</code>, <code>MICROSOFT_GRAPH_CLIENT_ID</code>, and <code>MICROSOFT_GRAPH_CLIENT_SECRET</code>. The redirect URI and mailbox are already set.</li>
                <li>Open Eòlas at <code>http://localhost:8101</code> and use Connect Microsoft 365. Sign in as {{ $present['mailbox'] !== '' ? $present['mailbox'] : 'the configured mailbox' }}. Eòlas does not ask for the mailbox password.</li>
            </ol>
        @elseif (! $present['host_ready'])
            <p class="hint">Open this page at the host in the redirect URI before connecting. The registered redirect URI is {{ $present['redirect_uri'] }}. Microsoft does not accept <code>http://127.0.0.1</code> for this web sign-in.</p>
        @endif

        @if ($present['connection']?->connected() && ! $present['connection']->mailSendGranted())
            <p class="hint">Reconnect Microsoft 365 and grant Mail.Send before a customer email can be sent. Incoming mail is unchanged.</p>
        @endif

        @if ($canManage)
            @php $ready = (bool) ($present['connection']?->canSync()); @endphp
            <form method="post" action="{{ route('integrations.microsoft.connect') }}">
                @csrf
                <button class="btn btn-primary" type="submit" @disabled(! $present['configured'] || ! $present['host_ready'])>Connect Microsoft 365</button>
            </form>
            <form method="post" action="{{ route('integrations.microsoft.test') }}">
                @csrf
                <button class="btn" type="submit" @disabled(! $ready)>Test Connection</button>
            </form>
            <form method="post" action="{{ route('integrations.microsoft.sync') }}">
                @csrf
                <button class="btn" type="submit" @disabled(! $ready)>Sync Inbox Now</button>
            </form>
            <form method="post" action="{{ route('integrations.microsoft.disconnect') }}">
                @csrf
                <button class="btn" type="submit" @disabled(! $present['connection'])>Disconnect</button>
            </form>
        @else
            <p class="hint">An integration manager can connect or disconnect this mailbox.</p>
        @endif
    </section>

    @if ($canManage)
        <section class="card card-pad" style="margin-top:16px">
            <h2>Unmatched mailbox review</h2>
            <p>A subject that names a quotation, insurer code and enquiry is filed automatically. An unknown sender stays unverified and does not change the selected quote.</p>
            @if ($messages->isEmpty())
                <p>No mailbox messages are stored.</p>
            @else
                <div class="table-wrap"><table>
                    <thead><tr><th>Received</th><th>Sender</th><th>Subject</th><th>Quotation</th><th>Code</th><th>Insurer</th><th>Status</th><th>Reason</th></tr></thead>
                    <tbody>
                    @foreach ($messages as $message)
                        @php
                            $found = $detected[$message->id] ?? null;
                            $code = is_array($found) ? ($found['code'] ?? '') : '';
                            $named = $message->entry ?: ($message->suggestedEntry ?: $detectedInsurers->get($code));
                            $status = match ($message->match_status) {
                                'linked' => $message->senderIsVerified() ? 'Filed' : 'Sender not recognised',
                                'manual' => 'Manually linked',
                                'suggested' => 'Suggested',
                                'ambiguous' => 'Ambiguous',
                                default => $message->removed_at ? 'Removed from inbox' : 'Unmatched',
                            };
                            $reason = (string) ($message->review_note ?: 'No note');

                            if (str_contains($reason, 'Sender unverified') || str_contains($reason, 'Manually linked — Sender not verified')) {
                                $reason = 'Sender not recognised — check the original email before accepting.';
                            }
                        @endphp
                        <tr>
                            <td>{{ $message->received_at ? uk_datetime($message->received_at) : 'Not recorded' }}</td>
                            <td>{{ $message->from_name ?: 'Sender' }}<br>{{ $message->from_address ?: 'No address' }}</td>
                            <td><a href="{{ route('integrations.microsoft.message', $message) }}">{{ $message->subject ?: 'No subject' }}</a></td>
                            <td>{{ is_array($found) ? ($found['reference'] ?? 'Not detected') : ($message->quotation?->reference ?: ($message->suggestedQuotation?->reference ?: 'Not detected')) }}</td>
                            <td>{{ is_array($found) ? ($found['code'] ?? 'Not detected') : 'Not detected' }}</td>
                            <td>{{ $named?->displayName() ?: 'Not suggested' }}</td>
                            <td>{{ $status }}</td>
                            <td>{{ $reason }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </section>
    @endif
    </div>
@endsection
