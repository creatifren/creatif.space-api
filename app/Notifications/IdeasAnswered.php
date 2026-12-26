<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Models\SocialApprovalLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** A client answered every idea they were asked about (App\Support\Ideas). Bell and push, never an email. */
class IdeasAnswered extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public SocialApprovalLink $link, public string $by, public int $yes, public int $no) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database', ...NotificationChannels::push($notifiable, 'approved')];
    }

    /** @return array{title: string, body: string, url: string} */
    public function toPush(object $notifiable): array
    {
        return ['title' => 'Your ideas are answered', 'body' => "{$this->by}: {$this->yes} yes, {$this->no} no", 'url' => '/space'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => NotificationType::SocialPostDecision->value,
            'decision' => 'ideas',
            'by' => $this->by,
            'count' => $this->yes + $this->no,
            'yes' => $this->yes,
            'no' => $this->no,
            'link_id' => $this->link->ulid,
        ];
    }
}
