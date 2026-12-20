<?php

namespace App\Support;

use App\Models\SocialPost;
use App\Models\SocialPostVersion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * v1.32 Version history. A version is written when a post goes to the
 * client (sent), goes again after changes or after being sent back
 * (resent), and when an approved post is edited and kept approved
 * (edited_kept). The client page shows the latest two side by side
 * ("What changed").
 */
final class PostVersions
{
    public static function record(SocialPost $post, string $kind, ?int $userId = null): ?SocialPostVersion
    {
        $post->loadMissing('targets.account');
        $captions = [];
        foreach ($post->targets as $target) {
            $own = $target->configuration['caption'] ?? null;
            if (is_string($own) && $own !== '' && $own !== $post->caption && $target->account !== null) {
                $captions[$target->account->ulid] = $own;
            }
        }

        // Two writers at once (a webhook and a request): the unique key wins, one retry.
        for ($try = 0; $try < 2; $try++) {
            try {
                return DB::transaction(function () use ($post, $kind, $userId, $captions) {
                    $next = (int) SocialPostVersion::query()->where('social_post_id', $post->id)->max('version') + 1;

                    return SocialPostVersion::create([
                        'social_post_id' => $post->id,
                        'version' => $next,
                        'kind' => $kind,
                        'caption' => $post->caption,
                        'media' => $post->media,
                        'captions_by_channel' => $captions === [] ? null : $captions,
                        'created_by' => $userId,
                    ]);
                });
            } catch (QueryException) {
                continue;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function toArray(SocialPostVersion $v): array
    {
        return [
            'version' => $v->version,
            'kind' => $v->kind,
            'label' => match ($v->kind) {
                'resent' => 'Sent again',
                'edited_kept' => 'Edited after approval',
                default => 'Sent for approval',
            },
            'caption' => $v->caption,
            'media' => \App\Support\Media\MediaLinks::freshMedia($v->media) ?? [],
            'captions_by_channel' => $v->captions_by_channel ?? (object) [],
            'by' => $v->author?->name,
            'created_at' => $v->created_at?->toIso8601String(),
        ];
    }
}
