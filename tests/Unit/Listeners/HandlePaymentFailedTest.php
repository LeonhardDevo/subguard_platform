<?php

namespace Tests\Unit\Listeners;

use App\Events\PaymentFailed;
use App\Jobs\RetryFailedPaymentJob;
use App\Listeners\HandlePaymentFailed;
use App\Models\Customer;
use App\Models\EmailLog;
use App\Models\FailedPayment;
use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class HandlePaymentFailedTest extends TestCase
{
    use RefreshDatabase;

    private Subscription $subscription;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Bus::fake([RetryFailedPaymentJob::class]);

        $customer = Customer::factory()->create([
            'name' => 'Jane Roe',
            'email' => 'jane.roe@example.com',
        ]);
        $this->subscription = Subscription::factory()->pastDue()->create(['customer_id' => $customer->id]);
        $this->payment = Payment::factory()->failed()->create([
            'subscription_id' => $this->subscription->id,
            'amount' => 42.50,
            'currency' => 'USD',
        ]);
    }

    private function failedPayment(array $attributes = []): FailedPayment
    {
        return FailedPayment::create($attributes + [
            'subscription_id' => $this->subscription->id,
            'payment_id' => $this->payment->id,
            'amount' => 42.50,
            'currency' => 'USD',
            'retry_count' => 0,
            'next_retry_at' => now()->addHours(24),
        ]);
    }

    public function test_listener_is_registered_for_the_payment_failed_event(): void
    {
        Event::fake();

        Event::assertListening(PaymentFailed::class, HandlePaymentFailed::class);
    }

    public function test_emails_the_customer_about_the_failed_payment(): void
    {
        (new HandlePaymentFailed)->handle(new PaymentFailed($this->payment));

        $log = EmailLog::query()->where('template', 'payment_failed')->sole();
        $this->assertSame('jane.roe@example.com', $log->to);
        $this->assertSame('Payment Failed', $log->subject);
        $this->assertSame('sent', $log->status);
        $this->assertSame('Jane Roe', $log->metadata['customer_name']);
        $this->assertEquals(42.50, $log->metadata['amount']);
        $this->assertSame('USD', $log->metadata['currency']);

        $messages = $this->app->make('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertSame('jane.roe@example.com', $messages[0]->getOriginalMessage()->getTo()[0]->getAddress());
    }

    public function test_schedules_a_retry_for_the_unresolved_failure(): void
    {
        $failedPayment = $this->failedPayment();

        (new HandlePaymentFailed)->handle(new PaymentFailed($this->payment));

        Bus::assertDispatchedTimes(RetryFailedPaymentJob::class, 1);
        Bus::assertDispatched(
            RetryFailedPaymentJob::class,
            fn (RetryFailedPaymentJob $job) => $job->queue === 'payments'
                && $failedPayment->next_retry_at->equalTo($job->delay)
        );
    }

    public function test_does_not_schedule_a_retry_without_a_failure_record(): void
    {
        (new HandlePaymentFailed)->handle(new PaymentFailed($this->payment));

        Bus::assertNotDispatched(RetryFailedPaymentJob::class);
    }

    public function test_does_not_schedule_a_retry_for_a_resolved_failure(): void
    {
        $this->failedPayment(['resolved_at' => now(), 'resolution' => 'payment_succeeded']);

        (new HandlePaymentFailed)->handle(new PaymentFailed($this->payment));

        Bus::assertNotDispatched(RetryFailedPaymentJob::class);
    }

    public function test_does_not_schedule_a_retry_for_a_failure_of_another_payment(): void
    {
        $otherPayment = Payment::factory()->failed()->create(['subscription_id' => $this->subscription->id]);
        $this->failedPayment(['payment_id' => $otherPayment->id]);

        (new HandlePaymentFailed)->handle(new PaymentFailed($this->payment));

        Bus::assertNotDispatched(RetryFailedPaymentJob::class);
    }
}
