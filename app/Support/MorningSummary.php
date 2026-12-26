<?php

namespace App\Support;

use App\Casts\UtcDateTime;
use App\Enums\SocialPostTargetStatus;
use App\Jobs\SendSharePlanMails;
use App\Models\ClientLabel;
use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * What needs the owner today (Rizal 26 Dec 2026), without AI: posts a client
 * still has to answer, posts that failed this week, and empty posting days in
 * the coming week. The app shows it once a day, the phone at 08:00.
 */
final class MorningSummary
{
    /** Failed posts older than this are no longer news. */
    public const FAILED_DAYS = 7;

    public const EMPTY_DAYS = 7;

    /** The "Morning summary" switch in the app (users.social_settings, default on). */
    public static function enabled(User $user): bool
    {
        return (bool) (($user->social_settings ?? [])['morning_summary'] ?? true);
    }

    /**
     * The person's own days: the zone they set, else the one their app last
     * reported (GET /me/today?tz=), else what the rest of the app assumes.
     */
    public static function timezone(User $user): string
    {
        return self::knownTimezone($user) ?? WeeklyDigest::timezone($user);
    }

    /** null = never set and never seen: 08:00 there is anyone's guess. */
    public static function knownTimezone(User $user): ?string
    {
        // Raw read: a user built in memory (not reloaded) may not carry the column.
        $zone = ($user->getAttributes()['timezone'] ?? null) ?: (($user->social_settings ?? [])['device_timezone'] ?? null);

        return is_string($zone) && $zone !== '' ? $zone : null;
    }

    /** The zone of the phone or browser, kept only while the person set none themselves. */
    public static function seenTimezone(User $user, ?string $zone): void
    {
        if ($zone === null || ($user->getAttributes()['timezone'] ?? null) || (($user->social_settings ?? [])['device_timezone'] ?? null) === $zone) {
            return;
        }
        $user->forceFill(['social_settings' => [...($user->social_settings ?? []), 'device_timezone' => $zone]])->save();
    }

    /**
     * @return array{date: string, total: int, waiting: array{count: int, items: list<array<string, mixed>>}, failed: array{count: int, post: array<string, mixed>|null}, empty: array{count: int, days: list<array{label_id: string, client: string, date: string}>}}
     */
    public static function for(User $owner): array
    {
        $waiting = self::waiting($owner);
        $since = now()->subDays(self::FAILED_DAYS);
        // Partly failed too, and posts sent with Publish now (no slot: when they were made).
        $failed = PostDelivery::filter(SocialPost::query()->real()->where('user_id', $owner->id), PostDelivery::FAILED)
            ->where(fn ($q) => $q->where('scheduled_at', '>', UtcDateTime::bind($since))
                ->orWhere(fn ($n) => $n->whereNull('scheduled_at')->where('created_at', '>', $since)))
            ->with('targets.account:id,platform,username')
            ->get(['id', 'ulid', 'caption', 'scheduled_at', 'created_at'])
            ->sortByDesc(fn (SocialPost $p) => PlanScope::when($p)?->getTimestamp())->values();
        $last = $failed->first();
        $empty = self::emptyDays($owner);
        $count = array_sum(array_column($waiting, 'count'));

        return [
            'date' => CarbonImmutable::now(self::timezone($owner))->format('Y-m-d'),
            // How many of the three need something, as the app and the phone say it.
            'total' => (int) ($count > 0) + (int) ($last !== null) + (int) ($empty !== []),
            'waiting' => ['count' => $count, 'items' => $waiting],
            'failed' => ['count' => $failed->count(), 'post' => $last === null ? null : [
                'id' => $last->ulid,
                'caption' => self::line($last->caption),
                'platform' => ($last->targets->firstWhere('status', SocialPostTargetStatus::Failed) ?? $last->targets->first())?->account?->platform,
            ]],
            'empty' => ['count' => count($empty), 'days' => $empty],
        ];
    }

    /**
     * The next post a plan's client still has to answer, with its deadline;
     * null when nothing waits or it is too late to answer.
     *
     * @return array{count: int, post_id: string, caption: string, scheduled_at: string, answer_by: string}|null
     */
    public static function nextWaiting(SocialApprovalLink $link): ?array
    {
        if (! SharePlan::asks($link) || $link->approver_email === null) {
            return null;
        }
        $posts = SendSharePlanMails::waiting($link);
        $asked = ApprovalDeadline::askedAt($posts);
        $since = $link->askingSince();
        $by = [];
        foreach ($posts as $post) {
            $deadline = ApprovalDeadline::for($post, $link->answerHours(), ApprovalDeadline::later($asked[$post->id] ?? null, $since));
            if ($deadline->isFuture()) {
                $by[] = [$deadline, $post];
            }
        }
        if ($by === []) {
            return null;
        }
        usort($by, fn (array $a, array $b) => $a[0]->getTimestamp() <=> $b[0]->getTimestamp());
        [$deadline, $post] = $by[0];

        return [
            'count' => count($by),
            'post_id' => $post->ulid,
            'caption' => self::line($post->caption),
            'scheduled_at' => $post->scheduled_at->toIso8601String(),
            'answer_by' => $deadline->utc()->toIso8601String(),
        ];
    }

    /** @return list<array<string, mixed>> soonest deadline first */
    private static function waiting(User $owner): array
    {
        $items = [];
        $links = SocialApprovalLink::query()->real()->live()
            ->where('user_id', $owner->id)
            ->where('kind', SocialApprovalLink::KIND_LABEL)
            ->whereNotNull('approver_email')
            ->with(['user.handle', 'clientLabel'])
            ->get();
        foreach ($links as $link) {
            $next = self::nextWaiting($link);
            if ($next !== null) {
                $items[] = [
                    ...$next,
                    'label_id' => $link->clientLabel?->ulid,
                    'client' => $link->clientLabel->name ?? $link->client_name,
                    'approver_name' => $link->clientLabel?->approver_name,
                    'url' => SharePlan::url($link),
                ];
            }
        }
        usort($items, fn (array $a, array $b) => strcmp($a['answer_by'], $b['answer_by']));

        return $items;
    }

    /** @return list<array{label_id: string, client: string, date: string}> */
    private static function emptyDays(User $owner): array
    {
        $labels = $owner->clientLabels()->real()->whereNotNull('posting_days')->with('accounts:id')->orderBy('name')->get();
        $days = PostingDays::for($owner, $labels, self::EMPTY_DAYS);

        return $labels->flatMap(fn (ClientLabel $l) => collect($days[$l->id] ?? [])
            ->where('state', 'empty')
            ->map(fn (array $d) => ['label_id' => $l->ulid, 'client' => $l->name, 'date' => $d['date']]))->values()->all();
    }

    private static function line(?string $caption): string
    {
        return str((string) $caption)->squish()->limit(60)->toString();
    }
}
