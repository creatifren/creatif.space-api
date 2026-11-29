<?php

namespace App\Enums;

/**
 * The three switches on Settings → Notifications, plus the always-on set.
 * Every switchable type has a notification that actually raises it.
 */
enum NotificationType: string
{
    case SpaceOpened = 'space.opened';
    case SocialPostFailed = 'social.post.failed';
    // A client approved or asked for changes on an approval link (RF-043).
    case SocialPostDecision = 'social.post.decision';
    case ProductNews = 'product.news';
    // Monday 08:00 local: last week's posts, waiting approvals, failures (email only).
    case WeeklyDigest = 'digest.weekly';
    // New DMs and comments in the Inbox — bell only, batched (InboxNotifier).
    // Not on the Settings screen yet: see the open question in the PR.
    case InboxActivity = 'inbox.activity';

    // Money. Deliberately absent from the Settings screen: "your
    // subscription lapses in 7 days" is not a preference, and neither is
    // "someone paid you". Silencing either would mean losing track of money
    // without being told. See switchable().
    case BillingReminder = 'billing.reminder';
    case BillingFailed = 'billing.failed';

    // Storage nearly/completely full is not a preference either: silencing
    // it would mean client uploads start bouncing without a word.
    case StorageQuota = 'storage.quota';

    // Credits under 20% of the plan's Monthly Credits (prototype v9.1, P10):
    // scheduled posts stop when they run out — money, not a preference.
    case CreditsLow = 'credits.low';

    // v10.5: a post's Auto DM paused because Credits ran out — money, bell only.
    case AutoDmPaused = 'auto_dm.paused';

    // 29 Nov 2026: after a downgrade, scheduled posts further out than the
    // plan now reaches won't go (NotifyPostsBeyondPlan). Plan, not a preference.
    case PostsBeyondPlan = 'social.posts.beyond_plan';

    // v10.8: a monthly report went to a client — bell only.
    case ClientReportSent = 'report.sent';

    /**
     * The types a user may switch off — what Settings → Notifications shows.
     *
     * @return list<self>
     */
    public static function switchable(): array
    {
        return [
            self::SpaceOpened,
            self::SocialPostFailed,
            self::SocialPostDecision,
            self::ProductNews,
            self::WeeklyDigest,
        ];
    }
}
