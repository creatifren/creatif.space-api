<?php

namespace App\Support;

use App\Casts\UtcDateTime;
use App\Enums\SocialPlatform;
use App\Enums\SocialPostApproval;
use App\Enums\SocialPostStatus;
use App\Enums\SocialPostTargetStatus;
use App\Exceptions\AccountReconnectRequired;
use App\Exceptions\NotEnoughCredits;
use App\Exceptions\PostNotRetryable;
use App\Exceptions\PublishPreflightFailed;
use App\Exceptions\ScheduleBeyondHorizon;
use App\Models\PublishAttempt;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\SocialPostTarget;
use App\Models\User;
use App\Services\DemoSocialProvider;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A stored post as the provider's create/replace body (SocialProvider's
 * shape; each provider translates). Replaces are full replaces, and a held post is sent only once approved — both rebuild
 * the body from the row, so destinations, media and per-account captions
 * are whatever was saved, never a guess.
 */
class SocialPostRelay
{
    /** Our post type → the placement value in our post body. */
    private const PLACEMENT = ['reels' => 'reels', 'story' => 'stories'];

    /** The platforms that take a placement. */
    private const PLACED = ['facebook', 'instagram', 'threads'];

    public function __construct(private SocialProviders $providers) {}

    /**
     * The body from the row; `$caption`/`$at` override it for an edit that
     * is sent before it is saved.
     *
     * @return array<string, mixed>
     */
    public function payload(SocialPost $post, ?string $caption = null, ?CarbonInterface $at = null): array
    {
        $targets = $post->targets()->with('account')->get();
        $at ??= $post->scheduled_at;

        $payload = [
            'caption' => $caption ?? $post->caption,
            'social_accounts' => $targets->pluck('account.provider_account_id')->all(),
            'external_id' => $post->ulid,
        ];

        // A slot that passed while the post waited goes out now.
        if ($at !== null && $at->isFuture()) {
            $payload['scheduled_at'] = $at->toIso8601String();
        }

        if ($post->media !== null) {
            $payload['media'] = $post->media;
        }

        $configurations = $targets
            ->map(fn ($t) => self::configuration(
                $t->account->provider_account_id,
                $t->account->platform->value,
                $t->configuration,
                $post->type ?? 'post',
            ))
            ->filter()
            ->values();

        if ($configurations->isNotEmpty()) {
            $payload['account_configurations'] = $configurations->all();
        }

        return $payload;
    }

    /**
     * One account's configuration entry, or null when it needs none. Reels
     * and Story are a placement on the platforms that have one; elsewhere
     * the post goes out as an ordinary post.
     *
     * @param  array<string, mixed>|null  $own  the per-account caption override
     * @return array{social_account_id: string, configuration: array<string, mixed>}|null
     */
    public static function configuration(string $providerId, string $platform, ?array $own, string $type): ?array
    {
        $config = $own ?? [];
        $placement = self::PLACEMENT[$type] ?? null;

        if ($placement !== null && in_array($platform, self::PLACED, true)) {
            $config['placement'] = $placement;
        }

        return $config === [] ? null : ['social_account_id' => $providerId, 'configuration' => $config];
    }

