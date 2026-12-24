<?php

use App\Jobs\TakeBackStalledBatch;
use App\Models\Plan;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Credits;
use App\Support\SocialPostRelay;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * POST /social-posts/send-batch (MCP schedule_posts): up to 10 drafts
 * scheduled together, all or none. Checked first, sent one by one, and a
 * refusal on the way takes back the ones already handed over.
 */

beforeEach(function () {
    foreach (Plan::all() as $plan) {
        $plan->update(['quotas' => [...$plan->quotas, 'social_posts_monthly' => 0, 'credits_monthly' => 0]]);
    }
    config([
        'services.postforme.key' => 'test-key',
        'services.postforme.base_url' => 'https://api.postforme.test/v1',
    ]);
});

/** A paid user (no 7-day window, no 10-post queue limit) with Credits. */
function sbUser(int $credits = 100_000): User
{
    $user = User::factory()->create();
    Subscription::factory()->for($user)->create();
    $user = User::query()->findOrFail($user->id);
    if ($credits > 0) {
        Credits::grant($user, $credits, 'Test');
    }

    return $user;
}

function sbDraft(User $user, string $platform = 'instagram'): SocialPost
{
    $post = SocialPost::factory()->for($user)->create([
        'status' => 'draft', 'provider_post_id' => null, 'scheduled_at' => null, 'approval' => null, 'caption' => 'Batch '.str()->random(6),
    ]);
    $post->targets()->create([
        'social_account_id' => SocialAccount::factory()->for($user)->create(['platform' => $platform])->id,
        'status' => 'pending',
    ]);

    return $post;
}

function sbToken($test, User $user, SocialPost $post): string
{
    return $test->actingAs($user)->getJson("/api/v1/social-posts/{$post->ulid}/send-preview")->assertOk()->json('data.confirm_token');
}

/** Items for the batch, each with a fresh preview token, a day apart. */
function sbItems($test, User $user, array $posts): array
{
    return array_map(fn (SocialPost $p, int $i) => [
        'post_id' => $p->ulid,
        'scheduled_at' => now()->addDays($i + 1)->toIso8601String(),
        'confirm_token' => sbToken($test, $user, $p),
    ], $posts, array_keys($posts));
}

function sbSend($test, User $user, array $items)
{
    return $test->actingAs($user)->withToken('cs_live_test')->postJson('/api/v1/social-posts/send-batch', ['posts' => $items]);
}

/** The relay: creates succeed, except the $failOn-th (1-based); deletes succeed. */
function sbRelay(?int $failOn = null): void
{
    $creates = 0;
    Http::fake(['api.postforme.test/*' => function (HttpRequest $r) use (&$creates, $failOn) {
        if ($r->method() === 'DELETE') {
            return Http::response(['ok' => true]);
        }
        $creates++;

        return $creates === $failOn
            ? Http::response(['message' => 'boom'], 500)
            : Http::response(['id' => 'post_'.str()->random(10), 'status' => 'scheduled']);
    }]);
}

it('schedules every post of the batch', function () {
    sbRelay();
    $user = sbUser();
    $posts = [sbDraft($user), sbDraft($user, 'x'), sbDraft($user, 'linkedin')];
    $before = Credits::total($user);

    $res = sbSend($this, $user, sbItems($this, $user, $posts));
    // The body first, so a refusal shows its code and reason.
    expect((string) $res->getContent())->toContain('"scheduled"');
    $res->assertJsonCount(3, 'data.scheduled');

    foreach ($posts as $p) {
        expect($p->fresh()->status->value)->toBe('scheduled')->and($p->fresh()->provider_post_id)->not->toBeNull();
    }
    expect(Credits::total($user))->toBeLessThan($before);
});

