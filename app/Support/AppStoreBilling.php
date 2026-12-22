<?php

namespace App\Support;

use App\Enums\SubscriptionStatus;
use App\Exceptions\AppStoreRefused;
use App\Exceptions\InvalidAppStoreData;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * App Store subscriptions on our Subscription rows.
 *
 * Two sources, both signed by Apple (AppStoreSignedData): the transaction
 * the iPhone app hands over right after buying, and server notifications,
 * which also say how the subscription stands now.
 *
 *   status 1 active         → Active; with renewal turned off, Cancelled (entitled until it expires)
 *   status 4 grace period   → Active until the grace period ends
 *   status 3 billing retry  → PastDue (the usual grace window, then Expired)
 *   status 2, 5             → Expired (ended, refunded)
 *
 * A row is keyed by originalTransactionId. Apple keeps one such id per Apple
 * Account, so if someone else signs in on that iPhone and buys, the row moves
 * to them: Apple has ended or replaced the earlier purchase by then.
 */
class AppStoreBilling
{
    private const ACTIVE = 1;

    private const EXPIRED = 2;

    private const BILLING_RETRY = 3;

    private const GRACE_PERIOD = 4;

    private const REVOKED = 5;

    public function __construct(private AppStoreSignedData $signed) {}

    /**
     * A signed transaction for our app.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidAppStoreData
     */
    public function transaction(string $jws): array
    {
        $tx = $this->signed->verify($jws);
        if (($tx['bundleId'] ?? null) !== config('services.app_store.bundle_id')) {
            throw new InvalidAppStoreData('wrong bundleId');
        }
        // Sandbox is accepted on purpose: App Review and TestFlight buy
        // there, against this server. Only our own testers can.
        if (! in_array($tx['environment'] ?? null, ['Production', 'Sandbox'], true)) {
            throw new InvalidAppStoreData('wrong environment');
        }
        foreach (['transactionId', 'originalTransactionId', 'productId'] as $key) {
            if (! is_string($tx[$key] ?? null) || $tx[$key] === '' || strlen($tx[$key]) > 64) {
                throw new InvalidAppStoreData("no {$key}");
            }
        }
        if (! is_int($tx['purchaseDate'] ?? null)) {
            throw new InvalidAppStoreData('no purchaseDate');
        }

        return $tx;
    }

    /**
     * The plan and period an App Store product sells, or null when it is not a plan.
     *
     * @return array{plan: string, period: string}|null
     */
    public static function product(mixed $productId): ?array
    {
        return is_string($productId) ? (config('services.app_store.products', [])[$productId] ?? null) : null;
    }

    /** Our user's id in the shape StoreKit takes as appAccountToken: the same 128 bits as a UUID. */
    public static function accountToken(User $user): string
    {
        return Ulid::fromString($user->ulid)->toRfc4122();
    }

    /** @param  array<string, mixed>  $tx */
    public static function belongsTo(array $tx, User $user): bool
    {
        return is_string($tx['appAccountToken'] ?? null) && strtolower($tx['appAccountToken']) === self::accountToken($user);
    }

    /** @param  array<string, mixed>  $tx */
    public static function buyer(array $tx): ?User
    {
        try {
            $ulid = Ulid::fromString((string) ($tx['appAccountToken'] ?? ''))->toBase32();
        } catch (Throwable) {
            return null;
        }

        return User::query()->where('ulid', $ulid)->first();
    }

    /**
     * The app handed over a transaction. It proves a purchase, not that it
     * still stands: one we already hold, or an older one, changes nothing,
     * so a refund cannot be undone by sending the purchase again.
     *
     * @param  array<string, mixed>  $tx
     */
    public function fromDevice(User $user, array $tx): Subscription
    {
        if (self::product($tx['productId']) === null) {
            throw AppStoreRefused::unknownProduct();
        }
        if (! self::belongsTo($tx, $user)) {
            throw AppStoreRefused::accountMismatch();
        }

        return DB::transaction(function () use ($user, $tx) {
            $row = $this->lock($user, $tx);
            $held = $row !== null && $row->apple_transaction_id === $tx['transactionId'] && ! isset($tx['revocationDate']);
            if ($row !== null && ($held || $this->isOlder($tx, $row))) {
                return $row->user_id === $user->id ? $row : throw AppStoreRefused::accountMismatch();
            }

            $expires = self::time($tx['expiresDate'] ?? null);
            $ended = isset($tx['revocationDate']) || ($tx['isUpgraded'] ?? false) === true || $expires === null || $expires->isPast();

            return $this->apply($user, $row, $tx, [
                'status' => $ended ? SubscriptionStatus::Expired : SubscriptionStatus::Active,
                'period_end' => $expires,
                'grace_ends_at' => null,
                'auto_renewing' => ! $ended,
            ]);
        });
    }

