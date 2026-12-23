<?php

namespace App\Jobs;

use App\Enums\SocialPostStatus;
use App\Models\SocialPost;
use App\Support\SocialPostRelay;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The second half of "all or none" for POST /social-posts/send-batch.
 *
 * The request takes its own posts back when one is refused. It cannot when
 * it dies on the way (a deploy, a restart, a killed worker), or when the
 * relay does not answer the take-back: some posts then stayed scheduled and
 * the rest were drafts.
 *
 * The request keeps a record of what it handed over (sent(): the post and
 * its id at the relay). This job recalls only what is on that record and
 * still has that same id and time, so a post the owner scheduled again, moved,
 * or that already went out is never touched; nor is a batch the owner
 * completed by hand. No record: nothing to do.
 *
 * Known gap, as with a single send: a process killed between the relay's
 * answer and our saving its id leaves one post that reads as a draft here and
 * is scheduled there. It is logged (social.batch_in_flight), not guessed at.
 */
class TakeBackStalledBatch implements ShouldQueue
{
    use Queueable;

    /** Longer than one send can take (a large video is uploaded inside it). */
    public const BEAT_SECONDS = 720;

    /** First look after the batch began. */
    public const LOOK_AFTER_SECONDS = 750;

    /** This close to its time a post may be going out: left alone. */
    private const TOO_LATE_SECONDS = 120;

    /** A post saved as sent this soon after the request took it up was sent by the request, not by hand later. */
    private const OWN_SEND_SECONDS = 600;

    /** Under the queue's retry_after (90 s): the rest waits for the next run. */
    private const RUN_SECONDS = 40;

    public int $tries = 30;

    public int $timeout = 80;

    public function __construct(public string $batch, public int $userId) {}

    /* ── the request's side ── */

    /**
     * @param  array<string, int|null>  $was  each post's earlier time (Unix seconds), by ulid
     * @param  array<string, int>  $slots  the time it gets, by ulid
     */
    public static function open(string $batch, array $was, array $slots): void
    {
        self::save($batch, ['was' => $was, 'slots' => $slots, 'sent' => [], 'sending' => null, 'sending_at' => 0, 'taking_back' => false]);
        self::beat($batch);
    }

    /**
     * About to hand this post over. False: this job decided the request was
     * gone and is taking the batch back, so it must stop.
     */
    public static function sending(string $batch, string $post): bool
    {
        self::beat($batch);

        return self::edit($batch, function (array $r) use ($post): array {
            $r['sending'] = $post;
            $r['sending_at'] = now()->getTimestamp();

            return $r;
        });
    }

    /** Handed over: $remote is its id at the relay, null when it is held here for its horizon. */
    public static function sent(string $batch, string $post, ?string $remote): bool
    {
        self::beat($batch);

        return self::edit($batch, function (array $r) use ($post, $remote): array {
            $r['sent'][$post] = $remote;
            $r['sending'] = null;

            return $r;
        });
    }

    public static function beat(string $batch): void
    {
        Cache::put(self::key($batch).':beat', 1, self::BEAT_SECONDS);
    }

    /** Whole, or taken back completely. False: this job got there first. */
    public static function settle(string $batch): bool
    {
        try {
            return (bool) Cache::lock(self::key($batch).':lock', 10)->block(5, function () use ($batch): bool {
                if ((self::record($batch)['taking_back'] ?? false) === true) {
                    return false;
                }
                Cache::forget(self::key($batch));
                Cache::forget(self::key($batch).':beat');

                return true;
            });
        } catch (LockTimeoutException) {
            // The posts are where they should be; the job sees that by itself later.
            return true;
        }
    }

    /**
     * The request could not take these back: this job goes on with only them.
     *
     * @param  array<string, string|null>  $stuck  their id at the relay, by ulid
     * @param  array<string, int|null>  $was
     * @param  array<string, int>  $slots
     */
    public static function handOver(string $batch, int $userId, array $stuck, array $was, array $slots): void
    {
        // Written whole, not edited: it must hold even when the record was lost.
        self::save($batch, ['was' => $was, 'slots' => $slots, 'sent' => $stuck, 'sending' => null, 'sending_at' => 0, 'taking_back' => true]);
        Cache::forget(self::key($batch).':beat');
        self::dispatch($batch, $userId)->delay(now()->addMinute());
    }

    /* ── the job ── */

    public function handle(SocialPostRelay $relay): void
    {
        $record = self::record($this->batch);
        if ($record === null) {
            return;
        }
        if (! $record['taking_back']) {
            if (Cache::has(self::key($this->batch).':beat')) {
                $this->release(60);

                return;
            }
            if (count($record['sent']) === count($record['was']) || $this->allIn(array_map('strval', array_keys($record['was'])))) {
                // Every post is in: only the answer was lost, or the owner did the rest by hand.
                self::settle($this->batch);

                return;
            }
            // From here on the request, should it still be alive, stops.
            if (! self::edit($this->batch, fn (array $r): array => [...$r, 'taking_back' => true])) {
                return;
            }
            $record = self::record($this->batch) ?? $record;
        }
        if ($record['sending'] !== null) {
            $record = $this->inFlight($record, $record['sending']);
            self::save($this->batch, $record);
        }

        $began = microtime(true);
        $left = [];
        $back = [];
        $kept = [];
        foreach (array_reverse($record['sent'], true) as $ulid => $remote) {
            if (microtime(true) - $began > self::RUN_SECONDS) {
                $left[$ulid] = $remote;

                continue;
            }
            try {
                if ($this->takeBack($relay, (string) $ulid, $remote, $record['slots'][$ulid] ?? 0, $record['was'][$ulid] ?? null)) {
                    $back[] = $ulid;
                } else {
                    $kept[] = $ulid;
                }
            } catch (Throwable $e) {
                $left[$ulid] = $remote;
                Log::error('social.batch_rollback_failed', ['post' => $ulid, 'error' => $e->getMessage()]);
            }
        }

        // kept: moved or sent again by the owner, out already, or too close to its time.
        Log::warning('social.batch_taken_back_late', ['user' => $this->userId, 'batch' => $this->batch, 'back' => $back, 'kept' => $kept, 'left' => array_keys($left)]);
        if ($left === []) {
            Cache::forget(self::key($this->batch));

            return;
        }
        self::save($this->batch, [...$record, 'sent' => array_reverse($left, true), 'sending' => null]);
        $this->release(60);
    }

