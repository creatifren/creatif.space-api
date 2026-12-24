<?php

use App\Enums\ActivityAction;
use App\Jobs\ExpireUnapprovedPosts;
use App\Models\Activity;
use App\Models\ClientLabel;
use App\Models\Handle;
use App\Models\SocialAccount;
use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Models\Subscription;
use App\Models\User;
use App\Support\SharePlan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * Prototype v1.32 → live, step 1 (Rizal "yess gass live", 20 Dec 2026):
 * Share plan links, "not approved in time", version history, edit an
 * approved post, Space board, Saved captions, What's new.
 */

/** An owner with a handle, one label "Kopi Senja" with one Instagram account and its approver. */
function v132Owner(): array
{
    $owner = User::factory()->create(['name' => 'Rizal']);
    Handle::factory()->for($owner)->create(['name' => 'rizal']);
    $account = SocialAccount::factory()->for($owner)->create(['username' => 'kopisenja']);
    $label = $owner->clientLabels()->create(['name' => 'Kopi Senja', 'color' => '#C4A27A', 'approver_email' => 'dewi@kopi.test']);
    $label->accounts()->sync([$account->id]);

    return [$owner, $label, $account];
}

function v132Post(User $owner, SocialAccount $account, array $attrs = []): SocialPost
{
    $post = SocialPost::factory()->for($owner)->create($attrs + [
        'provider_post_id' => null, 'status' => 'scheduled', 'approval' => 'client', 'scheduled_at' => now()->addDays(3),
    ]);
    $post->targets()->create(['social_account_id' => $account->id, 'status' => 'pending']);

    return $post;
}

