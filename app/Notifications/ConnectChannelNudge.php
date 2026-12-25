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
 * Day 2, once ever (App\Support\Onboarding::nudge): no channel is
 * connected yet. Email only, and only while the product.news email
 * preference is on (the stop link in the email turns it off) — checked again here at send time.
 */
class ConnectChannelNudge extends Notification implements ShouldQueue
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
            ->subject('Connect your first account')
            ->greeting('Hi '.$notifiable->name.',')
            ->line('No social account is connected yet, so nothing can be scheduled or published. Connect one, and your own profile takes the place of the sample data.')
            ->action('Connect an account', $app.'/post/channels')
            ->line('Instagram, TikTok, LinkedIn and six more networks work. You can also write drafts first and connect later.')
            ->line('Stuck on a step? Reply to this email and a person will answer.'), $notifiable));
    }
}
