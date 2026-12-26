<?php

namespace App\Http\Controllers\Api\V1;

use App\Casts\UtcDateTime;
use App\Contracts\SocialProvider;
use App\Enums\ActivityAction;
use App\Enums\SocialPostApproval;
use App\Enums\SocialPostStatus;
use App\Enums\SocialPostTargetStatus;
use App\Exceptions\AccountReconnectRequired;
use App\Exceptions\ClientApprovalRequired;
use App\Exceptions\NeedsPublishTime;
use App\Exceptions\PlanFeatureRequired;
use App\Http\Controllers\Controller;
use App\Http\Resources\SocialPostResource;
use App\Jobs\ExpireUnapprovedPosts;
use App\Models\Activity;
use App\Models\File;
use App\Models\SocialPost;
use App\Models\SocialPostComment;
use App\Models\User;
use App\Support\ClientBadges;
use App\Support\Credits;
use App\Support\Insight\InsightCollector;
use App\Support\Insight\PostMetrics;
use App\Support\InstagramExtras;
use App\Support\Media\MediaLinks;
use App\Support\Media\PostMediaVariants;
use App\Support\PlanQuota;
use App\Support\PostDelivery;
use App\Support\PostSpaces;
use App\Support\PostVersions;
use App\Support\ProductEvents;
use App\Support\PublishPreflight;
use App\Support\ScheduleHorizon;
use App\Support\SendConfirmation;
use App\Support\SharePlan;
use App\Support\SocialPostRelay;
use App\Support\SocialProviders;
use App\Support\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

use function Illuminate\Support\defer;