describe('Share plan', function () {
    it('gives a label one fixed link creatif.space/{handle}/{slug}, made on first use', function () {
        [$owner, $label] = v132Owner();

        $first = $this->actingAs($owner)->getJson("/api/v1/client-labels/{$label->ulid}/share")
            ->assertOk()
            ->assertJsonPath('data.kind', 'label')
            ->assertJsonPath('data.slug', 'kopi-senja')
            ->assertJsonPath('data.url', rtrim((string) config('app.public_url'), '/').'/rizal/kopi-senja')
            ->assertJsonPath('data.ask_for_approval', true)
            ->assertJsonPath('data.answer_hours', 24)
            ->json('data.id');

        $this->actingAs($owner)->getJson("/api/v1/client-labels/{$label->ulid}/share")->assertJsonPath('data.id', $first);
        expect(SocialApprovalLink::query()->where('kind', 'label')->count())->toBe(1);
        $this->actingAs($owner)->getJson('/api/v1/shared-plans')->assertJsonCount(1, 'data');
    });

    it('changes the address, the switch and the answer hours; refuses a taken address', function () {
        [$owner, $label, $account] = v132Owner();

        $this->actingAs($owner)->patchJson("/api/v1/client-labels/{$label->ulid}/share", ['slug' => 'kopi', 'ask_for_approval' => false, 'answer_hours' => 48])
            ->assertOk()
            ->assertJsonPath('data.slug', 'kopi')
            ->assertJsonPath('data.ask_for_approval', false)
            ->assertJsonPath('data.answer_hours', 48);

        $this->actingAs($owner)->patchJson("/api/v1/social-accounts/{$account->ulid}/share", ['slug' => 'kopi'])
            ->assertUnprocessable()->assertJsonValidationErrors(['slug']);
        $this->actingAs($owner)->patchJson("/api/v1/client-labels/{$label->ulid}/share", ['slug' => 'Bad Slug!'])
            ->assertUnprocessable();
    });

    it('opens only for the approver after signing in, with the token for decisions', function () {
        [$owner, $label, $account] = v132Owner();
        $post = v132Post($owner, $account);
        $draft = v132Post($owner, $account, ['status' => 'draft', 'approval' => null]);
        SharePlan::linkFor($label);

        $this->getJson('/api/v1/share/rizal/kopi-senja')->assertStatus(401)->assertJsonPath('reason', 'sign_in_required');

        $stranger = User::factory()->create(['email' => 'someone@else.test']);
        $this->actingAs($stranger, 'web')->getJson('/api/v1/share/rizal/kopi-senja')
            ->assertForbidden()->assertJsonPath('reason', 'approver_mismatch');

        $dewi = User::factory()->create(['email' => 'dewi@kopi.test']);
        $res = $this->actingAs($dewi, 'web')->getJson('/api/v1/share/rizal/kopi-senja')
            ->assertOk()
            ->assertJsonPath('data.kind', 'share')
            ->assertJsonPath('data.title', null)
            ->assertJsonPath('data.share.ask_for_approval', true);
        $ids = collect($res->json('data.posts'))->pluck('id');
        expect($ids)->toContain($post->ulid)->not->toContain($draft->ulid)
            ->and(collect($res->json('data.posts'))->firstWhere('id', $post->ulid)['decidable'])->toBeTrue();

        $token = $res->json('data.token');
        $this->actingAs($dewi, 'web')->postJson("/api/v1/a/{$token}/posts/{$post->ulid}/decision", ['decision' => 'revise', 'reason' => 'Warmer photo please'])
            ->assertOk();
        expect($post->refresh()->approval->value)->toBe('revision');
    });

    it('sends the approver a sign-in link from the Share plan page that comes back to it (G37)', function () {
        Notification::fake();
        [$owner, $label] = v132Owner();
        $link = SharePlan::linkFor($label);

        $this->postJson('/api/v1/share/rizal/kopi-senja/email-link', ['email' => 'dewi@kopi.test'])->assertStatus(202);
        $this->postJson('/api/v1/share/rizal/kopi-senja/email-link', ['email' => 'someone@else.test'])->assertStatus(202);
        $this->postJson('/api/v1/share/rizal/nope/email-link', ['email' => 'dewi@kopi.test'])->assertNotFound();
        Notification::assertSentOnDemandTimes(\App\Notifications\ApproverSignInLink::class, 1);

        $row = DB::table('approver_login_tokens')->where('social_approval_link_id', $link->id)->first();
        expect($row)->not->toBeNull()->and($row->email)->toBe('dewi@kopi.test');
        DB::table('approver_login_tokens')->where('id', $row->id)->update(['token_hash' => hash('sha256', 'known-token')]);

        $this->get('/auth/approver-link/known-token')
            ->assertRedirect(rtrim((string) config('app.public_url'), '/').'/rizal/kopi-senja');
        $this->getJson('/api/v1/share/rizal/kopi-senja')->assertOk()->assertJsonPath('data.kind', 'share');
    });

    it('starts a new plan as Post settings says, and leaves the plans that exist alone', function () {
        [$owner, $label, $account] = v132Owner();
        $this->actingAs($owner)->getJson("/api/v1/client-labels/{$label->ulid}/share")->assertJsonPath('data.ask_for_approval', true);

        $this->patchJson('/api/v1/me/social-settings', ['approval_default' => false])->assertOk();
        $this->getJson("/api/v1/client-labels/{$label->ulid}/share")->assertJsonPath('data.ask_for_approval', true);
        $this->getJson("/api/v1/social-accounts/{$account->ulid}/share")->assertJsonPath('data.ask_for_approval', false);

        // Turned on by hand, then the link is made again: the plan's own switch stays.
        $this->patchJson("/api/v1/social-accounts/{$account->ulid}/share", ['ask_for_approval' => true])->assertJsonPath('data.ask_for_approval', true);
        SocialApprovalLink::query()->where('kind', 'account')->update(['revoked_at' => now()]);
        $this->getJson("/api/v1/social-accounts/{$account->ulid}/share")->assertJsonPath('data.ask_for_approval', true);
    });

    it('tells Compose the same as the plan will do, before the first link exists', function () {
        [$owner, $label] = v132Owner();
        $this->actingAs($owner)->getJson("/api/v1/client-labels/{$label->ulid}")->assertJsonPath('data.share_ask', true);

        $this->patchJson('/api/v1/me/social-settings', ['approval_default' => false])->assertOk();
        $this->getJson("/api/v1/client-labels/{$label->ulid}")->assertJsonPath('data.share_ask', false);
        $this->getJson("/api/v1/client-labels/{$label->ulid}/share")->assertJsonPath('data.ask_for_approval', false);
    });

    it('never turns approval off on a plan whose post already waits for the client', function () {
        [$owner, $label, $account] = v132Owner();
        $post = v132Post($owner, $account);
        $this->actingAs($owner)->patchJson('/api/v1/me/social-settings', ['approval_default' => false])->assertOk();

        $this->getJson("/api/v1/client-labels/{$label->ulid}")->assertJsonPath('data.share_ask', true);
        $this->getJson("/api/v1/client-labels/{$label->ulid}/share")->assertJsonPath('data.ask_for_approval', true);

        $dewi = User::factory()->create(['email' => 'dewi@kopi.test']);
        $res = $this->actingAs($dewi, 'web')->getJson('/api/v1/share/rizal/kopi-senja')->assertOk();
        expect(collect($res->json('data.posts'))->firstWhere('id', $post->ulid)['decidable'])->toBeTrue();
    });

    it('is view only when Ask for approval is off', function () {
        [$owner, $label, $account] = v132Owner();
        $post = v132Post($owner, $account);
        $label->forceFill(['share_ask' => false])->save();
        SharePlan::linkFor($label);

        $dewi = User::factory()->create(['email' => 'dewi@kopi.test']);
        $res = $this->actingAs($dewi, 'web')->getJson('/api/v1/share/rizal/kopi-senja')->assertOk();
        expect(collect($res->json('data.posts'))->firstWhere('id', $post->ulid)['decidable'])->toBeFalse();
    });

    it('answers 404 for an unknown address and 409 once turned off', function () {
        [$owner, $label] = v132Owner();
        $link = SharePlan::linkFor($label);
        $dewi = User::factory()->create(['email' => 'dewi@kopi.test']);

        $this->actingAs($dewi, 'web')->getJson('/api/v1/share/rizal/nope')->assertNotFound();
        $link->forceFill(['revoked_at' => now()])->save();
        $this->actingAs($dewi, 'web')->getJson('/api/v1/share/rizal/kopi-senja')->assertStatus(409);
    });

    it('follows its label when the approver changes', function () {
        [$owner, $label] = v132Owner();
        $link = SharePlan::linkFor($label);

        $this->actingAs($owner)->patchJson("/api/v1/client-labels/{$label->ulid}", ['approver_email' => 'Budi@Kopi.test'])->assertOk();
        expect($link->refresh()->approver_email)->toBe('budi@kopi.test');
    });
});

