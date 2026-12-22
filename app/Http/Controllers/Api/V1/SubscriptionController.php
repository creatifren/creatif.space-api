<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\PlanChangePreview;
use App\Enums\InvoiceStatus;
use App\Enums\PlanKey;
use App\Enums\SubscriptionStatus;
use App\Exceptions\AppStoreRefused;
use App\Exceptions\GooglePlayRefused;
use App\Exceptions\SubscriptionNotActive;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceResource;
use App\Http\Resources\PlanResource;
use App\Http\Resources\SubscriptionResource;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CreemService;
use App\Support\Credits;
use App\Support\Founding;
use App\Support\PlanQuota;
use App\Support\ProductEvents;
use App\Support\Workspace;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Settings → Subscription. Checkout is Creem's hosted page; nothing here
 * ever marks an invoice paid or a plan active — only the webhook does that.
 * Creem renews by itself, so there is no "pay the next bill" path either.
 */
class SubscriptionController extends Controller
{
    /**
     * The current plan, its period, and the last bill.
     */
    public function show(Request $request): JsonResponse
    {
        Workspace::ownerOnly($request->user());
        $user = $request->user();
        $subscription = $user->activeSubscription();
        // Never the placeholder an abandoned checkout leaves (Expired, never
        // paid): that is Free, not an "expired" plan (QA, staging).
        if ($subscription?->status === SubscriptionStatus::Expired) {
            $subscription = null;
        }

        return response()->json([
            'data' => [
                'plan' => [
                    'key' => $user->plan()->key,
                    'name' => $user->plan()->name,
                    // The flags the server gates on, so a screen locks the
                    // same features the API refuses (RF-049: custom_fonts).
                    'features' => (object) ($user->plan()->features ?? []),
                    // creem | google | apple | null (Free): where the plan is managed.
                    'provider' => $subscription?->provider,
                ],
                'subscription' => $subscription === null
                    ? null
                    : (new SubscriptionResource($subscription->load(['plan', 'invoices'])))->toArray($request),
                'quota' => PlanQuota::meta($user),
                // Legacy: the old count-based allowance, no longer charged.
                'allowance' => [
                    'limit' => PlanQuota::socialPostsLimit($user),
                    'used' => Credits::allowanceUsed($user),
                ],
                'monthly_balance' => Credits::monthlyBalance($user),
                'monthly_resets_at' => Credits::cycleEnds($user)->toIso8601String(),
                'monthly_amount' => Credits::monthlyAmount($user),
                'topup_balance' => Credits::balance($user),
                'total' => Credits::total($user),
                'seats' => Workspace::seats($user),
                'seats_used' => Workspace::seatsUsed($user),
                'founding' => [
                    'active' => Founding::active(),
                    'percent' => Founding::percent(),
                    'applies_to' => 'yearly',
                ],
            ],
        ]);
    }

