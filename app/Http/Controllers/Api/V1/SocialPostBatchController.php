<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\SocialPostApproval;
use App\Enums\SocialPostStatus;
use App\Exceptions\PublishPreflightFailed;
use App\Http\Controllers\Controller;
use App\Http\Middleware\CapTokenSends;
use App\Http\Resources\SocialPostResource;
use App\Jobs\TakeBackStalledBatch;
use App\Models\ClientLabel;
use App\Models\SocialPost;
use App\Models\User;
use App\Support\Credits;
use App\Support\PlanQuota;
use App\Support\ProductEvents;
use App\Support\SendConfirmation;
use App\Support\SharePlan;
use App\Support\SocialPostRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Schedule up to 10 drafts at once, all or none (MCP schedule_posts).
 *
 *   POST /social-posts/send-batch {posts: [{post_id, scheduled_at, confirm_token?, approval?}]}
 *
 * `approval: client` holds that post for its client, as a single send with
 * it does: nothing goes to the relay and nothing is charged until the yes.
 * A post whose client approves first is held without asking (Rizal, 24 and
 * 25 Dec 2026).
 * Those are held last, together, once every other post is handed over.
 *
 * Everything a single send checks is checked for every post first —
 * draft, not waiting for approval, each preview's confirm_token (from a
 * connected app or API key), plan window and queue room for all of them,
 * usable channels, today's connected-app sends for all of them, and
 * Credits for the whole batch. Only then are they sent, one by one — a
 * slot past the relay's horizon is held here and sent once it is close
 * enough (SocialPostRelay::sendOrHold). If one is refused on the way, the ones already handed over
 * are recalled (taken back from the relay, Credits returned) and put back
 * to draft as they were: nothing stays scheduled.
 *
 * The relay is called once per post, so a full batch can take a minute. It
 * runs to the end even if the caller stops waiting (the MCP answers "still
 * running" and asks again; the Idempotency-Key replays this answer), so a
 * time limit never cuts it off between "time set" and "sent" (27 Nov: a
 * draft was left with its time filled in). If the request itself dies on the
 * way, or a post cannot be taken back at once, TakeBackStalledBatch finishes
 * the job a few minutes later: never half a batch.
 */
class SocialPostBatchController extends Controller
{
    public const MAX = 10;

    /** Past this, the batch stops and is taken back (TakeBackStalledBatch looks after LOOK_AFTER_SECONDS). */
    private const MAX_SECONDS = 240;

    private const TAKEN_BACK = 'Sending took too long and the batch was taken back.';

    public function send(Request $request, SocialPostRelay $relay): JsonResponse
    {
        $validated = $request->validate([
            'posts' => ['required', 'array', 'min:1', 'max:'.self::MAX],
            'posts.*.post_id' => ['required', 'string', 'max:26', 'distinct'],
            'posts.*.scheduled_at' => ['required', 'date', 'after:now'],
            'posts.*.confirm_token' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'posts.*.approval' => ['sometimes', 'nullable', 'in:'.SocialPostApproval::Client->value],
        ]);
        /** @var User $user */
        $user = $request->user();
        /** @var list<array{post_id: string, scheduled_at: string, confirm_token?: string|null, approval?: string|null}> $rows */
        $rows = array_values($validated['posts']);
        $items = collect($rows);

        // The user's own posts only; anything else reads as not found.
        // With their owner: the relay prices and charges through $post->user
        // (lazy loading is off).
        $posts = SocialPost::query()->where('user_id', $user->id)
            ->whereIn('ulid', $items->pluck('post_id'))->with('user')->get()->keyBy('ulid');
        $missing = $items->pluck('post_id')->reject(fn ($id) => $posts->has($id))->values()->all();
        if ($missing !== []) {
            return self::refuse('not_found', 'Some of these posts do not exist in your account.', 404, ['post_ids' => $missing]);
        }

        // 1. Check everything before sending anything.
        $byToken = SendConfirmation::viaToken($request);
        // Held for the client: sends nothing, so it needs no preview token and no Credits yet.
        // Nobody has to ask: a post whose client approves first waits for them (as send() does).
        $asked = fn (array $item): bool => ($item['approval'] ?? null) === SocialPostApproval::Client->value;
        $said = $byToken ? [] : $items->filter($asked)->pluck('post_id')->all();
        $asking = $posts->toBase()->except($said)->map(fn (SocialPost $p) => SharePlan::askingLabel($p))->filter();
        [$held, $sending] = $items->partition(fn (array $item) => $asked($item) || $asking->has($item['post_id']));
        if ($held->isNotEmpty()) {
            PlanQuota::requireClientApprovals($user);
        }
        $refused = [];
        foreach ($items as $i => $item) {
            $post = $posts[$item['post_id']];
            $at = Carbon::parse($item['scheduled_at'])->setTimezone((string) config('app.timezone'));
            $holds = $held->has($i);
            $why = match (true) {
                $post->status !== SocialPostStatus::Draft => ['not_draft', 'Only a draft can be scheduled from here.'],
                $post->approval !== null => ['approval_required', 'This draft is waiting for approval; it cannot be scheduled until it is approved.'],
                $holds && ! $post->targets()->exists() => ['no_account', 'Pick at least one account for this post first.'],
                $holds && trim((string) $post->caption) === '' && ($post->media ?? []) === [] => ['empty', 'Write a caption or add a photo or video first.'],
                ! $asked($item) && $byToken && empty($item['confirm_token']) => ['confirm_token_required', 'Bring the confirm_token from GET /social-posts/{post}/send-preview.'],
                ! $asked($item) && $byToken && ! SendConfirmation::matches($user, $post, (string) $item['confirm_token']) => ['preview_stale', 'The preview is out of date (channels or Credits changed, or 10 minutes passed).'],
                default => null,
            };
            if ($why !== null) {
                $refused[] = ['post_id' => $post->ulid, 'code' => $why[0], 'message' => $why[1]];

                continue;
            }
            PlanQuota::requireScheduleWindow($user, $at, "posts.{$i}.scheduled_at");
            // Past the relay's horizon is fine: held here, sent when close enough.
            SocialPostRelay::ensureUsable($post);
            // What a network would refuse is said now, not after the client's yes.
            if ($asking->has($post->ulid)) {
                try {
                    $relay->preflight($post);
                } catch (PublishPreflightFailed $e) {
                    $refused[] = ['post_id' => $post->ulid, 'code' => PublishPreflightFailed::CODE, 'message' => $e->getMessage()];
                }
            }
        }
        if ($refused !== []) {
            $stale = collect($refused)->every(fn ($r) => $r['code'] === 'preview_stale');

            return self::refuse(
                $stale ? 'preview_stale' : 'not_schedulable',
                'Nothing was scheduled: '.count($refused).' of these posts cannot be scheduled as they are.',
                409,
                ['refused' => $refused],
            );
        }
        PlanQuota::requireQueueRoom($user, $items->count(), 'posts');

        // The whole batch's price against the balance, before the first charge.
        $destinations = $sending->flatMap(function (array $item) use ($posts) {
            $post = $posts[$item['post_id']];

            return collect(SendConfirmation::priced($post))
                ->map(fn (array $p) => [$p['target']->account->platform, $p['target']->configuration['caption'] ?? $post->caption]);
        })->all();
        $need = Credits::sendPrice($user, $destinations);
        if (Credits::balance($user) < $need) {
            return self::refuse('not_enough_credits', 'Nothing was scheduled: your Credits do not cover all of these posts.', 422, [
                'needed' => $need + Credits::monthlyBalance($user),
                'available' => Credits::total($user),
            ]);
        }

        // The clients are emailed about posts on their plan's link: there is one from now on.
        $links = $asking->unique('id')->mapWithKeys(fn (ClientLabel $l) => [$l->id => SharePlan::linkFor($l)]);

        if ($byToken && $sending->isNotEmpty()) {
            CapTokenSends::reserve($user, $sending->count());
        }

        // Finish (or roll back) the whole batch, whoever is still listening.
        ignore_user_abort(true);
        set_time_limit(300);

        // 2. Send one by one; on a refusal, take back the ones already sent.
        $was = $posts->toBase()->only($sending->pluck('post_id')->all())->map(fn (SocialPost $p) => $p->scheduled_at);
        $sent = [];
        // Recorded and queued before the first send, so nothing that happens
        // to this request can leave half a batch behind.
        $batch = (string) Str::ulid();
        $wasAt = $was->map(fn ($at) => $at?->getTimestamp())->all();
        $slots = $sending->mapWithKeys(fn (array $item) => [$item['post_id'] => Carbon::parse($item['scheduled_at'])->getTimestamp()])->all();
        if ($sending->isNotEmpty()) {
            TakeBackStalledBatch::open($batch, $wasAt, $slots);
            TakeBackStalledBatch::dispatch($batch, $user->id)->delay(now()->addSeconds(TakeBackStalledBatch::LOOK_AFTER_SECONDS));
        }
        $began = microtime(true);
        foreach ($sending as $item) {
            $post = $posts[$item['post_id']];
            try {
                if (microtime(true) - $began > self::MAX_SECONDS) {
                    throw new RuntimeException('Sending took too long. Try again, or schedule fewer posts at once.');
                }
                if (! TakeBackStalledBatch::sending($batch, $post->ulid)) {
                    throw new RuntimeException(self::TAKEN_BACK);
                }
                $post->update(['scheduled_at' => Carbon::parse($item['scheduled_at'])->setTimezone((string) config('app.timezone'))]);
                $relay->sendOrHold($post);
                $sent[] = $post;
                if (! TakeBackStalledBatch::sent($batch, $post->ulid, $post->provider_post_id)) {
                    throw new RuntimeException(self::TAKEN_BACK);
                }
            } catch (Throwable $e) {
                // Handed over, then stopped: taken back with the others, not just reset here.
                if (! in_array($post, $sent, true)) {
                    $post->update(['scheduled_at' => $was[$post->ulid], 'status' => SocialPostStatus::Draft, 'raw_payload' => null]);
                }
                [$back, $stuck, $kept] = $this->rollBack($relay, $sent, $was->all(), fn () => TakeBackStalledBatch::beat($batch));
                // One that could not be taken back: the job asks the relay again.
                if ($stuck === []) {
                    TakeBackStalledBatch::settle($batch);
                } else {
                    TakeBackStalledBatch::handOver($batch, $user->id,
                        collect($sent)->filter(fn (SocialPost $p) => in_array($p->ulid, $stuck, true))->mapWithKeys(fn (SocialPost $p) => [$p->ulid => $p->provider_post_id])->all(),
                        $wasAt, $slots);
                }
                if ($byToken) {
                    CapTokenSends::release($user, $sending->count());
                }
                Log::warning('social.batch_rolled_back', ['user' => $user->id, 'failed' => $post->ulid, 'error' => $e->getMessage(), 'stuck' => $stuck, 'kept' => $kept]);

                return self::refuse('batch_failed', match (true) {
                    $stuck === [] && $kept === [] => 'Nothing was scheduled: one post was refused, so the others were taken back.',
                    $stuck === [] => 'One post was refused, so the others were taken back, except '.count($kept).' that went out or was changed in the meantime. Check it before you schedule again.',
                    default => 'One post was refused, so the batch is being taken back. '.count($stuck).' of the others did not come back yet: we keep trying for the next minutes. Check them before you schedule again.',
                }, 409, [
                    'failed_post_id' => $post->ulid,
                    'reason' => $e->getMessage(),
                    'rolled_back' => $back,
                    // Taken back from us but not confirmed by the relay: shown so the user can check them.
                    'rollback_failed' => $stuck,
                    // Out already, or moved or sent again by the user while this ran: left as they are.
                    'kept' => $kept,
                ]);
            }
        }

        if ($sending->isNotEmpty() && ! TakeBackStalledBatch::settle($batch)) {
            // The job gave this request up a moment ago and is taking the posts back.
            return self::refuse('batch_failed', 'This took too long, so the batch is being taken back. Check these posts in a few minutes before you schedule again.', 409, [
                'failed_post_id' => null, 'reason' => self::TAKEN_BACK, 'rolled_back' => [], 'rollback_failed' => collect($sent)->map(fn (SocialPost $p) => $p->ulid)->all(),
            ]);
        }

        // 3. The rest waits for its client: all of them, or none. The others are with the relay by now and stay.
        $gone = [];
        $waiting = [];
        try {
            DB::transaction(function () use ($held, $posts, $asking, $byToken, &$waiting, &$gone): void {
                $waiting = $gone = [];
                foreach ($held as $item) {
                    // Read again: sending the others can take minutes, and the owner may have sent or deleted this one.
                    $post = SocialPost::query()->whereKey($posts[$item['post_id']]->id)
                        ->where('status', SocialPostStatus::Draft->value)->whereNull('approval')->lockForUpdate()->first();
                    if ($post === null) {
                        $gone[] = $item['post_id'];

                        continue;
                    }
                    $post->update([
                        'scheduled_at' => Carbon::parse($item['scheduled_at'])->setTimezone((string) config('app.timezone')),
                        'approval' => SocialPostApproval::Client,
                        'status' => SocialPostStatus::Scheduled,
                        'client_platform' => ProductEvents::platform() ?? $post->client_platform,
                        // Held through a connected app: only this client answers it, on any link (SharePlan::mayAnswer).
                        'raw_payload' => $byToken && $asking->has($post->ulid) ? SharePlan::waitsFor($asking[$post->ulid]) : null,
                    ]);
                    $waiting[] = $post;
                }
            });
        } catch (Throwable $e) {
            Log::error('social.batch_hold_failed', ['user' => $user->id, 'error' => $e->getMessage()]);

            return self::refuse('hold_failed', $sent === []
                ? 'Nothing was scheduled. Try again.'
                : 'The posts for your client are still drafts: schedule them again. The other '.count($sent).' are scheduled.', 409, [
                    'scheduled' => collect($sent)->map(fn (SocialPost $p) => $p->ulid)->all(),
                ]);
        }
        $sent = [...$sent, ...$waiting];

        return response()->json(['data' => [
            'scheduled' => collect($sent)->map(fn (SocialPost $p) => new SocialPostResource($p->fresh()->load('targets.account')))->all(),
            // Changed or deleted by the owner while the others were sent: left as they are.
            ...($gone === [] ? [] : ['skipped' => $gone]),
            // Waiting for a client who approves first, by post.
            ...($asking->isEmpty() ? [] : ['client_approval' => $asking->except($gone)
                ->map(fn (ClientLabel $l) => SharePlan::approvalInfo($l, $links[$l->id]))->all()]),
        ]]);
    }

    /**
     * @param  list<SocialPost>  $sent
     * @param  array<string, mixed>  $was  each post's scheduled_at before the batch, by ulid
     * @param  \Closure(): void  $alive  called before each post
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}  back, stuck, kept
     */
    private function rollBack(SocialPostRelay $relay, array $sent, array $was, \Closure $alive): array
    {
        $back = [];
        $stuck = [];
        $kept = [];
        foreach (array_reverse($sent) as $post) {
            $alive();
            try {
                $now = SocialPost::query()->whereKey($post->id)->first(['id', 'status', 'provider_post_id', 'scheduled_at']);
                if ($now === null || $now->status === SocialPostStatus::Draft) {
                    $back[] = $post->ulid; // already taken back

                    continue;
                }
                // Out already, moved, or sent again since: not this request's any more.
                if ($now->status !== SocialPostStatus::Scheduled || $now->provider_post_id !== $post->provider_post_id
                    || $now->scheduled_at?->getTimestamp() !== $post->scheduled_at?->getTimestamp()) {
                    $kept[] = $post->ulid;

                    continue;
                }
                $relay->recall($post, 'Batch schedule taken back');
                $post->update(['status' => SocialPostStatus::Draft, 'scheduled_at' => $was[$post->ulid] ?? null, 'raw_payload' => null]);
                $back[] = $post->ulid;
            } catch (Throwable $e) {
                Log::error('social.batch_rollback_failed', ['post' => $post->ulid, 'error' => $e->getMessage()]);
                $stuck[] = $post->ulid;
            }
        }

        return [$back, $stuck, $kept];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private static function refuse(string $code, string $message, int $status, array $extra = []): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code] + $extra, $status);
    }
}
