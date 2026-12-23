<?php

namespace App\Jobs;

use App\Enums\SocialPostStatus;
use App\Models\SocialPost;
use App\Support\SocialPostRelay;
use Carbon\CarbonImmutable;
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
 * still has that same id, so a post the owner scheduled again, moved, or that
 * already went out is never touched. No record: nothing to do.
 *
 * Known gap, as with a single send: a process killed between the relay's
 * answer and our saving its id leaves one post nobody can match. It is
 * logged (social.batch_in_flight), not guessed at.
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

    /** Under the queue's retry_after (90 s): the rest waits for the next run. */
    private const RUN_SECONDS = 40;

    public int $tries = 30;

    public int $timeout = 80;

    public function __construct(public string $batch, public int $userId) {}

    /* ── the request's side ── */

    /** @param  array<string, int|null>  $was  each post's earlier time (Unix seconds), by ulid */
    public static function open(string $batch, array $was): void
    {
        self::save($batch, ['was' => $was, 'sent' => [], 'sending' => null, 'taking_back' => false]);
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
        return (bool) Cache::lock(self::key($batch).':lock', 10)->block(5, function () use ($batch): bool {
            if ((self::record($batch)['taking_back'] ?? false) === true) {
                return false;
            }
            Cache::forget(self::key($batch));
            Cache::forget(self::key($batch).':beat');

            return true;
        });
    }

    /** @param  list<string>  $stuck  posts the request could not take back: this job goes on with only those */
    public static function handOver(string $batch, int $userId, array $stuck): void
    {
        Cache::lock(self::key($batch).':lock', 10)->block(5, function () use ($batch, $stuck): void {
            $record = self::record($batch);
            if ($record !== null) {
                self::save($batch, [...$record, 'sent' => array_intersect_key($record['sent'], array_flip($stuck)), 'sending' => null, 'taking_back' => true]);
            }
            Cache::forget(self::key($batch).':beat');
        });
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
            if (count($record['sent']) === count($record['was'])) {
                self::settle($this->batch); // every post is in: only the answer was lost

                return;
            }
            // From here on the request, should it still be alive, stops.
            if (! self::edit($this->batch, fn (array $r): array => [...$r, 'taking_back' => true])) {
                return;
            }
            $record = self::record($this->batch) ?? $record;
        }
        if ($record['sending'] !== null) {
            Log::error('social.batch_in_flight', ['post' => $record['sending'], 'batch' => $this->batch]);
        }

        $began = microtime(true);
        $left = [];
        foreach (array_reverse($record['sent'], true) as $ulid => $remote) {
            if (microtime(true) - $began > self::RUN_SECONDS) {
                $left[$ulid] = $remote;

                continue;
            }
            try {
                $this->takeBack($relay, (string) $ulid, $remote, $record['was'][$ulid] ?? null);
            } catch (Throwable $e) {
                $left[$ulid] = $remote;
                Log::error('social.batch_rollback_failed', ['post' => $ulid, 'error' => $e->getMessage()]);
            }
        }

        if ($left === []) {
            Cache::forget(self::key($this->batch));
            Log::warning('social.batch_taken_back_late', ['user' => $this->userId, 'batch' => $this->batch, 'posts' => count($record['sent'])]);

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

    /** Read again under the lock every other send takes: nothing else moves it meanwhile. */
    private function takeBack(SocialPostRelay $relay, string $ulid, ?string $remote, ?int $was): void
    {
        $id = SocialPost::query()->where('user_id', $this->userId)->where('ulid', $ulid)->value('id');
        if ($id === null) {
            return;
        }
        Cache::lock("social-post:{$id}:approve", 60)->block(10, function () use ($relay, $id, $remote, $was): void {
            $post = SocialPost::query()->with('user')->find($id);
            if ($post === null || $post->status !== SocialPostStatus::Scheduled || $post->provider_post_id !== $remote
                || ($remote === null && ! SocialPostRelay::horizonHeld($post))
                || $post->scheduled_at === null || $post->scheduled_at->getTimestamp() < now()->getTimestamp() + self::TOO_LATE_SECONDS) {
                return;
            }
            $relay->recall($post, 'Batch schedule taken back');
            $post->update([
                'status' => SocialPostStatus::Draft,
                'scheduled_at' => $was === null ? null : CarbonImmutable::createFromTimestamp($was, (string) config('app.timezone')),
                'raw_payload' => null,
            ]);
        });
    }

    /* ── the record ── */

    private static function key(string $batch): string
    {
        return "social-batch:{$batch}";
    }

    /** @return array{was: array<string, int|null>, sent: array<string, string|null>, sending: string|null, taking_back: bool}|null */
    private static function record(string $batch): ?array
    {
        /** @var array{was: array<string, int|null>, sent: array<string, string|null>, sending: string|null, taking_back: bool}|null $record */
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
     * @param  \Closure(array{was: array<string, int|null>, sent: array<string, string|null>, sending: string|null, taking_back: bool}): array<string, mixed>  $change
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
