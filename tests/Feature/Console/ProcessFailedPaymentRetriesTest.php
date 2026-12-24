<?php

namespace Tests\Feature\Console;

use App\Jobs\RetryFailedPaymentJob;
use App\Models\FailedPayment;
use App\Models\Subscription;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Stripe\Invoice as StripeInvoice;
use Stripe\Subscription as StripeSubscription;
use Tests\TestCase;

class ProcessFailedPaymentRetriesTest extends TestCase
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
            'subscription_id' => Subscription::factory()->pastDue()->create()->id,
            'amount' => 19.00,
            'currency' => 'USD',
            'retry_count' => 1,
            'next_retry_at' => now()->subHour(),
        ]);
    }

    public function test_dispatches_a_retry_job_for_each_due_failure(): void
    {
        Queue::fake();

        $this->failedPayment();
        $this->failedPayment(['retry_count' => 0, 'next_retry_at' => now()->subDay()]);
        $this->failedPayment(['next_retry_at' => now()->addHour()]);
        $this->failedPayment(['resolved_at' => now()->subMinute(), 'resolution' => 'payment_succeeded']);
        $this->failedPayment(['retry_count' => FailedPayment::MAX_RETRIES]);

        $this->artisan('payments:process-retries')
            ->expectsOutput('Dispatched 2 payment retry jobs.')
            ->assertExitCode(0);

        Queue::assertPushed(RetryFailedPaymentJob::class, 2);
        Queue::assertPushedOn('payments', RetryFailedPaymentJob::class);
    }

    public function test_dispatches_nothing_when_no_failure_is_due(): void
    {
        Queue::fake();

        $this->failedPayment(['next_retry_at' => now()->addHours(3)]);

        $this->artisan('payments:process-retries')
            ->expectsOutput('Dispatched 0 payment retry jobs.')
            ->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    public function test_only_due_failures_are_retried(): void
    {
        config(['services.stripe.secret' => 'test_key']);

        $subscription = Subscription::factory()->pastDue()->create(['provider_subscription_id' => 'sub_due_1']);
        $due = $this->failedPayment(['subscription_id' => $subscription->id]);
        $notDue = $this->failedPayment(['next_retry_at' => now()->addHour()]);

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldReceive('getSubscription')
                ->once()
                ->with('sub_due_1')
                ->andReturn(StripeSubscription::constructFrom(['id' => 'sub_due_1', 'latest_invoice' => 'in_due_1']));
            $mock->shouldReceive('retryInvoicePayment')
                ->once()
                ->with('in_due_1')
                ->andReturn(StripeInvoice::constructFrom(['id' => 'in_due_1', 'status' => 'paid']));
        });

        $this->artisan('payments:process-retries')
            ->expectsOutput('Dispatched 1 payment retry jobs.')
            ->assertExitCode(0);

        $this->assertSame('retry_succeeded', $due->fresh()->resolution);
        $this->assertSame('active', $subscription->fresh()->status);

        $this->assertNull($notDue->fresh()->resolved_at);
        $this->assertSame('past_due', $notDue->subscription->fresh()->status);
    }
}
