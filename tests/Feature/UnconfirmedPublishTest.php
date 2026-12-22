<?php

use App\Jobs\FailUnconfirmedPublishes;
use App\Models\Plan;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\SocialPostFailed;
use App\Services\Analytics;
use App\Support\Credits;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/*
 * Live, 13 Nov: a Bluesky "publish now" post the relay took (VCioF) sat
 * pending with no error and no platform id; our post read "scheduled" with
 * no time, for ever, and nobody was told. A sent post still pending 5
 * minutes after it was due is now settled: a late result first, else
 * cancelled at the relay and failed with a reason (not_confirmed), refunded,
 * owner told once.
 */

beforeEach(function () {
    foreach (Plan::all() as $plan) {
        $plan->update(['quotas' => [...$plan->quotas, 'social_posts_monthly' => 0, 'credits_monthly' => 0]]);
    }
    config([
        'services.social.provider' => 'outstand',
        'services.outstand.key' => 'sk_test',
        'services.outstand.base_url' => 'https://api.outstand.test/v1',
        'services.outstand.webhook_secret' => 'whsec_out',
    ]);
    Cache::flush();
    Notification::fake();
    Analytics::fake();
});

function ucUser(): User
{
    $user = User::factory()->create();
    Subscription::factory()->for($user)->create();
    Credits::grant($user, 30_000, 'Test');

    return $user;
}

function ucAccount(User $user, string $platform = 'bluesky', string $providerId = 'IcKjX'): SocialAccount
{
    return SocialAccount::factory()->for($user)->create(['platform' => $platform, 'provider' => 'outstand', 'provider_account_id' => $providerId]);
}

/** A "now" post Outstand took $minutesAgo, one pending target per account, paid for. */
function ucSentPost(User $user, array $accounts, int $minutesAgo): SocialPost
{
    $post = SocialPost::factory()->for($user)->create([
        'provider' => 'outstand', 'provider_post_id' => 'VCioF', 'status' => 'scheduled', 'scheduled_at' => null,
        'caption' => 'Creatif Space connection test', 'media' => null,
    ]);
    foreach ($accounts as $a) {
        $post->targets()->create(['social_account_id' => $a->id]);
    }
    Credits::chargeSend($post);
    SocialPost::query()->whereKey($post->id)->update(['updated_at' => now()->subMinutes($minutesAgo)]);

    return $post->fresh();
}

/** Outstand's word per account id, and whether the cancel works. */
function ucFakeOutstand(array $statuses, int $deleteStatus = 200): void
{
    Http::fake(function (HttpRequest $r) use ($statuses, $deleteStatus) {
        if ($r->method() === 'DELETE') {
            return Http::response(['success' => $deleteStatus < 300], $deleteStatus);
        }

        return Http::response(['success' => true, 'post' => ['id' => 'VCioF', 'socialAccounts' => array_map(
            fn (string $id, string $status) => ['id' => $id, 'status' => $status, 'error' => null,
                'platformPostId' => $status === 'published' ? 'at://x' : null,
                'platformPostUrl' => $status === 'published' ? 'https://bsky.app/x' : null,
                'publishedAt' => $status === 'published' ? now()->toIso8601String() : null],
            array_keys($statuses), $statuses,
        )]]);
    });
}

function ucRun(): void
{
    app()->call([new FailUnconfirmedPublishes, 'handle']);
}

it('fails a "now" post the relay never confirmed after 5 minutes: cancelled at the relay, refunded, a reason, owner told once', function () {
    $user = ucUser();
    $before = Credits::total($user);
    $post = ucSentPost($user, [ucAccount($user)], 6);
    expect(Credits::total($user))->toBeLessThan($before);
    ucFakeOutstand(['IcKjX' => 'pending']);

    ucRun();
    ucRun();

    $target = $post->targets()->sole();
    expect($target->status->value)->toBe('failed')
        ->and($target->fail_code)->toBe('not_confirmed')
        ->and($target->fail_reason)->toStartWith('Bluesky did not confirm the post within 5 minutes, so it may be live already')
        ->and($post->fresh()->status->value)->toBe('failed')
        ->and(Credits::total($user))->toBe($before);
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/posts/VCioF'));
    Notification::assertSentToTimes($user, SocialPostFailed::class, 1);
});

it('waits 5 minutes, and takes a late result instead of failing it', function () {
    $user = ucUser();
    $early = ucSentPost($user, [ucAccount($user)], 3);
    // One fake for the whole test: a second Http::fake would not replace the first.
    ucFakeOutstand(['IcKjX' => 'pending', 'Late1' => 'published']);
    ucRun();
    expect($early->targets()->sole()->status->value)->toBe('pending');
    Http::assertNothingSent();

    $early->delete(); // provider_post_id is unique
    $late = ucSentPost($user, [ucAccount($user, 'bluesky', 'Late1')], 6);
    ucRun();

    expect($late->targets()->sole()->status->value)->toBe('published')
        ->and($late->fresh()->status->value)->toBe('published');
    Http::assertNotSent(fn (HttpRequest $r) => $r->method() === 'DELETE');
    Notification::assertNotSentTo($user, SocialPostFailed::class);
});

