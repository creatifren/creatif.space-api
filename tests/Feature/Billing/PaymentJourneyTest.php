<?php

use App\Billing\CreemReplay;
use App\Jobs\EndRefundedPlan;
use App\Jobs\ExpireSubscriptions;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\BillingNeedsReview;
use App\Notifications\SubscriptionStarted;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/*
 * One customer from the first click to Free again, through the same endpoints
 * the app calls and signed Creem webhooks: checkout, payment, renewal, upgrade,
 * cancel, end of the period, refund. Creem is a stand-in; no money, no network.
 */

beforeEach(function () {
    Notification::fake();
    Http::preventStrayRequests();
    $n = 0;
    Http::fake(['test-api.creem.io/*' => function () use (&$n) {
        $n++;

        return Http::response(['id' => "ch_j{$n}", 'checkout_url' => "https://checkout.creem.io/j{$n}", 'status' => 'active']);
    }]);
    $this->travelTo('2026-12-25 09:00:00');
    $this->replay = new CreemReplay('journey');
    $this->owner = User::factory()->create();
});

/** What Settings › Subscription is told: plan key, Monthly Credits, set to cancel. */
function planScreen(User $user): array
{
    $data = test()->actingAs($user->fresh())->getJson('/api/v1/me/subscription')->assertOk()->json('data');

    return [$data['plan']['key'], $data['monthly_amount'], ($data['subscription']['cancelled_at'] ?? null) !== null];
}

function pay(User $user, string $plan, string $transaction, int $amount, string $from): int
{
    $sub = Subscription::query()->where('user_id', $user->id)->latest('id')->firstOrFail();

    return test()->replay->send(test()->replay->event('subscription.paid', [
        'subscription_id' => $sub->creem_subscription_id ?? 'sub_journey_'.$sub->id,
        'subscription_ulid' => $sub->ulid, 'customer_id' => 'cust_journey',
        'product' => (string) config("services.creem.products.{$plan}"), 'status' => 'active',
        'transaction_id' => $transaction, 'amount' => $amount,
        'period_start' => now()->parse($from)->toIso8601String(),
        'period_end' => now()->parse($from)->addMonth()->toIso8601String(),
    ]));
}

function refundOf(string $transaction, int $amount): int
{
    return test()->replay->send(test()->replay->event('refund.created', [
        'refund_id' => 'ref_'.$transaction, 'transaction_id' => $transaction, 'amount' => $amount,
    ]));
}

function buyPro(User $user): void
{
    test()->actingAs($user)->postJson('/api/v1/me/subscription/checkout', ['plan' => 'pro', 'period' => 'monthly'])->assertCreated();
    expect(pay($user, 'pro_monthly', 'tran_first', 999, '2026-12-25 09:00:00'))->toBe(200);
}

