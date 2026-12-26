<?php

namespace App\Notifications;

use App\Models\SocialApprovalLink;
use App\Support\SilentYes;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * v1.32 G92 "Share plan invite": the first email to the approver, once,
 * when the plan first has posts waiting for them.
 */
class SharePlanInvite extends Notification
{
    public function __construct(public SocialApprovalLink $link, public int $waiting, public CarbonImmutable $deadline) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $plan = SharePlanMail::planName($this->link);
        $editor = SharePlanMail::editor($this->link);
        $posts = $this->waiting === 1 ? '1 post' : "{$this->waiting} posts";

        return ApprovalMailFooter::on((new MailMessage)
            ->subject(SharePlanMail::first($this->link)." shared {$plan}’s plan")
            ->line("{$editor}, your social media manager, wants your OK on {$posts} for {$plan}.")
            ->line('Approve or ask for changes before '.SharePlanMail::when($this->link, $this->deadline).'.'.(SilentYes::agreed($this->link) ? '' : ' A post you don’t approve by then doesn’t go out.'))
            ->lineIf(SilentYes::agreed($this->link), SilentYes::mailLine($this->link))
            ->action('Open the plan', SharePlanMail::url($this->link))
            ->line('You get this because '.SharePlanMail::first($this->link)." added you as the approver for {$plan}. Sign in with this email to open the plan."));
    }
}
