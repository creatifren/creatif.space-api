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
 * v1.32 emails to a Share plan's approver (prototype G91), hourly:
 *
 * - Invite (G92): once, the first time the plan has posts waiting for them
 *   (claimed in reminded_at — Share plans never use the Content Plan
 *   reminder, whose job only reads links with dates).
 * - Daily digest: at most one a day (last_reminded_at), only when posts were
 *   sent or sent again since the last email (version history).
 * - Deadline reminder: one per post, about a day before its answer
 *   deadline (answer_hours before its time); off when the owner turned
 *   "Remind the approver" off in Post settings.
 *
 * Nothing goes out for a plan with "Ask for approval" off, without an
 * approver email, or for sample data.
 */
class SendSharePlanMails implements ShouldQueue
{
    use Queueable;

    public const DIGEST_HOURS = 24;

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

        $waiting = $this->waiting($link, $now);
        if ($waiting->isEmpty()) {
            return;
        }
        $email = (string) $link->approver_email;
        $hours = $link->answerHours();
        $deadline = fn (SocialPost $p): CarbonImmutable => CarbonImmutable::instance($p->scheduled_at)->subHours($hours);

        // 1. Invite, once.
        if ($link->reminded_at === null) {
            $claimed = SocialApprovalLink::query()->whereKey($link->id)->whereNull('reminded_at')
                ->update(['reminded_at' => $now, 'last_reminded_at' => $now]);
            if ($claimed === 1) {
                Notification::route('mail', $email)->notify(new SharePlanInvite($link, $waiting->count(), $deadline($waiting->first())));
            }

            return;
        }

        // 2. Daily digest: posts sent (again) since the last email.
        $last = $link->last_reminded_at === null ? null : CarbonImmutable::instance($link->last_reminded_at);
        if ($last === null || $last->lte($now->subHours(self::DIGEST_HOURS))) {
            $new = DB::table('social_post_versions')
                ->whereIn('social_post_id', $waiting->pluck('id'))
                ->whereIn('kind', ['sent', 'resent'])
                ->when($last !== null, fn ($q) => $q->where('created_at', '>', $last))
                ->distinct()
                ->count('social_post_id');
            if ($new > 0) {
                $claimed = SocialApprovalLink::query()->whereKey($link->id)
                    ->where(fn ($q) => $q->whereNull('last_reminded_at')->orWhere('last_reminded_at', '<=', $now->subHours(self::DIGEST_HOURS)))
                    ->update(['last_reminded_at' => $now]);
                if ($claimed === 1) {
                    Notification::route('mail', $email)->notify(new SharePlanDigest($link, $new));
                }
            }
        }

        // 3. Deadline reminder, one per post (and deadline).
        if (($link->user->social_settings['remind_approver'] ?? true) === false) {
            return;
        }
        $due = $waiting->filter(function (SocialPost $p) use ($deadline, $now) {
            $d = $deadline($p);

            return $d->isAfter($now) && $d->lte($now->addHours(self::REMIND_HOURS));
        })->filter(fn (SocialPost $p) => Cache::add('share-plan-remind:'.$p->id.':'.$deadline($p)->getTimestamp(), 1, now()->addDays(9)))->values();

        if ($due->isNotEmpty()) {
            Notification::route('mail', $email)->notify(new SharePlanDeadlineReminder($link, $due->all(), $deadline($due->first())));
        }
    }

    /**
     * Posts on the plan waiting for the approver, soonest first (changes
     * requested are with the owner, not the client).
     *
     * @return Collection<int, SocialPost>
     */
    private function waiting(SocialApprovalLink $link, CarbonImmutable $now): Collection
    {
        /** @var Collection<int, SocialPost> $posts */
        $posts = PlanScope::posts($link)
            ->where('social_posts.status', SocialPostStatus::Scheduled->value)
            ->whereIn('social_posts.approval', [SocialPostApproval::Awaiting->value, SocialPostApproval::Client->value])
            ->whereNotNull('social_posts.scheduled_at')
            ->where('social_posts.scheduled_at', '>', UtcDateTime::bind($now->addHours($link->answerHours())))
            ->orderBy('social_posts.scheduled_at')
            ->get(['social_posts.id', 'social_posts.caption', 'social_posts.scheduled_at']);

        return $posts;
    }
}
