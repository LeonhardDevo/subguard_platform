<?php

namespace Tests\Unit\Models;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_scopes_select_matching_payments(): void
    {
        $succeeded = Payment::factory()->create();
        $failed = Payment::factory()->failed()->create();
        Payment::factory()->pending()->create();

        $this->assertEquals([$succeeded->id], Payment::succeeded()->pluck('id')->all());
        $this->assertEquals([$failed->id], Payment::failed()->pluck('id')->all());
    }

    public function test_relationships_resolve_subscription_and_invoice(): void
    {
        $subscription = Subscription::factory()->create();
        $payment = Payment::factory()->create(['subscription_id' => $subscription->id]);
        $invoice = Invoice::factory()->create([
            'subscription_id' => $subscription->id,
            'payment_id' => $payment->id,
        ]);

        $this->assertTrue($payment->subscription->is($subscription));
        $this->assertTrue($payment->invoice->is($invoice));
        $this->assertTrue($invoice->payment->is($payment));
        $this->assertTrue($invoice->subscription->is($subscription));
    }

    public function test_casts_money_and_metadata(): void
    {
        $payment = Payment::factory()->create([
            'amount' => 12.5,
            'commission_amount' => 0.13,
            'commission_rate' => 0.01,
            'metadata' => ['source' => 'manual', 'attempt' => 2],
        ])->fresh();

        $this->assertSame('12.50', $payment->amount);
        $this->assertSame('0.13', $payment->commission_amount);
        $this->assertSame('0.0100', $payment->commission_rate);
        $this->assertSame(['source' => 'manual', 'attempt' => 2], $payment->metadata);
    }
}
