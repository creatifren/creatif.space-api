<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An App Store purchase we will not grant anything for, or an action the
 * App Store owns. `reason` is what the app reads: invalid_transaction,
 * unknown_product, account_mismatch, active_app_store_subscription.
 */
class AppStoreRefused extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function invalidTransaction(): self
    {
        return new self(422, 'invalid_transaction', 'That purchase isn’t valid on the App Store.');
    }

    public static function unknownProduct(): self
    {
        return new self(422, 'unknown_product', 'That product isn’t one of ours.');
    }

    public static function accountMismatch(): self
    {
        return new self(403, 'account_mismatch', 'That purchase belongs to another creatif.space account.');
    }

    public static function activeSubscription(): self
    {
        return new self(409, 'active_app_store_subscription', 'You already have a plan from the App Store. Manage it in your Apple subscriptions.');
    }

    /** Expected outcomes, not errors. */
    public function report(): void {}

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'reason' => $this->reason], $this->status);
    }
}
