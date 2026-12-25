<?php

namespace App\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To the team, from the web side: nothing on the schedule runs any more. Not queued: the worker may be down too. */
class OpsSchedulerStopped extends Notification
{
    use Queueable;

    public function __construct(public CarbonImmutable $last) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Creatif Space: the scheduler has stopped')
            ->greeting('Nothing on the schedule is running')
            ->line('It last ran on '.$this->last->setTimezone('Indian/Maldives')->format('j M Y, H:i').' (Maldives).')
            ->line('Until it runs again, approved posts waiting for their slot do not go out, and no backup is made.')
            ->line('Check the cron line /etc/cron.d/creatif-scheduler on the server.');
    }
}
