<?php

return [
    'environment' => env('EOLAS_INTEGRATIONS_ENV', env('APP_ENV', 'local')),
    'demo_journey_seed' => (bool) env('EOLAS_ALLOW_DEMO_JOURNEY_SEED', false),
    'timeout_seconds' => (int) env('EOLAS_INTEGRATIONS_TIMEOUT', 15),
    'retry_times' => (int) env('EOLAS_INTEGRATIONS_RETRIES', 2),

    /*
     * Website senders stay off until a UAT host is approved.
     * Point EOLAS_INGEST_URL at https://<uat-host>/integrations/events
     * and set EOLAS_WEBSITE_SENDERS_ENABLED=true only for that approved host.
     * Each product also needs its own EOLAS_INGEST_GAP_SECRET or
     * EOLAS_INGEST_WEDDING_SECRET. The sender signs
     * "{unix-timestamp}\n{raw-json}" with HMAC-SHA256 and sends
     * X-Eolas-Timestamp and X-Eolas-Signature. It does not call Open GI.
     */
    'website_senders' => [
        'enabled' => (bool) env('EOLAS_WEBSITE_SENDERS_ENABLED', false),
        'endpoint' => env('EOLAS_INGEST_URL'),
        'timeout_seconds' => (int) env('EOLAS_WEBSITE_SENDER_TIMEOUT', 10),
        'retry_times' => (int) env('EOLAS_WEBSITE_SENDER_RETRIES', 2),
        'retry_milliseconds' => (int) env('EOLAS_WEBSITE_SENDER_RETRY_MS', 0),
    ],

    'ingestion' => [
        'tolerance_seconds' => 300,
        'sources' => [
            'gap' => [
                'secret' => env('EOLAS_INGEST_GAP_SECRET'),
                'brand_code' => env('EOLAS_GAP_BRAND', 'RIV'),
            ],
            'wedding' => [
                'secret' => env('EOLAS_INGEST_WEDDING_SECRET'),
                'brand_code' => env('EOLAS_WEDDING_BRAND', 'RIV'),
            ],
        ],
    ],

    'providers' => [
        /*
         * Confirmed from the original taxi scripts, and left disabled:
         * POST JSON https://oneanswer-sales-uat.nextventure.co.uk/api/getDVLAAPI
         * POST JSON https://oneanswer-sales-uat.nextventure.co.uk/api/getEnumerationAPI
         * Licensing is getEnumerationAPI with Type TaxiLicenceAuth.
         * enumerations.php instead sends GET with a JSON body to
         * https://riviera-sales.nextventure.co.uk/api/getEnumerationAPI.
         * The UAT client follows the UAT script and uses POST.
         * Quote hosts in db.php and db_release.php are not set as the UAT quote URL:
         * https://riviera-sales.nextventure.co.uk/api/NewBusinessQuote
         * https://riviera-sales-release.nextventure.co.uk/api/NewBusinessQuote
         * All three operations use HTTP basic authentication.
         * The full public journey sends Source FQT. Quick quote Source is SQT.
         * Courier Source SQC is a different product and is not called.
         * Private Car UAT uses product MV, vehicle type PC and source GCTM,
         * taken from stored quotation 4178457. Product TX and VehicleType TX
         * stay on Taxi only.
         */
        'nvt' => [
            'enabled' => (bool) env('NVT_ENABLED', false),
            'quote_authorised' => (bool) env('NVT_QUOTE_AUTHORISED', false),
            'vehicle_lookup_enabled' => (bool) env('NVT_VEHICLE_LOOKUP_ENABLED', false),
            'environment' => env('NVT_ENVIRONMENT', 'uat'),
            'taxi_environment' => env('NVT_TAXI_ENVIRONMENT', 'live'),
            'intermediary' => env('NVT_INTERMEDIARY', 'riviera'),
            'username' => env('NVT_BASIC_USERNAME'),
            'password' => env('NVT_BASIC_PASSWORD'),
            'sources' => [
                'full_quote' => 'FQT',
                'quick_quote' => 'SQT',
            ],
            'timeout_seconds' => (int) env('NVT_TIMEOUT', 15),
            'quote_timeout_seconds' => (int) env('NVT_QUOTE_TIMEOUT', 60),
            'lookup_timeout_seconds' => (int) env('NVT_LOOKUP_TIMEOUT', 30),
            'enumeration_timeout_seconds' => (int) env('NVT_ENUMERATION_TIMEOUT', 8),
            'endpoints' => [
                'uat' => [
                    'quote' => env('NVT_UAT_QUOTE_URL'),
                    'vehicle' => env('NVT_UAT_VEHICLE_URL'),
                    'enumeration' => env('NVT_UAT_ENUMERATION_URL'),
                ],
                'live' => [
                    'quote' => env('NVT_LIVE_QUOTE_URL') ?: 'https://riviera-sales.nextventure.co.uk/api/NewBusinessQuote',
                    'vehicle' => env('NVT_LIVE_VEHICLE_URL'),
                    'enumeration' => env('NVT_LIVE_ENUMERATION_URL') ?: 'https://riviera-sales.nextventure.co.uk/api/getEnumerationAPI',
                ],
            ],
            /*
             * Private Car is a separate product. No product code, vehicle type, or source
             * is confirmed, so this stays unable to send. Taxi credentials above are not copied here.
             * Broker usernames stay empty until that broker's Private Car access is authorised.
             */
            'private_car' => [
                'enabled' => (bool) env('NVT_PRIVATE_CAR_ACTIVATED', false),
                'activated' => (bool) env('NVT_PRIVATE_CAR_ACTIVATED', false),
                'quote_url' => env('NVT_G2I_QUOTE_URL'),
                'username' => env('NVT_G2I_USERNAME'),
                'password' => env('NVT_G2I_PASSWORD'),
                'test_preset' => filter_var(env('NVT_G2I_TEST_PRESET', false), FILTER_VALIDATE_BOOL),
                'product_code' => env('NVT_PRIVATE_CAR_PRODUCT_CODE') ?: null,
                'vehicle_type' => env('NVT_PRIVATE_CAR_VEHICLE_TYPE') ?: null,
                'source' => env('NVT_PRIVATE_CAR_SOURCE') ?: null,
                'intermediary' => env('NVT_PRIVATE_CAR_INTERMEDIARY', 'G2I'),
                'brands' => [
                    'HBR' => [
                        'enabled' => false,
                        'username' => env('NVT_HBR_USERNAME'),
                        'password' => env('NVT_HBR_PASSWORD'),
                    ],
                    'G2I' => [
                        'enabled' => false,
                        'username' => env('NVT_G2I_USERNAME'),
                        'password' => env('NVT_G2I_PASSWORD'),
                    ],
                ],
            ],
        ],
        /*
         * getAddress.io autocomplete and retrieval. The key stays on the server.
         * Leave disabled until an authorised key and its permitted use are configured.
         */
        'getaddress' => [
            'enabled' => (bool) env('GETADDRESS_ENABLED', false),
            'api_key' => env('GETADDRESS_API_KEY'),
            'autocomplete_url' => 'https://api.getAddress.io/autocomplete',
            'retrieve_url' => 'https://api.getAddress.io/get',
            'timeout_seconds' => 6,
        ],
        /*
         * Ideal Postcodes autocomplete. The key stays on the server.
         * Used in preference to getAddress when it is enabled.
         */
        'ideal_postcodes' => [
            'enabled' => (bool) env('IDEAL_POSTCODES_ENABLED', false),
            'api_key' => env('IDEAL_POSTCODES_API_KEY'),
            'autocomplete_url' => 'https://api.ideal-postcodes.co.uk/v1/autocomplete/addresses',
            'timeout_seconds' => 6,
        ],
        'brooms' => [
            'enabled' => (bool) env('BROOMS_ENABLED', false),
            'simulate' => env('BROOMS_SIMULATE'),
            'licence_key' => env('BROOMS_LICENCE_KEY'),
            'mars_reference' => env('BROOMS_MARS_REFERENCE'),
            'b_number' => env('BROOMS_B_NUMBER'),
            'branch' => env('BROOMS_BRANCH', '0'),
            'timeout_seconds' => 30,
            'policy_types' => [
                'gap' => 'GP',
                'wedding' => 'WD',
            ],
            /*
             * Open Interchange bpy/Brand. This is not a Hosted eQuotes field.
             * A null code is unconfirmed and must not be replaced with the display name.
             */
            'brand_codes' => [
                'RIV' => 'Riviera',
                'HBR' => null,
            ],
        ],
        /*
         * Open GI OpenInterchange processMessage / create-apm.
         * This prepares a broker prospect before payment. It is not Hosted
         * Quotes getQuote or sendToBroker, and it does not bind cover.
         * Credentials stay in the environment. TX is the taxi product code
         * and is rejected for Private Car. Leave the policy type empty until
         * Open GI confirms the Private Car value. Transmission stays off
         * unless both enabled and transmit are set for an authorised test.
         */
        'open_gi_interchange' => [
            'enabled' => (bool) env('OPEN_GI_INTERCHANGE_ENABLED', false),
            'transmit' => (bool) env('OPEN_GI_INTERCHANGE_TRANSMIT', false),
            'wsdl' => env('OPEN_GI_INTERCHANGE_WSDL'),
            'branch' => (string) env('OPEN_GI_INTERCHANGE_BRANCH', '1'),
            'queue' => (string) env('OPEN_GI_INTERCHANGE_QUEUE', '1'),
            /*
             * Riviera Taxi create-apm is authorised for branch 0.
             * This does not switch transmission on, and it does not retarget
             * a prospect already created on another branch.
             * Brand is not written into P.PY. GAP create-brooms uses bpy/Brand.
             */
            'routes' => [
                'RIV' => [
                    'taxi' => [
                        'branch' => '0',
                        'authorised' => true,
                    ],
                ],
            ],
            'mars_reference' => env('OPEN_GI_INTERCHANGE_MARS_REFERENCE'),
            'b_number' => env('OPEN_GI_INTERCHANGE_BNUMBER'),
            'licence_key' => env('OPEN_GI_INTERCHANGE_LICENCE_KEY'),
            'private_car_policy_type' => env('OPEN_GI_INTERCHANGE_PRIVATE_CAR_PTYPE'),
            'policy_type_verified' => (bool) env('OPEN_GI_INTERCHANGE_PTYPE_VERIFIED', false),
            'exec' => env('OPEN_GI_INTERCHANGE_EXEC'),
            'timeout_seconds' => (int) env('OPEN_GI_INTERCHANGE_TIMEOUT', 30),
        ],
        /*
         * Branch 0 historical lookup. The branch is fixed at 0 and cannot be
         * taken from the browser. No read operation is verified, so enabling
         * this flag does not authorise a SOAP call.
         */
        'open_gi_history' => [
            'enabled' => (bool) env('OPEN_GI_HISTORY_ENABLED', false),
            'branch' => '0',
        ],
        'openquote' => [
            'enabled' => (bool) env('OPENQUOTE_ENABLED', false),
        ],
        'open_gi_export_test' => [
            'enabled' => filter_var(env('OPEN_GI_EXPORT_TEST_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'branch' => '1',
        ],
        /*
         * Read-only export-apm lookup on live branch 0. The branch is fixed
         * in OpenGiProspectLookup and is not taken from the browser. Send to
         * Broker stays on OPEN_GI_INTERCHANGE_BRANCH.
         */
        'open_gi_lookup' => [
            'enabled' => filter_var(env('OPEN_GI_LOOKUP_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'branch' => '0',
            'brands' => array_values(array_filter(array_map(
                trim(...),
                explode(',', (string) env('OPEN_GI_LOOKUP_BRANDS', 'HBR')),
            ))),
        ],
        /*
         * Compare the Market is not connected. No credentials, schema, or
         * commercial agreement are stored. The quotation journey must not call it.
         */
        'ionad' => [
            'enabled' => (bool) env('IONAD_AUTOFILL_ENABLED', true),
            'code_ttl_minutes' => (int) env('IONAD_CODE_TTL_MINUTES', 10),
        ],
        'compare_the_market' => [
            'enabled' => false,
            'documented' => false,
        ],
        /*
         * Open GI Hosted eQuotes. This is separate from Open Interchange / create-brooms.
         * RequestorID and BrokerReference are different values and stay in the environment.
         * Riviera and All Sport share one account. Got 2 Insure does not.
         * external_calls_authorised must stay false until a named UAT call is approved.
         * Home rating is not enabled from configuration.
         */
        'hosted_quotes' => [
            'external_calls_authorised' => (bool) env('HOSTED_QUOTES_EXTERNAL_CALLS', false),
            /*
             * Read-only Live lookups: list names, list values and vehicle specifications.
             * This does not authorise getQuote.
             */
            'lookups_authorised' => (bool) env('HOSTED_QUOTES_LOOKUPS', true),
            /*
             * Diagnostic Motor getQuote for authorised administrators.
             * Production ignores this flag. A blank value is on in the local environment only.
             */
            'uat_diagnostic_rating' => filter_var(
                env('HOSTED_QUOTES_UAT_DIAGNOSTIC_RATING', env('APP_ENV') === 'local'),
                FILTER_VALIDATE_BOOL,
            ),
            'enumeration_retrieval_authorised' => (bool) env('HOSTED_QUOTES_ENUMERATION_RETRIEVAL', false),
            /*
             * All Sport uses the Live Hosted eQuotes service. This flag is the
             * separate permission to send getQuote. Configuration does not grant it.
             */
            'live_quote_authorised' => (bool) env('HOSTED_QUOTES_LIVE_QUOTE_AUTHORISED', false),
            /*
             * Simulated broker handoff for local development and the test suite.
             * The simulator also refuses the production environment, and it never calls sendToBroker.
             */
            'simulate_broker_handoff' => filter_var(
                env('HOSTED_QUOTES_SIMULATE_BROKER_HANDOFF', in_array(env('APP_ENV'), ['local', 'testing'], true)),
                FILTER_VALIDATE_BOOL,
            ),
            'motor_xsd' => (static function (): string {
                $bundled = resource_path('schemas/open-gi/HostedQuoteRiskMotor.xsd');
                $configured = env('HOSTED_QUOTES_MOTOR_XSD');
                $configured = is_string($configured) ? trim($configured) : '';

                if ($configured === '') {
                    return $bundled;
                }

                if (! str_starts_with($configured, '/')) {
                    $configured = base_path($configured);
                }

                return is_file($configured) ? $configured : $bundled;
            })(),
            'environment' => env('HOSTED_QUOTES_ENVIRONMENT', 'live'),
            'country' => 'UK',
            'timeout_seconds' => (int) env('HOSTED_QUOTES_TIMEOUT', 20),
            'retry_times' => (int) env('HOSTED_QUOTES_RETRIES', 2),
            'wsdl' => [
                'uat' => 'https://openquote.openecommerce.co.uk/OpenQuote/HostedQuotes?wsdl',
                'live' => 'https://openquote.co.uk/OpenQuote/HostedQuotes?wsdl',
            ],
            'endpoint' => [
                'uat' => 'https://openquote.openecommerce.co.uk/OpenQuote/HostedQuotes',
                'live' => 'https://openquote.co.uk/OpenQuote/HostedQuotes',
            ],
            'accounts' => [
                'riviera_group' => [
                    'storage_brand' => 'RIV',
                    'requestor_id' => env('HOSTED_QUOTES_RIV_REQUESTOR_ID'),
                    'broker_reference' => env('HOSTED_QUOTES_RIV_BROKER_REFERENCE'),
                    'branch' => env('HOSTED_QUOTES_RIV_BRANCH'),
                    'select_list' => env('HOSTED_QUOTES_RIV_PRIVATE_CAR_SELECT_LIST'),
                    'select_lists' => [
                        'uat' => env('HOSTED_QUOTES_RIV_PRIVATE_CAR_SELECT_LIST_UAT', env('HOSTED_QUOTES_RIV_PRIVATE_CAR_SELECT_LIST')),
                        'live' => env('HOSTED_QUOTES_RIV_PRIVATE_CAR_SELECT_LIST_LIVE', '1'),
                    ],
                    'requestor_setting' => 'HOSTED_QUOTES_RIV_REQUESTOR_ID',
                ],
            ],
            'brands' => [
                'RIV' => [
                    'account' => 'riviera_group',
                ],
                'HBR' => [
                    'account' => 'riviera_group',
                ],
                'G2I' => [
                    'requestor_id' => env('HOSTED_QUOTES_G2I_REQUESTOR_ID'),
                    'broker_reference' => env('HOSTED_QUOTES_G2I_BROKER_REFERENCE'),
                    'requestor_setting' => 'HOSTED_QUOTES_G2I_REQUESTOR_ID',
                ],
            ],
        ],
        'gap' => [
            'enabled' => (bool) env('GAP_ENABLED', false),
        ],
        'wedding' => [
            'enabled' => (bool) env('WEDDING_ENABLED', false),
        ],
        'cycle' => [
            'enabled' => (bool) env('CYCLE_ENABLED', false),
        ],
        'rent_guarantee' => [
            'enabled' => (bool) env('RENT_ENABLED', false),
        ],
    ],

    /*
     * Private Car provider by brand code. Display names are not used.
     * HBR is All Sport and uses the Riviera Open GI account already configured
     * under hosted_quotes. G2I uses NVT and does not rate until that rating is enabled.
     * Any other brand stays unconfigured.
     */
    'private_car' => [
        'all_sport' => [
            'rating_provider' => env('ALL_SPORT_PRIVATE_CAR_RATING_PROVIDER', 'open_gi'),
            'vehicle_provider' => env('ALL_SPORT_PRIVATE_CAR_VEHICLE_PROVIDER', 'open_gi'),
        ],
        'brands' => [
            'HBR' => [
                'rating_provider' => env('ALL_SPORT_PRIVATE_CAR_RATING_PROVIDER', 'open_gi'),
                'vehicle_provider' => env('ALL_SPORT_PRIVATE_CAR_VEHICLE_PROVIDER', 'open_gi'),
                'question_provider' => 'open_gi',
                'rating_enabled' => true,
            ],
            'G2I' => [
                'rating_provider' => 'nvt',
                'vehicle_provider' => 'nvt',
                'question_provider' => 'nvt',
                'rating_enabled' => filter_var(env('G2I_PRIVATE_CAR_RATING_ENABLED', false), FILTER_VALIDATE_BOOL),
            ],
        ],
    ],
];
