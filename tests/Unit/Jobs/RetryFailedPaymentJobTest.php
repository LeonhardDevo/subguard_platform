<?php

namespace Tests\Unit\Jobs;

use App\Events\SubscriptionCanceled;
use App\Jobs\RetryFailedPaymentJob;
use App\Models\FailedPayment;
use App\Models\Subscription;
use App\Services\PaymentRetryService;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Stripe\Invoice as StripeInvoice;
use Stripe\Subscription as StripeSubscription;
use Tests\TestCase;

class RetryFailedPaymentJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    private function failedPayment(array $attributes = []): FailedPayment
    {
        return FailedPayment::create($attributes + [
            'subscription_id' => Subscription::factory()->pastDue()->create([
                'provider_subscription_id' => 'sub_job_1',
            ])->id,
            'amount' => 15.00,
            'currency' => 'USD',
            'retry_count' => 1,
            'next_retry_at' => now()->subMinute(),
        ]);
    }

    private function retryServiceReturning(FailedPayment $failedPayment, bool $result): PaymentRetryService
    {
        $service = Mockery::mock(PaymentRetryService::class);
        $service->shouldReceive('retry')
            ->once()
            ->with(Mockery::on(fn (FailedPayment $argument) => $argument->is($failedPayment)))
            ->andReturn($result);

        return $service;
    }

    public function test_job_is_queued_on_the_payments_queue_with_retry_settings(): void
    {
        $job = new RetryFailedPaymentJob($this->failedPayment());

        $this->assertSame('payments', $job->queue);
        $this->assertSame(3, $job->tries);
        $this->assertSame(60, $job->backoff);
    }

    public function test_successful_retry_does_not_schedule_another_attempt(): void
    {
        Queue::fake();
        $failedPayment = $this->failedPayment();

        (new RetryFailedPaymentJob($failedPayment))->handle($this->retryServiceReturning($failedPayment, true));

        Queue::assertNothingPushed();
    }

    public function test_failed_retry_schedules_the_next_attempt_at_the_next_retry_time(): void
    {
        Queue::fake();
        $nextRetryAt = now()->addHours(48);
        $failedPayment = $this->failedPayment(['next_retry_at' => $nextRetryAt]);

        (new RetryFailedPaymentJob($failedPayment))->handle($this->retryServiceReturning($failedPayment, false));

        Queue::assertPushed(RetryFailedPaymentJob::class, 1);
        Queue::assertPushed(
            RetryFailedPaymentJob::class,
            fn (RetryFailedPaymentJob $job) => $job->queue === 'payments' && $nextRetryAt->equalTo($job->delay)
        );
    }

    public function test_failed_retry_without_a_next_retry_time_is_not_rescheduled(): void
    {
        Queue::fake();
        $failedPayment = $this->failedPayment(['next_retry_at' => null]);

        (new RetryFailedPaymentJob($failedPayment))->handle($this->retryServiceReturning($failedPayment, false));

        Queue::assertNothingPushed();
    }

    public function test_last_failed_attempt_cancels_once_and_is_not_rescheduled(): void
    {
        Queue::fake();
        Event::fake([SubscriptionCanceled::class]);
        config(['services.stripe.secret' => 'test_key']);
        $failedPayment = $this->failedPayment(['retry_count' => FailedPayment::MAX_RETRIES - 1]);

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldReceive('getSubscription')
                ->once()
                ->with('sub_job_1')
                ->andThrow(new RuntimeException('Your card was declined.'));
        });

        (new RetryFailedPaymentJob($failedPayment))->handle(app(PaymentRetryService::class));

        Queue::assertNothingPushed();
        Event::assertDispatchedTimes(SubscriptionCanceled::class, 1);
        $this->assertSame('subscription_canceled', $failedPayment->fresh()->resolution);
        $this->assertSame('canceled', $failedPayment->subscription->fresh()->status);
    }

    public function test_resolved_failure_is_not_rescheduled_even_with_a_retry_time_left_on_it(): void
    {
        Queue::fake();
        $failedPayment = $this->failedPayment([
            'retry_count' => FailedPayment::MAX_RETRIES,
            'resolved_at' => now(),
            'resolution' => 'subscription_canceled',
        ]);

        (new RetryFailedPaymentJob($failedPayment))->handle($this->retryServiceReturning($failedPayment, false));

        Queue::assertNothingPushed();
    }

    public function test_dispatched_job_retries_the_payment_through_the_retry_service(): void
    {
        config(['services.stripe.secret' => 'test_key']);
        $failedPayment = $this->failedPayment();

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldReceive('getSubscription')
                ->once()
                ->with('sub_job_1')
                ->andReturn(StripeSubscription::constructFrom(['id' => 'sub_job_1', 'latest_invoice' => 'in_job_1']));
            $mock->shouldReceive('retryInvoicePayment')
                ->once()
                ->with('in_job_1')
                ->andReturn(StripeInvoice::constructFrom(['id' => 'in_job_1', 'status' => 'paid']));
        });

        RetryFailedPaymentJob::dispatch($failedPayment);

        $failedPayment->refresh();
        $this->assertSame('retry_succeeded', $failedPayment->resolution);
        $this->assertTrue(now()->equalTo($failedPayment->resolved_at));
        $this->assertSame('active', $failedPayment->subscription->status);
    }

    public function test_permanent_failure_is_logged(): void
    {
        Log::spy();
        $failedPayment = $this->failedPayment();

        (new RetryFailedPaymentJob($failedPayment))->failed(new RuntimeException('Queue connection lost'));

        Log::shouldHaveReceived('error')
            ->once()
            ->with('RetryFailedPaymentJob failed permanently', [
                'failed_payment_id' => $failedPayment->id,
                'error' => 'Queue connection lost',
            ]);
    }
}
