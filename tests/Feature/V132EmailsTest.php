<?php

use App\Jobs\ExpireUnapprovedPosts;
use App\Jobs\SendSharePlanMails;
use App\Models\Handle;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\ApprovalExpired;
use App\Notifications\SharePlanDeadlineReminder;
use App\Notifications\SharePlanDigest;
use App\Notifications\SharePlanInvite;
use App\Notifications\WhatsNewMail;
use App\Support\SharePlan;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/*
 * v1.32 emails (prototype G91/G92): Share plan invite, daily digest,
 * deadline reminder, "not approved in time" to the owner, What's new.
 */

beforeEach(fn () => Notification::fake());

function v132mOwner(): array
{
    $owner = User::factory()->create(['name' => 'Rizal Tester']);
    Handle::factory()->for($owner)->create(['name' => 'rizal']);
    $account = SocialAccount::factory()->for($owner)->create(['username' => 'kopisenja']);
    $label = $owner->clientLabels()->create(['name' => 'Kopi Senja', 'color' => '#C4A27A', 'approver_email' => 'dita@kopisenja.test', 'approver_name' => 'Dita']);
    $label->accounts()->sync([$account->id]);

    return [$owner, $label, $account];
}

function v132mPost(User $owner, SocialAccount $account, array $attrs = []): SocialPost
{
    $post = SocialPost::factory()->for($owner)->create($attrs + [
        'provider_post_id' => null, 'status' => 'scheduled', 'approval' => 'client', 'scheduled_at' => now()->addDays(4), 'caption' => 'Fresh roast, slow morning',
    ]);
    $post->targets()->create(['social_account_id' => $account->id, 'status' => 'pending']);

    return $post;
}

$toDita = fn () => fn ($n, $channels, AnonymousNotifiable $to) => ($to->routes['mail'] ?? null) === 'dita@kopisenja.test';

it('invites the approver once, when the plan first has posts waiting', function () use ($toDita) {
    [$owner, $label, $account] = v132mOwner();
    SharePlan::linkFor($label);
    v132mPost($owner, $account);

    // Posts added together come in one email: it waits 15 minutes.
    (new SendSharePlanMails)->handle();
    Notification::assertNothingSent();
    v132mPost($owner, $account);

    $this->travel(16)->minutes();
    (new SendSharePlanMails)->handle();
    (new SendSharePlanMails)->handle();

    Notification::assertSentOnDemandTimes(SharePlanInvite::class, 1);
    Notification::assertSentOnDemand(SharePlanInvite::class, fn (SharePlanInvite $n) => $n->waiting === 2);
    Notification::assertSentOnDemand(SharePlanInvite::class, $toDita());
    $mail = (new SharePlanInvite(SharePlan::linkFor($label), 1, now()->toImmutable()))->toMail(new AnonymousNotifiable);
    expect($mail->subject)->toBe('Rizal shared Kopi Senja’s plan')
        ->and($mail->actionUrl)->toEndWith('/rizal/kopi-senja');
});

it('sends nothing when Ask for approval is off', function () {
    [$owner, $label, $account] = v132mOwner();
    $label->forceFill(['share_ask' => false])->save();
    SharePlan::linkFor($label);
    v132mPost($owner, $account);

    (new SendSharePlanMails)->handle();

    Notification::assertNothingSent();
});

it('emails new posts about 15 minutes after they were added, together, once', function () use ($toDita) {
    [$owner, $label, $account] = v132mOwner();
    SharePlan::linkFor($label);
    v132mPost($owner, $account);
    $this->travel(16)->minutes();
    (new SendSharePlanMails)->handle(); // the invite

    $this->travel(1)->hours();
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 0);

    v132mPost($owner, $account, ['scheduled_at' => now()->addDays(5)]);
    $this->travel(10)->minutes();
    v132mPost($owner, $account, ['scheduled_at' => now()->addDays(6)]);
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 0);

    $this->travel(6)->minutes();
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemand(SharePlanDigest::class, fn (SharePlanDigest $n, $c, $to) => $n->new === 2 && $to->routes['mail'] === 'dita@kopisenja.test');

    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 1);
});

