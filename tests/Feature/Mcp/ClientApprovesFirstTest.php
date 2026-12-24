<?php

use App\Jobs\ExpireUnapprovedPosts;
use App\Jobs\SendApprovedHeldPosts;
use App\Jobs\SendSharePlanMails;
use App\Models\ClientLabel;
use App\Models\Plan;
use App\Models\SocialAccount;
use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\SharePlanInvite;
use App\Services\Analytics;
use App\Support\ApprovalConfirmation;
use App\Support\Credits;
use App\Support\SendConfirmation;
use App\Support\SharePlan;
use App\Support\SocialPostRelay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * Rizal, 24 Dec 2026: a post whose client approves first waits for that
 * client when it is scheduled or published through Claude (a connected app
 * or API key), like in the app. Every way in, and the ways around it.
 */

beforeEach(function () {
    foreach (Plan::all() as $plan) {
        $plan->update(['quotas' => [...$plan->quotas, 'social_posts_monthly' => 0, 'credits_monthly' => 0]]);
    }
    config(['services.postforme.key' => 'test-key', 'services.postforme.base_url' => 'https://api.postforme.test/v1']);
    Http::fake(['api.postforme.test/*' => fn () => Http::response(['id' => 'post_'.Str::random(10), 'status' => 'scheduled'])]);
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-20 03:00:00', 'UTC'));
    ensurePassportKeys();
});

/** @return array{0: User, 1: string} a paid owner with Credits and an API key that may do everything */
function caOwner(TestCase $test): array
{
    $owner = User::factory()->create(['email' => 'owner@studio.test']);
    Subscription::factory()->for($owner)->create();
    Credits::grant($owner, 50_000, 'Test');
    $key = $test->actingAs(User::query()->findOrFail($owner->id), 'web')
        ->postJson('/api/v1/me/api-keys', ['name' => 'Claude', 'scopes' => ['read', 'draft', 'publish', 'approve', 'approvals:decide']])
        ->assertCreated()->json('data.key');
    app('auth')->forgetGuards();

    return [User::query()->findOrFail($owner->id), $key];
}

/** An account of a client; approver null = this client does not approve. */
function caAccount(User $owner, ?string $approver = 'dina@kopi.test', array $label = []): SocialAccount
{
    $account = SocialAccount::factory()->for($owner)->create(['platform' => 'instagram']);
    ClientLabel::create(['user_id' => $owner->id, 'name' => 'Kopi Senja', 'approver_email' => $approver, 'approver_name' => $approver ? 'Dina' : null, ...$label])
        ->accounts()->attach($account->id);

    return $account;
}

function caDraft(User $owner, SocialAccount $account, array $extra = []): SocialPost
{
    $post = SocialPost::factory()->for($owner)->create(['status' => 'draft', 'provider_post_id' => null, 'scheduled_at' => null, 'approval' => null, 'caption' => 'Hello', ...$extra]);
    $post->targets()->create(['social_account_id' => $account->id, 'status' => 'pending']);

    return $post;
}

function caPreview(TestCase $test, string $key, SocialPost $post, ?string $at = null)
{
    return bearer($test, $key)->getJson("/api/v1/social-posts/{$post->ulid}/send-preview".($at ? '?scheduled_at='.urlencode($at) : ''));
}

function caSend(TestCase $test, string $key, SocialPost $post, array $body)
{
    return bearer($test, $key)->postJson("/api/v1/social-posts/{$post->ulid}/send", $body);
}

function caAt(int $days = 5): string
{
    return now()->addDays($days)->toIso8601String();
}

/** Nothing reached the relay and nothing was charged. */
function caNothingOut(User $owner, int $before): void
{
    Http::assertNothingSent();
    expect(Credits::total(User::query()->findOrFail($owner->id)))->toBe($before);
}