    /**
     * A notification about a subscription. The person is the one the
     * purchase names, so a plan starts even if the app never got to us.
     *
     * @param  array<string, mixed>  $tx
     * @param  array<string, mixed>  $renewal
     * @return string what happened, for the log
     */
    public function fromNotification(array $tx, array $renewal, int $status, int $signedMs): string
    {
        if (self::product($tx['productId']) === null) {
            return 'unknown_product';
        }
        $user = self::buyer($tx)
            ?? Subscription::query()->where('apple_original_transaction_id', $tx['originalTransactionId'])->first()?->user;
        if ($user === null) {
            return 'unknown_account';
        }

        return DB::transaction(function () use ($user, $tx, $renewal, $status, $signedMs) {
            $row = $this->lock($user, $tx);
            if ($row !== null && ($this->isOlder($tx, $row) || $signedMs < (int) $row->apple_signed_ms)) {
                return 'stale';
            }

            $expires = self::time($tx['expiresDate'] ?? null);
            $grace = self::time($renewal['gracePeriodExpiresDate'] ?? null);
            $renews = ($renewal['autoRenewStatus'] ?? 1) === 1;
            $target = match ($status) {
                self::ACTIVE => ['status' => $renews ? SubscriptionStatus::Active
                    : ($expires?->isFuture() ? SubscriptionStatus::Cancelled : SubscriptionStatus::Expired),
                    'period_end' => $expires, 'grace_ends_at' => null],
                self::GRACE_PERIOD => ['status' => SubscriptionStatus::Active, 'period_end' => $grace ?? $expires, 'grace_ends_at' => $grace],
                // As with Creem and Play: a fixed window while the card is retried.
                self::BILLING_RETRY => ['status' => SubscriptionStatus::PastDue, 'period_end' => $expires,
                    'grace_ends_at' => $row !== null && $row->status === SubscriptionStatus::PastDue && $row->grace_ends_at !== null
                        ? $row->grace_ends_at->toImmutable()
                        : now()->toImmutable()->addDays(Subscription::GRACE_DAYS)],
                self::EXPIRED, self::REVOKED => ['status' => SubscriptionStatus::Expired, 'period_end' => $expires, 'grace_ends_at' => null],
                default => null,
            };
            if ($target === null) {
                return 'unmapped';
            }

            $this->apply($user, $row, $tx, $target + ['auto_renewing' => $renews], $signedMs);

            return 'applied';
        });
    }

    /**
     * The row for this purchase, locked, behind the account's lock.
     *
     * @param  array<string, mixed>  $tx
     */
    private function lock(User $user, array $tx): ?Subscription
    {
        User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

        return Subscription::query()->where('apple_original_transaction_id', $tx['originalTransactionId'])->lockForUpdate()->first();
    }

    /**
     * An earlier period, or the plan an upgrade replaced.
     *
     * @param  array<string, mixed>  $tx
     */
    private function isOlder(array $tx, Subscription $row): bool
    {
        return $row->current_period_start !== null && self::time($tx['purchaseDate'])->lt($row->current_period_start);
    }

    /** Apple's milliseconds in the app's zone, whole seconds as our columns hold them. */
    private static function time(mixed $ms): ?CarbonImmutable
    {
        return is_int($ms) ? CarbonImmutable::createFromTimestamp(intdiv($ms, 1000), (string) config('app.timezone')) : null;
    }

    /**
     * @param  array<string, mixed>  $tx
     * @param  array{status: SubscriptionStatus, period_end: CarbonImmutable|null, grace_ends_at: CarbonImmutable|null, auto_renewing: bool}  $target
     */
    private function apply(User $user, ?Subscription $row, array $tx, array $target, ?int $signedMs = null): Subscription
    {
        $product = self::product($tx['productId']) ?? throw AppStoreRefused::unknownProduct();
        $plan = Plan::query()->where('key', $product['plan'])->firstOrFail();
        $planBefore = ProductEvents::planOf($user);

        $created = $row === null;
        $moved = $row !== null && $row->user_id !== $user->id;
        $previousOwner = $moved ? $row->user : null;
        $previousPlan = $previousOwner === null ? null : ProductEvents::planOf($previousOwner);
        $wasEntitled = ! $moved && ($row?->isEntitled() ?? false);
        $wasCancelled = ! $moved && $row?->cancelled_at !== null;

        $row ??= new Subscription(['seats' => 1]);
        $row->user_id = $user->id;
        $row->fill([
            'plan_id' => $plan->id,
            'provider' => Subscription::PROVIDER_APPLE,
            'billing_period' => $product['period'],
            'status' => $target['status'],
            'apple_original_transaction_id' => $tx['originalTransactionId'],
            'apple_transaction_id' => $tx['transactionId'],
            'apple_product_id' => $tx['productId'],
            'apple_environment' => $tx['environment'],
            'apple_auto_renewing' => $target['auto_renewing'],
            'apple_signed_ms' => $signedMs ?? $row->apple_signed_ms,
            'current_period_start' => self::time($tx['purchaseDate']),
            'current_period_end' => $target['period_end'],
            'grace_ends_at' => $target['grace_ends_at'],
            'cancelled_at' => match ($target['status']) {
                SubscriptionStatus::Active => null,
                SubscriptionStatus::Cancelled => ($wasCancelled ? $row->cancelled_at : null) ?? now(),
                default => $moved ? null : $row->cancelled_at,
            },
        ]);
        $row->save();
        $row->setRelation('plan', $plan);
        $row->setRelation('user', $user);

        // Sandbox purchases are free: a plan for the tester, not a sale.
        if ($tx['environment'] === 'Production') {
            if (($created || $moved) && $row->isEntitled()) {
                ProductEvents::subscriptionStarted($user, $plan->key, $product['period'], (int) $plan->priceFor($product['period']), Subscription::PROVIDER_APPLE);
            }
            if ($wasEntitled && $row->cancelled_at !== null && ! $wasCancelled) {
                ProductEvents::subscriptionCanceled($user, $plan->key);
            }
        }
        ProductEvents::planChanged($user, $planBefore);
        if ($previousOwner !== null) {
            ProductEvents::planChanged($previousOwner, $previousPlan);
        }

        return $row;
    }
}
