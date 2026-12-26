<?php

namespace App\Jobs;

use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\MorningSummaryPush;
use App\Notifications\NotificationChannels;
use App\Support\MorningSummary;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hourly: one push at 08:00 in the person's own timezone, only when a client,
 * a failed post or an empty day needs them (App\Support\MorningSummary).
 * Its own switch (push_events.morning), apart from the one in the app.
 */
class SendMorningSummaries implements ShouldQueue
{
    use Queueable;

    public const HOUR = 8;

    public int $tries = 1;

    public function handle(): void
    {
        User::query()->where('status', UserStatus::Active)->whereHas('deviceTokens')->eachById(function (User $user): void {
            // A zone nobody ever told us would mean a push in the middle of the night.
            $zone = MorningSummary::knownTimezone($user);
            if ($zone === null) {
                return;
            }
            $now = CarbonImmutable::now($zone);
            if ($now->hour !== self::HOUR || NotificationChannels::push($user, 'morning') === []) {
                return;
            }
            try {
                $today = MorningSummary::for($user);
                if ($today['total'] > 0 && Cache::add("morning-summary:{$user->id}:{$now->format('Y-m-d')}", 1, now()->addDays(2))) {
                    $user->notify(new MorningSummaryPush($today));
                }
            } catch (Throwable $e) {
                Log::warning('morning_summary.failed', ['user' => $user->id, 'error' => $e->getMessage()]);
            }
        });
    }
}
