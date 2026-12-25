<?php

use App\Http\Controllers\Api\V1\ProfileFontController;
use App\Http\Controllers\Auth\AppleAuthController;
use App\Http\Controllers\Auth\ApproverLinkController;
use App\Http\Controllers\Auth\EmailCodeAuthController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Auth\PasswordAuthController;
use App\Http\Controllers\Auth\ReviewerLoginController;
use App\Http\Controllers\OAuth\SwitchAccountController;
use App\Http\Middleware\BindAuthRequestToSession;
use App\Http\Middleware\OAuthFailureLimit;
use App\Http\Middleware\PendingAuthorizations;
use App\Http\Middleware\RememberPendingAuthorization;
use App\Http\Middleware\RequirePkce;
use App\Http\Middleware\ResolveClientMetadataDocument;
use App\Models\User;
use App\OAuth\AuthorizeResume;
use App\OAuth\OAuthRateLimits;
use App\Support\Onboarding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;

Route::get('/', fn () => redirect(config('app.frontend_url')));

// A profile's uploaded display font. Here, not under /api, so it can carry
// its own open CORS header — see ProfileFontController::show.
Route::get('/fonts/{handle}', [ProfileFontController::class, 'show'])->middleware('throttle:120,1')->name('profiles.font');

// Google OAuth (session-based, consumed by the Next.js SPA via Sanctum cookies)
Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect'])->middleware('throttle:20,1')->name('auth.google.redirect');
Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->middleware('throttle:20,1')->name('auth.google.callback');
// The Android app: an ID token from Credential Manager, posted from inside the WebView (see GoogleAuthController::native).
Route::post('/auth/google/native', [GoogleAuthController::class, 'native'])
    ->middleware('throttle:10,1')
    ->name('auth.google.native');
// The iPhone app: Sign in with Apple, the same way.
Route::post('/auth/apple/native', [AppleAuthController::class, 'native'])
    ->middleware('throttle:10,1')
    ->name('auth.apple.native');

// An approver's one-time email sign-in link (POST /api/v1/a/{token}/email-link
// sends it): signs in or creates that address and returns to the approval page.
Route::get('/auth/approver-link/{token}', ApproverLinkController::class)
    ->middleware('throttle:20,1')
    ->name('auth.approver-link');

// v7 sign-in: email + a 6-digit code (new address = new account).
Route::post('/auth/email-code', [EmailCodeAuthController::class, 'send'])
    ->middleware('throttle:5,1')
    ->name('auth.email-code');
Route::post('/auth/email-code/verify', [EmailCodeAuthController::class, 'verify'])
    ->middleware('throttle:10,1')
    ->name('auth.email-code.verify');

// Email + password. JSON for the SPA except the verify link, which is opened
// from an inbox and redirects back to the frontend.
Route::middleware('throttle:5,1')->group(function () {
    Route::post('/auth/register', [PasswordAuthController::class, 'register'])->name('auth.register');
    Route::post('/auth/login', [PasswordAuthController::class, 'login'])->name('auth.login');
    Route::post('/auth/forgot-password', [PasswordAuthController::class, 'forgot'])->name('password.email');
    Route::post('/auth/reset-password', [PasswordAuthController::class, 'reset'])->name('password.update');
});
// Directory reviewers only (staff-set flag, `php artisan reviewer:grant`):
// password sign-in with no verification step. Every other account is
// refused here, whatever its password. Throttled per IP and per address.
Route::post('/auth/reviewer/login', ReviewerLoginController::class)
    ->middleware('throttle:10,1')
    ->name('auth.reviewer.login');

Route::get('/auth/email/verify/{id}/{hash}', [PasswordAuthController::class, 'verify'])
    ->middleware('throttle:10,1')
    ->name('verification.verify');

Route::post('/auth/logout', function () {
    Auth::guard('web')->logout();
    request()->session()->invalidate();
    request()->session()->regenerateToken();

    return response()->noContent();
})->middleware(['auth', 'throttle:30,1'])->name('auth.logout');

// OAuth 2.1 for MCP clients — the browser half: the consent screen and its
// two buttons. Session-based, like the rest of web.php; a guest is sent to
// the frontend's login and comes back through /oauth/resume.
Route::get('/oauth/authorize', [AuthorizationController::class, 'authorize'])
    ->middleware([OAuthFailureLimit::class, 'throttle:'.OAuthRateLimits::AUTHORIZE, RequirePkce::class, ResolveClientMetadataDocument::class, RememberPendingAuthorization::class, PendingAuthorizations::class])
    ->name('passport.authorizations.authorize');
Route::middleware('auth')->group(function () {
    Route::post('/oauth/authorize', [ApproveAuthorizationController::class, 'approve'])
        ->middleware(['throttle:'.OAuthRateLimits::AUTHORIZE, PendingAuthorizations::class, BindAuthRequestToSession::class])
        ->name('passport.authorizations.approve');
    Route::delete('/oauth/authorize', [DenyAuthorizationController::class, 'deny'])
        ->middleware(['throttle:'.OAuthRateLimits::AUTHORIZE, PendingAuthorizations::class])
        ->name('passport.authorizations.deny');
});

// "Not you? Use another account" on the consent screen: signs out of this
// app only and returns to the same authorize URL. CSRF like any web POST.
Route::post('/oauth/switch-account', SwitchAccountController::class)
    ->middleware('throttle:30,1')
    ->name('oauth.switch-account');

// Back from the frontend's login to the authorize request that sent the
// person there. Only ever an /oauth/authorize URL on this host: the signed
// ?r= (AuthorizeResume) that survives a sign-out or account switch on the
// way, else the one remembered in the session. A guest goes on to the login
// again; an ?r= that is too old says so instead of a dead end.
Route::get('/oauth/resume', function (Request $request) {
    $intended = (string) session()->pull('oauth.intended', '');
    $url = AuthorizeResume::url($request->query('r'))
        ?? (str_starts_with($intended, url('/oauth/authorize').'?') ? $intended : null);

    if ($url === null) {
        return $request->has('r')
            ? response()->view('oauth.expired', [], 400)
            : redirect(config('app.frontend_url'));
    }

    return redirect()->to($url);
})->middleware('throttle:30,1')->name('oauth.resume');

// RFC 9116: how to report a security problem. Plain text, public, cached a day.
Route::get('/.well-known/security.txt', function () {
    $body = implode("\n", [
        'Contact: mailto:hello@creatif.space',
        'Expires: '.now()->utc()->addYear()->startOfDay()->format('Y-m-d\TH:i:s.000\Z'),
        'Preferred-Languages: en, id',
        'Canonical: '.rtrim((string) config('app.url'), '/').'/.well-known/security.txt',
    ])."\n";

    return response($body, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'public, max-age=86400']);
})->middleware('throttle:60,1')->name('security.txt');

// Stop the reminder emails for new accounts, from the email, without signing
// in: the signature is the proof. Opening the link only asks (mail scanners
// open links); the button, or the mail app's own unsubscribe, posts.
Route::get('/emails/reminders/{user}/stop', fn (Request $request, User $user) => response()
    ->view('reminders-stop', ['done' => false, 'action' => $request->fullUrl()], 200, ['Cache-Control' => 'no-store']))
    ->middleware(['signed', 'throttle:30,1'])->name('reminders.stop');
Route::post('/emails/reminders/{user}/stop', function (User $user) {
    Onboarding::stopReminders($user);

    return response()->view('reminders-stop', ['done' => true, 'action' => ''], 200, ['Cache-Control' => 'no-store']);
})->middleware(['signed', 'throttle:30,1']);