it('schedule: the preview says who approves first, the post waits, and it goes out after their yes', function () {
    [$owner, $key] = caOwner($this);
    $post = caDraft($owner, caAccount($owner));
    $before = Credits::total($owner);

    $preview = caPreview($this, $key, $post, caAt())->assertOk()
        ->assertJsonPath('data.client_approval.client', 'Kopi Senja')
        ->assertJsonPath('data.client_approval.approver', 'Dina');
    $res = caSend($this, $key, $post, ['scheduled_at' => caAt(), 'confirm_token' => $preview->json('data.confirm_token')])
        ->assertOk()
        ->assertJsonPath('data.approval', 'client')
        ->assertJsonPath('client_approval.approver', 'Dina');
    expect($res->json('client_approval'))->toHaveKey('share_url');

    $post->refresh();
    expect($post->status->value)->toBe('scheduled')->and($post->approval->value)->toBe('client')->and($post->provider_post_id)->toBeNull();
    caNothingOut($owner, $before);

    // The client's plan exists, so the client hears about it.
    $link = SocialApprovalLink::query()->where('kind', 'label')->where('approver_email', 'dina@kopi.test')->sole();
    $this->travel(20)->minutes();
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemand(SharePlanInvite::class);

    $client = User::factory()->create(['email' => 'dina@kopi.test']);
    app('auth')->forgetGuards();
    $this->actingAs(User::query()->findOrFail($client->id), 'web')->flushHeaders()
        ->postJson("/api/v1/a/{$link->token}/posts/{$post->ulid}/decision", ['decision' => 'approve'])->assertOk();
    (new SendApprovedHeldPosts)->handle(app(SocialPostRelay::class));
    expect($post->fresh()->approval->value)->toBe('approved')->and($post->fresh()->provider_post_id)->not->toBeNull()
        ->and(Credits::total(User::query()->findOrFail($owner->id)))->toBeLessThan($before);
});

it('publish now: refused with who approves first and what to do, and the draft stays', function () {
    [$owner, $key] = caOwner($this);
    $post = caDraft($owner, caAccount($owner));
    $before = Credits::total($owner);
    $token = caPreview($this, $key, $post)->assertOk()->assertJsonPath('data.client_approval.approver', 'Dina')->json('data.confirm_token');

    $res = caSend($this, $key, $post, ['confirm_token' => $token])->assertStatus(409)->assertJsonPath('code', 'client_approval_required')
        ->assertJsonPath('client_approval.client', 'Kopi Senja');
    expect($res->json('message'))->toContain('Dina')->and($res->json('next_step'))->toContain('schedule');
    expect($post->fresh()->status->value)->toBe('draft')->and($post->fresh()->approval)->toBeNull();
    caNothingOut($owner, $before);
});

it('several at once: only the posts of clients who approve first wait', function () {
    [$owner, $key] = caOwner($this);
    $asks = caDraft($owner, caAccount($owner));
    $free = caDraft($owner, caAccount($owner, null, ['name' => 'No approver']));
    $items = [];
    foreach ([$asks, $free] as $i => $p) {
        $items[] = ['post_id' => $p->ulid, 'scheduled_at' => caAt($i + 3), 'confirm_token' => caPreview($this, $key, $p, caAt($i + 3))->json('data.confirm_token')];
    }

    bearer($this, $key)->postJson('/api/v1/social-posts/send-batch', ['posts' => $items])->assertOk()
        ->assertJsonCount(2, 'data.scheduled')
        ->assertJsonCount(1, 'data.client_approval')
        ->assertJsonPath("data.client_approval.{$asks->ulid}.approver", 'Dina');

    expect($asks->fresh()->approval->value)->toBe('client')->and($asks->fresh()->provider_post_id)->toBeNull()
        ->and($free->fresh()->approval)->toBeNull()->and($free->fresh()->provider_post_id)->not->toBeNull();
    Http::assertSentCount(1);
});

it('several at once: a held post still needs the preview the user saw', function () {
    [$owner, $key] = caOwner($this);
    $post = caDraft($owner, caAccount($owner));

    bearer($this, $key)->postJson('/api/v1/social-posts/send-batch', ['posts' => [['post_id' => $post->ulid, 'scheduled_at' => caAt()]]])
        ->assertStatus(409)->assertJsonPath('refused.0.code', 'confirm_token_required');
    expect($post->fresh()->status->value)->toBe('draft');
});

