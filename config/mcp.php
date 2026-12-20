<?php

/*
 * MCP (Model Context Protocol) access: OAuth 2.1 for MCP clients (Claude,
 * ChatGPT) and personal API keys (Claude Desktop / Code, Cursor).
 *
 * A token — OAuth or API key — only ever reaches the V1 routes listed in
 * `routes` below, and only with the scope written next to each. Anything
 * else answers 403 even if the session cookie for the same person could
 * do it.
 */
return [

    // The protected resource (the Node MCP server). Its URL is the token
    // audience the authorization server advertises.
    'resource_url' => env('MCP_RESOURCE_URL', 'https://mcp.creatif.space/mcp'),

    // Shared secret the MCP server sends to POST /api/v1/oauth/introspect
    // in the X-MCP-Secret header. Empty = introspection is closed.
    'introspection_secret' => env('MCP_INTROSPECT_SECRET', ''),

    'scopes' => [
        'read' => 'Read your channels, posts, files, Spaces, Credits balance, Engage inbox (comments and DMs) and Insight numbers',
        'draft' => 'Save draft posts and draft Spaces, and upload media to your library (never sends, schedules or publishes them)',
        'approve' => 'Create client approval links for your posts (Free: one client, posts up to 7 days ahead)',
        'publish' => 'Schedule and publish your drafts, publish your Spaces, and reply to comments and DMs, spending Credits',
        // The approver side: posts other people sent you for approval.
        'approvals:decide' => 'Approve or request changes on posts sent to you',
    ],

    // Consent-screen titles where ucfirst(id) would read badly.
    'scope_labels' => [
        'approvals:decide' => 'Decide approvals',
    ],

    'default_scopes' => ['read'],

    // Lifetimes. Access tokens are short; refresh tokens rotate on use.
    'access_token_ttl_minutes' => (int) env('MCP_ACCESS_TOKEN_TTL_MINUTES', 60),
    'refresh_token_ttl_days' => (int) env('MCP_REFRESH_TOKEN_TTL_DAYS', 30),

    // Requests per minute, per token (OAuth access token or API key).
    'rate_limit_per_minute' => (int) env('MCP_RATE_LIMIT_PER_MINUTE', 120),

    // OAuth endpoint limits, per minute (App\OAuth\OAuthRateLimits): token
    // and revoke per client_id + IP, register and authorize per IP.
    'oauth_rate_limits' => [
        'token' => 120,
        'revoke' => 60,
        'register' => 30,
        'authorize' => 60,
        // All clients from one address together on /oauth/token.
        'token_ip' => 600,
        // Refused requests (400 / 401) per address on token, register and authorize.
        'failures' => 20,
    ],

    // Public pages named on the consent screen and in OAuth discovery
    // (RFC 8414 op_policy_uri / op_tos_uri, RFC 9728 resource_*_uri).
    'website_url' => 'https://creatif.space',
    'privacy_url' => env('MCP_PRIVACY_URL', 'https://creatif.space/privacy'),
    'terms_url' => env('MCP_TERMS_URL', 'https://creatif.space/terms'),

    // OpenAI Apps domain-verification token, if this environment has it.
    // Only `php artisan mcp:check-openai-challenge` reads it, to compare
    // hashes with what the MCP server serves; it is never printed.
    'openai_apps_challenge' => env('OPENAI_APPS_CHALLENGE'),

    // MCP audit log rows are deleted after this many days (privacy page).
    'audit_retention_days' => (int) env('MCP_AUDIT_RETENTION_DAYS', 90),

    // Personal API keys.
    'api_keys' => [
        'max_active' => 10,
        'prefix' => 'cs_live_',
    ],

    // Dynamic Client Registration (RFC 7591) — open registration, rate
    // limited per IP. Off switch for incidents.
    'registration_enabled' => (bool) env('MCP_REGISTRATION_ENABLED', true),

    /*
     * Route name => scope a token needs to call it. Not listed = 403.
     */
    'routes' => [
        'api.v1.me' => 'read',
        'api.v1.me.onboarding' => 'read',
        'api.v1.social-accounts.index' => 'read',
        'api.v1.social-accounts.pinterest-boards' => 'read',
        'api.v1.social-posts.index' => 'read',
        'api.v1.social-posts.show' => 'read',
        'api.v1.files.index' => 'read',
        'api.v1.credits.show' => 'read',
        'api.v1.me.subscription' => 'read',
        // get_insight_summary: Pro / Max (402 plan_required on Free).
        'api.v1.insight.summary' => 'read',
        // list_top_posts: the top five posts by engagement (Pro / Max).
        'api.v1.insight.top-posts' => 'read',
        // get_best_times: best weekday + hour slots from the workspace's own posts (Pro / Max).
        'api.v1.insight.best-times' => 'read',
        // get_insight_report_link: a 15-minute signed PDF link (Pro / Max).
        'api.v1.insight.export-link' => 'read',
        // get_insight_csv_link: a 24-hour signed CSV link (Pro / Max).
        'api.v1.insight.export-csv-link' => 'read',
        // create_insight_share_link / revoke_insight_share_link: sharing with
        // a client, like an approval link (Pro / Max).
        'api.v1.insight.share.store' => 'approve',
        'api.v1.insight.share.destroy' => 'approve',
        // Drafts only: EnforceTokenScope refuses a body that would send,
        // schedule or ask for approval.
        'api.v1.social-posts.store' => 'draft',

        // M2. Changing a post that is already queued additionally needs
        // `publish`; the MCP server checks that before it calls.
        'api.v1.social-posts.update' => 'draft',
        'api.v1.social-posts.send-preview' => 'read',
        'api.v1.social-posts.send' => 'publish',
        // get_notification_settings / update_notification_settings: the
        // user's own three email switches.
        'api.v1.me.notification-settings' => 'read',
        'api.v1.me.notification-settings.update' => 'draft',
        // retry_post: the preview reads; the retry spends Credits like a send.
        'api.v1.social-posts.retry-preview' => 'read',
        'api.v1.social-posts.retry' => 'publish',
        // schedule_posts: the same scope as one send (all or none, up to 10).
        'api.v1.social-posts.send-batch' => 'publish',
        'api.v1.social-approval-links.store' => 'approve',
        // send_approval_reminder: one email per link per 12 h (in the controller).
        'api.v1.social-approval-links.remind' => 'approve',
        // v1.32: get_share_plan_link (made on first use, same link after), get_post_versions.
        'api.v1.client-labels.share.show' => 'read',
        'api.v1.social-accounts.share.show' => 'read',
        'api.v1.social-posts.versions' => 'read',
        'api.v1.social-approval-links.show' => 'read',
        // get_approval_audit: the owner's own link, as CSV.
        'api.v1.social-approval-links.audit' => 'read',
        // get_approval_history: one post's decisions, email masked.
        'api.v1.social-posts.approval-audit' => 'read',
        // get_plan_calendar_link: reads the plan's feed URL (turning it on or
        // off stays in the app).
        'api.v1.social-approval-links.calendar.show' => 'read',

        // Media (request_media_upload / confirm_media_upload): the same
        // presign and complete as the app — limits, quota and the
        // magic-byte check all stay in FileController.
        'api.v1.files.presign' => 'draft',
        'api.v1.files.complete' => 'draft',
        'api.v1.files.show' => 'read',

        // Engage. Replying sends in the user's name (and may cost Credits):
        // `publish`, like a send. The MCP server previews before it replies.
        'api.v1.inbox.feed.index' => 'read',
        'api.v1.inbox.feed.show' => 'read',
        'api.v1.inbox.feed.reply' => 'publish',
        'api.v1.inbox.feedback.index' => 'read',

        // Media housekeeping (get_storage_usage / keep_file / unkeep_file).
        // Quota and plan rules stay in MediaQuota: Keep is paid, 402 when full.
        'api.v1.files.usage' => 'read',
        'api.v1.files.keep' => 'draft',
        'api.v1.files.unkeep' => 'draft',

        // Post housekeeping. discard_draft: SocialPostController::discard
        // deletes a draft and nothing else (422 otherwise). list_approval_links:
        // the links list, read like the single link above.
        'api.v1.social-posts.discard' => 'draft',
        'api.v1.social-approval-links.index' => 'read',
        // revoke_approval_link: DELETE /social-approval-links/{id} revokes for
        // good; posts the client had not answered go back to the owner.
        'api.v1.social-approval-links.destroy' => 'approve',
        // Approver side (decide_approval / list_waiting_approvals): only
        // links whose approver_email is this account's verified email.
        'api.v1.me.approvals.waiting' => 'approvals:decide',
        'api.v1.me.approvals.preview' => 'approvals:decide',
        'api.v1.me.approvals.decide' => 'approvals:decide',
        // list_shared_with_me: Content Plans sent to this account's email.
        'api.v1.me.reports.shared' => 'approvals:decide',
        // v7 clients (list_clients / create_client / update_client /
        // delete_client / set_channel_clients): labels on the user's own
        // channels — nothing is sent to anyone.
        'api.v1.client-labels.index' => 'read',
        'api.v1.client-labels.show' => 'read',
        'api.v1.client-labels.store' => 'draft',
        'api.v1.client-labels.update' => 'draft',
        'api.v1.client-labels.destroy' => 'draft',
        'api.v1.social-accounts.client-labels' => 'draft',
        // list_hashtag_sets (P12): reads the user's saved hashtag sets — Post settings only, nothing leaves.
        'api.v1.me.social-settings.show' => 'read',
        // v7 monthly client reports. get_client_report makes the month's row
        // on first open (read: nothing leaves the workspace); turning
        // automatic emails on, or sending now, reaches the client.
        'api.v1.me.report-settings' => 'read',
        'api.v1.me.report-settings.update' => 'draft',
        'api.v1.client-reports.index' => 'read',
        'api.v1.client-reports.store' => 'read',
        'api.v1.client-reports.update' => 'draft',
        'api.v1.client-reports.send' => 'approve',
        // v7 Blogs: drafts and edits are draft scope; publishing puts it on
        // the public Blog (publish); approval puts it on the user's own link.
        'api.v1.spaces.posts.index' => 'read',
        'api.v1.spaces.posts.store' => 'draft',
        'api.v1.blog-posts.show' => 'read',
        'api.v1.blog-posts.update' => 'draft',
        'api.v1.blog-posts.publish' => 'publish',
        'api.v1.blog-posts.send-for-approval' => 'approve',
        'api.v1.social-posts.spaces' => 'draft',
        // send_feedback: a note to the team, nothing public, no Credits.
        'api.v1.feedback.store' => 'draft',

        // Spaces (list_spaces / create_space_from_files / publish_space).
        // Creating makes a Draft+Private Space, never a published one;
        // publishing needs `publish` and the publish preview's confirm_token.
        'api.v1.spaces.index' => 'read',
        'api.v1.spaces.show' => 'read',
        'api.v1.spaces.store' => 'draft',
        'api.v1.spaces.publish-preview' => 'read',
        'api.v1.spaces.publish' => 'publish',
    ],

    /*
     * Route name => plan feature a token caller's plan must have, on top of
     * the scope. Past it: the standard 402 plan_required (PlanFeatureRequired).
     * Spaces are on every plan since 24 Nov (v10.21); the gate stays so a
     * plan without the feature (none today) still gets the standard 402.
     */
    'route_features' => [
        'api.v1.spaces.index' => 'spaces',
        'api.v1.spaces.show' => 'spaces',
        'api.v1.spaces.store' => 'spaces',
        'api.v1.spaces.publish-preview' => 'spaces',
        'api.v1.spaces.publish' => 'spaces',
    ],
];