    /**
     * Hand a held post to the provider now that it may go.
     *
     * @throws ConnectionException
     * @throws AccountReconnectRequired when a destination is not usable
     * @throws ScheduleBeyondHorizon when the slot is past the relay's horizon
     * @throws PublishPreflightFailed when a network would refuse it
     * @throws NotEnoughCredits when the Credits do not cover it
     * @throws ValidationException when the charge itself is refused
     */
    public function send(SocialPost $post): void
    {
        // The reviewer's seeded demo channel goes through the demo relay,
        // which never reaches a network.
        self::routeDemo($post);

        // A destination left under another relay cannot be sent through
        // this one: named, before anything is charged.
        self::ensureUsable($post);

        // A slot past the relay's horizon would be refused after the charge.
        ScheduleHorizon::require($post->provider, $post->scheduled_at);

        // What a network would refuse is named now, not after the charge.
        $this->preflight($post);

        // Refuse before the provider, not after: a short balance must not
        // leave a post live on the platform that was never paid for.
        $need = Credits::sendPrice($post->user, self::destinations($post));
        if (Credits::balance($post->user) < $need) {
            // What Top-up must cover plus what Monthly does: the full price.
            throw NotEnoughCredits::for($post->user, $need + Credits::monthlyBalance($post->user));
        }

        // Paid before it reaches the provider, under the owner's lock, so a
        // teammate spending the same wallet cannot let it go out unpaid.
        Credits::chargeSend($post);

        try {
            $remote = $this->providers->for($post)->createPost($this->payload($post));
        } catch (Throwable $e) {
            Credits::returnSend($post, $post->targets()->get(), 'Not sent · the provider refused it');

            throw $e;
        }

        $post->update([
            'provider_post_id' => (string) $remote['id'],
            // At the relay now: no longer held for its horizon.
            ...(self::horizonHeld($post) ? ['raw_payload' => null] : []),
            'scheduled_at' => $post->scheduled_at?->isFuture() ? $post->scheduled_at : null,
            'status' => ($remote['status'] ?? null) === 'processed'
                ? SocialPostStatus::Published
                : SocialPostStatus::Scheduled,
        ]);

        // A demo post that is due says so at once: nothing is posted, the
        // Credits come back. A later one is settled by reconcile when due.
        if ($post->provider === DemoSocialProvider::NAME && ($post->scheduled_at === null || ! $post->scheduled_at->isFuture())) {
            self::settleDemo($post->refresh());
        }
    }

    /**
     * A post whose destinations are all the demo channel is the demo
     * relay's; one mixing it with real channels is refused before anything
     * is charged.
     *
     * @throws ValidationException
     */
    private static function routeDemo(SocialPost $post): void
    {
        self::refuseSample($post);
        $accounts = $post->targets()->with('account')->get()->pluck('account')->filter();
        $demo = $accounts->filter(fn ($a) => $a instanceof SocialAccount && $a->is_demo)->count();

        if ($demo === 0) {
            return;
        }
        if ($demo < $accounts->count()) {
            throw ValidationException::withMessages([
                'account_ids' => 'The demo channel can’t be sent together with real channels. Send it on its own.',
            ]);
        }
        if ($post->provider !== DemoSocialProvider::NAME) {
            $post->forceFill(['provider' => DemoSocialProvider::NAME])->save();
        }
    }

    /** Every pending destination of a due demo post: "demo channel, nothing is posted". */
    public static function settleDemo(SocialPost $post): void
    {
        foreach ($post->targets()->with('account')->get() as $target) {
            if ($target->account !== null && $target->status === SocialPostTargetStatus::Pending) {
                self::applyResult($post, $target->account, [
                    'success' => false,
                    'post_id' => (string) $post->provider_post_id,
                    'error' => DemoSocialProvider::DEMO_MARKER,
                ], 'job');
            }
        }
    }

    /**
     * Check a stored post against each network's requirements, filling a
     * Pinterest board in first where the account has exactly one.
     *
     * @throws PublishPreflightFailed
     */
    public function preflight(SocialPost $post): void
    {
        $targets = $post->targets()->with('account')->orderBy('id')->get();
        $accounts = $targets->pluck('account')->filter();

        $options = [];
        $captions = [];
        foreach ($targets as $t) {
            $options[$t->account->ulid] = (array) ($t->configuration ?? []);
            if (isset($t->configuration['caption'])) {
                $captions[$t->account->ulid] = (string) $t->configuration['caption'];
            }
        }

        $resolved = $this->withPinterestBoards($accounts, $options);
        foreach ($targets as $t) {
            $board = $resolved[$t->account->ulid]['board_id'] ?? null;
            if ($board !== null && ($options[$t->account->ulid]['board_id'] ?? null) !== $board) {
                $t->update(['configuration' => [...(array) ($t->configuration ?? []), 'board_id' => $board]]);
            }
        }

        PublishPreflight::check($accounts, (string) $post->caption, $captions, $post->media, $resolved, $post->type === 'story');
    }

