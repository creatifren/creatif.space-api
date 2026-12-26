<?php

namespace App\Support;

use App\Models\SocialPost;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A client where two people both have to approve (Rizal 26 Dec 2026): the
 * label's approver and its second approver, in any order. The first yes is
 * kept on the post (`first_yes`); the post is approved with the other one. A
 * change of the post, or a request for changes, starts it over (SocialPost,
 * SocialPostTarget).
 *
 * It follows the post, not the link: a yes through another link by one of the
 * two still waits for the other. Somebody else the owner picked for a post, and
 * the owner in the app, decide as before.
 */
final class TwoYes
{
    /** @return array{0: string, 1: string}|null the two addresses, lower-cased */
    public static function pair(SocialPost $post): ?array
    {
        $label = SharePlan::askingLabel($post);
        $one = mb_strtolower(trim((string) $label?->approver_email));
        $two = mb_strtolower(trim((string) $label?->second_approver_email));

        return $one === '' || $two === '' || $one === $two ? null : [$one, $two];
    }

    /**
     * Take this person's yes. Null: it completes the approval (or only one is
     * needed); otherwise it is kept, and the post waits for the other one.
     *
     * @return array{email: string, name: string, at: string}|null
     */
    public static function take(SocialPost $post, User $approver, string $name): ?array
    {
        $pair = self::pair($post);
        $email = mb_strtolower(trim($approver->email));
        if ($pair === null || ! in_array($email, $pair, true)) {
            return null;
        }

        return DB::transaction(function () use ($post, $pair, $email, $name): ?array {
            $first = SocialPost::query()->whereKey($post->id)->lockForUpdate()->first(['id', 'first_yes'])?->first_yes;
            if ($first !== null && in_array($first['email'], $pair, true)) {
                return $first['email'] === $email ? $first : null;
            }
            $yes = ['email' => $email, 'name' => $name, 'at' => CarbonImmutable::now()->toIso8601String()];
            SocialPost::query()->whereKey($post->id)->update(['first_yes' => json_encode($yes)]);
            $post->setAttribute('first_yes', $yes)->syncOriginalAttribute('first_yes');

            return $yes;
        });
    }

    /** Is the kept yes this person's? */
    public static function gave(SocialPost $post, ?User $user): bool
    {
        return $user !== null && (self::yes($post)['email'] ?? null) === mb_strtolower(trim($user->email));
    }

    /** @return array{email: string, name: string, at: string}|null */
    private static function yes(SocialPost $post): ?array
    {
        // A post built in memory may not carry the column yet.
        return isset($post->getAttributes()['first_yes']) ? $post->first_yes : null;
    }

    public static function forget(SocialPost $post): void
    {
        SocialPost::query()->whereKey($post->id)->update(['first_yes' => null]);
        $post->setAttribute('first_yes', null)->syncOriginalAttribute('first_yes');
    }

    /** @return array{name: string, at: string, mine: bool}|null */
    public static function shown(SocialPost $post, ?User $viewer): ?array
    {
        $yes = self::yes($post);

        return $yes === null || ! $post->held() ? null : ['name' => (string) $yes['name'], 'at' => (string) $yes['at'], 'mine' => self::gave($post, $viewer)];
    }
}
