<?php

namespace Tests\Unit\Models;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SubscriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_scopes_select_matching_subscriptions(): void
    {
        $active = Subscription::factory()->create();
        $trialing = Subscription::factory()->trialing()->create();
        $pastDue = Subscription::factory()->pastDue()->create();
        $canceled = Subscription::factory()->canceled()->create();

        $this->assertEquals([$active->id], Subscription::active()->pluck('id')->all());
        $this->assertEquals([$trialing->id], Subscription::trialing()->pluck('id')->all());
        $this->assertEquals([$pastDue->id], Subscription::pastDue()->pluck('id')->all());
        $this->assertEquals([$canceled->id], Subscription::canceled()->pluck('id')->all());
    }

    public function test_status_helpers_reflect_the_current_status(): void
    {
        $active = new Subscription(['status' => 'active']);
        $trialing = new Subscription(['status' => 'trialing']);
        $pastDue = new Subscription(['status' => 'past_due']);

        $this->assertTrue($active->isActive());
        $this->assertFalse($active->isTrialing());
        $this->assertFalse($active->isPastDue());

        $this->assertTrue($trialing->isTrialing());
        $this->assertFalse($trialing->isActive());

        $this->assertTrue($pastDue->isPastDue());
        $this->assertFalse($pastDue->isActive());
    }

    public function test_relationships_resolve_related_records(): void
    {
        $customer = Customer::factory()->create();
        $plan = Plan::factory()->create(['user_id' => $customer->user_id]);
        $subscription = Subscription::factory()->create([
            'customer_id' => $customer->id,
            'plan_id' => $plan->id,
        ]);
        $payment = Payment::factory()->create(['subscription_id' => $subscription->id]);
        $invoice = Invoice::factory()->create([
            'subscription_id' => $subscription->id,
            'payment_id' => $payment->id,
        ]);
        Payment::factory()->create();

        $this->assertTrue($subscription->customer->is($customer));
        $this->assertTrue($subscription->plan->is($plan));
        $this->assertEquals([$payment->id], $subscription->payments->pluck('id')->all());
        $this->assertEquals([$invoice->id], $subscription->invoices->pluck('id')->all());
        $this->assertCount(0, $subscription->failedPayments);
    }

    public function test_dates_are_cast_to_carbon_instances(): void
    {
        $subscription = Subscription::factory()->canceled()->create([
            'start_date' => '2026-03-10',
            'next_billing_date' => '2026-04-10',
            'canceled_at' => '2026-03-20 08:30:00',
        ])->fresh();

        $this->assertInstanceOf(Carbon::class, $subscription->start_date);
        $this->assertSame('2026-03-10', $subscription->start_date->toDateString());
        $this->assertSame('2026-04-10', $subscription->next_billing_date->toDateString());
        $this->assertSame('2026-03-20 08:30:00', $subscription->canceled_at->toDateTimeString());
    }
}
