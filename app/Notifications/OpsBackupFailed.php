<?php

namespace App\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To the owner: the daily database copy failed. No reason here (it is in the log). */
class OpsBackupFailed extends Notification
{
    use Queueable;

    public function __construct(public ?CarbonImmutable $last) {}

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
            ->subject('Creatif Space: the database backup failed')
            ->greeting('The daily database copy did not work')
            ->line($this->last === null
                ? 'There is no good copy outside the server yet.'
                : 'The last good copy is from '.$this->last->setTimezone('Indian/Maldives')->format('j M Y, H:i').' (Maldives).')
            ->line('It is tried again every hour. The reason is in the API log (db.backup_failed).');
    }
}
