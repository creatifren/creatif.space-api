<?php

namespace App\Support;

use App\Enums\SocialPlatform;
use App\Support\Media\MediaLinks;
use Illuminate\Validation\ValidationException;

/**
 * People and a place on an Instagram post (Rizal 26 Dec 2026): tags on the
 * picture, up to three accounts invited as co-authors, and a location. Kept in
 * the account's own configuration like a Pin's board, so they ride with the
 * send. A tag remembers its picture by address, not by position: moving or
 * removing pictures later never leaves a tag on the wrong one.
 *
 * The place is a Facebook Page number the owner pastes. The relay can list
 * Pages, but across every customer's accounts, so that list is never shown.
 */
final class InstagramExtras
{
    public const KEYS = ['user_tags', 'collaborators', 'location_id'];

    public const MAX_TAGS = 20;

    public const MAX_COLLABORATORS = 3;

    private const NAME = 'regex:/^@?[A-Za-z0-9._]{1,30}$/';

    /** @return array<string, list<mixed>> for `options.{account}` */
    public static function rules(): array
    {
        return [
            'options.*.user_tags' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_TAGS],
            'options.*.user_tags.*.username' => ['required', 'string', self::NAME],
            'options.*.user_tags.*.media_index' => ['sometimes', 'integer', 'min:0', 'max:9'],
            'options.*.user_tags.*.x' => ['sometimes', 'nullable', 'numeric', 'between:0,1'],
            'options.*.user_tags.*.y' => ['sometimes', 'nullable', 'numeric', 'between:0,1'],
            'options.*.collaborators' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_COLLABORATORS],
            'options.*.collaborators.*' => ['required', 'string', self::NAME],
            'options.*.location_id' => ['sometimes', 'nullable', 'string', 'regex:/^\d{3,30}$/'],
        ];
    }

    /**
     * One account's validated options as they are stored.
     *
     * @param  array<string, mixed>  $options
     * @param  array<int, array<string, mixed>>|null  $media  the post's media the tags point into
     * @return array<string, mixed>
     */
    public static function store(array $options, ?array $media): array
    {
        if (isset($options['user_tags'])) {
            $media = array_values($media ?? []);
            $seen = [];
            $tags = [];
            foreach ((array) $options['user_tags'] as $tag) {
                $item = $media[(int) ($tag['media_index'] ?? 0)] ?? null;
                if ($item === null) {
                    throw ValidationException::withMessages(['options' => 'A tag points at a photo that is not on this post.']);
                }
                $name = self::name((string) $tag['username']);
                $key = self::key($item);
                if (isset($seen[$key.$name])) {
                    continue;
                }
                $seen[$key.$name] = true;
                $video = PublishPreflight::kind((string) $item['url']) === 'video';
                if (! $video && (! isset($tag['x']) || ! isset($tag['y']))) {
                    throw ValidationException::withMessages(['options' => "Tap the photo where @{$name} is."]);
                }
                $tags[] = ['username' => $name, 'media' => $key] + ($video ? [] : ['x' => round((float) $tag['x'], 4), 'y' => round((float) $tag['y'], 4)]);
            }
            $options['user_tags'] = $tags;
        }
        if (isset($options['collaborators'])) {
            $options['collaborators'] = array_values(array_unique(array_map(fn ($n) => self::name((string) $n), (array) $options['collaborators'])));
        }

        return $options;
    }

    /**
     * What the owner's screen and the client's page show: what is sent, no
     * more. Nothing off Instagram, a story's tags only, no video in a carousel.
     *
     * @param  array<string, mixed>|null  $configuration
     * @param  array<int, array<string, mixed>>|null  $media
     * @return array{user_tags: list<array{username: string, media_index: int, x: float|null, y: float|null}>, collaborators: list<string>, location_id: string|null}|null
     */
    public static function shown(?SocialPlatform $platform, ?array $configuration, ?array $media, bool $story): ?array
    {
        if ($platform !== SocialPlatform::Instagram) {
            return null;
        }
        $tags = self::sendable($configuration ?? [], $media ?? []);
        $with = $story ? [] : array_values(array_map('strval', (array) ($configuration['collaborators'] ?? [])));
        $place = $story ? null : ($configuration['location_id'] ?? null);

        return $tags === [] && $with === [] && ! is_string($place) ? null
            : ['user_tags' => $tags, 'collaborators' => $with, 'location_id' => is_string($place) ? $place : null];
    }

    /**
     * The relay's `instagram` block (Outstand's names). A story takes tags only.
     *
     * @param  array<string, mixed>  $configuration
     * @param  array<int, array<string, mixed>>  $media
     * @return array<string, mixed>
     */
    public static function forOutstand(array $configuration, array $media, bool $story): array
    {
        $out = [];
        $media = array_values($media);
        foreach (self::sendable($configuration, $media) as $tag) {
            $out['userTags'][] = ['username' => $tag['username']]
                + ($tag['x'] === null ? [] : ['x' => $tag['x'], 'y' => $tag['y']])
                + (count($media) > 1 ? ['mediaIndex' => $tag['media_index']] : []);
        }
        if (! $story && ! empty($configuration['collaborators'])) {
            $out['collaborators'] = array_values((array) $configuration['collaborators']);
        }
        if (! $story && is_string($configuration['location_id'] ?? null) && $configuration['location_id'] !== '') {
            $out['locationId'] = $configuration['location_id'];
        }

        return $out;
    }

    /**
     * The relay takes one `instagram` block for the whole post, so Instagram
     * accounts sent together must carry the same people and place.
     *
     * @param  list<array<string, mixed>>  $configurations  the post's Instagram accounts
     */
    public static function differ(array $configurations): bool
    {
        $seen = array_map(function (array $c): string {
            $own = array_filter(array_intersect_key($c, array_flip(self::KEYS)), fn ($v) => $v !== null && $v !== [] && $v !== '');
            ksort($own);

            return (string) json_encode($own);
        }, $configurations);

        return count(array_unique($seen)) > 1;
    }

    /**
     * The tags Instagram takes: none on a video inside a carousel.
     *
     * @param  array<string, mixed>  $configuration
     * @param  array<int, array<string, mixed>>  $media
     * @return list<array{username: string, media_index: int, x: float|null, y: float|null}>
     */
    private static function sendable(array $configuration, array $media): array
    {
        return array_values(array_filter(self::tags($configuration, $media), fn (array $t): bool => $t['x'] !== null || count($media) <= 1));
    }

    /**
     * Tags whose picture is still on the post, with where it is now.
     *
     * @param  array<string, mixed>  $configuration
     * @param  array<int, array<string, mixed>>  $media
     * @return list<array{username: string, media_index: int, x: float|null, y: float|null}>
     */
    private static function tags(array $configuration, array $media): array
    {
        $at = [];
        foreach (array_values($media) as $i => $m) {
            $at[self::key($m)] ??= $i;
        }
        $out = [];
        foreach ((array) ($configuration['user_tags'] ?? []) as $tag) {
            $i = $at[(string) ($tag['media'] ?? '')] ?? null;
            if ($i !== null) {
                $out[] = ['username' => (string) $tag['username'], 'media_index' => $i,
                    'x' => isset($tag['x']) ? (float) $tag['x'] : null, 'y' => isset($tag['y']) ? (float) $tag['y'] : null];
            }
        }

        return $out;
    }

    /**
     * A picture's address without the signature, which changes.
     *
     * @param  array<string, mixed>  $media
     */
    private static function key(array $media): string
    {
        $url = (string) ($media['url'] ?? '');

        return MediaLinks::fileUlid($url) ?? explode('?', $url, 2)[0];
    }

    private static function name(string $name): string
    {
        return mb_strtolower(ltrim(trim($name), '@'));
    }
}
