<?php

use App\Enums\SubscriptionStatus;
use App\Jobs\ExpireSubscriptions;
use App\Models\CreditPurchase;
use App\Models\Subscription;
use App\Models\User;
use App\Support\AppStoreBilling;
use App\Support\Wallet;
use Tests\Support\AppStoreFake;

/*
 * In-App Purchase in the iPhone app: POST /billing/apple/verify and /credits
 * (the app hands over a signed transaction) and POST /webhooks/app-store
 * (App Store Server Notifications V2).
 */

beforeEach(fn () => AppStoreFake::install());

function appleVerify(User $user, string $jws, string $what = 'verify')
{
    return test()->actingAs($user)->postJson("/api/v1/billing/apple/{$what}", ['signed_transaction' => $jws]);
}

function appleNotify(array $body)
{
    return test()->postJson('/api/v1/webhooks/app-store', $body);
}

/** A later period of the same subscription. */
function appleRenewal(User $user, string $product = 'pro_monthly', array $with = []): string
{
    return AppStoreFake::transaction($user, $product, $with + [
        'transactionId' => '2000000000000002',
        'originalTransactionId' => '2000000000000001',
        'purchaseDate' => AppStoreFake::ms(now()),
        'expiresDate' => AppStoreFake::ms(now()->addMonths(2)),
    ]);
}

it('names an account the way StoreKit does, both ways', function () {
    $user = User::factory()->create();
    $token = AppStoreBilling::accountToken($user);

    expect($token)->toMatch('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/')
        ->and(AppStoreBilling::buyer(['appAccountToken' => strtoupper($token)])?->id)->toBe($user->id)
        ->and(AppStoreBilling::buyer(['appAccountToken' => 'nope']))->toBeNull()
        ->and(AppStoreBilling::buyer([]))->toBeNull();
});

describe('verify', function () {
    it('starts the plan Apple says was bought, once', function () {
        $user = User::factory()->create();
        $jws = AppStoreFake::transaction($user, 'max_yearly', ['expiresDate' => AppStoreFake::ms(now()->addYear())]);

        appleVerify($user, $jws)->assertOk()->assertJson(['plan' => 'max', 'period' => 'yearly', 'status' => 'active', 'provider' => 'apple']);
        appleVerify($user, $jws)->assertOk();

        expect(Subscription::query()->count())->toBe(1)
            ->and($user->fresh()->plan()->key->value ?? $user->fresh()->plan()->key)->toBe('max');
        $this->actingAs($user)->getJson('/api/v1/me/subscription')->assertOk()
            ->assertJsonPath('data.plan.provider', 'apple')
            ->assertJsonPath('data.subscription.manage_url', 'https://apps.apple.com/account/subscriptions');
    });

    it('needs a sign-in', function () {
        $this->postJson('/api/v1/billing/apple/verify', ['signed_transaction' => 'x'])->assertUnauthorized();
    });

    it('refuses what Apple did not sign for this app', function (Closure $jws) {
        $user = User::factory()->create();
        appleVerify($user, $jws($user))->assertStatus(422)->assertJsonPath('reason', 'invalid_transaction');
        expect(Subscription::query()->count())->toBe(0);
    })->with([
        'not a JWS' => [fn () => 'abc'],
        'a chain to another root' => [fn () => AppStoreFake::sign(['transactionId' => '1'], AppStoreFake::chain())],
        'another app' => [fn (User $u) => AppStoreFake::transaction($u, with: ['bundleId' => 'com.other'])],
        'an Xcode test purchase' => [fn (User $u) => AppStoreFake::transaction($u, with: ['environment' => 'Xcode'])],
        'a payload changed after signing' => [function (User $u) {
            [$h, , $s] = explode('.', AppStoreFake::transaction($u));
            $p = explode('.', AppStoreFake::transaction($u, 'max_yearly'))[1];

            return "{$h}.{$p}.{$s}";
        }],
    ]);

    it('refuses certificates under Apple’s root that are not the App Store’s', function (string $leaf, string $intermediate) {
        $chain = AppStoreFake::chain($leaf, $intermediate);
        config(['services.app_store.root_sha256' => $chain['root']]);

        appleVerify(User::factory()->create(), AppStoreFake::sign(['transactionId' => '1'], $chain))->assertStatus(422);
    })->with([
        'leaf' => ['1.2.3.4', AppStoreFake::INTERMEDIATE],
        'intermediate' => [AppStoreFake::LEAF, '1.2.3.4'],
    ]);

    it('refuses another account’s purchase and an unknown product', function () {
        [$buyer, $other] = User::factory()->count(2)->create();
        appleVerify($other, AppStoreFake::transaction($buyer))->assertForbidden()->assertJsonPath('reason', 'account_mismatch');
        appleVerify($buyer, AppStoreFake::transaction($buyer, 'nope'))->assertStatus(422)->assertJsonPath('reason', 'unknown_product');
    });

    it('grants nothing for a period that is over', function () {
        $user = User::factory()->create();
        appleVerify($user, AppStoreFake::transaction($user, with: [
            'purchaseDate' => AppStoreFake::ms(now()->subMonths(2)), 'expiresDate' => AppStoreFake::ms(now()->subMonth()),
        ]))->assertOk()->assertJsonPath('status', 'expired');
        expect($user->fresh()->activeSubscription())->toBeNull();
    });

    it('moves up a plan on the same row, and the old purchase cannot bring it back down', function () {
        $user = User::factory()->create();
        $old = AppStoreFake::transaction($user);
        appleVerify($user, $old)->assertOk();
        appleVerify($user, appleRenewal($user, 'max_monthly'))->assertOk()->assertJsonPath('plan', 'max');
        appleVerify($user, $old)->assertOk()->assertJsonPath('plan', 'max');

        expect(Subscription::query()->count())->toBe(1);
    });

    it('follows the Apple Account to the person who bought last', function () {
        [$first, $second] = User::factory()->count(2)->create();
        $old = AppStoreFake::transaction($first);
        appleVerify($first, $old)->assertOk();
        appleVerify($second, appleRenewal($second, 'max_monthly'))->assertOk();

        expect($second->fresh()->activeSubscription()?->plan->key)->not->toBeNull()
            ->and($first->fresh()->activeSubscription())->toBeNull();
        appleVerify($first, $old)->assertForbidden();
    });

    it('keeps the web and Google Play from selling a second plan', function () {
        $user = User::factory()->create();
        appleVerify($user, AppStoreFake::transaction($user))->assertOk();

        $this->actingAs($user)->postJson('/api/v1/me/subscription/checkout', ['plan' => 'max', 'period' => 'monthly'])
            ->assertStatus(409)->assertJsonPath('reason', 'active_app_store_subscription');
    });
});

