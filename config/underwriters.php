<?php

return [
    'direct_email_brands' => ['HBR'],

    /*
     * Insurer quotation email stays inside the application until a live sender is approved.
     * The array and log mailers accept a message without delivering it to an insurer.
     */
    'outbound_email' => [
        'authorised' => env('EOLAS_INSURER_EMAIL_AUTHORISED', false),
        'safe_mailers' => ['array', 'log'],
        'live_mailers' => array_values(array_filter(array_map('trim', explode(',', (string) env('EOLAS_INSURER_EMAIL_LIVE_MAILERS', ''))))),
    ],

    'esign_link_minutes' => (int) env('EOLAS_ESIGN_LINK_MINUTES', 10080),

    'esign_code_minutes' => (int) env('EOLAS_ESIGN_CODE_MINUTES', 15),

    /*
     * Customer signing email uses the application mailer.
     * Development sends only to the safe test recipient through log or array.
     * Production delivery stays off until a live mailer and a separate SMS channel are approved.
     */
    'esign_email' => [
        'authorised' => env('EOLAS_ESIGN_EMAIL_AUTHORISED', false),
        'test_recipient' => env('EOLAS_ESIGN_TEST_RECIPIENT', 'esign-test@eolas.test'),
    ],

    'esign_verification' => [
        'authorised' => env('EOLAS_ESIGN_VERIFICATION_AUTHORISED', false),
        'channel' => env('EOLAS_ESIGN_VERIFICATION_CHANNEL', ''),
    ],

    /*
     * Customer quotation acceptance is separate from the earlier proposal declaration.
     * It stays unapproved until compliance approves this wording for live customers.
     */
    'esign_quotation_acceptance' => [
        'approved' => env('EOLAS_ESIGN_QUOTATION_ACCEPTANCE_APPROVED', false),
        'version' => '2026-11-18-quotation-acceptance',
        'wording' => <<<'TEXT'
I confirm that I have reviewed the quotation and accompanying documents, that the information I have provided is accurate to the best of my knowledge, and that I would like All Sport Insurance to proceed with arranging insurance on the terms shown. I understand that signing does not put cover in force. Insurance will only start once All Sport Insurance confirms that cover has been arranged.
TEXT,
    ],

    'esign_declaration' => [
        'approved' => env('EOLAS_ESIGN_DECLARATION_APPROVED', false),
        'version' => '2026-11-18',
        'wording' => <<<'TEXT'
I confirm that I have reviewed the Quotation Proposal, Statement of Fact and Insurance Product Information Document provided to me.

I confirm that the information in my Statement of Fact is true, accurate and complete to the best of my knowledge.

I am happy with the insurance proposal presented and authorise All Sport Insurance to proceed with arranging the policy on the terms and premium shown in the proposal, subject to insurer acceptance and any outstanding requirements.

I understand that signing this declaration does not automatically activate insurance cover. Cover will only commence once All Sport Insurance confirms the policy has been arranged and the start date has been agreed.
TEXT,
    ],

    'all_sport' => [
        'markets' => [
            'Ageas',
            'Aviva',
            'AXA',
            'Allianz',
            'Aurum',
            'ABC',
            'Covea',
            'Eridge',
            'ERS',
            'MeteorWrite',
            'Markerstudy',
            'Hiscox',
            'Sabre',
            'Somerset Bridge',
        ],
        'aliases' => [
            'lv brokers' => 'ABC',
            'lv' => 'ABC',
            'lv.com' => 'ABC',
            'rock services' => 'Somerset Bridge',
        ],
        'excluded' => [
            'Workflow check MGA',
        ],
    ],
];
