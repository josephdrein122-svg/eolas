<?php

return [
    'enabled' => (bool) env('EOLAS_AI_ENABLED', false),
    'provider' => env('EOLAS_AI_PROVIDER', 'openai'),
    'provider_approved' => (bool) env('EOLAS_AI_PROVIDER_APPROVED', false),
    'api_key' => env('EOLAS_AI_API_KEY'),
    'model' => env('EOLAS_AI_MODEL', 'gpt-4o-mini'),
    'base_url' => env('EOLAS_AI_BASE_URL', 'https://api.openai.com/v1'),
    'emergency_stop' => (bool) env('EOLAS_AI_EMERGENCY_STOP', false),
    'monthly_limit_gbp' => (float) env('EOLAS_AI_MONTHLY_LIMIT_GBP', 5),
    'daily_request_limit' => (int) env('EOLAS_AI_DAILY_LIMIT', 40),
    'input_usd_per_million' => (float) env('EOLAS_AI_INPUT_USD_PER_MILLION', 0.15),
    'output_usd_per_million' => (float) env('EOLAS_AI_OUTPUT_USD_PER_MILLION', 0.60),
    'usd_to_gbp' => (float) env('EOLAS_AI_USD_TO_GBP', 0.79),
    'permitted_brands' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('EOLAS_AI_PERMITTED_BRANDS', '')),
    ))),
    /*
     * none: the key may be stored, but no prompt, email, or customer record is transmitted.
     * aggregates: only counts that contain no personal data may be sent, and only after an administrator records that category.
     */
    'transmit' => env('EOLAS_AI_TRANSMIT', 'none'),
    'approved_categories' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('EOLAS_AI_APPROVED_CATEGORIES', '')),
    ))),
    'timeout_seconds' => (int) env('EOLAS_AI_TIMEOUT', 20),
    'minimum_comparable_quotes' => 5,
    'import' => [
        'max_kilobytes' => 20480,
        'max_files' => 40,
        'max_uncompressed_bytes' => 50 * 1024 * 1024,
        'max_message_bytes' => 2 * 1024 * 1024,
    ],
    /*
     * When true, imported historical correspondence is eligible for the six-month
     * Ask Eòlas window. Original sent dates are not rewritten.
     */
    'historical_test_mode' => (bool) env('EOLAS_AI_HISTORICAL_TEST_MODE', false),
    'historical_mailbox' => env('EOLAS_AI_MAILBOX_PATH', 'eolas-ai-emails'),
    'mailbox_max_files' => 2000,
    /*
     * Match the parsed sender domain only. A domain printed in the body,
     * a forwarded header, or a display name is not an alias by itself.
     */
    'sender_aliases' => [
        ['domains' => ['lv.com'], 'underwriter' => 'ABC', 'sender' => 'LV Brokers'],
        ['domains' => ['rock-services.co.uk'], 'underwriter' => 'Somerset Bridge', 'sender' => 'Rock Services'],
        ['domains' => ['markerstudy.com'], 'underwriter' => 'Markerstudy', 'sender' => 'Markerstudy'],
        ['domains' => ['ers.com'], 'underwriter' => 'ERS', 'sender' => 'ERS'],
    ],
    'correspondence_markets' => [
        'Ageas', 'Aviva', 'AXA', 'Allianz', 'Aurum', 'ABC', 'Covea', 'Eridge', 'ERS',
        'MeteorWrite', 'Markerstudy', 'Hiscox', 'Sabre', 'Somerset Bridge',
    ],
];
