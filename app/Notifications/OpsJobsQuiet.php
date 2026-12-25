<?php

namespace App\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To the team: scheduled jobs that have not finished when they should have. Not queued: the worker may be the reason. */
class OpsJobsQuiet extends Notification
{
    use Queueable;

    /**
     * @param  list<array{name: string, last: CarbonImmutable, cron: string}>  $jobs
     */
    public function __construct(public array $jobs) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $n = count($this->jobs);
        $mail = (new MailMessage)
            ->subject('Creatif Space: '.($n === 1 ? '1 job has gone quiet' : "{$n} jobs have gone quiet"))
            ->greeting('These should have run by now');
        foreach ($this->jobs as $job) {
            $mail->line(class_basename($job['name']).': last finished '
                .$job['last']->setTimezone('Indian/Maldives')->format('j M Y, H:i')." (Maldives), schedule {$job['cron']}");
        }

        return $mail->line('Many at once usually means the queue worker is down. What each job does: docs/monitoring.md.');
    }
}