describe('Credits', function () {
    it('lands once per purchase', function () {
        $user = User::factory()->create();
        $before = Wallet::balance($user, Wallet::CREDITS);
        $jws = AppStoreFake::transaction($user, 'credits_100000');

        appleVerify($user, $jws, 'credits')->assertOk()->assertJson(['credits_added' => 100_000, 'already_added' => false]);
        appleVerify($user, $jws, 'credits')->assertOk()->assertJson(['credits_added' => 0, 'already_added' => true]);
        expect(Wallet::balance($user, Wallet::CREDITS) - $before)->toBe(100_000);
    });

    it('refuses another account’s, a refunded one, and a plan', function () {
        [$user, $other] = User::factory()->count(2)->create();
        appleVerify($other, AppStoreFake::transaction($user, 'credits_50000'), 'credits')->assertForbidden();
        appleVerify($user, AppStoreFake::transaction($user, 'credits_50000', ['revocationDate' => AppStoreFake::ms(now())]), 'credits')->assertStatus(422);
        appleVerify($user, AppStoreFake::transaction($user), 'credits')->assertStatus(422);
        expect(CreditPurchase::query()->count())->toBe(0);
    });

    it('goes back when Apple refunds it, once, and sending the purchase again adds nothing', function () {
        $user = User::factory()->create();
        $before = Wallet::balance($user, Wallet::CREDITS);
        $jws = AppStoreFake::transaction($user, 'credits_50000');
        appleVerify($user, $jws, 'credits')->assertOk();

        $refund = fn () => AppStoreFake::notification('REFUND', AppStoreFake::transaction($user, 'credits_50000', ['revocationDate' => AppStoreFake::ms(now())]));
        appleNotify($refund())->assertOk()->assertJsonPath('outcome', 'credits_refunded');
        appleNotify($refund())->assertOk()->assertJsonPath('outcome', 'already_refunded');
        appleVerify($user, $jws, 'credits')->assertOk()->assertJsonPath('credits_added', 0);

        expect(Wallet::balance($user, Wallet::CREDITS))->toBe($before);
    });
});

