<?php

use App\Jobs\ExpireUnapprovedPosts;
use App\Jobs\SendApprovedHeldPosts;
use App\Jobs\SendSharePlanMails;
use App\Models\Handle;
use App\Models\SocialAccount;
use App\Models\SocialApprovalDecision;
use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Models\User;
use App\Notifications\SharePlanDeadlineReminder;
use App\Notifications\SharePlanDigest;
use App\Notifications\SharePlanInvite;
use App\Support\AccountDeletion;
use App\Support\Credits;
use App\Support\SharePlan;
use App\Support\SilentYes;
use App\Support\SocialPostRelay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;

/* Two people who both say yes, and "no answer means yes" (Rizal 26 Dec 2026). */

beforeEach(function () {
    Notification::fake();
    config(['services.social.provider' => 'postforme', 'services.postforme.key' => 'k', 'services.postforme.base_url' => 'https://api.postforme.test/v1']);
    Http::fake(fn () => Http::response(['id' => 'sp_'.uniqid(), 'status' => 'scheduled']));
    $this->travelTo(CarbonImmutable::parse('2026-11-12 08:00', 'Asia/Jakarta'));
    $this->owner = User::factory()->create(['timezone' => 'Asia/Jakarta']);
    Handle::factory()->for($this->owner)->create(['name' => 'maya']);
    Credits::grant($this->owner, 30_000, 'Test');
    $this->dewi = User::factory()->create(['email' => 'dewi@kopi.test', 'name' => 'Dewi', 'email_verified_at' => now()]);
    $this->budi = User::factory()->create(['email' => 'budi@kopi.test', 'name' => 'Budi', 'email_verified_at' => now()]);
    $this->account = SocialAccount::factory()->for($this->owner)->create();
    $this->label = $this->owner->clientLabels()->create(['name' => 'Kopi Senja', 'color' => '#C4A27A', 'approver_email' => 'dewi@kopi.test', 'approver_name' => 'Dewi']);
    $this->label->accounts()->sync([$this->account->id]);
    $this->link = SharePlan::linkFor($this->label);
});

function duaPost(string $at = '2026-11-16 10:00'): SocialPost
{
    $post = SocialPost::factory()->for(test()->owner)->create(['provider_post_id' => null, 'status' => 'scheduled', 'approval' => 'client', 'caption' => 'New beans', 'scheduled_at' => CarbonImmutable::parse($at, 'Asia/Jakarta')]);
    $post->targets()->create(['social_account_id' => test()->account->id, 'status' => 'pending']);

    return $post->fresh();
}

/** Switch the signed-in person: a request leaves its own guard behind. */
function asWho(User $user)
{
    app('auth')->forgetGuards();
    app('auth')->shouldUse('web');

    return test()->actingAs($user, 'web');
}

function setLabel(array $fields): void
{
    asWho(test()->owner)->patchJson('/api/v1/client-labels/'.test()->label->ulid, $fields)->assertOk();
    test()->link->refresh();
}

function says(User $who, SocialPost $post, array $input = ['decision' => 'approve'], string $path = 'decision')
{
    return asWho($who)->postJson('/api/v1/a/'.test()->link->token."/posts/{$post->ulid}/{$path}", $input);
}

