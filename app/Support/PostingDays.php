<?php

namespace App\Support;

use App\Enums\SocialPostApproval;
use App\Enums\SocialPostStatus;
use App\Models\ClientLabel;
use App\Models\SocialPost;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Empty days (Rizal 26 Dec 2026): the owner picks the weekdays a client
 * posts; a coming one without a scheduled or published post is empty. A
 * draft fills nothing: it has no time yet, or nobody sent it.
 */
final class PostingDays
{
    public const DAYS = 14;

    /**
     * Each label's coming days, today first, in the owner's timezone. Labels
     * without posting days, or without an account to post on, are left out.
     *
     * @param  iterable<ClientLabel>  $labels  with accounts loaded, all of one owner
     * @return array<int, list<array{date: string, state: string, post_id: string|null}>> by label id; state: post, waiting, empty or none
     */
    public static function for(User $owner, iterable $labels, int $days = self::DAYS): array
    {
        $labels = collect($labels)->filter(fn (ClientLabel $l) => ($l->posting_days ?? []) !== [] && $l->accounts->isNotEmpty());
        if ($labels->isEmpty()) {
            return [];
        }
        $tz = MorningSummary::timezone($owner);
        $today = CarbonImmutable::now($tz)->startOfDay();
        $accounts = $labels->flatMap(fn (ClientLabel $l) => $l->accounts->pluck('id'))->unique()->values()->all();

        /** @var Collection<int, SocialPost> $posts */
        $posts = $accounts === [] ? collect() : SocialPost::query()->real()
            ->where('user_id', $owner->id)
            ->whereIn('status', [SocialPostStatus::Scheduled, SocialPostStatus::Published])
            // With no slot (Publish now), the day it was made.
            ->tap(fn ($q) => PlanScope::whereWithin($q, $today, $today->addDays($days)))
            ->whereHas('targets', fn ($q) => $q->whereIn('social_account_id', $accounts))
            ->with('targets:id,social_post_id,social_account_id')
            ->orderBy('scheduled_at')
            ->get(['id', 'ulid', 'status', 'approval', 'scheduled_at', 'created_at']);

        $out = [];
        foreach ($labels as $label) {
            $own = $label->accounts->pluck('id');
            $byDay = $posts->filter(fn (SocialPost $p) => $p->targets->pluck('social_account_id')->intersect($own)->isNotEmpty())
                ->groupBy(fn (SocialPost $p) => PlanScope::when($p)?->setTimezone($tz)->format('Y-m-d') ?? '');
            for ($i = 0; $i < $days; $i++) {
                $day = $today->addDays($i);
                $here = $byDay->get($day->format('Y-m-d'));
                $first = $here?->first(self::waits(...)) ?? $here?->first();
                $out[$label->id][] = [
                    'date' => $day->format('Y-m-d'),
                    'state' => match (true) {
                        $first !== null => self::waits($first) ? 'waiting' : 'post',
                        in_array($day->dayOfWeekIso, $label->posting_days ?? [], true) => 'empty',
                        default => 'none',
                    },
                    'post_id' => $first?->ulid,
                ];
            }
        }

        return $out;
    }

    /**
     * What the app sends, as stored: sorted, null when none.
     *
     * @param  array<int, mixed>|null  $days
     * @return list<int>|null
     */
    public static function clean(?array $days): ?array
    {
        $days = array_values(array_unique(array_map(intval(...), $days ?? [])));
        sort($days);

        return $days === [] ? null : $days;
    }

    /** Held for the client or the owner, or sent back with changes: it does not go out yet. */
    private static function waits(SocialPost $post): bool
    {
        return $post->status === SocialPostStatus::Scheduled
            && in_array($post->approval, [SocialPostApproval::Awaiting, SocialPostApproval::Client, SocialPostApproval::Revision], true);
    }
}
