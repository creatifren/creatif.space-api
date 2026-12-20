<?php

namespace App\Support\Media;

use App\Models\File;
use App\Models\SocialPost;
use App\Support\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Which library files a post carries.
 *
 * A post stores its media as URLs (signed R2 URLs for library files), so
 * the file behind an entry is read back from the object key in the URL:
 * u/<owner ulid>/<file ulid>.<ext>. social_post_files keeps the result,
 * re-synced whenever a post's media changes (SocialPost::saved), so the
 * retention job and the Keep quota can query it.
 */
final class MediaLinks
{
    /** Request attribute holding this request's signed links by file ulid. */
    private const PRIMED = 'media-links.signed';

    private const KEY = '~/u/([0-9A-Za-z]{26})/([0-9A-Za-z]{26})(?:\.[A-Za-z0-9]{1,8})?$~';

    /** The file ulid a media URL points at, or null for any other URL. */
    public static function fileUlid(string $url): ?string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return preg_match(self::KEY, rawurldecode($path), $m) === 1 ? strtoupper($m[2]) : null;
    }

    /** The library file a media URL points at, if it still exists. */
    public static function fileFor(string $url): ?File
    {
        $ulid = self::fileUlid($url);

        return $ulid === null ? null : File::query()->where('ulid', $ulid)->first();
    }

    /**
     * QA-06 (25 Nov 2026): a stored URL that points at one of our library
     * files, signed again now. Stored signed links (post media, profile
     * cover, avatar) die after File::URL_TTL_HOURS; every read gets a fresh
     * one. Any other URL — or a file that is gone — comes back unchanged.
     */
    public static function fresh(?string $url): ?string
    {
        if ($url === null || $url === '' || self::fileUlid($url) === null) {
            return $url;
        }

        return self::fileFor($url)?->url() ?? $url;
    }

    /**
     * Post media with every library link (url, thumbnail_url) signed again
     * now. One query for the whole list.
     *
     * @param  array<int, mixed>|null  $media
     * @return array<int, mixed>|null
     */
    public static function freshMedia(?array $media): ?array
    {
        $ulids = self::ulidsIn($media);
        if ($ulids === []) {
            return $media;
        }
        $urls = self::signed($ulids);

        return array_map(function ($entry) use ($urls) {
            if (! is_array($entry)) {
                return $entry;
            }
            foreach (['url', 'thumbnail_url'] as $key) {
                $url = $entry[$key] ?? null;
                $ulid = is_string($url) ? self::fileUlid($url) : null;
                if ($ulid !== null && isset($urls[$ulid])) {
                    $entry[$key] = $urls[$ulid];
                }
            }

            return $entry;
        }, $media ?? []);
    }

    /**
     * QA-14 (21 Dec 2026): a post list read the files of every post in its
     * own query and signed each link again (600 posts on one account: one
     * query and up to ten signatures per row, ~8 s). prime() reads the files
     * of the whole list in one query and signs each file once; freshMedia
     * then takes them from this request's map. Outside a request (jobs,
     * console) nothing is kept and each call reads its own files.
     *
     * @param  iterable<SocialPost>  $posts
     */
    public static function prime(iterable $posts): void
    {
        $ulids = [];
        foreach ($posts as $post) {
            foreach (self::ulidsIn($post->media) as $ulid) {
                $ulids[$ulid] = true;
            }
        }
        if ($ulids !== []) {
            self::signed(array_keys($ulids));
        }
    }

    /**
     * Fresh signed links by file ulid, for the files that still exist.
     *
     * @param  list<string>  $ulids
     * @return array<string, string>
     */
    private static function signed(array $ulids): array
    {
        $request = app()->bound('request') && ! app()->runningInConsole() ? request() : null;
        /** @var array<string, string|null> $known */
        $known = $request === null ? [] : (array) $request->attributes->get(self::PRIMED, []);

        $missing = array_values(array_filter($ulids, fn (string $u) => ! array_key_exists($u, $known)));
        if ($missing !== []) {
            foreach (array_chunk($missing, 500) as $chunk) {
                $found = File::query()->whereIn('ulid', $chunk)->get()
                    ->keyBy(fn (File $f) => strtoupper($f->ulid));
                foreach ($chunk as $ulid) {
                    $known[$ulid] = isset($found[$ulid]) ? $found[$ulid]->url() : null;
                }
            }
            $request?->attributes->set(self::PRIMED, $known);
        }

        $out = [];
        foreach ($ulids as $ulid) {
            if (($known[$ulid] ?? null) !== null) {
                $out[$ulid] = $known[$ulid];
            }
        }

        return $out;
    }

    /**
     * File ulids in a post's media (url and video cover).
     *
     * @param  array<int, mixed>|null  $media
     * @return list<string>
     */
    public static function ulidsIn(?array $media): array
    {
        $ulids = [];
        foreach ($media ?? [] as $entry) {
            foreach (['url', 'thumbnail_url'] as $key) {
                $url = is_array($entry) ? ($entry[$key] ?? null) : null;
                $ulid = is_string($url) ? self::fileUlid($url) : null;
                if ($ulid !== null) {
                    $ulids[$ulid] = true;
                }
            }
        }

        return array_keys($ulids);
    }

    /** Make social_post_files match the post's media. Only the workspace's own files link. */
    public static function sync(SocialPost $post): void
    {
        $ulids = self::ulidsIn($post->media);
        $ownerId = $post->user === null ? $post->user_id : Workspace::owner($post->user)->id;

        $ids = $ulids === [] ? [] : File::withTrashed()
            ->where('user_id', $ownerId)
            ->whereIn('ulid', $ulids)
            ->pluck('id')
            ->all();

        DB::transaction(function () use ($post, $ids) {
            DB::table('social_post_files')
                ->where('social_post_id', $post->id)
                ->when($ids !== [], fn ($q) => $q->whereNotIn('file_id', $ids))
                ->delete();

            $have = DB::table('social_post_files')->where('social_post_id', $post->id)->pluck('file_id')->all();
            $now = now();
            $rows = array_map(
                fn (int $id) => ['social_post_id' => $post->id, 'file_id' => $id, 'created_at' => $now, 'updated_at' => $now],
                array_values(array_diff($ids, $have)),
            );

            if ($rows !== []) {
                DB::table('social_post_files')->insert($rows);
            }
        });
    }

    /** Link every existing post with media. Chunked; safe to re-run. */
    public static function backfill(): int
    {
        $n = 0;
        SocialPost::query()
            ->whereNotNull('media')
            ->with('user')
            ->chunkById(200, function ($posts) use (&$n) {
                foreach ($posts as $post) {
                    self::sync($post);
                    $n++;
                }
            });

        return $n;
    }
}