it('a new time: a waiting post keeps waiting, and one not approved in time waits again', function () {
    [$owner, $key] = caOwner($this);
    $account = caAccount($owner);
    $before = Credits::total($owner);
    $waiting = caDraft($owner, $account, ['status' => 'scheduled', 'approval' => 'client', 'scheduled_at' => now()->addDays(4)]);
    $late = caDraft($owner, $account, ['status' => 'failed', 'approval' => 'client', 'scheduled_at' => now()->subDay(), 'fail_reason' => ExpireUnapprovedPosts::REASON]);

    foreach ([$waiting, $late] as $p) {
        bearer($this, $key)->patchJson("/api/v1/social-posts/{$p->ulid}", ['scheduled_at' => caAt(6)])->assertOk();
        expect($p->fresh()->status->value)->toBe('scheduled')->and($p->fresh()->approval->value)->toBe('client')->and($p->fresh()->provider_post_id)->toBeNull();
    }
    caNothingOut($owner, $before);
});

it('try again: a failed post the client never approved stays put; an approved one goes', function () {
    [$owner, $key] = caOwner($this);
    $account = caAccount($owner);
    $failed = function (?string $approval) use ($owner, $account) {
        $post = SocialPost::factory()->for($owner)->create(['status' => 'failed', 'provider_post_id' => 'post_'.Str::random(8), 'scheduled_at' => null, 'approval' => $approval, 'caption' => 'x']);
        $post->targets()->create(['social_account_id' => $account->id, 'status' => 'failed', 'fail_code' => 'network_rejected', 'fail_reason' => 'No']);

        return $post;
    };
    $never = $failed(null);
    $before = Credits::total($owner);

    bearer($this, $key)->getJson("/api/v1/social-posts/{$never->ulid}/retry-preview")->assertOk()
        ->assertJsonPath('data.retryable', false)->assertJsonPath('data.blocked.code', 'client_approval_required')
        ->assertJsonPath('data.blocked.client_approval.approver', 'Dina')->assertJsonMissingPath('data.confirm_token');
    // Even with a token made elsewhere.
    $token = SendConfirmation::issue($owner, $never, SendConfirmation::RETRY);
    bearer($this, $key)->postJson("/api/v1/social-posts/{$never->ulid}/retry", ['confirm_token' => $token])
        ->assertStatus(409)->assertJsonPath('code', 'client_approval_required');
    caNothingOut($owner, $before);

    bearer($this, $key)->getJson("/api/v1/social-posts/{$failed('approved')->ulid}/retry-preview")->assertOk()->assertJsonPath('data.retryable', true);
});

it('ways around it: the editor\'s own approval, a waiting draft, a post saved as sent', function () {
    [$owner, $key] = caOwner($this);
    $account = caAccount($owner);
    $before = Credits::total($owner);

    // approval: awaiting would leave the yes to the owner.
    $a = caDraft($owner, $account);
    caSend($this, $key, $a, ['scheduled_at' => caAt(), 'approval' => 'awaiting'])->assertOk()->assertJsonPath('data.approval', 'client');
    // A draft the owner still had to approve.
    $b = caDraft($owner, $account, ['approval' => 'awaiting']);
    caSend($this, $key, $b, ['scheduled_at' => caAt(), 'confirm_token' => caPreview($this, $key, $b)->json('data.confirm_token')])
        ->assertOk()->assertJsonPath('data.approval', 'client');
    // Not a draft: refused as before.
    bearer($this, $key)->postJson('/api/v1/social-posts', ['caption' => 'x', 'account_ids' => [$account->ulid], 'scheduled_at' => caAt()])
        ->assertStatus(403)->assertJsonPath('error', 'draft_only');
    // The owner's yes is for the app only.
    bearer($this, $key)->postJson("/api/v1/social-posts/{$a->ulid}/approve")->assertStatus(403);
    caNothingOut($owner, $before);
});