    /**
     * A Pinterest account with no board chosen gets its only board, when it
     * has exactly one. With several, the person picks (preflight says so);
     * a relay that cannot list boards leaves it to preflight too.
     *
     * @param  iterable<SocialAccount>  $accounts
     * @param  array<string, array<string, mixed>>  $options  by account ulid
     * @return array<string, array<string, mixed>>
     */
    public function withPinterestBoards(iterable $accounts, array $options): array
    {
        foreach ($accounts as $account) {
            if ($account->platform !== SocialPlatform::Pinterest || ! empty($options[$account->ulid]['board_id'])) {
                continue;
            }

            try {
                $boards = $this->providers->named((string) $account->provider)->pinterestBoards($account->provider_account_id);
            } catch (Throwable) {
                continue;
            }

            if (count($boards) === 1) {
                $options[$account->ulid] = [...($options[$account->ulid] ?? []), 'board_id' => $boards[0]['id']];
            }
        }

        return $options;
    }

    /**
     * Refuse when a destination is not usable (Connected, under the current
     * relay) — the one gate for send, approve and any edit that reaches the
     * provider.
     *
     * @throws AccountReconnectRequired
     */
    /**
     * Sample posts (SampleData) never go out, never spend Credits.
     *
     * @throws ValidationException
     */
    public static function refuseSample(SocialPost $post): void
    {
        if ($post->is_demo) {
            throw ValidationException::withMessages([
                'post' => 'This is sample content: it never goes out. Make your own post, or remove the sample data.',
            ]);
        }
    }

    public static function ensureUsable(SocialPost $post): void
    {
        self::refuseSample($post);
        AccountReconnectRequired::unlessUsable(
            $post->targets()->with('account')->orderBy('id')->get()->pluck('account')->filter(),
        );
    }

    /** Longer than a send can take: its media upload alone may take ten minutes. */
    private const SEND_LOCK = 660;

    /**
     * Change a post's answer only while nobody is sending it: a "no", or a yes
     * taken back, in the middle of a send would be written over, or leave the
     * post out there while we say it waits. The post is read again inside.
     *
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     */
    public static function whileNotSending(SocialPost $post, Closure $do): mixed
    {
        try {
            return Cache::lock("social-post:{$post->id}:approve", 60)->block(10, function () use ($post, $do): mixed {
                $post->refresh();

                return $do();
            });
        } catch (LockTimeoutException) {
            throw new HttpResponseException(response()->json([
                'message' => 'This post is being sent right now. Try again in a minute to see where it stands.', 'code' => 'being_sent',
            ], 409));
        }
    }

    /**
     * Send a held post and record who said yes — the one path for the
     * owner's approve, a client's decision, and both Approve-alls.
     *
     * Locked per post and re-checked inside the lock: two yeses arriving
     * together (a double tap, the client and the owner at once, a batch
     * overlapping a single decision) must not send — and charge — twice.
     * False means someone else decided first; that is not an error.
     *
     * $holdBeyondHorizon: a slot further out than the relay takes (Pro/Max
     * schedule up to 180 days, Outstand takes 30) is recorded as a yes and
     * the post waits, approved, until SendApprovedHeldPosts can send it
     * (heldForLater). Every approve path passes it since 18 Nov 2026.
     *
     * $deferSend (client path only, with $holdBeyondHorizon): record the yes
     * now and leave the send to SendApprovedHeldPosts — a long Approve-all
     * must answer before the web server's timeout cuts it off halfway.
     *
     * @param  list<SocialPostApproval>  $from  the states this caller may approve out of
     * @param  (Closure(SocialPost): bool)|null  $still  asked again inside the lock, on the post as it is then
     *
     * @throws ConnectionException
     * @throws ValidationException when the Credits do not cover it
     * @throws AccountReconnectRequired when a destination is not usable
     */
    public function approve(SocialPost $post, string $by, array $from, bool $holdBeyondHorizon = false, bool $deferSend = false, ?Closure $still = null): bool
    {
        return Cache::lock("social-post:{$post->id}:approve", self::SEND_LOCK)->block(10, function () use ($post, $by, $from, $holdBeyondHorizon, $deferSend, $still): bool {
            // Fresh state, not whatever this caller loaded earlier; `send`
            // reads the owner for the Credits check.
            $post->refresh()->loadMissing('user');

            if ($post->status !== SocialPostStatus::Scheduled || ! in_array($post->approval, $from, true) || ($still !== null && ! $still($post))) {
                return false;
            }

            // Provider first: a failed send leaves the post held, not half-approved.
            $defer = $holdBeyondHorizon && ($deferSend || ScheduleHorizon::beyond($post->provider, $post->scheduled_at));
            if (! $defer) {
                try {
                    $this->send($post);
                } catch (Throwable $e) {
                    if (! $holdBeyondHorizon || $post->scheduled_at === null || ! ScheduleHorizon::isRefusal($e)) {
                        throw $e;
                    }
                }
            }
            $post->update([
                'approval' => SocialPostApproval::Approved,
                'approval_by' => $by,
                'approval_at' => now(),
            ]);

            return true;
        });
    }