class SocialPostController extends Controller
{
    /**
     * The user's posts — Scheduled and Published tabs are one endpoint with
     * a status filter.
     */
    public function index(Request $request, SocialPostRelay $relay): AnonymousResourceCollection
    {
        $validated = $request->validate([
            // A post status, or "partial" (went out on some channels, failed
            // on others). "failed" includes partial posts (PostDelivery).
            'status' => ['sometimes', 'string', Rule::in(PostDelivery::FILTERS)],
            // Narrowing for API clients (the MCP server): a window on the
            // post's slot — or, with no slot, when it was made — one
            // channel, and a cap. All optional; the app sends none of them.
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'account_id' => ['sometimes', 'string', 'max:26'],
            // v7 header filter: posts on any account carrying one of these clients.
            'client_ids' => ['sometimes', 'array', 'max:50'],
            'client_ids.*' => ['string', 'max:26'],
            // One client (the MCP server's list_posts client_id).
            'client_id' => ['sometimes', 'string', 'max:26'],
            // No `sometimes`: it would skip required_with when limit is absent.
            'limit' => ['required_with:offset', 'integer', 'min:1', 'max:100'],
            // Paging for the MCP list_posts cursor: skip this many (with limit).
            'offset' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);
        if (isset($validated['client_id'])) {
            $validated['client_ids'] = [...($validated['client_ids'] ?? []), $validated['client_id']];
        }

        // A post whose slot passed still reading Scheduled means a result
        // webhook went missing; ask the relay. That is one HTTP call per
        // overdue post, so it runs after the answer is sent (defer) and at
        // most every 2 minutes per user: with a few stuck posts it held the
        // list past the MCP's 20 s timeout (upstream_unavailable, Dec 2026). The scheduled
        // jobs (FailUnconfirmedPublishes, NotifyMissedPosts) reconcile too.
        $user = $request->user();
        if (Cache::add('posts:reconcile:'.$user->getKey(), 1, now()->addMinutes(2))) {
            defer(static function () use ($relay, $user): void {
                try {
                    $relay->reconcile($user);
                } catch (Throwable $e) {
                    Log::warning('posts.reconcile_failed', ['user' => $user->getKey(), 'error' => $e->getMessage()]);
                }
            });
        }

        $from = isset($validated['from']) ? self::instant($validated['from']) : null;
        $to = isset($validated['to']) ? self::instant($validated['to']) : null;

        $base = $request->user()->socialPosts()->getQuery()
            // scheduled_at holds UTC, created_at app-timezone wall time:
            // each is compared in its own zone.
            ->when($from, fn ($q, $from) => $q->where(fn ($w) => $w
                ->where('scheduled_at', '>=', UtcDateTime::bind($from))
                ->orWhere(fn ($u) => $u->whereNull('scheduled_at')->where('created_at', '>=', $from))))
            ->when($to, fn ($q, $to) => $q->where(fn ($w) => $w
                ->where('scheduled_at', '<=', UtcDateTime::bind($to))
                ->orWhere(fn ($u) => $u->whereNull('scheduled_at')->where('created_at', '<=', $to))))
            ->when($validated['account_id'] ?? null, fn ($q, $account) => $q->whereHas(
                'targets.account',
                fn ($a) => $a->where('ulid', $account),
            ))
            ->when($validated['client_ids'] ?? null, fn ($q, $clients) => $q->whereHas(
                'targets.account.clientLabels',
                fn ($l) => $l->whereIn('client_labels.ulid', $clients),
            ));

        $posts = (clone $base)
                // One definition with the badge and meta.counts (PostDelivery):
                // "failed" also holds partly failed posts.
            ->when($validated['status'] ?? null, fn ($q, $status) => PostDelivery::filter($q, $status))
            ->when($validated['limit'] ?? null, fn ($q, $limit) => $q->limit((int) $limit))
                // OFFSET is only valid SQL after a LIMIT.
            ->when(isset($validated['limit']) ? ($validated['offset'] ?? null) : null, fn ($q, $offset) => $q->offset((int) $offset))
                // Threads ride along: the Feed shows every post's conversation
                // at once, so one request beats one per card.
            ->with(['targets.account', 'comments.replies', 'user:id,name'])
            ->latest()
                // A stable order for paging: same-second posts by id.
            ->orderByDesc('id')
            ->get();
        // The small copies of every post's media in one files query.
        PostMediaVariants::prime($request, $posts);
        MediaLinks::prime($posts);
        ClientBadges::prime($posts);
        PostSpaces::prime($posts);

        return SocialPostResource::collection($posts)->additional(['meta' => [
            // How many posts each status filter returns under the same
            // from / to / account_id (not limit): Today and the Posts tabs
            // read these. published and failed both count partial posts.
            'counts' => PostDelivery::counts($base),
            // The composer's "uses N of your Credits" line: Monthly Credits
            // go first, then Top-up (`credits`). posts_* are the legacy
            // allowance, kept for older screens.
            'credits' => Credits::balance($request->user()),
            'per_send' => Credits::perSend(),
            'per_send_by_platform' => Credits::perSendByPlatform(),
            'monthly_balance' => Credits::monthlyBalance($request->user()),
            'monthly_resets_at' => Credits::cycleEnds(Workspace::owner($request->user()))->toIso8601String(),
            'posts_used' => Credits::allowanceUsed($request->user()),
            'posts_limit' => PlanQuota::socialPostsLimit($request->user()),
            'posts_reset_at' => Credits::allowanceSince(Workspace::owner($request->user()))
                ->addMonthNoOverflow()->toIso8601String(),
        ]]);
    }

    /**
     * One post, with its destinations and its review thread — what the
     * list returns per row, for a caller that holds only the id.
     */
    public function show(Request $request, SocialPost $socialPost): SocialPostResource
    {
        Gate::allowIf(fn ($user) => $socialPost->user_id === $user->id);

        return new SocialPostResource($socialPost->load(['targets.account', 'comments.replies', 'user:id,name']));
    }

    /**
     * Post page "Reach so far" (prototype v10.2 `post`, Builder B 21 Nov,
     * lent by A): a published post's numbers, read from the relay per
     * account (30-minute cache) — never stored. Insight is Pro/Max: on Free
     * the numbers are null and meta.insight says why. A destination not out
     * yet, a sample account or a relay without numbers adds nothing; a
     * total is null when no account reported it (unknown, never zero).
     */
    public function metrics(Request $request, SocialPost $socialPost, SocialProviders $providers): JsonResponse
    {
        Gate::allowIf(fn ($user) => $socialPost->user_id === $user->id);

        if (! PlanQuota::hasFeature($request->user(), 'insight')) {
            return response()->json([
                'data' => null,
                'meta' => ['insight' => array_diff_key(PlanFeatureRequired::feature($request->user(), 'insight', 'metrics')->body(), ['errors' => true])],
            ]);
        }

        $rows = [];
        foreach ($socialPost->load('targets.account')->targets as $target) {
            $account = $target->account;
            $postId = $target->retry_provider_post_id ?? $socialPost->provider_post_id;
            if ($target->status !== SocialPostTargetStatus::Published || $account === null || $account->is_demo || $postId === null) {
                continue;
            }
            try {
                $m = PostMetrics::from($providers->for($account)->postMetrics($postId, $account->provider_account_id));
            } catch (Throwable) {
                $m = PostMetrics::from([]);
            }
            $rows[] = [
                'account_id' => $account->ulid,
                'platform' => $account->platform,
                'username' => $account->username,
                'reach' => $m['reach'],
                'views' => $m['views'],
                'engagement' => InsightCollector::engagement($m),
            ];
        }

        $sum = function (string $k) use ($rows): ?int {
            $v = array_filter(array_column($rows, $k), fn ($x) => $x !== null);

            return $v === [] ? null : (int) array_sum($v);
        };

        return response()->json([
            'data' => ['reach' => $sum('reach'), 'views' => $sum('views'), 'engagement' => $sum('engagement'), 'accounts' => $rows],
            'meta' => ['insight' => null],
        ]);
    }

    /**
     * Create (and optionally schedule) a post. The ownership check on
     * account_ids is the tenant boundary: only the user's own Connected
     * accounts resolve to provider ids, and nothing is sent otherwise.
     */
    public function store(Request $request, SocialProvider $provider): JsonResponse
    {
        $validated = $request->validate([
            // Facebook's cap — the largest of the nine; per-platform limits
            // are the composer's concern.
            // QA-03 (prototype G09 Space Upload / Library, decision 19 Dec
            // "drafts without any connected account"): a draft may have no
            // caption and no account yet — a photo on the Space board. Both
            // are needed when it is sent (send() refuses before anything).
            'caption' => ['required_unless:draft,true', 'nullable', 'string', 'max:63206'],
            // v10.2: posted as the first comment on IG / FB / LinkedIn once live.
            'first_comment' => ['sometimes', 'nullable', 'string', 'max:2200'],
            'account_ids' => ['required_unless:draft,true', 'array', 'max:20'],
            'account_ids.*' => ['string'],
            // Per-account caption override: { <account ulid>: "text" }.
            'captions' => ['sometimes', 'array'],
            'captions.*' => ['string', 'max:63206'],
            // Per-account network options: { <account ulid>: {board_id, title, link} }
            // — Pinterest's board (required there), Pin title and link.
            'options' => ['sometimes', 'array'],
            'options.*' => ['array'],
            'options.*.board_id' => ['sometimes', 'string', 'max:64'],
            'options.*.title' => ['sometimes', 'string', 'max:100'],
            'options.*.link' => ['sometimes', 'url:https,http', 'max:2000'],
            // Instagram: people on the picture, co-authors, a place.
            ...InstagramExtras::rules(),
            'media' => ['sometimes', 'array', 'max:10'],
            'media.*.url' => ['required', 'url:https'],
            // A video's cover, handed to the platforms that take one.
            'media.*.thumbnail_url' => ['sometimes', 'nullable', 'url:https'],
            // Alt text per image (Rizal 28 Nov): stored on the media item,
            // sent where the network takes it (OutstandService::body).
            'media.*.alt' => ['sometimes', 'nullable', 'string', 'max:'.self::ALT_MAX],
            // Library files by id (API clients): resolved here to the same
            // signed URLs the composer sends, after any `media`.
            'file_ids' => ['sometimes', 'array', 'max:10'],
            'file_ids.*' => ['string', 'max:26', 'distinct'],
            // Alt text by file id or media url: { "<file id|url>": "text" }.
            'alt_texts' => ['sometimes', 'array', 'max:10'],
            'alt_texts.*' => ['nullable', 'string', 'max:'.self::ALT_MAX],
            'scheduled_at' => ['sometimes', 'nullable', 'date', 'after:now'],
            // Off when absent. `awaiting` waits for the editor's own yes,
            // `client` for a client on an approval link; either holds the
            // post here — nothing reaches the provider until approved.
            'approval' => ['sometimes', 'nullable', Rule::in(['awaiting', 'client'])],
            // A draft is only saved: no provider, no quota. Sending it later
            // goes through the same gate as a new post.
            'draft' => ['sometimes', 'boolean'],
            // Reels and Story are placements on Facebook, Instagram and
            // Threads; other platforms post it as an ordinary post.
            'type' => ['sometimes', Rule::in(['post', 'reels', 'story'])],
            'labels' => ['sometimes', 'nullable', 'array', 'max:10'],
            'labels.*' => ['string', 'max:40'],
        ]);

        $user = $request->user();

        if (isset($validated['file_ids']) && $validated['file_ids'] !== []) {
            $validated['media'] = [...($validated['media'] ?? []), ...$this->libraryMedia($user, $validated['file_ids'])];

            if (count($validated['media']) > 10) {
                throw ValidationException::withMessages(['file_ids' => 'A post takes up to 10 media items.']);
            }
        }
        if (isset($validated['alt_texts'])) {
            $validated['media'] = self::withAlts($validated['media'] ?? [], $validated['alt_texts']);
            unset($validated['alt_texts']);
        }

        $approval = isset($validated['approval']) ? SocialPostApproval::from($validated['approval']) : null;
        $draft = (bool) ($validated['draft'] ?? false);
        // A client who approves first is asked, like in send(): with a time
        // the post waits for them, without one nothing is published.
        $asking = $draft || $approval !== null ? null : SharePlan::askingLabelOn(
            $user->socialAccounts()->whereIn('ulid', $validated['account_ids'] ?? [])->pluck('id')->all(),
        );
        if ($asking !== null) {
            if (! isset($validated['scheduled_at'])) {
                throw ClientApprovalRequired::needsTime($asking);
            }
            $approval = SocialPostApproval::Client;
        }
        if ($approval === SocialPostApproval::Client) {
            PlanQuota::requireClientApprovals($user);
        }
        $validated['caption'] = (string) ($validated['caption'] ?? '');
        $ids = array_values(array_unique($validated['account_ids'] ?? []));
        if ($draft && trim($validated['caption']) === '' && ($validated['media'] ?? []) === []) {
            throw ValidationException::withMessages(['caption' => 'Write a caption or add a photo or video.']);
        }
        $sendsNow = $approval === null && ! $draft;
        $scheduledAt = isset($validated['scheduled_at'])
            ? self::instant($validated['scheduled_at'])
            : null;

        // Plan limits on what joins the queue (a future slot, or held for
        // approval), before anything else is looked at or paid for. A draft
        // is only saved; it is checked when it is sent.
        if (! $draft) {
            self::requireQueueable($user, $scheduledAt, $approval);
        }
        // Pro/Max schedule up to 180 days; past the relay's horizon (Outstand:
        // 30) the post is kept here and sent when its slot is close enough
        // (SendApprovedHeldPosts) — paid then, not now. A held-for-approval
        // post waits anyway; its yes holds it the same way.
        $horizonHold = $sendsNow && ScheduleHorizon::beyond((string) config('services.social.provider'), $scheduledAt);
        if ($horizonHold) {
            $sendsNow = false;
        }

        // Only usable accounts: Connected, under the current relay. One the
        // user owns but left under another relay (or disconnected) gets a
        // named "reconnect" answer; anything else is not theirs.
        $accounts = $user->socialAccounts()->whereIn('ulid', $ids)->get();
        AccountReconnectRequired::unlessUsable($accounts);

        if ($accounts->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'account_ids' => 'One or more accounts are not connected accounts of yours.',
            ]);
        }

