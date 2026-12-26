<?php

use App\Jobs\AggregateSpaceStats;
use App\Jobs\ApplyMediaRetention;
use App\Jobs\BackfillFileChecksums;
use App\Jobs\ExpireSubscriptions;
use App\Jobs\ExpireUnapprovedPosts;
use App\Jobs\FailUnconfirmedPublishes;
use App\Jobs\NotifyKeptFilesDowngrade;
use App\Jobs\NotifyMissedPosts;
use App\Jobs\NotifyPostsBeyondPlan;
use App\Jobs\PruneAccountExports;
use App\Jobs\PruneActivityLog;
use App\Jobs\PruneInsightReports;
use App\Jobs\PruneMcpAuditLogs;
use App\Jobs\PruneSpaceArchives;
use App\Jobs\PruneSpaceEvents;
use App\Jobs\PruneStaleUploads;
use App\Jobs\PurgeTrashedFiles;
use App\Jobs\RefreshTikTokPngMedia;
use App\Jobs\ReleaseCommissions;
use App\Jobs\RenewMonthlyCredits;
use App\Jobs\RetryRateLimitedPublishes;
use App\Jobs\SendApprovedHeldPosts;
use App\Jobs\SendClientReports;
use App\Jobs\SendConnectNudges;
use App\Jobs\SendContentPlanReminders;
use App\Jobs\SendMonthlyInsightReports;
use App\Jobs\SendMorningSummaries;
use App\Jobs\SendSharePlanMails;
use App\Jobs\SnapshotFollowerCounts;
use App\Jobs\SyncInboxes;
use App\Jobs\VerifyChannels;
use App\Support\SchedulerHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * How long a run that was killed (deploy, restart) may keep its lock. Laravel's
 * default is a day: one kill at the wrong second and the job is silently
 * skipped until tomorrow, RetryRateLimitedPublishes and SendApprovedHeldPosts
 * included. A job only goes on the queue here, which takes milliseconds;
 * the commands run here themselves, so they keep an hour.
 */
$lock = 10;

/*
 * Billing runs before anyone is awake: a plan that lapsed overnight should
 * already say so by the time its owner opens the dashboard.
 */
Schedule::job(new ExpireSubscriptions)->dailyAt('03:00');

// Storage rent (RenewCredits, 1st at 03:20) was removed in Media v2.

/*
 * Monthly Credits: each owner's cycle turns on their own day (sign-up or
 * subscription start), so every day — after billing has settled plans,
 * before anyone is sending.
 */
Schedule::job(new RenewMonthlyCredits)->dailyAt('03:40');

/*
 * Yesterday's traffic becomes today's chart. Runs before billing so a slow
 * aggregation cannot delay the thing that decides who is on which plan.
 * The job re-does today as well as yesterday, so a night the queue was down
 * heals itself rather than leaving a permanent gap.
 */
Schedule::job(new AggregateSpaceStats)->dailyAt('02:10');

// Raw events are kept 90 days; the aggregate above is what survives.
Schedule::job(new PruneSpaceEvents)->dailyAt('02:40');

// The activity ledger keeps the same 90 days as the events above.
Schedule::job(new PruneActivityLog)->dailyAt('02:45');

// MCP audit logs: mcp.audit_retention_days (90), as the privacy page says.
Schedule::job(new PruneMcpAuditLogs)->dailyAt('02:50');

/*
 * Commission that has finished its holding period becomes a balance. Runs
 * after the analytics sweeps and before billing, so a day's releases are
 * already visible by the time anyone looks.
 */
Schedule::job(new ReleaseCommissions)->dailyAt('02:55');

/*
 * Uploads that were presigned but never completed leave pending rows (and
 * possibly orphaned R2 objects). Hourly, so dead rows and objects do not
 * pile up for a day; the quota already stops counting them once the
 * 15-minute presign window has passed (PlanQuota::storageUsed).
 */
Schedule::job(new PruneStaleUploads)->hourly();

/*
 * The Trash empties itself 30 days after deletion. After the stale-upload
 * prune, so a file that was both pending and trashed is already gone by
 * the time this looks.
 */
// Hourly: a file at "0 days left" goes within the hour, not up to a day later (QA-FILE-014).
Schedule::job(new PurgeTrashedFiles)->hourlyAt(45)->withoutOverlapping($lock);

