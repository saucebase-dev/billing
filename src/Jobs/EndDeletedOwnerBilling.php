<?php

namespace Modules\Billing\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Billing\Actions\CancelSubscription;
use Modules\Billing\Enums\CheckoutExpiry;
use Modules\Billing\Enums\CheckoutSessionStatus;
use Modules\Billing\Models\Customer;
use Modules\Billing\Services\PaymentGatewayManager;
use Throwable;

/**
 * Stop charging a customer whose owner is gone: cancel its subscriptions and
 * close its open checkouts. Queued when the owner is deleted, and again when a
 * checkout it left open completes. Reads what is left to do when it runs, so
 * running it twice, or retrying it, only does what has not been done yet.
 */
class EndDeletedOwnerBilling implements ShouldQueue
{
    use Queueable;

    /** Over an hour and a half in all, to outlast a provider outage; then it is a failed job. */
    public int $tries = 10;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(public int $customerId) {}

    public function handle(PaymentGatewayManager $manager, CancelSubscription $cancelSubscription): void
    {
        $customer = Customer::find($this->customerId);

        // Asked again here: a soft-deleted owner may be back by now.
        if (! $customer?->ownerIsGone()) {
            return;
        }

        $failure = null;

        // First, so a provider slow to close a page cannot keep the renewals going.
        foreach ($customer->subscriptions()->current()->whereNull('cancelled_at')->get() as $subscription) {
            try {
                $cancelSubscription->handle($subscription);
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        // One marked abandoned or expired here may still be payable: only a trial's page is
        // closed at the provider. A page lasts a day from the hand-off, which touched the row.
        // ponytail: a day is Stripe's default; a gateway whose pages last longer needs its own.
        $sessions = $customer->checkoutSessions()
            ->whereNotNull('provider_session_id')
            ->where(fn (Builder $query) => $query
                ->where('status', CheckoutSessionStatus::Pending)
                ->orWhere(fn (Builder $query) => $query
                    ->whereIn('status', [CheckoutSessionStatus::Abandoned, CheckoutSessionStatus::Expired])
                    ->where('updated_at', '>=', now()->subDay())))
            ->get();

        foreach ($sessions as $session) {
            try {
                $expiry = $manager->driver($session->provider ?? $manager->getDefaultDriver())->expireCheckoutSession($session->provider_session_id);

                // One already paid stays open here: its webhook records it, then queues this again.
                if ($expiry === CheckoutExpiry::Expired) {
                    $customer->checkoutSessions()
                        ->whereKey($session->id)
                        ->where('status', CheckoutSessionStatus::Pending)
                        ->update(['status' => CheckoutSessionStatus::Expired]);
                }
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        // One failure does not stop the rest, but the job is not done until all of it is.
        if ($failure) {
            throw $failure;
        }
    }
}