        $captions = $validated['captions'] ?? [];
        $options = array_map(
            fn ($o) => InstagramExtras::store(array_intersect_key((array) $o, array_flip(self::OPTIONS)), $validated['media'] ?? null),
            $validated['options'] ?? [],
        );

        // Monthly Credits first, then Top-up, each destination at its price
        // (X more with a link), checked before anything reaches the
        // provider. Held posts and drafts are checked when they are approved
        // or sent — holding one costs nothing.
        // Anything that will go out (now, at its slot, or once approved) is
        // checked against each network's needs before it is paid for. A
        // draft is only saved; it is checked when it is sent.
        if (! $draft) {
            $options = app(SocialPostRelay::class)->withPinterestBoards($accounts, $options);
            PublishPreflight::check($accounts, $validated['caption'], $captions, $validated['media'] ?? null, $options, ($validated['type'] ?? null) === 'story');
        }

        $destinations = $accounts->map(fn ($a) => [$a->platform, $captions[$a->ulid] ?? $validated['caption']])->all();
        if ($sendsNow && ! PlanQuota::canPostSocial($user, $destinations)) {
            $need = Credits::sendPrice($user, $destinations);

            throw ValidationException::withMessages([
                'caption' => "This needs {$need} Credits past this month's and the balance has ".Credits::balance($user)
                    .' — top up, or send to fewer accounts.',
            ]);
        }

        // The client is emailed about posts on their plan's link: there is one from now on.
        $link = $asking === null ? null : SharePlan::linkFor($asking);

        // The post's public ulid doubles as the provider external_id, so a
        // webhook can find the row even before provider_post_id lands.
        $ulid = (string) str()->ulid();

        $type = $validated['type'] ?? 'post';
        $configurations = $accounts
            ->map(fn ($a) => SocialPostRelay::configuration(
                $a->provider_account_id,
                $a->platform->value,
                self::ownConfiguration($a->ulid, $captions, $options),
                $type,
            ))
            ->filter()
            ->values();

        // Never an HTTP call inside a transaction.
        $payload = [
            'caption' => $validated['caption'],
            'social_accounts' => $accounts->pluck('provider_account_id')->all(),
            'external_id' => $ulid,
        ];

        if (isset($validated['media'])) {
            $payload['media'] = $validated['media'];
        }

        if ($scheduledAt !== null) {
            $payload['scheduled_at'] = $scheduledAt->toIso8601String();
        }

        if ($configurations->isNotEmpty()) {
            $payload['account_configurations'] = $configurations->all();
        }

        // Recorded and paid for first, then handed to the provider: a short
        // balance — or a teammate spending the same wallet a moment earlier —
        // refuses here, before anything can go live unpaid. A held post or a
        // draft is only recorded; approving or sending it reaches the provider.
        $post = DB::transaction(function () use ($user, $ulid, $validated, $accounts, $captions, $options, $scheduledAt, $approval, $draft, $type, $sendsNow, $horizonHold) {
            $post = $user->socialPosts()->create([
                'ulid' => $ulid,
                'caption' => $validated['caption'],
                'first_comment' => trim((string) ($validated['first_comment'] ?? '')) ?: null,
                'type' => $type,
                'labels' => $validated['labels'] ?? null,
                'media' => $validated['media'] ?? null,
                'scheduled_at' => $scheduledAt,
                'approval' => $approval,
                'status' => $draft ? SocialPostStatus::Draft : SocialPostStatus::Scheduled,
                'client_platform' => ProductEvents::platform(),
                'raw_payload' => $horizonHold ? SocialPostRelay::HORIZON_HOLD : null,
            ]);

            foreach ($accounts as $account) {
                $post->targets()->create([
                    'social_account_id' => $account->id,
                    'configuration' => self::ownConfiguration($account->ulid, $captions, $options),
                    'status' => SocialPostTargetStatus::Pending,
                ]);
            }

            // A destination that fails or is cancelled hands its publish back.
            if ($sendsNow) {
                Credits::chargeSend($post);
            }

            return $post;
        });

        if ($sendsNow) {
            try {
                $remote = $provider->createPost($payload);
            } catch (Throwable $e) {
                // Nothing went out: give the publishes back and forget the row.
                DB::transaction(function () use ($post) {
                    Credits::returnSend($post, $post->targets()->get(), 'Not sent · the provider refused it');
                    $post->delete();
                });

                throw $e;
            }

            // `processed` means it already went out — anything else is on its way.
            $post->update([
                'provider_post_id' => (string) $remote['id'],
                'status' => ($remote['status'] ?? null) === 'processed'
                    ? SocialPostStatus::Published
                    : SocialPostStatus::Scheduled,
            ]);
        }

        ProductEvents::postCreated($post, match (true) {
            $draft => 'draft',
            $approval !== null => 'approval',
            $scheduledAt !== null => 'scheduled',
            default => 'now',
        });

        return (new SocialPostResource($post->load('targets.account')))
            ->additional($asking === null ? [] : ['client_approval' => SharePlan::approvalInfo($asking, $link)])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Reschedule or re-caption a post that has not gone out. Only a post
     * with a future slot qualifies — an immediate one is already in flight.
     * Destinations and media stay as sent; the provider's PUT is a full
     * replace, so the body is rebuilt from the row.
     */
    public function update(
        Request $request,
        SocialPost $socialPost,
        SocialProviders $providers,
        SocialPostRelay $relay,
    ): SocialPostResource|JsonResponse {
        if (! $request->has('options') || $socialPost->status !== SocialPostStatus::Draft) {
            return $this->change($request, $socialPost, $providers, $relay);
        }

        // Options are written before the rest is checked: a refused edit takes
        // them back. A draft has nothing at the relay, so this stays in the database.
        DB::beginTransaction();
        try {
            $answer = $this->change($request, $socialPost, $providers, $relay);
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }
        $answer instanceof JsonResponse && $answer->getStatusCode() >= 400 ? DB::rollBack() : DB::commit();

        return $answer;
    }

