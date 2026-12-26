<?php

namespace App\Support;

use App\Enums\SocialPostApproval;
use App\Enums\SocialPostStatus;
use App\Models\SocialApprovalDecision;
use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Models\SocialPostComment;
use App\Models\User;
use App\Notifications\SocialPostDecided;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "No answer means yes" (Rizal 26 Dec 2026), off until BOTH want it: the
 * owner offers it on a client (client_labels.silent_yes), and that client's
 * approver agrees on their page, signed in. Either can stop it at any time; a
 * new approver, or a second one, ends it.
 *
 * Then a post still unanswered at its deadline is approved instead of failing,
 * but only exactly what the approver was told: every email about a post keeps
 * on it (`told`) which version it was, for which plan, and until when they
 * could answer. An edit, a move, an answer given or taken back, another plan or
 * a new answer time makes that record not match, and the post stops as usual
 * until they are told again. Never at short notice, never with less than
 * ApprovalDeadline::GRACE_HOURS between the email and the deadline, and never
 * when somebody else is asked about the post too, or changes were ever asked for.
 */
final class SilentYes
{
    /** Where the audit says the yes came from. */
    public const SOURCE = 'silent';

    public static function offered(SocialApprovalLink $link): bool
    {
        return $link->kind === SocialApprovalLink::KIND_LABEL
            && $link->approver_email !== null
            && $link->second_approver_email === null
            && (bool) ($link->clientLabel?->getAttributes()['silent_yes'] ?? false)
            && SharePlan::asks($link);
    }

    public static function agreed(SocialApprovalLink $link): bool
    {
        // A link just made in memory has no such columns yet.
        return isset($link->getAttributes()['silent_yes_at']) && $link->silent_yes_by === $link->approver_email && self::offered($link);
    }

    /** @return array{offered: bool, agreed: bool, agreed_at: string|null, answer_hours: int} */
    public static function toArray(SocialApprovalLink $link): array
    {
        $agreed = self::agreed($link);

        return ['offered' => self::offered($link), 'agreed' => $agreed, 'agreed_at' => $agreed ? $link->silent_yes_at?->toIso8601String() : null, 'answer_hours' => $link->answerHours()];
    }

    /**
     * For the people it is about: the approver and the owner, not everyone with the link.
     *
     * @return array{offered: bool, agreed: bool, agreed_at: string|null, answer_hours: int}|null
     */
    public static function for(SocialApprovalLink $link, ?User $viewer): ?array
    {
        return $viewer !== null && ($viewer->id === $link->user_id || $link->isApprover($viewer->email)) ? self::toArray($link) : null;
    }

    /**
     * Before an email about these posts is sent: what it is about, as loaded
     * for it. tell() keeps it once the email is out.
     *
     * @param  iterable<SocialPost>  $posts
     * @param  callable(SocialPost): CarbonImmutable  $deadline
     * @return array<int, array{by: string, version: string}> by post id
     */
    public static function about(SocialApprovalLink $link, iterable $posts, callable $deadline): array
    {
        $about = [];
        if (self::agreed($link)) {
            foreach ($posts as $post) {
                // The list may carry a few columns only: read whole, and never a post that moved since.
                $whole = SocialPost::query()->with('targets:id,social_post_id,social_account_id,configuration')->find($post->id);
                if ($whole !== null && $whole->scheduled_at?->getTimestamp() === $post->scheduled_at?->getTimestamp()) {
                    $about[$post->id] = ['by' => $deadline($post)->toIso8601String(), 'version' => self::version($whole)];
                }
            }
        }

        return $about;
    }

    /**
     * The email went out: kept on each post, unless it changed while the email
     * was on its way (then they were told about something else).
     *
     * @param  array<int, array{by: string, version: string}>  $about
     */
    public static function tell(SocialApprovalLink $link, array $about): void
    {
        foreach ($about as $id => $what) {
            DB::transaction(function () use ($link, $id, $what): void {
                $post = self::locked($id);
                if ($post !== null && self::version($post) === $what['version']) {
                    SocialPost::query()->whereKey($id)->update(['told' => json_encode(['link' => $link->id, 'at' => CarbonImmutable::now()->toIso8601String()] + $what)]);
                }
            });
        }
    }

    /** The post with its row locked: an edit or an answer waits, or is seen. */
    private static function locked(int $id): ?SocialPost
    {
        return SocialPost::query()->lockForUpdate()->with('targets:id,social_post_id,social_account_id,configuration')->find($id);
    }

    /** What the client would see: any change makes it another one. */
    private static function version(SocialPost $post): string
    {
        return sha1((string) json_encode([
            $post->caption, $post->media, $post->type, $post->first_comment, $post->scheduled_at?->getTimestamp(),
            $post->targets->sortBy('social_account_id')->map(fn ($t) => [$t->social_account_id, $t->configuration])->values()->all(),
        ]));
    }

