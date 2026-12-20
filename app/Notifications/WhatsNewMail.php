<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * v1.32 "Creatif Space got simpler": sent once to existing users when the
 * new app goes out to everyone (step 3, `php artisan cs:whats-new --send`).
 */
class WhatsNewMail extends Notification
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return ApprovalMailFooter::sloganOnly((new MailMessage)
            ->subject('Creatif Space got simpler')
            ->greeting('Hi '.$notifiable->name.',')
            ->line('Every account now looks like its own profile, Space is your planning board, and one Share plan link per client holds approvals and reports.')
            ->line('Gallery and Blog are moving to their own app. Your public pages stay online and nothing is deleted.')
            ->action('See what’s new', rtrim((string) config('app.frontend_url'), '/').'/')
            ->line('Product update · sent once to existing users.'));
    }
}