it('tells the owner to look first, not to send it again', function () {
    $user = ucUser();
    $post = ucSentPost($user, [ucAccount($user, 'instagram')], 6);
    ucFakeOutstand(['IcKjX' => 'pending']);
    ucRun();

    $mail = (new SocialPostFailed($post->fresh()))->toMail($user);
    $push = (new SocialPostFailed($post->fresh()))->toPush($user);
    expect($mail->subject)->toStartWith('Check this post')
        ->and(implode(' ', $mail->introLines))->toContain('may be live already')->not->toContain('couldn’t be published')
        ->and($push['title'])->toBe('Check a post')
        ->and($push['body'])->not->toContain('tap to retry');
});

it('"It’s live": the owner marks an unconfirmed post published, once, with the Credits still returned', function () {
    $user = ucUser();
    $before = Credits::total($user);
    $post = ucSentPost($user, [ucAccount($user, 'instagram')], 6);
    ucFakeOutstand(['IcKjX' => 'pending']);
    ucRun();

    $this->actingAs(User::factory()->create())->postJson("/api/v1/social-posts/{$post->ulid}/mark-live")->assertNotFound();
    $this->actingAs($user)->postJson("/api/v1/social-posts/{$post->ulid}/mark-live")
        ->assertOk()->assertJsonPath('marked_live', 1)->assertJsonPath('data.status', 'published');

    expect($post->fresh()->status->value)->toBe('published')
        ->and($post->fresh()->fail_reason)->toBeNull()
        ->and($post->targets()->sole()->fail_code)->toBeNull()
        ->and(Credits::total($user))->toBe($before);
    $this->postJson("/api/v1/social-posts/{$post->ulid}/mark-live")->assertStatus(409);
    $this->postJson("/api/v1/social-posts/{$post->ulid}/retry")->assertStatus(409);
});

it('"It’s live" does not overrule a network’s own refusal', function () {
    $user = ucUser();
    $post = ucSentPost($user, [ucAccount($user)], 6);
    $post->targets()->update(['status' => 'failed', 'fail_code' => 'media_spec']);
    $post->update(['status' => 'failed']);

    $this->actingAs($user)->postJson("/api/v1/social-posts/{$post->ulid}/mark-live")->assertStatus(409);
    expect($post->fresh()->status->value)->toBe('failed');
});

it('marks nothing when the relay will not cancel: tried again next run', function () {
    $user = ucUser();
    $post = ucSentPost($user, [ucAccount($user)], 6);
    ucFakeOutstand(['IcKjX' => 'pending'], 500);

    ucRun();

    expect($post->targets()->sole()->status->value)->toBe('pending')
        ->and($post->fresh()->status->value)->toBe('scheduled');
    Notification::assertNothingSent();
});

it('one destination out, one never confirmed: no cancel, the stuck one fails, the post reads published', function () {
    $user = ucUser();
    $post = ucSentPost($user, [ucAccount($user), ucAccount($user, 'x', 'Xacc1')], 6);
    ucFakeOutstand(['IcKjX' => 'pending', 'Xacc1' => 'published']);

    ucRun();

    $targets = $post->targets()->with('account')->get()->keyBy(fn ($t) => $t->account->provider_account_id);
    expect($targets['Xacc1']->status->value)->toBe('published')
        ->and($targets['IcKjX']->status->value)->toBe('failed')
        ->and($targets['IcKjX']->fail_code)->toBe('not_confirmed')
        ->and($post->fresh()->status->value)->toBe('published');
    Http::assertNotSent(fn (HttpRequest $r) => $r->method() === 'DELETE');
});

it('leaves a destination waiting out a platform limit alone', function () {
    $user = ucUser();
    $post = ucSentPost($user, [ucAccount($user)], 6);
    $post->targets()->update(['retry_at' => now()->addMinutes(10)]);
    ucFakeOutstand(['IcKjX' => 'pending']);

    ucRun();

    expect($post->targets()->sole()->status->value)->toBe('pending');
    Http::assertNothingSent();
});

it('runs every minute, plus a daily 90-day sweep', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->description, 'FailUnconfirmedPublishes'));
    expect($events)->toHaveCount(2)
        ->and($events->pluck('expression')->sort()->values()->all())->toBe(['* * * * *', '10 22 * * *']);
});
