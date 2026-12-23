<?php

namespace App\Jobs;

use App\Casts\UtcDateTime;
use App\Enums\SocialPostApproval;
use App\Enums\SocialPostStatus;
use App\Enums\UserStatus;
use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Notifications\SharePlanDeadlineReminder;
use App\Notifications\SharePlanDigest;
use App\Notifications\SharePlanInvite;
use App\Support\ApprovalDeadline;
use App\Support\PlanScope;
use App\Support\SharePlan;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * v1.32 emails to a Share plan's approver (prototype G91), every
 * 5 minutes (Rizal 23 Dec 2026: in minutes, not once a day):
 *
 * - Invite (G92): once, the first time the plan has posts waiting for them
 *   (claimed in reminded_at — Share plans never use the Content Plan
 *   reminder, whose job only reads links with dates).
 * - New posts: posts sent or sent again since the last email (version
 *   history), GROUP_MINUTES after the first of them so posts added together
 *   come in one email; at most MAX_PER_DAY a day, the rest wait for the next.
 * - Deadline reminder: one per post, about a day before its answer
 *   deadline (ApprovalDeadline), not for a post they were asked about within
 *   that day (the email above just told them); off when the owner turned
 *   "Remind the approver" off in Post settings.
 *
 * Nothing goes out for a plan with "Ask for approval" off, without an
 * approver email, or for sample data.
 */
class SendSharePlanMails implements ShouldQueue
{
    use Queueable;

    /** Posts added within this long of each other come in one email. */
    public const GROUP_MINUTES = 15;

    /** A post this close to its time does not wait for the group. */
    public const URGENT_MINUTES = 60;

    /** New-post emails to one approver about one plan, per day. */
    public const MAX_PER_DAY = 6;

    public const REMIND_HOURS = 24;

    private const BATCH = 200;

    public int $tries = 1;

    public function handle(): void
    {
        $now = CarbonImmutable::now();

        SocialApprovalLink::query()
            ->real()
            ->live()
            ->whereIn('kind', [SocialApprovalLink::KIND_LABEL, SocialApprovalLink::KIND_ACCOUNT])
            ->whereNotNull('approver_email')
            ->with('user')
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get()
            ->each(function (SocialApprovalLink $link) use ($now): void {
                try {
                    $this->forLink($link, $now);
                } catch (Throwable $e) {
                    Log::warning('share_plan.mail_failed', ['link' => $link->ulid, 'error' => $e->getMessage()]);
                }
            });
    }

    private function forLink(SocialApprovalLink $link, CarbonImmutable $now): void
    {
        if ($link->user === null || $link->user->status !== UserStatus::Active || ! SharePlan::asks($link)) {
            return;
        }

        $waiting = $this->waiting($link);
        $asked = ApprovalDeadline::askedAt($waiting);
        $hours = $link->answerHours();
        $deadline = fn (SocialPost $p): CarbonImmutable => ApprovalDeadline::for($p, $hours, $asked[$p->id] ?? null);
        // Only posts they can still answer.
        $waiting = $waiting->filter(fn (SocialPost $p) => $deadline($p)->isAfter($now))->values();
        if ($waiting->isEmpty()) {
            return;
        }
        $email = (string) $link->approver_email;
        // Long enough since the first of these posts was sent, or one is about to go out.
        $ready = fn (Collection $posts): bool => $posts->contains(fn (SocialPost $p) => ! isset($asked[$p->id])
            || $asked[$p->id]->lte($now->subMinutes(self::GROUP_MINUTES))
            || CarbonImmutable::instance($p->scheduled_at)->lte($now->addMinutes(self::URGENT_MINUTES)));
        $soonest = fn (Collection $posts): CarbonImmutable => $posts->map($deadline)->sortBy(fn (CarbonImmutable $d) => $d->getTimestamp())->first();

        // 1. Invite, once.
        if ($link->reminded_at === null) {
            if (! $ready($waiting)) {
                return;
            }
            $claimed = SocialApprovalLink::query()->whereKey($link->id)->whereNull('reminded_at')
                ->update(['reminded_at' => $now, 'last_reminded_at' => $now]);
            if ($claimed === 1) {
                Notification::route('mail', $email)->notify(new SharePlanInvite($link, $waiting->count(), $soonest($waiting)));
            }

            return;
        }

        // 2. New posts: sent (again) since the last email.
        $last = $link->last_reminded_at === null ? null : CarbonImmutable::instance($link->last_reminded_at);
        $newIds = DB::table('social_post_versions')
            ->whereIn('social_post_id', $waiting->pluck('id'))
            ->whereIn('kind', ['sent', 'resent'])
            ->when($last !== null, fn ($q) => $q->where('created_at', '>', $last))
            ->distinct()
            ->pluck('social_post_id')
            ->all();
        $new = $waiting->whereIn('id', $newIds);
        if ($new->isNotEmpty() && $ready($new) && self::underDailyCap($link, $now)) {
            $claimed = SocialApprovalLink::query()->whereKey($link->id)
                ->where(fn ($q) => $last === null ? $q->whereNull('last_reminded_at') : $q->where('last_reminded_at', $link->getRawOriginal('last_reminded_at')))
                ->update(['last_reminded_at' => $now]);
            if ($claimed === 1) {
                Cache::increment(self::capKey($link, $now));
                Notification::route('mail', $email)->notify(new SharePlanDigest($link, $new->count()));
            }
        }

        // 3. Deadline reminder, one per post (and deadline).
        if (($link->user->social_settings['remind_approver'] ?? true) === false) {
            return;
        }
        $due = $waiting->filter(function (SocialPost $p) use ($deadline, $asked, $now) {
            $d = $deadline($p);
            if (isset($asked[$p->id]) && $asked[$p->id]->isAfter($d->subHours(self::REMIND_HOURS))) {
                return false;
            }

            return $d->isAfter($now) && $d->lte($now->addHours(self::REMIND_HOURS));
        })->filter(fn (SocialPost $p) => Cache::add('share-plan-remind:'.$p->id.':'.$deadline($p)->getTimestamp(), 1, now()->addDays(9)))->values();

        if ($due->isNotEmpty()) {
            Notification::route('mail', $email)->notify(new SharePlanDeadlineReminder($link, $due->all(), $soonest($due)));
        }
    }

    private static function underDailyCap(SocialApprovalLink $link, CarbonImmutable $now): bool
    {
        Cache::add(self::capKey($link, $now), 0, $now->addDays(2));

        return (int) Cache::get(self::capKey($link, $now)) < self::MAX_PER_DAY;
    }

    private static function capKey(SocialApprovalLink $link, CarbonImmutable $now): string
    {
        return 'share-plan-new:'.$link->id.':'.$now->format('Y-m-d');
    }

    /**
     * Posts on the plan waiting for the approver, soonest first (changes
     * requested are with the owner, not the client).
     *
     * @return Collection<int, SocialPost>
     */
    private function waiting(SocialApprovalLink $link): Collection
    {
        /** @var Collection<int, SocialPost> $posts */
        $posts = PlanScope::posts($link)
            ->where('social_posts.status', SocialPostStatus::Scheduled->value)
            ->whereIn('social_posts.approval', [SocialPostApproval::Awaiting->value, SocialPostApproval::Client->value])
            ->whereNotNull('social_posts.scheduled_at')
            ->where('social_posts.scheduled_at', '>', UtcDateTime::bind(now()))
            ->orderBy('social_posts.scheduled_at')
            ->get(['social_posts.id', 'social_posts.ulid', 'social_posts.caption', 'social_posts.scheduled_at', 'social_posts.created_at']);

        return $posts;
    }
}
