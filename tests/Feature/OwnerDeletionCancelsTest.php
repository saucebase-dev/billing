<?php

namespace Modules\Billing\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Billing\Contracts\PaymentGatewayInterface;
use Modules\Billing\Data\Webhook\SubscriptionStateData;
use Modules\Billing\Enums\CheckoutExpiry;
use Modules\Billing\Enums\CheckoutSessionStatus;
use Modules\Billing\Enums\SubscriptionStatus;
use Modules\Billing\Enums\WebhookEventType;
use Modules\Billing\Exceptions\GatewayOperationFailedException;
use Modules\Billing\Jobs\EndDeletedOwnerBilling;
use Modules\Billing\Models\CheckoutSession;
use Modules\Billing\Models\Customer;
use Modules\Billing\Models\Payment;
use Modules\Billing\Models\Subscription;
use Modules\Billing\Services\PaymentGatewayManager;
use Modules\Billing\Services\WebhookHandler;
use Modules\Billing\Tests\Support\StripeWebhook;
use Modules\Billing\Tests\Support\TestWorkspace;
use Modules\Billing\Tests\Support\Traits\BillsTheUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use Tests\TestCase;

/** Deleting a billing owner stops its charges: nobody is left to cancel them. */
#[AllowMockObjectsWithoutExpectations]
class OwnerDeletionCancelsTest extends TestCase
{
    use BillsTheUser;
    use RefreshDatabase;

