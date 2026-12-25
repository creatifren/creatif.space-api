<?php

namespace App\Support;

use App\Notifications\OpsSchedulerStopped;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * The scheduler cannot report its own death, so the web side does: every
 * fresh GET /api/v1/health (the website's status line asks for it) looks at
 * the scheduler's last tick. Older than STOPPED_MINUTES = one mail, then
 * quiet for six hours.
 */
class SchedulerWatch
{
    public const STOPPED_MINUTES = 15;

    public static function check(): void
    {
        try {
            $last = SchedulerHeartbeat::last();
            if (! app()->environment('production') || $last === null || $last->isAfter(now()->subMinutes(self::STOPPED_MINUTES))) {
                return;
            }
            if (Cache::add('scheduler-watch:alerted', 1, now()->addHours(6))) {
                try {
                    Notification::route('mail', (string) config('services.ops.alert_email'))->notify(new OpsSchedulerStopped($last));
                } catch (Throwable $e) {
                    Cache::forget('scheduler-watch:alerted'); // not sent: tried again
                    throw $e;
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
