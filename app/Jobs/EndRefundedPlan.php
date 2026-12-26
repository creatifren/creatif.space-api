<?php

namespace App\Jobs;

use App\Models\Subscription;
use App\Notifications\BillingNeedsReview;
use App\Services\CreemService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * A plan whose payment was refunded in full has ended here; this stops it at
 * Creem too, so the card is not charged again. When Creem keeps refusing,
 * staff cancel it by hand.
 */
class EndRefundedPlan implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [60, 600, 3600];

    public function __construct(public Subscription $subscription, public string $eventId) {}

    public function handle(CreemService $creem): void
    {
        try {
            $creem->cancelNow($this->subscription);
        } catch (RequestException $e) {
            // Creem answers 4xx for one that is over already (staff cancelled it there): done.
            if (! $e->response->clientError() || ! $this->over($creem)) {
                throw $e;
            }
        }
    }

    /** Creem's own word that nothing is charged again; "scheduled_cancel" still runs, so it does not count. */
    private function over(CreemService $creem): bool
    {
        $id = (string) $this->subscription->creem_subscription_id;
        $remote = $creem->subscription($id);

        return ($remote['id'] ?? null) === $id
            && in_array(strtolower((string) ($remote['status'] ?? '')), ['canceled', 'cancelled', 'expired'], true);
    }

    public function failed(?Throwable $e): void
    {
        BillingNeedsReview::staff('refund.created', $this->eventId,
            "Subscription {$this->subscription->ulid} was refunded in full and ended here, but Creem did not confirm the cancellation. Check in Creem that it is cancelled, or the card is charged again.");
    }
}