it('sends at most six new-post emails a day; the rest come with the next', function () {
    $this->travelTo(now()->startOfDay()->addHours(6));
    [$owner, $label, $account] = v132mOwner();
    SharePlan::linkFor($label);
    foreach (range(1, 9) as $i) {
        v132mPost($owner, $account, ['scheduled_at' => now()->addDays(5)]);
        $this->travel(20)->minutes();
        (new SendSharePlanMails)->handle(); // the first one is the invite
        $this->travel(1)->minutes();
    }
    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 6);

    $this->travel(1)->days();
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 7);
    Notification::assertSentOnDemand(SharePlanDigest::class, fn (SharePlanDigest $n) => $n->new === 2);
});

it('tells the approver at once about a post that goes out within the hour, with its own time as the deadline', function () {
    [$owner, $label, $account] = v132mOwner();
    SharePlan::linkFor($label);
    $post = v132mPost($owner, $account, ['scheduled_at' => now()->addMinutes(40)]);

    (new SendSharePlanMails)->handle();
    (new SendSharePlanMails)->handle();

    Notification::assertSentOnDemand(SharePlanInvite::class, fn (SharePlanInvite $n) => $n->deadline->getTimestamp() === $post->fresh()->scheduled_at->getTimestamp());
    // The invite just told them: no reminder on top.
    Notification::assertSentOnDemandTimes(SharePlanDeadlineReminder::class, 0);
});

it('tells the approver about a waiting post moved to a near time', function () {
    [$owner, $label, $account] = v132mOwner();
    SharePlan::linkFor($label);
    $post = v132mPost($owner, $account, ['scheduled_at' => now()->addDays(9)]);
    $this->travel(16)->minutes();
    (new SendSharePlanMails)->handle(); // the invite
    $this->travel(3)->days();

    $this->actingAs($owner)->patchJson("/api/v1/social-posts/{$post->ulid}", ['scheduled_at' => now()->addHours(8)->toIso8601String()])->assertOk();
    $this->travel(16)->minutes();
    (new SendSharePlanMails)->handle();
    (new SendSharePlanMails)->handle();

    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 1);
    Notification::assertSentOnDemandTimes(SharePlanDeadlineReminder::class, 0);
});

it('lets a post due tonight past the daily cap', function () {
    $this->travelTo(now()->startOfDay()->addHours(6));
    [$owner, $label, $account] = v132mOwner();
    SharePlan::linkFor($label);
    foreach (range(1, 8) as $i) {
        v132mPost($owner, $account, ['scheduled_at' => now()->addDays(5)]);
        $this->travel(20)->minutes();
        (new SendSharePlanMails)->handle();
        $this->travel(1)->minutes();
    }
    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 6);

    v132mPost($owner, $account, ['scheduled_at' => now()->addHours(9)]);
    $this->travel(20)->minutes();
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 7);
});

it('does not remind right after an invite, for posts that waited before the plan existed', function () {
    [$owner, $label, $account] = v132mOwner();
    v132mPost($owner, $account, ['scheduled_at' => now()->addDays(4)]);
    $this->travel(56)->hours();
    SharePlan::linkFor($label);

    (new ExpireUnapprovedPosts)->handle();
    (new SendSharePlanMails)->handle(); // the invite
    $this->travel(5)->minutes();
    (new SendSharePlanMails)->handle();

    Notification::assertSentOnDemandTimes(SharePlanInvite::class, 1);
    Notification::assertSentOnDemandTimes(SharePlanDeadlineReminder::class, 0);
});