it('takes a customer from checkout to Pro, a renewal, Max, cancel and Free again', function () {
    expect(planScreen($this->owner))->toBe(['free', 3000, false]);

    // Opening the checkout gives nothing; the payment does.
    $this->postJson('/api/v1/me/subscription/checkout', ['plan' => 'pro', 'period' => 'monthly'])
        ->assertCreated()->assertJsonPath('data.checkout_url', 'https://checkout.creem.io/j1');
    expect(planScreen($this->owner))->toBe(['free', 3000, false]);
    expect(pay($this->owner, 'pro_monthly', 'tran_first', 999, '2026-12-25 09:00:00'))->toBe(200)
        ->and(planScreen($this->owner))->toBe(['pro', 45000, false]);
    Notification::assertSentToTimes($this->owner, SubscriptionStarted::class, 1);

    // The period ends and the renewal's webhook is an hour late: still Pro meanwhile.
    $this->travelTo('2027-01-25 10:00:00');
    expect(planScreen($this->owner))->toBe(['pro', 45000, false]);
    expect(pay($this->owner, 'pro_monthly', 'tran_renewal', 999, '2027-01-25 09:00:00'))->toBe(200)
        ->and(planScreen($this->owner))->toBe(['pro', 45000, false]);

    // Upgrade: Pro until the Max payment has arrived.
    $this->postJson('/api/v1/me/subscription/checkout', ['plan' => 'max', 'period' => 'monthly'])->assertAccepted();
    expect(planScreen($this->owner))->toBe(['pro', 45000, false]);
    expect(pay($this->owner, 'max_monthly', 'tran_max', 1499, '2027-01-25 10:00:00'))->toBe(200)
        ->and(planScreen($this->owner))->toBe(['max', 150000, false]);

    // Cancel: Max to the last day, then Free without waiting for any job.
    $this->postJson('/api/v1/me/subscription/cancel')->assertOk();
    expect(planScreen($this->owner))->toBe(['max', 150000, true]);
    $this->travelTo('2027-02-25 09:59:00');
    expect(planScreen($this->owner))->toBe(['max', 150000, true]);
    $this->travelTo('2027-02-25 10:01:00');
    expect(planScreen($this->owner))->toBe(['free', 3000, false]);

    // Three payments, three paid invoices, each once.
    expect(Invoice::query()->where('status', 'paid')->orderBy('id')->pluck('amount')->all())->toBe([999, 999, 1499])
        ->and(Subscription::query()->where('user_id', $this->owner->id)->count())->toBe(1);

    // And back again: a new checkout, not the old plan.
    $this->postJson('/api/v1/me/subscription/checkout', ['plan' => 'pro', 'period' => 'monthly'])
        ->assertCreated();
    expect(planScreen($this->owner)[0])->toBe('free');
});

it('ends the plan at once when its payment is refunded in full, and stops it at Creem', function () {
    buyPro($this->owner);

    expect(refundOf('tran_first', 999))->toBe(200)->and(refundOf('tran_first', 999))->toBe(200)
        ->and(Invoice::query()->sole()->status->value)->toBe('refunded')
        ->and(planScreen($this->owner))->toBe(['free', 3000, false]);
    Http::assertSentCount(2); // the checkout, and one cancellation however often the refund is replayed
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/cancel') && $r['mode'] === 'immediate');

    // Creem confirms the cancellation: still Free, although the period runs on.
    $sub = Subscription::query()->sole();
    $event = $this->replay->event('subscription.scheduled_cancel', [
        'subscription_id' => $sub->creem_subscription_id, 'subscription_ulid' => $sub->ulid, 'customer_id' => 'cust_journey',
        'product' => (string) config('services.creem.products.pro_monthly'),
        'period_start' => $sub->current_period_start->toIso8601String(), 'period_end' => $sub->current_period_end->toIso8601String(),
    ]);
    $event['eventType'] = 'subscription.canceled';
    expect($this->replay->send($event))->toBe(200)->and(planScreen($this->owner)[0])->toBe('free');

    // They can buy again.
    $this->actingAs($this->owner)->postJson('/api/v1/me/subscription/checkout', ['plan' => 'pro', 'period' => 'monthly'])->assertCreated();
});

it('ends a refunded plan that was already set to end', function () {
    buyPro($this->owner);
    $this->actingAs($this->owner)->postJson('/api/v1/me/subscription/cancel')->assertOk();
    refundOf('tran_first', 999);
    expect(planScreen($this->owner)[0])->toBe('free');
});

