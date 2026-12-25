<?php

use App\Jobs\ExpireSubscriptions;
use App\Jobs\PurgeTrashedFiles;
use App\Jobs\SendApprovedHeldPosts;
use App\Notifications\OpsJobsQuiet;
use App\Notifications\OpsSchedulerStopped;
use App\Support\JobWatch;
use App\Support\SchedulerHeartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/*
 * A scheduled job that stops running (docs/monitoring.md): ops:jobs-watch
 * notices from the scheduler, GET /api/v1/health notices the scheduler.
 */

beforeEach(function () {
    Notification::fake();
    config(['services.ops.alert_email' => 'ops@example.com']);
    $this->travelTo(CarbonImmutable::parse('2026-12-25 05:00:00', 'Asia/Jakarta'));
});

/** Every job ran well just now, except the ones named. */
function allRan(array $except = []): void
{
    foreach (app(Schedule::class)->events() as $event) {
        $name = JobWatch::name($event);
        if (! in_array($name, $except, true)) {
            Cache::forever('job-watch:ok:'.$name, now()->getTimestamp());
        }
    }
}

/** The watcher every 15 minutes for $minutes, the other jobs well meanwhile. */
function watchFor(int $minutes, array $except = []): void
{
    for ($i = 0; $i < $minutes; $i += 15) {
        test()->travel(15)->minutes();
        allRan($except);
        test()->artisan('ops:jobs-watch')->assertSuccessful();
    }
}

it('stays quiet while everything runs, and on its very first run', function () {
    $this->artisan('ops:jobs-watch')->assertSuccessful();
    watchFor(26 * 60);
    Notification::assertNothingSent();
});

it('mails once a day about a job that stopped, naming it', function () {
    allRan();
    watchFor(30, [SendApprovedHeldPosts::class]);
    Notification::assertNothingSent();
    watchFor(180, [SendApprovedHeldPosts::class]);

    Notification::assertSentOnDemandTimes(OpsJobsQuiet::class, 1);
    Notification::assertSentOnDemand(OpsJobsQuiet::class, function (OpsJobsQuiet $mail, array $channels, object $to) {
        $text = implode("\n", $mail->toMail($to)->introLines);

        return $to->routes['mail'] === 'ops@example.com' && array_column($mail->jobs, 'name') === [SendApprovedHeldPosts::class]
            && str_contains($text, 'SendApprovedHeldPosts: last finished 25 Dec 2026, 03:00 (Maldives)');
    });

    watchFor(24 * 60, [SendApprovedHeldPosts::class]);
    Notification::assertSentOnDemandTimes(OpsJobsQuiet::class, 2);
});

it('gives a daily job until two hours after its time', function () {
    allRan();
    watchFor(23 * 60 + 45, [ExpireSubscriptions::class]); // 04:45, due 03:00
    Notification::assertNothingSent();
    watchFor(30, [ExpireSubscriptions::class]); // 05:15
    Notification::assertSentOnDemandTimes(OpsJobsQuiet::class, 1);
});

it('does not call a server restart a dead job', function () {
    allRan();
    $this->artisan('ops:jobs-watch');
    $this->travel(3)->hours(); // nothing ran at all
    $this->artisan('ops:jobs-watch')->assertSuccessful();
    watchFor(60);
    Notification::assertNothingSent();
});

it('gives an hourly job its next time after a stop of two hours', function () {
    $hourly = [PurgeTrashedFiles::class]; // at :45
    allRan();
    $this->artisan('ops:jobs-watch');
    $this->travel(116)->minutes(); // back at 06:56
    allRan($hourly);
    $this->artisan('ops:jobs-watch');
    watchFor(45, $hourly);
    allRan();
    watchFor(60);
    Notification::assertNothingSent();
});

it('tries again when the mail could not be sent', function () {
    allRan();
    watchFor(30, [SendApprovedHeldPosts::class]);
    $this->mock(Dispatcher::class)->shouldReceive('send')->once()->andThrow(new RuntimeException('smtp down'));
    $this->travel(15)->minutes();
    allRan([SendApprovedHeldPosts::class]);
    $this->artisan('ops:jobs-watch')->assertFailed();

    Notification::fake();
    app()->instance(Dispatcher::class, Notification::getFacadeRoot());
    watchFor(15, [SendApprovedHeldPosts::class]);
    Notification::assertSentOnDemandTimes(OpsJobsQuiet::class, 1);
});

it('counts a queued job when the worker finished it, not when it was queued', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => JobWatch::name($e) === SendApprovedHeldPosts::class);
    $event->exitCode = 0;
    event(new ScheduledTaskFinished($event, 0.1));
    expect(Cache::get('job-watch:ok:'.SendApprovedHeldPosts::class))->toBeNull();

    dispatch_sync(new SendApprovedHeldPosts);
    dispatch(new SendApprovedHeldPosts)->onConnection('sync');
    expect(Cache::get('job-watch:ok:'.SendApprovedHeldPosts::class))->toBe(now()->getTimestamp());
});

it('counts a command only when it ended well', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => JobWatch::name($e) === 'health:selfcheck');
    $event->exitCode = 1;
    event(new ScheduledTaskFinished($event, 0.1));
    expect(Cache::get('job-watch:ok:health:selfcheck'))->toBeNull();
    $event->exitCode = 0;
    event(new ScheduledTaskFinished($event, 0.1));
    expect(Cache::get('job-watch:ok:health:selfcheck'))->toBe(now()->getTimestamp());
});

it('has every scheduled job in docs/monitoring.md, and no lock that lasts a day', function () {
    $doc = (string) file_get_contents(base_path('docs/monitoring.md'));
    foreach (app(Schedule::class)->events() as $event) {
        expect($doc)->toContain('| `'.class_basename(JobWatch::name($event)).'` |');
        if ($event->withoutOverlapping) {
            expect($event->expiresAt)->toBeLessThan(60, JobWatch::name($event));
        }
    }
});

describe('a stopped scheduler is noticed by the web side', function () {
    beforeEach(fn () => app()->instance('env', 'production'));
    afterEach(fn () => app()->instance('env', 'testing'));

    it('mails once in six hours, and not while it ticks', function () {
        (new SchedulerHeartbeat)();
        $this->travel(14)->minutes();
        $this->getJson('/api/v1/health');
        Notification::assertNothingSent();

        foreach ([2, 2, 300] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->getJson('/api/v1/health');
        }
        Notification::assertSentOnDemandTimes(OpsSchedulerStopped::class, 1);
        $this->travel(61)->minutes();
        $this->getJson('/api/v1/health');
        Notification::assertSentOnDemandTimes(OpsSchedulerStopped::class, 2);
    });
});