    private function change(
        Request $request,
        SocialPost $socialPost,
        SocialProviders $providers,
        SocialPostRelay $relay,
    ): SocialPostResource|JsonResponse {
        Gate::allowIf(fn ($user) => $socialPost->user_id === $user->id);

        $validated = $request->validate([
            'caption' => ['sometimes', 'nullable', 'string', 'max:63206'],
            'first_comment' => ['sometimes', 'nullable', 'string', 'max:2200'],
            'scheduled_at' => ['sometimes', 'date', 'after:now'],
            // QA-03: a draft's accounts (Space: dropped on an account circle,
            // moved to another, or taken off). Drafts only; [] = none yet.
            'account_ids' => ['sometimes', 'array', 'max:20'],
            'account_ids.*' => ['string', 'distinct'],
            // Replaces the post's media (the composer's list, as on create).
            'media' => ['sometimes', 'array', 'max:10'],
            'media.*.url' => ['required', 'url:https'],
            'media.*.thumbnail_url' => ['sometimes', 'nullable', 'url:https'],
            'media.*.alt' => ['sometimes', 'nullable', 'string', 'max:'.self::ALT_MAX],
            // Library files (ready, this workspace's): appended after `media`,
            // and together they replace the post's media — as on create.
            'file_ids' => ['sometimes', 'array', 'max:10'],
            'file_ids.*' => ['string', 'max:26', 'distinct'],
            // Alt text by file id or media url, on the new media or (alone)
            // on the post's current media; "" or null removes it.
            'alt_texts' => ['sometimes', 'array', 'max:10'],
            'alt_texts.*' => ['nullable', 'string', 'max:'.self::ALT_MAX],
            // Labels are ours alone — never sent to the provider.
            'labels' => ['sometimes', 'nullable', 'array', 'max:10'],
            'labels.*' => ['string', 'max:40'],
            // Per-channel network options on a draft (e.g. the Pinterest
            // board), as on create: { <account ulid>: {board_id, title, link} }.
            'options' => ['sometimes', 'array'],
            'options.*' => ['array'],
            'options.*.board_id' => ['sometimes', 'string', 'max:64'],
            'options.*.title' => ['sometimes', 'string', 'max:100'],
            'options.*.link' => ['sometimes', 'url:https,http', 'max:2000'],
            // Instagram: people on the picture, co-authors, a place.
            ...InstagramExtras::rules(),
        ]);

        if (array_key_exists('file_ids', $validated)) {
            $validated['media'] = [
                ...($validated['media'] ?? []),
                ...($validated['file_ids'] === [] ? [] : $this->libraryMedia($request->user(), $validated['file_ids'])),
            ];
            unset($validated['file_ids']);

            if (count($validated['media']) > 10) {
                throw ValidationException::withMessages(['file_ids' => 'A post takes up to 10 media items.']);
            }
        }

        if (array_key_exists('alt_texts', $validated)) {
            $validated['media'] = self::withAlts(
                array_key_exists('media', $validated) ? $validated['media'] : (array) ($socialPost->media ?? []),
                $validated['alt_texts'],
            );
            unset($validated['alt_texts']);
        }

        // Not approved in time (ExpireUnapprovedPosts): nothing went out, so a
        // new time puts it back in front of the approver, as its email says.
        $expired = $socialPost->status === SocialPostStatus::Failed
            && $socialPost->provider_post_id === null
            && $socialPost->fail_reason === ExpireUnapprovedPosts::REASON
            && $socialPost->held();
        $revive = $expired && isset($validated['scheduled_at']);

        // Through a connected app or API key, only a draft or a post still
        // waiting for approval changes: nothing already at the provider, on
        // its way out, or history. The app keeps its own rules below.
        if (SendConfirmation::viaToken($request)
            && ! ($socialPost->status === SocialPostStatus::Draft
                || ($socialPost->status === SocialPostStatus::Scheduled && $socialPost->held())
                || $revive)) {
            return response()->json([
                'message' => 'Connected apps can only change drafts and posts still waiting for approval. Edit this one in creatif.space.',
                'code' => 'not_editable',
            ], 409);
        }

        // Network options (Pinterest board, …) change only on a draft: they
        // ride with the send. Merged into each named channel's configuration.
        if (array_key_exists('options', $validated)) {
            if ($socialPost->status !== SocialPostStatus::Draft) {
                return response()->json([
                    'message' => 'The Pinterest board, Instagram tags, co-authors and location can only change on a draft. Copy this post to a new draft to change them.',
                    'code' => 'not_editable',
                ], 409);
            }
            $socialPost->loadMissing('targets.account');
            $unknown = array_diff(array_keys($validated['options']), $socialPost->targets->map(fn ($t) => $t->account?->ulid)->filter()->all());
            if ($unknown !== []) {
                throw ValidationException::withMessages(['options' => 'Options name channels that are not on this post.']);
            }
            foreach ($socialPost->targets as $target) {
                $set = InstagramExtras::store(
                    array_intersect_key((array) ($validated['options'][$target->account?->ulid] ?? []), array_flip(self::OPTIONS)),
                    array_key_exists('media', $validated) ? $validated['media'] : $socialPost->media,
                );
                if ($set !== []) {
                    // An Instagram option sent empty takes it off the post.
                    $merged = array_filter(
                        array_merge($target->configuration ?? [], $set),
                        fn ($v, $k) => ! in_array($k, InstagramExtras::KEYS, true) || ($v !== null && $v !== []),
                        ARRAY_FILTER_USE_BOTH,
                    );
                    $target->update(['configuration' => $merged === [] ? null : $merged]);
                }
            }
            unset($validated['options']);
            if ($validated === []) {
                return new SocialPostResource($socialPost->load('targets.account'));
            }
        }

        if (array_key_exists('caption', $validated) && $validated['caption'] === null) {
            if ($socialPost->status !== SocialPostStatus::Draft) {
                throw ValidationException::withMessages(['caption' => 'The caption field is required.']);
            }
            $validated['caption'] = '';
        }

        // QA-03: a draft's accounts change here (never sent, so nothing at
        // the relay). A channel that stays keeps its own caption and options.
        if (array_key_exists('account_ids', $validated)) {
            if ($socialPost->status !== SocialPostStatus::Draft) {
                return response()->json([
                    'message' => 'Accounts can only change on a draft.',
                    'code' => 'not_editable',
                ], 409);
            }
            $ids = array_values(array_unique($validated['account_ids']));
            $accounts = $request->user()->socialAccounts()->whereIn('ulid', $ids)->get();
            if ($accounts->count() !== count($ids)) {
                throw ValidationException::withMessages(['account_ids' => 'One or more accounts are not connected accounts of yours.']);
            }
            AccountReconnectRequired::unlessUsable($accounts);
            DB::transaction(function () use ($socialPost, $accounts): void {
                $keep = $accounts->pluck('id')->all();
                $socialPost->targets()->whereNotIn('social_account_id', $keep)->delete();
                $have = $socialPost->targets()->pluck('social_account_id')->all();
                foreach ($accounts as $account) {
                    if (! in_array($account->id, $have, true)) {
                        $socialPost->targets()->create([
                            'social_account_id' => $account->id,
                            'configuration' => null,
                            'status' => SocialPostTargetStatus::Pending,
                        ]);
                    }
                }
            });
            unset($validated['account_ids']);
            $socialPost->unsetRelation('targets');
            if ($validated === []) {
                return new SocialPostResource($socialPost->load('targets.account'));
            }
        }

        // v10.2: the first comment is ours until the post is out — kept here, never sent with the post.
        if (array_key_exists('first_comment', $validated)) {
            $socialPost->first_comment = trim((string) $validated['first_comment']) ?: null;
            unset($validated['first_comment']);
            if (($validated === [] || array_keys($validated) === ['labels']) && ! self::savedWhileWaiting($socialPost, fn () => $socialPost->save())) {
                return self::justApproved();
            }
        }

        // Labels alone are our own filing: any post, any status, no provider.
        if ($validated === []) {
            return new SocialPostResource($socialPost->load('targets.account'));
        }
        if (array_keys($validated) === ['labels']) {
            $socialPost->update(['labels' => $validated['labels']]);

            return new SocialPostResource($socialPost->load('targets.account'));
        }

        // A held post or a draft is still ours, so it can change even with
        // no slot; a sent one only while its slot is ahead.
        $ours = $socialPost->held() || $socialPost->status === SocialPostStatus::Draft;

        if ($expired && ! $revive) {
            return response()->json([
                'message' => 'This post was not approved in time. Pick a new time to send it for approval again.',
                'code' => 'needs_new_time',
            ], 422);
        }

        if ((! $revive && ! in_array($socialPost->status, [SocialPostStatus::Scheduled, SocialPostStatus::Draft], true))
            || (! $ours && ($socialPost->scheduled_at === null || $socialPost->scheduled_at->isPast()))) {
            return response()->json([
                'message' => 'Only posts still waiting for their slot can be changed.',
            ], 422);
        }

        $caption = $validated['caption'] ?? $socialPost->caption;
        $scheduledAt = isset($validated['scheduled_at'])
            ? self::instant($validated['scheduled_at'])
            : $socialPost->scheduled_at;

        // A queued post moved to a new slot: the slot is inside the plan's
        // window. A draft's time is only a plan — sending checks it.
        if (isset($validated['scheduled_at']) && $socialPost->status !== SocialPostStatus::Draft) {
            PlanQuota::requireScheduleWindow($request->user(), $scheduledAt);
        }
        if ($revive) {
            PlanQuota::requireQueueRoom($request->user());
        }
        // Moved past the relay's horizon: a post already at the relay is
        // taken back from it (its Credits returned) and held here until the
        // slot is close enough; one not sent yet just waits.
        $recall = $socialPost->provider_post_id !== null
            && $socialPost->status === SocialPostStatus::Scheduled
            && ScheduleHorizon::beyond($socialPost->provider, $scheduledAt);

        $media = array_key_exists('media', $validated) ? array_values($validated['media']) : $socialPost->media;
        $edited = $caption !== $socialPost->caption
            || $media !== $socialPost->media
            || ($scheduledAt?->getTimestamp() !== $socialPost->scheduled_at?->getTimestamp());
        $wasRevision = $socialPost->approval === SocialPostApproval::Revision;
        // The provider body is built from the row: it carries the new media.
        $socialPost->media = $media;

        // Provider first: the row only changes once the plan really moved.
        if ($recall) {
            $relay->recall($socialPost, 'Moved more than '.ScheduleHorizon::days($socialPost->provider).' days ahead · charged when it is sent');
            if ($socialPost->approval === null) {
                $socialPost->update(['raw_payload' => SocialPostRelay::HORIZON_HOLD]);
            }
        } elseif ($socialPost->provider_post_id !== null) {
            SocialPostRelay::ensureUsable($socialPost);
            $providers->for($socialPost)->updatePost(
                $socialPost->provider_post_id,
                $relay->payload($socialPost, $caption, $scheduledAt),
            );
        }

        // Back on the approver's page, once: a second request that read the
        // old row changes nothing. The move is on record in the same commit,
        // because the new deadline counts from it; a second miss is told again.
        if ($revive && $scheduledAt !== null) {
            $firstComment = $socialPost->first_comment;
            $back = DB::transaction(function () use ($request, $socialPost, $scheduledAt, $caption, $media, $firstComment): bool {
                $changed = SocialPost::query()->whereKey($socialPost->id)
                    ->where('status', SocialPostStatus::Failed->value)
                    ->where('fail_reason', ExpireUnapprovedPosts::REASON)
                    ->whereNull('provider_post_id')
                    ->update([
                        'status' => SocialPostStatus::Scheduled->value,
                        'fail_reason' => null,
                        'failure_notified_at' => null,
                        'scheduled_at' => UtcDateTime::bind($scheduledAt),
                        // Another time: every yes is asked again.
                        'first_yes' => null,
                        'told' => null,
                    ]);
                if ($changed !== 1) {
                    return false;
                }
                $from = $socialPost->scheduled_at;
                // The edits of this same request land with it: the approver never sees the old words.
                $socialPost->refresh();
                $socialPost->update(['caption' => $caption, 'media' => $media, 'first_comment' => $firstComment]);
                Activity::log(
                    $request->user(),
                    ActivityAction::PostReschedule,
                    'Picked a new time, '.$scheduledAt->format('D j M, H:i').', for a post not approved in time',
                    'social_post',
                    $socialPost->ulid,
                    ['from' => $from?->toIso8601String(), 'to' => $scheduledAt->toIso8601String()],
                );

                return true;
            });
            if (! $back) {
                $socialPost->refresh();

                return new SocialPostResource($socialPost->load('targets.account'));
            }
        }

        $from = $socialPost->scheduled_at;
        if (! self::savedWhileWaiting($socialPost, fn () => $socialPost->update(['caption' => $caption, 'scheduled_at' => $scheduledAt]
            + (array_key_exists('labels', $validated) ? ['labels' => $validated['labels']] : [])))) {
            return self::justApproved();
        }

        // Changes were asked for and the owner made them: the client is
        // asked again, on the same link, and the thread says why.
        if ($wasRevision && ($edited || $revive)) {
            $this->askClientAgain($request->user(), $socialPost);
        } elseif ($revive && $socialPost->approval === SocialPostApproval::Client) {
            // A new version: the next email to the client counts it as new.
            PostVersions::record($socialPost, 'resent', $request->user()->id);
        }

        // The move's record: who moved which post, from when to when. A
        // caption-only edit is not a move and leaves no line.
        if ($scheduledAt !== null && ($from === null || ! $from->equalTo($scheduledAt))) {
            Activity::log(
                $request->user(),
                ActivityAction::PostReschedule,
                'Moved a post to '.$scheduledAt->format('D j M, H:i'),
                'social_post',
                $socialPost->ulid,
                ['from' => $from?->toIso8601String(), 'to' => $scheduledAt->toIso8601String()],
            );
        }

        return new SocialPostResource($socialPost->load('targets.account'));
    }

