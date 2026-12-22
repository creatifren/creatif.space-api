<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\WalletTransactionType;
use App\Exceptions\InvalidAppStoreData;
use App\Http\Controllers\Controller;
use App\Models\CreditPurchase;
use App\Models\User;
use App\Notifications\BillingNeedsReview;
use App\Support\AppStoreBilling;
use App\Support\AppStoreSignedData;
use App\Support\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * POST /webhooks/app-store — App Store Server Notifications, version 2, for
 * production and sandbox alike. The signature inside the payload is the
 * authentication. Anything but a 2xx makes Apple send it again later, so
 * only an unproven payload (401) and our own failure (500) answer that way.
 */
class AppStoreWebhookController extends Controller
{
    private const SEEN_KEY = 'app-store:notification:';

    public function __invoke(Request $request, AppStoreSignedData $signed, AppStoreBilling $billing): JsonResponse
    {
        try {
            $event = $signed->verify((string) $request->input('signedPayload', ''));
            $data = is_array($event['data'] ?? null) ? $event['data'] : [];
            $tx = is_string($data['signedTransactionInfo'] ?? null) ? $billing->transaction($data['signedTransactionInfo']) : null;
            $renewal = is_string($data['signedRenewalInfo'] ?? null) ? $signed->verify($data['signedRenewalInfo']) : [];
        } catch (InvalidAppStoreData $e) {
            Log::warning('app_store.notification_unauthorized', ['why' => $e->getMessage()]);

            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $id = (string) ($event['notificationUUID'] ?? '');
        $type = (string) ($event['notificationType'] ?? '');
        $seen = self::SEEN_KEY.hash('sha256', $id);
        if ($id !== '' && Cache::has($seen)) {
            return $this->ok('duplicate');
        }

        $outcome = match (true) {
            $type === 'TEST' => 'test',
            $tx === null => 'ignored',
            is_int($data['status'] ?? null) => $billing->fromNotification($tx, $renewal, $data['status'], $event['signedDate']),
            $type === 'REFUND' => $this->refundCredits($tx, $id),
            default => 'ignored',
        };

        if ($id !== '') {
            Cache::put($seen, true, now()->addDays(7));
        }
        Log::info('app_store.notification', ['id' => $id, 'type' => $type, 'subtype' => $event['subtype'] ?? null, 'outcome' => $outcome]);

        return $this->ok($outcome);
    }

    /**
     * Apple refunded a Credits top-up: what is left of it goes. Credits
     * already spent stay spent, and staff hear about it, as with Creem.
     *
     * @param  array<string, mixed>  $tx
     */
    private function refundCredits(array $tx, string $eventId): string
    {
        return DB::transaction(function () use ($tx, $eventId) {
            $purchase = CreditPurchase::query()
                ->where('creem_checkout_id', AppStoreBillingController::handle($tx['transactionId']))->first();
            if ($purchase === null) {
                return 'unknown_transaction';
            }
            $user = User::query()->whereKey($purchase->user_id)->lockForUpdate()->firstOrFail();
            if ($purchase->refresh()->status === 'refunded') {
                return 'already_refunded';
            }
            $taken = min($purchase->credits, max(0, Wallet::balance($user, Wallet::CREDITS)));
            if ($taken > 0) {
                Wallet::debit($user, WalletTransactionType::CreditsRefund, $taken,
                    'credit_purchase', $purchase->id, 'App Store refund '.$tx['transactionId'], Wallet::CREDITS);
            }
            $purchase->update(['status' => 'refunded']);
            if ($taken < $purchase->credits) {
                BillingNeedsReview::staff('app_store.refund', $eventId,
                    'Refunded Credits purchase '.$purchase->ulid.': '.($purchase->credits - $taken).' Credits were already spent.');
            }

            return 'credits_refunded';
        });
    }

    private function ok(string $outcome): JsonResponse
    {
        return response()->json(['message' => 'ok', 'outcome' => $outcome]);
    }
}