it('emails once when the label and one of its accounts both have a plan', function () {
    [$owner, $label, $account] = v132mOwner();
    SharePlan::linkFor($label);
    SharePlan::linkFor($account);
    v132mPost($owner, $account);

    $this->travel(16)->minutes();
    (new SendSharePlanMails)->handle();

    Notification::assertSentOnDemandTimes(SharePlanInvite::class, 1);
});

it('reminds the approver once, about a day before the answer deadline', function () {
    [$owner, $label, $account] = v132mOwner();
    SharePlan::linkFor($label);
    v132mPost($owner, $account, ['scheduled_at' => now()->addHours(24 * 4)]);

    $this->travel(1)->hours();
    (new SendSharePlanMails)->handle(); // the invite
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDeadlineReminder::class, 0);

    $this->travel(24 * 2)->hours();
    (new SendSharePlanMails)->handle(); // the reminder
    (new SendSharePlanMails)->handle(); // nothing more

    Notification::assertSentOnDemandTimes(SharePlanDeadlineReminder::class, 1);
});

it('tells the owner who did not answer when a post is not approved in time', function () {
    [$owner, $label, $account] = v132mOwner();
    SharePlan::linkFor($label);
    v132mPost($owner, $account, ['scheduled_at' => now()->addDays(3)]);

    $this->travel(24 * 2 + 1)->hours();
    (new ExpireUnapprovedPosts)->handle();

    Notification::assertSentTo($owner, ApprovalExpired::class, fn (ApprovalExpired $n) => $n->approver === 'Dita');
    expect((new ApprovalExpired(SocialPost::query()->firstOrFail(), 'Dita'))->toMail($owner)->subject)->toBe('1 post didn’t go out: no answer from Dita');
});

it('emails What\'s new once, only with --send', function () {
    $old = User::factory()->create(['created_at' => now()->subMonth()]);
    User::factory()->create(['created_at' => now()->addMinute()]);

    $this->artisan('cs:whats-new')->expectsOutputToContain('Would send to 1')->assertSuccessful();
    Notification::assertNothingSent();

    $this->artisan('cs:whats-new --send')->assertSuccessful();
    $this->artisan('cs:whats-new --send')->assertSuccessful();
    Notification::assertSentToTimes($old, WhatsNewMail::class, 1);
});

it('does not email the approver about a post they took their own approval back on, until the owner sends it again', function () {
    [$owner, $label, $account] = v132mOwner();
    $link = SharePlan::linkFor($label);
    $dita = User::factory()->create(['email' => 'dita@kopisenja.test']);
    $post = v132mPost($owner, $account, ['scheduled_at' => now()->addDays(9)]);
    $this->travel(16)->minutes();
    (new SendSharePlanMails)->handle(); // the invite
    Notification::assertSentOnDemandTimes(SharePlanInvite::class, 1);

    // Dita approves, then takes it back.
    $this->travel(1)->hours();
    $post->fresh()->update(['approval' => 'approved', 'approval_by' => 'Dita']);
    $this->travel(5)->minutes();
    $this->actingAs($dita, 'web')->postJson("/api/v1/a/{$link->token}/posts/{$post->ulid}/retract")->assertOk();
    expect($post->fresh()->approval->value)->toBe('client');

    $this->travel(20)->minutes();
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 0);

    // Another post still comes, counted alone.
    v132mPost($owner, $account, ['scheduled_at' => now()->addDays(9)]);
    $this->travel(20)->minutes();
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 1);
    Notification::assertSentOnDemand(SharePlanDigest::class, fn (SharePlanDigest $n) => $n->new === 1);

    // The owner changes it and sends it again: that is news.
    $this->travel(1)->minutes();
    $post->fresh()->update(['approval' => 'revision']);
    $post->fresh()->update(['approval' => 'client']);
    $this->travel(20)->minutes();
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 2);
});