    /** May this unanswered post go out? Its client's plan when it may, null when it stops as usual. */
    private static function covers(SocialPost $post): ?SocialApprovalLink
    {
        $fresh = self::locked($post->id);
        $told = $fresh?->told;
        if ($fresh === null || $told === null || $fresh->status !== SocialPostStatus::Scheduled || $fresh->provider_post_id !== null
            || $fresh->scheduled_at === null || ! $fresh->scheduled_at->isFuture()
            || ! in_array($fresh->approval, [SocialPostApproval::Awaiting, SocialPostApproval::Client], true)) {
            return null;
        }
        $label = SharePlan::onlyAskingLabel($fresh);
        $link = $label === null ? null : SharePlan::existing($label);
        if ($link === null || $link->id !== (int) $told['link'] || ! self::agreed($link) || $told['version'] !== self::version($fresh)
            || ! SharePlan::mayAnswer($link, $fresh) || ! PlanScope::decidability($link, $fresh)['decidable']
            || self::hadChanges($fresh) || self::askedElsewhere($link, $fresh)) {
            return null;
        }
        [$at, $by] = [CarbonImmutable::parse($told['at']), CarbonImmutable::parse($told['by'])];

        return $by->isPast()
            && $by->lt($fresh->scheduled_at)
            && $at->lte($by->subHours(ApprovalDeadline::GRACE_HOURS))
            && $at->gte(CarbonImmutable::instance($link->silent_yes_at)) ? $link : null;
    }

    /** Changes were asked for on it, or somebody commented, ever: that is an answer, and it waits for a yes. */
    private static function hadChanges(SocialPost $post): bool
    {
        return SocialApprovalDecision::query()->where('social_post_id', $post->id)
            ->where('decision', SocialApprovalDecision::CHANGES_REQUESTED)->exists()
            || SocialPostComment::query()->where('social_post_id', $post->id)->where('role', 'COMMENTER')->exists();
    }

    /** Another live link asks somebody else about this post: their answer is waited for. */
    private static function askedElsewhere(SocialApprovalLink $link, SocialPost $post): bool
    {
        return SocialApprovalLink::query()->live()
            ->where('user_id', $link->user_id)->whereKeyNot($link->id)
            ->where(fn ($q) => $q->whereNull('approver_email')->orWhere('approver_email', '!=', $link->approver_email))
            ->get()
            ->contains(fn (SocialApprovalLink $l) => SharePlan::asks($l) && PlanScope::posts($l)->whereKey($post->id)->exists());
    }

    /** In each email, in place of "it does not go out". */
    public static function mailLine(SocialApprovalLink $link): string
    {
        $hours = $link->answerHours();

        return 'You agreed that no answer means yes: a post you don’t answer '.$hours.' '.($hours === 1 ? 'hour' : 'hours').' before its time goes out. '
            .'Two kinds always wait for your yes: a post you asked to change, and one that reaches you less than '.ApprovalDeadline::GRACE_HOURS.' hours before that. You can stop this on the plan.';
    }

    /**
     * Approve this post if silence may count for it. Checked and written in one
     * step with the post's row locked, so nothing can change in between; it is
     * sent by SendApprovedHeldPosts like any other approved post, which tries
     * again and tells the owner the real reason when it cannot go.
     */
    public static function approve(SocialPost $post): bool
    {
        $done = DB::transaction(function () use ($post): ?array {
            $link = self::covers($post);
            if ($link === null) {
                return null;
            }
            $who = $link->clientLabel?->approver_name ?: explode('@', (string) $link->approver_email)[0];
            $fresh = SocialPost::query()->findOrFail($post->id);
            $fresh->update([
                'approval' => SocialPostApproval::Approved,
                'approval_by' => "{$who} (no answer)",
                'approval_at' => now(),
            ]);
            SocialApprovalDecision::create([
                'social_approval_link_id' => $link->id,
                'social_post_id' => $post->id,
                'decision' => SocialApprovalDecision::APPROVED,
                'approver_email' => $link->approver_email,
                'client_name' => mb_substr($who, 0, 120),
                'source' => self::SOURCE,
                'comment' => 'No answer by the deadline. '.$who.' agreed on '.$link->silent_yes_at?->format('j M Y').' that no answer means yes.',
            ]);

            return [$link, $who, $fresh];
        });
        if ($done === null) {
            return false;
        }
        [$link, $who, $fresh] = $done;
        $link->user->notify(new SocialPostDecided($link, SocialPostDecided::APPROVED, "{$who} (no answer)", 1, $fresh));

        return true;
    }
}
