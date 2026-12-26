<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** The phone at 08:00 (App\Support\MorningSummary). Push only: no email, and the bell has each event already. */
class MorningSummaryPush extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array{total: int, waiting: array<string, mixed>, failed: array<string, mixed>, empty: array<string, mixed>}  $today
     */
    public function __construct(public array $today) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User ? NotificationChannels::push($notifiable, 'morning') : [];
    }

    /** @return array{title: string, body: string, url: string} */
    public function toPush(object $notifiable): array
    {
        $n = $this->today['total'];
        $waiting = $this->today['waiting']['count'];
        $failed = $this->today['failed']['count'];
        $empty = $this->today['empty']['count'];
        $who = count($this->today['waiting']['items']) === 1
            ? ($this->today['waiting']['items'][0]['approver_name'] ?? $this->today['waiting']['items'][0]['client'])
            : 'your clients';
        $parts = array_filter([
            $waiting > 0 ? ($waiting === 1 ? "1 post waits for {$who}" : "{$waiting} posts wait for {$who}") : null,
            $failed > 0 ? "{$failed} failed" : null,
            $empty > 0 ? $empty.' empty '.($empty === 1 ? 'day' : 'days') : null,
        ]);

        return [
            'title' => $n === 1 ? '1 thing needs you today' : "{$n} things need you today",
            'body' => implode(' · ', $parts),
            'url' => '/space?today=1',
        ];
    }
}
