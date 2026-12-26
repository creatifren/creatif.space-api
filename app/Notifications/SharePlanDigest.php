<?php

namespace App\Notifications;

use App\Models\SocialApprovalLink;
use App\Support\SilentYes;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * v1.32 new posts for the approver: about 15 minutes after they were added
 * (or sent again), posts added together in one email (SendSharePlanMails).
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
            ->line(SharePlanMail::first($this->link)." added {$posts} that {$verb} your answer.")
            ->lineIf(SilentYes::agreed($this->link), SilentYes::mailLine($this->link))
            ->line('New posts reach you in about 15 minutes. Posts added together come in one email.')
            ->action($this->new === 1 ? 'Review 1 post' : "Review {$this->new} posts", SharePlanMail::url($this->link))
            ->line('New posts email from Creatif Space.'));
    }
}
