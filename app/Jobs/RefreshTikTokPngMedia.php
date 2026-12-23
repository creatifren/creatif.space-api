<?php

namespace App\Jobs;

use App\Enums\SocialPlatform;
use App\Enums\SocialPostStatus;
use App\Enums\SocialPostTargetStatus;
use App\Models\File;
use App\Models\SocialPost;
use App\Services\Analytics;
use App\Services\OutstandService;
use App\Support\Media\MediaLinks;
use App\Support\SocialPostRelay;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * TikTok refuses PNG photos (file_format_check_failed). Since 20 Dec 2026
 * OutstandService sends JPEG copies, but a post handed to the relay before
 * that still holds the PNGs there and fails at its time (20 and 22 Dec).
 *
 * This hands each such post's media to the relay again, once: the same
 * edit the app makes when a scheduled post is saved, with the caption, slot
 * and accounts unchanged. No Credits move and nothing is published here.
 *
 * It runs out by itself: only posts made before the fix count, and the relay
 * holds a post for at most 30 days (remove after 20 Jan 2027).
 */
class RefreshTikTokPngMedia implements ShouldQueue
{
    use Queueable;

    /** Posts made after this were sent with the JPEG copies. */
    public const FIXED_SINCE = '2026-12-21 00:00:00';

    /** Leave a post alone when it is this close to going out. */
    public const MIN_LEAD_MINUTES = 15;

    public int $tries = 1;

    public function handle(SocialPostRelay $relay, OutstandService $outstand): void
    {
        $ids = SocialPost::query()
            ->real()
            ->where('provider', $outstand->name())
            ->where('status', SocialPostStatus::Scheduled)
            ->whereNotNull('provider_post_id')
            ->where('created_at', '<', self::FIXED_SINCE)
            ->where('scheduled_at', '>', now()->addMinutes(self::MIN_LEAD_MINUTES))
            ->whereHas('targets', fn ($q) => $q
                ->where('status', SocialPostTargetStatus::Pending)
                ->whereHas('account', fn ($a) => $a->where('platform', SocialPlatform::TikTok)))
            ->orderBy('scheduled_at')
            ->pluck('id');

        foreach ($ids as $id) {
            if (Cache::has(self::doneKey((int) $id))) {
                continue;
            }

            Cache::lock("social-post:{$id}:approve", 300)->get(function () use ($id, $relay, $outstand): void {
                // Fresh under the lock: moved, cancelled or sent meanwhile.
                $post = SocialPost::query()->with('user')->find($id);
                if ($post === null || $post->status !== SocialPostStatus::Scheduled || $post->provider_post_id === null
                    || $post->scheduled_at === null
                    || ! $post->scheduled_at->greaterThan(now()->addMinutes(self::MIN_LEAD_MINUTES))) {
                    return;
                }

                $pngs = self::pngs($post);
                if ($pngs === []) {
                    Cache::put(self::doneKey($post->id), 1, now()->addDays(40));

                    return;
                }

                try {
                    SocialPostRelay::ensureUsable($post);
                    $outstand->updatePost($post->provider_post_id, $relay->payload($post));
                } catch (Throwable $e) {
                    // The relay keeps the post as it was; the next run tries again.
                    Log::warning('social.tiktok_png_refresh_failed', ['post' => $post->id, 'error' => $e->getMessage()]);

                    return;
                }

                Cache::put(self::doneKey($post->id), 1, now()->addDays(40));
                app(Analytics::class)->capture($post->user->ulid, 'post_media_refreshed', [
                    'post_id' => $post->ulid,
                    'png_count' => count($pngs),
                    'jpeg_count' => count(array_filter($pngs, OutstandService::sentAsJpeg(...))),
                ]);
            });
        }
    }

    /** @return list<File> the post's PNG library files */
    private static function pngs(SocialPost $post): array
    {
        $pngs = [];
        foreach ($post->media ?? [] as $m) {
            $file = MediaLinks::fileFor((string) ($m['url'] ?? ''));
            if ($file !== null && $file->mime_type === 'image/png') {
                $pngs[] = $file;
            }
        }

        return $pngs;
    }

    private static function doneKey(int $id): string
    {
        return "tiktok-png-refresh:{$id}";
    }
}
