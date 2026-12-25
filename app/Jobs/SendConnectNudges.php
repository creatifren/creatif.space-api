<?php

namespace App\Jobs;

use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Onboarding;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hourly, only while services.onboarding.reminders is on: the day-1 "connect
 * your first account" email and the day-4 "first post" email. Onboarding
 * decides and sends; each once ever per account, and never to accounts older
 * than its window, so turning it on does not mail everyone from before.
 */
class SendConnectNudges implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        if (! config('services.onboarding.reminders')) {
            return;
        }
        $now = CarbonImmutable::now();

        // Sample accounts do not count: every new account starts with some.
        $this->each(
            $this->ofAge($now, Onboarding::NUDGE_AFTER_HOURS, Onboarding::NUDGE_UNTIL_HOURS)
                ->whereNull('connect_nudge_sent_at')
                ->whereDoesntHave('socialAccounts', fn (Builder $q) => $q->where('is_demo', false)),
            fn (User $user) => Onboarding::nudge($user, $now),
        );
        $this->each(
            $this->ofAge($now, Onboarding::FIRST_POST_AFTER_HOURS, Onboarding::FIRST_POST_UNTIL_HOURS)
                ->whereNull('first_post_nudge_sent_at')
                ->whereHas('socialAccounts', fn (Builder $q) => $q->where('is_demo', false)),
            fn (User $user) => Onboarding::firstPost($user, $now),
        );
    }

    /** @return Builder<User> */
    private function ofAge(CarbonImmutable $now, int $after, int $until): Builder
    {
        return User::query()
            ->where('status', UserStatus::Active)
            ->whereNotNull('welcome_sent_at')
            ->whereBetween('created_at', [$now->subHours($until), $now->subHours($after)])
            ->with('notificationPreferences');
    }

    /**
     * @param  Builder<User>  $query
     * @param  callable(User): bool  $send
     */
    private function each(Builder $query, callable $send): void
    {
        $query->chunkById(200, function ($users) use ($send): void {
            foreach ($users as $user) {
                try {
                    $send($user);
                } catch (Throwable $e) {
                    Log::warning('onboarding_reminder.failed', ['user' => $user->id, 'error' => $e->getMessage()]);
                }
            }
        });
    }
}
