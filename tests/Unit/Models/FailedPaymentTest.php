<?php

namespace Tests\Unit\Models;

use App\Models\FailedPayment;
use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class FailedPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->subscription = Subscription::factory()->pastDue()->create();
    }

    private function failedPayment(array $attributes = []): FailedPayment
    {
        return FailedPayment::create($attributes + [
            'subscription_id' => $this->subscription->id,
            'amount' => 25,
            'currency' => 'USD',
            'retry_count' => 0,
            'next_retry_at' => now()->subHour(),
        ]);
    }

    public function test_unresolved_scope_excludes_resolved_failures(): void
    {
        $open = $this->failedPayment();
        $this->failedPayment(['resolved_at' => now(), 'resolution' => 'payment_succeeded']);

        $this->assertEquals([$open->id], FailedPayment::unresolved()->pluck('id')->all());
    }

    public function test_retryable_scope_returns_only_due_unresolved_failures_with_retries_left(): void
    {
        $due = $this->failedPayment();
        $dueOnLastRetry = $this->failedPayment(['retry_count' => FailedPayment::MAX_RETRIES - 1]);
        $this->failedPayment(['next_retry_at' => now()->addHour()]);
        $this->failedPayment(['next_retry_at' => null]);
        $this->failedPayment(['retry_count' => FailedPayment::MAX_RETRIES]);
        $this->failedPayment(['resolved_at' => now(), 'resolution' => 'retry_succeeded']);

        $this->assertEqualsCanonicalizing(
            [$due->id, $dueOnLastRetry->id],
            FailedPayment::retryable()->pluck('id')->all()
        );
    }

    public function test_next_retry_interval_follows_the_retry_schedule(): void
    {
        $this->assertSame(24, (new FailedPayment(['retry_count' => 0]))->getNextRetryInterval());
        $this->assertSame(48, (new FailedPayment(['retry_count' => 1]))->getNextRetryInterval());
        $this->assertSame(72, (new FailedPayment(['retry_count' => 2]))->getNextRetryInterval());
        $this->assertNull((new FailedPayment(['retry_count' => 3]))->getNextRetryInterval());
        $this->assertNull((new FailedPayment(['retry_count' => 7]))->getNextRetryInterval());
    }

    public function test_belongs_to_its_subscription_and_payment(): void
    {
        $payment = Payment::factory()->failed()->create(['subscription_id' => $this->subscription->id]);
        $failedPayment = $this->failedPayment(['payment_id' => $payment->id]);

        $this->assertTrue($failedPayment->subscription->is($this->subscription));
        $this->assertTrue($failedPayment->payment->is($payment));
        $this->assertTrue($this->subscription->failedPayments->first()->is($failedPayment));
    }

    public function test_casts_amount_and_timestamps(): void
    {
        $failedPayment = $this->failedPayment(['resolved_at' => now()])->fresh();

        $this->assertSame('25.00', $failedPayment->amount);
        $this->assertInstanceOf(Carbon::class, $failedPayment->next_retry_at);
        $this->assertTrue(now()->subHour()->equalTo($failedPayment->next_retry_at));
        $this->assertTrue(now()->equalTo($failedPayment->resolved_at));
    }
}
