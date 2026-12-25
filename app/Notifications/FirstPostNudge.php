<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Models\User;
use App\Support\Onboarding;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Day 4, once ever (App\Support\Onboarding::firstPost): an account is
 * connected, nothing was ever scheduled or published. Email only, and only
 * while Settings → Notifications → Product news (email) is on.
 */
class FirstPostNudge extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User && $notifiable->wants(NotificationType::ProductNews, 'email') ? ['mail'] : [];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $app = rtrim((string) config('app.frontend_url'), '/');

        return ApprovalMailFooter::sloganOnly(Onboarding::withStop((new MailMessage)
            ->subject('Your first post is one step away')
            ->greeting('Hi '.$notifiable->name.',')
            ->line('Your account is connected. Now write one post, pick a time, and Creatif Space publishes it for you.')
            ->action('Write your first post', $app.'/compose')
            ->line('**Working for a client?** Open Share plan, add their email and turn on Ask for approval. They get one link, and their posts wait for a yes.')
            ->line('Questions? Reply to this email and a person will answer.'), $notifiable));
    }
}
