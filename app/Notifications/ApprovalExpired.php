<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Models\SocialPost;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * v1.32 to the owner: a post was not approved in time, so it stayed on hold
 * (ExpireUnapprovedPosts). Behind the "Problems that need you" switch, like
 * a failed post; push as a post problem.
 */
class ApprovalExpired extends Notification
{
    public function __construct(public SocialPost $post, public ?string $approver = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [...NotificationChannels::for($notifiable, NotificationType::SocialPostFailed), ...NotificationChannels::push($notifiable, 'post_problem')];
    }

    /** @return array{title: string, body: string, url: string} */
    public function toPush(object $notifiable): array
    {
        return [
            'title' => 'A post didn’t go out',
            'body' => 'It wasn’t approved in time — tap to pick a new time.',
            'url' => '/post/'.$this->post->ulid,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $who = $this->approver !== null && $this->approver !== '' ? $this->approver : 'your client';
        $caption = $this->caption();
        $when = $this->post->scheduled_at === null ? '' : ' was set for '.$this->post->scheduled_at->setTimezone($notifiable->timezone ?? (string) config('app.timezone'))->format('D j M, H:i').' but';

        return (new MailMessage)
            ->subject("1 post didn’t go out: no answer from {$who}")
            ->greeting('Hi '.$notifiable->name.',')
            ->line("“{$caption}”{$when} wasn’t approved in time, so it stayed on hold.")
            ->line("Pick a new time or ask {$who} again. Nothing went out.")
            ->action('Open the post', rtrim((string) config('app.frontend_url'), '/').'/post/'.$this->post->ulid)
            ->line('You get this when a deadline passes.');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => NotificationType::SocialPostFailed->value,
            'kind' => 'not_approved_in_time',
            'post_id' => $this->post->ulid,
            'caption' => $this->caption(),
            'fail_reason' => $this->post->fail_reason,
        ];
    }

    private function caption(): string
    {
        return str($this->post->caption)->squish()->limit(60)->toString();
    }
}