it('partial failure rolls back: the posts already handed over are recalled, refunded and back to draft', function () {
    sbRelay(failOn: 2);
    $user = sbUser();
    $posts = [sbDraft($user), sbDraft($user), sbDraft($user)];
    $before = Credits::total($user);

    $res = sbSend($this, $user, sbItems($this, $user, $posts));
    // The reason first, so another refusal shows what it was.
    expect([$res->json('code'), $res->json('failed_post_id') === $posts[1]->ulid ? 'second' : $res->json('reason')])->toBe(['batch_failed', 'second']);
    $res->assertStatus(409)
        ->assertJsonPath('code', 'batch_failed')
        ->assertJsonPath('failed_post_id', $posts[1]->ulid)
        ->assertJsonPath('rolled_back', [$posts[0]->ulid])
        ->assertJsonPath('rollback_failed', []);

    foreach ($posts as $p) {
        $fresh = $p->fresh();
        expect($fresh->status->value)->toBe('draft')
            ->and($fresh->provider_post_id)->toBeNull()
            ->and($fresh->scheduled_at)->toBeNull();
    }
    // Every Credit came back, and the first post was deleted at the relay.
    expect(Credits::total($user))->toBe($before);
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE');
    // The third was never sent.
    Http::assertNotSent(fn (HttpRequest $r) => $r->method() === 'POST' && str_contains($r->body(), $posts[2]->caption));
});

it('refuses the whole batch before sending anything when one post is not a draft or its preview is stale', function () {
    sbRelay();
    $user = sbUser();
    $a = sbDraft($user);
    $b = sbDraft($user);
    $items = sbItems($this, $user, [$a, $b]);
    $b->update(['status' => 'scheduled', 'provider_post_id' => 'post_x']);

    sbSend($this, $user, $items)->assertStatus(409)
        ->assertJsonPath('code', 'not_schedulable')
        ->assertJsonPath('refused.0.post_id', $b->ulid)
        ->assertJsonPath('refused.0.code', 'not_draft');
    expect($a->fresh()->status->value)->toBe('draft');
    Http::assertNothingSent();

    $c = sbDraft($user);
    $items = sbItems($this, $user, [$c]);
    $items[0]['confirm_token'] = 'stale.token';
    sbSend($this, $user, $items)->assertStatus(409)->assertJsonPath('code', 'preview_stale');
    Http::assertNothingSent();
});

it('refuses a batch the Credits do not cover, before the first charge', function () {
    sbRelay();
    $user = sbUser(credits: 0);
    $posts = [sbDraft($user), sbDraft($user)];

    sbSend($this, $user, sbItems($this, $user, $posts))->assertStatus(422)->assertJsonPath('code', 'not_enough_credits');
    Http::assertNothingSent();
});

it('has no daily cap: 21 posts from a connected app in a day all go out', function () {
    sbRelay();
    $user = sbUser();
    foreach ([10, 10, 1] as $n) {
        $posts = array_map(fn () => sbDraft($user), range(1, $n));
        sbSend($this, $user, sbItems($this, $user, $posts))->assertOk();
    }
});

it('takes at most 10 posts, each once, and only the caller\'s own', function () {
    sbRelay();
    $user = sbUser();
    $other = sbDraft(sbUser());
    $mine = sbDraft($user);

    sbSend($this, $user, [['post_id' => $other->ulid, 'scheduled_at' => now()->addDay()->toIso8601String(), 'confirm_token' => 'x']])
        ->assertNotFound()->assertJsonPath('code', 'not_found');

    $item = ['post_id' => $mine->ulid, 'scheduled_at' => now()->addDay()->toIso8601String(), 'confirm_token' => 'x'];
    sbSend($this, $user, [$item, $item])->assertUnprocessable()->assertJsonValidationErrors('posts.0.post_id');
    sbSend($this, $user, array_fill(0, 11, $item))->assertUnprocessable()->assertJsonValidationErrors('posts');
    Http::assertNothingSent();
});

it('is in the MCP token fence with the publish scope, like a single send', function () {
    expect(config('mcp.routes')['api.v1.social-posts.send-batch'])->toBe('publish')
        ->and(config('mcp.routes')['api.v1.social-posts.send'])->toBe('publish');
});

