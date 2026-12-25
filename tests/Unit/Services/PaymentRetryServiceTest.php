<?php

namespace Tests\Unit\Services;

use App\Events\SubscriptionCanceled;
use App\Models\FailedPayment;
use App\Models\Subscription;
use App\Services\PaymentRetryService;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Mockery\MockInterface;
use RuntimeException;
use Stripe\Invoice as StripeInvoice;
use Stripe\Subscription as StripeSubscription;
use Tests\TestCase;

class PaymentRetryServiceTest extends TestCase
{
    use RefreshDatabase;

    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Event::fake([SubscriptionCanceled::class]);
        config(['services.stripe.secret' => 'test_key']);

        $this->subscription = Subscription::factory()->pastDue()->create([
            'provider_subscription_id' => 'sub_retry_1',
        ]);
    }

    private function failedPayment(int $retryCount = 0): FailedPayment
    {
        return FailedPayment::create([
            'subscription_id' => $this->subscription->id,
            'amount' => 25.00,
            'currency' => 'USD',
            'reason' => 'Card declined',
            'retry_count' => $retryCount,
            'next_retry_at' => now()->subHour(),
        ]);
    }

    private function mockDecliningStripe(): void
    {
        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldReceive('getSubscription')
                ->once()
                ->with('sub_retry_1')
                ->andThrow(new RuntimeException('Your card was declined.'));
            $mock->shouldNotReceive('retryInvoicePayment');
        });
    }

    public function test_successful_retry_resolves_the_failure_and_reactivates_the_subscription(): void
    {
        $failedPayment = $this->failedPayment(1);

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldReceive('getSubscription')
                ->once()
                ->with('sub_retry_1')
                ->andReturn(StripeSubscription::constructFrom([
                    'id' => 'sub_retry_1',
                    'latest_invoice' => 'in_latest_1',
                ]));
            $mock->shouldReceive('retryInvoicePayment')
                ->once()
                ->with('in_latest_1')
                ->andReturn(StripeInvoice::constructFrom(['id' => 'in_latest_1', 'status' => 'paid']));
        });

        $result = app(PaymentRetryService::class)->retry($failedPayment);

        $this->assertTrue($result);

        $failedPayment->refresh();
        $this->assertSame('retry_succeeded', $failedPayment->resolution);
        $this->assertTrue(now()->equalTo($failedPayment->resolved_at));
        $this->assertSame(1, $failedPayment->retry_count);
        $this->assertSame('active', $this->subscription->fresh()->status);

        Event::assertNotDispatched(SubscriptionCanceled::class);
    }

    public function test_declined_retry_schedules_the_next_attempt(): void
    {
        $failedPayment = $this->failedPayment(0);
        $this->mockDecliningStripe();

        $result = app(PaymentRetryService::class)->retry($failedPayment);

        $this->assertFalse($result);

        $failedPayment->refresh();
        $this->assertSame(1, $failedPayment->retry_count);
        $this->assertNull($failedPayment->resolved_at);
        $this->assertNull($failedPayment->resolution);
        $this->assertTrue(now()->addHours(48)->equalTo($failedPayment->next_retry_at));
        $this->assertSame('past_due', $this->subscription->fresh()->status);

        Event::assertNotDispatched(SubscriptionCanceled::class);
    }

    public function test_second_declined_retry_waits_for_the_longest_interval(): void
    {
        $failedPayment = $this->failedPayment(1);
        $this->mockDecliningStripe();

        $this->assertFalse(app(PaymentRetryService::class)->retry($failedPayment));

        $failedPayment->refresh();
        $this->assertSame(2, $failedPayment->retry_count);
        $this->assertTrue(now()->addHours(72)->equalTo($failedPayment->next_retry_at));
        $this->assertNull($failedPayment->resolved_at);
    }

    public function test_last_declined_retry_cancels_the_subscription(): void
    {
        $failedPayment = $this->failedPayment(FailedPayment::MAX_RETRIES - 1);
        $this->mockDecliningStripe();

        $result = app(PaymentRetryService::class)->retry($failedPayment);

        $this->assertFalse($result);

        $failedPayment->refresh();
        $this->assertSame(FailedPayment::MAX_RETRIES, $failedPayment->retry_count);
        $this->assertSame('subscription_canceled', $failedPayment->resolution);
        $this->assertTrue(now()->equalTo($failedPayment->resolved_at));

        $subscription = $this->subscription->fresh();
        $this->assertSame('canceled', $subscription->status);
        $this->assertSame('payment_failed_max_retries', $subscription->cancel_reason);
        $this->assertTrue(now()->equalTo($subscription->canceled_at));

        Event::assertDispatchedTimes(SubscriptionCanceled::class, 1);
        Event::assertDispatched(
            SubscriptionCanceled::class,
            fn (SubscriptionCanceled $event) => $event->subscription->is($this->subscription)
        );
    }

    public function test_exhausted_failure_cancels_the_subscription_without_contacting_stripe(): void
    {
        $failedPayment = $this->failedPayment(FailedPayment::MAX_RETRIES);

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('getSubscription');
            $mock->shouldNotReceive('retryInvoicePayment');
        });

        $result = app(PaymentRetryService::class)->retry($failedPayment);

        $this->assertFalse($result);
        $this->assertSame('subscription_canceled', $failedPayment->fresh()->resolution);
        $this->assertSame('canceled', $this->subscription->fresh()->status);
        $this->assertSame('payment_failed_max_retries', $this->subscription->fresh()->cancel_reason);

        Event::assertDispatchedTimes(SubscriptionCanceled::class, 1);
    }

    public function test_retrying_after_the_last_attempt_does_not_cancel_the_subscription_again(): void
    {
        $failedPayment = $this->failedPayment(FailedPayment::MAX_RETRIES - 1);
        $this->mockDecliningStripe();
        $service = app(PaymentRetryService::class);

        $service->retry($failedPayment);
        $canceledAt = $this->subscription->fresh()->canceled_at;

        $this->travel(1)->hours();

        $this->assertFalse($service->retry($failedPayment->fresh()));
        $this->assertFalse($service->retry($failedPayment->fresh()));

        Event::assertDispatchedTimes(SubscriptionCanceled::class, 1);
        $this->assertTrue($canceledAt->equalTo($this->subscription->fresh()->canceled_at));
        $this->assertSame(FailedPayment::MAX_RETRIES, $failedPayment->fresh()->retry_count);
    }

    public function test_failure_resolved_by_a_successful_retry_is_not_charged_again(): void
    {
        $failedPayment = $this->failedPayment();
        $failedPayment->update(['resolved_at' => now(), 'resolution' => 'retry_succeeded']);
        $this->subscription->update(['status' => 'active']);

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('getSubscription');
            $mock->shouldNotReceive('retryInvoicePayment');
        });

        $this->assertFalse(app(PaymentRetryService::class)->retry($failedPayment));

        $this->assertSame('retry_succeeded', $failedPayment->fresh()->resolution);
        $this->assertSame('active', $this->subscription->fresh()->status);
        Event::assertNotDispatched(SubscriptionCanceled::class);
    }
}