describe('two approvers', function () {
    beforeEach(fn () => setLabel(['second_approver_email' => 'Budi@Kopi.test', 'second_approver_name' => 'Budi']));

    it('goes out only with both, in any order', function (string $one, string $two) {
        $post = duaPost();
        says($this->{$one}, $post)->assertOk()->assertJsonPath('data.approval', 'client')->assertJsonPath('data.first_yes.mine', true);
        says($this->{$one}, $post)->assertOk(); // the same yes again
        Http::assertNothingSent();
        expect($post->fresh()->approval->value)->toBe('client')->and(SocialApprovalDecision::query()->count())->toBe(1);
        asWho($this->{$two})->getJson('/api/v1/a/'.$this->link->token)->assertJsonPath('data.posts.0.first_yes.mine', false);

        says($this->{$two}, $post)->assertOk()->assertJsonPath('data.approval', 'approved')->assertJsonPath('data.first_yes', null);
        $names = ['dewi' => 'Dewi', 'budi' => 'Budi'];
        expect($post->fresh()->approval_by)->toBe("{$names[$one]} and {$names[$two]}")
            ->and(SocialApprovalDecision::query()->pluck('client_name')->all())->toBe([$names[$one], $names[$two]]);
    })->with([['dewi', 'budi'], ['budi', 'dewi']]);

    it('starts over when the post changes, a change is asked, or the yes is taken back', function (Closure $do) {
        $post = duaPost();
        says($this->dewi, $post)->assertOk();
        $do->call($this, $post);
        says($this->budi, $post->fresh())->assertOk();
        expect($post->fresh()->approval->value)->not->toBe('approved');
        Http::assertNothingSent();
    })->with([
        'caption' => [fn (SocialPost $p) => $p->fresh()->update(['caption' => 'Other words'])],
        'words on one network' => [fn (SocialPost $p) => $p->targets()->first()->update(['configuration' => ['caption' => 'Only here']])],
        'another account' => [fn (SocialPost $p) => $p->targets()->create(['social_account_id' => SocialAccount::factory()->for(test()->owner)->create()->id, 'status' => 'pending'])],
        'asked for a change' => [function (SocialPost $p) {
            says(test()->budi, $p, ['decision' => 'revise', 'reason' => 'Softer'])->assertOk();
            $p->fresh()->update(['approval' => 'client']);
        }],
        'taken back' => [fn (SocialPost $p) => says(test()->dewi, $p, [], 'retract')->assertOk()->assertJsonPath('data.first_yes', null)],
    ]);

    it('holds on this client’s own plan, whatever other client is on the account', function () {
        $other = $this->owner->clientLabels()->create(['name' => 'Aaa', 'color' => '#C4A27A', 'approver_email' => 'aaa@kopi.test']);
        $other->accounts()->sync([$this->account->id]);
        says($this->dewi, $post = duaPost())->assertOk();
        expect($post->fresh()->approval->value)->toBe('client');
    });

    it('stops when the first takes the yes back while the second one is on its way', function (string $what) {
        $post = duaPost();
        says($this->dewi, $post)->assertOk();
        $relay = app(SocialPostRelay::class);
        $this->mock(SocialPostRelay::class, function ($m) use ($relay, $what) {
            $m->shouldReceive('approve')->andReturnUsing(function (SocialPost $p, ...$rest) use ($relay, $what) {
                // After Budi's yes was counted, before the lock.
                DB::table('social_posts')->where('id', $p->id)->update($what === 'back' ? ['first_yes' => null] : ['approval' => 'revision', 'first_yes' => null]);

                return $relay->approve($p, ...$rest);
            });
        });
        says($this->budi, $post);
        expect($post->fresh()->approval->value)->not->toBe('approved');
        Http::assertNothingSent();
    })->with(['back', 'no']);

    it('holds on the account’s own link, when another client comes first by name', function () {
        $other = $this->owner->clientLabels()->create(['name' => 'Aaa', 'color' => '#C4A27A', 'approver_email' => 'dewi@kopi.test']);
        $other->accounts()->sync([$this->account->id]);
        $this->link = SharePlan::linkFor($this->account);
        $this->link->forceFill(['approver_email' => 'dewi@kopi.test'])->save();
        says($this->dewi, $post = duaPost())->assertOk();
        expect($post->fresh()->approval->value)->toBe('client');
    });

    it('stays two different people on every path', function () {
        asWho($this->owner)->patchJson('/api/v1/client-labels/'.$this->label->ulid, ['approver_email' => 'BUDI@kopi.test'])->assertStatus(422);
        asWho($this->owner)->postJson('/api/v1/client-labels', ['name' => 'B', 'color' => '#C4A27A', 'second_approver_email' => 'x@kopi.test'])->assertStatus(422);
        asWho($this->owner)->patchJson('/api/v1/social-approval-links/'.$this->link->ulid, ['approver_email' => 'new@kopi.test'])->assertStatus(422);
    });

    it('asks both again after a new time, and forgets nothing written meanwhile', function () {
        $post = duaPost();
        $stale = $post->fresh();
        says($this->dewi, $post)->assertOk();
        $stale->update(['caption' => 'Edited in a tab opened before the yes']);
        expect($post->fresh()->first_yes)->toBeNull();

        says($this->dewi, $post)->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-11-15 10:01', 'Asia/Jakarta'));
        (new ExpireUnapprovedPosts)->handle();
        asWho($this->owner)->patchJson("/api/v1/social-posts/{$post->ulid}", ['scheduled_at' => '2026-11-20T03:00:00Z'])->assertOk();
        says($this->budi, $post)->assertOk();
        expect($post->fresh()->approval->value)->toBe('client');
    });

    it('never has a second approver without a first', function () {
        asWho($this->owner)->patchJson('/api/v1/client-labels/'.$this->label->ulid, ['approver_email' => null])->assertStatus(422);
        setLabel(['approver_email' => null, 'second_approver_email' => null]);
    });

    it('counts Approve all as each one’s own yes', function () {
        $posts = [duaPost(), duaPost('2026-11-17 10:00')];
        $all = fn (User $who) => asWho($who)->postJson("/api/v1/a/{$this->link->token}/approve-all", ['post_ids' => array_map(fn ($p) => $p->ulid, $posts)])->assertOk();
        expect(array_column($all($this->dewi)->json('data.results'), 'approved'))->toBe([true, true]);
        $all($this->dewi);
        expect(SocialPost::query()->where('approval', 'approved')->count())->toBe(0);
        asWho($this->dewi)->getJson('/api/v1/me/approvals/waiting')->assertJsonPath('data', []);
        asWho($this->budi)->getJson('/api/v1/me/approvals/waiting')->assertJsonPath('data.0.waiting', 2);
        $all($this->budi);
        expect(SocialPost::query()->where('approval', 'approved')->count())->toBe(2);
    });

    it('lets both in and nobody else, emails both, and locks out one who is replaced', function () {
        $page = fn (User $who) => asWho($who)->getJson('/api/v1/share/maya/kopi-senja');
        $page($this->dewi)->assertOk();
        $page($this->budi)->assertOk();
        $page(User::factory()->create(['email_verified_at' => now()]))->assertStatus(403)->assertJsonPath('expected_hint', null);

        duaPost();
        $this->travel(20)->minutes();
        (new SendSharePlanMails)->handle();
        foreach (['dewi@kopi.test', 'budi@kopi.test'] as $to) {
            Notification::assertSentTo(new AnonymousNotifiable, SharePlanInvite::class, fn ($n, $c, $who) => $who->routes['mail'] === $to);
        }

        $old = $this->link->token;
        setLabel(['second_approver_email' => 'sari@kopi.test']);
        expect($this->link->token)->not->toBe($old);
        $page($this->budi)->assertStatus(403);
        asWho($this->owner)->patchJson('/api/v1/client-labels/'.$this->label->ulid, ['second_approver_email' => 'DEWI@kopi.test'])->assertStatus(422);
    });

    it('needs one yes again once the second is removed', function () {
        $post = duaPost();
        says($this->dewi, $post)->assertOk()->assertJsonPath('data.approval', 'client');
        setLabel(['second_approver_email' => null]);
        says($this->budi, $post)->assertStatus(403);
        says($this->dewi, $post)->assertOk()->assertJsonPath('data.approval', 'approved');
    });
});

