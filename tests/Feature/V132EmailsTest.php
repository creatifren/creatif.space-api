<?php

use App\Jobs\ExpireUnapprovedPosts;
use App\Jobs\SendSharePlanMails;
use App\Models\Handle;
use App\Models\SocialAccount;
use App\Models\SocialPost;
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

    (new SendSharePlanMails)->handle();
    (new SendSharePlanMails)->handle();

    Notification::assertSentOnDemandTimes(SharePlanInvite::class, 1);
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

it('sends a daily digest only for posts sent since the last email', function () use ($toDita) {
    [$owner, $label, $account] = v132mOwner();
    SharePlan::linkFor($label);
    v132mPost($owner, $account);
    (new SendSharePlanMails)->handle();

    $this->travel(25)->hours();
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 0);

    v132mPost($owner, $account, ['scheduled_at' => now()->addDays(5)]);
    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemand(SharePlanDigest::class, fn (SharePlanDigest $n, $c, $to) => $n->new === 1 && $to->routes['mail'] === 'dita@kopisenja.test');

    (new SendSharePlanMails)->handle();
    Notification::assertSentOnDemandTimes(SharePlanDigest::class, 1);
});

it('reminds the approver once, about a day before the answer deadline', function () {
    [$owner, $label, $account] = v132mOwner();
    SharePlan::linkFor($label);
    v132mPost($owner, $account, ['scheduled_at' => now()->addHours(24 + 10)]);

    (new SendSharePlanMails)->handle(); // the invite
    (new SendSharePlanMails)->handle(); // the reminder
    (new SendSharePlanMails)->handle(); // nothing more

    Notification::assertSentOnDemandTimes(SharePlanDeadlineReminder::class, 1);
});

it('tells the owner who did not answer when a post is not approved in time', function () {
    [$owner, $label, $account] = v132mOwner();
    SharePlan::linkFor($label);
    v132mPost($owner, $account, ['scheduled_at' => now()->addHours(5)]);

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
