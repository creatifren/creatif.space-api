<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * After a downgrade: scheduled posts further out than the plan now
 * reaches (Free: 7 days). Nothing is deleted; they won't be sent and no
 * Credits are used unless the owner upgrades or moves them inside the
 * window (SendApprovedHeldPosts::beyondPlan). Sent by NotifyPostsBeyondPlan.
 */
class PostsBeyondPlan extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $count, public int $days) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [...NotificationChannels::for($notifiable, NotificationType::PostsBeyondPlan), ...NotificationChannels::push($notifiable, 'post_problem')];
    }

    /** @return array{title: string, body: string, url: string} */
    public function toPush(object $notifiable): array
    {
        return ['title' => $this->headline(), 'body' => $this->what(), 'url' => '/post'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->headline())
            ->greeting('Hi '.$notifiable->name.',')
            ->line($this->what())
            ->line("Nothing is deleted. Upgrade to Pro or Max to keep them as they are, or move them to a date within {$this->days} days.")
            ->action('Open your posts', config('app.frontend_url').'/post')
            ->line('No Credits are used for a post that is not sent.');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => NotificationType::PostsBeyondPlan->value,
            'count' => $this->count,
            'days' => $this->days,
        ];
    }

    private function headline(): string
    {
        return $this->count === 1 ? '1 scheduled post needs Pro or Max' : "{$this->count} scheduled posts need Pro or Max";
    }

    private function what(): string
    {
        $posts = $this->count === 1 ? '1 post is' : "{$this->count} posts are";

        return "Your plan now schedules up to {$this->days} days ahead. {$posts} scheduled further out and won't be sent on this plan.";
    }
}
