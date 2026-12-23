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
 * it dies on the way (a deploy, a restart, a killed worker), or when the relay does not
 * answer the take-back: some posts then stayed scheduled and the rest were
 * drafts. This job is queued before the first post is sent and looks a few
 * minutes later:
 *
 * - finished (the done mark, or no post left behind): nothing to do;
 * - still sending (a fresh heartbeat): look again in a minute;
 * - otherwise: every post still scheduled by this batch is recalled, its
 *   Credits returned, and it is a draft again. A relay that does not answer
 *   is asked again, up to $tries.
 *
 * A post the owner moved or that already went out is left alone.
 */
class TakeBackStalledBatch implements ShouldQueue
{
    use Queueable;

    /** First look, after the batch began (longer than a batch may run). */
    public const LOOK_AFTER_SECONDS = 330;

    /** No sign of life for this long: the request is gone. */
    public const BEAT_SECONDS = 150;

    public int $tries = 15;

    /** @param  list<array{post: string, slot: int, was: int|null}>  $rows  slot and earlier time as Unix seconds */
    public function __construct(public string $batch, public int $userId, public array $rows) {}

    public static function beat(string $batch): void
    {
        Cache::put("social-batch:{$batch}:beat", 1, self::BEAT_SECONDS);
    }

    /** The request is over; $settled: nothing is left for this job. */
    public static function ended(string $batch, bool $settled): void
    {
        Cache::forget("social-batch:{$batch}:beat");
        if ($settled) {
            Cache::put("social-batch:{$batch}:done", 1, now()->addDay());
        }
    }

    public function handle(SocialPostRelay $relay): void
    {
        if (Cache::has("social-batch:{$this->batch}:done")) {
            return;
        }
        if (Cache::has("social-batch:{$this->batch}:beat")) {
            $this->release(60);

            return;
        }

        $posts = SocialPost::query()->where('user_id', $this->userId)
            ->whereIn('ulid', array_column($this->rows, 'post'))->with('user')->get()->keyBy('ulid');
        $sent = [];
        $drafts = [];
        foreach ($this->rows as $row) {
            $post = $posts->get($row['post']);
            if ($post === null || $post->scheduled_at?->getTimestamp() !== $row['slot']) {
                // Gone, put back already, or given another time since.
                if ($post?->status === SocialPostStatus::Draft) {
                    $drafts[] = [$post, null];
                }

                continue;
            }
            if ($post->status === SocialPostStatus::Scheduled && $post->scheduled_at->isFuture()) {
                $sent[] = [$post, $row['was']];
            } elseif ($post->status === SocialPostStatus::Draft) {
                $drafts[] = [$post, $row];
            }
        }

        if ($drafts === []) {
            self::ended($this->batch, true); // every post is in: a whole batch

            return;
        }

        // Its time was filled in, but it never left.
        foreach ($drafts as [$post, $row]) {
            if ($row !== null) {
                $post->update(['scheduled_at' => self::time($row['was'])]);
            }
        }

        $stuck = [];
        foreach (array_reverse($sent) as [$post, $was]) {
            try {
                $relay->recall($post, 'Batch schedule taken back');
                $post->update(['status' => SocialPostStatus::Draft, 'scheduled_at' => self::time($was), 'raw_payload' => null]);
            } catch (Throwable $e) {
                $stuck[] = $post->ulid;
                Log::error('social.batch_rollback_failed', ['post' => $post->ulid, 'error' => $e->getMessage()]);
            }
        }
        Log::warning('social.batch_taken_back_late', ['user' => $this->userId, 'batch' => $this->batch, 'taken_back' => count($sent) - count($stuck), 'stuck' => $stuck]);

        if ($stuck !== []) {
            $this->release(120);

            return;
        }
        self::ended($this->batch, true);
    }

    private static function time(?int $at): ?CarbonImmutable
    {
        return $at === null ? null : CarbonImmutable::createFromTimestamp($at, (string) config('app.timezone'));
    }
}