/*
 * Media v2 retention: post media past its rule (MediaRetention). After the
 * Trash purge, before the archives. MEDIA_RETENTION_MODE=report (default)
 * only logs what it would delete; delete deletes.
 */
Schedule::job(new ApplyMediaRetention)->dailyAt('01:48')->withoutOverlapping($lock);

/*
 * Downgrade notices: 7 days and 1 day before a downgraded account's kept
 * files go (MEDIA_DOWNGRADE_NOTICES=report logs only; send emails). In the
 * morning, when people read mail.
 */
Schedule::job(new NotifyKeptFilesDowngrade)->dailyAt('09:10');

/*
 * After a downgrade: scheduled posts further out than the plan now reaches
 * (Free: 7 days) — the owner hears it once a week while it lasts. They are
 * refused, uncharged, at send time (SendApprovedHeldPosts::beyondPlan).
 */
Schedule::job(new NotifyPostsBeyondPlan)->dailyAt('09:20');

/*
 * Built "Download all" archives live 24 hours. Without this every press
 * ever made stays in the bucket, billed monthly, for a zip nobody will
 * open again.
 */
Schedule::job(new PruneSpaceArchives)->dailyAt('01:50');

/*
 * Insight PDF reports live 24 hours, like the archives above.
 */
Schedule::job(new PruneInsightReports)->dailyAt('01:52');

/*
 * One follower count a day per account: the relay only knows "now", and an
 * Insight report needs where a period started. Goes through the ordinary
 * per-account refresh, so its 6-hour guard and the X skip still hold.
 */
Schedule::job(new SnapshotFollowerCounts)->dailyAt('00:20');

/*
 * Fills in checksums for files stored before the upload path recorded one.
 * Bounded per run, so it drains over several nights rather than holding
 * the queue; once every row has one this is a single indexed query that
 * finds nothing.
 */
Schedule::job(new BackfillFileChecksums)->dailyAt('01:55');

/*
 * The Inbox's safety net: webhooks are the live path, this backfills what
 * they missed, for accounts whose Inbox has been opened. Hourly, and each
 * account's job backs off on its own when Outstand rate-limits.
 */
Schedule::job(new SyncInboxes)->hourly();

/*
 * Destinations a platform rate-limited wait with a retry_at instead of
 * failing on the spot; every minute, the ones whose wait is over go again.
 */
Schedule::job(new RetryRateLimitedPublishes)->everyMinute()->withoutOverlapping($lock);

/*
 * Channel health: a live read-only check of each connected channel right
 * after it connects and once a day after that, a few per minute so the
 * round spreads over the day. A failed check emails the owner once.
 */
Schedule::job(new VerifyChannels)->everyMinute()->withoutOverlapping($lock);

/*
 * Posts a client approved while their slot was past the relay's scheduling
 * horizon wait approved; each goes to the relay once its slot is inside it.
 */
Schedule::job(new SendApprovedHeldPosts)->everyFiveMinutes()->withoutOverlapping($lock);

/*
 * v1.32 "Not approved in time": a post still waiting past its deadline
 * (Share plan answer_hours, else its time) does not go out — Failed, owner told.
 */
Schedule::job(new ExpireUnapprovedPosts)->everyFiveMinutes()->withoutOverlapping($lock);

/*
 * v1.32 emails to Share plan approvers: invite once, new posts about 15
 * minutes after they were added, one deadline reminder per post.
 */
Schedule::job(new SendSharePlanMails)->everyFiveMinutes()->withoutOverlapping($lock);

/*
 * The morning ops mail: failed jobs and failed publishes in the last 24h,
 * to services.ops.alert_email — only when there were any.
 */
Schedule::command('ops:daily-digest')->dailyAt('06:20');

/*
 * Owner alert: connected social accounts reach 80, then 900 (Outstand plan
 * size). One mail per step.
 */
Schedule::command('ops:accounts-alert')->hourlyAt(17)->withoutOverlapping(55);

/*
 * A copy of the database off the server, once a day: asked every hour, made
 * when the last good one is 23 hours old, so a failed one is tried again.
 */