describe('not approved in time', function () {
    beforeEach(fn () => Notification::fake());

    it('stops a post still waiting inside its Share plan deadline, and tells the owner', function () {
        [$owner, $label, $account] = v132Owner();
        SharePlan::linkFor($label);
        $soon = v132Post($owner, $account, ['scheduled_at' => now()->addDays(3)]);
        $later = v132Post($owner, $account, ['scheduled_at' => now()->addDays(6)]);

        $this->travel(24 * 2 + 1)->hours();
        (new ExpireUnapprovedPosts)->handle();

        expect($soon->refresh()->status->value)->toBe('failed')
            ->and($soon->fail_reason)->toBe(ExpireUnapprovedPosts::REASON)
            ->and($later->refresh()->status->value)->toBe('scheduled')
            // The owner is told once (the notice is claimed).
            ->and($soon->failure_notified_at)->not->toBeNull();
    });

    it('keeps a post sent at short notice approvable until its time', function (float $hours) {
        [$owner, $label, $account] = v132Owner();
        SharePlan::linkFor($label);
        $post = v132Post($owner, $account, ['scheduled_at' => now()->addMinutes((int) ($hours * 60))]);

        (new ExpireUnapprovedPosts)->handle();
        expect($post->refresh()->status->value)->toBe('scheduled');

        $this->travel((int) ($hours * 60) - 5)->minutes();
        (new ExpireUnapprovedPosts)->handle();
        expect($post->refresh()->status->value)->toBe('scheduled');

        $this->travel(6)->minutes();
        (new ExpireUnapprovedPosts)->handle();
        expect($post->refresh()->status->value)->toBe('failed');
    })->with(['two hours' => 2, 'ten hours' => 10, 'just over a day' => 24.1]);

    it('leaves a post alone while an approval is under way', function () {
        [$owner, , $account] = v132Owner();
        $post = v132Post($owner, $account, ['scheduled_at' => now()->subMinute()]);

        $lock = Cache::lock("social-post:{$post->id}:approve", 60);
        $lock->get();
        (new ExpireUnapprovedPosts)->handle();
        expect($post->refresh()->status->value)->toBe('scheduled');

        $lock->release();
        (new ExpireUnapprovedPosts)->handle();
        expect($post->refresh()->status->value)->toBe('failed');
    });

    it('does the same for a waiting post moved to a near time', function () {
        [$owner, $label, $account] = v132Owner();
        SharePlan::linkFor($label);
        $post = v132Post($owner, $account, ['scheduled_at' => now()->addDays(9)]);
        $this->travel(3)->days();

        $this->actingAs($owner)->patchJson("/api/v1/social-posts/{$post->ulid}", ['scheduled_at' => now()->addHours(8)->toIso8601String()])->assertOk();
        (new ExpireUnapprovedPosts)->handle();

        expect($post->refresh()->status->value)->toBe('scheduled');
    });

    it('goes back to the approver when a late post gets a new time', function (string $approval) {
        [$owner, $label, $account] = v132Owner();
        SharePlan::linkFor($label);
        $post = v132Post($owner, $account, ['approval' => $approval, 'scheduled_at' => now()->subMinute()]);
        (new ExpireUnapprovedPosts)->handle();
        expect($post->refresh()->status->value)->toBe('failed');

        // Without a time it says what to do.
        $this->actingAs($owner)->patchJson("/api/v1/social-posts/{$post->ulid}", ['caption' => 'New words'])
            ->assertStatus(422)->assertJsonPath('code', 'needs_new_time');

        $this->actingAs($owner)->patchJson("/api/v1/social-posts/{$post->ulid}", ['scheduled_at' => now()->addHours(3)->toIso8601String()])
            ->assertOk()->assertJsonPath('data.status', 'scheduled');
        expect($post->refresh()->approval->value)->toBe($approval === 'revision' ? 'client' : $approval)
            ->and($post->fail_reason)->toBeNull()
            ->and($post->failure_notified_at)->toBeNull();

        if ($approval !== 'awaiting') {
            expect($post->versions()->where('kind', 'resent')->count())->toBe(1);
        }
        expect(Activity::query()->where('action', ActivityAction::PostReschedule->value)->where('subject_id', $post->ulid)->count())->toBe(1);

        // It waits until its new time, and a second miss is told again.
        (new ExpireUnapprovedPosts)->handle();
        expect($post->refresh()->status->value)->toBe('scheduled');
        $this->travel(4)->hours();
        (new ExpireUnapprovedPosts)->handle();
        expect($post->refresh()->status->value)->toBe('failed')
            ->and($post->failure_notified_at)->not->toBeNull();
    })->with(['client', 'awaiting', 'revision']);

    it('takes the edits sent along with the new time', function () {
        [$owner, $label, $account] = v132Owner();
        SharePlan::linkFor($label);
        $post = v132Post($owner, $account, ['caption' => 'Old words', 'first_comment' => '#old', 'scheduled_at' => now()->subMinute()]);
        (new ExpireUnapprovedPosts)->handle();

        $this->actingAs($owner)->patchJson("/api/v1/social-posts/{$post->ulid}", [
            'scheduled_at' => now()->addHours(3)->toIso8601String(), 'caption' => 'New words', 'first_comment' => '#new',
        ])->assertOk();

        expect($post->refresh()->status->value)->toBe('scheduled')
            ->and($post->caption)->toBe('New words')
            ->and($post->first_comment)->toBe('#new');
    });

    it('keeps the time when it was stopped a day early', function () {
        [$owner, $label, $account] = v132Owner();
        SharePlan::linkFor($label);
        $post = v132Post($owner, $account, ['scheduled_at' => now()->addDays(3)]);
        $this->travel(50)->hours();
        (new ExpireUnapprovedPosts)->handle();
        expect($post->refresh()->status->value)->toBe('failed');

        $this->actingAs($owner)->patchJson("/api/v1/social-posts/{$post->ulid}", ['scheduled_at' => $post->scheduled_at->toIso8601String()])->assertOk();
        (new ExpireUnapprovedPosts)->handle();
        expect($post->refresh()->status->value)->toBe('scheduled');
    });

    it('does not reopen a post the network refused', function () {
        [$owner, , $account] = v132Owner();
        $post = v132Post($owner, $account, ['status' => 'failed', 'approval' => 'approved', 'fail_reason' => 'The network refused it.']);

        $this->actingAs($owner)->patchJson("/api/v1/social-posts/{$post->ulid}", ['scheduled_at' => now()->addDay()->toIso8601String()])->assertStatus(422);
        expect($post->refresh()->status->value)->toBe('failed');
    });

    it('stops an old waiting post whose time passed, but not an approved one', function () {
        $owner = User::factory()->create();
        $account = SocialAccount::factory()->for($owner)->create();
        $old = v132Post($owner, $account, ['scheduled_at' => now()->subDays(20)]);
        $soon = v132Post($owner, $account, ['scheduled_at' => now()->addHours(2)]);
        $approved = v132Post($owner, $account, ['approval' => 'approved', 'scheduled_at' => now()->subHour()]);

        (new ExpireUnapprovedPosts)->handle();

        expect($old->refresh()->status->value)->toBe('failed')
            ->and($soon->refresh()->status->value)->toBe('scheduled')
            ->and($approved->refresh()->status->value)->toBe('scheduled');
    });
});