describe('no answer means yes', function () {
    beforeEach(function () {
        $this->agree = fn (User $who, bool $yes = true) => asWho($who)->postJson("/api/v1/a/{$this->link->token}/silent-yes", ['agree' => $yes]);
        $this->late = function (): SocialPost {
            $post = duaPost();
            $this->travel(20)->minutes();
            (new SendSharePlanMails)->handle();
            $this->travelTo(CarbonImmutable::parse('2026-11-15 10:01', 'Asia/Jakarta')); // 24 h before its time
            (new ExpireUnapprovedPosts)->handle();

            return $post->fresh();
        };
    });

    it('is off until the owner offers it and the client agrees', function () {
        ($this->agree)($this->dewi)->assertStatus(422);
        setLabel(['silent_yes' => true]);
        asWho($this->dewi)->getJson("/api/v1/a/{$this->link->token}")->assertJsonPath('data.silent_yes', ['offered' => true, 'agreed' => false, 'agreed_at' => null, 'answer_hours' => 24]);
        ($this->agree)($this->budi)->assertStatus(403);
        ($this->agree)($this->owner)->assertStatus(403);
        expect(($this->late)()->status->value)->toBe('failed');
    });

    it('sends an unanswered post at its deadline, and says so on record', function () {
        setLabel(['silent_yes' => true]);
        ($this->agree)($this->dewi)->assertOk()->assertJsonPath('data.agreed', true);
        $post = ($this->late)();
        expect($post->approval->value)->toBe('approved')->and($post->approval_by)->toBe('Dewi (no answer)');
        $d = SocialApprovalDecision::query()->sole();
        expect($d->source)->toBe('silent')->and($d->comment)->toContain('Dewi agreed on 12 Nov 2026');
    });

    it('counts only for what they were told', function (Closure $after) {
        setLabel(['silent_yes' => true]);
        ($this->agree)($this->dewi)->assertOk();
        $post = duaPost();
        $this->travel(20)->minutes();
        (new SendSharePlanMails)->handle();
        expect($post->fresh()->told)->not->toBeNull();
        $after->call($this, $post);
        $this->travelTo(CarbonImmutable::parse('2026-11-15 10:01', 'Asia/Jakarta'));
        (new ExpireUnapprovedPosts)->handle();
        expect($post->fresh()->approval?->value)->not->toBe('approved');
        Http::assertNothingSent();
    })->with([
        'edited after the email' => [fn (SocialPost $p) => $p->fresh()->update(['caption' => 'Unseen words'])],
        'words on one network' => [fn (SocialPost $p) => $p->targets()->first()->update(['configuration' => ['caption' => 'Unseen']])],
        'answer time raised' => [function () {
            asWho(test()->owner)->patchJson('/api/v1/client-labels/'.test()->label->ulid.'/share', ['answer_hours' => 72])->assertOk();
            test()->travelTo(CarbonImmutable::parse('2026-11-13 10:05', 'Asia/Jakarta'));
            (new ExpireUnapprovedPosts)->handle();
        }],
        'a change was asked for once' => [function (SocialPost $p) {
            says(test()->dewi, $p, ['decision' => 'revise', 'reason' => 'Not this price'])->assertOk();
            asWho(test()->owner)->patchJson("/api/v1/social-posts/{$p->ulid}", ['caption' => 'New beans!'])->assertOk();
            test()->travel(20)->minutes();
            (new SendSharePlanMails)->handle();
        }],
        'somebody commented' => [fn (SocialPost $p) => says(test()->dewi, $p, ['name' => 'Dewi', 'body' => 'Stop'], 'comments')->assertCreated()],
        'somebody else is asked on another link' => [function (SocialPost $p) {
            $link = SocialApprovalLink::create(['user_id' => test()->owner->id, 'title' => 'Nov', 'client_name' => 'Boss', 'approver_email' => 'boss@kopi.test']);
            $link->posts()->attach($p->id);
        }],
        'their account is gone' => [fn () => AccountDeletion::purge(test()->dewi->fresh())],
    ]);

    it('says in the emails what they agreed to', function () {
        setLabel(['silent_yes' => true]);
        $post = duaPost();
        $text = fn () => collect([new SharePlanInvite($this->link->fresh(), 1, now()->addDay()), new SharePlanDigest($this->link->fresh(), 1), new SharePlanDeadlineReminder($this->link->fresh(), [$post], now()->addDay())])
            ->map(fn ($n) => (string) $n->toMail($this->dewi)->render())->implode(' ');
        expect($text())->toContain('go out')->not->toContain('no answer means yes');
        ($this->agree)($this->dewi)->assertOk();
        expect(substr_count($text(), 'no answer means yes'))->toBeGreaterThanOrEqual(3)
            ->and($text())->not->toContain('doesn’t go out')->not->toContain('on hold');
    });

    it('tries again when the network refuses, and tells the owner the real reason', function () {
        setLabel(['silent_yes' => true]);
        ($this->agree)($this->dewi)->assertOk();
        Http::swap(new Factory);
        $busy = true;
        Http::fake(function () use (&$busy) {
            return $busy ? Http::response(['message' => 'busy'], 503) : Http::response(['id' => 'sp_1', 'status' => 'scheduled']);
        });
        $post = ($this->late)();
        expect($post->approval->value)->toBe('approved')->and($post->provider_post_id)->toBeNull();
        app()->call([new SendApprovedHeldPosts, 'handle']);
        expect($post->fresh()->status->value)->toBe('scheduled');
        $busy = false;
        app()->call([new SendApprovedHeldPosts, 'handle']);
        expect($post->fresh()->provider_post_id)->toBe('sp_1');

        $next = duaPost('2026-11-18 10:00');
        $this->travel(20)->minutes();
        (new SendSharePlanMails)->handle();
        expect($next->fresh()->told)->not->toBeNull();
        $this->travelTo(CarbonImmutable::parse('2026-11-17 10:01', 'Asia/Jakarta'));
        (new ExpireUnapprovedPosts)->handle();
        $busy = true;
        $this->travelTo(CarbonImmutable::parse('2026-11-18 09:30', 'Asia/Jakarta'));
        app()->call([new SendApprovedHeldPosts, 'handle']);
        expect($next->fresh()->status->value)->toBe('failed')->and($next->fresh()->fail_reason)->not->toBe(ExpireUnapprovedPosts::REASON);
    });

    it('keeps nothing when the post changed while the email was on its way', function () {
        setLabel(['silent_yes' => true]);
        ($this->agree)($this->dewi)->assertOk();
        $post = duaPost();
        $deadline = fn (): CarbonImmutable => CarbonImmutable::parse('2026-11-15 10:00', 'Asia/Jakarta');
        $about = SilentYes::about($this->link->fresh(), [$post], $deadline);
        $post->fresh()->update(['caption' => 'Unseen words']);
        SilentYes::tell($this->link->fresh(), $about);
        expect($post->fresh()->told)->toBeNull();
    });

    it('never tells anyone a post waits while it is being sent', function (string $what) {
        $post = duaPost();
        $post->update(['approval' => 'approved', 'approval_by' => 'Dewi']);
        $lock = Cache::lock("social-post:{$post->id}:approve", 60);
        $lock->get();
        Sleep::fake(syncWithCarbon: true);
        ($what === 'client'
            ? says($this->dewi, $post, [], 'retract')
            : asWho($this->owner)->postJson("/api/v1/social-posts/{$post->ulid}/edit-approved", ['choice' => 'back']))->assertStatus(409);
        expect($post->fresh()->approval->value)->toBe('approved');
    })->with(['client', 'owner']);

    it('takes a yes only for the version on their page', function () {
        $post = duaPost();
        $seen = asWho($this->dewi)->getJson('/api/v1/a/'.$this->link->token)->json('data.posts.0.version');
        $post->fresh()->update(['caption' => 'Other words']);
        says($this->dewi, $post, ['decision' => 'approve', 'version' => $seen])->assertStatus(409)
            ->assertJsonPath('code', 'post_changed')->assertJsonPath('post.caption', 'Other words');
        asWho($this->dewi)->postJson("/api/v1/a/{$this->link->token}/approve-all", ['post_ids' => [$post->ulid], 'versions' => [$post->ulid => $seen]])
            ->assertOk()->assertJsonPath('data.results.0.approved', false);
        expect($post->fresh()->approval->value)->toBe('client');
        Http::assertNothingSent();
        says($this->dewi, $post, ['decision' => 'approve', 'version' => $post->fresh()->fingerprint()])->assertOk();
        expect($post->fresh()->approval->value)->toBe('approved');
    });

    it('does not cancel in the middle of a send', function () {
        $post = duaPost();
        Cache::lock("social-post:{$post->id}:approve", 60)->get();
        Sleep::fake(syncWithCarbon: true);
        asWho($this->owner)->deleteJson("/api/v1/social-posts/{$post->ulid}")->assertStatus(409);
        asWho($this->owner)->deleteJson("/api/v1/social-posts/{$post->ulid}/draft")->assertStatus(409);
        expect($post->fresh()->status->value)->toBe('scheduled');
    });

    it('does not save an edit over a yes given meanwhile', function (array $edit) {
        $post = duaPost();
        // The yes lands right after the edit read the post.
        $done = false;
        DB::listen(function ($q) use ($post, &$done) {
            if (! $done && str_starts_with($q->sql, 'select') && str_contains($q->sql, 'social_posts') && in_array($post->ulid, $q->bindings, true)) {
                $done = true;
                DB::table('social_posts')->where('id', $post->id)->update(['approval' => 'approved', 'approval_by' => 'Dewi (no answer)']);
            }
        });
        asWho($this->owner)->patchJson("/api/v1/social-posts/{$post->ulid}", $edit)->assertStatus(409);
        expect($done)->toBeTrue()->and($post->fresh()->caption)->toBe('New beans')->and($post->fresh()->first_comment)->toBeNull();
    })->with([[['caption' => 'UNSEEN']], [['first_comment' => 'UNSEEN']]]);

    it('answers a no with the truth when a yes is being sent', function () {
        $post = duaPost();
        Http::swap(new Factory);
        $no = null;
        Http::fake(function () use ($post, &$no) {
            // In the middle of the send: the same row, the lock held.
            $no ??= Cache::lock("social-post:{$post->id}:approve", 5)->get();

            return Http::response(['id' => 'sp_1', 'status' => 'scheduled']);
        });
        says($this->dewi, $post)->assertOk();
        expect($no)->toBeFalse()->and($post->fresh()->approval->value)->toBe('approved');
        says($this->dewi, $post, ['decision' => 'revise', 'reason' => 'Stop'])->assertStatus(422);
        expect($post->fresh()->approval->value)->toBe('approved');
    });

    it('stops as usual when it should not count', function (Closure $do) {
        setLabel(['silent_yes' => true]);
        ($this->agree)($this->dewi)->assertOk();
        $do->call($this);
        expect(($this->late)()->status->value)->toBe('failed');
        Http::assertNothingSent();
    })->with([
        'the client stopped it' => [fn () => (test()->agree)(test()->dewi, false)->assertOk()],
        'the owner stopped it' => [fn () => setLabel(['silent_yes' => false])],
        'offered again, not agreed again' => [function () {
            setLabel(['silent_yes' => false]);
            setLabel(['silent_yes' => true]);
        }],
        'somebody else approves now' => [fn () => setLabel(['approver_email' => 'budi@kopi.test'])],
        'two people approve now' => [fn () => setLabel(['second_approver_email' => 'budi@kopi.test'])],
        'agreed after the email' => [fn () => test()->link->forceFill(['silent_yes_at' => '2026-11-15 09:00:00'])->save()],
        'approval switched off and on' => [function () {
            foreach ([false, true] as $ask) {
                asWho(test()->owner)->patchJson('/api/v1/client-labels/'.test()->label->ulid.'/share', ['ask_for_approval' => $ask])->assertOk();
            }
        }],
        'another client approves on the account too' => [function () {
            $other = test()->owner->clientLabels()->create(['name' => 'Aaa', 'color' => '#C4A27A', 'approver_email' => 'aaa@kopi.test']);
            $other->accounts()->sync([test()->account->id]);
        }],
    ]);

    it('never sends a post they asked to change, one at short notice, or one they were not told about', function (Closure $post) {
        setLabel(['silent_yes' => true]);
        ($this->agree)($this->dewi)->assertOk();
        $p = $post->call($this);
        $this->travelTo(CarbonImmutable::instance($p->scheduled_at)->subHours($p->scheduled_at->diffInHours(now(), true) > 36 ? 23 : 0)->addMinute());
        (new ExpireUnapprovedPosts)->handle();
        expect($p->fresh()->status->value)->toBe('failed');
        Http::assertNothingSent();
    })->with([
        'asked to change' => [function () {
            $p = duaPost();
            (new SendSharePlanMails)->handle();
            says(test()->dewi, $p, ['decision' => 'revise', 'reason' => 'Softer'])->assertOk();

            return $p;
        }],
        'short notice' => [function () {
            $p = duaPost('2026-11-13 10:00');
            test()->travel(20)->minutes();
            (new SendSharePlanMails)->handle();

            return $p;
        }],
        'no email went out' => [fn () => duaPost()],
    ]);
});
