<?php

namespace App\Jobs;

use App\Casts\UtcDateTime;
use App\Enums\SocialPostApproval;
use App\Enums\SocialPostStatus;
use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Notifications\ApprovalExpired;
use App\Support\ApprovalDeadline;
use App\Support\SharePlan;
use App\Support\SilentYes;
use App\Support\SocialPostRelay;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * v1.32 "Not approved in time" (Share plan rule, Rizal 19 Dec): a post still
 * waiting for a yes when its deadline passes does not go out. It is marked
 * Failed with that reason (nothing was charged — held posts are charged when
 * they are sent) and the owner is told once; it can be rescheduled.
 *
 * Deadline (ApprovalDeadline): answer_hours (default 24) before its time on a
 * Share plan the post's accounts are on, or its time when it was sent at short
 * notice; for any other held post, its time itself — an old
 * post left "waiting" with a past time stops waiting (backlog #2).
 */
class ExpireUnapprovedPosts implements ShouldQueue
{
    use Queueable;

    public const REASON = 'Not approved in time — it was still waiting for approval when its deadline passed.';

    private const BATCH = 200;

    /** The longest answer_hours a Share plan may set. */
    private const MAX_HOURS = 168;

    public int $tries = 1;

    public function handle(?SocialPostRelay $relay = null): void
    {
        $relay ??= app(SocialPostRelay::class);
        $held = [SocialPostApproval::Awaiting->value, SocialPostApproval::Client->value, SocialPostApproval::Revision->value];

        $candidates = SocialPost::query()
            ->real()
            ->where('status', SocialPostStatus::Scheduled)
            ->whereIn('approval', $held)
            ->whereNull('provider_post_id')
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', UtcDateTime::bind(now()->addHours(self::MAX_HOURS)))
            ->with('targets:id,social_post_id,social_account_id')
            ->orderBy('scheduled_at')
            ->limit(self::BATCH)
            ->get();

        $hoursByUser = [];
        $asked = ApprovalDeadline::askedAt($candidates);
        foreach ($candidates as $post) {
            if ($post->scheduled_at === null) {
                continue;
            }
            [$hours, $approver, $since] = $this->answerHours($post, $hoursByUser);
            $deadline = ApprovalDeadline::for($post, $hours, ApprovalDeadline::later($asked[$post->id] ?? null, $since));
            if ($deadline->isFuture()) {
                continue;
            }

            // Agreed with this client: no answer means yes. A send that fails is
            // tried again, about every half hour, until an hour before its time.
            $silent = SilentYes::covers($post);
            if ($silent !== null) {
                try {
                    if (Cache::add("silent-yes:{$post->id}:{$post->scheduled_at->getTimestamp()}", 1, now()->addMinutes(28))) {
                        SilentYes::approve($post, $silent, $relay);
                    }

                    continue;
                } catch (Throwable $e) {
                    Log::warning('approval.silent_yes_failed', ['post' => $post->id, 'error' => $e->getMessage()]);
                    if ($post->scheduled_at->isAfter(now()->addHour())) {
                        continue;
                    }
                }
            }

            // An approval under way holds this lock while the relay answers:
            // left alone, the next run sees what it became.
            $changed = Cache::lock("social-post:{$post->id}:approve", 30)->get(fn (): int => SocialPost::query()->whereKey($post->id)
                ->where('status', SocialPostStatus::Scheduled->value)
                ->whereIn('approval', $held)
                ->whereNull('provider_post_id')
                ->update(['status' => SocialPostStatus::Failed->value, 'fail_reason' => self::REASON]));
            if ($changed !== 1) {
                continue;
            }
            $post->refresh();
            Log::info('approval.expired', ['post' => $post->id, 'hours' => $hours]);

            try {
                if ($post->claimFailureNotice()) {
                    $post->user->notify(new ApprovalExpired($post, $approver));
                }
            } catch (Throwable $e) {
                Log::warning('approval.expired_notify_failed', ['post' => $post->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * The strictest deadline of the Share plans covering this post's
     * accounts; 0 (its time) when none does.
     *
     * @param  array<int, array<int, array{hours: int, accounts: list<int>, approver: ?string, since: ?CarbonImmutable}>>  $cache
     * @return array{0: int, 1: ?string, 2: ?CarbonImmutable} hours, who was asked (for the owner's email), and since when the plan exists
     */
    private function answerHours(SocialPost $post, array &$cache): array
    {
        $cache[$post->user_id] ??= SocialApprovalLink::query()
            ->where('user_id', $post->user_id)
            ->whereIn('kind', [SocialApprovalLink::KIND_LABEL, SocialApprovalLink::KIND_ACCOUNT])
            ->whereNull('revoked_at')
            ->get()
            ->filter(fn (SocialApprovalLink $l) => SharePlan::asks($l))
            ->map(fn (SocialApprovalLink $l) => [
                'hours' => min($l->answerHours(), self::MAX_HOURS),
                'accounts' => SharePlan::accountIds($l),
                'since' => $l->askingSince(),
                'approver' => $l->clientLabel?->approver_name ?: ($l->approver_email === null ? null : explode('@', $l->approver_email)[0]),
            ])
            ->values()
            ->all();

        $accounts = $post->targets->pluck('social_account_id')->map(fn ($id) => (int) $id)->all();
        $hours = 0;
        $approver = null;
        $since = null;
        foreach ($cache[$post->user_id] as $plan) {
            if (array_intersect($accounts, $plan['accounts']) !== [] && (
                // Two plans just as strict: whoever could answer last still gets their time.
                $plan['hours'] > $hours || ($plan['hours'] === $hours && ($since === null || ($plan['since'] !== null && $plan['since']->greaterThan($since))))
            )) {
                $hours = $plan['hours'];
                $approver = $plan['approver'];
                $since = $plan['since'];
            }
        }

        return [$hours, $approver, $since];
    }
}