describe('version history + edit an approved post', function () {
    it('writes a version when a post goes to the client and again after changes', function () {
        [$owner, , $account] = v132Owner();
        $post = v132Post($owner, $account, ['approval' => null, 'caption' => 'First']);

        $post->update(['approval' => 'client']);
        $post->update(['approval' => 'revision']);
        $post->update(['caption' => 'Second', 'approval' => 'client']);

        $this->actingAs($owner)->getJson("/api/v1/social-posts/{$post->ulid}/versions")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.kind', 'resent')
            ->assertJsonPath('data.0.caption', 'Second')
            ->assertJsonPath('data.1.kind', 'sent');
    });

    it('keeps an edited approved post approved, with a version and a note', function () {
        [$owner, , $account] = v132Owner();
        $post = v132Post($owner, $account, ['approval' => 'approved']);

        $this->actingAs($owner)->postJson("/api/v1/social-posts/{$post->ulid}/edit-approved", ['choice' => 'keep'])->assertOk();

        expect($post->refresh()->approval->value)->toBe('approved')
            ->and($post->versions()->first()?->kind)->toBe('edited_kept')
            ->and(DB::table('social_post_comments')->where('social_post_id', $post->id)->value('body'))->toBe('Edited after approval');
    });

    it('sends an edited approved post back to the client', function () {
        [$owner, , $account] = v132Owner();
        $post = v132Post($owner, $account, ['approval' => 'approved']);

        $this->actingAs($owner)->postJson("/api/v1/social-posts/{$post->ulid}/edit-approved", ['choice' => 'back'])->assertOk();

        expect($post->refresh()->approval->value)->toBe('client')
            ->and($post->versions()->first()?->kind)->toBe('resent');
    });

    it('refuses a post that is not approved', function () {
        [$owner, , $account] = v132Owner();
        $post = v132Post($owner, $account);

        $this->actingAs($owner)->postJson("/api/v1/social-posts/{$post->ulid}/edit-approved", ['choice' => 'keep'])->assertStatus(409);
    });
});