    /**
     * Marks an owner's post (approval off) that is held because its slot is
     * past the relay's horizon — kept in raw_payload, which the relay's
     * webhook only fills once the post is at the relay. No column needed.
     */
    public const HORIZON_HOLD = ['hold' => 'horizon'];

    /**
     * Not at the relay yet, waiting only for its slot to come inside the
     * relay's horizon: approved (a client's or the owner's yes on a far
     * slot), or the owner's own post scheduled past it (HORIZON_HOLD).
     * SendApprovedHeldPosts sends it once the slot is close enough.
     */
    public static function heldForLater(SocialPost $post): bool
    {
        return $post->status === SocialPostStatus::Scheduled
            && $post->provider_post_id === null
            && $post->scheduled_at !== null
            && ($post->approval === SocialPostApproval::Approved
                || ($post->approval === null && self::horizonHeld($post)));
    }

    public static function horizonHeld(SocialPost $post): bool
    {
        return ($post->raw_payload['hold'] ?? null) === self::HORIZON_HOLD['hold'];
    }

    /**
     * The owner's send on a slot: to the relay now, or — slot past the
     * relay's horizon (Pro/Max schedule up to 180 days, Outstand takes 30)
     * — kept here, Scheduled, and sent by SendApprovedHeldPosts once the
     * slot is close enough. A held post is checked now (usable channels,
     * what a network would refuse) and paid for when it is sent.
     * True when it was held.
     *
     * @throws ConnectionException
     * @throws AccountReconnectRequired when a destination is not usable
     * @throws PublishPreflightFailed when a network would refuse it
     * @throws NotEnoughCredits when the Credits do not cover a send now
     * @throws ValidationException when the charge itself is refused
     */
    public function sendOrHold(SocialPost $post): bool
    {
        // The demo channel's relay has no horizon: route it first.
        self::routeDemo($post);
        if (! ScheduleHorizon::beyond($post->provider, $post->scheduled_at)) {
            $this->send($post);

            return false;
        }

        self::ensureUsable($post);
        $this->preflight($post);
        $post->update([
            'status' => SocialPostStatus::Scheduled,
            'raw_payload' => $post->approval === null ? self::HORIZON_HOLD : $post->raw_payload,
        ]);

        return true;
    }

    /**
     * Credits a set of posts needs to go out — checked once, up front, by
     * an Approve-all, so a short balance refuses the batch before a single
     * post reaches the provider. What the Monthly Credits still cover comes from them.
     *
     * @param  iterable<SocialPost>  $posts
     */
    public static function need(User $owner, iterable $posts): int
    {
        $destinations = [];
        foreach ($posts as $post) {
            array_push($destinations, ...self::destinations($post));
        }

        return Credits::sendPrice($owner, $destinations);
    }

    /**
     * Each destination as [platform, caption] — what Credits prices: X
     * costs more when its caption has a link.
     *
     * @return list<array{0: SocialPlatform, 1: string|null}>
     */
    private static function destinations(SocialPost $post): array
    {
        return $post->targets()->with('account')->orderBy('id')->get()
            ->map(fn ($t) => [$t->account->platform, $t->configuration['caption'] ?? $post->caption])
            ->values()
            ->all();
    }

    /**
     * Pull a sent-but-not-out post back so it is held again — approval
     * taken back, or its only account disconnected. The destinations that
     * had not gone out are paid back.
     *
     * @throws ConnectionException
     */
    public function recall(SocialPost $post, string $why): void
    {
        if ($post->provider_post_id === null) {
            return;
        }

        $this->providers->for($post)->deletePost($post->provider_post_id);
        Credits::returnSend(
            $post,
            $post->targets()->where('status', SocialPostTargetStatus::Pending)->get(),
            $why,
        );
        $post->update(['provider_post_id' => null]);
    }

