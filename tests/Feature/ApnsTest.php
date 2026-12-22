<?php

use App\Models\DeviceToken;
use App\Models\User;
use App\Notifications\Channels\PushChannel;
use App\Support\Apns;
use App\Support\Fcm;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/* Push to the iPhone app: straight to Apple (Support\Apns). Android phones keep FCM. */

/** @return string the public key that checks the provider token */
function apnsOn(): string
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($key, $pem);
    config(['services.apns' => ['key' => $pem, 'key_id' => 'KEY1234567', 'team_id' => 'TEAM123456', 'sandbox' => false], 'services.apple.client_id' => 'space.creatif.app']);
    Cache::flush();

    return openssl_pkey_get_details($key)['key'];
}

function apnsUser(): User
{
    $user = User::factory()->create();
    $user->deviceTokens()->create(['token' => str_repeat('ab', 32), 'platform' => 'ios', 'last_seen_at' => now()]);

    return $user;
}

function apnsNotification(): Notification
{
    return new class extends Notification
    {
        /** @return array{title: string, body: string, url: string} */
        public function toPush(object $notifiable): array
        {
            return ['title' => 'Approved', 'body' => 'Your client approved a post.', 'url' => '/post/01ABC'];
        }
    };
}

it('registers an iPhone as ios, and refuses another platform', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->postJson('/api/v1/devices', ['token' => str_repeat('ab', 32), 'platform' => 'ios'])->assertCreated();
    expect(DeviceToken::query()->sole()->platform)->toBe('ios');
    $this->actingAs($user)->postJson('/api/v1/devices', ['token' => str_repeat('cd', 32), 'platform' => 'fridge'])->assertUnprocessable();
});

it('sends to Apple with a signed provider token, the app as topic and the path to open', function () {
    $public = apnsOn();
    Http::fake(['api.push.apple.com/*' => Http::response('', 200)]);

    (new PushChannel)->send(apnsUser(), apnsNotification());

    Http::assertSentCount(1);
    Http::assertSent(function (Request $r) use ($public) {
        $jwt = substr($r->header('authorization')[0], 7);
        $claims = JWT::decode($jwt, new Key($public, 'ES256'));

        return $r->url() === 'https://api.push.apple.com/3/device/'.str_repeat('ab', 32)
            && $claims->iss === 'TEAM123456'
            && $r->hasHeader('apns-topic', 'space.creatif.app')
            && $r['aps']['alert'] === ['title' => 'Approved', 'body' => 'Your client approved a post.']
            && $r['url'] === '/post/01ABC';
    });
});

it('forgets a phone Apple says is gone, and keeps it on any other refusal', function (int $status, string $reason, int $left) {
    apnsOn();
    Http::fake(['api.push.apple.com/*' => Http::response(['reason' => $reason], $status)]);
    (new PushChannel)->send(apnsUser(), apnsNotification());
    expect(DeviceToken::query()->count())->toBe($left);
})->with([[410, 'Unregistered', 0], [400, 'BadDeviceToken', 0], [403, 'InvalidProviderToken', 1], [503, 'ServiceUnavailable', 1]]);

it('is off without a key, even when Android push is on', function () {
    Http::fake();
    config(['services.apns.key' => '', 'services.fcm.credentials' => json_encode(['project_id' => 'p', 'client_email' => 'f@example.com', 'private_key' => 'k'])]);

    expect(Apns::configured())->toBeFalse()
        ->and(Fcm::configured())->toBeTrue()
        ->and(PushChannel::when(apnsUser()))->toBe([]);
    apnsOn();
    expect(PushChannel::when(apnsUser2()))->toBe([PushChannel::class]);
});

function apnsUser2(): User
{
    $user = User::factory()->create();
    $user->deviceTokens()->create(['token' => str_repeat('ef', 32), 'platform' => 'ios', 'last_seen_at' => now()]);

    return $user;
}