if (app()->environment('production')) {
    // 55 minutes: a killed run must not hold the lock for a day.
    Schedule::command('db:backup --if-older=23')->hourlyAt(40)->withoutOverlapping(55);
}

/*
 * Accounts whose deletion grace period (30 days) has passed are purged.
 */
Schedule::command('accounts:purge-deleted')->dailyAt('03:25')->withoutOverlapping(55);

/*
 * Engage data of disconnected channels (P1 privacy): deleted at disconnect;
 * this sweeps up anything a bulk update or a racing webhook left behind.
 */
Schedule::command('inbox:purge-disconnected')->dailyAt('03:30')->withoutOverlapping(55);

/*
 * The same db / queue / storage checks as GET /api/v1/health; a failure is
 * logged as a warning (health.selfcheck_failed) naming the failed checks.
 */
Schedule::command('health:selfcheck')->everyFiveMinutes()->withoutOverlapping($lock);

// The morning summary on the phone: 08:00 in each person's own timezone, once a day.
Schedule::job(new SendMorningSummaries)->hourlyAt(3)->withoutOverlapping($lock);

// Scheduled jobs that have gone quiet: one mail, each job once a day (docs/monitoring.md).
Schedule::command('ops:jobs-watch')->everyFifteenMinutes()->withoutOverlapping(14);

// The scheduler's pulse: GET /api/v1/health reports it as scheduler_last_tick.
Schedule::call(new SchedulerHeartbeat)->everyMinute()->name('scheduler:heartbeat');

/*
 * The monthly Insight email: on the 1st at 09:00 workspace time (the app's
 * timezone), last month's one-page PDF to every Pro / Max owner who
 * switched it on in Settings → Insight.
 */
Schedule::job(new SendMonthlyInsightReports)->monthlyOn(1, '09:00')->timezone(config('app.timezone'));
// v7 Report emails: each owner's clients, on the owner's day and hour.
Schedule::job(new SendClientReports)->hourlyAt(2);

/*
 * Content Plan reminders: one email to the approver when posts still wait
 * and the first goes out within 24 hours (once per link, opt-out per link).
 * Every 15 minutes, so the email lands close to the 24-hour mark.
 */
Schedule::job(new SendContentPlanReminders)->everyFifteenMinutes()->withoutOverlapping($lock);

// Account exports: the ZIP goes once its 24-hour link has expired.
Schedule::job(new PruneAccountExports)->hourly();

// v10.8 (Rizal 21 Nov 2026): email only what needs action — the weekly
// digest (SendWeeklyDigests) and the day-2 "connect your first channel"
// email (SendConnectNudges) are no longer scheduled. Today shows both.
// 25 Dec 2026: the reminders for new accounts can come back, day 1 and day 4,
// but only when ONBOARDING_REMINDERS is on (off by default).
if (config('services.onboarding.reminders')) {
    Schedule::job(new SendConnectNudges)->hourlyAt(25)->withoutOverlapping($lock);
}

// A scheduled post whose time passed 30 minutes ago and has not gone out:
// one "Post missed" email per post, on the publish_failed switch.
Schedule::job(new NotifyMissedPosts)->everyFiveMinutes()->withoutOverlapping($lock);

// A sent post still pending 5 minutes after it was due (relay took it but
// never said published or failed): cancelled at the relay if nothing went
// out, then failed with a reason and refunded — never left silent.
Schedule::job(new FailUnconfirmedPublishes)->everyMinute()->withoutOverlapping($lock);
// Once a day the same check looks back 90 days, so a destination that fell out
// of the 24-hour window while still pending is settled too (20 Dec 2026).
Schedule::job(new FailUnconfirmedPublishes(FailUnconfirmedPublishes::WIDE_LOOKBACK_HOURS))->dailyAt('22:10')->withoutOverlapping($lock);

/*
 * Posts handed to the relay before 20 Dec 2026 with PNG photos for TikTok:
 * their media goes again as JPEG, once each. Remove after 20 Jan 2027.
 */
Schedule::job(new RefreshTikTokPngMedia)->everyTenMinutes()->withoutOverlapping($lock);

// Scheduled posts that skip the client who approves first: counted, never changed (24 Dec 2026).
Schedule::command('approvals:count-unasked')->dailyAt('03:10')->withoutOverlapping(55);
