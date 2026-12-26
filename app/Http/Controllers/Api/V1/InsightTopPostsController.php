<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Insight\InsightCollector;
use App\Support\Insight\InsightCsv;
use App\Support\Insight\InsightScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /insight/top-posts?month=2026-10 | ?from=…&to=… [&channel_ids=<id>,<id>]
 *
 * The top five posts of the period by engagement (likes + comments + shares
 * + saves, as the network reports them), across the chosen channels — what
 * the MCP tool list_top_posts reads. Same collector and cache as the
 * summary; a post whose network sends no engagement is left out, never
 * ranked as 0. Pro / Max (402 plan_required on Free).
 */
class InsightTopPostsController extends Controller
{
    public function __invoke(Request $request, InsightCollector $collector): JsonResponse
    {
        $scope = InsightScope::fromRequest($request);
        $data = $collector->collectCached($scope->owner, $scope->accounts, $scope->period);

        return response()->json([
            'data' => array_map(fn (array $p) => [
                'channel_id' => $p['channel_id'],
                'platform' => $p['platform'],
                'network' => $p['network'],
                'username' => $p['username'],
                'post_id' => $p['post_id'],
                'posted_at' => $p['posted_at'],
                'caption' => $p['caption'],
                // The whole text; null in an answer cached before this field.
                'text' => $p['text'] ?? null,
                'url' => $p['url'],
                'thumbnail_url' => self::still($p['thumb_candidates'] ?? [$p['thumb_url']]),
                'engagement' => $p['engagement'],
                'likes' => $p['likes'],
                'comments' => $p['comments'],
                'shares' => $p['shares'],
                'saves' => $p['saves'],
                'reach' => $p['reach'],
                'impressions' => $p['views'],
            ], $data['top_ranked']),
            'meta' => [
                'period' => ['from' => $data['period']['from'], 'to' => $data['period']['to']],
                'ranked_by' => 'engagement',
                'limit' => InsightCollector::TOP_RANKED,
            ],
        ]);
    }

    /** GET /insight/top-posts.csv — the same five posts as a CSV (one row each). */
    /**
     * The first candidate a browser can draw as a picture: a network may hand
     * back a video file (a Reel with no cover) as the post's first media, and
     * an <img> of an .mp4 is an empty tile (Rizal 20 Dec: thumbnails missing).
     *
     * @param  array<int, string|null>  $candidates
     */
    public static function still(array $candidates): ?string
    {
        foreach ($candidates as $url) {
            if (! is_string($url) || $url === '') {
                continue;
            }
            $path = strtolower((string) parse_url($url, PHP_URL_PATH));
            if (preg_match('/\.(mp4|mov|m4v|webm|m3u8|mpd)$/', $path) === 1) {
                continue;
            }

            return $url;
        }

        return null;
    }

    public function csv(Request $request, InsightCollector $collector): StreamedResponse
    {
        $scope = InsightScope::fromRequest($request);
        $data = $collector->collectCached($scope->owner, $scope->accounts, $scope->period);

        return InsightCsv::download(
            "insight-top-posts-{$data['period']['from']}-to-{$data['period']['to']}.csv",
            ['rank', 'posted_at', 'platform', 'channel', 'engagement', 'likes', 'comments', 'shares', 'saves', 'reach', 'impressions', 'url', 'caption'],
            array_map(fn (array $p, int $i) => [
                $i + 1, $p['posted_at'], $p['platform'], $p['username'] ?? $p['network'], $p['engagement'],
                $p['likes'], $p['comments'], $p['shares'], $p['saves'], $p['reach'], $p['views'], $p['url'], $p['caption'],
            ], $data['top_ranked'], array_keys($data['top_ranked'])),
        );
    }
}
