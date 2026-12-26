<?php

use App\Http\Controllers\Api\V1\AccountDeletionController;
use App\Http\Controllers\Api\V1\AccountExportController;
use App\Http\Controllers\Api\V1\AffiliateController;
use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\ApiKeyController;
use App\Http\Controllers\Api\V1\ApprovalAuditController;
use App\Http\Controllers\Api\V1\AppStoreBillingController;
use App\Http\Controllers\Api\V1\AppStoreWebhookController;
use App\Http\Controllers\Api\V1\AutoDmController;
use App\Http\Controllers\Api\V1\BlogPostController;
use App\Http\Controllers\Api\V1\CaptionAssistController;
use App\Http\Controllers\Api\V1\ChannelVerifyController;
use App\Http\Controllers\Api\V1\ClientLabelController;
use App\Http\Controllers\Api\V1\ClientReportController;
use App\Http\Controllers\Api\V1\ConnectedAppController;
use App\Http\Controllers\Api\V1\CreditsController;
use App\Http\Controllers\Api\V1\CreemWebhookController;
use App\Http\Controllers\Api\V1\DeliveryLogController;
use App\Http\Controllers\Api\V1\DeviceTokenController;
use App\Http\Controllers\Api\V1\EnterpriseContactController;
use App\Http\Controllers\Api\V1\FeedbackController;
use App\Http\Controllers\Api\V1\FileController;
use App\Http\Controllers\Api\V1\FileVersionController;
use App\Http\Controllers\Api\V1\FolderController;
use App\Http\Controllers\Api\V1\GooglePlayBillingController;
use App\Http\Controllers\Api\V1\GooglePlayCreditsController;
use App\Http\Controllers\Api\V1\GooglePlayWebhookController;
use App\Http\Controllers\Api\V1\HandleController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\IdeasController;
use App\Http\Controllers\Api\V1\InboxCommentController;
use App\Http\Controllers\Api\V1\InboxController;
use App\Http\Controllers\Api\V1\InboxFeedbackController;
use App\Http\Controllers\Api\V1\InboxFeedController;
use App\Http\Controllers\Api\V1\InboxSuggestionController;
use App\Http\Controllers\Api\V1\InsightBestTimesController;
use App\Http\Controllers\Api\V1\InsightExportController;
use App\Http\Controllers\Api\V1\InsightPdfExportController;
use App\Http\Controllers\Api\V1\InsightReportController;
use App\Http\Controllers\Api\V1\InsightSettingsController;
use App\Http\Controllers\Api\V1\InsightShareController;
use App\Http\Controllers\Api\V1\InsightSummaryController;
use App\Http\Controllers\Api\V1\InsightTopPostsController;
use App\Http\Controllers\Api\V1\McpActivityController;
use App\Http\Controllers\Api\V1\McpApprovalController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\MorningSummaryController;
use App\Http\Controllers\Api\V1\MyProfileController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\NotificationSettingsController;
use App\Http\Controllers\Api\V1\OnboardingController;
use App\Http\Controllers\Api\V1\OpenApiController;
use App\Http\Controllers\Api\V1\OutstandConnectController;
use App\Http\Controllers\Api\V1\PageReportController;
use App\Http\Controllers\Api\V1\PinterestBoardController;
use App\Http\Controllers\Api\V1\PlanCalendarController;
use App\Http\Controllers\Api\V1\PostApprovalAuditController;
use App\Http\Controllers\Api\V1\PostVersionController;
use App\Http\Controllers\Api\V1\ProfileDomainController;
use App\Http\Controllers\Api\V1\ProfileFontController;
use App\Http\Controllers\Api\V1\PublicApprovalController;
use App\Http\Controllers\Api\V1\PublicHealthController;
use App\Http\Controllers\Api\V1\PublicInsightController;
use App\Http\Controllers\Api\V1\PublicProfileController;
use App\Http\Controllers\Api\V1\PublicSpaceController;
use App\Http\Controllers\Api\V1\PublishRetryController;
use App\Http\Controllers\Api\V1\ReminderOptOutController;
use App\Http\Controllers\Api\V1\SampleDataController;
use App\Http\Controllers\Api\V1\SessionController;
use App\Http\Controllers\Api\V1\SharePlanController;
use App\Http\Controllers\Api\V1\SocialAccountController;
use App\Http\Controllers\Api\V1\SocialApprovalController;
use App\Http\Controllers\Api\V1\SocialFeedController;
use App\Http\Controllers\Api\V1\SocialPlanLinkController;
use App\Http\Controllers\Api\V1\SocialPostBatchController;
use App\Http\Controllers\Api\V1\SocialPostController;
use App\Http\Controllers\Api\V1\SocialSettingsController;
use App\Http\Controllers\Api\V1\SocialWebhookController;
use App\Http\Controllers\Api\V1\SpaceBoardController;
use App\Http\Controllers\Api\V1\SpaceController;
use App\Http\Controllers\Api\V1\SpaceEventController;
use App\Http\Controllers\Api\V1\StorageController;
use App\Http\Controllers\Api\V1\SubscriptionController;
use App\Http\Controllers\Api\V1\TeamController;
use App\Http\Controllers\Api\V1\TourController;
use App\Http\Controllers\Api\V1\WaitlistController;
use App\Http\Controllers\OAuth\IntrospectionController;
use App\Http\Middleware\AcceptBeaconJson;
use App\Http\Middleware\CapTokenSends;
use App\Http\Middleware\EnforceTokenScope;
use App\Http\Middleware\EnsureInboxEnabled;
use App\Http\Middleware\EnsureNotPendingDeletion;
use App\Http\Middleware\IdempotencyKey;
use App\Http\Middleware\MarketingSiteOrigin;
use App\Http\Middleware\ScopeToWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// Public

// The MCP server asks here whether a bearer token is live. The X-MCP-Secret
// header is the authentication; the MCP server caches answers briefly.
Route::post('/oauth/introspect', IntrospectionController::class)
    ->middleware('throttle:600,1')
    ->name('api.v1.oauth.introspect');

Route::get('/plans', [SubscriptionController::class, 'plans'])
    ->middleware('throttle:60,1')
    ->name('api.v1.plans');

// Public health: db / queue / storage pass or fail and the deployed commit,
// 200 or 503. No reasons, no user data (those are on /health/deep).
Route::get('/health', PublicHealthController::class)
    ->middleware('throttle:60,1')
    ->name('api.v1.health');

// A shared Insight page's data ({frontend}/report/{token}): the token is
// the credential. 410 when expired, 404 when unknown or revoked.
Route::get('/public/insight/{token}', PublicInsightController::class)
    ->middleware('throttle:60,1')
    ->name('api.v1.public.insight.show');

// A client's monthly report ({frontend}/report/cr_{token}, v7): the token is
// the credential. 409 {state: revoked} when turned off or private.
Route::get('/public/client-reports/{token}', [ClientReportController::class, 'showPublic'])
    ->middleware('throttle:60,1')
    ->name('api.v1.public.client-reports.show');

