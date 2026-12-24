<?php

namespace Tests\Unit\Services;

use App\Models\Customer;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CommissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommissionServiceTest extends TestCase
{
    use RefreshDatabase;

    private CommissionService $service;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new CommissionService;
        $this->user = User::factory()->create();
    }

    private function subscriptionFor(User $user): Subscription
    {
        return Subscription::factory()->create([
            'customer_id' => Customer::factory()->create(['user_id' => $user->id])->id,
        ]);
    }

    public function test_uses_the_default_rate_when_none_is_configured(): void
    {
        $this->assertSame(0.01, $this->service->getCommissionRate($this->user));
    }

    public function test_uses_the_configured_platform_rate(): void
    {
        config(['services.platform.commission_rate' => '0.05']);

        $this->assertSame(0.05, $this->service->getCommissionRate($this->user));
    }

    public function test_calculates_commission_and_net_amount(): void
    {
        $commission = $this->service->calculateCommission(199.99, $this->user);

        $this->assertSame(0.01, $commission['rate']);
        $this->assertSame(2.0, $commission['amount']);
        $this->assertSame(197.99, $commission['net_amount']);
    }

    public function test_calculates_commission_with_a_configured_rate(): void
    {
        config(['services.platform.commission_rate' => 0.025]);

        $commission = $this->service->calculateCommission(80.00, $this->user);

        $this->assertSame(0.025, $commission['rate']);
        $this->assertSame(2.0, $commission['amount']);
        $this->assertSame(78.0, $commission['net_amount']);
    }

    public function test_applies_commission_to_a_payment(): void
    {
        config(['services.platform.commission_rate' => 0.025]);

        $payment = Payment::factory()->create([
            'subscription_id' => $this->subscriptionFor($this->user)->id,
            'amount' => 200.00,
        ]);

        $updated = $this->service->applyCommissionToPayment($payment, $this->user);

        $this->assertTrue($updated->is($payment));
        $this->assertSame('5.00', $updated->commission_amount);
        $this->assertSame('0.0250', $updated->commission_rate);
        $this->assertSame('200.00', $updated->amount);

        $stored = Payment::query()->findOrFail($payment->id);
        $this->assertSame('5.00', $stored->commission_amount);
        $this->assertSame('0.0250', $stored->commission_rate);
    }

    public function test_commission_stats_cover_only_the_owners_succeeded_payments(): void
    {
        $subscription = $this->subscriptionFor($this->user);
        Payment::factory()->create([
            'subscription_id' => $subscription->id,
            'amount' => 100.00,
            'commission_amount' => 1.00,
        ]);
        Payment::factory()->create([
            'subscription_id' => $subscription->id,
            'amount' => 50.00,
            'commission_amount' => 0.50,
        ]);
        Payment::factory()->failed()->create([
            'subscription_id' => $subscription->id,
            'amount' => 30.00,
            'commission_amount' => 0.30,
        ]);
        Payment::factory()->create([
            'subscription_id' => $this->subscriptionFor(User::factory()->create())->id,
            'amount' => 500.00,
            'commission_amount' => 5.00,
        ]);

        $stats = $this->service->getCommissionStats($this->user);

        $this->assertSame(150.0, $stats['total_payments']);
        $this->assertSame(1.5, $stats['total_commission']);
        $this->assertSame(148.5, $stats['net_revenue']);
        $this->assertSame(0.01, $stats['effective_rate']);
    }

    public function test_commission_stats_are_zero_without_payments(): void
    {
        $stats = $this->service->getCommissionStats($this->user);

        $this->assertSame(0.0, $stats['total_payments']);
        $this->assertSame(0.0, $stats['total_commission']);
        $this->assertSame(0.0, $stats['net_revenue']);
        $this->assertEquals(0, $stats['effective_rate']);
    }
}