it('holds a Free plan to its queue room for the whole batch', function () {
    sbRelay();
    $user = User::factory()->create();
    Credits::grant($user, 100_000, 'Test');
    $posts = array_map(fn () => sbDraft($user), range(1, 3));
    SocialPost::factory()->for($user)->count(9)->create(['status' => 'scheduled', 'provider_post_id' => null, 'approval' => 'client', 'scheduled_at' => now()->addDays(2)]);
    $items = array_map(fn (SocialPost $p) => [
        'post_id' => $p->ulid, 'scheduled_at' => now()->addDays(2)->toIso8601String(), 'confirm_token' => sbToken($this, $user, $p),
    ], $posts);

    sbSend($this, $user, $items)->assertStatus(402);
    Http::assertNothingSent();
    foreach ($posts as $p) {
        expect($p->fresh()->status->value)->toBe('draft');
    }
});

it('runs once per Idempotency-Key: a repeated request replays, nothing is sent twice', function () {
    sbRelay();
    $user = sbUser();
    $items = sbItems($this, $user, [sbDraft($user)]);

    $first = $this->actingAs($user)->withToken('cs_live_test')->withHeader('Idempotency-Key', 'batch-1')
        ->postJson('/api/v1/social-posts/send-batch', ['posts' => $items])->assertOk();
    $again = $this->actingAs($user)->withToken('cs_live_test')->withHeader('Idempotency-Key', 'batch-1')
        ->postJson('/api/v1/social-posts/send-batch', ['posts' => $items])->assertOk()->assertHeader('Idempotent-Replayed', 'true');

    expect($again->json())->toBe($first->json());
    expect(Http::recorded(fn (HttpRequest $r) => $r->method() === 'POST')->count())->toBe(1);
});

/** A batch that died on the way: the first $done posts are at the relay and on the record, the next has only its time. */
function sbStalled(User $user, array $posts, int $done): TakeBackStalledBatch
{
    $slots = collect($posts)->values()->mapWithKeys(fn (SocialPost $p, int $i) => [$p->ulid => now()->addDays($i + 1)->startOfSecond()]);
    TakeBackStalledBatch::open('01BATCH', $slots->map(fn () => null)->all(), $slots->map(fn ($at) => $at->getTimestamp())->all());
    foreach ($posts as $i => $post) {
        if ($i > $done) {
            break;
        }
        TakeBackStalledBatch::sending('01BATCH', $post->ulid);
        $post->update(['scheduled_at' => $slots[$post->ulid]]);
        if ($i < $done) {
            $post = $post->fresh(['user']);
            app(SocialPostRelay::class)->send($post);
            TakeBackStalledBatch::sent('01BATCH', $post->ulid, $post->provider_post_id);
        }
    }

    return new TakeBackStalledBatch('01BATCH', $user->id);
}

it('takes back a batch whose request died halfway', function () {
    sbRelay();
    $user = sbUser();
    $posts = [sbDraft($user), sbDraft($user), sbDraft($user), sbDraft($user)];
    $before = Credits::total($user);
    $job = sbStalled($user, $posts, done: 2);
    expect(Credits::total($user))->toBeLessThan($before);

    // Still alive a moment ago: left alone.
    $job->handle(app(SocialPostRelay::class));
    expect($posts[0]->fresh()->status->value)->toBe('scheduled');

    $this->travel(TakeBackStalledBatch::BEAT_SECONDS + 1)->seconds();
    $job->handle(app(SocialPostRelay::class));
    foreach ($posts as $p) {
        expect($p->fresh()->status->value)->toBe('draft')->and($p->fresh()->provider_post_id)->toBeNull();
    }
    expect($posts[0]->fresh()->scheduled_at)->toBeNull()
        ->and(Credits::total($user))->toBe($before);

    // A second run finds nothing: no second refund.
    $job->handle(app(SocialPostRelay::class));
    expect(Credits::total($user))->toBe($before);
});

