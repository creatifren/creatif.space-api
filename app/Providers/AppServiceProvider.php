<?php

namespace App\Providers;

use App\Contracts\SocialProvider;
use App\Mcp\McpTokenResolver;
use App\Models\User;
use App\OAuth\OAuthRateLimits;
use App\Services\ErrorTracking;
use App\Support\ClientBadges;
use App\Support\CopyBeforeMigrate;
use App\Support\Insight\InsightCache;
use App\Support\JobWatch;
use App\Support\PostSpaces;
use App\Support\SocialProviders;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The relay for new accounts and posts; rows that exist ask
        // SocialProviders::for() for the one that holds them.
        $this->app->bind(SocialProvider::class, fn ($app) => $app->make(SocialProviders::class)->current());

        // OAuth routes are declared in routes/web.php and routes/oauth.php:
        // only the authorization-code flow, with PKCE enforced. Must be set
        // before Passport's provider boots.
        Passport::ignoreRoutes();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Per-request memo of client labels per account (v7): never carried into the next request.
        $this->app->terminating(function (): void {
            ClientBadges::flush();
            PostSpaces::flush();
        });
        Date::use(CarbonImmutable::class);
        OAuthRateLimits::register();

        Model::shouldBeStrict(! $this->app->isProduction());

        DB::prohibitDestructiveCommands($this->app->isProduction());

        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        Vite::useAggressivePrefetching();

        // New follower readings, posts and approvals retire cached Insight answers.
        InsightCache::register();

        $this->configureMcpAuth();

        // The reset form lives on the Next.js side, not in Laravel.
        ResetPassword::createUrlUsing(fn (User $user, string $token): string => config('app.frontend_url')
            .'/reset-password?token='.$token.'&email='.urlencode($user->email));

        // Errors inside a job name the job; a job that fails for good is
        // reported even when its exception never reaches the handler.
        Queue::before(fn (JobProcessing $event) => ErrorTracking::jobStarted($event->job->resolveName()));
        Queue::after(fn (JobProcessed $event) => ErrorTracking::jobFinished());
        Queue::looping(fn () => ErrorTracking::jobFinished());
        Queue::failing(function (JobFailed $event): void {
            ErrorTracking::report($event->exception, ['job' => $event->job->resolveName()]);
        });

        // Production: the database is copied off the server before it changes.
        Event::listen(fn (MigrationsStarted $event) => $this->app->make(CopyBeforeMigrate::class)->handle($event));

        // When each scheduled job last finished well (ops:jobs-watch).
        Event::listen(fn (ScheduledTaskFinished $event) => JobWatch::ran($event->task));
        Queue::after(function (JobProcessed $event): void {
            if (! $event->job->hasFailed()) {
                JobWatch::processed($event->job->resolveName());
            }
        });
    }

    /**
     * OAuth 2.1 (Passport) and personal API keys for MCP clients.
     */
    private function configureMcpAuth(): void
    {
        Passport::tokensCan((array) config('mcp.scopes'));
        Passport::setDefaultScope((array) config('mcp.default_scopes'));
        Passport::tokensExpireIn(CarbonImmutable::now()->addMinutes((int) config('mcp.access_token_ttl_minutes')));
        Passport::refreshTokensExpireIn(CarbonImmutable::now()->addDays((int) config('mcp.refresh_token_ttl_days')));
        Passport::authorizationView('oauth.authorize');

        // The SPA cookie stays Sanctum's; bearer tokens are the `mcp`
        // guard's alone, so every one of them passes EnforceTokenScope.
        Sanctum::getAccessTokenFromRequestUsing(fn () => null);

        Auth::viaRequest('mcp-token', function (Request $request) {
            $context = $this->app->make(McpTokenResolver::class)->fromRequest($request);
            if ($context === null) {
                return null;
            }

            $request->attributes->set('mcp_token', $context);

            return $context->user;
        });
    }
}
