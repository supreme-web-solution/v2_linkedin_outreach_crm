<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY', env('RESEND_KEY')),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'ops' => [
        'slack_webhook_url' => env('OPS_SLACK_WEBHOOK_URL'),
        'alert_daily_limit_hits' => env('OPS_ALERT_DAILY_LIMITS', true),
        'alert_queue_health' => env('OPS_ALERT_QUEUE_HEALTH', true),
        'alert_failed_jobs_threshold' => (int) env('OPS_ALERT_FAILED_JOBS_THRESHOLD', 10),
        'alert_queue_depth_threshold' => (int) env('OPS_ALERT_QUEUE_DEPTH_THRESHOLD', 200),
        'monitored_queues' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('OPS_MONITORED_QUEUES', 'outreach,campaigns,webhooks,default,enrichment'))
        ))),
    ],

    'openai' => [
        'key' => env('OPENAI_API_KEY', env('OPENAI_KEY')),
        'image_model' => env('OPENAI_IMAGE_MODEL', 'gpt-image-2'),
    ],

    'cloudinary' => [
        'url' => env('CLOUDINARY_URL'),
        'cloud_name' => env('CLOUDINARY_CLOUD_NAME'),
        'api_key' => env('CLOUDINARY_API_KEY'),
        'api_secret' => env('CLOUDINARY_API_SECRET'),
    ],

    'chatgpt' => [
        'key' => env('OPENAI_API_KEY', env('OPENAI_KEY')),
    ],

    'rapidapi' => [
        'key' => env('RAPIDAPI_KEY'),
        'allowed_hosts' => array_filter(array_map('trim', explode(',', env('RAPIDAPI_ALLOWED_HOSTS', 'linkedin-data-api.p.rapidapi.com,li-data-scraper.p.rapidapi.com,fresh-linkedin-profile-data.p.rapidapi.com')))),
    ],

    'skrapp' => [
        'key' => env('SKRAPP_EMAIL_FINDER_KEY'),
    ],

    'email_scraping' => [
        // Per-user daily LinkedIn profile contact lookups (email/phone enrich).
        'daily_limit_per_user' => (int) env('DAILY_EMAIL_SCRAPING_LIMIT', 100),
        // Max leads queued per Enrich / Prepare click (Leads + Outreach).
        // Also used as the in-flight cap: no new click while this many are already pending.
        'batch_size' => (int) env('EMAIL_ENRICHMENT_BATCH_SIZE', 25),
        // Worker chunk size — FullEnrich polls up to ~90s each; keep jobs small vs 900s timeout.
        'job_chunk_size' => (int) env('EMAIL_ENRICHMENT_JOB_CHUNK_SIZE', 5),
        'job_chunk_stagger_seconds' => (int) env('EMAIL_ENRICHMENT_JOB_CHUNK_STAGGER_SECONDS', 3),
    ],

    'fullenrich' => [
        'api_key' => env('FULLENRICH_API_KEY'),
        'base_url' => env('FULLENRICH_BASE_URL', 'https://app.fullenrich.com/api/v2'),
        'poll_timeout_seconds' => (int) env('FULLENRICH_POLL_TIMEOUT_SECONDS', 90),
        'poll_interval_seconds' => (int) env('FULLENRICH_POLL_INTERVAL_SECONDS', 5),
        'request_timeout_seconds' => (int) env('FULLENRICH_REQUEST_TIMEOUT_SECONDS', 30),
    ],

    'competitor_followers' => [
        'company_posts_limit' => env('COMPETITOR_POSTS_LIMIT', 15),
        'page_size' => env('COMPETITOR_PAGE_SIZE', 100),
        'max_engagers_per_post' => env('COMPETITOR_MAX_ENGAGERS_PER_POST', 500),
        'max_posts_scan' => env('COMPETITOR_MAX_POSTS_SCAN', 30),
    ],

    /*
    | Per-user daily action caps + pacing to stay within Unipile / LinkedIn
    | conventional-usage limits. Caps of 0 or less mean "unlimited".
    | Invite caps (daily_invites / daily_noted_invites) defer until the next
    | rolling window (~daily_window_hours). Other Soci pacing caps defer
    | ~daily_resume_after_hours then open a fresh window. Provider hard-limits
    | still cool down separately via TemporaryLimitGuard.
    */
    'unipile_pacing' => [
        'daily_invites' => (int) env('UNIPILE_DAILY_INVITE_CAP', 40),
        // LinkedIn typically allows ~5 connection invites WITH a personal note per day.
        'daily_noted_invites' => (int) env('UNIPILE_DAILY_NOTED_INVITE_CAP', 5),
        'daily_new_chats' => (int) env('UNIPILE_DAILY_NEW_CHAT_CAP', 60),
        'daily_messages' => (int) env('UNIPILE_DAILY_MESSAGE_CAP', 200),
        // Instagram/Meta is much stricter than LinkedIn — keep DMs human-paced.
        'instagram_daily_dms' => (int) env('UNIPILE_INSTAGRAM_DAILY_DM_CAP', 15),
        'instagram_daily_dms_warmup' => (int) env('UNIPILE_INSTAGRAM_DAILY_DM_WARMUP_CAP', 5),
        'instagram_hourly_dms' => (int) env('UNIPILE_INSTAGRAM_HOURLY_DM_CAP', 3),
        'instagram_hourly_dms_warmup' => (int) env('UNIPILE_INSTAGRAM_HOURLY_DM_WARMUP_CAP', 2),
        'instagram_lead_stagger_seconds' => (int) env('UNIPILE_INSTAGRAM_LEAD_STAGGER_SECONDS', 300),
        'instagram_lead_stagger_warmup_seconds' => (int) env('UNIPILE_INSTAGRAM_LEAD_STAGGER_WARMUP_SECONDS', 480),
        'instagram_lead_stagger_jitter_seconds' => (int) env('UNIPILE_INSTAGRAM_LEAD_STAGGER_JITTER_SECONDS', 90),
        'instagram_handle_retry_min_minutes' => (int) env('UNIPILE_INSTAGRAM_HANDLE_RETRY_MIN_MINUTES', 20),
        'instagram_handle_retry_max_minutes' => (int) env('UNIPILE_INSTAGRAM_HANDLE_RETRY_MAX_MINUTES', 35),
        // Non-invite Soci pacing: pause ~1h then open a fresh window.
        // Invite caps use the next rolling window instead (see UnipileDailyActionLimiter).
        'daily_resume_after_hours' => (int) env('UNIPILE_DAILY_RESUME_AFTER_HOURS', 1),
        'daily_resume_jitter_min_minutes' => (int) env('UNIPILE_DAILY_RESUME_JITTER_MIN_MINUTES', 5),
        'daily_resume_jitter_max_minutes' => (int) env('UNIPILE_DAILY_RESUME_JITTER_MAX_MINUTES', 20),
        'daily_window_hours' => (int) env('UNIPILE_DAILY_WINDOW_HOURS', 24),
        'instagram_warmup_days' => (int) env('UNIPILE_INSTAGRAM_WARMUP_DAYS', 7),
        // Quiet period after connecting Instagram — keep short so owners aren't blocked for half a day.
        'instagram_quiet_hours_after_connect' => (int) env('UNIPILE_INSTAGRAM_QUIET_HOURS_AFTER_CONNECT', 1),
        // Bulk "start all chats": seconds between each queued chat + random jitter
        'chat_launch_stagger_seconds' => (int) env('UNIPILE_CHAT_LAUNCH_STAGGER_SECONDS', 8),
        'chat_launch_jitter_seconds' => (int) env('UNIPILE_CHAT_LAUNCH_JITTER_SECONDS', 7),
        // Random pause between chained profile lookups (email enrichment batches)
        'profile_lookup_delay_min_ms' => (int) env('UNIPILE_PROFILE_LOOKUP_DELAY_MIN_MS', 8000),
        'profile_lookup_delay_max_ms' => (int) env('UNIPILE_PROFILE_LOOKUP_DELAY_MAX_MS', 20000),
        // Random pause between paginated harvest calls (competitor engagers)
        'harvest_page_delay_min_ms' => (int) env('UNIPILE_HARVEST_PAGE_DELAY_MIN_MS', 800),
        'harvest_page_delay_max_ms' => (int) env('UNIPILE_HARVEST_PAGE_DELAY_MAX_MS', 2500),
        // Serialize Unipile calls per LinkedIn account across features (enrich/harvest/outreach).
        'account_lock_seconds' => (int) env('UNIPILE_ACCOUNT_LOCK_SECONDS', 25),
        'account_lock_wait_seconds' => (int) env('UNIPILE_ACCOUNT_LOCK_WAIT_SECONDS', 20),
        // Max ProcessOutreachLeadJob handlers running at once per user (others wait in queue).
        'outreach_inflight_per_user' => (int) env('OUTREACH_INFLIGHT_PER_USER', 2),
        // Max ProcessCampaignLeadJob handlers running at once per user (classic campaigns).
        'campaign_inflight_per_user' => (int) env('CAMPAIGN_INFLIGHT_PER_USER', 2),
        // Seconds between queued lead jobs on launch (reduces LinkedIn burst 422s).
        'campaign_lead_stagger_seconds' => (int) env('CAMPAIGN_LEAD_STAGGER_SECONDS', 60),
        'outreach_lead_stagger_seconds' => (int) env('OUTREACH_LEAD_STAGGER_SECONDS', 60),
        // Cool-down window when Unipile returns cannot_resend_yet / temporary provider limit.
        'temp_limit_min_minutes' => (int) env('UNIPILE_TEMP_LIMIT_MIN_MINUTES', 45),
        'temp_limit_max_minutes' => (int) env('UNIPILE_TEMP_LIMIT_MAX_MINUTES', 90),
        // After N API 422 temp-limit hits the same day, pause until next day (stop hourly hammering).
        'temp_limit_escalate_after' => (int) env('UNIPILE_TEMP_LIMIT_ESCALATE_AFTER', 2),
        // Provider 502/503/504: short retries, then longer backoff, then stop hammering.
        'provider_outage_short_retries' => (int) env('UNIPILE_PROVIDER_OUTAGE_SHORT_RETRIES', 6),
        'provider_outage_long_min_minutes' => (int) env('UNIPILE_PROVIDER_OUTAGE_LONG_MIN_MINUTES', 30),
        'provider_outage_long_max_minutes' => (int) env('UNIPILE_PROVIDER_OUTAGE_LONG_MAX_MINUTES', 60),
        'provider_outage_give_up_after' => (int) env('UNIPILE_PROVIDER_OUTAGE_GIVE_UP_AFTER', 12),
        // Lease TTL for in-flight slots — frees the counter if a worker dies mid-job.
        'inflight_lease_seconds' => (int) env('INFLIGHT_LEASE_SECONDS', 1800),
        // Lead readiness / Prepare contacts — same as EMAIL_ENRICHMENT_BATCH_SIZE unless overridden.
        'contact_prep_batch_size' => (int) env(
            'OUTREACH_CONTACT_PREP_BATCH_SIZE',
            env('EMAIL_ENRICHMENT_BATCH_SIZE', 25)
        ),
    ],

    'unipile' => [
        // Unipile API v2 — single host (no per-tenant DSN). Paths are relative to this root.
        'base_url' => env('UNIPILE_BASE_URL', 'https://api.unipile.com/v2'),
        // Last-resort ISO country if we cannot infer from the user's timezone or request.
        'default_country' => env('UNIPILE_DEFAULT_COUNTRY', 'US'),
        // Proxy country used for every new connection. Unipile does not offer proxies in every country
        // (Nigeria, for one, is refused for Instagram), so a fixed one avoids failed connections.
        // Set it empty to go back to matching each person's own country.
        'proxy_country' => env('UNIPILE_PROXY_COUNTRY', 'US'),
        'api_key' => env('UNIPILE_API_KEY'),
        'webhook_secret' => env('UNIPILE_WEBHOOK_SECRET'),
        // Paste this path in Unipile Dashboard → Webhooks (v2 event endpoint).
        // Required events: message.new, message.reaction.new, message.receipt.read,
        // message.receipt.delivery, relation.new, account.status.disconnected,
        // account.status.errored, account.status.running, account.reconnect, account.add,
        // email.new, email.new.bounce, tracking.open, tracking.click,
        // calendar.event.new, calendar.event.update (if Call Manager calendars are used).
        'webhook_callback_path' => env('UNIPILE_WEBHOOK_CALLBACK_PATH', '/unipile/callback'),
        'mock' => env('UNIPILE_MOCK', false),
        // Relative paths under UNIPILE_BASE_URL. Account-scoped routes are prefixed with /{account_id}.
        'endpoints' => [
            'hosted_auth_link'   => env('UNIPILE_ENDPOINT_HOSTED_AUTH_LINK', '/auth/link'),
            'auth_intent'        => env('UNIPILE_ENDPOINT_AUTH_INTENT', '/auth/intent'),
            'auth_checkpoint'    => env('UNIPILE_ENDPOINT_AUTH_CHECKPOINT', '/auth/checkpoint'),
            'list_accounts'      => env('UNIPILE_ENDPOINT_LIST_ACCOUNTS', '/accounts'),
            'get_account'        => env('UNIPILE_ENDPOINT_GET_ACCOUNT', '/accounts/%s'),
            'delete_account'     => env('UNIPILE_ENDPOINT_DELETE_ACCOUNT', '/accounts/%s'),
            'search'             => env('UNIPILE_ENDPOINT_SEARCH', '/linkedin/search'),
            'send_invitation'    => env('UNIPILE_ENDPOINT_SEND_INVITATION', '/users/me/relation-requests'),
            'list_invitations'   => env('UNIPILE_ENDPOINT_LIST_INVITATIONS', '/users/me/relation-requests'),
            'accept_invitation'  => env('UNIPILE_ENDPOINT_ACCEPT_INVITATION', '/users/me/relation-requests'),
            'withdraw_invitation'=> env('UNIPILE_ENDPOINT_WITHDRAW_INVITATION', '/users/me/relation-requests/%s/cancel'),
            'profile_action'     => env('UNIPILE_ENDPOINT_PROFILE_ACTION', '/users/%s'),
            'start_chat'         => env('UNIPILE_ENDPOINT_START_CHAT', '/chats/send'),
            'list_chats'         => env('UNIPILE_ENDPOINT_LIST_CHATS', '/chats'),
            'send_message'       => env('UNIPILE_ENDPOINT_SEND_MESSAGE', '/chats/%s/messages/send'),
            'list_messages'      => env('UNIPILE_ENDPOINT_LIST_MESSAGES', '/chats/%s/messages'),
            'send_email'         => env('UNIPILE_ENDPOINT_SEND_EMAIL', '/emails/send'),
            'list_emails'        => env('UNIPILE_ENDPOINT_LIST_EMAILS', '/emails'),
            'list_calendars'     => env('UNIPILE_ENDPOINT_LIST_CALENDARS', '/calendars'),
            'calendar_events'    => env('UNIPILE_ENDPOINT_CALENDAR_EVENTS', '/calendars/%s/events'),
            'calendar_event'     => env('UNIPILE_ENDPOINT_CALENDAR_EVENT', '/calendars/%s/events/%s'),
            'create_post'        => env('UNIPILE_ENDPOINT_CREATE_POST', '/posts'),
            // Classic LinkedIn search splits by resource in v2 (api/category body fields removed).
            'search_people'      => env('UNIPILE_ENDPOINT_SEARCH_PEOPLE', '/linkedin/search/people'),
            'search_companies'   => env('UNIPILE_ENDPOINT_SEARCH_COMPANIES', '/linkedin/search/companies'),
            'search_posts'       => env('UNIPILE_ENDPOINT_SEARCH_POSTS', '/linkedin/search/posts'),
        ],
    ],

    /*
    | Mindcase — Instagram (and other) public profile data for lead discovery.
    | Get a key at https://console.mindcase.co — Bearer mk_live_...
    | Docs: https://mindcase.co/api/instagram/profiles
    */
    'mindcase' => [
        'api_key' => env('MINDCASE_API_KEY'),
        'base_url' => env('MINDCASE_BASE_URL', 'https://api.mindcase.co'),
        // HTTP ?wait=true timeout; also floors scaled budgets (seconds).
        'timeout' => (int) env('MINDCASE_TIMEOUT', 300),
        'poll_seconds' => (int) env('MINDCASE_POLL_SECONDS', 2),
        // Floor for poll loops; actual attempts scale with maxResults (up to 100).
        'max_poll_attempts' => (int) env('MINDCASE_MAX_POLL_ATTEMPTS', 90),
        // Hard ceiling for one Instagram search (wait/poll). Keep < Horizon job timeout (~900s).
        'poll_timeout_seconds' => (int) env('MINDCASE_POLL_TIMEOUT_SECONDS', 600),
    ],

];
