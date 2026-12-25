<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        /*
         * All three redirects are env-only, with no fallback on purpose.
         *
         * Two of them used to default to http://localhost:8000. A production
         * deploy that forgot the variable would not fail — it would build a
         * consent URL pointing at plaintext localhost and send the user
         * there, which looks like a broken login rather than a missing
         * config. Worse, these are the values Google matches against the
         * registered redirect list, so the failure surfaces as an opaque
         * redirect_uri_mismatch far from its cause.
         *
         * Unset now yields null, Google rejects it immediately, and the
         * missing variable is named in .env.example. Same reasoning as
         * client_id/client_secret above, which never had fallbacks, and as
         * CreemService throwing when its key is absent.
         */
        'redirect' => env('GOOGLE_REDIRECT_URI'),
        // POST /auth/google/native accepts ID tokens whose `aud` is client_id
        // (the Android app passes it as serverClientId) or one of these
        // (comma-separated). Empty by default.
        'native_extra_audiences' => env('GOOGLE_NATIVE_EXTRA_AUDIENCES', ''),
        // The iPhone app's own client id, always accepted. Public: it ships inside the app.
        'ios_client_id' => env('GOOGLE_IOS_CLIENT_ID', '511555467084-hpec2bhehppgpe8fe6bovg4t7i1fbc3i.apps.googleusercontent.com'),
    ],

    // Sign in with Apple in the iPhone app: the `aud` of its ID tokens is the bundle id.
    'apple' => [
        'client_id' => env('APPLE_CLIENT_ID', 'space.creatif.app'),
        // A .p8 key with Sign in with Apple on it (path or text): ends the sign-in when an account is deleted.
        'key' => env('APPLE_SIGNIN_KEY'),
        'key_id' => env('APPLE_SIGNIN_KEY_ID'),
    ],

    // Google Play Billing for the Android app (package space.creatif.app).
    // The service account JSON is a FILE on the server, never committed and
    // never logged; the RTDN push is a Pub/Sub OIDC token checked against
    // the audience and service account set on the push subscription.
    'google_play' => [
        'package_name' => env('GOOGLE_PLAY_PACKAGE_NAME', 'space.creatif.app'),
        'service_account_json_path' => env('GOOGLE_PLAY_SERVICE_ACCOUNT_JSON'),
        // Play product id => the plan and period it sells.
        'products' => [
            env('GOOGLE_PLAY_PRODUCT_PRO_MONTHLY', 'pro_monthly') => ['plan' => 'pro', 'period' => 'monthly'],
            env('GOOGLE_PLAY_PRODUCT_PRO_YEARLY', 'pro_yearly') => ['plan' => 'pro', 'period' => 'yearly'],
            env('GOOGLE_PLAY_PRODUCT_MAX_MONTHLY', 'max_monthly') => ['plan' => 'max', 'period' => 'monthly'],
            env('GOOGLE_PLAY_PRODUCT_MAX_YEARLY', 'max_yearly') => ['plan' => 'max', 'period' => 'yearly'],
        ],
        'rtdn_audience' => env('GOOGLE_PLAY_RTDN_AUDIENCE'),
        'rtdn_service_account_email' => env('GOOGLE_PLAY_RTDN_SA_EMAIL'),
    ],

    // In-App Purchase in the iPhone app. Nothing here is secret: Apple signs
    // what it sends, checked against its root certificate (Apple Root CA -
    // G3, apple.com/certificateauthority) by fingerprint.
    'app_store' => [
        'bundle_id' => env('APPLE_CLIENT_ID', 'space.creatif.app'),
        'root_sha256' => '63343abfb89a6a03ebb57e9b3f5fa7be7c4f5c756f3017b3a8c488c3653e9179',
        // App Store product id => the plan and period it sells.
        'products' => [
            'space.creatif.app.pro_monthly' => ['plan' => 'pro', 'period' => 'monthly'],
            'space.creatif.app.pro_yearly' => ['plan' => 'pro', 'period' => 'yearly'],
            'space.creatif.app.max_monthly' => ['plan' => 'max', 'period' => 'monthly'],
            'space.creatif.app.max_yearly' => ['plan' => 'max', 'period' => 'yearly'],
        ],
        // Credits top-ups (consumable), list price in US cents: the same as on Google Play.
        'credits' => [
            'space.creatif.app.credits_50000' => ['credits' => 50_000, 'cents' => 499],
            'space.creatif.app.credits_100000' => ['credits' => 100_000, 'cents' => 999],
            'space.creatif.app.credits_250000' => ['credits' => 250_000, 'cents' => 2499],
        ],
    ],

    // Payments — Creem is the merchant of record: hosted checkout for plans
    // and Credits, and a signed webhook. Test-mode keys only work against
    // the test host, so test_mode and the key must agree. Product ids differ
    // between test and live too, hence env rather than the plans table.
    'creem' => [
        'api_key' => env('CREEM_API_KEY'),
        'webhook_secret' => env('CREEM_WEBHOOK_SECRET'),
        'test_mode' => (bool) env('CREEM_TEST_MODE', true),
        'products' => [
            'pro_monthly' => env('CREEM_PRODUCT_PRO_MONTHLY'),
            'pro_yearly' => env('CREEM_PRODUCT_PRO_YEARLY'),
            'max_monthly' => env('CREEM_PRODUCT_MAX_MONTHLY'),
            'max_yearly' => env('CREEM_PRODUCT_MAX_YEARLY'),
            // One-time, $1 a unit = 10,000 Credits; checkout sends the units.
            'credits' => env('CREEM_PRODUCT_CREDITS'),
        ],
        // Product ids we no longer sell but that existing subscriptions
        // still renew on: "prod_a=pro_monthly,prod_b=pro_yearly". Read only
        // to recognise their webhooks (CreemProducts); never used to start a
        // checkout. Every checkout is charged at once: no plan has a trial.
        'legacy_products' => env('CREEM_LEGACY_PRODUCTS', ''),
        // Deprecated (13 Nov 2026, trial removed): the old no-trial Pro
        // twins, read as legacy ids only until moved into
        // CREEM_LEGACY_PRODUCTS, so their subscribers keep renewing.
        'legacy_notrial' => [
            'pro_monthly' => env('CREEM_PRODUCT_PRO_MONTHLY_NOTRIAL'),
            'pro_yearly' => env('CREEM_PRODUCT_PRO_YEARLY_NOTRIAL'),
        ],
        // "Founding 100": a Creem discount code (30% off the first yearly
        // payment, 100 redemptions) sent on every yearly checkout. Empty = off.
        'founding_code' => env('CREEM_FOUNDING_CODE'),
        'founding_percent' => 30,
    ],

    // Social posting — which relay new accounts and posts go through.
    // Rows remember their own provider, so switching leaves earlier posts
    // with the one that holds them.
    'social' => [
        'provider' => env('SOCIAL_PROVIDER', 'outstand'),
        // Credits for one publish (one post to one account), by platform; a
        // platform not listed costs `default`. X has its own because X's API
        // bills us per post: $0.015, or $0.20 when it contains a URL.
        'per_send' => [
            'default' => (int) env('CREDITS_PER_SEND', 300),
            'x' => (int) env('CREDITS_PER_SEND_X', 300),
            'x_link' => (int) env('CREDITS_PER_SEND_X_LINK', 2000),
        ],
    ],

    // Outstand — the relay since the 11 Nov launch. Same tenancy as below,
    // in Outstand's tenant_id. The webhook secret is the signing secret
    // set on the webhook in Outstand's dashboard (Settings → Webhooks).
    'outstand' => [
        'key' => env('OUTSTAND_API_KEY'),
        'base_url' => env('OUTSTAND_BASE_URL') ?: 'https://api.outstand.so/v1',
        'webhook_secret' => env('OUTSTAND_WEBHOOK_SECRET'),
        // Instagram sign-in: `scopes` replaces Outstand's defaults, so this is
        // the default list; instagram_business_manage_messages is added to it.
        // Verify against Outstand's docs/dashboard — see the Inbox PR.
        'instagram_scopes' => array_values(array_filter(explode(',', (string) (env('OUTSTAND_INSTAGRAM_SCOPES')
            ?: 'instagram_business_basic,instagram_business_content_publish,instagram_business_manage_comments,instagram_business_manage_insights')))),
        // Private reply body: nested (instagram.comment_id + author_id),
        // top_level (comment_id), or auto (nested, then top level).
        'private_reply_shape' => env('OUTSTAND_PRIVATE_REPLY_SHAPE', 'auto'),
        // How far ahead Outstand takes a scheduled post. Outstand's create-post
        // docs: scheduledAt "Must be within 30 days - a later value is rejected
        // and no post is created". 30 also keeps a scheduled post well inside
        // the 60 days Outstand keeps the media we copy to it at send time
        // (OutstandService::hosted). Rizal, 14 Nov 2026: 60 → 30.
        'max_schedule_days' => (int) env('OUTSTAND_MAX_SCHEDULE_DAYS', 30),
    ],

    'inbox' => [
        'enabled' => (bool) env('INBOX_ENABLED', true),
        // Credits one Inbox reply costs (DM, comment reply, private reply). 0 = free.
        'credits_per_reply' => (int) env('CREDITS_PER_REPLY', 0),
        // AI reply suggestions: Credits per tap (3 suggestions) and per "Reply all" draft. Rizal 21 Nov: 100.
        'credits_per_suggestion' => (int) env('CREDITS_PER_SUGGESTION', 100),
    ],

    // Social posting — Post for Me relays posts to the nine platforms. One
    // API key, one shared workspace: tenancy lives in external_id (our user
    // ulid), enforced on our side. The webhook secret is issued when the
    // webhook is registered with them.
    'postforme' => [
        'key' => env('POSTFORME_API_KEY'),
        'base_url' => env('POSTFORME_BASE_URL', 'https://api.postforme.dev/v1'),
        'webhook_secret' => env('POSTFORME_WEBHOOK_SECRET'),
    ],

    // Ops: the daily failed-jobs / failed-publishes mail, and the token an
    // external uptime monitor sends to GET /api/v1/health/deep (empty = off).
    'ops' => [
        'alert_email' => env('OPS_ALERT_EMAIL', 'halo@creatif.space'),
        'health_token' => env('HEALTH_TOKEN', ''),
        // Oldest waiting job older than this (seconds) = queue check fails.
        'queue_max_lag' => (int) env('HEALTH_QUEUE_MAX_LAG', 600),
    ],

    // The two reminder emails for new accounts (App\Support\Onboarding). OFF until
    // Rizal has approved the texts. The welcome email is not behind this.
    'onboarding' => [
        'reminders' => (bool) env('ONBOARDING_REMINDERS', false),
    ],

    // Where Enterprise "Contact sales" requests are emailed.
    'enterprise' => [
        'contact_email' => env('ENTERPRISE_CONTACT_EMAIL', 'halo@creatif.space'),
    ],

    // Claude (Anthropic Messages API) for the composer's caption help (Rizal, 19 Nov: Opus now,
    // Sonnet after ~1,000 users, Haiku when volume is large).
    // The model is a setting (ANTHROPIC_MODEL): switching needs no code.
    'ai' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com/v1'),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
        // Standard tier (Rizal 21 Nov): reply suggestions + "Reply all with AI"; caption Standard later.
        'model_standard' => env('ANTHROPIC_MODEL_STANDARD', 'claude-sonnet-5-5'),
    ],

    /*
     * Server-side product analytics (PostHog). Empty key = off: nothing is
     * queued, nothing is sent. The internal lists mark staff and test
     * accounts as is_internal so dashboards can filter them out.
     */
    'posthog' => [
        'key' => env('POSTHOG_API_KEY'),
        'host' => env('POSTHOG_HOST', 'https://us.i.posthog.com'),
        // Private API, for deleting a person on account deletion.
        'app_host' => env('POSTHOG_APP_HOST', 'https://us.posthog.com'),
        'personal_api_key' => env('POSTHOG_PERSONAL_API_KEY', ''),
        'project_id' => env('POSTHOG_PROJECT_ID', ''),
        // approval_link_sent / approval_decided are sent next to the old
        // names until this date (30 days from 11 Nov 2026); empty = forever.
        'alias_until' => env('POSTHOG_ALIAS_UNTIL', '2026-12-11'),
        'internal_email_domains' => array_values(array_filter(array_map(
            fn (string $d) => strtolower(ltrim(trim($d), '@')),
            explode(',', (string) env('ANALYTICS_INTERNAL_EMAIL_DOMAINS', '')),
        ))),
        'internal_emails' => array_values(array_filter(array_map(
            fn (string $e) => strtolower(trim($e)),
            explode(',', (string) env('ANALYTICS_INTERNAL_EMAILS', '')),
        ))),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
        // Confirmed waitlist sign-ups land in these segments; empty = confirm still works, logged.
        'waitlist_segments' => [
            'mcp' => env('RESEND_WAITLIST_MCP_SEGMENT', ''),
        ],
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

    /*
     * Push (FCM HTTP v1). FCM_CREDENTIALS = the Firebase service account key:
     * a path to the JSON file, the JSON itself, or the JSON in base64.
     * Empty = push is off (no errors). Project: the company Google account › Creatif Space.
     */
    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS'),
    ],

    // Push to the iPhone app (Support\Apns). Any of the three empty = off.
    'apns' => [
        'key' => env('APNS_KEY'), // path to the .p8 file, or its text
        'key_id' => env('APNS_KEY_ID'),
        'team_id' => env('APPLE_TEAM_ID'),
        'sandbox' => (bool) env('APNS_SANDBOX', false),
    ],

];