it('never touches a post the owner scheduled again at the same time', function () {
    sbRelay();
    $user = sbUser();
    $posts = [sbDraft($user), sbDraft($user), sbDraft($user)];
    $job = sbStalled($user, $posts, done: 1);
    $relay = app(SocialPostRelay::class);

    // Taken back by hand and sent again, same slot: another id at the relay.
    $mine = $posts[0]->fresh(['user']);
    $slot = $mine->scheduled_at;
    $relay->recall($mine, 'Test');
    $mine->update(['status' => 'draft']);
    $mine->update(['scheduled_at' => $slot]);
    $relay->send($mine);

    $this->travel(TakeBackStalledBatch::BEAT_SECONDS + 1)->seconds();
    $job->handle($relay);
    expect($posts[0]->fresh()->status->value)->toBe('scheduled')
        ->and($posts[0]->fresh()->provider_post_id)->toBe($mine->provider_post_id);
});

it('leaves alone a post the owner moved, and a batch the owner completed by hand', function () {
    sbRelay();
    $user = sbUser();
    $relay = app(SocialPostRelay::class);
    $moved = [sbDraft($user), sbDraft($user), sbDraft($user)];
    $job = sbStalled($user, $moved, done: 1);
    // A move keeps the id at the relay.
    $moved[0]->fresh()->update(['scheduled_at' => now()->addDays(8)]);
    $this->travel(TakeBackStalledBatch::BEAT_SECONDS + 1)->seconds();
    $job->handle($relay);
    expect($moved[0]->fresh()->status->value)->toBe('scheduled');

    $done = [sbDraft($user), sbDraft($user), sbDraft($user)];
    $job = sbStalled($user, $done, done: 1);
    foreach ([$done[1], $done[2]] as $post) {
        $post->fresh()->update(['scheduled_at' => now()->addDays(4)]);
        $relay->send($post->fresh(['user']));
    }
    $this->travel(TakeBackStalledBatch::BEAT_SECONDS + 1)->seconds();
    $job->handle($relay);
    foreach ($done as $post) {
        expect($post->fresh()->status->value)->toBe('scheduled');
    }
});

it('takes back the post that was sent but not yet on the record, and clears the time of one that never left', function () {
    sbRelay();
    $user = sbUser();
    $relay = app(SocialPostRelay::class);
    $posts = [sbDraft($user), sbDraft($user), sbDraft($user)];
    $before = Credits::total($user);
    $job = sbStalled($user, $posts, done: 1);
    $relay->send($posts[1]->fresh(['user'])); // died right after this
    $this->travel(TakeBackStalledBatch::BEAT_SECONDS + 1)->seconds();
    $job->handle($relay);
    foreach ($posts as $post) {
        expect($post->fresh()->status->value)->toBe('draft')->and($post->fresh()->scheduled_at)->toBeNull();
    }
    expect(Credits::total($user))->toBe($before);

    $next = [sbDraft($user), sbDraft($user), sbDraft($user)];
    $job = sbStalled($user, $next, done: 1);
    expect($next[1]->fresh()->scheduled_at)->not->toBeNull();
    $this->travel(TakeBackStalledBatch::BEAT_SECONDS + 1)->seconds();
    $job->handle($relay);
    expect($next[1]->fresh()->scheduled_at)->toBeNull()->and($next[0]->fresh()->status->value)->toBe('draft');
});

it('leaves a whole batch alone, one that settled, and a post about to go out', function () {
    sbRelay();
    $user = sbUser();
    $relay = app(SocialPostRelay::class);
    $posts = [sbDraft($user), sbDraft($user)];
    $job = sbStalled($user, $posts, done: 2);
    $this->travel(TakeBackStalledBatch::BEAT_SECONDS + 1)->seconds();
    $job->handle($relay);
    expect($posts[0]->fresh()->status->value)->toBe('scheduled')->and($posts[1]->fresh()->status->value)->toBe('scheduled');

    $more = [sbDraft($user), sbDraft($user)];
    $job = sbStalled($user, $more, done: 1);
    expect(TakeBackStalledBatch::settle('01BATCH'))->toBeTrue();
    $job->handle($relay);
    expect($more[0]->fresh()->status->value)->toBe('scheduled');

    $near = [sbDraft($user), sbDraft($user)];
    $job = sbStalled($user, $near, done: 1);
    $this->travelTo($near[0]->fresh()->scheduled_at->subMinute());
    $job->handle($relay);
    expect($near[0]->fresh()->status->value)->toBe('scheduled');
});