    /**
     * Save an edit, unless the post was waiting when this request read it and
     * was approved since: they said yes to the other words.
     */
    private static function savedWhileWaiting(SocialPost $post, \Closure $save): bool
    {
        $waiting = [SocialPostApproval::Awaiting, SocialPostApproval::Client, SocialPostApproval::Revision];

        return DB::transaction(function () use ($post, $save, $waiting): bool {
            if (in_array($post->approval, $waiting, true)
                && ! in_array(SocialPost::query()->whereKey($post->id)->lockForUpdate()->first(['id', 'approval'])?->approval, $waiting, true)) {
                return false;
            }
            $save();

            return true;
        });
    }

    private static function justApproved(): JsonResponse
    {
        return response()->json(['message' => 'This post was approved while you were editing, so your changes were not saved. Reload it to see the approved version.', 'code' => 'just_approved'], 409);
    }

    /**
     * A post the client sent back ("revision") was edited: it waits for the
     * client again (`client` — what the approval link decides on), with a
     * line in its thread both sides read and one on the owner's Activity.
     */
    private function askClientAgain(User $user, SocialPost $post): void
    {
        DB::transaction(function () use ($user, $post) {
            $post->update([
                'approval' => SocialPostApproval::Client,
                'approval_by' => null,
                'approval_at' => null,
            ]);
            SocialPostComment::create([
                'social_post_id' => $post->id,
                'user_id' => $user->id,
                'author_name' => $user->name,
                'role' => 'EDITOR',
                'body' => self::EDITED_AFTER_REVISION,
            ]);
        });

        Activity::log($user, ActivityAction::PostRevise, self::EDITED_AFTER_REVISION, 'social_post', $post->ulid);
    }

    /** What `options.{account}` may hold: a Pin's board, title and link; Instagram's people and place. */
    private const OPTIONS = ['board_id', 'title', 'link', ...InstagramExtras::KEYS];

