<?php

use App\Models\Handle;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\User;
use App\Notifications\IdeasAnswered;
use App\Support\SharePlan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/* The client says yes or no to ideas before they are designed (Rizal 26 Dec 2026). */

beforeEach(function () {
    Notification::fake();
    Http::preventStrayRequests();
    $this->owner = User::factory()->create();
    Handle::factory()->for($this->owner)->create(['name' => 'maya']);
    $this->dewi = User::factory()->create(['email' => 'dewi@kopi.test', 'name' => 'Dewi', 'email_verified_at' => now()]);
    $this->account = SocialAccount::factory()->for($this->owner)->create();
    $this->label = $this->owner->clientLabels()->create(['name' => 'Kopi Senja', 'color' => '#C4A27A', 'approver_email' => 'dewi@kopi.test']);
    $this->label->accounts()->sync([$this->account->id]);
    $this->link = SharePlan::linkFor($this->label);
});

function ideaDraft(string $caption, array $attrs = []): SocialPost
{
    $post = SocialPost::factory()->for(test()->owner)->create($attrs + ['provider_post_id' => null, 'status' => 'draft', 'approval' => null, 'scheduled_at' => null, 'caption' => $caption]);
    $post->targets()->create(['social_account_id' => test()->account->id, 'status' => 'pending']);

    return $post;
}

function ideaAs(?User $user)
{
    app('auth')->forgetGuards();
    app('auth')->shouldUse('web');

    return $user === null ? test() : test()->actingAs($user, 'web');
}

function askIdeas(array $posts, array $more = [])
{
    return ideaAs(test()->owner)->postJson('/api/v1/client-labels/'.test()->label->ulid.'/ideas', ['post_ids' => array_map(fn ($p) => $p->ulid, $posts), ...$more]);
}

it('asks, takes the answers, and tells the owner once', function () {
    [$a, $b] = [ideaDraft('Why we roast on Mondays'), ideaDraft('Meet the barista')];
    ideaDraft('Not asked about');
    askIdeas([$a, $b])->assertOk()->assertJsonPath('data.url', SharePlan::url($this->link))->assertJsonPath('data.posts.0.idea.state', 'asked');

    $page = fn () => ideaAs($this->dewi)->getJson('/api/v1/share/maya/kopi-senja')->assertOk();
    expect(array_column($page()->json('data.ideas'), 'text'))->toBe(['Why we roast on Mondays', 'Meet the barista'])
        ->and($page()->json('data.ideas.0'))->not->toHaveKey('media')
        ->and($page()->json('data.posts'))->toBe([]);

    $say = fn (SocialPost $p, array $in) => ideaAs($this->dewi)->postJson("/api/v1/a/{$this->link->token}/ideas/{$p->ulid}", $in);
    $say($a, ['answer' => 'yes'])->assertOk()->assertJsonPath('data.state', 'yes');
    Notification::assertNothingSent();
    $say($b, ['answer' => 'no', 'note' => 'She left last week'])->assertOk()->assertJsonPath('data.note', 'She left last week');
    $say($b, ['answer' => 'no', 'note' => 'She left last week'])->assertOk(); // a retry
    Notification::assertSentToTimes($this->owner, IdeasAnswered::class, 1);
    Notification::assertSentTo($this->owner, IdeasAnswered::class, fn ($n) => $n->yes === 1 && $n->no === 1 && $n->toArray($this->owner)['by'] === 'Dewi');

    ideaAs($this->owner)->getJson("/api/v1/social-posts/{$b->ulid}")->assertOk()->assertJsonPath('data.idea', fn ($i) => $i['state'] === 'no' && $i['note'] === 'She left last week' && $i['by'] === 'Dewi');
    // A yes approves nothing: still a draft, nowhere near a network.
    expect($a->fresh()->status->value)->toBe('draft')->and($a->fresh()->approval)->toBeNull();

    // Asked again: the no is asked anew, the yes stands.
    askIdeas([$a, $b])->assertOk();
    expect($a->fresh()->idea['state'])->toBe('yes')->and($b->fresh()->idea['state'])->toBe('asked');
    askIdeas([$b], ['ask' => false])->assertOk();
    expect($page()->json('data.ideas'))->toHaveCount(1);
});

it('shows ideas only to the client and the owner, and takes answers only from the client', function () {
    $a = ideaDraft('Secret plan');
    askIdeas([$a])->assertOk();
    $token = "/api/v1/a/{$this->link->token}";
    ideaAs(null)->getJson($token)->assertOk()->assertJsonPath('data.ideas', []);
    $other = User::factory()->create(['email_verified_at' => now()]);
    ideaAs($other)->getJson($token)->assertJsonPath('data.ideas', []);
    ideaAs($this->owner)->getJson($token)->assertJsonPath('data.ideas.0.text', 'Secret plan');
    ideaAs(null)->postJson("{$token}/ideas/{$a->ulid}", ['answer' => 'yes'])->assertStatus(401);
    ideaAs($other)->postJson("{$token}/ideas/{$a->ulid}", ['answer' => 'yes'])->assertStatus(403);
    ideaAs($this->dewi)->postJson("{$token}/ideas/{$a->ulid}", ['answer' => 'maybe'])->assertStatus(422);
    // Not asked, scheduled by now, or on another client's account: not there.
    ideaAs($this->dewi)->postJson("{$token}/ideas/".ideaDraft('Hidden')->ulid, ['answer' => 'yes'])->assertNotFound();
    $a->update(['status' => 'scheduled', 'scheduled_at' => now()->addDays(3)]);
    ideaAs($this->dewi)->postJson("{$token}/ideas/{$a->ulid}", ['answer' => 'yes'])->assertNotFound();
});

it('refuses what cannot be asked, all or nothing', function () {
    $ok = ideaDraft('Fine');
    askIdeas([$ok, ideaDraft('  ')])->assertStatus(422)->assertJsonPath('reason', 'no_words');
    askIdeas([$ok, ideaDraft('Out already', ['status' => 'scheduled', 'scheduled_at' => now()->addDay()])])->assertStatus(422)->assertJsonPath('reason', 'not_theirs');
    $elsewhere = ideaDraft('Other client');
    $elsewhere->targets()->update(['social_account_id' => SocialAccount::factory()->for($this->owner)->create()->id]);
    askIdeas([$ok, $elsewhere])->assertStatus(422);
    expect($ok->fresh()->idea)->toBeNull();
    $this->label->update(['approver_email' => null]);
    askIdeas([$ok])->assertStatus(422)->assertJsonPath('reason', 'no_approver');
    ideaAs(User::factory()->create())->postJson('/api/v1/client-labels/'.$this->label->ulid.'/ideas', ['post_ids' => [$ok->ulid]])->assertStatus(404);
});
