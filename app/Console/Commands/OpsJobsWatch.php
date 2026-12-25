<?php

namespace App\Console\Commands;

use App\Notifications\OpsJobsQuiet;
use App\Support\JobWatch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Every 15 minutes: scheduled jobs that have gone quiet (App\Support\JobWatch),
 * one mail to services.ops.alert_email, each job at most once a day.
 */
class OpsJobsWatch extends Command
{
    protected $signature = 'ops:jobs-watch';

    protected $description = 'Mail the team when a scheduled job has not finished when it should have';

    public function handle(): int
    {
        // Back after a stop (server restart, cron gone): give every job, the hourly ones too, a round before judging it.
        $previous = Cache::get('job-watch:last');
        Cache::forever('job-watch:last', now()->getTimestamp());
        if (is_int($previous) && $previous < now()->subMinutes(25)->getTimestamp()) {
            Cache::put('job-watch:settle', 1, now()->addMinutes(75));
        }
        if (Cache::has('job-watch:settle')) {
            $this->info('The scheduler has just come back; checking again next time.');

            return self::SUCCESS;
        }

        $quiet = JobWatch::quiet();
        foreach ($quiet as $job) {
            $this->line("{$job['name']}: last finished {$job['last']->toIso8601String()} ({$job['cron']})");
        }
        $new = array_values(array_filter($quiet, fn (array $job) => Cache::add('job-watch:alerted:'.$job['name'], 1, now()->addDay())));
        if ($new !== []) {
            try {
                Notification::route('mail', (string) config('services.ops.alert_email'))->notify(new OpsJobsQuiet($new));
            } catch (Throwable $e) {
                // Not sent: tried again in 15 minutes, never silent for a day.
                foreach ($new as $job) {
                    Cache::forget('job-watch:alerted:'.$job['name']);
                }
                report($e);

                return self::FAILURE;
            }
        }
        $this->info(count($quiet).' quiet, '.count($new).' mailed.');

        return self::SUCCESS;
    }
}
