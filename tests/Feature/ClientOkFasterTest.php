<?php

use App\Jobs\SendMorningSummaries;
use App\Models\ClientLabel;
use App\Models\Handle;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\User;
use App\Notifications\Channels\PushChannel;
use App\Notifications\MorningSummaryPush;
use App\Support\SharePlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

/*
 * "Client says yes faster" (Rizal 26 Dec 2026): empty posting days per
 * client, the next post a client has to answer, and the morning summary.
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-12 08:20:00', 'Asia/Jakarta')); // Thursday
    $this->owner = User::factory()->create(['name' => 'Maya Putri', 'timezone' => 'Asia/Jakarta']);
    Handle::factory()->for($this->owner)->create(['name' => 'maya']);
    $this->account = SocialAccount::factory()->for($this->owner)->create(['username' => 'kopi.senja', 'platform' => 'instagram']);
    $this->label = $this->owner->clientLabels()->create(['name' => 'Kopi Senja', 'color' => '#C4A27A', 'approver_email' => 'dewi@kopisenja.test', 'approver_name' => 'Dewi']);
    $this->label->accounts()->sync([$this->account->id]);
});

function okPost(string $at, array $attrs = []): SocialPost
{
    $post = SocialPost::factory()->for(test()->owner)->create($attrs + [
        'provider_post_id' => null, 'status' => 'scheduled', 'approval' => null, 'caption' => 'New beans on Friday',
        'scheduled_at' => CarbonImmutable::parse($at, 'Asia/Jakarta'),
    ]);
    $post->targets()->create(['social_account_id' => test()->account->id, 'status' => 'pending']);

    return $post;
}

function daysOf(ClientLabel $label): array
{
    $row = collect(test()->actingAs(test()->owner)->getJson('/api/v1/client-labels')->assertOk()->json('data'))->firstWhere('id', $label->ulid);

    return collect($row['days'])->mapWithKeys(fn ($d) => [substr($d['date'], 8) => $d['state']])->all();
}

it('saves the days a client posts, and clears them', function () {
    $this->actingAs($this->owner);
    $url = '/api/v1/client-labels/'.$this->label->ulid;
    expect($this->patchJson($url, ['posting_days' => [6, 1, 3]])->assertOk()->json('data.posting_days'))->toBe([1, 3, 6]);
    $this->patchJson($url, ['posting_days' => [0]])->assertStatus(422);
    $this->patchJson($url, ['posting_days' => [8]])->assertStatus(422);
    expect($this->patchJson($url, ['name' => 'Kopi Senja'])->json('data.posting_days'))->toBe([1, 3, 6])
        ->and($this->patchJson($url, ['posting_days' => []])->json('data.posting_days'))->toBe([])
        ->and($this->label->fresh()->posting_days)->toBeNull();
    $this->actingAs(User::factory()->create())->patchJson($url, ['posting_days' => [1]])->assertNotFound();
});

it('shows which of the coming posting days are empty, in the owner’s timezone', function () {
    $this->label->update(['posting_days' => [1, 3, 6]]); // Mon, Wed, Sat
    okPost('2026-11-14 10:00', ['approval' => 'client']);
    okPost('2026-11-16 00:30'); // still Sunday in UTC
    okPost('2026-11-18 10:00', ['status' => 'draft']);
    okPost('2026-11-21 10:00', ['status' => 'failed']);
    okPost('2026-11-24 10:00', ['approval' => 'approved']); // a Tuesday

    expect(daysOf($this->label))->toBe([
        '12' => 'none', '13' => 'none', '14' => 'waiting', '15' => 'none', '16' => 'post', '17' => 'none', '18' => 'empty',
        '19' => 'none', '20' => 'none', '21' => 'empty', '22' => 'none', '23' => 'empty', '24' => 'post', '25' => 'empty',
    ]);
    $this->label->update(['posting_days' => null]);
    expect(daysOf($this->label))->toBe([]);
});

it('does not count another client’s or another person’s post', function () {
    $this->label->update(['posting_days' => [6]]);
    $other = SocialAccount::factory()->for($this->owner)->create();
    $post = okPost('2026-11-14 10:00');
    $post->targets()->update(['social_account_id' => $other->id]);
    expect(daysOf($this->label)['14'])->toBe('empty');
});

it('counts posts sent with Publish now, partly failed ones, and no label without accounts', function () {
    $this->label->update(['posting_days' => [4, 6]]); // Thu (today), Sat
    okPost('2026-11-12 09:00', ['scheduled_at' => null, 'status' => 'published']);
    expect(daysOf($this->label)['12'])->toBe('post');

    okPost('2026-11-12 09:00', ['scheduled_at' => null, 'status' => 'failed', 'caption' => 'Sent now']);
    $partly = okPost('2026-11-11 09:00', ['status' => 'published']);
    $partly->targets()->update(['status' => 'published']);
    $facebook = SocialAccount::factory()->for($this->owner)->create(['platform' => 'facebook']);
    $partly->targets()->create(['social_account_id' => $facebook->id, 'status' => 'failed']);
    $today = fn () => $this->actingAs($this->owner)->getJson('/api/v1/me/today')->json('data');
    expect($today()['failed'])->toMatchArray(['count' => 2])->and($today()['failed']['post']['caption'])->toBe('Sent now')
        ->and($today()['empty']['count'])->toBe(1);

    $this->label->accounts()->sync([]);
    expect($today()['empty']['count'])->toBe(0)->and(daysOf($this->label))->toBe([]);
});

it('names the next post a client has to answer on the shared plan', function () {
    SharePlan::linkFor($this->label);
    $next = fn () => $this->actingAs($this->owner)->getJson('/api/v1/shared-plans')->assertOk()->json('data.0.next_waiting');
    expect($next())->toBeNull();

    okPost('2026-11-18 10:00', ['approval' => 'client', 'caption' => 'Later']);
    $first = okPost('2026-11-16 10:00', ['approval' => 'client']);
    expect($next())->toMatchArray(['count' => 2, 'post_id' => $first->ulid, 'caption' => 'New beans on Friday'])
        ->and(CarbonImmutable::parse($next()['answer_by'])->equalTo(CarbonImmutable::parse('2026-11-15 10:00', 'Asia/Jakarta')))->toBeTrue();

    $this->label->forceFill(['share_ask' => false])->save();
    expect($next())->toBeNull();
});

it('sums up what needs the owner today', function () {
    $today = fn () => $this->actingAs($this->owner)->getJson('/api/v1/me/today')->assertOk()->json('data');
    expect($today())->toMatchArray(['enabled' => true, 'date' => '2026-11-12', 'total' => 0]);

    SharePlan::linkFor($this->label);
    $this->label->update(['posting_days' => [1, 3, 6]]);
    okPost('2026-11-14 10:00', ['approval' => 'client']);
    $failed = okPost('2026-11-11 10:00', ['status' => 'failed', 'caption' => 'A new cover photo']);
    okPost('2026-11-01 10:00', ['status' => 'failed']); // too old

    $t = $today();
    expect($t['total'])->toBe(3)
        ->and($t['waiting']['count'])->toBe(1)
        ->and($t['waiting']['items'][0])->toMatchArray(['client' => 'Kopi Senja', 'approver_name' => 'Dewi', 'label_id' => $this->label->ulid])
        ->and($t['waiting']['items'][0]['url'])->toEndWith('/maya/kopi-senja')
        ->and($t['failed'])->toBe(['count' => 1, 'post' => ['id' => $failed->ulid, 'caption' => 'A new cover photo', 'platform' => 'instagram']])
        ->and(array_column($t['empty']['days'], 'date'))->toBe(['2026-11-16', '2026-11-18']);

    // Another person sees none of it.
    expect($this->actingAs(User::factory()->create())->getJson('/api/v1/me/today')->json('data.total'))->toBe(0);
});

it('has a switch for the app and one for the phone', function () {
    $this->actingAs($this->owner);
    $this->getJson('/api/v1/me/notification-settings')->assertJsonPath('data.morning_summary', true)->assertJsonPath('data.push_events.morning', true);
    $this->patchJson('/api/v1/me/notification-settings', ['morning_summary' => false])->assertOk()->assertJsonPath('data.morning_summary', false)->assertJsonPath('data.push', true);
    $this->getJson('/api/v1/me/today')->assertJsonPath('data.enabled', false);
    $this->patchJson('/api/v1/me/notification-settings', ['push_events' => ['morning' => false]])->assertJsonPath('data.push_events.morning', false)->assertJsonPath('data.push_events.approved', true)->assertJsonPath('data.morning_summary', false);
});

describe('the push at 08:00', function () {
    beforeEach(function () {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        config(['services.fcm.credentials' => base64_encode((string) json_encode(['project_id' => 'cs-test', 'client_email' => 'fcm@cs.test', 'private_key' => $pem]))]);
        $this->owner->deviceTokens()->create(['token' => 'tok-1', 'platform' => 'android', 'last_seen_at' => now()]);
        okPost('2026-11-11 10:00', ['status' => 'failed']);
    });

    it('goes out once, at eight in the person’s own timezone', function () {
        (new SendMorningSummaries)->handle();
        $this->travel(5)->minutes();
        (new SendMorningSummaries)->handle();
        Notification::assertSentToTimes($this->owner, MorningSummaryPush::class, 1);
        Notification::assertSentTo($this->owner, MorningSummaryPush::class, fn ($n, $channels) => $channels === [PushChannel::class]
            && $n->toPush($this->owner) === ['title' => '1 thing needs you today', 'body' => '1 failed', 'url' => '/space?today=1']);

        $this->travel(1)->day();
        (new SendMorningSummaries)->handle();
        Notification::assertSentToTimes($this->owner, MorningSummaryPush::class, 2);
    });

    it('follows its own switch, not the one in the app', function () {
        $this->owner->forceFill(['social_settings' => ['morning_summary' => false]])->save();
        (new SendMorningSummaries)->handle();
        Notification::assertSentToTimes($this->owner, MorningSummaryPush::class, 1);
    });

    it('uses the zone the app reported while the person set none', function () {
        $this->owner->update(['timezone' => null]);
        $this->actingAs($this->owner)->getJson('/api/v1/me/today?tz=Europe/London')->assertOk()->assertJsonPath('data.date', '2026-11-12');
        (new SendMorningSummaries)->handle();
        Notification::assertNothingSent(); // 01:20 in London
        $this->travel(7)->hours();
        (new SendMorningSummaries)->handle();
        Notification::assertSentToTimes($this->owner, MorningSummaryPush::class, 1);
        $this->getJson('/api/v1/me/today?tz=Mars/Base')->assertStatus(422);

        // One they set themselves wins.
        $this->owner->fresh()->update(['timezone' => 'Asia/Jakarta']);
        $this->actingAs($this->owner->fresh())->getJson('/api/v1/me/today?tz=America/New_York')->assertOk();
        expect($this->owner->fresh()->social_settings['device_timezone'])->toBe('Europe/London');
    });

    it('stays quiet at another hour, with a switch off, or with nothing to say', function (Closure $set) {
        $set($this->owner);
        (new SendMorningSummaries)->handle();
        Notification::assertNothingSent();
    })->with([
        'another hour' => [fn () => test()->travel(1)->hours()],
        'another timezone' => [fn (User $u) => $u->update(['timezone' => 'Europe/London'])],
        'a timezone nobody told us' => [fn (User $u) => $u->update(['timezone' => null])],
        'push off' => [fn (User $u) => $u->forceFill(['social_settings' => ['push_events' => ['morning' => false]]])->save()],
        'nothing to say' => [fn () => SocialPost::query()->delete()],
    ]);
});

it('says whether important days are wanted, on until switched off', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->getJson('/api/v1/me/today')->assertOk()->assertJsonPath('data.important_days', true);
    $this->patchJson('/api/v1/me/social-settings', ['important_days' => false])->assertOk()->assertJsonPath('data.important_days', false);
    $this->getJson('/api/v1/me/today')->assertJsonPath('data.important_days', false);
});