    /**
     * One destination's outcome, from the webhook or from `reconcile`.
     * Redeliveries overwrite the same values — idempotent by construction.
     * The analytics event goes out only on a change of state, read under a
     * row lock, so a redelivered result (or reconcile racing the webhook)
     * is not a second publish.
     *
     * The status is always brought up to date, but the analytics event is
     * held back for a post of a relay that is no longer current (the Post
     * for Me backlog after the Outstand switch, settled by reconcile) and
     * for a result stamped more than a day before the target was sent.
     *
     * @param  array<string, mixed>  $data  a post result in SocialProvider's shape
     * @param  'webhook'|'reconcile'|'job'  $source
     */
    public static function applyResult(SocialPost $post, SocialAccount $account, array $data, string $source = 'job'): void
    {
        $target = $post->targets()->where('social_account_id', $account->id)->first();

        if ($target === null) {
            return;
        }

        DB::transaction(function () use ($post, $account, $target, $data, $source): void {
            $target = SocialPostTarget::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();

            // Once a destination was retried, only the retry's result speaks
            // for it: a redelivered result of the earlier attempt is history.
            $resultPost = (string) ($data['post_id'] ?? '');
            if ($target->retry_provider_post_id !== null && $resultPost !== '' && $resultPost !== $target->retry_provider_post_id) {
                return;
            }

            $before = $target->status;
            $success = (bool) ($data['success'] ?? false);
            $raw = self::rawError($data['error'] ?? null);
            $network = $account->platform->value;

            if ($success) {
                $target->update([
                    'status' => SocialPostTargetStatus::Published,
                    'fail_reason' => null,
                    'fail_code' => null,
                    'retry_at' => null,
                    'platform_url' => ProviderFields::url($data['platform_data']['url']
                        ?? $data['details']['url']
                        ?? null),
                    'provider_result_id' => $data['id'] ?? null,
                ]);
                if ($before !== SocialPostTargetStatus::Published) {
                    PublishAttempt::record($target, 'published', $source, providerPostId: $resultPost !== '' ? $resultPost : null);
                }
            } else {
                $failure = PublishFailure::classify($raw, $network);

                // A limit, not a verdict: try again later instead of failing.
                // Still Pending, still paid for, no failure event yet.
                if ($before === SocialPostTargetStatus::Pending && self::willRetry($post, $target, $failure['reason_code'])) {
                    $target->update([
                        'fail_code' => $failure['reason_code'],
                        'provider_error' => $raw,
                        'retry_at' => self::retryAt($failure['reason_code'], $target->attempts, $raw),
                        'provider_result_id' => $data['id'] ?? null,
                    ]);
                    PublishAttempt::record($target, 'retrying', $source, $failure['reason_code'], $failure['reason'], $resultPost !== '' ? $resultPost : null);

                    return;
                }

                // The vendor refused it: nothing left our hands, so its publish
                // comes back — once, on the first failed result for this target.
                if ($before === SocialPostTargetStatus::Pending) {
                    Credits::returnSend($post, [$target], 'Not charged · '.Str::limit($failure['reason'], 120));
                }

                $target->update([
                    'status' => SocialPostTargetStatus::Failed,
                    'fail_reason' => $failure['reason'],
                    'fail_code' => $failure['reason_code'],
                    'provider_error' => $raw,
                    'retry_at' => null,
                    'provider_result_id' => $data['id'] ?? null,
                ]);
                if ($before === SocialPostTargetStatus::Pending) {
                    PublishAttempt::record($target, 'failed', $source, $failure['reason_code'], $failure['reason'], $resultPost !== '' ? $resultPost : null);
                }
            }

            $post->recomputeFromTargets();

            // The channel's health follows what the network said about this
            // account: our own call failing (source "job") says nothing about it.
            if ($success) {
                ChannelHealth::fromPublish($account, true);
            } elseif ($source !== 'job') {
                ChannelHealth::fromPublish($account, false, $target->fail_code);
            }

            if (self::countsAsNews($post, $target, $data)) {
                ProductEvents::publishResult($post, $target, $before, $raw, $source);
            }
        });
    }