it('ways around it: nobody else says yes for the client through a link', function () {
    [$owner, $key] = caOwner($this);
    $account = caAccount($owner);
    $other = caAccount($owner, null, ['name' => 'No approver']);
    $post = caDraft($owner, $account, ['scheduled_at' => now()->addDays(5)]);
    $before = Credits::total($owner);
    $link = fn (array $body) => bearer($this, $key)->postJson('/api/v1/social-approval-links', $body);
    $dates = ['date_from' => '2026-11-20', 'date_to' => '2026-11-30'];

    foreach (['owner@studio.test', 'me+2@studio.test'] as $email) {
        $link(['post_ids' => [$post->ulid], 'approver_email' => $email])->assertStatus(409)
            ->assertJsonPath('code', 'client_approval_required')->assertJsonPath('client_approval.approver', 'Dina');
        $link([...$dates, 'approver_email' => $email])->assertStatus(409)->assertJsonPath('code', 'client_approval_required');
        $link([...$dates, 'approver_email' => $email, 'channel_ids' => [$account->ulid]])->assertStatus(409);
    }
    expect($post->fresh()->status->value)->toBe('draft')->and(SocialApprovalLink::query()->count())->toBe(0);

    // The client themselves, or channels nobody approves: as before.
    $link(['post_ids' => [$post->ulid], 'approver_email' => 'Dina@kopi.test'])->assertCreated();
    $link([...$dates, 'approver_email' => 'me+2@studio.test', 'channel_ids' => [$other->ulid]])->assertCreated();
    caNothingOut($owner, $before);
});

it('ways around it: a held post is answered by its own client only, on any link', function (string $way) {
    [$owner, $key] = caOwner($this);
    $dina = caAccount($owner);
    // Another client of the owner's, approved by the owner themselves.
    $own = caAccount($owner, 'owner@studio.test', ['name' => 'Zeta', 'approver_name' => 'Me']);
    $open = caAccount($owner, null, ['name' => 'No approver']);
    $post = caDraft($owner, $dina);
    foreach ([$own, $open] as $a) {
        $post->targets()->create(['social_account_id' => $a->id, 'status' => 'pending']);
    }
    $before = Credits::total($owner);
    $at = caAt();
    $token = caPreview($this, $key, $post, $at)->assertJsonPath('data.client_approval.approver', 'Dina')->json('data.confirm_token');
    $way === 'batch'
        ? bearer($this, $key)->postJson('/api/v1/social-posts/send-batch', ['posts' => [['post_id' => $post->ulid, 'scheduled_at' => $at, 'confirm_token' => $token]]])->assertOk()
        : caSend($this, $key, $post, ['scheduled_at' => $at, 'confirm_token' => $token])->assertOk();

    // A fixed link to the other client's address, or a new client on Dina's channel: refused, or no use.
    bearer($this, $key)->postJson('/api/v1/social-approval-links', ['post_ids' => [$post->ulid], 'approver_email' => 'owner@studio.test'])->assertStatus(409);
    // A plan over a channel nobody approves also shows this post.
    $plan = bearer($this, $key)->postJson('/api/v1/social-approval-links', [
        'date_from' => '2026-11-20', 'date_to' => '2026-12-10', 'approver_email' => 'me+2@studio.test', 'channel_ids' => [$open->ulid],
    ])->assertCreated()->json('data.id');
    $second = User::query()->findOrFail(User::factory()->create(['email' => 'me+2@studio.test'])->id);
    app('auth')->forgetGuards();
    $link = SocialApprovalLink::query()->where('ulid', $plan)->sole();
    $web = $this->actingAs($second, 'web')->flushHeaders();
    $web->postJson("/api/v1/a/{$link->token}/posts/{$post->ulid}/decision", ['decision' => 'approve'])->assertStatus(422)->assertJsonPath('reason', 'other_approver');
    $web->postJson("/api/v1/a/{$link->token}/approve-all", ['post_ids' => [$post->ulid]])->assertStatus(422);
    expect($post->fresh()->approval->value)->toBe('client');
    caNothingOut($owner, $before);

    // Dina still can.
    $dinas = SocialApprovalLink::query()->where('approver_email', 'dina@kopi.test')->sole();
    $client = User::query()->findOrFail(User::factory()->create(['email' => 'dina@kopi.test'])->id);
    app('auth')->forgetGuards();
    $this->actingAs($client, 'web')->postJson("/api/v1/a/{$dinas->token}/posts/{$post->ulid}/decision", ['decision' => 'approve'])->assertOk();
    expect($post->fresh()->approval->value)->toBe('approved');
})->with(['single', 'batch']);