    /** Out of tries: say which posts still stand, for whoever reads the log. */
    public function failed(?Throwable $e): void
    {
        Log::error('social.batch_not_taken_back', [
            'user' => $this->userId, 'batch' => $this->batch,
            'posts' => array_keys(self::record($this->batch)['sent'] ?? []),
            'error' => $e?->getMessage(),
        ]);
    }

    /** @param  list<string>  $ulids */
    private function allIn(array $ulids): bool
    {
        return SocialPost::query()->where('user_id', $this->userId)->whereIn('ulid', $ulids)
            ->whereIn('status', [SocialPostStatus::Scheduled, SocialPostStatus::Published])->count() === count($ulids);
    }

    /**
     * The post the request was busy with when it died. Saved as sent, only not
     * yet on the record: it goes on the record. Still a draft: its time goes
     * back, and it is logged, as the relay may have it.
     *
     * @param  array{was: array<string, int|null>, slots: array<string, int>, sent: array<string, string|null>, sending: string|null, sending_at: int, taking_back: bool}  $record
     * @return array{was: array<string, int|null>, slots: array<string, int>, sent: array<string, string|null>, sending: string|null, sending_at: int, taking_back: bool}
     */
    private function inFlight(array $record, string $ulid): array
    {
        $record['sending'] = null;
        $post = SocialPost::query()->where('user_id', $this->userId)->where('ulid', $ulid)->first();
        if ($post === null || $post->scheduled_at?->getTimestamp() !== $record['slots'][$ulid]) {
            return $record;
        }
        if ($post->status === SocialPostStatus::Draft) {
            Log::error('social.batch_in_flight', ['post' => $ulid, 'batch' => $this->batch]);
            $post->update(['scheduled_at' => self::time($record['was'][$ulid] ?? null)]);
        } elseif ($post->updated_at !== null && $post->updated_at->getTimestamp() <= $record['sending_at'] + self::OWN_SEND_SECONDS) {
            $record['sent'][$ulid] = $post->provider_post_id;
        }

        return $record;
    }

    private static function time(?int $at): ?CarbonImmutable
    {
        return $at === null ? null : CarbonImmutable::createFromTimestamp($at, (string) config('app.timezone'));
    }

    /**
     * Read again under the lock approvals and the held-post job take. True when it was taken back;
     * false when it is no longer this batch's to take back.
     */
    private function takeBack(SocialPostRelay $relay, string $ulid, ?string $remote, int $slot, ?int $was): bool
    {
        $id = SocialPost::query()->where('user_id', $this->userId)->where('ulid', $ulid)->value('id');
        if ($id === null) {
            return false;
        }

        return (bool) Cache::lock("social-post:{$id}:approve", 60)->block(10, function () use ($relay, $id, $remote, $slot, $was): bool {
            $post = SocialPost::query()->with('user')->find($id);
            if ($post === null || $post->status !== SocialPostStatus::Scheduled || $post->provider_post_id !== $remote
                || ($remote === null && ! SocialPostRelay::horizonHeld($post))
                || $post->scheduled_at?->getTimestamp() !== $slot || $slot < now()->getTimestamp() + self::TOO_LATE_SECONDS) {
                return false;
            }
            $relay->recall($post, 'Batch schedule taken back');
            $post->update([
                'status' => SocialPostStatus::Draft,
                'scheduled_at' => self::time($was),
                'raw_payload' => null,
            ]);

            return true;
        });
    }

    /* ── the record ── */

    private static function key(string $batch): string
    {
        return "social-batch:{$batch}";
    }

    /** @return array{was: array<string, int|null>, slots: array<string, int>, sent: array<string, string|null>, sending: string|null, sending_at: int, taking_back: bool}|null */
    private static function record(string $batch): ?array
    {
        /** @var array{was: array<string, int|null>, slots: array<string, int>, sent: array<string, string|null>, sending: string|null, sending_at: int, taking_back: bool}|null $record */
        $record = Cache::get(self::key($batch));

        return $record;
    }

    /** @param  array<string, mixed>  $record */
    private static function save(string $batch, array $record): void
    {
        Cache::put(self::key($batch), $record, now()->addDay());
    }

    /**
     * Change the record, unless it is being taken back. False when it is (or is gone).
     *
     * @param  \Closure(array{was: array<string, int|null>, slots: array<string, int>, sent: array<string, string|null>, sending: string|null, sending_at: int, taking_back: bool}): array<string, mixed>  $change
     */
    private static function edit(string $batch, \Closure $change): bool
    {
        return (bool) Cache::lock(self::key($batch).':lock', 10)->block(5, function () use ($batch, $change): bool {
            $record = self::record($batch);
            if ($record === null || $record['taking_back']) {
                return false;
            }
            self::save($batch, $change($record));

            return true;
        });
    }
}