it('gives an account’s own link the approver its client gets later, and invites them with time to answer', function () {
    $owner = User::factory()->create(['name' => 'Rizal Tester']);
    Handle::factory()->for($owner)->create(['name' => 'rizal']);
    $account = SocialAccount::factory()->for($owner)->create(['username' => 'kopisenja']);
    $link = SharePlan::linkFor($account);
    expect($link->approver_email)->toBeNull();

    // 40 hours ahead when the plan was made; nobody could answer yet.
    $post = v132mPost($owner, $account, ['scheduled_at' => now()->addHours(40)]);
    $this->travel(10)->hours();
    (new SendSharePlanMails)->handle();
    Notification::assertNothingSent();

    $this->actingAs($owner)->postJson('/api/v1/client-labels', [
        'name' => 'Kopi Senja', 'approver_email' => 'dita@kopisenja.test', 'account_ids' => [$account->ulid],
    ])->assertCreated();
    expect($link->fresh()->approver_email)->toBe('dita@kopisenja.test');
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanInvite::class, 1);

    // 24 h before its time has passed, but Dita was only asked 30 h before: until its time.
    $this->travel(10)->hours();
    (new ExpireUnapprovedPosts)->handle();
    expect($post->fresh()->status->value)->toBe('scheduled');
    $this->travel(21)->hours();
    (new ExpireUnapprovedPosts)->handle();
    expect($post->fresh()->status->value)->toBe('failed');
});

it('invites the new approver when the client’s approver is replaced', function () {
    [$owner, $label, $account] = v132mOwner();
    $link = SharePlan::linkFor($label);
    v132mPost($owner, $account, ['scheduled_at' => now()->addDays(9)]);
    $this->travel(16)->minutes();
    (new SendSharePlanMails)->handle();

    $this->actingAs($owner)->patchJson("/api/v1/client-labels/{$label->ulid}", ['approver_email' => 'budi@kopisenja.test'])->assertOk();
    (new SendSharePlanMails)->handle();
    (new SendSharePlanMails)->handle();

    Notification::assertSentOnDemandTimes(SharePlanInvite::class, 2);
    Notification::assertSentOnDemand(SharePlanInvite::class, fn ($n, $c, $to) => $to->routes['mail'] === 'budi@kopisenja.test');

    // Saving the client without changing the approver invites nobody again.
    $this->actingAs($owner)->patchJson("/api/v1/client-labels/{$label->ulid}", ['name' => 'Kopi Senja Baru'])->assertOk();
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanInvite::class, 2);
});

it('still reminds an approver who took their approval back within the last day, close to the deadline', function () {
    $this->travelTo(now()->startOfHour());
    [$owner, $label, $account] = v132mOwner();
    $link = SharePlan::linkFor($label);
    $dita = User::factory()->create(['email' => 'dita@kopisenja.test']);
    $post = v132mPost($owner, $account, ['scheduled_at' => now()->addHours(100)]);
    $this->travel(16)->minutes();
    (new SendSharePlanMails)->handle(); // the invite

    // Answer due 24 h before its time; taken back 16 h before that (40 h before its time).
    $post->fresh()->update(['approval' => 'approved', 'approval_by' => 'Dita']);
    $this->travelTo($post->fresh()->scheduled_at->subHours(40));
    $this->actingAs($dita, 'web')->postJson("/api/v1/a/{$link->token}/posts/{$post->ulid}/retract")->assertOk();
    $deadline = App\Support\ApprovalDeadline::for($post->fresh(), 24, now()->toImmutable());
    $this->travelTo($deadline->subHours(7));
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDeadlineReminder::class, 0);

    $this->travelTo($deadline->subHours(5));
    (new SendSharePlanMails)->handle();
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDeadlineReminder::class, 1);
    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 0);
});