it('ways around it: a post sent to the client on a link is held for them too', function () {
    [$owner, $key] = caOwner($this);
    $post = caDraft($owner, caAccount($owner), ['scheduled_at' => now()->addDays(5)]);
    $open = caAccount($owner, null, ['name' => 'No approver']);
    $post->targets()->create(['social_account_id' => $open->id, 'status' => 'pending']);
    $link = fn (array $body) => bearer($this, $key)->postJson('/api/v1/social-approval-links', $body)->assertCreated()->json('data.id');
    $link(['post_ids' => [$post->ulid], 'approver_email' => 'dina@kopi.test']);
    $plan = SocialApprovalLink::query()->where('ulid', $link([
        'date_from' => '2026-11-20', 'date_to' => '2026-12-10', 'approver_email' => 'me+2@studio.test', 'channel_ids' => [$open->ulid],
    ]))->sole();

    $second = User::query()->findOrFail(User::factory()->create(['email' => 'me+2@studio.test'])->id);
    app('auth')->forgetGuards();
    $this->flushHeaders()->actingAs($second, 'web')->postJson("/api/v1/a/{$plan->token}/posts/{$post->ulid}/decision", ['decision' => 'approve'])
        ->assertStatus(422)->assertJsonPath('reason', 'other_approver');
    expect($post->fresh()->approval->value)->toBe('client');
    Http::assertNothingSent();
});

it('only the client it waits for gets the email', function () {
    [$owner, $key] = caOwner($this);
    $post = caDraft($owner, caAccount($owner));
    $eves = caAccount($owner, 'eve@teh.test', ['name' => 'Teh Pagi', 'approver_name' => 'Eve']);
    $post->targets()->create(['social_account_id' => $eves->id, 'status' => 'pending']);
    SharePlan::linkFor(ClientLabel::query()->where('name', 'Teh Pagi')->sole());
    $at = caAt();
    caSend($this, $key, $post, ['scheduled_at' => $at, 'confirm_token' => caPreview($this, $key, $post, $at)->json('data.confirm_token')])->assertOk();

    $this->travel(20)->minutes();
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanInvite::class, 1);
    Notification::assertSentOnDemand(SharePlanInvite::class, fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === 'dina@kopi.test');
});

it('the owner can still send a held post to somebody else by hand, in the app', function (bool $added) {
    [$owner, $key] = caOwner($this);
    $post = caDraft($owner, caAccount($owner));
    $at = caAt();
    caSend($this, $key, $post, ['scheduled_at' => $at, 'confirm_token' => caPreview($this, $key, $post, $at)->json('data.confirm_token')])->assertOk();

    app('auth')->forgetGuards();
    $web = $this->flushHeaders()->actingAs($owner, 'web');
    $first = $added ? caDraft($owner, caAccount($owner, null, ['name' => 'Other']), ['scheduled_at' => now()->addDays(4)]) : $post;
    $id = $web->postJson('/api/v1/social-approval-links', ['post_ids' => [$first->ulid], 'approver_email' => 'budi@kopi.test'])->assertCreated()->json('data.id');
    if ($added) {
        $web->patchJson("/api/v1/social-approval-links/{$id}", ['add_post_ids' => [$post->ulid]])->assertOk();
    }
    $token = SocialApprovalLink::query()->where('ulid', $id)->sole()->token;
    $budi = User::query()->findOrFail(User::factory()->create(['email' => 'budi@kopi.test'])->id);
    app('auth')->forgetGuards();
    $this->actingAs($budi, 'web')->postJson("/api/v1/a/{$token}/posts/{$post->ulid}/decision", ['decision' => 'approve'])->assertOk();
})->with(['a new link' => false, 'added to a link' => true]);