    /** Most retries a destination gets after its first attempt. */
    public const MAX_RETRIES = 3;

    /** Minutes to wait before retry n (0-based), by reason. */
    private const BACKOFF = [
        'rate_limited' => [2, 10, 30],
        'platform_unavailable' => [2, 10, 30],
        'quota_exceeded' => [60, 180, 360],
        // Only when Outstand names no retryAt; with one, that time is used as given.
        'capacity_pending' => [15, 30, 60],
    ];

    /** Reasons whose retryAt from Outstand is the time to retry, not only a lower bound. */
    private const NAMED_RETRY = ['capacity_pending'];

    /**
     * Retries are for the current relay only: a result of a legacy relay
     * cannot be re-sent through it.
     */
    private static function willRetry(SocialPost $post, SocialPostTarget $target, string $reasonCode): bool
    {
        return PublishFailure::retryable($reasonCode)
            && $target->attempts < self::MAX_RETRIES
            && $post->provider === (string) config('services.social.provider');
    }

    /**
     * Backoff by attempt, or the platform's own retryAt when it names one
     * (YouTube's shared quota: "[youtube_upload_error:daily_limit_reached;
     * retryAt=2026-10-07T07:00:00.000Z]") — whichever is later.
     */
    public static function retryAt(string $reasonCode, int $attempts, ?string $raw): CarbonImmutable
    {
        $steps = self::BACKOFF[$reasonCode] ?? self::BACKOFF['rate_limited'];
        $at = CarbonImmutable::now()->addMinutes($steps[min($attempts, count($steps) - 1)]);

        if ($raw !== null && preg_match('/retryAt=([0-9T:\.\-]+Z)/', $raw, $m) === 1) {
            try {
                // In the app's zone: a datetime column stores wall-clock time.
                $named = CarbonImmutable::parse($m[1])->setTimezone((string) config('app.timezone'));
                $usable = $named->isFuture() && $named->lessThan(CarbonImmutable::now()->addDays(2));
                // YouTube's shared pool opens at retryAt (Outstand: "use the supplied timestamp"):
                // retry then, even before the generic backoff would.
                if ($usable && (in_array($reasonCode, self::NAMED_RETRY, true) || $named->greaterThan($at))) {
                    $at = $named;
                }
            } catch (Throwable) {
                // Unparseable: the backoff stands.
            }
        }

        return $at;
    }

    private static function rawError(mixed $error): ?string
    {
        return match (true) {
            is_string($error) && $error !== '' => $error,
            $error === null || $error === '' => null,
            default => (string) json_encode($error),
        };
    }

    /**
     * Send one destination again on its own — a rate-limited one whose
     * wait is over. A new provider post with just this account; its result
     * arrives like any other and is matched by retry_provider_post_id.
     *
     * @throws Throwable when the provider refuses the create
     */
    public function retryTarget(SocialPostTarget $target): void
    {
        $post = $target->post()->with('user')->firstOrFail();
        $account = $target->account()->firstOrFail();

        if (! $account->isUsable()) {
            self::applyResult($post, $account, [
                'success' => false,
                'error' => 'Account needs to reconnect',
                'post_id' => $target->retry_provider_post_id,
            ], 'job');

            return;
        }

        $payload = $this->payload($post);
        $payload['social_accounts'] = [$account->provider_account_id];
        $payload['external_id'] = $post->ulid.'-r'.$target->id.'-'.($target->attempts + 1);
        if (isset($payload['account_configurations'])) {
            $payload['account_configurations'] = array_values(array_filter(
                $payload['account_configurations'],
                fn ($c) => ($c['social_account_id'] ?? null) === $account->provider_account_id,
            ));
            if ($payload['account_configurations'] === []) {
                unset($payload['account_configurations']);
            }
        }

        $remote = $this->providers->for($post)->createPost($payload);

        $target->update([
            'attempts' => $target->attempts + 1,
            'retry_at' => null,
            'retry_provider_post_id' => (string) $remote['id'],
        ]);
    }