describe('Space board, Saved captions, What\'s new', function () {
    it('replaces and reads back the board', function () {
        [$owner, , $account] = v132Owner();
        $post = v132Post($owner, $account, ['status' => 'draft', 'approval' => null]);

        $this->actingAs($owner)->putJson('/api/v1/space', [
            'cards' => [
                ['post_id' => $post->ulid, 'x' => 10, 'y' => 20],
                ['note' => 'Idea: latte art reel', 'color' => '#FF9F43', 'x' => -50, 'y' => 0],
                ['note' => '', 'x' => 0, 'y' => 0],
                ['post_id' => 'NOTMINE', 'x' => 0, 'y' => 0],
            ],
            'hubs' => [['account_id' => $account->ulid, 'x' => 300, 'y' => 300]],
        ])->assertOk()->assertJsonCount(2, 'data.cards')->assertJsonCount(1, 'data.hubs');

        $this->actingAs($owner)->getJson('/api/v1/space')
            ->assertJsonPath('data.cards.0.post_id', $post->ulid)
            ->assertJsonPath('data.cards.1.note', 'Idea: latte art reel')
            ->assertJsonPath('data.hubs.0.account_id', $account->ulid);
    });

    it('keeps Saved captions with an id each', function () {
        [$owner, $label] = v132Owner();

        $this->actingAs($owner)->patchJson('/api/v1/me/social-settings', [
            'saved_captions' => [['name' => 'Opening', 'text' => 'Fresh from the roaster ☕', 'label_id' => $label->ulid], ['name' => 'CTA', 'text' => 'Link in bio', 'label_id' => 'nope']],
        ])->assertOk()
            ->assertJsonPath('data.saved_captions.0.label_id', $label->ulid)
            ->assertJsonPath('data.saved_captions.1.label_id', null);

        expect($this->actingAs($owner)->getJson('/api/v1/me/social-settings')->json('data.saved_captions.0.id'))->toStartWith('sc_');
    });

    it('marks What\'s new seen', function () {
        $user = User::factory()->create()->fresh();

        $this->actingAs($user)->getJson('/api/v1/me')->assertJsonPath('data.whats_new_seen_at', null);
        $this->actingAs($user)->patchJson('/api/v1/me', ['whats_new_seen' => true])->assertOk();
        expect($user->refresh()->whats_new_seen_at)->not->toBeNull();
    });

    it('gives every new label its Share plan address', function () {
        [$owner] = v132Owner();
        Subscription::factory()->for($owner)->create();

        $this->actingAs($owner)->postJson('/api/v1/client-labels', ['name' => 'Kopi Senja Bali'])
            ->assertCreated()->assertJsonPath('data.slug', 'kopi-senja-bali');
        expect(ClientLabel::query()->where('name', 'Kopi Senja Bali')->value('slug'))->toBe('kopi-senja-bali');
    });
});
