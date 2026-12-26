<?php

namespace App\Notifications;

use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Support\SilentYes;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * v1.32 deadline reminder to the approver: one per post, about a day
 * before its answer deadline (answer_hours before the post's time).
 */
class SharePlanDeadlineReminder extends Notification
{
    /** @param  list<SocialPost>  $posts */
    public function __construct(public SocialApprovalLink $link, public array $posts, public CarbonImmutable $deadline) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $n = count($this->posts);
        $by = SharePlanMail::when($this->link, $this->deadline);
        $first = $this->posts[0] ?? null;
        $mail = (new MailMessage)->subject(($n === 1 ? '1 post needs' : "{$n} posts need")." your answer by {$by}");
        if ($n === 1 && $first !== null && $first->scheduled_at !== null) {
            $caption = str($first->caption)->squish()->limit(60)->toString();
            $mail->line("“{$caption}” goes out on ".SharePlanMail::when($this->link, $first->scheduled_at).(SilentYes::agreed($this->link) ? '.' : ' if you approve it.'));
        } else {
            $mail->line("{$n} posts on ".SharePlanMail::planName($this->link).'’s plan are still waiting for your answer.');
        }

        return ApprovalMailFooter::on($mail
            ->line(SilentYes::agreed($this->link) ? SilentYes::mailLine($this->link) : "Not approved by {$by}, ".($n === 1 ? 'it stays' : 'they stay').' on hold and '.SharePlanMail::first($this->link).' gets a ping.')
            ->action($n === 1 ? 'Review the post' : 'Review the posts', SharePlanMail::url($this->link))
            ->line('One reminder, about a day before the deadline.'));
    }
}
