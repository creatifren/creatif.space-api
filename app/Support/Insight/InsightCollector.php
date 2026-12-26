<?php

namespace App\Support\Insight;

use App\Casts\UtcDateTime;
use App\Enums\SocialPostApproval;
use App\Enums\SocialPostTargetStatus;
use App\Jobs\RefreshFollowerCount;
use App\Jobs\WarmInsightCache;
use App\Models\FollowerSnapshot;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\OutstandService;
use App\Support\SocialProviders;
use App\Support\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Everything a report prints, gathered once. Two sources and nothing else:
 *
 *   - the networks' own numbers, read through the relay's feed (posts and
 *     their metrics) and our daily follower snapshots — a number the
 *     network did not send stays null and prints "—" with a footnote;
 *   - our database, for the workflow block (approvals, on-time).
 *
 * Nothing is estimated, interpolated or carried over from another network.
 *
 * The result is plain arrays, so a test can assert on it and a template can
 * print it without reaching back into models.
 */
final class InsightCollector
{
    /**
     * Feed pages read per account at most (25 posts each): 1,000 posts, the
     * same ceiling as the CSV export — enough for four posts a day across a
     * 92-day period and the 92 days before it.
     */
    public const MAX_PAGES = 40;

    /**
     * Accounts whose feed hit MAX_PAGES before reaching back far enough:
     * id => the oldest post time read.
     *
     * @var array<int, CarbonImmutable>
     */
    private array $cutShort = [];

    public const PAGE_SIZE = 25;

    /** Seconds one report may spend on network calls (gateway timeout is 30 s). */
    public static float $budgetSeconds = 14.0;

    private float $deadline = INF;

    /**
     * Accounts not read because the time budget ran out (keyed by id).
     *
     * @var array<int, true>
     */
    private array $skipped = [];

    /** "On time" = published within this many seconds of the slot. */
    public const ON_TIME_SECONDS = 600;

    public const TOP_POSTS = 3;

    /** GET /insight/top-posts (list_top_posts): the top this many by engagement. */
    public const TOP_RANKED = 5;

    public function __construct(private SocialProviders $providers) {}

    /**
     * collect(), through the Insight cache (5 minutes per workspace + period
     * + channels, retired when new numbers land). Every reader uses this.
     *
     * @param  Collection<int, SocialAccount>  $accounts
     * @return array<string, mixed>
     */
    public function collectCached(User $owner, Collection $accounts, InsightPeriod $period): array
    {
        // A report cut short by the time budget is not kept: the next request
        // reads further (the analytics already read are cached by the provider).
        return InsightCache::remember(
            $owner,
            $accounts,
            $period,
            fn () => $this->collect($owner, $accounts, $period),
            fn () => $this->skipped === [],
            // QA-10: partial or expired → read it all again in the queue.
            fn () => WarmInsightCache::dispatch($owner->id, $accounts->pluck('id')->all(), $period->kind, $period->from->toDateString(), $period->to->toDateString()),
        );
    }

    /** Seconds the queued warm-up may spend (no gateway in front of the worker). */
    public const WARM_BUDGET_SECONDS = 110.0;

    /**
     * Read every channel again with the queue's time budget and keep the
     * answer (WarmInsightCache).
     *
     * @param  Collection<int, SocialAccount>  $accounts
     * @return array<string, mixed>
     */
    public function refreshCached(User $owner, Collection $accounts, InsightPeriod $period): array
    {
        $budget = self::$budgetSeconds;
        self::$budgetSeconds = max($budget, self::WARM_BUDGET_SECONDS);
        try {
            return InsightCache::refresh($owner, $accounts, $period, fn () => $this->collect($owner, $accounts, $period), fn () => $this->skipped === []);
        } finally {
            self::$budgetSeconds = $budget;
        }
    }