it('stops a request the job gave up on', function () {
    sbRelay();
    $user = sbUser();
    $posts = [sbDraft($user), sbDraft($user), sbDraft($user)];
    sbStalled($user, $posts, done: 1);
    $this->travel(TakeBackStalledBatch::BEAT_SECONDS + 1)->seconds();
    Queue::fake([TakeBackStalledBatch::class]);
    TakeBackStalledBatch::handOver('01BATCH', $user->id, [$posts[0]->ulid => $posts[0]->fresh()->provider_post_id], [], []);

    expect(TakeBackStalledBatch::sending('01BATCH', $posts[1]->ulid))->toBeFalse()
        ->and(TakeBackStalledBatch::settle('01BATCH'))->toBeFalse();
});

it('queues the take-back before the first send, and goes on with only the post that did not come back', function () {
    Queue::fake([TakeBackStalledBatch::class]);
    $creates = 0;
    $deletes = 0;
    Http::fake(['api.postforme.test/*' => function (HttpRequest $r) use (&$creates, &$deletes) {
        if ($r->method() === 'DELETE') {
            return ++$deletes === 1 ? Http::response(['message' => 'down'], 500) : Http::response(['ok' => true]);
        }

        return ++$creates === 3
            ? Http::response(['message' => 'boom'], 500)
            : Http::response(['id' => 'post_'.str()->random(10), 'status' => 'scheduled']);
    }]);
    $user = sbUser();
    $posts = [sbDraft($user), sbDraft($user), sbDraft($user)];
    $before = Credits::total($user);

    // Taken back in reverse: the second post is the one that gets stuck.
    sbSend($this, $user, sbItems($this, $user, $posts))->assertStatus(409)
        ->assertJsonPath('rolled_back', [$posts[0]->ulid])
        ->assertJsonPath('rollback_failed', [$posts[1]->ulid])
        ->assertJsonPath('message', fn (string $m) => ! str_contains($m, 'Nothing was scheduled'));
    expect($posts[1]->fresh()->status->value)->toBe('scheduled');

    Queue::assertPushed(TakeBackStalledBatch::class, 2);
    $job = Queue::pushed(TakeBackStalledBatch::class)->last();
    $job->handle(app(SocialPostRelay::class));
    expect($posts[1]->fresh()->status->value)->toBe('draft')
        ->and($posts[1]->fresh()->provider_post_id)->toBeNull()
        ->and(Credits::total($user))->toBe($before);
});

it('leaves a post that went out or was moved while the batch ran, and says so', function () {
    $creates = 0;
    $posts = [];
    Http::fake(['api.postforme.test/*' => function (HttpRequest $r) use (&$creates, &$posts) {
        if ($r->method() === 'POST' && ++$creates === 3) {
            SocialPost::query()->whereKey($posts[0]->id)->update(['status' => 'published']);
            SocialPost::query()->whereKey($posts[1]->id)->update(['scheduled_at' => now()->addDays(20)]);

            return Http::response(['message' => 'boom'], 500);
        }

        return Http::response(['id' => 'post_'.str()->random(10), 'status' => 'scheduled']);
    }]);
    $user = sbUser();
    $posts = [sbDraft($user), sbDraft($user), sbDraft($user)];

    $res = sbSend($this, $user, sbItems($this, $user, $posts))->assertStatus(409)
        ->assertJsonPath('rolled_back', [])->assertJsonPath('rollback_failed', [])
        ->assertJsonPath('kept', [$posts[1]->ulid, $posts[0]->ulid]);
    expect($res->json('message'))->not->toContain('Nothing was scheduled')
        ->and($posts[0]->fresh()->status->value)->toBe('published')
        ->and($posts[1]->fresh()->status->value)->toBe('scheduled');
});

/* approval: client (Space › Schedule many, 24 Dec 2026): a post whose client approves first is held, as in Compose. */

