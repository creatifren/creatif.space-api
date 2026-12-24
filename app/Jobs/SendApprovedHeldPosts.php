<?php

namespace App\Jobs;

use App\Enums\SocialPostApproval;
use App\Enums\SocialPostStatus;
use App\Enums\SocialPostTargetStatus;
use App\Exceptions\AccountReconnectRequired;
use App\Exceptions\NotEnoughCredits;
use App\Exceptions\PublishPreflightFailed;
use App\Exceptions\ScheduleBeyondHorizon;
use App\Http\Controllers\Api\V1\PublicApprovalController;
use App\Models\SocialPost;
use App\Notifications\SocialPostDecided;
use App\Notifications\SocialPostFailed;
use App\Services\DemoSocialProvider;
use App\Support\PlanQuota;
use App\Support\ScheduleHorizon;
use App\Support\SocialPostRelay;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Posts held because their slot was further out than the relay accepts
 * (SocialPostRelay::heldForLater): approved ones (a client's or the owner's
 * yes) and the owner's own posts scheduled past it (Pro/Max: up to 180
 * days). Each goes to the relay as soon as its slot is inside the horizon,
 * charged then, like any send.
 *
 * The plan is checked again first (29 Nov 2026): a post held on Pro/Max
 * whose owner has since dropped to a plan that does not reach its slot
 * (Free: 7 days) is not sent and not charged — it is marked Failed with
 * the reason and the owner is told (upgrade and try again, or move it
 * inside the window). Charging at scheduling would not stop that: the
 * right to the slot is what lapses, so it is read when the post goes.
 *
 * One that still cannot go (Credits, a disconnected account, a network
 * refusal):
 * - on an approval link: stays approved and held, its owner is told once
 *   a day per post, and it is tried again;
 * - otherwise (the owner's own): marked Failed with the reason, and the
 *   owner is told once (SocialPostFailed) — it shows in failed posts and
 *   can be tried again from there.
 */
class SendApprovedHeldPosts implements ShouldQueue
{
    use Queueable;

    private const BATCH = 100;

    /** No new send is started after this long; the rest waits for the next run (every 5 minutes). */
    private const RUN_SECONDS = 180;

    /** Longer than one send can take, as this job's own limit is. */
    private const LOCK_SECONDS = 900;

    public int $tries = 1;

    /**
     * A send uploads its video to the relay inside this job. At the default
     * 60 s the job was killed on the way (twice on 20 Dec 2026).
     */
    public int $timeout = 900;

    public function handle(SocialPostRelay $relay): void
    {
        $held = SocialPost::query()
            ->real()
            ->where('status', SocialPostStatus::Scheduled)
            ->where(fn ($q) => $q
                ->where('approval', SocialPostApproval::Approved->value)
                ->orWhere(fn ($q) => $q->whereNull('approval')
                    ->where('raw_payload->hold', SocialPostRelay::HORIZON_HOLD['hold'])))
            ->whereNull('provider_post_id')
            ->whereNotNull('scheduled_at')
            ->orderBy('scheduled_at')
            ->limit(self::BATCH)
            ->get(['id', 'provider', 'scheduled_at']);

        $started = microtime(true);
        foreach ($held as $row) {
            if (microtime(true) - $started > self::RUN_SECONDS) {
                return;
            }
            if (ScheduleHorizon::beyond($row->provider, $row->scheduled_at)) {
                continue;
            }

            Cache::lock("social-post:{$row->id}:approve", self::LOCK_SECONDS)->get(function () use ($row, $relay): void {
                $post = SocialPost::query()->with('user')->find($row->id);
                if ($post === null || ! SocialPostRelay::heldForLater($post)
                    || ScheduleHorizon::beyond($post->provider, $post->scheduled_at)) {
                    return;
                }

                $beyond = self::beyondPlan($post);
                if ($beyond !== null) {
                    $this->markFailed($post, $beyond);

                    return;
                }

                try {
                    $relay->send($post);
                } catch (ValidationException|AccountReconnectRequired|PublishPreflightFailed|NotEnoughCredits|ScheduleBeyondHorizon $e) {
                    $this->blocked($post, $e->getMessage());
                } catch (Throwable $e) {
                    Log::warning('social.held_send_failed', ['post' => $post->id, 'error' => $e->getMessage()]);
                    // The relay down or busy (no answer, 5xx, 429) on the
                    // owner's own post: tried again on the next run while its
                    // slot is more than an hour away; only then failed.
                    if (self::transient($e) && ! $post->approvalLinks()->exists()
                        && $post->scheduled_at !== null && $post->scheduled_at->greaterThan(now()->addHour())) {
                        return;
                    }
                    $this->blocked($post, PublicApprovalController::refusedBy($post, $e));
                }
            });
        }
    }

    /**
     * Why the owner's plan no longer covers this held post's slot, or null
     * when it does. Same rule as scheduling (PlanQuota::scheduleWindowDays).
     */
    public static function beyondPlan(SocialPost $post): ?string
    {
        $days = PlanQuota::scheduleWindowDays($post->user);
        if ($days === null || $post->scheduled_at === null
            || ! $post->scheduled_at->copy()->utc()->greaterThan(now()->utc()->addDays($days))) {
            return null;
        }

        return "Your plan now schedules up to {$days} days ahead, and this post is set for "
            .$post->scheduled_at->copy()->utc()->format('j M Y').'. It was not sent and no Credits were used. '
            ."Upgrade to Pro or Max and try it again, or move it to a date within {$days} days.";
    }

    private static function transient(Throwable $e): bool
    {
        return $e instanceof ConnectionException
            || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429));
    }

    private function blocked(SocialPost $post, string $why): void
    {
        $link = $post->approvalLinks()->latest('social_approval_links.id')->first();
        if ($link === null) {
            $this->markFailed($post, $why);

            return;
        }
        if (! Cache::add("held-send-blocked:{$post->id}", 1, now()->addDay())) {
            return;
        }

        $link->user->notify(new SocialPostDecided(
            $link, SocialPostDecided::BLOCKED, (string) ($post->approval_by ?? 'Your client'), 1, $post,
            $why.' It stays approved; we try again automatically.',
        ));
    }

    /**
     * The owner's own held post cannot go: Failed, with the reason on each
     * destination, so it shows (failed posts, retry) — never a post that
     * quietly stays "scheduled" past its time. Nothing was charged.
     */
    private function markFailed(SocialPost $post, string $why): void
    {
        $reason = Str::limit($why, 480);
        DB::transaction(function () use ($post, $reason): void {
            $post->targets()->where('status', SocialPostTargetStatus::Pending)
                ->update(['status' => SocialPostTargetStatus::Failed, 'fail_reason' => $reason]);
            // Out of the hold for good: a later "try again" (retryFailed)
            // sends it itself, so this job must not pick it up again —
            // hence no hold mark and no bare Approved (approval_by/at stay).
            $post->update([
                'status' => SocialPostStatus::Failed,
                'fail_reason' => $reason,
                'raw_payload' => null,
                'approval' => null,
            ]);
        });

        if ($post->provider !== DemoSocialProvider::NAME && $post->claimFailureNotice()) {
            $post->user->notify(new SocialPostFailed($post));
        }
    }
}
