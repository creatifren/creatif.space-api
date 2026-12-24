<?php

namespace App\Console\Commands;

use App\Casts\UtcDateTime;
use App\Enums\SocialPostStatus;
use App\Models\SocialPost;
use App\Services\Analytics;
use App\Support\SharePlan;
use Illuminate\Console\Command;

/**
 * approvals:count-unasked: scheduled posts that go out without the client
 * who approves first (SharePlan::askingLabel). Counts only: it never changes
 * a post (Rizal, 24 Dec 2026: what is already scheduled stays as it is).
 * The numbers also go to PostHog, with no ids or names, so the owner's
 * reports see them without the server. It goes up only when a client gets an approver later,
 * or a post is published from the app without them.
 */
class CountUnaskedPosts extends Command
{
    protected $signature = 'approvals:count-unasked';

    protected $description = 'Count scheduled posts that skip the client who approves first (changes nothing)';

    public function handle(Analytics $analytics): int
    {
        $counts = ['scheduled' => 0, 'unasked' => 0, 'unasked_internal' => 0, 'unasked_next_7_days' => 0];
        $owners = [];

        SocialPost::query()->real()->with('user')
            ->where('status', SocialPostStatus::Scheduled)
            ->whereNull('approval')
            ->where('scheduled_at', '>', UtcDateTime::bind(now()))
            ->chunkById(200, function ($posts) use (&$counts, &$owners): void {
                foreach ($posts as $post) {
                    $counts['scheduled']++;
                    if (SharePlan::askingLabel($post) === null) {
                        continue;
                    }
                    $counts['unasked']++;
                    $counts['unasked_internal'] += (int) Analytics::isInternal($post->user);
                    $counts['unasked_next_7_days'] += (int) $post->scheduled_at?->lessThan(now()->addDays(7));
                    $owners[$post->user_id] = true;
                }
            });
        $counts['unasked_owners'] = count($owners);

        $analytics->capture('ops', 'unasked_posts_counted', $counts);
        $this->info((string) json_encode($counts));

        return self::SUCCESS;
    }
}
