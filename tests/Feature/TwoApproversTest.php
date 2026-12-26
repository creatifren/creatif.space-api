<?php

use App\Jobs\ExpireUnapprovedPosts;
use App\Jobs\SendSharePlanMails;
use App\Models\Handle;
use App\Models\SocialAccount;
use App\Models\SocialApprovalDecision;
use App\Models\SocialPost;
use App\Models\User;
use App\Notifications\SharePlanInvite;
use App\Support\Credits;
use App\Support\SharePlan;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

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
        asWho($this->dewi)->getJson("/api/v1/a/{$this->link->token}")->assertJsonPath('data.silent_yes', ['offered' => true, 'agreed' => false, 'agreed_at' => null]);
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
        'agreed only just now' => [fn () => test()->link->forceFill(['silent_yes_at' => '2026-11-15 09:00:00'])->save()],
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
