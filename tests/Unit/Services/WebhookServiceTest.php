<?php

namespace Tests\Unit\Services;

use App\Events\PaymentFailed;
use App\Events\PaymentSucceeded;
use App\Events\SubscriptionCanceled;
use App\Models\FailedPayment;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\WebhookEvent;
use App\Services\WebhookService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Stripe\Event as StripeEvent;
use Tests\TestCase;

class WebhookServiceTest extends TestCase
{
    use RefreshDatabase;

    private WebhookService $service;

    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-15 10:00:00'));
        Event::fake([PaymentSucceeded::class, PaymentFailed::class, SubscriptionCanceled::class]);

        $this->service = new WebhookService;
        $this->subscription = Subscription::factory()->create([
            'provider_subscription_id' => 'sub_webhook_1',
            'next_billing_date' => '2026-06-20',
        ]);
    }

    private function stripeEvent(string $id, string $type, array $object): StripeEvent
    {
        return StripeEvent::constructFrom([
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => $object],
        ]);
    }

    private function invoicePaidEvent(string $id = 'evt_paid_1', array $overrides = []): StripeEvent
    {
        return $this->stripeEvent($id, 'invoice.paid', $overrides + [
            'subscription' => 'sub_webhook_1',
            'amount_paid' => 4950,
            'currency' => 'usd',
            'payment_intent' => 'pi_webhook_'.$id,
            'lines' => [
                'data' => [
                    ['period' => ['end' => Carbon::parse('2026-07-20 12:00:00', 'UTC')->timestamp]],
                ],
            ],
        ]);
    }

    private function invoiceFailedEvent(string $id = 'evt_failed_1', array $overrides = []): StripeEvent
    {
        return $this->stripeEvent($id, 'invoice.payment_failed', $overrides + [
            'subscription' => 'sub_webhook_1',
            'amount_due' => 2599,
            'currency' => 'eur',
            'payment_intent' => 'pi_webhook_'.$id,
        ]);
    }

    private function assertEventStatus(string $providerEventId, string $status): WebhookEvent
    {
        $webhookEvent = WebhookEvent::query()->where('provider_event_id', $providerEventId)->sole();
        $this->assertSame($status, $webhookEvent->status);

        return $webhookEvent;
    }

    public function test_invoice_paid_records_a_succeeded_payment_and_renews_the_subscription(): void
    {
        $this->subscription->update(['status' => 'past_due']);

        $this->service->processEvent($this->invoicePaidEvent());

        $payment = Payment::query()->where('subscription_id', $this->subscription->id)->sole();
        $this->assertSame('49.50', $payment->amount);
        $this->assertSame('USD', $payment->currency);
        $this->assertSame('succeeded', $payment->status);
        $this->assertSame('stripe', $payment->provider);
        $this->assertSame('pi_webhook_evt_paid_1', $payment->provider_payment_id);
        $this->assertSame('0.0100', $payment->commission_rate);
        $this->assertSame('0.50', $payment->commission_amount);

        $subscription = $this->subscription->fresh();
        $this->assertSame('active', $subscription->status);
        $this->assertSame('2026-07-20', $subscription->next_billing_date->toDateString());

        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        Event::assertDispatched(
            PaymentSucceeded::class,
            fn (PaymentSucceeded $event) => $event->payment->is($payment)
        );

        $webhookEvent = $this->assertEventStatus('evt_paid_1', 'processed');
        $this->assertSame('stripe', $webhookEvent->provider);
        $this->assertSame('invoice.paid', $webhookEvent->event_type);
        $this->assertSame('sub_webhook_1', $webhookEvent->payload['data']['object']['subscription']);
        $this->assertTrue(now()->equalTo($webhookEvent->processed_at));
    }

    public function test_invoice_paid_without_a_billing_period_renews_for_one_month(): void
    {
        $this->service->processEvent($this->invoicePaidEvent('evt_paid_2', ['lines' => ['data' => []]]));

        $this->assertSame('2026-07-15', $this->subscription->fresh()->next_billing_date->toDateString());
    }

    public function test_invoice_paid_resolves_open_payment_failures(): void
    {
        $open = FailedPayment::create([
            'subscription_id' => $this->subscription->id,
            'amount' => 49.50,
            'currency' => 'USD',
            'retry_count' => 1,
            'next_retry_at' => now()->addDay(),
        ]);
        $otherSubscription = FailedPayment::create([
            'subscription_id' => Subscription::factory()->pastDue()->create()->id,
            'amount' => 10,
            'currency' => 'USD',
            'retry_count' => 0,
            'next_retry_at' => now()->addDay(),
        ]);

        $this->service->processEvent($this->invoicePaidEvent());

        $open->refresh();
        $this->assertSame('payment_succeeded', $open->resolution);
        $this->assertTrue(now()->equalTo($open->resolved_at));
        $this->assertNull($otherSubscription->fresh()->resolved_at);
    }

    public function test_invoice_paid_for_an_unknown_subscription_is_processed_without_a_payment(): void
    {
        $this->service->processEvent($this->invoicePaidEvent('evt_paid_3', ['subscription' => 'sub_unknown']));

        $this->assertSame(0, Payment::query()->count());
        $this->assertEventStatus('evt_paid_3', 'processed');
        Event::assertNotDispatched(PaymentSucceeded::class);
    }

    public function test_invoice_payment_failed_records_the_failure_and_schedules_a_retry(): void
    {
        $this->service->processEvent($this->invoiceFailedEvent());

        $payment = Payment::query()->where('subscription_id', $this->subscription->id)->sole();
        $this->assertSame('25.99', $payment->amount);
        $this->assertSame('EUR', $payment->currency);
        $this->assertSame('failed', $payment->status);
        $this->assertSame('pi_webhook_evt_failed_1', $payment->provider_payment_id);

        $this->assertSame('past_due', $this->subscription->fresh()->status);

        $failedPayment = FailedPayment::query()->where('subscription_id', $this->subscription->id)->sole();
        $this->assertSame($payment->id, $failedPayment->payment_id);
        $this->assertSame('25.99', $failedPayment->amount);
        $this->assertSame('EUR', $failedPayment->currency);
        $this->assertSame('Payment failed via Stripe', $failedPayment->reason);
        $this->assertSame(0, $failedPayment->retry_count);
        $this->assertTrue(now()->addHours(24)->equalTo($failedPayment->next_retry_at));
        $this->assertNull($failedPayment->resolved_at);

        Event::assertDispatchedTimes(PaymentFailed::class, 1);
        Event::assertDispatched(
            PaymentFailed::class,
            fn (PaymentFailed $event) => $event->payment->is($payment)
        );
        $this->assertEventStatus('evt_failed_1', 'processed');
    }

    public function test_invoice_payment_failed_for_an_unknown_subscription_changes_nothing(): void
    {
        $this->service->processEvent($this->invoiceFailedEvent('evt_failed_2', ['subscription' => 'sub_unknown']));

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(0, FailedPayment::query()->count());
        $this->assertSame('active', $this->subscription->fresh()->status);
        $this->assertEventStatus('evt_failed_2', 'processed');
        Event::assertNotDispatched(PaymentFailed::class);
    }

    public function test_subscription_deleted_cancels_the_local_subscription(): void
    {
        $this->service->processEvent($this->stripeEvent('evt_deleted_1', 'customer.subscription.deleted', [
            'id' => 'sub_webhook_1',
            'object' => 'subscription',
            'status' => 'canceled',
        ]));

        $subscription = $this->subscription->fresh();
        $this->assertSame('canceled', $subscription->status);
        $this->assertSame('canceled_by_stripe', $subscription->cancel_reason);
        $this->assertTrue(now()->equalTo($subscription->canceled_at));

        Event::assertDispatchedTimes(SubscriptionCanceled::class, 1);
        Event::assertDispatched(
            SubscriptionCanceled::class,
            fn (SubscriptionCanceled $event) => $event->subscription->is($this->subscription)
        );
        $this->assertEventStatus('evt_deleted_1', 'processed');
    }

    public function test_subscription_deleted_for_an_unknown_subscription_changes_nothing(): void
    {
        $this->service->processEvent($this->stripeEvent('evt_deleted_2', 'customer.subscription.deleted', [
            'id' => 'sub_unknown',
            'object' => 'subscription',
        ]));

        $this->assertSame('active', $this->subscription->fresh()->status);
        $this->assertEventStatus('evt_deleted_2', 'processed');
        Event::assertNotDispatched(SubscriptionCanceled::class);
    }

    public function test_subscription_updated_mirrors_the_stripe_status(): void
    {
        foreach (['past_due', 'paused', 'trialing', 'incomplete', 'active'] as $index => $status) {
            $this->service->processEvent($this->stripeEvent("evt_updated_{$index}", 'customer.subscription.updated', [
                'id' => 'sub_webhook_1',
                'object' => 'subscription',
                'status' => $status,
            ]));

            $this->assertSame($status, $this->subscription->fresh()->status);
            $this->assertEventStatus("evt_updated_{$index}", 'processed');
        }
    }

    public function test_subscription_updated_ignores_statuses_it_does_not_track(): void
    {
        $this->service->processEvent($this->stripeEvent('evt_updated_unpaid', 'customer.subscription.updated', [
            'id' => 'sub_webhook_1',
            'object' => 'subscription',
            'status' => 'unpaid',
        ]));

        $this->assertSame('active', $this->subscription->fresh()->status);
        $this->assertEventStatus('evt_updated_unpaid', 'processed');
    }

    public function test_subscription_updated_for_an_unknown_subscription_changes_nothing(): void
    {
        $this->service->processEvent($this->stripeEvent('evt_updated_unknown', 'customer.subscription.updated', [
            'id' => 'sub_unknown',
            'object' => 'subscription',
            'status' => 'past_due',
        ]));

        $this->assertSame('active', $this->subscription->fresh()->status);
        $this->assertEventStatus('evt_updated_unknown', 'processed');
    }

    public function test_unhandled_event_types_are_stored_as_processed(): void
    {
        $this->service->processEvent($this->stripeEvent('evt_other_1', 'charge.refunded', [
            'id' => 'ch_test_1',
            'object' => 'charge',
        ]));

        $webhookEvent = $this->assertEventStatus('evt_other_1', 'processed');
        $this->assertSame('charge.refunded', $webhookEvent->event_type);
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame('active', $this->subscription->fresh()->status);
    }

    public function test_an_already_processed_event_is_not_processed_again(): void
    {
        $event = $this->invoicePaidEvent('evt_repeat_1');

        $this->service->processEvent($event);
        $this->service->processEvent($event);

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, WebhookEvent::query()->where('provider_event_id', 'evt_repeat_1')->count());
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    }

    public function test_a_previously_failed_event_can_be_processed_again(): void
    {
        WebhookEvent::create([
            'provider' => 'stripe',
            'provider_event_id' => 'evt_retry_1',
            'event_type' => 'invoice.paid',
            'payload' => ['id' => 'evt_retry_1', 'type' => 'invoice.paid'],
            'status' => 'failed',
            'error' => 'Temporary outage',
            'attempts' => 1,
        ]);

        $this->service->processEvent($this->invoicePaidEvent('evt_retry_1'));

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, WebhookEvent::query()->where('provider_event_id', 'evt_retry_1')->count());
        $this->assertEventStatus('evt_retry_1', 'processed');
    }

    public function test_a_failing_handler_marks_the_event_failed_and_rolls_back_its_changes(): void
    {
        Event::listen('eloquent.created: '.FailedPayment::class, function () {
            throw new DomainException('Retry scheduler unavailable');
        });

        try {
            $this->service->processEvent($this->invoiceFailedEvent('evt_broken_1'));
            $this->fail('The handler failure should be rethrown.');
        } catch (DomainException $e) {
            $this->assertSame('Retry scheduler unavailable', $e->getMessage());
        }

        $webhookEvent = $this->assertEventStatus('evt_broken_1', 'failed');
        $this->assertSame('Retry scheduler unavailable', $webhookEvent->error);
        $this->assertSame(1, $webhookEvent->attempts);
        $this->assertNull($webhookEvent->processed_at);

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(0, FailedPayment::query()->count());
        $this->assertSame('active', $this->subscription->fresh()->status);
        Event::assertNotDispatched(PaymentFailed::class);
    }
}