it('sends the late reminder also when the normal one went out before the approval', function () {
    $this->travelTo(now()->startOfHour());
    [$owner, $label, $account] = v132mOwner();
    $link = SharePlan::linkFor($label);
    $dita = User::factory()->create(['email' => 'dita@kopisenja.test']);
    $post = v132mPost($owner, $account, ['scheduled_at' => now()->addHours(100)]);
    $slot = $post->fresh()->scheduled_at;
    $this->travel(16)->minutes();
    (new SendSharePlanMails)->handle(); // the invite

    $this->travelTo($slot->subHours(48));
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDeadlineReminder::class, 1);
    $post->fresh()->update(['approval' => 'approved', 'approval_by' => 'Dita']);
    $this->travelTo($slot->subHours(40));
    $this->actingAs($dita, 'web')->postJson("/api/v1/a/{$link->token}/posts/{$post->ulid}/retract")->assertOk();

    $this->travelTo($slot->subHours(29));
    (new SendSharePlanMails)->handle();
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDeadlineReminder::class, 2);
});

it('does not empty the approver an account link got by itself', function () {
    $owner = User::factory()->create();
    Handle::factory()->for($owner)->create(['name' => 'rizal']);
    $account = SocialAccount::factory()->for($owner)->create(['username' => 'kopisenja']);
    $link = SharePlan::linkFor($account);
    $link->forceFill(['approver_email' => 'first@kopisenja.test'])->save();

    $this->actingAs($owner)->postJson('/api/v1/client-labels', ['name' => 'Kopi Senja', 'account_ids' => [$account->ulid]])->assertCreated();
    expect($link->fresh()->approver_email)->toBe('first@kopisenja.test');

    // The client's own approver does come and go with the client.
    $label = $owner->clientLabels()->where('name', 'Kopi Senja')->firstOrFail();
    $this->actingAs($owner)->patchJson("/api/v1/client-labels/{$label->ulid}", ['approver_email' => 'dita@kopisenja.test'])->assertOk();
    expect($link->fresh()->approver_email)->toBe('dita@kopisenja.test');
    $this->actingAs($owner)->patchJson("/api/v1/client-labels/{$label->ulid}", ['approver_email' => null])->assertOk();
    expect($link->fresh()->approver_email)->toBeNull();
});

it('takes the approver off the account links when their client is removed', function () {
    $owner = User::factory()->create();
    Handle::factory()->for($owner)->create(['name' => 'rizal']);
    $account = SocialAccount::factory()->for($owner)->create(['username' => 'kopisenja']);
    $dita = User::factory()->create(['email' => 'dita@kopisenja.test']);
    $id = $this->actingAs($owner)->postJson('/api/v1/client-labels', [
        'name' => 'Kopi Senja', 'approver_email' => 'dita@kopisenja.test', 'account_ids' => [$account->ulid],
    ])->assertCreated()->json('data.id');
    $labelLink = SharePlan::linkFor($owner->clientLabels()->firstOrFail());
    $link = SharePlan::linkFor($account);
    $link->forceFill(['answer_hours' => 6])->save();
    $url = "/api/v1/share/rizal/{$link->slug}";
    $this->actingAs($dita, 'web')->getJson($url)->assertOk();

    $this->actingAs($owner)->deleteJson("/api/v1/client-labels/{$id}")->assertNoContent();

    $new = SharePlan::existing($account);
    expect($labelLink->fresh()->revoked_at)->not->toBeNull()
        ->and($new->id)->toBe($link->id)
        ->and($new->token)->not->toBe($link->token)
        ->and($new->slug)->toBe($link->slug)
        ->and($new->answer_hours)->toBe(6)
        ->and($new->approver_email)->toBeNull();
    $this->actingAs($dita, 'web')->getJson($url)->assertForbidden();
    // The address she had before is gone, so she cannot become its approver again.
    $this->actingAs($dita, 'web')->getJson("/api/v1/a/{$link->token}")->assertNotFound();
});

