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
 * but only when the approver had a fair chance: it was a normal deadline (not
 * short notice), they had agreed at least ApprovalDeadline::GRACE_HOURS before
 * it, and an email about it went out. A post they asked to change never goes
 * out by itself.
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

    /** @return array{offered: bool, agreed: bool, agreed_at: string|null} */
    public static function toArray(SocialApprovalLink $link): array
    {
        $agreed = self::agreed($link);

        return ['offered' => self::offered($link), 'agreed' => $agreed, 'agreed_at' => $agreed ? $link->silent_yes_at?->toIso8601String() : null];
    }

    /**
     * May this post, unanswered at its deadline, go out? Its client's plan
     * when it may, null when it stops as usual.
     */
    public static function covers(SocialPost $post, CarbonImmutable $deadline, ?CarbonImmutable $asked): ?SocialApprovalLink
    {
        if ($post->scheduled_at === null || $deadline->gte($post->scheduled_at) || ! $post->scheduled_at->isFuture()
            || ! in_array($post->approval, [SocialPostApproval::Awaiting, SocialPostApproval::Client], true)) {
            return null;
        }
        $label = SharePlan::askingLabel($post);
        $link = $label === null ? null : SharePlan::existing($label);
        if ($link === null || ! self::agreed($link) || ! SharePlan::mayAnswer($link, $post) || ! PlanScope::decidability($link, $post)['decidable']) {
            return null;
        }
        $told = $link->last_reminded_at === null ? null : CarbonImmutable::instance($link->last_reminded_at);
        $early = CarbonImmutable::instance($link->silent_yes_at)->lte($deadline->subHours(ApprovalDeadline::GRACE_HOURS));

        return $early && $told !== null && ($asked === null || $told->gte($asked)) ? $link : null;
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