    /**
     * The owner's "try again" on a post with failed destinations: each
     * failed one goes to the provider once more on its own (retryTarget),
     * and its result arrives like any other. Paid like any send — a failed
     * destination was paid back, so chargeSend charges it again — and
     * checked first like one: usable accounts, enough Credits. The rest of
     * the post (published or still waiting) is left as it is.
     *
     * Locked per post and re-read inside the lock: a double tap must not
     * send — and charge — twice.
     *
     * @return int how many destinations went out again
     *
     * @throws PostNotRetryable nothing failed, or another relay sent it
     * @throws AccountReconnectRequired when a failed destination's account is not usable
     * @throws NotEnoughCredits when the Credits do not cover it
     * @throws ValidationException when the charge itself is refused
     */
    public function retryFailed(SocialPost $post): int
    {
        self::refuseSample($post);

        return Cache::lock("social-post:{$post->id}:retry", 60)->block(10, function () use ($post): int {
            $post->refresh();
            $failed = self::failedTargets($post);

            self::requireRetryable($post, $failed);
            // A post failed because the plan no longer reaches its slot
            // (SendApprovedHeldPosts, after a downgrade) goes again only on
            // a plan that does — or once it is moved inside the window.
            PlanQuota::requireScheduleWindow($post->user()->firstOrFail(), $post->scheduled_at);

            DB::transaction(function () use ($post, $failed): void {
                SocialPostTarget::query()->whereKey($failed->pluck('id'))->update([
                    'status' => SocialPostTargetStatus::Pending,
                    'fail_reason' => null,
                    'fail_code' => null,
                    'retry_at' => null,
                ]);
                if ($post->status === SocialPostStatus::Failed) {
                    $post->update(['status' => SocialPostStatus::Scheduled, 'fail_reason' => null]);
                }
                // A new attempt: if it fails too, the owner hears about it again.
                SocialPost::query()->whereKey($post->id)->update(['failure_notified_at' => null]);
            });

            // Only Pending, unpaid destinations are charged: the ones above.
            Credits::chargeSend($post);

            $sent = 0;
            foreach ($failed as $target) {
                $target->refresh();
                $account = $target->account()->firstOrFail();
                PublishAttempt::record($target, 'retry_requested', 'owner', attempt: $target->attempts + 1);

                try {
                    $this->retryTarget($target);
                    $sent++;
                } catch (Throwable $e) {
                    Log::warning('social.publish_manual_retry_failed', ['target' => $target->id, 'error' => $e->getMessage()]);

                    // This attempt counts; its refusal is read like a
                    // platform's: a network error waits and retries,
                    // anything else fails again and is paid back.
                    $target->update(['attempts' => $target->attempts + 1]);
                    self::applyResult($post, $account, ['success' => false, 'error' => $e->getMessage()], 'job');
                }
            }

            return $sent;
        });
    }

    /**
     * The owner looked, and a destination that was never confirmed is up on
     * the network (live, 22 Dec: an Instagram story went out, the relay
     * never said so, and we asked the owner to send it again). Only
     * `not_confirmed` destinations: a network's own refusal is not theirs
     * to overrule. The Credits stay returned. Same lock as retryFailed, so
     * "It's live" and "Try again" cannot both win.
     *
     * @return int how many destinations were marked live
     *
     * @throws PostNotRetryable when none is waiting for this answer
     */
    public function markLive(SocialPost $post): int
    {
        self::refuseSample($post);

        return Cache::lock("social-post:{$post->id}:retry", 60)->block(10, function () use ($post): int {
            $targets = self::failedTargets($post->refresh())->where('fail_code', 'not_confirmed');
            if ($targets->isEmpty()) {
                throw PostNotRetryable::notFailed();
            }

            DB::transaction(function () use ($post, $targets): void {
                foreach ($targets as $target) {
                    $target->update([
                        'status' => SocialPostTargetStatus::Published,
                        'fail_reason' => null,
                        'fail_code' => null,
                        'provider_error' => null,
                        'retry_at' => null,
                    ]);
                    PublishAttempt::record($target, 'published', 'owner');
                }
                $post->recomputeFromTargets();
            });

            return $targets->count();
        });
    }

    /**
     * @return EloquentCollection<int, SocialPostTarget>
     */
    public static function failedTargets(SocialPost $post): EloquentCollection
    {
        return $post->targets()->where('status', SocialPostTargetStatus::Failed)->with('account')->orderBy('id')->get();
    }

