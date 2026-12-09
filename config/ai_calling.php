<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Socifusion AI Calling
    |--------------------------------------------------------------------------
    | Retell AI runs the real-time voice agent. Zernio supplies phone numbers
    | and carrier connectivity (SIP trunk into Retell). Socifusion owns the
    | agent config, campaigns, consent, compliance, outcomes and billing.
    */
    'enabled' => (bool) env('AI_CALLING_ENABLED', true),

    // Global emergency stop: no call is placed while this is true.
    'kill_switch' => (bool) env('AI_CALLING_KILL_SWITCH', false),

    'provider' => env('AI_CALLING_PROVIDER', 'retell'),

    'retell' => [
        'base_url' => rtrim((string) env('RETELL_BASE_URL', 'https://api.retellai.com'), '/'),
        'api_key' => env('RETELL_API_KEY'),
        // Retell signs webhooks with the API key (key must carry the "webhook" badge).
        'webhook_tolerance_seconds' => 300,
        'default_voice_id' => env('RETELL_DEFAULT_VOICE_ID', 'retell-Cimo'),
        'import_transport' => env('RETELL_IMPORT_TRANSPORT', 'TCP'),
        // Retell data_storage_setting. Recordings are kept only when the organization turns recording on.
        'storage_recording_off' => env('RETELL_STORAGE_RECORDING_OFF', 'everything_except_pii'),
        'storage_recording_on' => env('RETELL_STORAGE_RECORDING_ON', 'everything'),
    ],

    'zernio' => [
        // Voice API lives under /api/v1 (the inbox/WhatsApp client uses a different base).
        'base_url' => rtrim((string) env('ZERNIO_VOICE_BASE_URL', 'https://zernio.com/api'), '/'),
        'api_key' => env('ZERNIO_API_KEY'),
        // The account is shared with other products: this app only buys and lists numbers in its
        // own profile. It is found by name and created on the first purchase, unless an ID is set.
        'profile_id' => env('ZERNIO_PROFILE_ID'),
        // A developer's copy gets its own, so it can never take over a live number.
        'profile_name' => env('ZERNIO_PROFILE_NAME') ?: (env('APP_ENV') === 'local' ? 'Socifusion Local' : 'Socifusion'),
        'retell_sip_host' => env('ZERNIO_RETELL_SIP_HOST', 'sip.retellai.com'),
        'retell_sip_port' => (int) env('ZERNIO_RETELL_SIP_PORT', 5060),
        'retell_sip_transport' => env('ZERNIO_RETELL_SIP_TRANSPORT', 'tcp'),
    ],

    'webhook_path' => '/api/v2/provider-events/retell',

    'numbers' => [
        // Let customers get a brand-new number from the app (billed monthly to the platform account).
        'allow_purchase' => (bool) env('AI_CALLING_ALLOW_NUMBER_PURCHASE', true),
        // Everyone calls from the numbers the platform owner bought; customers cannot get their own.
        // Calls one workspace may make a day on shared numbers. 0 = no limit.
        'shared_daily_calls' => (int) env('AI_CALLING_SHARED_DAILY_CALLS', 0),
        'shared_mode' => (bool) env('AI_CALLING_SHARED_NUMBERS', false),
        'max_per_organization' => (int) env('AI_CALLING_MAX_NUMBERS', 3),
        // Credits charged per number when added and every month after (0 = free).
        'monthly_fee_credits' => (float) env('AI_CALLING_NUMBER_FEE_CREDITS', 0),
    ],

    /*
    | Billing. Placeholder numbers: set these from real Retell + Zernio invoices
    | before charging customers. 1 credit = credit_value_cents of provider cost
    | at cost; customers are charged cost * markup.
    */
    'billing' => [
        // Where customers buy more credits (checkout / JVZoo / support link). Empty = show "contact support".
        'purchase_url' => env('AI_CALLING_CREDITS_PURCHASE_URL'),
        'support_email' => env('AI_CALLING_SUPPORT_EMAIL'),
        // true = no credit limits: calls never wait for credits (usage is still recorded). false = credits apply.
        'unlimited' => (bool) env('AI_CALLING_UNLIMITED', false),
        'credit_value_cents' => (float) env('AI_CALLING_CREDIT_VALUE_CENTS', 10),
        'markup' => (float) env('AI_CALLING_MARKUP', 2.0),
        // Retell reports its own cost; Zernio carrier cost is added as an estimate per started minute.
        'estimated_carrier_cents_per_minute' => (float) env('AI_CALLING_CARRIER_CENTS_PER_MIN', 9),
        'low_balance_credits' => (float) env('AI_CALLING_LOW_BALANCE_CREDITS', 100),
    ],

    'defaults' => [
        'calling_hours_start' => '09:00',
        'calling_hours_end' => '17:00',
        'calling_days' => [1, 2, 3, 4, 5],
        'max_concurrent' => 2,
        'daily_call_limit' => 100,
        'max_attempts' => 2,
        'retry_interval_minutes' => 240,
        'max_call_seconds' => 600,
    ],

    'scheduler_batch_size' => 25,

    // Concurrency caps across campaigns. Zernio allows 10 concurrent calls per team by default.
    'org_max_concurrent' => (int) env('AI_CALLING_ORG_MAX_CONCURRENT', 5),
    'provider_max_concurrent' => (int) env('AI_CALLING_PROVIDER_MAX_CONCURRENT', 10),
];
