<?php

namespace App\Support;

use App\Models\ClientLabel;
use App\Models\SocialApprovalLink;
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
 * On a client's own plan that client's two count; on any other link, the two of
 * a client who has two on the post's accounts, so a yes by one of them
 * elsewhere still waits for the other. Somebody else the owner picked for a
 * post, another client on the same account, and the owner in the app, decide as
 * before.
 */
final class TwoYes
{
    /** The client whose two approvers decide on this post here; null when one is enough. */
    private static function label(SocialPost $post, SocialApprovalLink $link): ?ClientLabel
    {
        $own = $link->kind === SocialApprovalLink::KIND_LABEL ? $link->clientLabel : null;

        return $own !== null && self::pair($own) !== null ? $own
            : SharePlan::askingLabels($post)->first(fn (ClientLabel $l) => self::pair($l) !== null);
    }

    /** @return array{0: string, 1: string}|null the two addresses, lower-cased */
    private static function pair(?ClientLabel $label): ?array
    {
        $one = mb_strtolower(trim((string) $label?->approver_email));
        $two = mb_strtolower(trim((string) $label?->second_approver_email));

        return $one === '' || $two === '' || $one === $two ? null : [$one, $two];
    }

    /** Would this person's yes only be the first of two? */
    public static function firstOfTwo(SocialPost $post, SocialApprovalLink $link, User $approver): bool
    {
        $email = mb_strtolower(trim($approver->email));
        $first = self::yes($post);

        return in_array($email, self::pair(self::label($post, $link)) ?? [], true) && ($first === null || $first['email'] === $email);
    }

    /** Does this person's yes still complete it: one is enough, or the other one's yes stands? */
    public static function completes(SocialPost $post, SocialApprovalLink $link, User $approver): bool
    {
        $email = mb_strtolower(trim($approver->email));
        $first = self::yes($post);

        return ! in_array($email, self::pair(self::label($post, $link)) ?? [], true) || ($first !== null && $first['email'] !== $email);
    }

    /**
     * Take this person's yes. Null: it completes the approval (or only one is
     * needed); otherwise it is kept, and the post waits for the other one.
     *
     * @return array{label: int, email: string, name: string, at: string}|null
     */
    public static function take(SocialPost $post, SocialApprovalLink $link, User $approver, string $name): ?array
    {
        $label = self::label($post, $link);
        $pair = self::pair($label);
        $email = mb_strtolower(trim($approver->email));
        if ($pair === null || ! in_array($email, $pair, true)) {
            return null;
        }

        return DB::transaction(function () use ($post, $label, $pair, $email, $name): ?array {
            $first = SocialPost::query()->whereKey($post->id)->lockForUpdate()->first(['id', 'first_yes'])?->first_yes;
            if ($first !== null && $first['label'] === $label->id && in_array($first['email'], $pair, true)) {
                return $first['email'] === $email ? $first : null;
            }
            $yes = ['label' => $label->id, 'email' => $email, 'name' => $name, 'at' => CarbonImmutable::now()->toIso8601String()];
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

    /** @return array{label: int, email: string, name: string, at: string}|null */
    private static function yes(SocialPost $post): ?array
    {
        // A post built in memory may not carry the column yet.
        $yes = isset($post->getAttributes()['first_yes']) ? $post->first_yes : null;
        // It counts while that client still has these two: with one approver, or another one, it is asked again.
        $pair = $yes === null ? null : self::pair(ClientLabel::query()->find($yes['label']));

        return $pair !== null && in_array($yes['email'], $pair, true) ? $yes : null;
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