describe('notifications', function () {
    it('answers 401 to anything Apple did not sign', function () {
        appleNotify([])->assertUnauthorized();
        appleNotify(['signedPayload' => AppStoreFake::sign(['notificationType' => 'TEST'], AppStoreFake::chain())])->assertUnauthorized();
        appleNotify(AppStoreFake::notification('TEST', null))->assertOk()->assertJsonPath('outcome', 'test');
    });

    it('starts the plan even when the app never reported it', function () {
        $user = User::factory()->create();
        appleNotify(AppStoreFake::notification('SUBSCRIBED', AppStoreFake::transaction($user), 1))->assertOk()->assertJsonPath('outcome', 'applied');
        appleVerify($user, AppStoreFake::transaction($user))->assertOk();

        expect(Subscription::query()->count())->toBe(1)
            ->and($user->fresh()->activeSubscription()?->provider)->toBe('apple');
    });

    it('follows renewal, cancelling, and coming back', function () {
        $user = User::factory()->create();
        appleVerify($user, AppStoreFake::transaction($user))->assertOk();
        appleNotify(AppStoreFake::notification('DID_RENEW', appleRenewal($user), 1))->assertOk();
        $row = Subscription::query()->sole();
        expect($row->current_period_end->gt(now()->addDays(50)))->toBeTrue();

        appleNotify(AppStoreFake::notification('DID_CHANGE_RENEWAL_STATUS', appleRenewal($user), 1, ['autoRenewStatus' => 0]))->assertOk();
        expect($row->refresh()->status)->toBe(SubscriptionStatus::Cancelled)->and($row->isEntitled())->toBeTrue();
        // The app sends the purchase again on every start: still cancelled.
        appleVerify($user, appleRenewal($user))->assertOk()->assertJsonPath('status', 'cancelled');

        appleNotify(AppStoreFake::notification('DID_CHANGE_RENEWAL_STATUS', appleRenewal($user), 1))->assertOk();
        expect($row->refresh()->status)->toBe(SubscriptionStatus::Active)->and($row->cancelled_at)->toBeNull();
    });

    it('holds the plan while the card is retried, then ends it', function () {
        $user = User::factory()->create();
        $lapsed = fn () => AppStoreFake::transaction($user, with: [
            'purchaseDate' => AppStoreFake::ms(now()->subMonth()), 'expiresDate' => AppStoreFake::ms(now()->subMinute()),
        ]);
        appleNotify(AppStoreFake::notification('DID_FAIL_TO_RENEW', $lapsed(), 4, ['gracePeriodExpiresDate' => AppStoreFake::ms(now()->addDays(16))]))->assertOk();
        $row = Subscription::query()->sole();
        expect($row->status)->toBe(SubscriptionStatus::Active)->and($row->isEntitled())->toBeTrue();

        appleNotify(AppStoreFake::notification('GRACE_PERIOD_EXPIRED', $lapsed(), 3))->assertOk();
        expect($row->refresh()->status)->toBe(SubscriptionStatus::PastDue)->and($row->isEntitled())->toBeTrue();

        appleNotify(AppStoreFake::notification('EXPIRED', $lapsed(), 2))->assertOk();
        expect($row->refresh()->isEntitled())->toBeFalse();
    });

    it('ends the plan on a refund, for good', function () {
        $user = User::factory()->create();
        $jws = AppStoreFake::transaction($user);
        appleVerify($user, $jws)->assertOk();
        appleNotify(AppStoreFake::notification('REFUND', AppStoreFake::transaction($user, with: ['revocationDate' => AppStoreFake::ms(now())]), 5))->assertOk();
        appleVerify($user, $jws)->assertOk()->assertJsonPath('status', 'expired');

        expect($user->fresh()->activeSubscription())->toBeNull();
    });

    it('ignores a late one and a repeated one', function () {
        $user = User::factory()->create();
        $renewed = AppStoreFake::notification('DID_RENEW', appleRenewal($user), 1);
        appleNotify($renewed)->assertJsonPath('outcome', 'applied');
        appleNotify($renewed)->assertJsonPath('outcome', 'duplicate');
        // About the period before.
        appleNotify(AppStoreFake::notification('EXPIRED', AppStoreFake::transaction($user), 2))->assertJsonPath('outcome', 'stale');
        // About this period, signed before the last one we applied.
        appleNotify(AppStoreFake::notification('EXPIRED', appleRenewal($user), 2, with: ['signedDate' => AppStoreFake::ms(now()) - 1000]))
            ->assertStatus(200)->assertJsonPath('outcome', 'stale');

        expect($user->fresh()->activeSubscription())->not->toBeNull();
    });
});

it('ends a plan whose last notification never came', function () {
    $user = User::factory()->create();
    appleVerify($user, AppStoreFake::transaction($user))->assertOk();
    $row = Subscription::query()->sole();

    $row->update(['current_period_end' => now()->subDays(Subscription::GRACE_DAYS - 1)]);
    app()->call([new ExpireSubscriptions, 'handle']);
    expect($row->refresh()->status)->toBe(SubscriptionStatus::Active);

    $row->update(['current_period_end' => now()->subDays(Subscription::GRACE_DAYS + 1)]);
    app()->call([new ExpireSubscriptions, 'handle']);
    expect($row->refresh()->status)->toBe(SubscriptionStatus::Expired);
});
