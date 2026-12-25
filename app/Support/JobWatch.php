<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Which scheduled jobs have gone quiet (docs/monitoring.md). failed_jobs and
 * the daily digest show a job that failed; nothing showed one that stopped
 * running: a lock left behind, a dead worker, a line that fell out of the
 * schedule. Each scheduled job leaves the time it last finished well, and
 * `ops:jobs-watch` compares that with its own cron line.
 */
class JobWatch
{
    private const OK = 'job-watch:ok:';

    /** The heartbeat is watched from the outside (SchedulerWatch), and the watcher cannot watch itself. */
    private const SKIP = ['scheduler:heartbeat', 'ops:jobs-watch'];

    /** @var array<string, true>|null queued jobs on the schedule, per process */
    private static ?array $queued = null;

    /** Class name of a scheduled job, or the artisan command without its options. */
    public static function name(Event $event): string
    {
        if (preg_match("/artisan['\"]?\s+(\S+)/", (string) $event->command, $m) === 1) {
            return $m[1];
        }

        return (string) ($event->description ?: $event->expression);
    }

    /** A queued job is done when the worker says so, not when it was handed to the queue. */
    public static function isQueued(Event $event): bool
    {
        return is_a(self::name($event), ShouldQueue::class, true);
    }

    /** A command or callback the scheduler ran itself. */
    public static function ran(Event $event): void
    {
        if ($event->exitCode === 0 && ! self::isQueued($event)) {
            self::done(self::name($event));
        }
    }

    /** A job the worker finished; anything not on the schedule is ignored. */
    public static function processed(string $class): void
    {
        self::$queued ??= collect(app(Schedule::class)->events())
            ->filter(self::isQueued(...))->mapWithKeys(fn (Event $e) => [self::name($e) => true])->all();
        if (isset(self::$queued[$class])) {
            self::done($class);
        }
    }

    /** Never lets the watching break the job it watches. */
    private static function done(string $name): void
    {
        try {
            Cache::forever(self::OK.$name, now()->getTimestamp());
        } catch (Throwable) {
        }
    }

    /**
     * Jobs that should have finished by now and have not.
     *
     * @return list<array{name: string, last: CarbonImmutable, cron: string}>
     */
    public static function quiet(): array
    {
        $quiet = [];
        foreach (app(Schedule::class)->events() as $event) {
            $name = self::name($event);
            if (in_array($name, self::SKIP, true) || isset($quiet[$name])) {
                continue;
            }
            $at = Cache::get(self::OK.$name);
            if (! is_int($at)) {
                // First seen (a new job, or the first run of this check): counts from now.
                self::done($name);

                continue;
            }
            $last = CarbonImmutable::createFromTimestamp($at, 'UTC');
            if ($last->lessThan(self::expectedSince($event))) {
                $quiet[$name] = ['name' => $name, 'last' => $last, 'cron' => $event->expression];
            }
        }

        return array_values($quiet);
    }

    /**
     * The last good run must be at or after this. Daily and rarer: the run
     * that was due two hours ago or more. More often: two missed runs and a
     * quarter of an hour, at least half an hour, so a deploy or a restart
     * is not an alarm.
     */
    private static function expectedSince(Event $event): CarbonImmutable
    {
        $cron = new CronExpression($event->expression);
        $zone = (string) ($event->timezone ?: config('app.timezone'));
        $before = fn (CarbonImmutable $t, int $nth) => CarbonImmutable::instance($cron->getPreviousRunDate($t, $nth, true, $zone));

        $now = CarbonImmutable::now();
        $gap = (int) abs($before($now, 0)->getTimestamp() - $before($now, 1)->getTimestamp());

        return $gap >= 86400
            ? $before($now->subHours(2), 0)
            : $now->subSeconds(max(1800, 2 * $gap + 900));
    }
}
