<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\WalletTransactionType;
use App\Exceptions\AppStoreRefused;
use App\Exceptions\InvalidAppStoreData;
use App\Http\Controllers\Controller;
use App\Models\CreditPurchase;
use App\Models\User;
use App\Support\AppStoreBilling;
use App\Support\Credits;
use App\Support\ProductEvents;
use App\Support\Wallet;
use App\Support\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The iPhone app hands over a StoreKit 2 transaction (its signed form).
 * Apple's signature, not the app, says what was bought, and the transaction
 * must name this account (AppStoreBilling::accountToken).
 *
 * The app finishes a transaction only after a 200 from here, and StoreKit
 * keeps offering an unfinished one, so nothing paid for gets lost.
 *
 * Unlike Google, Apple has taken the money by now and never hands it back
 * for an unfinished purchase. So a plan bought here counts even when a web
 * plan runs (the app does not offer that; support settles the rare race).
 */
class AppStoreBillingController extends Controller
{
    public function verify(Request $request, AppStoreBilling $billing): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        Workspace::ownerOnly($user);
        $row = $billing->fromDevice($user, $this->transaction($request, $billing));

        return response()->json([
            'plan' => $row->plan->key,
            'period' => $row->billing_period->value,
            'status' => $row->status->value,
            'current_period_end' => $row->current_period_end?->toIso8601String(),
            'provider' => $row->provider,
        ]);
    }

    /** A Credits top-up (consumable): the Credits land once per transaction. */
    public function credits(Request $request, AppStoreBilling $billing): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        Workspace::ownerOnly($user);
        $tx = $this->transaction($request, $billing);
        $pack = config('services.app_store.credits', [])[$tx['productId']] ?? throw AppStoreRefused::unknownProduct();
        if (! AppStoreBilling::belongsTo($tx, $user)) {
            throw AppStoreRefused::accountMismatch();
        }

        $added = DB::transaction(function () use ($user, $tx, $pack) {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $handle = self::handle($tx['transactionId']);
            if (CreditPurchase::query()->where('creem_checkout_id', $handle)->lockForUpdate()->exists()) {
                return 0;
            }
            if (isset($tx['revocationDate'])) {
                throw AppStoreRefused::invalidTransaction();
            }
            $quantity = max(1, (int) ($tx['quantity'] ?? 1));
            $total = $pack['credits'] * $quantity;
            $purchase = CreditPurchase::query()->create([
                'user_id' => $user->id,
                'credits' => $total,
                'units' => $quantity,
                'amount' => $pack['cents'] * $quantity,
                'currency' => 'USD',
                'status' => 'paid',
                'creem_checkout_id' => $handle,
                'payment_method' => 'app_store',
                'paid_at' => now(),
                'raw_notification' => ['product_id' => $tx['productId'], 'transaction_id' => $tx['transactionId'],
                    'environment' => $tx['environment'], 'quantity' => $quantity],
            ]);
            Wallet::credit($user, WalletTransactionType::CreditsTopUp, $total,
                'credit_purchase', $purchase->id, 'App Store '.$tx['transactionId'], Wallet::CREDITS);
            if ($tx['environment'] === 'Production') {
                ProductEvents::creditsPurchased($user, $pack['cents'] * $quantity, $total);
            }

            return $total;
        });

        return response()->json([
            'credits_added' => $added,
            'already_added' => $added === 0,
            'balance' => Credits::total($user),
        ]);
    }

    /** The receipt's idempotency handle (credit_purchases.creem_checkout_id, 64). */
    public static function handle(string $transactionId): string
    {
        return 'as_'.substr($transactionId, 0, 61);
    }

    /** @return array<string, mixed> */
    private function transaction(Request $request, AppStoreBilling $billing): array
    {
        $validated = $request->validate(['signed_transaction' => ['required', 'string', 'max:20000']]);

        try {
            return $billing->transaction($validated['signed_transaction']);
        } catch (InvalidAppStoreData $e) {
            Log::warning('app_store.transaction_refused', ['why' => $e->getMessage()]);

            throw AppStoreRefused::invalidTransaction();
        }
    }
}
