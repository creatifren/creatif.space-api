<?php

namespace App\Notifications;

use App\Models\SocialApprovalLink;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * v1.32 daily digest to the approver: one email a day at most, only when
 * posts were added (or sent again) since the last one.
 */
class SharePlanDigest extends Notification
{
    public function __construct(public SocialApprovalLink $link, public int $new) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $plan = SharePlanMail::planName($this->link);
        $posts = $this->new === 1 ? '1 new post' : "{$this->new} new posts";
        $verb = $this->new === 1 ? 'needs' : 'need';

        return ApprovalMailFooter::on((new MailMessage)
            ->subject("{$posts} for {$plan}")
            ->line('Since yesterday '.SharePlanMail::first($this->link)." added {$posts} that {$verb} your answer.")
            ->line('One email a day at most, only when something new is waiting.')
            ->action($this->new === 1 ? 'Review 1 post' : "Review {$this->new} posts", SharePlanMail::url($this->link))
            ->line('Daily digest from Creatif Space.'));
    }
}