    /**
     * What a retry of these destinations would be refused for, before
     * anything is charged.
     *
     * @param  iterable<SocialPostTarget>  $failed
     *
     * @throws PostNotRetryable
     * @throws AccountReconnectRequired
     * @throws NotEnoughCredits
     */
    public static function requireRetryable(SocialPost $post, iterable $failed): void
    {
        $failed = collect($failed);
        if ($failed->isEmpty()) {
            throw PostNotRetryable::notFailed();
        }
        if ($post->provider !== (string) config('services.social.provider')) {
            throw PostNotRetryable::otherRelay();
        }

        AccountReconnectRequired::unlessUsable($failed->pluck('account')->filter());

        $need = Credits::sendPrice($post->user, self::retryDestinations($post, $failed));
        if (Credits::balance($post->user) < $need) {
            throw NotEnoughCredits::for($post->user, $need + Credits::monthlyBalance($post->user));
        }
    }

    /**
     * @param  iterable<SocialPostTarget>  $targets
     * @return list<array{0: SocialPlatform|null, 1: string|null}>
     */
    public static function retryDestinations(SocialPost $post, iterable $targets): array
    {
        return collect($targets)
            ->map(fn (SocialPostTarget $t) => [$t->account?->platform, (string) ($t->configuration['caption'] ?? $post->caption)])
            ->values()
            ->all();
    }

    /**
     * Whether a result is today's news for analytics: the post's relay is
     * the current one, and the result is not stamped more than a day
     * before the target was sent (a replayed old result).
     *
     * @param  array<string, mixed>  $data
     */
    private static function countsAsNews(SocialPost $post, SocialPostTarget $target, array $data): bool
    {
        if ($post->provider !== (string) config('services.social.provider')) {
            return false;
        }

        $stamp = $data['created_at'] ?? $data['published_at'] ?? $data['posted_at'] ?? null;
        if (! is_string($stamp) || $stamp === '') {
            return true;
        }

        try {
            $at = CarbonImmutable::parse($stamp);
        } catch (Throwable) {
            return true;
        }
        $sent = $target->created_at ?? $post->created_at;

        return $sent === null || $at->greaterThanOrEqualTo($sent->subDay());
    }

    /**
     * The safety net for a missed result webhook: posts whose slot has
     * passed but still read Scheduled ask the provider what happened. Without
     * it a post that went out stays "Scheduled" forever. A provider hiccup
     * leaves the rows as they were — the next list tries again.
     */
    public function reconcile(User $user): void
    {
        $overdue = $user->socialPosts()
            ->where('status', SocialPostStatus::Scheduled)
            ->whereNotNull('provider_post_id')
            ->where(fn ($q) => $q->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', UtcDateTime::bind(now())))
            // user: a failed result gives its Credits back (Credits::returnSend reads the owner).
            ->with(['targets.account', 'user'])
            ->limit(50)
            ->get();

        if ($overdue->isEmpty()) {
            return;
        }

        // Each relay is asked about its own posts; one being down leaves
        // the other's to settle.
        foreach ($overdue->groupBy('provider') as $provider => $posts) {
            // A destination being retried has its own provider post.
            $byProviderId = $posts->keyBy('provider_post_id');
            foreach ($posts as $p) {
                foreach ($p->targets as $t) {
                    if ($t->retry_provider_post_id !== null && $t->status === SocialPostTargetStatus::Pending) {
                        $byProviderId->put($t->retry_provider_post_id, $p);
                    }
                }
            }

            try {
                $results = $this->providers->named((string) $provider)
                    ->resultsFor($byProviderId->keys()->map(fn ($k) => (string) $k)->values()->all());
            } catch (Throwable) {
                continue;
            }

            foreach ($results as $result) {
                $post = $byProviderId->get((string) ($result['post_id'] ?? ''));
                $account = $post?->targets
                    ->first(fn ($t) => $t->account->provider_account_id === (string) ($result['social_account_id'] ?? ''))
                    ?->account;

                if ($post !== null && $account !== null) {
                    self::applyResult($post, $account, $result, 'reconcile');
                }
            }
        }
    }
}