    /**
     * Start Pro or Max. Creates the subscription (not yet entitled), its
     * first invoice, and the Creem checkout the browser is sent to.
     *
     * Already paying? Then this is a change of plan or period: Creem
     * prorates and charges the difference now, and the plan on our side
     * moves when its webhook arrives.
     */
    public function checkout(Request $request, CreemService $creem): JsonResponse
    {
        Workspace::ownerOnly($request->user());
        $validated = $request->validate([
            'plan' => ['required', 'string', Rule::in(PlanKey::sold())],
            'period' => ['required', 'string', 'in:monthly,yearly'],
        ]);

        $user = $request->user();
        $plan = Plan::query()
            ->where('key', $validated['plan'])
            ->where('is_active', true)
            ->firstOrFail();

        self::refuseStorePlan($user->subscriptions()
            ->whereIn('provider', [Subscription::PROVIDER_GOOGLE, Subscription::PROVIDER_APPLE])->entitled()->latest('id')->first());

        $current = $user->activeSubscription();

        if ($current !== null) {
            self::refuseUnchangeable($current, $plan, $validated['period']);

            self::changePlan($creem, $current, (string) $plan->creemProduct($validated['period']));
            ProductEvents::checkoutStarted($user, 'subscription', $plan->key, $validated['period'], (int) $plan->priceFor($validated['period']));

            return response()->json(['data' => [
                'checkout_url' => null,
                'changing_to' => ['plan' => $plan->key, 'period' => $validated['period']],
            ]], 202);
        }

        // Every plan is charged at checkout: the plan's own product, never a
        // trial. The Founding code goes on any yearly plan (dropped if Creem
        // refuses it).
        $product = $plan->creemProduct($validated['period']);

        $invoice = DB::transaction(function () use ($user, $plan, $validated, $creem, $product) {
            // A double click, a second tab or the pricing-page pick racing the
            // button must not open a second paid subscription (P1 18 Nov,
            // checkout dobel). The account lock is held until the hosted
            // checkout exists, so a second request waits and then finds it.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            // Any unpaid choice still open — with or without its hosted page
            // (a page whose Creem call failed earlier is finished here).
            $open = Invoice::query()
                ->whereIn('subscription_id', $user->subscriptions()->where('status', SubscriptionStatus::Expired)->select('id'))
                ->where('status', InvoiceStatus::Pending)
                ->where('due_at', '>', now())
                ->latest('id')
                ->with('subscription.plan')
                ->first();

            if ($open !== null
                && $open->subscription->plan_id === $plan->id
                && $open->subscription->billing_period->value === $validated['period']) {
                $invoice = $open;
            } else {
                // Another choice replaces the earlier unpaid one rather than
                // standing beside it, so only one checkout can ever activate.
                if ($open !== null) {
                    $open->forceFill(['status' => InvoiceStatus::Expired])->save();
                }

                $subscription = $user->subscriptions()->create([
                    'plan_id' => $plan->id,
                    'billing_period' => $validated['period'],
                    'seats' => 1,
                    // Not entitled until the webhook says the money arrived.
                    'status' => SubscriptionStatus::Expired,
                ]);

                $invoice = $subscription->invoices()->create([
                    'number' => Invoice::nextNumber(),
                    'amount' => $plan->priceFor($validated['period']),
                    'currency' => 'USD',
                    'status' => InvoiceStatus::Pending,
                    'due_at' => now()->addHours(Invoice::DUE_HOURS),
                ]);
            }

            // Reused bill: the same hosted page, never a second checkout for it.
            // Created under the lock: a Creem failure rolls the new rows back.
            if ($invoice->creem_checkout_url === null) {
                $checkout = $creem->subscriptionCheckout(
                    $invoice->load('subscription.plan'),
                    $user,
                    $product,
                    Founding::codeFor($validated['period']),
                );
                $invoice->forceFill([
                    'creem_checkout_id' => $checkout['id'],
                    'creem_checkout_url' => $checkout['checkout_url'],
                ])->save();
            }

            return $invoice;
        });

        ProductEvents::checkoutStarted($user, 'subscription', $plan->key, $validated['period'], (int) $invoice->amount);

        return response()->json([
            'data' => [
                'checkout_url' => $invoice->creem_checkout_url,
                'amount' => $invoice->amount,
                'invoice' => (new InvoiceResource($invoice))->toArray($request),
            ],
        ], 201);
    }

    /**
     * What a change of plan or period would charge, BEFORE anything is
     * charged (bug b202611140813: Switch to Max charged the card on the
     * click). Read-only: nothing is sent to Creem. The screen shows this in
     * a confirm sheet and calls checkout only on Confirm.
     *
     * The amount is worked out here from the subscription's own period and
     * prices — time-based proration of what is left of the period, the way
     * Creem's proration-charge-immediately prorates — so the screen never
     * guesses it. Creem charges its own figure; `estimated` says so.
     */
    public function changePreview(Request $request): JsonResponse
    {
        Workspace::ownerOnly($request->user());
        $validated = $request->validate([
            'plan' => ['required', 'string', Rule::in(PlanKey::sold())],
            'period' => ['required', 'string', 'in:monthly,yearly'],
        ]);

        $user = $request->user();
        $plan = Plan::query()
            ->where('key', $validated['plan'])
            ->where('is_active', true)
            ->firstOrFail();

        self::refuseStorePlan($user->subscriptions()
            ->whereIn('provider', [Subscription::PROVIDER_GOOGLE, Subscription::PROVIDER_APPLE])->entitled()->latest('id')->first());

        $current = $user->activeSubscription();
        if ($current === null || $current->status === SubscriptionStatus::Expired) {
            throw ValidationException::withMessages([
                'plan' => 'There’s no paid plan to change — checkout shows the price before you pay.',
            ]);
        }
        self::refuseUnchangeable($current, $plan, $validated['period']);

        return response()->json(['data' => PlanChangePreview::for($current->load(['plan', 'invoices']), $plan, $validated['period'], now()->toImmutable())]);
    }

    /** One plan at a time: one bought in an app is changed and cancelled in that app store. */
    private static function refuseStorePlan(?Subscription $current): void
    {
        if ($current?->isApple()) {
            throw AppStoreRefused::activeSubscription();
        }
        if ($current?->isGoogle()) {
            throw GooglePlayRefused::activePlaySubscription();
        }
    }

    /** The cases where a running plan cannot be changed online (checkout and its preview alike). */
    private static function refuseUnchangeable(Subscription $current, Plan $plan, string $period): void
    {
        // A trial started before trials were removed (13 Nov 2026): Creem
        // would charge a proration now and end it early, so it runs out
        // (or is cancelled) first.
        if ($current->isTrialing()) {
            throw ValidationException::withMessages([
                'plan' => 'You’re on a '.$current->plan->name.' trial — the plan can be changed once it ends.',
            ]);
        }

        if ($current->plan->key === $plan->key && $current->billing_period->value === $period) {
            throw ValidationException::withMessages([
                'plan' => 'You’re already on '.$plan->name.'.',
            ]);
        }

        if ($current->creem_subscription_id === null) {
            throw ValidationException::withMessages([
                'plan' => 'This plan can’t be changed online yet — it ends on its own; choose again after.',
            ]);
        }
    }