it('ways around it: a link made in the app to themselves is not approved through Claude either', function () {
    [$owner, $key] = caOwner($this);
    $post = caDraft($owner, caAccount($owner), ['status' => 'scheduled', 'approval' => 'client', 'scheduled_at' => now()->addDays(5)]);
    $before = Credits::total($owner);
    $link = SocialApprovalLink::create(['user_id' => $owner->id, 'title' => 'x', 'approver_email' => 'owner@studio.test']);
    $link->posts()->attach($post->id);

    bearer($this, $key)->getJson("/api/v1/me/approvals/{$post->ulid}/preview?".http_build_query(['link' => $link->ulid, 'decision' => 'approve']))
        ->assertStatus(409)->assertJsonPath('code', 'client_approval_required');
    $token = ApprovalConfirmation::issue($owner, $link, $post->fresh(), 'approve', null);
    bearer($this, $key)->postJson("/api/v1/me/approvals/{$post->ulid}/decision", ['link' => $link->ulid, 'decision' => 'approve', 'confirm_token' => $token])
        ->assertStatus(409)->assertJsonPath('code', 'client_approval_required');
    expect($post->fresh()->approval->value)->toBe('client');
    caNothingOut($owner, $before);
});

it('a post the network would refuse is not sent to the client', function () {
    [$owner, $key] = caOwner($this);
    $post = caDraft($owner, caAccount($owner), ['media' => null]);
    $token = caPreview($this, $key, $post, caAt())->assertJsonPath('data.problems.0.code', 'needs_media')->json('data.confirm_token');

    caSend($this, $key, $post, ['scheduled_at' => caAt(), 'confirm_token' => $token])->assertStatus(422)->assertJsonPath('code', 'publish_preflight_failed');
    bearer($this, $key)->postJson('/api/v1/social-posts/send-batch', ['posts' => [['post_id' => $post->ulid, 'scheduled_at' => caAt(), 'confirm_token' => $token]]])
        ->assertStatus(409)->assertJsonPath('refused.0.code', 'publish_preflight_failed');
    expect($post->fresh()->status->value)->toBe('draft')->and($post->fresh()->approval)->toBeNull();
});

it('a channel that needs reconnecting is said before the client is asked', function () {
    [$owner, $key] = caOwner($this);
    $account = caAccount($owner);
    $post = caDraft($owner, $account);
    $token = caPreview($this, $key, $post, caAt())->json('data.confirm_token');
    $account->forceFill(['status' => 'disconnected'])->save();

    caSend($this, $key, $post, ['scheduled_at' => caAt(), 'confirm_token' => $token])->assertStatus(422);
    expect($post->fresh()->status->value)->toBe('draft');
});

it('try again: only the channels that failed decide who is asked', function () {
    [$owner, $key] = caOwner($this);
    $asks = caAccount($owner);
    $free = caAccount($owner, null, ['name' => 'No approver']);
    $post = SocialPost::factory()->for($owner)->create(['status' => 'published', 'provider_post_id' => 'post_p', 'scheduled_at' => null, 'approval' => null]);
    $post->targets()->create(['social_account_id' => $asks->id, 'status' => 'published']);
    $post->targets()->create(['social_account_id' => $free->id, 'status' => 'failed', 'fail_code' => 'network_rejected']);

    bearer($this, $key)->getJson("/api/v1/social-posts/{$post->ulid}/retry-preview")->assertOk()->assertJsonPath('data.retryable', true);
});