    /**
     * @param  Collection<int, SocialAccount>  $accounts
     * @return array<string, mixed>
     */
    public function collect(User $owner, Collection $accounts, InsightPeriod $period): array
    {
        $this->cutShort = [];
        $this->skipped = [];
        $previous = $period->previous();
        $channels = [];
        $footnotes = [];
        $feeds = [];

        // One budget for every network call of this report: the gateway cuts
        // a request at 30 s (QA P1 18 Nov, Insight answered 503). Past it,
        // feeds stop paging and per-post numbers come back unknown.
        $this->deadline = microtime(true) + self::$budgetSeconds;
        OutstandService::$metricsDeadline = $this->deadline;
        try {
            foreach ($accounts as $account) {
                // Out of time: the rest are not read this time (their numbers
                // stay unknown); the analytics already read are cached, so the
                // next request gets further.
                $feed = null;
                // QA-10b (25 Nov 2026): a feed read in full is kept per
                // account, so a report that ran out of time gets further on
                // the next request instead of re-reading the same feeds.
                $feedKey = 'insight:feed:'.$account->id.':'.$previous->from->toDateString().':v'.InsightCache::version($owner->id);
                $kept = Cache::get($feedKey);
                $feed = is_array($kept) ? self::thawFeed($kept) : null;
                if ($feed !== null) {
                    // Kept from an earlier read.
                } elseif (microtime(true) < $this->deadline) {
                    $feed = $this->feed($account, $previous->from);
                    if ($feed !== null && ! $this->wasCutShort($account->id)) {
                        Cache::put($feedKey, self::freezeFeed($feed), now()->addMinutes(InsightCache::TTL_MINUTES));
                    }
                } else {
                    $this->skipped[$account->id] = true;
                }
                $feeds[$account->id] = $feed;
                [$channel, $notes] = $this->channel($owner, $account, $feed, $period, $previous);
                $channels[] = $channel;
                array_push($footnotes, ...$notes);
            }
        } finally {
            OutstandService::$metricsDeadline = null;
        }

        $current = $this->totals(array_column($channels, 'current'));
        $before = $this->totals(array_column($channels, 'previous'));

        $posts = array_merge(...array_map(fn (array $c): array => $c['top'], $channels));
        usort($posts, fn (array $a, array $b) => $b['engagement'] <=> $a['engagement']);
        $top = array_slice($posts, 0, self::TOP_POSTS);

        $ranked = array_merge(...array_map(fn (array $c): array => $c['ranked'], $channels));
        usort($ranked, fn (array $a, array $b) => $b['engagement'] <=> $a['engagement']);

        return [
            'period' => [
                'from' => $period->from->toDateString(),
                'to' => $period->to->toDateString(),
                'kind' => $period->kind,
            ],
            'previous' => [
                'from' => $previous->from->toDateString(),
                'to' => $previous->to->toDateString(),
            ],
            'channels' => $channels,
            'totals' => [
                'current' => $current + ['followers_delta' => $this->sumOrNull(array_column(array_column($channels, 'followers'), 'delta'))],
                'previous' => $before + ['followers_delta' => $this->sumOrNull(array_column($channels, 'followers_prev_delta'))],
            ],
            'weekly_reach' => $this->weeklyTotal($channels, count($period->weeks())),
            'weekly' => $this->weeklySeries($channels, count($period->weeks())),
            'top_posts' => $top,
            'top_ranked' => array_slice($ranked, 0, self::TOP_RANKED),
            // Every picture the layouts can show (each channel's top posts):
            // thumb_url => the post's media, first image wins.
            'thumbnail_sources' => array_column(
                array_filter($posts, fn (array $p) => $p['thumb_url'] !== null),
                'thumb_candidates',
                'thumb_url',
            ),
            'workflow' => [
                'current' => $this->workflow($owner, $accounts, $period, $feeds),
                'previous' => $this->workflow($owner, $accounts, $previous, $feeds),
            ],
            'footnotes' => array_values(array_unique($footnotes, SORT_REGULAR)),
        ];
    }

    /**
     * A feed as the cache can keep it: the cache never unserializes objects
     * (config cache.serializable_classes = false), so a Carbon comes back as
     * __PHP_Incomplete_Class — times go in as ISO strings (QA-10, 25 Nov).
     *
     * @param  list<array<string, mixed>>  $feed
     * @return list<array<string, mixed>>
     */
    private static function freezeFeed(array $feed): array
    {
        return array_map(fn (array $p) => ['posted_at' => $p['posted_at']->toIso8601String()] + $p, $feed);
    }

