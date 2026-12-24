<?php

use App\Enums\UserStatus;
use App\Models\User;
use App\Services\Analytics;
use App\Support\AccountDeletion;
use App\Support\AppleIdToken;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/*
 * POST /auth/apple/native — Sign in with Apple in the iPhone app. Tokens are
 * signed with a key made for the test; Apple's key set is faked to publish it.
 */

beforeEach(function () {
    config(['app.frontend_url' => 'https://app.test', 'services.apple.client_id' => 'space.creatif.app']);
    Cache::flush();
    $this->analytics = Analytics::fake();
    $this->anKey = anRsaKey();
    $this->anStatus = 200;
    Http::fake([AppleIdToken::JWKS_URL => fn () => Http::response(['keys' => [[
        'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'apple-1', 'n' => $this->anKey['n'], 'e' => $this->anKey['e'],
    ]]], $this->anStatus)]);
});

/** @return array{private: string, n: string, e: string} */
function anRsaKey(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $private);
    $rsa = openssl_pkey_get_details($key)['rsa'];

    return ['private' => $private, 'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])];
}

function anToken(array $claims = [], string $kid = 'apple-1', ?array $key = null): string
{
    $now = now()->getTimestamp();

    return JWT::encode([
        'iss' => 'https://appleid.apple.com',
        'aud' => 'space.creatif.app',
        'sub' => '001234.abc.0987',
        'email' => 'relay-x7k@example.com',
        'email_verified' => 'true',
        'iat' => $now,
        'exp' => $now + 600,
        ...$claims,
    ], ($key ?? test()->anKey)['private'], 'RS256', $kid);
}

function anPost(string $token, array $more = [])
{
    return test()->postJson('/auth/apple/native', ['id_token' => $token, ...$more]);
}

it('creates an account with the name the app sends, and signs it in', function () {
    anPost(anToken(), ['name' => '  Rani <b>Putri</b> '])->assertOk()->assertExactJson(['redirect' => 'https://app.test/onboarding']);

    $user = User::query()->sole();
    expect($user->apple_id)->toBe('001234.abc.0987')
        ->and($user->google_id)->toBeNull()
        ->and($user->name)->toBe('Rani Putri')
        ->and($user->email)->toBe('relay-x7k@example.com')
        ->and($user->email_verified_at)->not->toBeNull();
    $this->assertAuthenticatedAs($user);
    expect($this->analytics->captured('user_signed_up')[0]['properties'])->toMatchArray(['method' => 'apple', 'platform' => 'ios_app']);
});

it('signs a returning person in by apple_id and keeps their name', function () {
    $user = User::factory()->create(['email' => 'old@example.com', 'name' => 'Rani', 'apple_id' => '001234.abc.0987']);

    anPost(anToken(), ['name' => 'Someone Else', 'next' => '/social'])->assertOk()->assertExactJson(['redirect' => 'https://app.test/social']);

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->name)->toBe('Rani');
});

it('links an account with the same address, and leaves its Google id alone', function () {
    $user = User::factory()->create(['email' => 'rani@example.com', 'google_id' => 'g-1']);

    anPost(anToken(['email' => 'rani@example.com']))->assertOk()->assertExactJson(['redirect' => 'https://app.test/home']);

    expect($user->fresh()->only('google_id', 'apple_id'))->toBe(['google_id' => 'g-1', 'apple_id' => '001234.abc.0987']);
});

it('never leaves our origin', function () {
    anPost(anToken(), ['next' => '//evil.test'])->assertOk()->assertExactJson(['redirect' => 'https://app.test/onboarding']);
});

it('refuses a token that is not ours', function (Closure $token) {
    anPost($token())->assertStatus(422)->assertJson(['reason' => 'invalid_token']);
    $this->assertGuest();
    expect(User::query()->count())->toBe(0);
})->with([
    'another app' => [fn () => anToken(['aud' => 'com.other.app'])],
    'wrong issuer' => [fn () => anToken(['iss' => 'https://evil.test'])],
    'expired' => [fn () => anToken(['iat' => now()->subHour()->getTimestamp(), 'exp' => now()->subMinutes(5)->getTimestamp()])],
    'bad signature' => [fn () => anToken([], 'apple-1', anRsaKey())],
    'unknown kid' => [fn () => anToken([], 'apple-9')],
    'no email' => [fn () => anToken(['email' => null])],
    'unverified email' => [fn () => anToken(['email_verified' => false])],
    'not a JWT' => [fn () => 'nope'],
    'missing' => [fn () => ''],
]);

it('refuses staff matched by email only, and a suspended account', function () {
    $staff = User::factory()->create(['email' => 'staff@example.com', 'is_staff' => true]);
    anPost(anToken(['email' => 'staff@example.com']))->assertStatus(403)->assertJson(['reason' => 'apple_not_linked']);
    expect($staff->fresh()->apple_id)->toBeNull();

    User::factory()->create(['apple_id' => 'gone', 'status' => UserStatus::Suspended]);
    anPost(anToken(['sub' => 'gone']))->assertStatus(403)->assertJson(['reason' => 'suspended']);
    $this->assertGuest();
});

it('says apple_unavailable when the key set cannot be fetched', function () {
    $this->anStatus = 500;
    anPost(anToken())->assertStatus(503)->assertJson(['reason' => 'apple_unavailable']);
});

/** A Sign in with Apple key, as the owner would put it on the server. */
function anSigninKey(): void
{
    openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']), $pem);
    config(['services.apple.key' => $pem, 'services.apple.key_id' => 'KEY1234567', 'services.apns.team_id' => 'TEAM123456']);
}

it('keeps the refresh token encrypted, and ends the sign-in when the account is purged', function () {
    Notification::fake();
    Storage::fake('s3');
    anSigninKey();
    Http::fake([
        'appleid.apple.com/auth/token' => Http::response(['refresh_token' => 'r.apple.1']),
        'appleid.apple.com/auth/revoke' => Http::response(null, 200),
    ]);
    anPost(anToken(), ['authorization_code' => 'c.one.time'])->assertOk();

    $user = User::query()->sole();
    expect($user->apple_refresh_token)->toBe('r.apple.1')
        ->and(DB::table('users')->value('apple_refresh_token'))->not->toContain('r.apple.1')
        ->and($user->toArray())->not->toHaveKey('apple_refresh_token');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/auth/token') && $r['code'] === 'c.one.time'
        && $r['client_id'] === 'space.creatif.app' && substr_count((string) $r['client_secret'], '.') === 2);

    AccountDeletion::purge($user);
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/auth/revoke') && $r['token'] === 'r.apple.1');
    expect(DB::table('users')->value('apple_refresh_token'))->toBeNull();
});

it('signs in and purges all the same without a key, or when Apple refuses', function () {
    Notification::fake();
    Storage::fake('s3');
    anPost(anToken(), ['authorization_code' => 'c.one.time'])->assertOk();
    expect(User::query()->sole()->apple_refresh_token)->toBeNull();
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/auth/token'));

    anSigninKey();
    Http::fake(['appleid.apple.com/auth/token' => Http::response(['error' => 'invalid_grant'], 400), 'appleid.apple.com/auth/revoke' => Http::response(null, 500)]);
    anPost(anToken(), ['authorization_code' => 'c.used'])->assertOk();
    $user = User::query()->sole();
    expect($user->apple_refresh_token)->toBeNull();

    $user->forceFill(['apple_refresh_token' => 'r.apple.2'])->save();
    AccountDeletion::purge($user->fresh());
    expect(DB::table('users')->value('status'))->toBe(UserStatus::Deleted->value);
});