it('who approves changed after the preview: nothing happens until the user sees a new one', function (?string $first, ?string $then) {
    [$owner, $key] = caOwner($this);
    $account = caAccount($owner, $first);
    $post = caDraft($owner, $account);
    $before = Credits::total($owner);
    $token = caPreview($this, $key, $post, caAt())->json('data.confirm_token');
    ClientLabel::query()->update(['approver_email' => $then]);

    caSend($this, $key, $post, ['scheduled_at' => caAt(), 'confirm_token' => $token])->assertStatus(409)->assertJsonPath('code', 'preview_stale');
    bearer($this, $key)->postJson('/api/v1/social-posts/send-batch', ['posts' => [['post_id' => $post->ulid, 'scheduled_at' => caAt(), 'confirm_token' => $token]]])
        ->assertStatus(409)->assertJsonPath('code', 'preview_stale');
    expect($post->fresh()->status->value)->toBe('draft');
    caNothingOut($owner, $before);
})->with([
    'started to ask' => [null, 'dina@kopi.test'],
    'stopped asking' => ['dina@kopi.test', null],
    'someone else' => ['dina@kopi.test', 'budi@kopi.test'],
]);

it('clients who do not approve: nothing changes', function (?string $approver, array $label, array $settings) {
    [$owner, $key] = caOwner($this);
    $owner->forceFill(['social_settings' => $settings])->save();
    $post = caDraft($owner, caAccount($owner, $approver, $label));

    $token = caPreview($this, $key, $post)->assertOk()->assertJsonPath('data.client_approval', null)->json('data.confirm_token');
    caSend($this, $key, $post, ['confirm_token' => $token])->assertOk()->assertJsonPath('data.approval', null)->assertJsonMissingPath('client_approval');
    expect($post->fresh()->provider_post_id)->not->toBeNull();
    Http::assertSentCount(1);
    expect(SocialApprovalLink::query()->count())->toBe(0);
})->with([
    'no approver' => [null, [], []],
    'Ask for approval off' => ['dina@kopi.test', ['share_ask' => false], []],
    'new plans start view only' => ['dina@kopi.test', [], ['approval_default' => false]],
]);

it('picks the client the app picks: the first by name that asks, on any of the post\'s accounts', function () {
    [$owner] = caOwner($this);
    $a = caAccount($owner, 'z@z.test', ['name' => 'Zeta', 'approver_name' => 'Zed']);
    $b = caAccount($owner, null, ['name' => 'Alpha']);
    $c = caAccount($owner, 'm@m.test', ['name' => 'Mitra', 'approver_name' => 'Mia']);
    $post = caDraft($owner, $a);
    foreach ([$b, $c] as $x) {
        $post->targets()->create(['social_account_id' => $x->id, 'status' => 'pending']);
    }

    expect(SharePlan::askingLabel($post)?->name)->toBe('Mitra');
});

it('in the app: Publish now waits for a client who approves first, a new post and a draft', function () {
    [$owner] = caOwner($this);
    $account = caAccount($owner);
    $post = caDraft($owner, $account);
    $before = Credits::total($owner);
    $count = SocialPost::query()->count();
    $web = $this->flushHeaders()->actingAs($owner, 'web');

    $web->postJson("/api/v1/social-posts/{$post->ulid}/send", [])
        ->assertStatus(409)->assertJsonPath('code', 'client_approval_required')->assertJsonPath('client_approval.approver', 'Dina');
    $web->postJson('/api/v1/social-posts', ['caption' => 'New', 'account_ids' => [$account->ulid], 'media' => [['url' => 'https://x.test/a.jpg']]])
        ->assertStatus(409)->assertJsonPath('code', 'client_approval_required');
    expect($post->fresh()->status->value)->toBe('draft')->and(SocialPost::query()->count())->toBe($count);
    caNothingOut($owner, $before);
});

