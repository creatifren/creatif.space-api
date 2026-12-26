# Monitoring: what runs by itself, and who says so when it stops

A job that **fails** shows up in `failed_jobs`, the error tracker and the morning mail (`ops:daily-digest`).
A job that **stops running** shows up here (25 Dec 2026):

| What stops | Who notices | How fast |
|---|---|---|
| One scheduled job (stuck lock, gone from the schedule, keeps failing) | `ops:jobs-watch`, from the scheduler | below |
| The queue worker | `ops:jobs-watch`: the jobs that run every few minutes go quiet first, the hourly ones after two hours, the daily ones after their next time | 30 to 45 minutes |
| The scheduler (cron) | the web side: a fresh `GET /api/v1/health` sees a tick older than 15 minutes (`SchedulerWatch`) | 15 minutes plus the next visitor |
| The database copy | `db:backup` mails a failure, `ops:daily-digest` one older than 36 hours | the same or next day |
| The whole server | **nobody on this server can.** Needs a check from outside (`/api/v1/health`) | not covered |

All mails go to `OPS_ALERT_EMAIL`, not through the queue. One job mails at most once a day, a stopped scheduler once in 6 hours; a mail that could not be sent is tried again.
After a stop of 25 minutes or more (server restart) the check waits 75 minutes, so a restart is not an alarm.

**When is a job quiet?** Its last good run is older than two missed runs plus 15 minutes (at least 30 minutes). Daily and
rarer: the run due two hours ago did not finish well. The rule comes from the job's own cron line (`App\Support\JobWatch`),
so a new job is watched without setup. Add it to the list below; `JobWatchTest` fails when it is missing.

A run that was killed keeps its lock for 10 minutes (commands up to 55), not Laravel's default of a day.

By hand: `php artisan ops:jobs-watch` prints the quiet ones, `php artisan schedule:list` prints the schedule.

## The jobs

| Job | When (WIB, `APP_TIMEZONE`; Maldives is 2 hours earlier) | What stops if it stops |
|---|---|---|
| `scheduler:heartbeat` | every minute | the pulse in `/api/v1/health` (watched from the web side) |
| `RetryRateLimitedPublishes` | every minute | posts a network asked us to send later stay unsent |
| `FailUnconfirmedPublishes` | every minute, and 22:10 (90 days back) | a post without an answer stays "sending", its Credits are not given back |
| `VerifyChannels` | every minute | a broken connection is found only at the next post |
| `SendApprovedHeldPosts` | every 5 minutes | **approved posts more than 30 days ahead do not go out** |
| `ExpireUnapprovedPosts` | every 5 minutes | a post not approved in time keeps waiting, the owner hears nothing |
| `NotifyMissedPosts` | every 5 minutes | no "Post missed" email |
| `SendSharePlanMails` | every 5 minutes | clients get no invite, new posts or reminder email |
| `health:selfcheck` | every 5 minutes | no warning when database, queue or storage fails (its failure counts as quiet, so it mails) |
| `RefreshTikTokPngMedia` | every 10 minutes | old PNG posts for TikTok (remove after 20 Jan 2027) |
| `SendContentPlanReminders` | every 15 minutes | no 24-hour reminder to the approver |
| `ops:jobs-watch` | every 15 minutes | this alarm (not watched itself) |
| `SyncInboxes` | hourly | inbox messages a webhook missed |
| `PruneStaleUploads` | hourly | half-finished uploads pile up |
| `PruneAccountExports` | hourly | account exports stay after their link expired |
| `SendClientReports` | hourly, :02 | client report emails |
| `SendMorningSummaries` | hourly, :03 | the 08:00 push with what needs the owner today |
| `ops:accounts-alert` | hourly, :17 | the mail at 80 and 900 connected accounts |
| `SendConnectNudges` | hourly, :25, only with `ONBOARDING_REMINDERS` | the two reminder emails for new accounts |
| `db:backup` | hourly, :40, makes one a day (production) | the copy of the database outside the server |
| `PurgeTrashedFiles` | hourly, :45 | deleted files stay after 30 days |
| `SnapshotFollowerCounts` | 00:20 | the follower chart gets a gap |
| `ApplyMediaRetention` | 01:48 | old media stays |
| `PruneSpaceArchives` | 01:50 | old ZIPs stay |
| `PruneInsightReports` | 01:52 | old PDF reports stay |
| `BackfillFileChecksums` | 01:55 | nothing visible |
| `AggregateSpaceStats` | 02:10 | yesterday is missing from the charts |
| `PruneSpaceEvents` | 02:40 | visit events kept over 90 days (privacy page) |
| `PruneActivityLog` | 02:45 | activity kept over 90 days |
| `PruneMcpAuditLogs` | 02:50 | MCP logs kept over 90 days (privacy page) |
| `ReleaseCommissions` | 02:55 | affiliate commission stays on hold |
| `ExpireSubscriptions` | 03:00 | **an unpaid plan keeps running after its grace** |
| `approvals:count-unasked` | 03:10 | the count of posts that skipped a client |
| `accounts:purge-deleted` | 03:25 | deleted accounts stay after 30 days (privacy page) |
| `inbox:purge-disconnected` | 03:30 | messages of disconnected accounts stay |
| `RenewMonthlyCredits` | 03:40 | nothing at once: a send or a look at the balance renews too |
| `ops:daily-digest` | 06:20 | the morning mail about failures |
| `NotifyKeptFilesDowngrade` | 09:10 | no notice before a downgraded account's files go |
| `NotifyPostsBeyondPlan` | 09:20 | no notice about posts further ahead than the plan |
| `SendMonthlyInsightReports` | 1st of the month, 09:00 | the monthly Insight email |

On the server, outside this app: the deploy timer (`cs-deploy.timer`), and the website's daily blog deploy.