it('closes the old address also when the account is taken off the client first, and keeps an approver the link got by itself', function () {
    $owner = User::factory()->create();
    Handle::factory()->for($owner)->create(['name' => 'rizal']);
    $account = SocialAccount::factory()->for($owner)->create(['username' => 'kopisenja']);
    $id = $this->actingAs($owner)->postJson('/api/v1/client-labels', [
        'name' => 'Kopi Senja', 'approver_email' => 'dita@kopisenja.test', 'account_ids' => [$account->ulid],
    ])->assertCreated()->json('data.id');
    $link = SharePlan::linkFor($account);

    $this->actingAs($owner)->putJson("/api/v1/social-accounts/{$account->ulid}/client-labels", ['client_ids' => []])->assertOk();
    expect($link->fresh()->approver_email)->toBeNull()->and($link->fresh()->token)->not->toBe($link->token)
        // The calendar feed names the address, so its old URL ends as well.
        ->and($link->fresh()->calendarVersion())->toBe($link->fresh()->calendar_version)
        ->and($link->fresh()->calendarVersion())->toBeGreaterThan($link->calendarVersion());

    $link = $link->fresh();
    $link->forceFill(['approver_email' => 'first@kopisenja.test'])->save();
    $this->actingAs($owner)->patchJson("/api/v1/social-accounts/{$account->ulid}/share", ['answer_hours' => 12])->assertOk();
    $this->actingAs($owner)->deleteJson("/api/v1/client-labels/{$id}")->assertNoContent();
    expect($link->fresh()->approver_email)->toBe('first@kopisenja.test')->and($link->fresh()->token)->toBe($link->token);
});

it('hands the account link to the other client on it, and leaves it when the approver is the same or was never theirs', function () {
    $owner = User::factory()->create();
    Handle::factory()->for($owner)->create(['name' => 'rizal']);
    Subscription::factory()->for($owner)->create();
    $owner = User::query()->findOrFail($owner->id);
    [$one, $two, $three] = SocialAccount::factory()->for($owner)->count(3)->create()->all();
    $make = fn (string $name, ?string $email, array $accounts) => $this->actingAs($owner)->postJson('/api/v1/client-labels', [
        'name' => $name, 'approver_email' => $email, 'account_ids' => array_map(fn (SocialAccount $a) => $a->ulid, $accounts),
    ])->assertCreated()->json('data.id');
    $first = $make('First', 'dita@first.test', [$one, $two, $three]);
    $make('Second', 'budi@second.test', [$one]);
    $make('Third', 'dita@first.test', [$two]);
    $links = array_map(fn (SocialAccount $a) => SharePlan::linkFor($a), [$one, $two, $three]);
    $links[2]->forceFill(['approver_email' => 'someone@else.test'])->save();

    $this->actingAs($owner)->deleteJson("/api/v1/client-labels/{$first}")->assertNoContent();

    expect(SharePlan::existing($one)->approver_email)->toBe('budi@second.test')
        ->and(SharePlan::existing($one)->token)->not->toBe($links[0]->token)
        ->and(SharePlan::existing($two)->id)->toBe($links[1]->id)
        ->and(SharePlan::existing($two)->approver_email)->toBe('dita@first.test')
        ->and(SharePlan::existing($three)->id)->toBe($links[2]->id);
});

it('keeps the approver a client link got by itself when only the accounts of the client change', function () {
    $owner = User::factory()->create();
    Handle::factory()->for($owner)->create(['name' => 'rizal']);
    $account = SocialAccount::factory()->for($owner)->create(['username' => 'kopisenja']);
    $id = $this->actingAs($owner)->postJson('/api/v1/client-labels', ['name' => 'Kopi Senja'])->assertCreated()->json('data.id');
    $link = SharePlan::linkFor($owner->clientLabels()->firstOrFail());
    $link->forceFill(['approver_email' => 'dewi@kopisenja.test'])->save();

    $this->actingAs($owner)->patchJson("/api/v1/client-labels/{$id}", ['account_ids' => [$account->ulid]])->assertOk();
    expect($link->fresh()->approver_email)->toBe('dewi@kopisenja.test')->and($link->fresh()->token)->toBe($link->token);
});
