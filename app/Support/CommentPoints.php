<?php

namespace App\Support;

use App\Models\SocialPost;

/**
 * "Make this bigger", tapped on the picture (Rizal 26 Dec 2026). A point is a
 * file of the post, a place on it in percent of the whole picture, and a few
 * words. The words also go into the comment's body, numbered, so the email,
 * the audit and a connected AI read them without a picture.
 */
final class CommentPoints
{
    public const MAX = 10;

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'points' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX, 'prohibited_unless:decision,revise'],
            'points.*' => ['array'],
            'points.*.slide' => ['required', 'integer', 'min:0', 'max:50'],
            'points.*.x' => ['required', 'numeric', 'between:0,100'],
            'points.*.y' => ['required', 'numeric', 'between:0,100'],
            'points.*.text' => ['required', 'string', 'max:300'],
        ];
    }

    /**
     * As stored. A point on a file the post no longer has is kept as words only.
     *
     * @param  array<int, array<string, mixed>>|null  $points
     * @return list<array{slide: int, x: float, y: float, text: string, file: string|null}>|null
     */
    public static function clean(?array $points, SocialPost $post): ?array
    {
        $out = [];
        foreach ($points ?? [] as $p) {
            $text = trim((string) preg_replace('/\s+/u', ' ', (string) $p['text']));
            if ($text === '') {
                continue;
            }
            $out[] = [
                'slide' => (int) $p['slide'],
                'x' => round((float) $p['x'], 2),
                'y' => round((float) $p['y'], 2),
                'text' => $text,
                'file' => self::file($post, (int) $p['slide']),
            ];
        }

        return $out === [] ? null : $out;
    }

    /**
     * The comment in words: what was typed, then each point, numbered.
     *
     * @param  list<array{slide: int, text: string}>|null  $points
     */
    public static function body(?string $reason, ?array $points, SocialPost $post): string
    {
        $many = count($post->media ?? []) > 1;
        $lines = [];
        foreach ($points ?? [] as $i => $p) {
            $lines[] = ($i + 1).'. '.$p['text'].($many ? ' (photo '.($p['slide'] + 1).')' : '');
        }

        return trim(trim((string) $reason)."\n".implode("\n", $lines));
    }

    /**
     * The same places? The words are compared in the body.
     *
     * @param  list<array<string, mixed>>|null  $a
     * @param  list<array<string, mixed>>|null  $b
     */
    public static function samePlaces(?array $a, ?array $b): bool
    {
        $places = fn (?array $points) => array_map(fn (array $p) => [(int) $p['slide'], (float) $p['x'], (float) $p['y']], $points ?? []);

        return $places($a) === $places($b);
    }

    /**
     * As shown. `current` = that picture is still on the post, so the number
     * can be drawn on it; after the picture is replaced it is a list of words.
     *
     * @param  list<array<string, mixed>>|null  $points
     * @return list<array{slide: int, x: float, y: float, text: string, current: bool}>
     */
    public static function shown(?array $points, ?SocialPost $post): array
    {
        return array_map(fn (array $p) => [
            'slide' => (int) $p['slide'], 'x' => (float) $p['x'], 'y' => (float) $p['y'], 'text' => (string) $p['text'],
            'current' => $post !== null && ($p['file'] ?? null) !== null && $p['file'] === self::file($post, (int) $p['slide']),
        ], $points ?? []);
    }

    /** One file of the post, without the part of its address that is signed again each time. */
    private static function file(SocialPost $post, int $slide): ?string
    {
        $url = $post->media[$slide]['url'] ?? null;

        return is_string($url) && $url !== '' ? sha1(explode('?', $url)[0]) : null;
    }
}