it('in the app: with a time it waits, also from a screen that did not ask', function (string $way) {
    [$owner] = caOwner($this);
    $account = caAccount($owner);
    $before = Credits::total($owner);
    $web = $this->flushHeaders()->actingAs($owner, 'web');
    if ($way === 'new') {
        $id = $web->postJson('/api/v1/social-posts', ['caption' => 'New', 'account_ids' => [$account->ulid], 'media' => [['url' => 'https://x.test/a.jpg']], 'scheduled_at' => caAt()])
            ->assertCreated()->assertJsonPath('client_approval.approver', 'Dina')->json('data.id');
        $post = SocialPost::query()->where('ulid', $id)->sole();
    } else {
        $post = caDraft($owner, $account);
        $way === 'draft'
            ? $web->postJson("/api/v1/social-posts/{$post->ulid}/send", ['scheduled_at' => caAt()])->assertOk()->assertJsonPath('data.approval', 'client')
            : $web->postJson('/api/v1/social-posts/send-batch', ['posts' => [['post_id' => $post->ulid, 'scheduled_at' => caAt()]]])->assertOk();
    }

    $post->refresh();
    expect($post->status->value)->toBe('scheduled')->and($post->approval->value)->toBe('client')->and($post->provider_post_id)->toBeNull()
        ->and($post->raw_payload)->toBeNull();
    expect(SocialApprovalLink::query()->where('approver_email', 'dina@kopi.test')->count())->toBe(1);
    caNothingOut($owner, $before);
})->with(['new', 'draft', 'batch']);

it('in the app: try again waits too, unless the client had approved it', function (?string $approval, ?string $by, int $status) {
    [$owner] = caOwner($this);
    $post = SocialPost::factory()->for($owner)->create(['status' => 'failed', 'provider_post_id' => 'post_f', 'scheduled_at' => null, 'approval' => $approval, 'approval_by' => $by, 'caption' => 'x']);
    $post->targets()->create(['social_account_id' => caAccount($owner)->id, 'status' => 'failed', 'fail_code' => 'network_rejected']);

    $this->flushHeaders()->actingAs($owner, 'web')->getJson("/api/v1/social-posts/{$post->ulid}/retry-preview")->assertOk()->assertJsonPath('data.retryable', $status === 200);
    $this->postJson("/api/v1/social-posts/{$post->ulid}/retry")->assertStatus($status);
    $status === 200 ? Http::assertSentCount(1) : Http::assertNothingSent();
})->with(['never approved' => [null, null, 409], 'approved' => ['approved', 'Dina', 200], 'approved, then it could not be sent' => [null, 'Dina', 200]]);

it('in the app: clients who do not approve publish right away as before', function () {
    [$owner] = caOwner($this);
    $account = caAccount($owner, null);
    $post = caDraft($owner, $account);
    $web = $this->flushHeaders()->actingAs($owner, 'web');

    $web->postJson("/api/v1/social-posts/{$post->ulid}/send", [])->assertOk()->assertJsonPath('data.approval', null)->assertJsonMissingPath('client_approval');
    $web->postJson('/api/v1/social-posts', ['caption' => 'New', 'account_ids' => [$account->ulid], 'media' => [['url' => 'https://x.test/a.jpg']]])
        ->assertCreated()->assertJsonPath('data.approval', null);
    Http::assertSentCount(2);
    expect(SocialApprovalLink::query()->count())->toBe(0);
});

it('counts what was scheduled before without the client, and changes nothing', function () {
    [$owner] = caOwner($this);
    $asks = caAccount($owner);
    $free = caAccount($owner, null, ['name' => 'No approver']);
    $at = ['status' => 'scheduled', 'scheduled_at' => now()->addDays(3)];
    $old = caDraft($owner, $asks, $at);
    caDraft($owner, $asks, [...$at, 'scheduled_at' => now()->addDays(30)]);
    caDraft($owner, $asks, [...$at, 'approval' => 'client']);
    caDraft($owner, $asks, ['status' => 'published', 'scheduled_at' => now()->subDay()]);
    caDraft($owner, $free, $at);
    $fake = Analytics::fake();

    $this->artisan('approvals:count-unasked')
        ->expectsOutput('{"scheduled":3,"unasked":2,"unasked_internal":0,"unasked_next_7_days":1,"unasked_owners":1}')->assertSuccessful();

    expect($old->fresh()->approval)->toBeNull()->and($old->fresh()->status->value)->toBe('scheduled');
    expect(json_encode($fake))->not->toContain('owner@studio.test');
    Http::assertNothingSent();
});