it('holds the posts whose client approves first: nothing sent or charged for them, the others go out', function () {
    sbRelay();
    $user = sbUser();
    [$out, $held] = [sbDraft($user), sbDraft($user, 'linkedin')];
    $at = now()->addDays(3)->startOfMinute();

    $this->actingAs($user)->postJson('/api/v1/social-posts/send-batch', ['posts' => [
        ['post_id' => $held->ulid, 'scheduled_at' => $at->toIso8601String(), 'approval' => 'client'],
        ['post_id' => $out->ulid, 'scheduled_at' => $at->toIso8601String()],
    ]])->assertOk()->assertJsonCount(2, 'data.scheduled');

    expect($out->fresh()->provider_post_id)->not->toBeNull()
        ->and($out->fresh()->approval)->toBeNull();
    $held->refresh();
    expect($held->status->value)->toBe('scheduled')
        ->and($held->approval?->value)->toBe('client')
        ->and($held->provider_post_id)->toBeNull()
        ->and($held->scheduled_at?->getTimestamp())->toBe($at->getTimestamp())
        ->and($held->held())->toBeTrue();
    expect(count(Http::recorded(fn (HttpRequest $r) => $r->method() === 'POST')))->toBe(1);
});

it('only client posts: no relay call, no Credits needed, no preview token from a connected app', function () {
    sbRelay();
    Queue::fake();
    $user = sbUser(credits: 0);
    $post = sbDraft($user);

    sbSend($this, $user, [['post_id' => $post->ulid, 'scheduled_at' => now()->addDays(2)->toIso8601String(), 'approval' => 'client']])->assertOk();

    expect($post->fresh()->approval?->value)->toBe('client');
    Http::assertNothingSent();
    Queue::assertNotPushed(TakeBackStalledBatch::class);
});

it('a refused send leaves the client posts drafts too', function () {
    sbRelay(failOn: 1);
    $user = sbUser();
    [$held, $out] = [sbDraft($user), sbDraft($user)];

    $this->actingAs($user)->postJson('/api/v1/social-posts/send-batch', ['posts' => [
        ['post_id' => $held->ulid, 'scheduled_at' => now()->addDay()->toIso8601String(), 'approval' => 'client'],
        ['post_id' => $out->ulid, 'scheduled_at' => now()->addDay()->toIso8601String()],
    ]])->assertStatus(409)->assertJsonPath('code', 'batch_failed');

    foreach ([$held, $out] as $p) {
        expect($p->fresh()->status->value)->toBe('draft')->and($p->fresh()->approval)->toBeNull()->and($p->fresh()->scheduled_at)->toBeNull();
    }
});

it('refuses an empty post for a client, and any approval but the client\'s', function () {
    sbRelay();
    $user = sbUser();
    $empty = sbDraft($user);
    $empty->update(['caption' => '', 'media' => null]);
    $item = ['post_id' => $empty->ulid, 'scheduled_at' => now()->addDay()->toIso8601String()];

    $this->actingAs($user)->postJson('/api/v1/social-posts/send-batch', ['posts' => [[...$item, 'approval' => 'client']]])
        ->assertStatus(409)->assertJsonPath('refused.0.code', 'empty');
    $this->actingAs($user)->postJson('/api/v1/social-posts/send-batch', ['posts' => [[...$item, 'approval' => 'awaiting']]])->assertStatus(422);
    expect($empty->fresh()->status->value)->toBe('draft');
});

it('says so when a client post could not be held after the others went out', function () {
    sbRelay();
    $user = sbUser();
    [$held, $out] = [sbDraft($user), sbDraft($user)];
    SocialPost::updating(function (SocialPost $p) use ($held) {
        if ($p->id === $held->id) {
            throw new RuntimeException('database gone');
        }
    });

    $this->actingAs($user)->postJson('/api/v1/social-posts/send-batch', ['posts' => [
        ['post_id' => $held->ulid, 'scheduled_at' => now()->addDay()->toIso8601String(), 'approval' => 'client'],
        ['post_id' => $out->ulid, 'scheduled_at' => now()->addDay()->toIso8601String()],
    ]])->assertStatus(409)->assertJsonPath('code', 'hold_failed')->assertJsonPath('scheduled', [$out->ulid]);

    expect($held->fresh()->status->value)->toBe('draft')->and($out->fresh()->status->value)->toBe('scheduled');
});
