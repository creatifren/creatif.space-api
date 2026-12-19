<?php

use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\User;
use Illuminate\Support\Facades\Http;

// Dec 2026: stuck "scheduled" posts made every list ask the relay once per
// post before answering, past the MCP's 20 s timeout. The list now settles
// them after the answer, at most every 2 minutes per user.

beforeEach(function () {
    config(['services.social.provider' => 'outstand', 'services.outstand.base_url' => 'https://api.outstand.test/v1', 'services.outstand.key' => 'test-key']);
});

/** Relay lookups of the overdue post (other calls, e.g. channel checks, don't count). */
function plrAsked(): int
{
    return Http::recorded(fn ($r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH) ?? '', '/posts/o-stuck'))->count();
}

function plrOverdue(User $user, string $postId): SocialPost
{
    $account = SocialAccount::factory()->for($user)->create(['platform' => 'threads', 'provider' => 'outstand']);
    $post = SocialPost::factory()->for($user)->create([
        'provider' => 'outstand', 'provider_post_id' => $postId, 'status' => 'scheduled', 'scheduled_at' => now()->subHour(),
    ]);
    $post->targets()->create(['social_account_id' => $account->id]);

    return $post;
}

it('settles an overdue post once, and a second list within 2 minutes does not ask the relay again', function () {
    $user = User::factory()->create();
    $post = plrOverdue($user, 'o-stuck');
    // The relay still has nothing to report: the post stays overdue.
    Http::fake(['api.outstand.test/v1/posts/*' => Http::response(['post' => ['id' => 'o-stuck', 'socialAccounts' => []]])]);

    $this->actingAs($user)->getJson('/api/v1/social-posts')->assertOk();
    $this->actingAs($user)->getJson('/api/v1/social-posts?limit=100')->assertOk();

    expect(plrAsked())->toBe(1);
    expect($post->fresh()->status->value)->toBe('scheduled');
});

it('asks the relay again once the 2 minutes are over', function () {
    $user = User::factory()->create();
    plrOverdue($user, 'o-stuck');
    Http::fake(['api.outstand.test/v1/posts/*' => Http::response(['post' => ['id' => 'o-stuck', 'socialAccounts' => []]])]);

    $this->actingAs($user)->getJson('/api/v1/social-posts')->assertOk();
    $this->travel(3)->minutes();
    $this->actingAs($user)->getJson('/api/v1/social-posts')->assertOk();

    expect(plrAsked())->toBe(2);
});
