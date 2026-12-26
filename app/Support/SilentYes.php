<?php

namespace App\Support;

use App\Enums\SocialPostApproval;
use App\Models\SocialApprovalDecision;
use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Notifications\SocialPostDecided;
use Carbon\CarbonImmutable;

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
 * when more than one client approves on the post's accounts.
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
     * An email about these posts went to the approver: keep what it was about.
     *
     * @param  iterable<SocialPost>  $posts
     * @param  callable(SocialPost): CarbonImmutable  $deadline
     */
    public static function tell(SocialApprovalLink $link, iterable $posts, callable $deadline): void
    {
        if (! self::agreed($link)) {
            return;
        }
        foreach ($posts as $post) {
            $fresh = SocialPost::query()->with('targets:id,social_post_id,social_account_id,configuration')->find($post->id);
            if ($fresh !== null) {
                SocialPost::query()->whereKey($fresh->id)->update(['told' => json_encode([
                    'link' => $link->id,
                    'at' => CarbonImmutable::now()->toIso8601String(),
                    'by' => $deadline($post)->toIso8601String(),
                    'version' => self::version($fresh),
                ])]);
            }
        }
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
    public static function covers(SocialPost $post): ?SocialApprovalLink
    {
        $fresh = SocialPost::query()->with('targets:id,social_post_id,social_account_id,configuration')->find($post->id);
        $told = $fresh?->told;
        if ($fresh === null || $told === null || $fresh->scheduled_at === null || ! $fresh->scheduled_at->isFuture()
            || ! in_array($fresh->approval, [SocialPostApproval::Awaiting, SocialPostApproval::Client], true)) {
            return null;
        }
        $label = SharePlan::onlyAskingLabel($fresh);
        $link = $label === null ? null : SharePlan::existing($label);
        if ($link === null || $link->id !== (int) $told['link'] || ! self::agreed($link) || $told['version'] !== self::version($fresh)
            || ! SharePlan::mayAnswer($link, $fresh) || ! PlanScope::decidability($link, $fresh)['decidable']) {
            return null;
        }
        [$at, $by] = [CarbonImmutable::parse($told['at']), CarbonImmutable::parse($told['by'])];

        return $by->isPast()
            && $by->lt($fresh->scheduled_at)
            && $at->lte($by->subHours(ApprovalDeadline::GRACE_HOURS))
            && $at->gte(CarbonImmutable::instance($link->silent_yes_at)) ? $link : null;
    }

    /** The line in each email, in place of "it does not go out". */
    public static function mailLine(SocialApprovalLink $link): string
    {
        $hours = $link->answerHours();

        return 'You agreed that no answer means yes: a post you don’t answer '.$hours.' '.($hours === 1 ? 'hour' : 'hours').' before its time goes out. You can stop this on the plan.';
    }

    /** Approve it. False when somebody answered in the meantime; throws what the relay throws. */
    public static function approve(SocialPost $post, SocialApprovalLink $link, SocialPostRelay $relay): bool
    {
        $who = $link->clientLabel?->approver_name ?: explode('@', (string) $link->approver_email)[0];
        if (! $relay->approve($post, "{$who} (no answer)", [SocialPostApproval::Awaiting, SocialPostApproval::Client], holdBeyondHorizon: true)) {
            return false;
        }
        SocialApprovalDecision::create([
            'social_approval_link_id' => $link->id,
            'social_post_id' => $post->id,
            'decision' => SocialApprovalDecision::APPROVED,
            'approver_email' => $link->approver_email,
            'client_name' => mb_substr($who, 0, 120),
            'source' => self::SOURCE,
            'comment' => 'No answer by the deadline. '.$who.' agreed on '.$link->silent_yes_at?->format('j M Y').' that no answer means yes.',
        ]);
        $link->user->notify(new SocialPostDecided($link, SocialPostDecided::APPROVED, "{$who} (no answer)", 1, $post));

        return true;
    }
}
