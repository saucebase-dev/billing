<?php

namespace Modules\Billing\Events;

use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Billing\Models\CheckoutSession;

/** A buyer is being sent to the payment provider. Fires again when they come back to the same checkout. */
class CheckoutStarted
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public CheckoutSession $checkoutSession,
        public User $buyer,
    ) {}
}
