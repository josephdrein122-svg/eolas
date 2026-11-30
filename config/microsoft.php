<?php

return [
    /*
     * Delegated Mail.Read reads the consented mailbox. Mail.Send sends a quotation
     * acceptance from that same mailbox. Application permissions and Mail.ReadWrite
     * are not requested.
     */
    'graph' => [
        'tenant_id' => env('MICROSOFT_GRAPH_TENANT_ID'),
        'client_id' => env('MICROSOFT_GRAPH_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_GRAPH_CLIENT_SECRET'),
        'redirect_uri' => env('MICROSOFT_GRAPH_REDIRECT_URI', 'http://localhost:8101/integrations/microsoft-365/callback'),
        'mailbox' => env('MICROSOFT_GRAPH_MAILBOX', 'joe.drein@allsportinsurance.co.uk'),
        'lookback_days' => (int) env('MICROSOFT_GRAPH_LOOKBACK_DAYS', 14),
        'page_limit' => (int) env('MICROSOFT_GRAPH_PAGE_LIMIT', 5),
        'scopes' => 'openid profile offline_access User.Read Mail.Read Mail.Send',
    ],
];