    public const EDITED_AFTER_REVISION = 'Edited after changes requested';

    /**
     * Trade two posts' slots — Grid's drag. One request so it is one act:
     * if the second provider replace fails, the first is put back before
     * answering, and the rows only change once both landed.
     */
    public function swap(Request $request, SocialProviders $providers, SocialPostRelay $relay): JsonResponse
    {
        $validated = $request->validate([
            'a' => ['required', 'string'],
            'b' => ['required', 'string', 'different:a'],
        ]);

        $posts = $request->user()->socialPosts()
            ->whereIn('ulid', [$validated['a'], $validated['b']])
            ->where('status', SocialPostStatus::Scheduled)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '>', UtcDateTime::bind(now()))
            ->get()
            ->keyBy('ulid');

        if ($posts->count() !== 2) {
            return response()->json(['message' => 'Both posts must be yours and still waiting for a future slot.'], 422);
        }

        [$a, $b] = [$posts[$validated['a']], $posts[$validated['b']]];
        foreach ([$a, $b] as $p) {
            if ($p->provider_post_id !== null) {
                SocialPostRelay::ensureUsable($p);
            }
        }
        [$atA, $atB] = [$a->scheduled_at, $b->scheduled_at];

        // A sent post taking a slot past the relay's horizon (a held one's)
        // is taken back from the relay first and held here; if the swap
        // then fails, it is still held at its own slot, which is inside
        // the horizon, so SendApprovedHeldPosts sends it again.
        foreach ([[$a, $atB], [$b, $atA]] as [$p, $to]) {
            if ($p->provider_post_id !== null && ScheduleHorizon::beyond($p->provider, $to)) {
                $relay->recall($p, 'Moved more than '.ScheduleHorizon::days($p->provider).' days ahead · charged when it is sent');
                if ($p->approval === null) {
                    $p->update(['raw_payload' => SocialPostRelay::HORIZON_HOLD]);
                }
            }
        }

        $replace = fn (SocialPost $p, $at) => $p->provider_post_id === null ? null
            : $providers->for($p)->updatePost($p->provider_post_id, $relay->payload($p, null, $at));

        $replace($a, $atB);
        try {
            $replace($b, $atA);
        } catch (Throwable $e) {
            $replace($a, $atA); // put the first back; if this throws too, the error says so
            throw $e;
        }

        DB::transaction(function () use ($a, $b, $atA, $atB) {
            $a->update(['scheduled_at' => $atB]);
            $b->update(['scheduled_at' => $atA]);
        });