    /** @var PaymentGatewayInterface&MockObject */
    private PaymentGatewayInterface $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = $this->createMock(PaymentGatewayInterface::class);
        $this->gateway->method('retrieveSubscription')->willReturnCallback(fn (string $id) => new SubscriptionStateData($id, null, null));
        $manager = $this->createStub(PaymentGatewayManager::class);
        $manager->method('driver')->willReturn($this->gateway);
        app()->instance(PaymentGatewayManager::class, $manager);
    }

    private function subscribedUser(array $attributes = []): array
    {
        $user = $this->createUser();
        $customer = Customer::factory()->for($user, 'owner')->create();
        $subscription = Subscription::factory()->create([
            'customer_id' => $customer->id,
            'status' => SubscriptionStatus::Active,
            ...$attributes,
        ]);

        return [$user, $subscription];
    }

    public function test_deleting_the_owner_cancels_its_subscription(): void
    {
        [$user, $subscription] = $this->subscribedUser();
        $this->gateway->expects($this->once())->method('cancelSubscription');

        $user->delete();

        $this->assertNotNull($subscription->fresh()->cancelled_at);
    }

    /** Queued: a provider outage retries the cancel instead of failing the delete. */
    public function test_the_cancel_is_queued(): void
    {
        Queue::fake();
        [$user, $subscription] = $this->subscribedUser();

        $user->delete();

        Queue::assertPushed(EndDeletedOwnerBilling::class);
        $this->assertModelMissing($user);
        $this->assertNull($subscription->fresh()->cancelled_at);
    }

    /** A slow provider can end the worker while it closes a checkout; the renewal is stopped by then. */
    public function test_the_subscription_is_cancelled_before_a_checkout_is_closed(): void
    {
        [$user, $subscription] = $this->subscribedUser();
        $this->openCheckout($subscription->customer);
        $this->gateway->expects($this->once())->method('expireCheckoutSession')
            ->willReturnCallback(function () use ($subscription) {
                $this->assertNotNull($subscription->fresh()->cancelled_at);

                return CheckoutExpiry::Expired;
            });

        $user->delete();
    }

    public function test_a_subscription_already_cancelled_is_left_alone(): void
    {
        [$user] = $this->subscribedUser(['cancelled_at' => now()]);
        $this->gateway->expects($this->never())->method('cancelSubscription');

        $user->delete();
    }

    public function test_an_ended_subscription_is_left_alone(): void
    {
        [$user] = $this->subscribedUser(['status' => SubscriptionStatus::Cancelled]);
        $this->gateway->expects($this->never())->method('cancelSubscription');

        $user->delete();
    }

    public function test_an_owner_without_billing_deletes_as_before(): void
    {
        $user = $this->createUser();
        $this->gateway->expects($this->never())->method('cancelSubscription');

        $user->delete();

        $this->assertModelMissing($user);
    }

    /** @return array{TestWorkspace, Customer} */
    private function workspace(): array
    {
        $workspace = TestWorkspace::create(['name' => 'Acme', 'billing_email' => 'billing@acme.test', 'members' => []]);

        return [$workspace, $workspace->billingCustomer()->create(['provider' => 'stripe', 'provider_customer_id' => 'cus_ws'])];
    }

    private function openCheckout(Customer $customer, string $sessionId = 'cs_late'): CheckoutSession
    {
        return CheckoutSession::factory()->create(['customer_id' => $customer->id, 'provider_session_id' => $sessionId]);
    }

    /** The provider reporting `cs_late` paid, as a recurring checkout that made `sub_late`. */
    private function deliverPaidCheckout(string $eventId = 'evt_late'): void
    {
        $this->gateway->method('verifyAndParseWebhook')->willReturn(StripeWebhook::make(
            type: WebhookEventType::CheckoutCompleted,
            provider: 'stripe',
            providerEventId: $eventId,
            payload: ['id' => 'cs_late', 'subscription' => 'sub_late', 'invoice' => 'in_late', 'currency' => 'eur', 'amount_total' => 2900],
        ));

        app(WebhookHandler::class)->handle('stripe', new Request);
    }

    private function providerDown(): GatewayOperationFailedException
    {
        return new GatewayOperationFailedException('stripe', 'cancel a subscription');
    }

    public function test_deleting_the_owner_expires_only_its_own_open_checkouts(): void
    {
        [$user, $subscription] = $this->subscribedUser();
        $open = $this->openCheckout($subscription->customer);
        $done = CheckoutSession::factory()->completed()->create(['customer_id' => $subscription->customer_id]);
        $others = CheckoutSession::factory()->create();
        $this->gateway->expects($this->once())->method('expireCheckoutSession')->with('cs_late')->willReturn(CheckoutExpiry::Expired);

        $user->delete();

        $this->assertSame(CheckoutSessionStatus::Expired, $open->fresh()->status);
        $this->assertSame(CheckoutSessionStatus::Completed, $done->fresh()->status);
        $this->assertSame(CheckoutSessionStatus::Pending, $others->fresh()->status);
    }

    /** Abandoned here is a local label: the provider's page takes a card until it expires, a day after the hand-off. */
    public function test_a_checkout_abandoned_here_but_still_payable_is_expired_too(): void
    {
        [$user, $subscription] = $this->subscribedUser();
        $abandoned = CheckoutSession::factory()->abandoned()->create(['customer_id' => $subscription->customer_id, 'provider_session_id' => 'cs_abandoned']);
        CheckoutSession::factory()->abandoned()->create(['customer_id' => $subscription->customer_id, 'updated_at' => now()->subDays(2)]);
        $this->gateway->expects($this->once())->method('expireCheckoutSession')->with('cs_abandoned')->willReturn(CheckoutExpiry::Expired);

        $user->delete();

        $this->assertSame(CheckoutSessionStatus::Abandoned, $abandoned->fresh()->status);
    }

    /** Paid just before the delete: its webhook still has to record it, and cancel what it bought. */
    public function test_a_checkout_paid_before_the_delete_is_recorded_and_its_subscription_cancelled(): void
    {
        $user = $this->createUser();
        $session = $this->openCheckout(Customer::factory()->for($user, 'owner')->create());
        $this->gateway->method('expireCheckoutSession')->willReturn(CheckoutExpiry::Completed);
        $this->gateway->expects($this->once())->method('cancelSubscription')
            ->with($this->callback(fn (Subscription $subscription) => $subscription->provider_subscription_id === 'sub_late'));

        $user->delete();
        $this->assertSame(CheckoutSessionStatus::Pending, $session->fresh()->status);

        $this->deliverPaidCheckout();

        $this->assertSame(CheckoutSessionStatus::Completed, $session->fresh()->status);
        $this->assertNotNull(Subscription::sole()->cancelled_at);

        // The same delivery again, then another event about the same checkout.
        $this->deliverPaidCheckout();
        DB::table('webhook_events')->update(['processed_at' => null]);
        $this->deliverPaidCheckout();

        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertDatabaseCount('payments', 1);
    }

    /** The checkout is recorded by the first delivery, so the redelivery must still reach the cancel. */
    public function test_a_late_cancel_that_fails_is_done_by_the_redelivery(): void
    {
        $user = $this->createUser();
        $this->openCheckout(Customer::factory()->for($user, 'owner')->create());
        $this->gateway->method('expireCheckoutSession')->willReturn(CheckoutExpiry::Completed);
        $user->delete();

        $down = true;
        $this->gateway->expects($this->exactly(2))->method('cancelSubscription')->willReturnCallback(function () use (&$down) {
            return $down ? throw $this->providerDown() : null;
        });

        try {
            $this->deliverPaidCheckout();
            $this->fail('A failed cancel must not be acknowledged on the sync queue.');
        } catch (GatewayOperationFailedException) {
            $this->assertNull(Subscription::sole()->cancelled_at);
        }

        $down = false;
        $this->deliverPaidCheckout();

        $this->assertNotNull(Subscription::sole()->cancelled_at);
        $this->assertSame(1, Payment::count());
    }

    public function test_a_late_checkout_of_a_soft_deleted_owner_is_cancelled(): void
    {
        [$workspace, $customer] = $this->workspace();
        $workspace->delete();
        $this->openCheckout($customer);
        $this->gateway->expects($this->once())->method('cancelSubscription');

        $this->deliverPaidCheckout();
    }

    public function test_a_checkout_of_a_restored_owner_is_left_alone(): void
    {
        [$workspace, $customer] = $this->workspace();
        $workspace->delete();
        $workspace->restore();
        $this->openCheckout($customer);
        $this->gateway->expects($this->never())->method('cancelSubscription');

        $this->deliverPaidCheckout();
    }

    /** A webhook has no current tenant or user, so a scope can hide an owner that is there. */
    public function test_an_owner_hidden_by_a_global_scope_is_not_gone(): void
    {
        [, $customer] = $this->workspace();
        $this->openCheckout($customer);
        $this->gateway->expects($this->never())->method('cancelSubscription');
        $scopes = TestWorkspace::getAllGlobalScopes();

        try {
            TestWorkspace::addGlobalScope('hidden', fn ($query) => $query->whereRaw('1 = 0'));
            $this->assertNull($customer->fresh()->owner);

            $this->deliverPaidCheckout();
        } finally {
            TestWorkspace::setAllGlobalScopes($scopes);
        }
    }

    /** On the sync queue the failure still surfaces, but only once the account is let go. */
    public function test_a_failed_cancel_still_detaches_the_customer(): void
    {
        [$user, $subscription] = $this->subscribedUser();
        $this->gateway->method('cancelSubscription')->willThrowException($this->providerDown());

        try {
            $user->delete();
        } catch (GatewayOperationFailedException) {
        }

        $this->assertModelMissing($user);
        $this->assertDatabaseHas('customers', ['id' => $subscription->customer_id, 'owner_type' => null, 'owner_id' => null]);
    }

    public function test_a_failed_cancel_is_retried_by_the_worker(): void
    {
        config(['queue.default' => 'database']);
        [$user, $subscription] = $this->subscribedUser();
        $down = true;
        $this->gateway->method('cancelSubscription')->willReturnCallback(function () use (&$down) {
            return $down ? throw $this->providerDown() : null;
        });

        $user->delete();
        $this->artisan('queue:work', ['--once' => true]);

        $this->assertNull($subscription->fresh()->cancelled_at);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('failed_jobs', 0);

        $down = false;
        $this->travel(1)->hours();
        $this->artisan('queue:work', ['--once' => true]);

        $this->assertNotNull($subscription->fresh()->cancelled_at);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_checkout_that_cannot_be_expired_does_not_stop_the_cancel(): void
    {
        [$user, $subscription] = $this->subscribedUser();
        $session = $this->openCheckout($subscription->customer);
        $this->gateway->method('expireCheckoutSession')->willThrowException($this->providerDown());
        $this->gateway->expects($this->once())->method('cancelSubscription');

        try {
            $user->delete();
            $this->fail('The unexpired checkout must fail the job, so it is retried.');
        } catch (GatewayOperationFailedException) {
        }

        $this->assertNotNull($subscription->fresh()->cancelled_at);
        $this->assertSame(CheckoutSessionStatus::Pending, $session->fresh()->status);
    }
}