    /**
     * @param  array<int|string, mixed>  $kept
     * @return list<array<string, mixed>>|null  null: an old entry with objects in it (read again)
     */
    private static function thawFeed(array $kept): ?array
    {
        $feed = [];
        foreach ($kept as $p) {
            if (! is_array($p) || ! is_string($p['posted_at'] ?? null)) {
                return null;
            }
            $feed[] = ['posted_at' => CarbonImmutable::parse($p['posted_at'])] + $p;
        }

        return $feed;
    }

    /** Whether feed() stopped before it reached the period's start (out of time or pages). */
    private function wasCutShort(int $accountId): bool
    {
        return isset($this->cutShort[$accountId]);
    }

    /**
     * The account's feed from now back to $since (the previous period's
     * start), newest first. Null when the network would not give it.
     *
     * @return list<array{posted_at: CarbonImmutable, caption: string, url: string|null, media: list<string>, provider_post_id: string, external_post_id: string|null, metrics: array<string, int|null>}>|null
     */
    private function feed(SocialAccount $account, CarbonImmutable $since): ?array
    {
        $items = [];
        $cursor = null;

        try {
            $provider = $this->providers->for($account);

            for ($page = 0; $page < self::MAX_PAGES; $page++) {
                if ($page > 0 && microtime(true) >= $this->deadline) {
                    // Out of time with more to read: say how far back we got.
                    if ($items !== []) {
                        $this->cutShort[$account->id] = min(array_column($items, 'posted_at'));
                    }
                    break;
                }
                $result = $provider->feed($account->provider_account_id, $cursor, self::PAGE_SIZE);
                $oldest = null;

                foreach ($result['data'] as $post) {
                    $at = $this->time($post['posted_at'] ?? null);
                    if ($at === null) {
                        continue; // Cannot be placed in a period.
                    }
                    $oldest = $oldest === null || $at->lessThan($oldest) ? $at : $oldest;
                    $items[] = [
                        'posted_at' => $at,
                        'caption' => (string) ($post['caption'] ?? ''),
                        'url' => isset($post['platform_url']) ? (string) $post['platform_url'] : null,
                        'media' => array_values(array_filter(array_map(
                            fn ($m) => is_array($m) ? ($m['thumbnail_url'] ?? $m['url'] ?? null) : (is_string($m) ? $m : null),
                            (array) ($post['media'] ?? []),
                        ))),
                        'provider_post_id' => (string) ($post['provider_post_id'] ?? ''),
                        'external_post_id' => isset($post['external_post_id']) ? (string) $post['external_post_id'] : null,
                        'metrics' => PostMetrics::from((array) ($post['metrics'] ?? [])),
                    ];
                }

                $cursor = $result['cursor'];
                if ($cursor === null || ($oldest !== null && $oldest->lessThan($since))) {
                    break;
                }
                if ($page === self::MAX_PAGES - 1 && $items !== []) {
                    // Out of pages with more to read: say how far back we got.
                    $this->cutShort[$account->id] = min(array_column($items, 'posted_at'));
                }
            }
        } catch (Throwable $e) {
            Log::warning('insight.feed_failed', ['account' => $account->ulid, 'error' => $e->getMessage()]);

            return null;
        }

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>|null  $feed
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function channel(User $owner, SocialAccount $account, ?array $feed, InsightPeriod $period, InsightPeriod $previous): array
    {
        $network = InsightStrings::network($account->platform->value);
        $notes = [];

        $inPeriod = $feed === null ? null : array_values(array_filter($feed, fn ($p) => $period->contains($p['posted_at'])));
        $ourId = $this->ourPostIds($owner, $inPeriod ?? []);
        $inPrevious = $feed === null ? null : array_values(array_filter($feed, fn ($p) => $previous->contains($p['posted_at'])));

        // A feed cut short at MAX_PAGES: a previous period read only in part
        // is no comparison at all, and a current one read in part says so.
        $reached = $this->cutShort[$account->id] ?? null;
        if ($reached !== null) {
            if ($reached->greaterThan($previous->from)) {
                $inPrevious = null;
            }
            if ($reached->greaterThan($period->from)) {
                $notes[] = ['key' => 'feed_truncated', 'params' => ['network' => $network, 'count' => (string) count($feed ?? [])]];
            }
        }

        $current = $this->metrics($inPeriod);
        $before = $this->metrics($inPrevious);

        if ($feed === null) {
            $notes[] = ['key' => isset($this->skipped[$account->id]) ? 'not_read_in_time' : 'not_available', 'params' => ['network' => $network]];
        } elseif ($current['posts'] > 0) {
            foreach (['reach', 'views', 'likes', 'comments', 'shares', 'saves'] as $metric) {
                if ($current[$metric] === null) {
                    $notes[] = ['key' => 'metric_not_available', 'params' => ['metric' => $metric === 'views' ? 'impressions' : $metric, 'network' => $network]];
                }
            }
        }

        $followers = $this->followers($account, $period);
        $followersBefore = $this->followers($account, $previous);

        if ($followers['delta'] === null) {
            $notes[] = in_array($account->platform, RefreshFollowerCount::SKIPPED, true)
                ? ['key' => 'metric_not_available', 'params' => ['metric' => 'followers', 'network' => $network]]
                : ($followers['since'] !== null
                    ? ['key' => 'followers_no_history', 'params' => ['network' => $network, 'date' => $followers['since']]]
                    : ['key' => 'followers_no_history_none', 'params' => ['network' => $network]]);
        }

        // Held back by the network until the account is bigger (official rule).
        array_push($notes, ...InsightThresholds::notes($account->platform->value, $followers['end'], $network));

        $top = collect($inPeriod ?? [])
            ->map(fn (array $p) => [
                'platform' => $account->platform->value,
                'network' => $network,
                'username' => $account->username,
                'posted_at' => $p['posted_at']->setTimezone(config('app.timezone'))->toIso8601String(),
                'caption' => InsightFormat::caption($p['caption']),
                // As it was posted, to start a new version from.
                'text' => $p['caption'],
                'url' => $p['url'],
                'thumb_url' => $p['media'][0] ?? null,
                // The first item may be a video: up to four to find an image in.
                'thumb_candidates' => array_slice($p['media'], 0, 4),
                'engagement' => self::engagement($p['metrics']),
                'reach' => $p['metrics']['reach'],
                'views' => $p['metrics']['views'],
                'channel_id' => $account->ulid,
                // Ours when it went out through creatif.space; null for one posted elsewhere.
                'post_id' => $ourId($p),
                'likes' => $p['metrics']['likes'],
                'comments' => $p['metrics']['comments'],
                'shares' => $p['metrics']['shares'],
                'saves' => $p['metrics']['saves'],
            ])
            ->filter(fn (array $p) => $p['engagement'] !== null)
            ->sortByDesc('engagement')
            ->take(self::TOP_RANKED)
            ->values()
            ->all();
        $ranked = $top;
        $top = array_slice($ranked, 0, self::TOP_POSTS);

        $weekly = $inPeriod === null || $current['reach'] === null
            ? null
            : array_map(
                fn (array $w) => (int) collect($inPeriod)
                    ->filter(fn ($p) => $p['posted_at']->greaterThanOrEqualTo($w[0]) && $p['posted_at']->lessThanOrEqualTo($w[1]))
                    ->sum(fn ($p) => $p['metrics']['reach'] ?? 0),
                $period->weeks(),
            );

        // Per-week numbers for the Analytics sparklines (P7): posts, engagement
        // and the rate's parts from the feed, followers from our snapshots.
        $series = array_map(function (array $w) use ($inPeriod, $account): array {
            $posts = $inPeriod === null ? null : array_values(array_filter(
                $inPeriod,
                fn ($p) => $p['posted_at']->greaterThanOrEqualTo($w[0]) && $p['posted_at']->lessThanOrEqualTo($w[1]),
            ));
            $m = $this->metrics($posts);

            return [
                'posts' => $m['posts'],
                'engagement' => $m['engagement'],
                'rate_engagement' => $m['rate_engagement'],
                'rate_reach' => $m['rate_reach'],
                'followers' => $this->followersOn($account, $w[1]),
            ];
        }, $period->weeks());

        return [[
            'id' => $account->ulid,
            'platform' => $account->platform->value,
            'network' => $network,
            'username' => $account->username !== null ? '@'.ltrim($account->username, '@') : null,
            'available' => $feed !== null,
            'current' => $current,
            'previous' => $before,
            'followers' => $followers,
            'followers_prev_delta' => $followersBefore['delta'],
            'top' => $top,
            'ranked' => $ranked,
            'best_times' => InsightBestTimes::of($inPeriod),
            'weekly_reach' => $weekly,
            'weekly' => $series,
            'notes' => $notes,
        ], $notes];
    }

    /**
     * @param  list<array<string, mixed>>|null  $posts
     * @return array{posts: int|null, reach: int|null, views: int|null, likes: int|null, comments: int|null, shares: int|null, saves: int|null, engagement: int|null, rate: float|null, rate_engagement: int|null, rate_reach: int|null}
     */
    private function metrics(?array $posts): array
    {
        $out = ['posts' => null, 'reach' => null, 'views' => null, 'likes' => null, 'comments' => null,
            'shares' => null, 'saves' => null, 'engagement' => null, 'rate' => null,
            'rate_engagement' => null, 'rate_reach' => null];

        if ($posts === null) {
            return $out;
        }

        $out['posts'] = count($posts);

        foreach (['reach', 'views', 'likes', 'comments', 'shares', 'saves'] as $metric) {
            $out[$metric] = $this->sumOrNull(array_map(fn ($p) => $p['metrics'][$metric], $posts));
        }

        $out['engagement'] = $this->sumOrNull(array_map(fn ($p) => self::engagement($p['metrics']), $posts));

        // The rate is read only over posts that report both numbers, so a
        // network that hides reach on some posts cannot inflate it.
        $both = array_filter($posts, fn ($p) => $p['metrics']['reach'] !== null && self::engagement($p['metrics']) !== null);
        if ($both !== []) {
            $out['rate_engagement'] = (int) array_sum(array_map(fn ($p) => self::engagement($p['metrics']), $both));
            $out['rate_reach'] = (int) array_sum(array_map(fn ($p) => $p['metrics']['reach'], $both));
            $out['rate'] = $out['rate_reach'] > 0 ? $out['rate_engagement'] / $out['rate_reach'] : null;
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int|float|null>
     */
    private function totals(array $rows): array
    {
        $out = [];
        foreach (['posts', 'reach', 'views', 'likes', 'comments', 'shares', 'saves', 'engagement', 'rate_engagement', 'rate_reach'] as $metric) {
            $out[$metric] = $this->sumOrNull(array_column($rows, $metric));
        }
        $out['rate'] = ($out['rate_reach'] ?? 0) > 0 ? $out['rate_engagement'] / $out['rate_reach'] : null;

        return $out;
    }

    /**
     * Start and end from our daily snapshots: the last reading on or before
     * the period's first day, and the last on or before its last day (but
     * not before the start reading).
     *
     * @return array{start: int|null, end: int|null, delta: int|null, since: string|null}
     */
    private function followers(SocialAccount $account, InsightPeriod $period): array
    {
        $none = ['start' => null, 'end' => null, 'delta' => null, 'since' => null];

        if (in_array($account->platform, RefreshFollowerCount::SKIPPED, true)) {
            return $none;
        }

        $snapshots = FollowerSnapshot::query()->where('social_account_id', $account->id);
        $first = (clone $snapshots)->orderBy('on')->first();

        // whereDate: a date column reads back with a time on some drivers.
        $start = (clone $snapshots)->whereDate('on', '<=', $period->from->toDateString())->orderByDesc('on')->first();
        $end = (clone $snapshots)->whereDate('on', '<=', $period->to->toDateString())->orderByDesc('on')->first();

        $since = $first?->on->toDateString();

        if ($start === null || $end === null || $end->on->lessThanOrEqualTo($start->on)) {
            return ['start' => $start?->followers, 'end' => $end?->followers, 'delta' => null, 'since' => $since];
        }

        return [
            'start' => $start->followers,
            'end' => $end->followers,
            'delta' => $end->followers - $start->followers,
            'since' => $since,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $channels
     * @return list<int>|null
     */
    private function weeklyTotal(array $channels, int $weeks): ?array
    {
        $rows = array_values(array_filter(array_column($channels, 'weekly_reach'), fn ($w) => $w !== null));

        if ($rows === []) {
            return null;
        }

        return array_map(fn (int $i) => (int) array_sum(array_column($rows, $i)), range(0, $weeks - 1));
    }

    /**
     * The followers reading on or before $day, or null without a snapshot
     * (or for a network we do not count).
     */
    private function followersOn(SocialAccount $account, CarbonImmutable $day): ?int
    {
        if (in_array($account->platform, RefreshFollowerCount::SKIPPED, true)) {
            return null;
        }

        $snapshot = FollowerSnapshot::query()
            ->where('social_account_id', $account->id)
            ->whereDate('on', '<=', $day->toDateString())
            ->orderByDesc('on')
            ->first();

        return $snapshot?->followers;
    }

    /**
     * The workspace's numbers per week: sums over the channels; a metric is
     * null for a week when no channel reported it.
     *
     * @param  list<array<string, mixed>>  $channels
     * @return list<array{posts: int|float|null, engagement: int|float|null, rate: float|null, followers: int|float|null}>
     */
    private function weeklySeries(array $channels, int $weeks): array
    {
        $out = [];
        for ($i = 0; $i < $weeks; $i++) {
            $rows = array_map(fn (array $c) => $c['weekly'][$i] ?? [], $channels);
            $re = $this->sumOrNull(array_column($rows, 'rate_engagement'));
            $rr = $this->sumOrNull(array_column($rows, 'rate_reach'));
            $out[] = [
                'posts' => $this->sumOrNull(array_column($rows, 'posts')),
                'engagement' => $this->sumOrNull(array_column($rows, 'engagement')),
                'rate' => $re !== null && ($rr ?? 0) > 0 ? $re / $rr : null,
                'followers' => $this->sumOrNull(array_column($rows, 'followers')),
            ];
        }

        return $out;
    }

    /**
     * Our post id for a feed item, as the Insight CSV names it: the
     * external id the relay echoes back when it is one of the workspace's
     * posts, else the workspace post with that relay post id. Most feeds
     * carry no external id, so without the second match every post made
     * through creatif.space read post_id null (B6). Null for a post made
     * elsewhere. One query per channel, for the items in the period only.
     *
     * @param  list<array{provider_post_id: string, external_post_id: string|null}>  $items
     * @return \Closure(array<string, mixed>): ?string
     */
    private function ourPostIds(User $owner, array $items): \Closure
    {
        $external = array_values(array_filter(array_column($items, 'external_post_id')));
        $provider = array_values(array_filter(array_column($items, 'provider_post_id')));
        if ($external === [] && $provider === []) {
            return fn (array $p): ?string => null;
        }

        $rows = SocialPost::query()
            ->whereIn('user_id', Workspace::memberIds($owner))
            ->where(fn ($q) => $q->whereIn('ulid', $external)->orWhereIn('provider_post_id', $provider))
            ->get(['ulid', 'provider_post_id']);
        $ours = $rows->pluck('ulid')->flip();
        $byProvider = $rows->whereNotNull('provider_post_id')->pluck('ulid', 'provider_post_id');

        return fn (array $p): ?string => isset($p['external_post_id'], $ours[$p['external_post_id']])
            ? $p['external_post_id']
            : $byProvider->get((string) ($p['provider_post_id'] ?? ''));
    }

    /**
     * Approvals and punctuality, from our own records, for posts that went
     * (or were meant to go) to the report's channels.
     *
     * @param  Collection<int, SocialAccount>  $accounts
     * @param  array<int, list<array<string, mixed>>|null>  $feeds
     * @return array{approved: int, avg_approval_seconds: int|null, on_time: int, on_time_known: int, on_time_rate: float|null}
     */
    private function workflow(User $owner, Collection $accounts, InsightPeriod $period, array $feeds): array
    {
        $accountIds = $accounts->pluck('id')->all();
        $posts = SocialPost::query()
            ->whereIn('user_id', Workspace::memberIds($owner))
            ->whereHas('targets', fn ($q) => $q->whereIn('social_account_id', $accountIds));

        $approved = (clone $posts)
            ->where('approval', SocialPostApproval::Approved->value)
            ->whereBetween('approval_at', [$period->from, $period->to])
            ->get(['id', 'created_at', 'approval_at']);

        $requested = $approved->isEmpty() ? collect() : DB::table('social_approval_link_post')
            ->join('social_approval_links', 'social_approval_links.id', '=', 'social_approval_link_post.social_approval_link_id')
            ->whereIn('social_approval_link_post.social_post_id', $approved->pluck('id'))
            ->groupBy('social_approval_link_post.social_post_id')
            ->selectRaw('social_approval_link_post.social_post_id as post_id, min(social_approval_links.created_at) as requested_at')
            ->pluck('requested_at', 'post_id');

        $durations = $approved
            ->map(function (SocialPost $post) use ($requested) {
                $asked = $requested->get($post->id);
                $from = $asked !== null ? CarbonImmutable::parse((string) $asked, config('app.timezone')) : $post->created_at;

                return $from !== null && $post->approval_at !== null
                    ? (int) $from->diffInSeconds($post->approval_at, false)
                    : null;
            })
            ->filter(fn ($s) => $s !== null && $s >= 0);

        // On time: scheduled in the period, published, and the network's
        // own publish time is within ON_TIME_SECONDS of the slot.
        $scheduled = (clone $posts)
            ->whereNotNull('scheduled_at')
            ->whereBetween('scheduled_at', [UtcDateTime::bind($period->from), UtcDateTime::bind($period->to)])
            ->with(['targets' => fn ($q) => $q->whereIn('social_account_id', $accountIds)
                ->where('status', SocialPostTargetStatus::Published->value)])
            ->get();

        $known = 0;
        $onTime = 0;

        foreach ($scheduled as $post) {
            foreach ($post->targets as $target) {
                $item = collect($feeds[$target->social_account_id] ?? [])
                    ->first(fn ($p) => ($p['external_post_id'] !== null && $p['external_post_id'] === $post->ulid)
                        || ($post->provider_post_id !== null && $p['provider_post_id'] === $post->provider_post_id));

                if ($item === null || $post->scheduled_at === null) {
                    continue;
                }

                $known++;
                if (abs($item['posted_at']->getTimestamp() - $post->scheduled_at->getTimestamp()) <= self::ON_TIME_SECONDS) {
                    $onTime++;
                }
            }
        }

        return [
            'approved' => $approved->count(),
            'avg_approval_seconds' => $durations->isEmpty() ? null : (int) round($durations->avg()),
            'on_time' => $onTime,
            'on_time_known' => $known,
            'on_time_rate' => $known > 0 ? $onTime / $known : null,
        ];
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, int|float|null>  $values
     */
    private function sumOrNull(array $values): int|float|null
    {
        $present = array_filter($values, fn ($v) => $v !== null);

        return $present === [] ? null : array_sum($present);
    }

    /**
     * Likes + comments + shares + saves, over the ones the network sent.
     * Null when it sent none of them.
     *
     * @param  array<string, int|null>  $m
     */
    public static function engagement(array $m): ?int
    {
        $parts = array_filter(
            [$m['likes'] ?? null, $m['comments'] ?? null, $m['shares'] ?? null, $m['saves'] ?? null],
            fn ($v) => $v !== null,
        );

        return $parts === [] ? null : (int) array_sum($parts);
    }
}