        foreach ([[$a, $atA, $atB], [$b, $atB, $atA]] as [$p, $from, $to]) {
            Activity::log($request->user(), ActivityAction::PostReschedule, 'Moved a post to '.$to->format('D j M, H:i'),
                'social_post', $p->ulid, ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'swap' => true]);
        }

        return response()->json(null, 204);
    }

    /**
     * What sending this draft would do, without doing it: each destination
     * and its Credit price, the total, and whether the wallet covers it.
     * API clients show this before asking the user to confirm a send.
     */
    public function sendPreview(Request $request, SocialPost $socialPost): JsonResponse
    {
        Gate::allowIf(fn ($user) => $socialPost->user_id === $user->id);

        $validated = $request->validate([
            // The slot or hold the send would ask for: the plan's limits
            // answer here (402) before the user is asked to confirm.
            'scheduled_at' => ['sometimes', 'nullable', 'date'],
            'approval' => ['sometimes', 'nullable', Rule::in(['awaiting', 'client'])],
        ]);

        $user = $request->user();
        // Through a connected app or API key, a client who approves first is asked (send()).
        $asking = SendConfirmation::viaToken($request) ? SharePlan::askingLabel($socialPost) : null;
        if ($socialPost->status === SocialPostStatus::Draft) {
            if ($asking !== null) {
                PlanQuota::requireClientApprovals($user);
            }
            self::requireQueueable(
                $user,
                isset($validated['scheduled_at']) ? self::instant($validated['scheduled_at']) : null,
                isset($validated['approval']) ? SocialPostApproval::from($validated['approval']) : null,
            );
        }
        $socialPost->load('targets.account');

        $targets = $socialPost->targets->map(function ($target) use ($socialPost) {
            $caption = $target->configuration['caption'] ?? $socialPost->caption;

            return [
                'channel_id' => $target->account->ulid,
                'platform' => $target->account->platform,
                'username' => $target->account->username,
                'usable' => $target->account->isUsable(),
                'credits' => Credits::perSend($target->account->platform, $caption),
                'destination' => [$target->account->platform, $caption],
            ];
        });

        $destinations = $targets->pluck('destination')->all();
        $price = (int) $targets->sum('credits');

        // What a network would refuse, as preflight will say it at send time.
        $problems = PublishPreflight::problems(
            $socialPost->targets->pluck('account'),
            (string) $socialPost->caption,
            $socialPost->targets->filter(fn ($t) => isset($t->configuration['caption']))
                ->mapWithKeys(fn ($t) => [$t->account->ulid => (string) $t->configuration['caption']])->all(),
            $socialPost->media,
            $socialPost->targets->mapWithKeys(fn ($t) => [$t->account->ulid => (array) ($t->configuration ?? [])])->all(),
            $socialPost->type === 'story',
        );
        $past = Credits::sendPrice($user, $destinations);

        return response()->json(['data' => [
            'post_id' => $socialPost->ulid,
            'sendable' => $socialPost->status === SocialPostStatus::Draft,
            'status' => $socialPost->status,
            'scheduled_at' => $socialPost->scheduled_at?->toIso8601String(),
            // Past the relay's horizon the send is held here and goes out
            // (and is charged) once the slot is close enough.
            'held_until_closer' => isset($validated['scheduled_at'])
                && ScheduleHorizon::beyond($socialPost->provider, self::instant($validated['scheduled_at'])),
            'targets' => $targets->map(fn ($t) => array_diff_key($t, ['destination' => true]))->values()->all(),
            // Set when the send will wait for this client instead of going out.
            'client_approval' => $asking === null ? null : SharePlan::approvalInfo($asking),
            // Empty when every network will take it. A Pinterest board that
            // the account's only board would fill is filled at send time.
            'problems' => $problems,
            'credits' => [
                'price' => $price,
                // What the send takes from Top-up once Monthly Credits are used.
                'from_topup' => $past,
                'monthly_balance' => Credits::monthlyBalance($user),
                'topup_balance' => Credits::balance($user),
                'can_afford' => PlanQuota::canPostSocial($user, $destinations),
            ],
            // A send through a connected app or API key must bring this back
            // (10 minutes; bound to these destinations and this price).
            ...($socialPost->status === SocialPostStatus::Draft ? [
                'confirm_token' => SendConfirmation::issue($user, $socialPost),
                'confirm_expires_at' => now()->addMinutes(SendConfirmation::TTL_MINUTES)->toIso8601String(),
            ] : []),
        ]]);
    }

    /**
     * Send a draft: the quota gate runs now, then it goes to the provider —
     * or is held, if it asks for approval.
     */
    public function send(Request $request, SocialPost $socialPost, SocialPostRelay $relay): SocialPostResource|JsonResponse
    {
        Gate::allowIf(fn ($user) => $socialPost->user_id === $user->id);

        $validated = $request->validate([
            'scheduled_at' => ['sometimes', 'nullable', 'date', 'after:now'],
            'approval' => ['sometimes', 'nullable', Rule::in(['awaiting', 'client'])],
            'confirm_token' => ['sometimes', 'nullable', 'string', 'max:1024'],
        ]);

        if ($socialPost->status !== SocialPostStatus::Draft) {
            return response()->json(['message' => 'Only a draft can be sent from here.'], 422);
        }
        // A Space draft (QA-03) may have no account or caption yet.
        if (! $socialPost->targets()->exists()) {
            throw ValidationException::withMessages(['account_ids' => 'Pick at least one account for this post first.']);
        }
        if (trim((string) $socialPost->caption) === '' && ($socialPost->media ?? []) === []) {
            throw ValidationException::withMessages(['caption' => 'Write a caption or add a photo or video first.']);
        }

        // A send with many photos can take a minute at the relay: it runs to
        // the end (sent, or Credits back and still a draft) even if the
        // caller stops waiting — the MCP then answers "still running" (27 Nov).
        ignore_user_abort(true);
        set_time_limit(180);

        // Approval is kept, whoever sends: a draft that needs its client's
        // yes (or whose client asked for changes) can only be held for the
        // client again — never sent, scheduled, or quietly downgraded to
        // the editor's own approval. A connected app cannot drop the
        // editor's own approval step either; the editor in the app can.
        //
        // And a post whose client approves first waits for them, whatever a
        // connected app asks for (Rizal, 24 Dec 2026), and in the app when
        // the send did not ask (Publish now, or a screen opened before the
        // client approved first; Rizal, 25 Dec 2026). A connected app's user
        // still confirms the preview below, which said so.
        $viaToken = SendConfirmation::viaToken($request);
        $unasked = ! isset($validated['approval']);
        $asking = $viaToken || $unasked ? SharePlan::askingLabel($socialPost) : null;
        if ($asking !== null) {
            $validated['approval'] = SocialPostApproval::Client->value;
        }
        $asked = $validated['approval'] ?? null;
        $needsClient = in_array($socialPost->approval, [SocialPostApproval::Client, SocialPostApproval::Revision], true);
        $needsEditor = $socialPost->approval === SocialPostApproval::Awaiting;
        if (($needsClient && $asked !== SocialPostApproval::Client->value)
            || ($needsEditor && $asked === null && $viaToken)) {
            return response()->json([
                'message' => $needsClient
                    ? 'This draft needs its client\'s approval before it can be sent or scheduled. Share it on an approval link.'
                    : 'This draft is waiting for approval. Approve it in creatif.space, or send it for client approval.',
                'code' => 'approval_required',
            ], 409);
        }

        // A connected app or API key sends only what the user saw in the
        // send preview: same destinations, same price, at most 10 minutes
        // ago. Holding the draft for approval sends nothing and needs none.
        if ($unasked && $viaToken) {
            if (empty($validated['confirm_token'])) {
                return response()->json([
                    'message' => 'Sending from a connected app needs the confirm_token from GET /social-posts/{post}/send-preview.',
                    'code' => 'confirm_token_required',
                ], 422);
            }
            if (! SendConfirmation::matches($request->user(), $socialPost, $validated['confirm_token'])) {
                return response()->json([
                    'message' => 'The preview is out of date (channels or Credits changed, or 10 minutes passed). Show the user a new preview and confirm again.',
                    'code' => 'preview_stale',
                ], 409);
            }
        }

        if (($validated['approval'] ?? null) === SocialPostApproval::Client->value) {
            PlanQuota::requireClientApprovals($request->user());
        }
        self::requireQueueable(
            $request->user(),
            isset($validated['scheduled_at']) ? self::instant($validated['scheduled_at']) : null,
            isset($validated['approval']) ? SocialPostApproval::from($validated['approval']) : null,
        );
        // The client approves it for a time; with none they would hit a dead end.
        if ($asking !== null && ! isset($validated['scheduled_at'])) {
            throw ClientApprovalRequired::needsTime($asking);
        }
        if (($validated['approval'] ?? null) === SocialPostApproval::Client->value && ! isset($validated['scheduled_at'])) {
            throw new NeedsPublishTime([$socialPost->ulid], 'scheduled_at');
        }

        // What would stop the post is said now, not after the client's yes.
        if (($validated['approval'] ?? null) === SocialPostApproval::Client->value) {
            SocialPostRelay::ensureUsable($socialPost);
            $relay->preflight($socialPost);
        }
        // The client is emailed about posts on their plan's link: there is one from now on.
        $link = $asking === null ? null : SharePlan::linkFor($asking);

        // The relay charges as it sends, and refuses before the provider if
        // the balance is short; a held draft costs nothing yet.
        $socialPost->update([
            'scheduled_at' => isset($validated['scheduled_at']) ? self::instant($validated['scheduled_at']) : null,
            'approval' => isset($validated['approval']) ? SocialPostApproval::from($validated['approval']) : null,
            // Where it was sent from, for post_published (fired later, by a webhook or job).
            'client_platform' => ProductEvents::platform() ?? $socialPost->client_platform,
            // Held through a connected app: only this client answers it, on any link (SharePlan::mayAnswer).
            'raw_payload' => $asking === null || ! $viaToken ? null : SharePlan::waitsFor($asking),
        ]);

        if ($socialPost->held()) {
            $socialPost->update(['status' => SocialPostStatus::Scheduled]);
        } else {
            // Past the relay's horizon: held here, sent when close enough.
            $relay->sendOrHold($socialPost);
        }

        return (new SocialPostResource($socialPost->fresh()->load('targets.account')))
            ->additional($asking === null ? [] : ['client_approval' => SharePlan::approvalInfo($asking, $link)]);
    }

    /**
     * Plans v2: a post joining the queue — a future slot, or held for
     * approval — fits the plan's scheduling window and queue limit (Free:
     * 7 days, 10 posts). A send-now joins nothing and is not checked here.
     */
    private static function requireQueueable(User $user, ?CarbonInterface $scheduledAt, ?SocialPostApproval $approval): void
    {
        PlanQuota::requireScheduleWindow($user, $scheduledAt);

        if ($scheduledAt !== null || $approval !== null) {
            PlanQuota::requireQueueRoom($user, 1, $scheduledAt !== null ? 'scheduled_at' : 'approval');
        }
    }

    /**
     * Throw a draft away. It was never sent, so there is nothing to cancel.
     */
    public function discard(Request $request, SocialPost $socialPost): JsonResponse
    {
        Gate::allowIf(fn ($user) => $socialPost->user_id === $user->id);

        return SocialPostRelay::whileNotSending($socialPost, function () use ($socialPost): JsonResponse {
            // A draft, or a post held for approval that never reached the
            // provider (sharing a draft on a link holds it as Scheduled): no
            // Credits were taken, and deleting it takes it off its links.
            $heldUnsent = $socialPost->status === SocialPostStatus::Scheduled
                && $socialPost->held()
                && $socialPost->provider_post_id === null;
            if ($socialPost->status !== SocialPostStatus::Draft && ! $heldUnsent) {
                return response()->json(['message' => 'Only a draft can be discarded.'], 422);
            }

            $socialPost->delete();

            return response()->json(null, 204);
        });
    }

    /**
     * Cancel a scheduled post. The Credits taken for destinations that had
     * not gone out come back. A published post is deleted instead (see
     * unpublish); anything else past Scheduled cannot be cancelled.
     */
    public function destroy(
        Request $request,
        SocialPost $socialPost,
        SocialProviders $providers,
    ): JsonResponse {
        Gate::allowIf(fn ($user) => $socialPost->user_id === $user->id);

        // Not in the middle of a send: it would go out anyway.
        return SocialPostRelay::whileNotSending($socialPost, function () use ($socialPost, $providers): JsonResponse {
            // A failed post never went out and its publishes already came back
            // with the failure: nothing to cancel, so it is simply removed.
            if ($socialPost->status === SocialPostStatus::Failed) {
                $socialPost->delete();

                return response()->json(null, 204);
            }

            if ($socialPost->status === SocialPostStatus::Published) {
                return $this->unpublish($socialPost, $providers);
            }

            if ($socialPost->status !== SocialPostStatus::Scheduled) {
                return response()->json([
                    'message' => 'Only scheduled posts can be cancelled.',
                ], 422);
            }

            $sent = $socialPost->provider_post_id !== null;
            if ($sent) {
                $providers->for($socialPost)->deletePost($socialPost->provider_post_id);
            }

            DB::transaction(function () use ($socialPost, $sent) {
                $socialPost->update(['status' => SocialPostStatus::Cancelled]);

                // Only a post that was handed over was charged.
                if ($sent) {
                    Credits::returnSend(
                        $socialPost,
                        $socialPost->targets()->where('status', SocialPostTargetStatus::Pending)->get(),
                        'Cancelled before it went out',
                    );
                }
            });

            return response()->json(null, 204);
        });
    }

    /**
     * Delete a published post: taken down on each network that allows it,
     * and off our list either way. A network that cannot delete through
     * the API (Instagram, Threads, TikTok) keeps it, and the answer says
     * so by name, so the app can tell the person to delete it there.
     * Nothing is refunded: it went out. If the relay cannot be reached,
     * nothing changes and the post stays listed.
     */
    private function unpublish(SocialPost $post, SocialProviders $providers): JsonResponse
    {
        $results = [];
        if ($post->provider_post_id !== null) {
            try {
                $results = $providers->for($post)->deletePublished($post->provider_post_id);
            } catch (Throwable $e) {
                report($e);

                return response()->json([
                    'message' => 'We could not reach the networks to delete it. Nothing changed; try again in a minute.',
                ], 502);
            }
        }

        $targets = $post->targets()
            ->with('account')
            ->where('status', SocialPostTargetStatus::Published)
            ->get()
            ->map(function ($target) use ($results) {
                $account = $target->account;
                $result = $results[$account->provider_account_id] ?? null;
                $removed = $result['removed'] ?? false;
                $network = self::networkName($account->platform->value);
                $note = in_array($account->platform->value, self::CANNOT_DELETE, true)
                    ? "Stays on {$network}: {$network} does not let apps delete posts. Delete it in {$network}."
                    : "Stays on {$network}: we could not delete it there"
                        .(($result['error'] ?? null) ? ' ('.$result['error'].')' : '')
                        .". Delete it in {$network}.";

                return [
                    'account' => [
                        'id' => $account->ulid,
                        'platform' => $account->platform,
                        'username' => $account->username,
                    ],
                    'removed' => $removed,
                    'stays_on' => $removed ? null : $network,
                    'platform_url' => $target->platform_url,
                    'note' => $removed ? null : $note,
                ];
            })
            ->values()
            ->all();

        $post->delete();

        $gone = [];
        $stays = [];
        foreach ($targets as $t) {
            $network = self::networkName($t['account']['platform']->value);
            if ($t['removed']) {
                $gone[$network] = $network;
            } else {
                $stays[$network] = $network;
            }
        }
        $gone = array_values($gone);
        $stays = array_values($stays);

        $message = match (true) {
            $stays === [] => 'Deleted'.($gone === [] ? '.' : ' from '.self::listed($gone).'.'),
            $gone === [] => 'Removed from your list. It stays on '.self::listed($stays).' — delete it there.',
            default => 'Deleted from '.self::listed($gone).'. It stays on '.self::listed($stays).' — delete it there.',
        };

        return response()->json([
            'message' => $message,
            'data' => [
                'id' => $post->ulid,
                'removed_from_list' => true,
                'stays_on' => $stays,
                'targets' => $targets,
            ],
        ]);
    }

    /** Networks whose API cannot delete a published post (Outstand's word). */
    private const CANNOT_DELETE = ['instagram', 'threads', 'tiktok'];

    private static function networkName(string $platform): string
    {
        return match ($platform) {
            'x' => 'X',
            'tiktok' => 'TikTok',
            'linkedin' => 'LinkedIn',
            'youtube' => 'YouTube',
            default => ucfirst($platform),
        };
    }

    /**
     * "Instagram", "Instagram and Threads", "Facebook, X and Bluesky".
     *
     * @param  list<string>  $names
     */
    private static function listed(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names).' and '.$last;
    }

    /**
     * A client's time ("…Z", "+05:00", or none = app time) as the instant it
     * names, in the app timezone — the zone created_at is compared in.
     * scheduled_at's cast stores it as UTC; UtcDateTime::bind() for queries.
     */
    private static function instant(string $value): Carbon
    {
        return Carbon::parse($value)->setTimezone((string) config('app.timezone'));
    }

    /** Alt text cap: X's limit, the largest network that takes one. */
    public const ALT_MAX = 1000;

    /**
     * Sets alt text on media entries by file id or media url. "" / null
     * removes it; a key that names none of the media is refused.
     *
     * @param  array<int, mixed>  $media
     * @param  array<string, string|null>  $alts
     * @return list<array<string, mixed>>
     */
    private static function withAlts(array $media, array $alts): array
    {
        $used = [];
        $media = array_values(array_map(function ($entry) use ($alts, &$used) {
            if (! is_array($entry)) {
                return $entry;
            }
            $url = (string) ($entry['url'] ?? '');
            $ulid = MediaLinks::fileUlid($url);
            foreach ($alts as $key => $text) {
                $key = (string) $key;
                // A file id, or a media url — a fresh signed link to the same
                // library file matches too (get_post hands out new ones).
                $keyUlid = str_contains($key, '/') ? MediaLinks::fileUlid($key) : strtoupper($key);
                if ($key === $url || ($ulid !== null && $keyUlid === $ulid)) {
                    $used[$key] = true;
                    $text = trim((string) $text);
                    if ($text === '') {
                        unset($entry['alt']);
                    } else {
                        $entry['alt'] = $text;
                    }
                }
            }

            return $entry;
        }, $media));

        if (count($used) !== count($alts)) {
            throw ValidationException::withMessages(['alt_texts' => 'alt_texts names a file or url that is not in this post\'s media.']);
        }

        return $media;
    }

    /**
     * Library files as media entries: ready files of this workspace only.
     *
     * @param  list<string>  $ids
     * @return list<array{url: string}>
     */
    private function libraryMedia(User $user, array $ids): array
    {
        $files = File::query()
            ->whereIn('ulid', $ids)
            ->where('user_id', Workspace::owner($user)->id)
            ->where('status', File::STATUS_READY)
            ->get()
            ->keyBy('ulid');

        if ($files->count() !== count($ids)) {
            throw ValidationException::withMessages(['file_ids' => 'One or more files are not ready files in your library.']);
        }

        return array_map(fn (string $id) => ['url' => $files[$id]->url()], $ids);
    }

    /**
     * One account's stored configuration: its caption override and network
     * options, or null when it has neither.
     *
     * @param  array<string, string>  $captions
     * @param  array<string, array<string, mixed>>  $options
     * @return array<string, mixed>|null
     */
    private static function ownConfiguration(string $ulid, array $captions, array $options): ?array
    {
        $config = array_filter(
            (isset($captions[$ulid]) ? ['caption' => $captions[$ulid]] : []) + ($options[$ulid] ?? []),
            fn ($v) => $v !== null && $v !== '' && $v !== [],
        );

        return $config === [] ? null : $config;
    }
}
