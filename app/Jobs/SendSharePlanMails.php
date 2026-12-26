<?php

namespace App\Jobs;

use App\Casts\UtcDateTime;
use App\Enums\SocialPostApproval;
use App\Enums\SocialPostStatus;
use App\Enums\UserStatus;
use App\Models\SocialApprovalDecision;
use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Notifications\SharePlanDeadlineReminder;
use App\Notifications\SharePlanDigest;
use App\Notifications\SharePlanInvite;
use App\Support\ApprovalDeadline;
use App\Support\PlanScope;
use App\Support\SharePlan;
use App\Support\SilentYes;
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
 * - New posts: posts sent, sent again or moved close to their time since the last email (version
 *   history), GROUP_MINUTES after the first of them so posts added together
 *   come in one email; at most MAX_PER_DAY a day, the rest wait for the next
 *   (a post that needs an answer within a day does not wait).
 *   A post they took their own answer back on is not news to them.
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

    /** The reminder for a post they took their own answer back on within that day. */
    public const REMIND_AGAIN_HOURS = 6;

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
        if ($link->user === null || $link->user->status !== UserStatus::Active || ! SharePlan::asks($link)
            || $this->coveredByLabel($link)) {
            return;
        }

        $waiting = self::waiting($link);
        $since = $link->askingSince();
        $asked = ApprovalDeadline::askedAt($waiting);
        $hours = $link->answerHours();
        $deadline = fn (SocialPost $p): CarbonImmutable => ApprovalDeadline::for($p, $hours, ApprovalDeadline::later($asked[$p->id] ?? null, $since));
        // Only posts they can still answer.
        $waiting = $waiting->filter(fn (SocialPost $p) => $deadline($p)->isAfter($now))->values();
        if ($waiting->isEmpty()) {
            return;
        }
        // Two approvers hear the same; the reminder skips who said yes already.
        $emails = array_values(array_filter([$link->approver_email, $link->second_approver_email]));
        $tell = function (callable $mail) use ($emails): void {
            foreach ($emails as $to) {
                $notification = $mail($to);
                if ($notification !== null) {
                    Notification::route('mail', $to)->notify($notification);
                }
            }
        };
        // Long enough since the first of these posts was sent, or one is about to go out.
        $ready = fn (Collection $posts): bool => $posts->contains(fn (SocialPost $p) => ! isset($asked[$p->id])
            || $asked[$p->id]->lte($now->subMinutes(self::GROUP_MINUTES))
            || CarbonImmutable::instance($p->scheduled_at)->lte($now->addMinutes(self::URGENT_MINUTES)));
        $soonest = fn (Collection $posts): CarbonImmutable => $posts->map($deadline)->sortBy(fn (CarbonImmutable $d) => $d->getTimestamp())->first();

        // Waiting again only because they took their own yes (or request) back.
        $own = $this->takenBack($emails, $waiting, $asked);
        $news = $waiting->reject(fn (SocialPost $p) => isset($own[$p->id]))->values();

        // 1. Invite, once. (Nothing new for them: only the reminder below.)
        if ($link->reminded_at === null && $news->isNotEmpty()) {
            if (! $ready($news)) {
                return;
            }
            $claimed = SocialApprovalLink::query()->whereKey($link->id)->whereNull('reminded_at')
                ->update(['reminded_at' => $now, 'last_reminded_at' => $now]);
            if ($claimed === 1) {
                $about = SilentYes::about($link, $waiting, $deadline);
                $tell(fn () => new SharePlanInvite($link, $waiting->count(), $soonest($waiting)));
                SilentYes::tell($link, $about);
            }

            return;
        }

        // 2. New posts: sent (again) since the last email.
        $last = $link->last_reminded_at === null ? null : CarbonImmutable::instance($link->last_reminded_at);
        // Moved, or asked without a version, shortly before its deadline: they have to hear of it too.
        $urgent = fn (SocialPost $p): bool => isset($asked[$p->id]) && ($last === null || $asked[$p->id]->isAfter($last))
            && $asked[$p->id]->isAfter($deadline($p)->subHours(self::REMIND_HOURS));
        $newIds = DB::table('social_post_versions')
            ->whereIn('social_post_id', $waiting->pluck('id'))
            ->whereIn('kind', ['sent', 'resent'])
            ->when($last !== null, fn ($q) => $q->where('created_at', '>', $last))
            ->distinct()
            ->pluck('social_post_id')
            ->all();
        $new = $news->filter(fn (SocialPost $p) => in_array($p->id, $newIds) || $urgent($p));
        if ($new->isNotEmpty() && $ready($new) && ($new->contains($urgent) || self::underDailyCap($link, $now))) {
            $claimed = SocialApprovalLink::query()->whereKey($link->id)
                ->where(fn ($q) => $last === null ? $q->whereNull('last_reminded_at') : $q->where('last_reminded_at', $link->getRawOriginal('last_reminded_at')))
                ->update(['last_reminded_at' => $now]);
            if ($claimed === 1) {
                Cache::increment(self::capKey($link, $now));
                $about = SilentYes::about($link, $new, $deadline);
                $tell(fn () => new SharePlanDigest($link, $new->count()));
                SilentYes::tell($link, $about);
            }
        }

        // 3. Deadline reminder, one per post (and deadline).
        if (($link->user->social_settings['remind_approver'] ?? true) === false) {
            return;
        }
        $invited = $link->reminded_at === null ? null : CarbonImmutable::instance($link->reminded_at);
        $due = $waiting->filter(function (SocialPost $p) use ($deadline, $asked, $invited, $now, $own) {
            $d = $deadline($p);
            // Told within that day already: by the invite, or by the email about new posts.
            $day = $d->subHours(self::REMIND_HOURS);
            // Taken back by themselves within that day: no email then, so one
            // closer to the deadline, unless even that is what they just did.
            if (isset($own[$p->id], $asked[$p->id]) && $asked[$p->id]->isAfter($day)) {
                $late = $d->subHours(self::REMIND_AGAIN_HOURS);

                return $asked[$p->id]->lte($late) && $now->gte($late) && $d->isAfter($now);
            }
            if (($invited !== null && $invited->isAfter($day)) || (isset($asked[$p->id]) && $asked[$p->id]->isAfter($day))) {
                return false;
            }

            return $d->isAfter($now) && $d->lte($now->addHours(self::REMIND_HOURS));
        })->filter(fn (SocialPost $p) => Cache::add(
            // The late one after a take-back is its own reminder: the first may have gone out before they approved.
            'share-plan-remind:'.(isset($own[$p->id], $asked[$p->id]) && $asked[$p->id]->isAfter($deadline($p)->subHours(self::REMIND_HOURS)) ? 'again:' : '').$p->id.':'.$deadline($p)->getTimestamp(), 1, now()->addDays(9)))->values();

        if ($due->isNotEmpty()) {
            $about = SilentYes::about($link, $due, $deadline);
            $tell(function (string $to) use ($link, $due, $soonest): ?SharePlanDeadlineReminder {
                $theirs = $due->reject(fn (SocialPost $p) => ($p->first_yes['email'] ?? null) === $to)->values();

                return $theirs->isEmpty() ? null : new SharePlanDeadlineReminder($link, $theirs->all(), $soonest($theirs));
            });
            SilentYes::tell($link, $about);
        }
    }

    /**
     * Posts waiting since the approver took their own answer back, and not
     * sent again or moved by the owner after that.
     *
     * @param  list<string>  $emails
     * @param  Collection<int, SocialPost>  $waiting
     * @param  array<int, CarbonImmutable>  $asked
     * @return array<int, true> by post id
     */
    private function takenBack(array $emails, Collection $waiting, array $asked): array
    {
        $own = [];
        SocialApprovalDecision::query()->toBase()
            ->whereIn('social_post_id', $waiting->pluck('id'))
            ->where('decision', SocialApprovalDecision::RETRACTED)
            ->whereIn('approver_email', $emails)
            ->groupBy('social_post_id')
            ->selectRaw('social_post_id, max(created_at) as at')
            ->get()
            ->each(function (object $row) use (&$own, $asked): void {
                $at = $asked[(int) $row->social_post_id] ?? null;
                // Taking it back writes the version first, then the decision.
                if ($at === null || CarbonImmutable::parse((string) $row->at)->gte($at)) {
                    $own[(int) $row->social_post_id] = true;
                }
            });

        return $own;
    }

    /**
     * One account's plan next to a label's plan with the same approver: the
     * label's emails already cover its posts.
     */
    private function coveredByLabel(SocialApprovalLink $link): bool
    {
        if ($link->kind !== SocialApprovalLink::KIND_ACCOUNT) {
            return false;
        }
        $accounts = SharePlan::accountIds($link);

        return SocialApprovalLink::query()
            ->real()
            ->live()
            ->where('user_id', $link->user_id)
            ->where('kind', SocialApprovalLink::KIND_LABEL)
            ->where('approver_email', $link->approver_email)
            ->get()
            ->contains(fn (SocialApprovalLink $l) => SharePlan::asks($l) && array_diff($accounts, SharePlan::accountIds($l)) === []);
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
    public static function waiting(SocialApprovalLink $link): Collection
    {
        /** @var Collection<int, SocialPost> $posts */
        $posts = PlanScope::posts($link)
            ->where('social_posts.status', SocialPostStatus::Scheduled->value)
            ->whereIn('social_posts.approval', [SocialPostApproval::Awaiting->value, SocialPostApproval::Client->value])
            ->whereNotNull('social_posts.scheduled_at')
            ->where('social_posts.scheduled_at', '>', UtcDateTime::bind(now()))
            ->orderBy('social_posts.scheduled_at')
            ->get(['social_posts.id', 'social_posts.ulid', 'social_posts.caption', 'social_posts.scheduled_at', 'social_posts.created_at', 'social_posts.raw_payload', 'social_posts.first_yes']);

        // Held for another client on the same post: not theirs to answer.
        return $posts->filter(fn (SocialPost $p) => SharePlan::mayAnswer($link, $p))->values();
    }
}
