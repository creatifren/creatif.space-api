<?php

namespace App\Jobs;

use App\Casts\UtcDateTime;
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
            ->where('scheduled_at', '>', UtcDateTime::bind(now()->addMinutes(self::MIN_LEAD_MINUTES)))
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
                $this->refresh((int) $id, $relay, $outstand);
            });
        }
    }

    private function refresh(int $id, SocialPostRelay $relay, OutstandService $outstand): void
    {
        $post = self::waiting($id);
        if ($post === null) {
            return;
        }

        $pngs = self::pngs($post);
        if ($pngs === []) {
            self::done($id);

            return;
        }

        // A library file deleted since: the relay still has its own copy,
        // and our link to it is dead. Sending again would break every
        // network on the post, so it stays as it is.
        if (self::fileGone($post)) {
            Log::warning('social.tiktok_png_refresh_skipped', ['post' => $id, 'reason' => 'file_gone']);
            self::done($id);

            return;
        }

        try {
            SocialPostRelay::ensureUsable($post);

            // The slow part (convert, upload) comes first and is reused by
            // the update, so the update follows its read of the row at once.
            $outstand->prepareTikTokMedia((array) $post->media);
            $kept = array_filter($pngs, fn (File $f): bool => ! OutstandService::sentAsJpeg($f));
            if ($kept !== []) {
                Log::warning('social.tiktok_png_refresh_skipped', ['post' => $id, 'reason' => 'not_converted']);
                self::done($id, 1);

                return;
            }

            // An edit in the app does not take our lock: send the row as it
            // is now, and again if it changed while that was on its way.
            for ($try = 0; $try < 3; $try++) {
                $post = self::waiting($id);
                if ($post === null) {
                    return;
                }
                $sent = self::state($post);
                $outstand->updatePost((string) $post->provider_post_id, $relay->payload($post));
                $now = SocialPost::query()->find($id);
                if ($now === null || self::state($now) === $sent) {
                    break;
                }
            }
        } catch (Throwable $e) {
            // The relay keeps the post as it was; the next run tries again.
            Log::warning('social.tiktok_png_refresh_failed', ['post' => $id, 'error' => $e->getMessage()]);

            return;
        }

        self::done($id);
        app(Analytics::class)->capture($post->user->ulid, 'post_media_refreshed', [
            'post_id' => $post->ulid,
            'png_count' => count($pngs),
        ]);
    }

    /** The post, read now, while it is still at the relay with time to spare. */
    private static function waiting(int $id): ?SocialPost
    {
        $post = SocialPost::query()->with('user')->find($id);

        return $post !== null && $post->status === SocialPostStatus::Scheduled && $post->provider_post_id !== null
            && $post->scheduled_at !== null && $post->scheduled_at->greaterThan(now()->addMinutes(self::MIN_LEAD_MINUTES))
            ? $post : null;
    }

    /** What an edit can change on it. */
    private static function state(SocialPost $post): string
    {
        return (string) json_encode([$post->caption, $post->scheduled_at?->getTimestamp(), $post->media, $post->provider_post_id]);
    }

    private static function fileGone(SocialPost $post): bool
    {
        foreach ($post->media ?? [] as $m) {
            foreach (['url', 'thumbnail_url'] as $key) {
                $url = data_get($m, $key);
                if (is_string($url) && MediaLinks::fileUlid($url) !== null && MediaLinks::fileFor($url) === null) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function done(int $id, int $hours = 960): void
    {
        Cache::put(self::doneKey($id), 1, now()->addHours($hours));
    }

    /** @return list<File> the post's PNG library files */
    private static function pngs(SocialPost $post): array
    {
        $pngs = [];
        foreach ($post->media ?? [] as $m) {
            $file = MediaLinks::fileFor($m['url']);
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