// The account export's emailed link (24 hours): the signature is the
// credential, for one export.
Route::get('/me/export/{export}/download', [AccountExportController::class, 'download'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('api.v1.me.export.download');

// A signed Insight CSV link (POST /insight/export-csv-link, 24 hours): the
// signature is the credential; the plan is checked again on use.
Route::get('/insight/export.csv/signed', [InsightExportController::class, 'signed'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('api.v1.insight.export.csv.signed');

// A signed Insight PDF link (POST /insight/export-link, 15 minutes): the
// signature is the credential; the plan is checked again on use.
Route::get('/insight/export.pdf/signed', [InsightPdfExportController::class, 'signed'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('api.v1.insight.export.signed');

// For an external uptime monitor: every dependency, behind HEALTH_TOKEN
// (404 when unset). /up stays the cheap public liveness probe.
Route::get('/health/deep', [HealthController::class, 'deep'])
    ->middleware('throttle:30,1')
    ->name('api.v1.health.deep');

// The public v1 API as OpenAPI 3.1, built from this route table.
Route::get('/openapi.json', OpenApiController::class)
    ->middleware('throttle:60,1')
    ->name('api.v1.openapi');

// Enterprise is contact-sales only. Auth optional; the honeypot and the
// throttle keep it from being a spam relay to the sales inbox.
Route::post('/enterprise/contact', EnterpriseContactController::class)
    ->middleware('throttle:5,1')
    ->name('api.v1.enterprise.contact');

// Google Play real-time developer notifications (Pub/Sub push). No auth
// middleware: the request carries Pub/Sub's Google-signed OIDC token,
// checked by the controller.
Route::post('/webhooks/google-play', GooglePlayWebhookController::class)
    ->middleware('throttle:600,1')
    ->name('api.v1.webhooks.google-play');

// App Store Server Notifications V2: signed by Apple inside the payload,
// checked by the controller.
Route::post('/webhooks/app-store', AppStoreWebhookController::class)
    ->middleware('throttle:600,1')
    ->name('api.v1.webhooks.app-store');

// Creem calls this, not a browser: no auth, no CSRF (api routes have
// none), and the HMAC-SHA256 raw-body signature is the authentication.
Route::post('/webhooks/creem', CreemWebhookController::class)
    ->name('api.v1.webhooks.creem');

// Post for Me calls this on account and post events: no auth, the shared
// secret header is the authentication.
Route::post('/webhooks/postforme', SocialWebhookController::class)
    ->defaults('provider', 'postforme')
    ->name('api.v1.webhooks.postforme');

// The same URL doubles as the project's OAuth return: the browser arrives
// here with GET after granting an account (the dashboard's redirect URL is
// this public tunnel), and is handed on to the connect page, which syncs.
// The provider's isSuccess/error params ride along — dropping them made a
// refused connection look like nothing happened.
Route::get('/webhooks/postforme', function (Request $request) {
    // Never social=connected next to a failure: that reads as a success.
    $failed = strtolower((string) $request->query('isSuccess')) === 'false' || $request->filled('error');
    $query = http_build_query(['social' => $failed ? 'failed' : 'connected'] + $request->only(['isSuccess', 'error']));

    return redirect(config('app.frontend_url').'/social/connect?'.$query);
})->middleware('throttle:30,1')->name('api.v1.webhooks.postforme.return');

// Outstand calls this on post and account events: no auth, the
// X-Outstand-Signature HMAC of the raw body is the authentication.
Route::post('/webhooks/outstand', SocialWebhookController::class)
    ->defaults('provider', 'outstand')
    ->name('api.v1.webhooks.outstand');

// And the same URL with GET is the redirect_uri we hand Outstand per
// sign-in: the browser lands here, with a pending `session` for the
// networks that pick pages, and is handed on to the connect page.
Route::get('/webhooks/outstand', [OutstandConnectController::class, 'return'])
    ->middleware('throttle:30,1')
    ->name('api.v1.webhooks.outstand.return');

// Public waitlists (double opt-in). The form posts from creatif.space only;
// the confirm link is opened from the email.
Route::post('/waitlist', [WaitlistController::class, 'join'])
    ->middleware([MarketingSiteOrigin::class, 'throttle:5,1'])
    ->name('api.v1.waitlist.join');
Route::get('/waitlist/confirm', [WaitlistController::class, 'confirm'])
    ->middleware('throttle:30,1')
    ->name('api.v1.waitlist.confirm');
Route::get('/waitlist/status', [WaitlistController::class, 'status'])
    ->middleware('throttle:30,1')
    ->name('api.v1.waitlist.status');

Route::get('/handles/availability', [HandleController::class, 'availability'])
    ->middleware('throttle:30,1')
    ->name('api.v1.handles.availability');
// Public pages: generous, since one visitor's browsing is many reads.
Route::get('/profiles/{handle}', [PublicProfileController::class, 'show'])
    ->middleware('throttle:300,1')
    ->name('api.v1.profiles.show');
Route::get('/profiles/{handle}/spaces/{slug}', [PublicSpaceController::class, 'show'])
    ->middleware('throttle:300,1')
    ->name('api.v1.profiles.spaces.show');
// v7 public profile: a tap on a profile link (contact, page), and the host
// → handle lookup for a verified custom domain.
Route::post('/profiles/{handle}/taps', [ProfileDomainController::class, 'tap'])
    ->middleware('throttle:120,1')
    ->name('api.v1.profiles.taps');
Route::get('/public/domains/{host}', [ProfileDomainController::class, 'lookup'])
    ->middleware('throttle:600,1')
    ->name('api.v1.public.domains.show');
// v10.21 (Builder A): "Report this page" on Free public pages → team inbox.
Route::post('/public/report-page', PageReportController::class)
    ->middleware('throttle:5,10')
    ->name('api.v1.public.report-page');

// v7 Blog: one published post (never a draft or one waiting for approval).
Route::get('/profiles/{handle}/spaces/{slug}/posts/{post}', [PublicSpaceController::class, 'post'])
    ->middleware('throttle:300,1')
    ->name('api.v1.profiles.spaces.posts.show');
Route::get('/profiles/{handle}/spaces/{slug}/items/{item}/download', [PublicSpaceController::class, 'download'])
    ->middleware('throttle:60,1')
    ->name('api.v1.profiles.spaces.download');
Route::get('/profiles/{handle}/spaces/{slug}/archive', [PublicSpaceController::class, 'archive'])
    ->middleware('throttle:30,1')
    ->name('api.v1.profiles.spaces.archive');
Route::post('/profiles/{handle}/spaces/{slug}/unlock', [PublicSpaceController::class, 'unlock'])
    ->middleware('throttle:10,1')
    ->name('api.v1.profiles.spaces.unlock');

// Approval link — anyone holding the token may look (no sign-in); deciding
// needs the invited approver signed in (below).
Route::get('/a/{token}', [PublicApprovalController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('api.v1.approval-links.show');

// Its decisions — approve, ask for changes, take back, approve all — need the
// invited approver signed in (ApproverGate: 401 sign_in_required, 403
// approver_mismatch). They keep the stateful-SPA layer, so the app's session
// cookie arrives, but are exempt from the CSRF header check (bootstrap/app.php)
// so the page can still send a last decision with navigator.sendBeacon as the
// tab closes. Cross-site requests carry no session: the cookie is SameSite=Lax
// and Sanctum only starts a session for our own origins — so a forged request
// is simply unauthenticated (401).
Route::middleware(AcceptBeaconJson::class)->group(function () {
    Route::post('/a/{token}/posts/{post}/decision', [PublicApprovalController::class, 'decide'])
        ->middleware('throttle:30,1')
        ->name('api.v1.approval-links.decide');
    Route::post('/a/{token}/documents/{document}/decision', [PublicApprovalController::class, 'decideDocument'])
        ->middleware('throttle:30,1')
        ->name('api.v1.a.documents.decision');
    Route::post('/a/{token}/posts/{post}/retract', [PublicApprovalController::class, 'retract'])
        ->middleware('throttle:30,1')
        ->name('api.v1.approval-links.retract');
    // "No answer means yes": the approver agrees, or stops it.
    Route::post('/a/{token}/silent-yes', [PublicApprovalController::class, 'silentYes'])
        ->middleware('throttle:30,1')
        ->name('api.v1.approval-links.silent-yes');
    // An idea, before it is designed: yes, no, or take it back.
    Route::post('/a/{token}/ideas/{post}', [PublicApprovalController::class, 'idea'])
        ->middleware('throttle:60,1')
        ->name('api.v1.approval-links.idea');
    // Group approval (RF-043): every post the client was shown, in one request.
    Route::post('/a/{token}/approve-all', [PublicApprovalController::class, 'approveAll'])
        ->middleware('throttle:10,1')
        ->name('api.v1.approval-links.approve-all');
});

// Comments and the email sign-in request stay token-only: no session, no
// cookie login, no CSRF — nothing a cross-site request could ride on.
Route::withoutMiddleware([EnsureFrontendRequestsAreStateful::class])
    ->middleware(AcceptBeaconJson::class)
    ->group(function () {
        Route::post('/a/{token}/posts/{post}/comments', [PublicApprovalController::class, 'comment'])
            ->middleware('throttle:30,1')
            ->name('api.v1.approval-links.comment');
        // A one-time sign-in link by email; always 202 (never says whether
        // the address matched). Also throttled per link + address.
        Route::post('/a/{token}/email-link', [PublicApprovalController::class, 'emailLink'])
            ->middleware('throttle:5,1')
            ->name('api.v1.approval-links.email-link');
        // v1.32 G37: the same, from the Share plan page creatif.space/{handle}/{slug}.
        Route::post('/share/{handle}/{slug}/email-link', [SharePlanController::class, 'emailLink'])
            ->middleware('throttle:5,1')
            ->name('api.v1.share.email-link');
    });

// Content Plan reminder opt-out, from the reminder email: the signed URL is
// the credential (one link, expires). GET shows a button, POST turns it off.
Route::withoutMiddleware([EnsureFrontendRequestsAreStateful::class])
    ->middleware(['signed', 'throttle:20,1'])
    ->group(function () {
        Route::get('/approval-reminders/{link}/off', [ReminderOptOutController::class, 'show'])
            ->name('api.v1.approval-links.reminders-off');
        Route::post('/approval-reminders/{link}/off', [ReminderOptOutController::class, 'store'])
            ->name('api.v1.approval-links.reminders-off.store');
    });

// Content Plan calendar feed (ICS): the signed token is the credential; a
// feed turned off or rotated, or a revoked or expired plan, answers 404.
Route::get('/content-plans/{token}/calendar.ics', [PlanCalendarController::class, 'feed'])
    ->middleware('throttle:60,1')
    ->name('api.v1.content-plans.calendar');

// Content Plan share link — read-only, the token is the credential.
Route::get('/plan/{token}', [SocialPlanLinkController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('api.v1.plan-links.show');

// v1.32 Share plan — creatif.space/{handle}/{slug}: only the approver (or the
// owner's workspace) after signing in (401 sign_in_required, 403 approver_mismatch);
// the answer carries the token for the /a/{token}/… decision routes.
Route::get('/share/{handle}/{slug}', [SharePlanController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('api.v1.share.show');

// A referral link was opened. Answers 204 whatever the code was: an
// unknown one must not tell a stranger which codes exist.
Route::post('/referrals/{code}/click', [AffiliateController::class, 'click'])
    ->middleware('throttle:30,1')
    ->name('api.v1.referrals.click');

// The analytics beacon. Deliberately unguarded: it is called from the
// visitor's browser, and most visitors are strangers.
Route::post('/spaces/{space}/events', SpaceEventController::class)
    ->middleware('throttle:60,1')
    ->name('api.v1.spaces.events');

// Session only (Sanctum SPA cookie): a bearer token never manages tokens.
Route::middleware(['auth:sanctum', EnsureNotPendingDeletion::class])->group(function () {
    // Account deletion (Play Store requirement): the signed-in person only,
    // never a token. A pending account may reach these three and nothing else.
    Route::delete('/me', [AccountDeletionController::class, 'destroy'])
        ->middleware('throttle:5,1')
        ->name('api.v1.me.destroy');
    Route::get('/me/deletion', [AccountDeletionController::class, 'show'])
        ->name('api.v1.me.deletion.show');
    Route::post('/me/deletion/cancel', [AccountDeletionController::class, 'cancel'])
        ->middleware('throttle:10,1')
        ->name('api.v1.me.deletion.cancel');

    // Settings → API keys (personal keys for MCP clients)
    Route::get('/me/api-keys', [ApiKeyController::class, 'index'])->name('api.v1.me.api-keys.index');
    Route::post('/me/api-keys', [ApiKeyController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('api.v1.me.api-keys.store');
    Route::delete('/me/api-keys/{apiKey}', [ApiKeyController::class, 'destroy'])->name('api.v1.me.api-keys.destroy');

    // Settings → Connected apps (OAuth clients the user authorized)
    Route::get('/me/connected-apps', [ConnectedAppController::class, 'index'])->name('api.v1.me.connected-apps.index');
    Route::delete('/me/connected-apps/{clientId}', [ConnectedAppController::class, 'destroy'])->name('api.v1.me.connected-apps.destroy');

    // What connected apps and API keys did — never the content.
    Route::get('/me/mcp-activity', McpActivityController::class)->name('api.v1.me.mcp-activity');

    // P11 (Builder A): Account & security › Signed in on — browsers + the Android app.
    Route::get('/me/sessions', [SessionController::class, 'index'])->name('api.v1.me.sessions.index');
    Route::delete('/me/sessions', [SessionController::class, 'destroyOthers'])
        ->middleware('throttle:10,1')
        ->name('api.v1.me.sessions.destroy-others');
    Route::delete('/me/sessions/{key}', [SessionController::class, 'destroy'])
        ->middleware('throttle:20,1')
        ->name('api.v1.me.sessions.destroy');

    // Push (Builder A, 21 Nov): the Android app registers / forgets this phone.
    Route::post('/devices', [DeviceTokenController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('api.v1.devices.store');
    Route::delete('/devices/{token}', [DeviceTokenController::class, 'destroy'])
        ->middleware('throttle:30,1')
        ->where('token', '[A-Za-z0-9:_\-]+')
        ->name('api.v1.devices.destroy');
});

// Google Play Billing: the Android app hands over a Play purchase.
Route::post('/billing/google/verify', [GooglePlayBillingController::class, 'verify'])
    ->middleware(['auth:sanctum', 'throttle:20,1'])
    ->name('api.v1.billing.google.verify');
// P10 (Builder A): a Play Credits top-up (one-time, consumable).
Route::post('/billing/google/credits', [GooglePlayCreditsController::class, 'store'])
    ->middleware(['auth:sanctum', 'throttle:20,1'])
    ->name('api.v1.billing.google.credits');

// In-App Purchase: the iPhone app hands over a plan or a Credits top-up.
Route::post('/billing/apple/verify', [AppStoreBillingController::class, 'verify'])
    ->middleware(['auth:sanctum', 'throttle:20,1'])
    ->name('api.v1.billing.apple.verify');
Route::post('/billing/apple/credits', [AppStoreBillingController::class, 'credits'])
    ->middleware(['auth:sanctum', 'throttle:20,1'])
    ->name('api.v1.billing.apple.credits');

// Authenticated: Sanctum SPA cookie, or a bearer token (OAuth access token
// or personal API key) — which EnforceTokenScope fences to config('mcp.routes').
// ScopeToWorkspace: an id from another workspace answers 404, never 403.
Route::middleware(['auth:sanctum,mcp', EnforceTokenScope::class, EnsureNotPendingDeletion::class, ScopeToWorkspace::class])->group(function () {
    Route::get('/me', MeController::class)->name('api.v1.me');
    Route::post('/me/tour', TourController::class)->name('api.v1.me.tour');
    // Today's "Get started" checklist: four steps from the data, with when each first happened.
    Route::get('/me/onboarding', OnboardingController::class)->name('api.v1.me.onboarding');
    // Sample data (prototype v10): is there any left, and Remove sample data.
    Route::get('/me/sample-data', [SampleDataController::class, 'show'])->name('api.v1.me.sample-data.show');
    Route::delete('/me/sample-data', [SampleDataController::class, 'destroy'])
        ->middleware('throttle:10,1')
        ->name('api.v1.me.sample-data.destroy');
    // Tester feedback to the team inbox (MCP send_feedback): 10 an hour per user.
    Route::post('/feedback', FeedbackController::class)
        ->middleware('throttle:10,60')
        ->name('api.v1.feedback.store');
    // Account data export: session only (not in mcp.routes, so tokens get 403).
    Route::post('/me/export', [AccountExportController::class, 'store'])
        ->middleware('throttle:5,60')
        ->name('api.v1.me.export.store');
    Route::get('/me/export', [AccountExportController::class, 'show'])->name('api.v1.me.export.show');
    Route::post('/handles', [HandleController::class, 'claim'])
        ->middleware('throttle:10,1')
        ->name('api.v1.handles.claim');
    Route::patch('/me/handle', [HandleController::class, 'change'])
        ->middleware('throttle:10,1')
        ->name('api.v1.me.handle.change');
    Route::get('/me/profile', [MyProfileController::class, 'show'])->name('api.v1.me.profile.show');
    Route::get('/me/social-settings', [SocialSettingsController::class, 'show'])->name('api.v1.me.social-settings.show');
    Route::patch('/me/social-settings', [SocialSettingsController::class, 'update'])->name('api.v1.me.social-settings.update');
    Route::patch('/me/profile', [MyProfileController::class, 'update'])->name('api.v1.me.profile.update');
    Route::post('/me/profile/font', [ProfileFontController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('api.v1.me.profile.font');

    // Social — accounts connected through the relay (Outstand / Post for Me)
    // Credits — one balance for sends and storage
    Route::get('/credits', [CreditsController::class, 'show'])->name('api.v1.credits.show');
    Route::get('/credits/ledger', [CreditsController::class, 'ledger'])->name('api.v1.credits.ledger');
    Route::post('/credits/top-up', [CreditsController::class, 'topUp'])
        ->middleware('throttle:10,1')
        ->name('api.v1.credits.top-up');
    // Storage rental (POST/DELETE /credits/storage-blocks) was removed in
    // Media v2 (11 Nov 2026): the routes are gone, so both answer 404.

    Route::get('/social-accounts', [SocialAccountController::class, 'index'])->name('api.v1.social-accounts.index');
    Route::post('/social-accounts/auth-url', [SocialAccountController::class, 'authUrl'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-accounts.auth-url');
    Route::post('/social-accounts/claim', [SocialAccountController::class, 'claim'])
        ->middleware('throttle:10,1')
        ->name('api.v1.social-accounts.claim');
    // Outstand only: the pages a Facebook / LinkedIn / Google sign-in offers.
    // The last connect's outcome, for an app that lost the browser to Outstand.
    Route::get('/social-accounts/connect-status', [OutstandConnectController::class, 'status'])
        ->middleware('throttle:60,1')
        ->name('api.v1.social-accounts.connect-status');
    Route::get('/social-accounts/pending', [OutstandConnectController::class, 'pending'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-accounts.pending');
    Route::post('/social-accounts/pending', [OutstandConnectController::class, 'finalize'])
        ->middleware('throttle:10,1')
        ->name('api.v1.social-accounts.pending.finalize');
    Route::post('/social-accounts/sync', [SocialAccountController::class, 'sync'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-accounts.sync');
    Route::get('/social-accounts/{socialAccount}/feed', [SocialFeedController::class, 'show'])
        ->middleware('throttle:60,1')
        ->name('api.v1.social-accounts.feed');
    Route::get('/social-accounts/{socialAccount}/pinterest-boards', PinterestBoardController::class)
        ->middleware('throttle:30,1')
        ->name('api.v1.social-accounts.pinterest-boards');
    Route::post('/social-accounts/{socialAccount}/verify', ChannelVerifyController::class)
        ->middleware('throttle:20,1')
        ->name('api.v1.social-accounts.verify');
    Route::delete('/social-accounts/{socialAccount}', [SocialAccountController::class, 'destroy'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-accounts.destroy');

    // Social — posts relayed to the platforms
    Route::get('/social-posts', [SocialPostController::class, 'index'])->name('api.v1.social-posts.index');
    Route::post('/social-posts', [SocialPostController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-posts.store');
    Route::get('/social-posts/{socialPost}', [SocialPostController::class, 'show'])->name('api.v1.social-posts.show');
    Route::patch('/social-posts/{socialPost}', [SocialPostController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-posts.update');
    Route::post('/social-captions/assist', CaptionAssistController::class)
        ->middleware('throttle:20,1')
        ->name('api.v1.social-captions.assist');
    Route::post('/social-posts/swap', [SocialPostController::class, 'swap'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-posts.swap');
    // Up to 10 drafts scheduled together, all or none (MCP schedule_posts).
    Route::post('/social-posts/send-batch', [SocialPostBatchController::class, 'send'])
        ->middleware(['throttle:10,1', IdempotencyKey::class])
        ->name('api.v1.social-posts.send-batch');
    Route::get('/social-posts/{socialPost}/send-preview', [SocialPostController::class, 'sendPreview'])
        ->name('api.v1.social-posts.send-preview');
    Route::post('/social-posts/{socialPost}/send', [SocialPostController::class, 'send'])
        ->middleware(['throttle:30,1', IdempotencyKey::class, CapTokenSends::class])
        ->name('api.v1.social-posts.send');
    // Try a failed publish again (MCP retry_post: preview → confirm).
    Route::get('/social-posts/{socialPost}/retry-preview', [PublishRetryController::class, 'preview'])
        ->middleware('throttle:60,1')
        ->name('api.v1.social-posts.retry-preview');
    Route::post('/social-posts/{socialPost}/retry', [PublishRetryController::class, 'store'])
        ->middleware(['throttle:30,1', IdempotencyKey::class, CapTokenSends::class])
        ->name('api.v1.social-posts.retry');
    // "It's live": the owner found a not_confirmed post on the network.
    Route::post('/social-posts/{socialPost}/mark-live', [PublishRetryController::class, 'markLive'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-posts.mark-live');
    Route::delete('/social-posts/{socialPost}/draft', [SocialPostController::class, 'discard'])
        ->name('api.v1.social-posts.discard');
    Route::post('/social-posts/{socialPost}/approve', [SocialApprovalController::class, 'approve'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-posts.approve');
    Route::get('/social-posts/{socialPost}/comments', [SocialApprovalController::class, 'comments'])
        ->name('api.v1.social-posts.comments.index');
    Route::post('/social-posts/{socialPost}/comments', [SocialApprovalController::class, 'comment'])
        ->middleware('throttle:60,1')
        ->name('api.v1.social-posts.comments.store');
    Route::post('/social-comments/{socialPostComment}/resolve', [SocialApprovalController::class, 'resolve'])
        ->name('api.v1.social-comments.resolve');
    Route::post('/social-comments/{socialPostComment}/apply', [SocialApprovalController::class, 'applySuggestion'])
        ->name('api.v1.social-comments.apply');
    Route::get('/social-posts/{socialPost}/approval-link', [SocialApprovalController::class, 'linkFor'])
        ->middleware('throttle:60,1')
        ->name('api.v1.social-posts.approval-link');
    // Every approval decision on the post (post detail; MCP get_approval_history).
    Route::get('/social-posts/{socialPost}/approval-audit', PostApprovalAuditController::class)
        ->middleware('throttle:60,1')
        ->name('api.v1.social-posts.approval-audit');
    Route::get('/social-approval-links', [SocialApprovalController::class, 'links'])
        ->middleware('throttle:60,1')
        ->name('api.v1.social-approval-links.index');
    Route::post('/social-approval-links', [SocialApprovalController::class, 'link'])
        ->middleware(['throttle:30,1', IdempotencyKey::class])
        ->name('api.v1.social-approval-links.store');
    Route::get('/social-approval-links/{socialApprovalLink}', [SocialApprovalController::class, 'show'])
        ->middleware('throttle:60,1')
        ->name('api.v1.social-approval-links.show');
    // Who decided what, when, and their comment (MCP get_approval_audit).
    Route::get('/social-approval-links/{socialApprovalLink}/audit.csv', ApprovalAuditController::class)
        ->middleware('throttle:30,1')
        ->name('api.v1.social-approval-links.audit');
    Route::patch('/social-approval-links/{socialApprovalLink}', [SocialApprovalController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-approval-links.update');
    Route::post('/social-approval-links/{socialApprovalLink}/approve', [SocialApprovalController::class, 'approveAll'])
        ->middleware('throttle:10,1')
        ->name('api.v1.social-approval-links.approve');
    // Send a reminder to the approver: one per link per 12 hours (in the controller).
    Route::post('/social-approval-links/{socialApprovalLink}/remind', [SocialApprovalController::class, 'remind'])
        ->middleware('throttle:10,1')
        ->name('api.v1.social-approval-links.remind');
    // The plan's calendar feed: URL (GET, MCP get_plan_calendar_link), on / new URL (POST), off (DELETE).
    Route::get('/social-approval-links/{socialApprovalLink}/calendar', [PlanCalendarController::class, 'show'])
        ->middleware('throttle:60,1')
        ->name('api.v1.social-approval-links.calendar.show');
    Route::post('/social-approval-links/{socialApprovalLink}/calendar', [PlanCalendarController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-approval-links.calendar.store');
    Route::delete('/social-approval-links/{socialApprovalLink}/calendar', [PlanCalendarController::class, 'destroy'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-approval-links.calendar.destroy');
    Route::delete('/social-approval-links/{socialApprovalLink}', [SocialApprovalController::class, 'revoke'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-approval-links.destroy');
    // v7 Profile: custom domain (Pro + Max) and link taps.
    Route::get('/me/domain', [ProfileDomainController::class, 'show'])
        ->middleware('throttle:60,1')
        ->name('api.v1.me.domain');
    Route::put('/me/domain', [ProfileDomainController::class, 'update'])
        ->middleware('throttle:20,1')
        ->name('api.v1.me.domain.update');
    Route::post('/me/domain/check', [ProfileDomainController::class, 'check'])
        ->middleware('throttle:20,1')
        ->name('api.v1.me.domain.check');
    Route::delete('/me/domain', [ProfileDomainController::class, 'destroy'])
        ->middleware('throttle:20,1')
        ->name('api.v1.me.domain.destroy');
    Route::get('/me/link-taps', [ProfileDomainController::class, 'taps'])
        ->middleware('throttle:60,1')
        ->name('api.v1.me.link-taps');
    // Monthly client reports + Preferences › Report emails (v7).
    Route::get('/me/report-settings', [ClientReportController::class, 'settings'])
        ->middleware('throttle:60,1')
        ->name('api.v1.me.report-settings');
    Route::patch('/me/report-settings', [ClientReportController::class, 'updateSettings'])
        ->middleware('throttle:30,1')
        ->name('api.v1.me.report-settings.update');
    Route::get('/client-reports', [ClientReportController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('api.v1.client-reports.index');
    Route::post('/client-reports', [ClientReportController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('api.v1.client-reports.store');
    Route::get('/client-reports/{clientReport}', [ClientReportController::class, 'show'])
        ->middleware('throttle:60,1')
        ->name('api.v1.client-reports.show');
    Route::patch('/client-reports/{clientReport}', [ClientReportController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('api.v1.client-reports.update');
    Route::post('/client-reports/{clientReport}/send', [ClientReportController::class, 'send'])
        ->middleware('throttle:10,1')
        ->name('api.v1.client-reports.send');
    Route::delete('/client-reports/{clientReport}/link', [ClientReportController::class, 'revoke'])
        ->middleware('throttle:30,1')
        ->name('api.v1.client-reports.revoke');
    // Client labels (v7): clients are labels on social accounts.
    Route::get('/client-labels', [ClientLabelController::class, 'index'])
        ->middleware('throttle:120,1')
        ->name('api.v1.client-labels.index');
    Route::post('/client-labels', [ClientLabelController::class, 'store'])
        ->middleware('throttle:60,1')
        ->name('api.v1.client-labels.store');
    Route::get('/client-labels/{clientLabel}', [ClientLabelController::class, 'show'])
        ->middleware('throttle:120,1')
        ->name('api.v1.client-labels.show');
    Route::post('/client-labels/{clientLabel}/ideas', [IdeasController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('api.v1.client-labels.ideas');
    Route::patch('/client-labels/{clientLabel}', [ClientLabelController::class, 'update'])
        ->middleware('throttle:60,1')
        ->name('api.v1.client-labels.update');
    Route::delete('/client-labels/{clientLabel}', [ClientLabelController::class, 'destroy'])
        ->middleware('throttle:60,1')
        ->name('api.v1.client-labels.destroy');
    Route::put('/social-accounts/{socialAccount}/client-labels', [ClientLabelController::class, 'setForAccount'])
        ->middleware('throttle:60,1')
        ->name('api.v1.social-accounts.client-labels');
    Route::get('/social-plan-links', [SocialPlanLinkController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('api.v1.social-plan-links.index');
    Route::post('/social-plan-links', [SocialPlanLinkController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-plan-links.store');
    Route::delete('/social-plan-links/{socialPlanLink}', [SocialPlanLinkController::class, 'destroy'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-plan-links.destroy');
    Route::delete('/social-posts/{socialPost}', [SocialPostController::class, 'destroy'])->name('api.v1.social-posts.destroy');

    // Inbox — DMs (Instagram) and comments (Instagram, Facebook) via Outstand.
    // Owner and team see (policies); INBOX_ENABLED=false answers 404.
    Route::prefix('inbox')->middleware(EnsureInboxEnabled::class)->group(function () {
        Route::get('/summary', [InboxController::class, 'summary'])
            ->middleware('throttle:120,1')
            ->name('api.v1.inbox.summary');
        Route::get('/conversations', [InboxController::class, 'index'])
            ->middleware('throttle:60,1')
            ->name('api.v1.inbox.conversations.index');
        Route::get('/conversations/{conversation}', [InboxController::class, 'show'])
            ->middleware('throttle:60,1')
            ->name('api.v1.inbox.conversations.show');
        Route::patch('/conversations/{conversation}', [InboxController::class, 'update'])
            ->middleware('throttle:60,1')
            ->name('api.v1.inbox.conversations.update');
        Route::post('/conversations/{conversation}/messages', [InboxController::class, 'send'])
            ->middleware('throttle:30,1')
            ->name('api.v1.inbox.conversations.messages.store');
        Route::post('/conversations/{conversation}/read', [InboxController::class, 'read'])
            ->middleware('throttle:60,1')
            ->name('api.v1.inbox.conversations.read');
        Route::get('/comments', [InboxCommentController::class, 'index'])
            ->middleware('throttle:60,1')
            ->name('api.v1.inbox.comments.index');
        Route::post('/comments/{comment}/reply', [InboxCommentController::class, 'reply'])
            ->middleware('throttle:30,1')
            ->name('api.v1.inbox.comments.reply');
        Route::post('/comments/{comment}/private-reply', [InboxCommentController::class, 'privateReply'])
            ->middleware('throttle:30,1')
            ->name('api.v1.inbox.comments.private-reply');
        Route::post('/comments/{comment}/read', [InboxCommentController::class, 'read'])
            ->middleware('throttle:60,1')
            ->name('api.v1.inbox.comments.read');
        // Comments and DMs as one list, for connected apps (MCP
        // list_conversations / reply_to_conversation). Same rows, policies
        // and reply paths as above.
        Route::get('/feed', [InboxFeedController::class, 'index'])
            ->middleware('throttle:60,1')
            ->name('api.v1.inbox.feed.index');
        Route::get('/feed/{item}', [InboxFeedController::class, 'show'])
            ->middleware('throttle:60,1')
            ->name('api.v1.inbox.feed.show');
        Route::post('/feed/{item}/reply', [InboxFeedController::class, 'reply'])
            ->middleware('throttle:30,1')
            ->name('api.v1.inbox.feed.reply');
        // Backlog #2 (Builder A): AI reply suggestions, Pro/Max, 300 Credits a tap.
        Route::post('/feed/{item}/suggestions', InboxSuggestionController::class)
            ->middleware('throttle:20,1')
            ->name('api.v1.inbox.feed.suggestions');
        Route::post('/feed/drafts', [InboxSuggestionController::class, 'drafts'])
            ->middleware('throttle:10,1')
            ->name('api.v1.inbox.feed.drafts');
    });
    // P6 (Builder A): Inbox › Feedback — client notes from approval links.
    // Not the relay's, so it stays on when INBOX_ENABLED is off.
    Route::get('/inbox/feedback', [InboxFeedbackController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('api.v1.inbox.feedback.index');

    // Crefile — the file library (R2-hosted)
    Route::get('/files', [FileController::class, 'index'])->name('api.v1.files.index');
    Route::post('/folders', [FolderController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('api.v1.folders.store');
    Route::patch('/folders/{folder}', [FolderController::class, 'update'])
        ->name('api.v1.folders.update');
    Route::delete('/folders/{folder}', [FolderController::class, 'destroy'])
        ->name('api.v1.folders.destroy');
    /* Declared before /files/{file} so "move" is never read as a ULID —
       the same reason the trash routes sit where they do. */
    Route::post('/files/move', [FileController::class, 'move'])
        ->middleware('throttle:60,1')
        ->name('api.v1.files.move');
    Route::post('/files/presign', [FileController::class, 'presign'])
        ->middleware('throttle:30,1')
        ->name('api.v1.files.presign');
    Route::post('/files/{file}/complete', [FileController::class, 'complete'])
        ->middleware('throttle:60,1')
        ->name('api.v1.files.complete');
    Route::post('/files/{file}/sizes', [FileController::class, 'sizes'])
        ->middleware('throttle:20,1')
        ->name('api.v1.files.sizes');
    /* Trash. Declared before /files/{file} so "trash" is never read as a
       ULID by the route matcher. */
    Route::get('/files/trash', [FileController::class, 'trash'])->name('api.v1.files.trash');
    // Media v2: usage (Free {used_bytes, quota_bytes}; paid {keep_used_bytes,
    // keep_quota_bytes}). Before /files/{file} for the same reason as trash.
    Route::get('/files/usage', [FileController::class, 'usage'])->name('api.v1.files.usage');
    Route::delete('/files/trash', [FileController::class, 'emptyTrash'])->name('api.v1.files.trash.empty');
    Route::post('/files/trash/{ulid}/restore', [FileController::class, 'restore'])->name('api.v1.files.trash.restore');
    Route::delete('/files/trash/{ulid}', [FileController::class, 'forceDestroy'])->name('api.v1.files.trash.force');

    Route::get('/files/{file}', [FileController::class, 'show'])->name('api.v1.files.show');
    // Media v2: Keep — retention never deletes a kept file (paid, within quota).
    Route::post('/files/{file}/keep', [FileController::class, 'keep'])
        ->middleware('throttle:60,1')
        ->name('api.v1.files.keep');
    Route::delete('/files/{file}/keep', [FileController::class, 'unkeep'])
        ->middleware('throttle:60,1')
        ->name('api.v1.files.unkeep');
    /* The owner's own download. Public Spaces and Transfers have had one
       since the bucket went private; this is the same signed URL, minted
       for the person who uploaded the bytes. */
    Route::get('/files/{file}/download', [FileController::class, 'download'])
        ->middleware('throttle:60,1')
        ->name('api.v1.files.download');

    /* Replacing a file's bytes. Same two steps as an upload — the browser
       PUTs straight to storage — but the file keeps its id, so Spaces and
       links that already point at it stay pointed at it. */
    Route::get('/files/{file}/versions', [FileVersionController::class, 'index'])->name('api.v1.files.versions.index');
    Route::post('/files/{file}/versions/presign', [FileVersionController::class, 'presign'])
        ->middleware('throttle:30,1')
        ->name('api.v1.files.versions.presign');
    Route::post('/files/{file}/versions/complete', [FileVersionController::class, 'complete'])
        ->middleware('throttle:60,1')
        ->name('api.v1.files.versions.complete');
    Route::post('/files/{file}/versions/{version}/restore', [FileVersionController::class, 'restore'])
        ->middleware('throttle:30,1')
        ->name('api.v1.files.versions.restore');
    Route::delete('/files/{file}/versions/{version}', [FileVersionController::class, 'destroy'])->name('api.v1.files.versions.destroy');

    Route::delete('/files/{file}', [FileController::class, 'destroy'])->name('api.v1.files.destroy');

    // Spaces
    Route::get('/spaces', [SpaceController::class, 'index'])->name('api.v1.spaces.index');
    Route::post('/spaces', [SpaceController::class, 'store'])->name('api.v1.spaces.store');
    Route::get('/spaces/{space}', [SpaceController::class, 'show'])->name('api.v1.spaces.show');
    Route::patch('/spaces/{space}', [SpaceController::class, 'update'])->name('api.v1.spaces.update');
    /* Append-only, unlike PATCH /spaces/{space} with an items array — that
       one reconciles, so "Add to Space" from the Files screen would have to
       send the whole document back. */
    // v7 Compose › Also add to (Galleries / Blogs, on publish).
    Route::put('/social-posts/{socialPost}/spaces', [SpaceController::class, 'setPostSpaces'])
        ->middleware('throttle:60,1')
        ->name('api.v1.social-posts.spaces');
    // v7 Blog posts.
    Route::get('/spaces/{space}/posts', [BlogPostController::class, 'index'])
        ->middleware('throttle:120,1')
        ->name('api.v1.spaces.posts.index');
    Route::post('/spaces/{space}/posts', [BlogPostController::class, 'store'])
        ->middleware('throttle:60,1')
        ->name('api.v1.spaces.posts.store');
    Route::get('/blog-posts/{blogPost}', [BlogPostController::class, 'show'])
        ->middleware('throttle:120,1')
        ->name('api.v1.blog-posts.show');
    Route::patch('/blog-posts/{blogPost}', [BlogPostController::class, 'update'])
        ->middleware('throttle:120,1')
        ->name('api.v1.blog-posts.update');
    Route::delete('/blog-posts/{blogPost}', [BlogPostController::class, 'destroy'])
        ->middleware('throttle:60,1')
        ->name('api.v1.blog-posts.destroy');
    Route::post('/blog-posts/{blogPost}/publish', [BlogPostController::class, 'publish'])
        ->middleware('throttle:60,1')
        ->name('api.v1.blog-posts.publish');
    Route::post('/blog-posts/{blogPost}/unpublish', [BlogPostController::class, 'unpublish'])
        ->middleware('throttle:60,1')
        ->name('api.v1.blog-posts.unpublish');
    Route::post('/blog-posts/{blogPost}/send-for-approval', [BlogPostController::class, 'sendForApproval'])
        ->middleware('throttle:30,1')
        ->name('api.v1.blog-posts.send-for-approval');
    // Post page (Builder B, 21 Nov, lent by A): a published post's reach / views / engagement per account.
    Route::get('/social-posts/{socialPost}/metrics', [SocialPostController::class, 'metrics'])
        ->middleware('throttle:60,1')
        ->name('api.v1.social-posts.metrics');
    // P8 (Builder B): every blog post of the owner (Today + Approvals, v10.2).
    Route::get('/blog-posts', [BlogPostController::class, 'all'])
        ->middleware('throttle:120,1')
        ->name('api.v1.blog-posts.index');
    Route::post('/spaces/{space}/items', [SpaceController::class, 'addItems'])
        ->middleware('throttle:60,1')
        ->name('api.v1.spaces.items.store');
    // What publishing would put live; a connected app's confirm_token (publish_space).
    Route::get('/spaces/{space}/publish-preview', [SpaceController::class, 'publishPreview'])
        ->middleware('throttle:60,1')
        ->name('api.v1.spaces.publish-preview');
    Route::post('/spaces/{space}/publish', [SpaceController::class, 'publish'])->name('api.v1.spaces.publish');
    Route::post('/spaces/{space}/unpublish', [SpaceController::class, 'unpublish'])->name('api.v1.spaces.unpublish');
    Route::post('/spaces/{space}/archive', [SpaceController::class, 'archive'])->name('api.v1.spaces.archive');
    Route::post('/spaces/{space}/reactivate', [SpaceController::class, 'reactivate'])->name('api.v1.spaces.reactivate');
    Route::post('/spaces/{space}/duplicate', [SpaceController::class, 'duplicate'])->name('api.v1.spaces.duplicate');
    Route::delete('/spaces/{space}', [SpaceController::class, 'destroy'])->name('api.v1.spaces.destroy');

    // Analytics — Insights → Analytics
    Route::get('/me/storage', StorageController::class)->name('api.v1.me.storage');
    Route::get('/me/storage/scan', [StorageController::class, 'scan'])->name('api.v1.me.storage.scan');
    Route::get('/me/analytics', AnalyticsController::class)->name('api.v1.me.analytics');
    Route::get('/insight/export.csv', InsightExportController::class)
        ->middleware('throttle:10,1')
        ->name('api.v1.insight.export');
    // The Insight PDF as a direct download (the app's Export menu), and a
    // short-lived signed link to it for connected apps (MCP).
    Route::get('/insight/export.pdf', [InsightPdfExportController::class, 'download'])
        ->middleware('throttle:10,1')
        ->name('api.v1.insight.export.pdf');
    // Shareable Insight links (Pro / Max): make, list, revoke.
    Route::post('/insight/share', [InsightShareController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('api.v1.insight.share.store');
    Route::get('/insight/share', [InsightShareController::class, 'index'])->name('api.v1.insight.share.index');
    Route::delete('/insight/share/{insightShareLink}', [InsightShareController::class, 'destroy'])->name('api.v1.insight.share.destroy');

    // Settings → Insight: the monthly email (opt-in, owner, Pro / Max).
    Route::get('/me/insight-settings', [InsightSettingsController::class, 'show'])->name('api.v1.me.insight-settings.show');
    Route::patch('/me/insight-settings', [InsightSettingsController::class, 'update'])->name('api.v1.me.insight-settings.update');
    // A 24-hour signed CSV link (MCP: get_insight_csv_link).
    Route::post('/insight/export-csv-link', [InsightExportController::class, 'link'])
        ->middleware('throttle:30,1')
        ->name('api.v1.insight.export-csv-link');
    Route::post('/insight/export-link', [InsightPdfExportController::class, 'link'])
        ->middleware('throttle:20,1')
        ->name('api.v1.insight.export-link');

    // Insight → Export PDF (design pick #8). Pro / Max; POST queues a build.
    Route::get('/insight/clients', [InsightReportController::class, 'clients'])->name('api.v1.insight.clients');
    Route::post('/insight/reports', [InsightReportController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('api.v1.insight.reports.store');
    Route::get('/insight/reports/{insightReport}', [InsightReportController::class, 'show'])->name('api.v1.insight.reports.show');
    // The same numbers without the PDF (MCP: get_insight_summary).
    Route::get('/insight/summary', InsightSummaryController::class)
        ->middleware('throttle:30,1')
        ->name('api.v1.insight.summary');
    // The top five posts by engagement (MCP: list_top_posts).
    Route::get('/insight/top-posts', InsightTopPostsController::class)
        ->middleware('throttle:30,1')
        ->name('api.v1.insight.top-posts');
    // Best weekday + hour slots from the workspace's own posts (MCP: get_best_times).
    Route::get('/insight/best-times', InsightBestTimesController::class)
        ->middleware('throttle:30,1')
        ->name('api.v1.insight.best-times');
    // The same two as CSVs (top posts; best times per channel and slot).
    Route::get('/insight/top-posts.csv', [InsightTopPostsController::class, 'csv'])
        ->middleware('throttle:30,1')
        ->name('api.v1.insight.top-posts.csv');
    Route::get('/insight/best-times.csv', [InsightBestTimesController::class, 'csv'])
        ->middleware('throttle:30,1')
        ->name('api.v1.insight.best-times.csv');

    // Proof of delivery. Deliberately not gated on a plan: "on every plan"
    // is what the screen promises, and evidence is not an upsell.
    Route::get('/me/deliveries', DeliveryLogController::class)->name('api.v1.me.deliveries');

    // Team — Settings → Team. The owner's screen; a seat cannot invite.
    Route::get('/team/members', [TeamController::class, 'index'])->name('api.v1.team.index');
    Route::post('/team/members', [TeamController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('api.v1.team.store');
    Route::patch('/team/members/{teamMember}', [TeamController::class, 'update'])->name('api.v1.team.update');
    Route::delete('/team/members/{teamMember}', [TeamController::class, 'destroy'])->name('api.v1.team.destroy');

    // Affiliate — /referral, hidden by a 404 until somebody is approved
    Route::get('/me/affiliate', [AffiliateController::class, 'show'])->name('api.v1.me.affiliate');
    Route::post('/affiliates/apply', [AffiliateController::class, 'apply'])
        ->middleware('throttle:5,1')
        ->name('api.v1.affiliates.apply');

    // Subscription — Settings → Subscription
    Route::get('/me/subscription', [SubscriptionController::class, 'show'])->name('api.v1.me.subscription');
    // What a change of plan would charge — read before the confirm sheet (b202611140813).
    Route::get('/me/subscription/change-preview', [SubscriptionController::class, 'changePreview'])
        ->middleware('throttle:30,1')
        ->name('api.v1.me.subscription.change-preview');
    Route::post('/me/subscription/checkout', [SubscriptionController::class, 'checkout'])
        ->middleware('throttle:10,1')
        ->name('api.v1.me.subscription.checkout');
    Route::post('/me/subscription/seats', [SubscriptionController::class, 'seats'])
        ->middleware('throttle:10,1')
        ->name('api.v1.me.subscription.seats');
    Route::post('/me/subscription/cancel', [SubscriptionController::class, 'cancel'])->name('api.v1.me.subscription.cancel');
    Route::post('/me/subscription/portal', [SubscriptionController::class, 'portal'])
        ->middleware('throttle:10,1')
        ->name('api.v1.me.subscription.portal');
    Route::get('/me/invoices', [SubscriptionController::class, 'invoices'])->name('api.v1.me.invoices');

    // "Waiting your approval": links sent to my (verified) email with posts
    // still waiting on my decision.
    Route::get('/me/approvals/waiting', [SocialApprovalController::class, 'waiting'])
        ->middleware('throttle:60,1')->name('api.v1.me.approvals.waiting');
    // Deciding from an MCP client (decide_approval): preview → confirm_token → decide.
    Route::get('/me/approvals/{post}/preview', [McpApprovalController::class, 'preview'])
        ->middleware('throttle:60,1')
        ->name('api.v1.me.approvals.preview');
    Route::post('/me/approvals/{post}/decision', [McpApprovalController::class, 'decide'])
        ->middleware('throttle:30,1')
        ->name('api.v1.me.approvals.decide');
    // "Reports shared with you": Content Plans sent to my verified email and Insight share links made with my email as recipient.
    Route::get('/me/reports/shared', [SocialApprovalController::class, 'sharedReports'])
        ->middleware('throttle:60,1')->name('api.v1.me.reports.shared');
    // Show a draft to the client on a Content Plan covering its date.
    Route::post('/social-posts/{socialPost}/review', [SocialApprovalController::class, 'markForReview'])
        ->middleware('throttle:60,1')
        ->name('api.v1.social-posts.review');

    // v10.5 (Builder A): Auto DM on comment, per post — Pro/Max, 100 (Fixed text) / 300 (Written by AI) Credits a DM.
    Route::get('/social-posts/{socialPost}/auto-dm', [AutoDmController::class, 'show'])->name('api.v1.social-posts.auto-dm');
    Route::put('/social-posts/{socialPost}/auto-dm', [AutoDmController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-posts.auto-dm.update');
    Route::delete('/social-posts/{socialPost}/auto-dm', [AutoDmController::class, 'destroy'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-posts.auto-dm.destroy');

    // Bell, Needs Attention, and the five switches
    Route::get('/me/attention', [NotificationController::class, 'attention'])->name('api.v1.me.attention');
    Route::get('/me/today', MorningSummaryController::class)->name('api.v1.me.today');
    Route::get('/me/activity', [NotificationController::class, 'activity'])->name('api.v1.me.activity');
    Route::get('/me/notifications', [NotificationController::class, 'index'])->name('api.v1.me.notifications');
    Route::post('/me/notifications/read', [NotificationController::class, 'read'])->name('api.v1.me.notifications.read');
    Route::get('/me/notification-preferences', [NotificationController::class, 'preferences'])->name('api.v1.me.notification-preferences');
    Route::patch('/me/notification-preferences', [NotificationController::class, 'updatePreferences'])->name('api.v1.me.notification-preferences.update');
    // The three email switches (MCP get/update_notification_settings).
    Route::get('/me/notification-settings', [NotificationSettingsController::class, 'show'])
        ->middleware('throttle:60,1')
        ->name('api.v1.me.notification-settings');
    Route::patch('/me/notification-settings', [NotificationSettingsController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('api.v1.me.notification-settings.update');

    // ── v1.32 (prototype → live, step 1) ──
    // What's new seen (and other small account flags).
    Route::patch('/me', [MeController::class, 'update'])->name('api.v1.me.update');
    // Share plan: one fixed link per label or account; More › Shared plans.
    Route::get('/shared-plans', [SharePlanController::class, 'index'])->name('api.v1.shared-plans.index');
    Route::get('/client-labels/{clientLabel}/share', [SharePlanController::class, 'showLabel'])->name('api.v1.client-labels.share.show');
    Route::patch('/client-labels/{clientLabel}/share', [SharePlanController::class, 'updateLabel'])->name('api.v1.client-labels.share.update');
    Route::get('/social-accounts/{socialAccount}/share', [SharePlanController::class, 'showAccount'])->name('api.v1.social-accounts.share.show');
    Route::patch('/social-accounts/{socialAccount}/share', [SharePlanController::class, 'updateAccount'])->name('api.v1.social-accounts.share.update');
    // Version history + Edit an approved post (keep | back).
    Route::get('/social-posts/{socialPost}/versions', [PostVersionController::class, 'index'])->name('api.v1.social-posts.versions');
    Route::post('/social-posts/{socialPost}/edit-approved', [PostVersionController::class, 'editApproved'])
        ->middleware('throttle:30,1')
        ->name('api.v1.social-posts.edit-approved');
    // Space (the brainstorm board): cards + account circles.
    Route::get('/space', [SpaceBoardController::class, 'show'])->name('api.v1.space.show');
    Route::put('/space', [SpaceBoardController::class, 'update'])
        ->middleware('throttle:60,1')
        ->name('api.v1.space.update');
});
