<?php

namespace App\Support;

use App\Enums\NotificationType;
use App\Enums\SocialPostStatus;
use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\ConnectChannelNudge;
use App\Notifications\FirstPostNudge;
use App\Notifications\WelcomeEmail;
use App\Services\Analytics;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mime\Email;

/**
 * The owner's onboarding emails, each at most once per account ever. The two
 * reminders go out only while services.onboarding.reminders is on.
 *
 *  - Welcome (WelcomeEmail): when a creator's account is ready — a new
 *    Google account, or an email signup once its address is verified. Not
 *    for someone who signed in only to answer an approval or a content plan
 *    (they came for /a/… or /plan/…, or by the approver email link): they
 *    are a client, not a creator. Account email, so it is always sent.
 *  - Connect nudge (ConnectChannelNudge): 24 hours after the welcome went
 *    out, if still no channel is connected. Respects the product.news
 *    email preference, which the email's own stop link turns off. Never for internal accounts or
 *    accounts that are not active.
 *  - First post (FirstPostNudge): day 4, an account is connected but nothing
 *    was ever scheduled or published. Same exclusions as the connect nudge.
 *
 * "Once" is a column set in one conditional UPDATE before the email is
 * queued (users.welcome_sent_at / connect_nudge_sent_at), so a retried
 * request or an overlapping scheduler run can never send it twice.
 */
final class Onboarding
{
    /** The nudge goes out this long after signing up… */
    public const NUDGE_AFTER_HOURS = 24;

    /** …and not for accounts older than this (no backlog of stale nudges after a deploy or an outage). */
    public const NUDGE_UNTIL_HOURS = 72;

    /** The first-post email: day 4, until day 7. */
    public const FIRST_POST_AFTER_HOURS = 96;

    public const FIRST_POST_UNTIL_HOURS = 168;

    /** A sign-in that was on its way to one of these was a client answering, not a creator signing up. */
    private const CLIENT_PATHS = ['/a/', '/plan/'];

    public static function isClientLanding(mixed $next): bool
    {
        if (! is_string($next) || $next === '') {
            return false;
        }

        foreach (self::CLIENT_PATHS as $prefix) {
            if (str_starts_with($next, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** Send the welcome email unless this account already had it. */
    public static function welcome(User $user): void
    {
        if (! self::claim($user, 'welcome_sent_at')) {
            return;
        }

        $user->notify(new WelcomeEmail);
    }

    /**
     * The nudge for one account, if it is due. Returns whether it was sent.
     */
    public static function nudge(User $user, ?CarbonImmutable $now = null): bool
    {
        if (! self::due($user, 'connect_nudge_sent_at', self::NUDGE_AFTER_HOURS, self::NUDGE_UNTIL_HOURS, $now)
            || $user->socialAccounts()->notSample()->exists()
            || ! self::claim($user, 'connect_nudge_sent_at')) {
            return false;
        }

        $user->notify(new ConnectChannelNudge);

        return true;
    }

    /** The first-post email for one account, if it is due. Returns whether it was sent. */
    public static function firstPost(User $user, ?CarbonImmutable $now = null): bool
    {
        if (! self::due($user, 'first_post_nudge_sent_at', self::FIRST_POST_AFTER_HOURS, self::FIRST_POST_UNTIL_HOURS, $now)
            || ! $user->socialAccounts()->notSample()->exists()
            || $user->socialPosts()->real()->where('status', '!=', SocialPostStatus::Draft)->exists()
            || ! self::claim($user, 'first_post_nudge_sent_at')) {
            return false;
        }

        $user->notify(new FirstPostNudge);

        return true;
    }

    /** The link in both reminders that stops them, without signing in. */
    public static function stopUrl(User $user): string
    {
        return URL::signedRoute('reminders.stop', ['user' => $user->ulid]);
    }

    public static function stopReminders(User $user): void
    {
        $user->notificationPreferences()->updateOrCreate(['type' => NotificationType::ProductNews->value], ['email_enabled' => false]);
    }

    /** The last line of both reminders, and the mail app's own unsubscribe button. */
    public static function withStop(MailMessage $mail, User $user): MailMessage
    {
        $url = self::stopUrl($user);

        return $mail
            ->line('This is a reminder for new accounts. [Stop reminder emails]('.$url.')')
            ->withSymfonyMessage(function (Email $message) use ($url): void {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$url.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
    }

    /** What both reminders ask first: active, a creator, not ours, wants them, not sent, the right age. */
    private static function due(User $user, string $column, int $after, int $until, ?CarbonImmutable $now): bool
    {
        $now ??= CarbonImmutable::now();
        // A model just made in memory (create()) does not carry the columns
        // left to their database defaults, status among them: read the row.
        if (! array_key_exists('status', $user->getAttributes())) {
            $user->refresh();
        }
        $attributes = $user->getAttributes();
        $created = $user->created_at;

        return ($attributes[$column] ?? null) === null
            && ($attributes['welcome_sent_at'] ?? null) !== null
            && $user->status === UserStatus::Active
            && ! Analytics::skipsLifecycleEmail($user)
            && $user->wants(NotificationType::ProductNews, 'email')
            && $created !== null
            && $created->lessThanOrEqualTo($now->subHours($after))
            && $created->greaterThanOrEqualTo($now->subHours($until));
    }

    /** Mark $column for $user if it is still empty; true only for the one call that marked it. */
    private static function claim(User $user, string $column): bool
    {
        $now = now();
        $claimed = User::query()->whereKey($user->getKey())->whereNull($column)->update([$column => $now]) === 1;
        if ($claimed) {
            $user->forceFill([$column => $now])->syncOriginalAttribute($column);
        }

        return $claimed;
    }
}
