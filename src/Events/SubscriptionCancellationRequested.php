<?php

namespace Modules\Billing\Events;

/** The customer cancelled: access lasts until the period ends, when `SubscriptionCancelled` fires. */
class SubscriptionCancellationRequested extends SubscriptionEvent {}