    /**
     * Upgrade a running Creem subscription. One set to end (cancelled at
     * period end) is refused by Creem with 400 subscription_not_active, so
     * it is resumed first and the change tried again; if Creem still says
     * no, a resume we made is undone and the owner gets a clear 409
     * (code subscription_not_active), never a 500.
     */
    private static function changePlan(CreemService $creem, Subscription $current, string $product): void
    {
        $resumed = false;
        try {
            if ($current->cancelled_at !== null) {
                $creem->resume($current);
                $resumed = true;
            }
            $creem->upgrade($current, $product);
        } catch (RequestException $e) {
            if ($resumed) {
                self::refuseChange($creem, $current, true, $e);
            }
            if (! CreemService::isNotActive($e)) {
                throw $e;
            }
            try {
                $creem->resume($current);
                $resumed = true;
                $creem->upgrade($current, $product);
            } catch (RequestException $again) {
                self::refuseChange($creem, $current, $resumed, $again);
            }
        }

        if ($resumed) {
            // No longer ending: the renewal is back on, as the change needs.
            $current->forceFill(['cancelled_at' => null])->save();
        }
    }

    private static function refuseChange(CreemService $creem, Subscription $current, bool $resumed, RequestException $e): never
    {
        if ($resumed) {
            try {
                $creem->cancel($current);
            } catch (Throwable $undo) {
                Log::error('creem.change_plan.recancel_failed', ['subscription' => $current->id, 'error' => $undo->getMessage()]);
            }
        }
        Log::warning('creem.change_plan.refused', ['subscription' => $current->id, 'status' => $e->response->status(), 'body' => mb_substr((string) $e->response->body(), 0, 500)]);

        throw SubscriptionNotActive::forPlan(
            (string) $current->plan->name,
            $current->current_period_end?->toIso8601String(),
            $current->current_period_end?->format('j M Y'),
        );
    }

    /**
     * Seats belong to Team, which is not sold yet.
     */
    public function seats(Request $request): JsonResponse
    {
        Workspace::ownerOnly($request->user());

        throw ValidationException::withMessages([
            'seats' => 'Seats are part of the Team plan.',
        ]);
    }

    /**
     * Cancel — but the plan runs to the end of the period already paid for.
     * "Cancel any time" is a promise about the next bill, not this one.
     * Creem stops the renewal; its webhook records the cancellation.
     */
    public function cancel(Request $request, CreemService $creem): JsonResponse
    {
        Workspace::ownerOnly($request->user());
        $subscription = $request->user()->activeSubscription();

        if ($subscription === null) {
            throw ValidationException::withMessages([
                'plan' => 'There’s no paid plan to cancel.',
            ]);
        }
        self::refuseStorePlan($subscription);

        if ($subscription->creem_subscription_id !== null) {
            $creem->cancel($subscription);
        }

        // Recorded now as well, so the screen says so before the webhook
        // lands; the webhook writing the same thing again changes nothing.
        if ($subscription->cancelled_at === null) {
            ProductEvents::subscriptionCanceled($request->user(), $subscription->plan->key);
        }
        $planBefore = ProductEvents::planOf($request->user());
        $subscription->forceFill(['cancelled_at' => $subscription->cancelled_at ?? now()])->save();
        // A period already over ends the plan at once once cancelled.
        ProductEvents::planChanged($request->user()->fresh(), $planBefore);

        return response()->json([
            'data' => (new SubscriptionResource($subscription->load('plan')))->toArray($request),
        ]);
    }

    /**
     * Creem's customer portal: card, receipts, cancelling.
     */
    public function portal(Request $request, CreemService $creem): JsonResponse
    {
        Workspace::ownerOnly($request->user());
        $subscription = $request->user()->activeSubscription();

        self::refuseStorePlan($subscription);

        if ($subscription === null || $subscription->creem_customer_id === null) {
            throw ValidationException::withMessages([
                'plan' => 'There’s no paid plan to manage.',
            ]);
        }

        return response()->json(['data' => ['url' => $creem->portalLink($subscription)]]);
    }

    /**
     * Billing history — Settings → Subscription.
     */
    public function invoices(Request $request): AnonymousResourceCollection
    {
        Workspace::ownerOnly($request->user());
        $invoices = Invoice::query()
            ->whereIn('subscription_id', $request->user()->subscriptions()->select('id'))
            ->with('subscription.plan')
            ->latest('id')
            ->limit(50)
            ->get();

        return InvoiceResource::collection($invoices);
    }

    /**
     * The public pricing table. /pricing renders exactly these rows — no
     * number on that page is written in the frontend.
     */
    public function plans(): AnonymousResourceCollection
    {
        return PlanResource::collection(
            Plan::query()->where('is_active', true)->orderBy('sort_order')->get(),
        );
    }
}