it('keeps the plan when the refunded payment was a duplicate or an older month, and tells staff', function (string $secondFrom, string $refunded, string $product, string $says) {
    $staff = User::factory()->create();
    $staff->forceFill(['is_staff' => true])->save();
    buyPro($this->owner);
    $this->travelTo($secondFrom);
    pay($this->owner, $product, 'tran_second', 999, $secondFrom);

    refundOf($refunded, 999);

    expect(planScreen($this->owner)[0])->toBe($product === 'max_monthly' ? 'max' : 'pro');
    Notification::assertSentToTimes($staff, BillingNeedsReview::class, 1);
    Notification::assertSentTo($staff, BillingNeedsReview::class, fn ($n) => str_contains((string) json_encode(get_object_vars($n)), $says));
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/cancel'));
})->with([
    'charged twice the same day' => ['2026-12-25 09:05:00', 'tran_second', 'pro_monthly', 'a double charge'],
    'the month before' => ['2027-01-25 09:00:00', 'tran_first', 'pro_monthly', 'an earlier period'],
    'a plan change' => ['2026-12-25 11:00:00', 'tran_second', 'max_monthly', 'IS STILL RUNNING'],
]);

it('does not give a refunded plan back when a late past_due event arrives', function () {
    buyPro($this->owner);
    $sub = Subscription::query()->sole();
    refundOf('tran_first', 999);
    $event = $this->replay->event('subscription.scheduled_cancel', [
        'subscription_id' => $sub->creem_subscription_id, 'subscription_ulid' => $sub->ulid, 'customer_id' => 'cust_journey',
        'product' => (string) config('services.creem.products.pro_monthly'),
        'period_start' => $sub->current_period_start->toIso8601String(), 'period_end' => $sub->current_period_end->toIso8601String(),
    ]);
    $event['eventType'] = 'subscription.past_due';
    expect($this->replay->send($event))->toBe(200)->and(planScreen($this->owner)[0])->toBe('free');
});

it('takes a subscription that is over at Creem already as done, but not one only set to end', function (string $status, bool $done) {
    buyPro($this->owner);
    $sub = Subscription::query()->sole();
    Http::swap(new Factory);
    Http::fake(['*/cancel' => Http::response([], 400), '*' => Http::response(['id' => $sub->creem_subscription_id, 'status' => $status])]);
    $run = fn () => app()->call([new EndRefundedPlan($sub, 'evt_1'), 'handle']);
    $done ? $run() : expect($run)->toThrow(RequestException::class);
    expect(true)->toBeTrue();
})->with([['canceled', true], ['scheduled_cancel', false], ['active', false]]);

it('leaves the plan alone after a partial refund', function () {
    buyPro($this->owner);
    $event = $this->replay->event('refund.created', ['refund_id' => 'ref_part', 'transaction_id' => 'tran_first', 'amount' => 999]);
    $event['object']['refund_amount'] = $event['object']['transaction']['refunded_amount'] = 300;
    expect($this->replay->send($event))->toBe(200)->and(planScreen($this->owner)[0])->toBe('pro');
});

it('asks staff to check when Creem does not confirm the cancellation', function () {
    $staff = User::factory()->create();
    $staff->forceFill(['is_staff' => true])->save();
    buyPro($this->owner);
    (new EndRefundedPlan(Subscription::query()->sole(), 'evt_1'))->failed(null);
    Notification::assertSentToTimes($staff, BillingNeedsReview::class, 1);
});

it('keeps the plan through a failed card, and ends it when the grace is over', function () {
    buyPro($this->owner);
    $this->travelTo('2027-01-25 10:00:00');
    $sub = Subscription::query()->sole();
    $event = $this->replay->event('subscription.scheduled_cancel', [
        'subscription_id' => $sub->creem_subscription_id, 'subscription_ulid' => $sub->ulid, 'customer_id' => 'cust_journey',
        'product' => (string) config('services.creem.products.pro_monthly'),
        'period_start' => $sub->current_period_start->toIso8601String(), 'period_end' => $sub->current_period_end->toIso8601String(),
    ]);
    $event['eventType'] = 'subscription.past_due';
    expect($this->replay->send($event))->toBe(200)->and(planScreen($this->owner)[0])->toBe('pro');

    $this->travel(Subscription::GRACE_DAYS + 1)->days();
    app()->call([new ExpireSubscriptions, 'handle']);
    expect(planScreen($this->owner)[0])->toBe('free');
});
