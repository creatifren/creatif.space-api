<?php

namespace App\Support;

use App\Enums\ActivityAction;
use App\Models\Activity;
use App\Models\SocialPost;
use App\Models\SocialPostVersion;
use Carbon\CarbonImmutable;

/**
 * When a client's yes comes too late for a post on a Share plan (Rizal
 * 23 Dec 2026, "Approval flow: Proposed").
 *
 * - Normally answer_hours (24) before its time.
 * - Asked at short notice: its time itself. A post sent for approval, or
 *   moved, with less than answer_hours left would otherwise be stopped before
 *   the client had seen it. Short notice includes GRACE_HOURS more, so a post
 *   sent 24 h 5 min ahead does not leave the client five minutes.
 * A post that waited before its plan existed counts from the plan's start
 * (callers pass the later of the two).
 */
final class ApprovalDeadline
{
    /** The client gets at least this long before a deadline that is not the post's own time. */
    public const GRACE_HOURS = 12;

    /**
     * When each post was last sent to the client or moved to another time
     * (its creation when neither is on record), by post id.
     *
     * @param  iterable<SocialPost>  $posts  with id, ulid and created_at
     * @return array<int, CarbonImmutable>
     */
    public static function askedAt(iterable $posts): array
    {
        $asked = [];
        $byUlid = [];
        foreach ($posts as $post) {
            $byUlid[$post->ulid] = $post->id;
            if ($post->created_at !== null) {
                $asked[$post->id] = CarbonImmutable::instance($post->created_at);
            }
        }
        if ($byUlid === []) {
            return [];
        }

        $later = function (int $id, mixed $at) use (&$asked): void {
            if ($at === null) {
                return;
            }
            $at = CarbonImmutable::parse((string) $at);
            if (! isset($asked[$id]) || $at->greaterThan($asked[$id])) {
                $asked[$id] = $at;
            }
        };

        SocialPostVersion::query()->toBase()
            ->whereIn('social_post_id', array_values($byUlid))
            ->whereIn('kind', ['sent', 'resent'])
            ->groupBy('social_post_id')
            ->selectRaw('social_post_id, max(created_at) as at')
            ->get()
            ->each(fn (object $row) => $later((int) $row->social_post_id, $row->at));

        Activity::query()->toBase()
            ->where('action', ActivityAction::PostReschedule->value)
            ->where('subject_type', 'social_post')
            ->whereIn('subject_id', array_keys($byUlid))
            ->groupBy('subject_id')
            ->selectRaw('subject_id, max(created_at) as at')
            ->get()
            ->each(fn (object $row) => $later($byUlid[(string) $row->subject_id], $row->at));

        return $asked;
    }

    /** The later of two moments, either of which may be missing. */
    public static function later(?CarbonImmutable $a, ?CarbonImmutable $b): ?CarbonImmutable
    {
        return $a === null || ($b !== null && $b->greaterThan($a)) ? $b : $a;
    }

    public static function for(SocialPost $post, int $hours, ?CarbonImmutable $asked): CarbonImmutable
    {
        $slot = CarbonImmutable::instance($post->scheduled_at ?? now());
        if ($hours <= 0) {
            return $slot;
        }
        $deadline = $slot->subHours($hours);

        return $asked !== null && $asked->greaterThan($deadline->subHours(self::GRACE_HOURS)) ? $slot : $deadline;
    }
}
