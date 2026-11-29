<?php

namespace App\Jobs;

use App\Enums\SocialPostStatus;
use App\Models\SocialPost;
use App\Models\User;
use App\Notifications\PostsBeyondPlan;
use App\Support\PlanQuota;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Daily: owners whose plan no longer reaches some of their scheduled posts
 * (a Pro/Max owner who dropped to Free with posts more than 7 days out)
 * hear it — once a week while it lasts, never deleted. The posts stay
 * scheduled; SendApprovedHeldPosts refuses them at send time (no charge)
 * unless the plan covers them again or they were moved inside the window.
 * Only posts not at the relay yet: those already sent were paid and go.
 */
class NotifyPostsBeyondPlan implements ShouldQueue
{
    use Queueable;

    /** The shortest window any plan has (Free); nothing nearer can be beyond. */
    private const MIN_WINDOW_DAYS = 7;

    /** @return list<array{user: string, posts: int, days: int}> */
    public function handle(): array
    {
        $out = [];
        $owners = self::waiting()->where('scheduled_at', '>', now()->addDays(self::MIN_WINDOW_DAYS))
            ->distinct()->pluck('user_id');

        foreach (User::query()->with('notificationPreferences')->whereIn('id', $owners)->get() as $owner) {
            $days = PlanQuota::scheduleWindowDays($owner);
            if ($days === null) {
                continue;
            }
            $count = self::waiting()->where('user_id', $owner->id)
                ->where('scheduled_at', '>', now()->addDays($days))->count();
            if ($count === 0 || ! Cache::add("posts-beyond-plan:{$owner->id}", 1, now()->addDays(7))) {
                continue;
            }

            $owner->notify(new PostsBeyondPlan($count, $days));
            $out[] = ['user' => $owner->ulid, 'posts' => $count, 'days' => $days];
        }

        return $out;
    }

    /** @return \Illuminate\Database\Eloquent\Builder<SocialPost> */
    private static function waiting()
    {
        return SocialPost::query()->real()
            ->where('status', SocialPostStatus::Scheduled)
            ->whereNull('provider_post_id')
            ->whereNotNull('scheduled_at');
    }
}
