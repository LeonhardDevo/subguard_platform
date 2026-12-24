<?php

namespace Tests\Unit\Services;

use App\Models\Customer;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AnalyticsRetentionTest extends TestCase
{
    use RefreshDatabase;

    private AnalyticsService $service;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

        $this->service = new AnalyticsService;
        $this->user = User::factory()->create();
    }

    private function plan(float $price, string $interval = 'monthly'): Plan
    {
        return Plan::factory()->create([
            'user_id' => $this->user->id,
            'price' => $price,
            'interval' => $interval,
            'trial_days' => 0,
        ]);
    }

    private function subscription(Plan $plan, string $createdAt, array $attributes = []): Subscription
    {
        return Subscription::factory()->create($attributes + [
            'customer_id' => Customer::factory()->create(['user_id' => $this->user->id])->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => $createdAt,
            'created_at' => $createdAt,
        ]);
    }

    private function payment(Subscription $subscription, float $amount, string $paidAt): Payment
    {
        return Payment::factory()->create([
            'subscription_id' => $subscription->id,
            'amount' => $amount,
            'created_at' => $paidAt,
        ]);
    }

    public function test_nrr_is_100_percent_without_revenue_at_the_start_of_the_period(): void
    {
        $this->subscription($this->plan(100), '2026-06-02 09:00:00');

        $this->assertSame(100.0, $this->service->calculateNRR($this->user->id));
        $this->assertSame(0.0, $this->service->getExpansionMRR($this->user->id));
    }

    public function test_nrr_combines_expansion_and_churn(): void
    {
        $plan = $this->plan(100);
        $upgraded = $this->subscription($plan, '2026-03-10 09:00:00');
        $this->subscription($plan, '2026-03-12 09:00:00', [
            'status' => 'canceled',
            'canceled_at' => '2026-06-05 09:00:00',
        ]);
        $this->payment($upgraded, 100, '2026-05-10 09:00:00');
        $this->payment($upgraded, 150, '2026-06-10 09:00:00');

        $this->assertSame(75.0, $this->service->calculateNRR($this->user->id));
        $this->assertSame(50.0, $this->service->getExpansionMRR($this->user->id));
    }

    public function test_nrr_reflects_contraction(): void
    {
        $downgraded = $this->subscription($this->plan(100), '2026-03-10 09:00:00');
        $this->payment($downgraded, 100, '2026-05-10 09:00:00');
        $this->payment($downgraded, 80, '2026-06-10 09:00:00');

        $this->assertSame(80.0, $this->service->calculateNRR($this->user->id));
        $this->assertSame(0.0, $this->service->getExpansionMRR($this->user->id));
    }

    public function test_nrr_is_unchanged_by_renewals_at_the_same_price(): void
    {
        $renewed = $this->subscription($this->plan(100), '2026-03-10 09:00:00');
        $this->payment($renewed, 100, '2026-05-10 09:00:00');
        $this->payment($renewed, 100, '2026-06-10 09:00:00');

        $this->assertSame(100.0, $this->service->calculateNRR($this->user->id));
    }

    public function test_expansion_uses_the_monthly_equivalent_of_yearly_and_weekly_plans(): void
    {
        $yearly = $this->subscription($this->plan(1200, 'yearly'), '2025-01-10 09:00:00');
        $this->payment($yearly, 1200, '2025-06-10 09:00:00');
        $this->payment($yearly, 2400, '2026-06-10 09:00:00');

        $weekly = $this->subscription($this->plan(10, 'weekly'), '2026-03-10 09:00:00');
        $this->payment($weekly, 10, '2026-05-28 09:00:00');
        $this->payment($weekly, 20, '2026-06-04 09:00:00');

        $this->assertSame(143.3, $this->service->getExpansionMRR($this->user->id));
    }

    public function test_retention_ignores_other_owners(): void
    {
        $otherOwner = User::factory()->create();
        $subscription = Subscription::factory()->create([
            'customer_id' => Customer::factory()->create(['user_id' => $otherOwner->id])->id,
            'plan_id' => Plan::factory()->create(['user_id' => $otherOwner->id, 'price' => 100, 'interval' => 'monthly'])->id,
            'created_at' => '2026-03-10 09:00:00',
        ]);
        $this->payment($subscription, 100, '2026-05-10 09:00:00');
        $this->payment($subscription, 300, '2026-06-10 09:00:00');

        $this->assertSame(100.0, $this->service->calculateNRR($this->user->id));
        $this->assertSame(0.0, $this->service->getExpansionMRR($this->user->id));
    }

    public function test_ltv_is_zero_without_succeeded_payments(): void
    {
        $subscription = $this->subscription($this->plan(100), '2026-06-02 09:00:00');
        Payment::factory()->failed()->create(['subscription_id' => $subscription->id, 'amount' => 100]);

        $this->assertSame(0.0, $this->service->calculateLTV($this->user->id));
    }

    public function test_ltv_averages_revenue_per_paying_customer(): void
    {
        $plan = $this->plan(100);
        $first = $this->subscription($plan, '2026-04-02 09:00:00');
        $second = $this->subscription($plan, '2026-04-03 09:00:00');
        $this->payment($first, 100, '2026-04-02 09:00:00');
        $this->payment($first, 100, '2026-05-02 09:00:00');
        $this->payment($second, 40, '2026-04-03 09:00:00');

        $this->assertSame(120.0, $this->service->calculateLTV($this->user->id));
    }

    public function test_subscriber_growth_counts_new_and_canceled_subscriptions_per_month(): void
    {
        $plan = $this->plan(100);
        $this->subscription($plan, '2026-06-02 09:00:00');
        $this->subscription($plan, '2026-04-20 09:00:00');
        $this->subscription($plan, '2026-04-21 09:00:00', [
            'status' => 'canceled',
            'canceled_at' => '2026-05-03 09:00:00',
        ]);
        $this->subscription($plan, '2024-01-10 09:00:00');

        $growth = collect($this->service->getDashboard($this->user->id)['subscriber_growth'])->keyBy('month');

        $this->assertCount(12, $growth);
        $this->assertSame('2025-07', $growth->keys()->first());
        $this->assertSame('2026-06', $growth->keys()->last());
        $this->assertSame(
            ['month' => '2026-06', 'label' => 'Jun 2026', 'new' => 1, 'canceled' => 0],
            $growth['2026-06']
        );
        $this->assertSame(
            ['month' => '2026-05', 'label' => 'May 2026', 'new' => 0, 'canceled' => 1],
            $growth['2026-05']
        );
        $this->assertSame(
            ['month' => '2026-04', 'label' => 'Apr 2026', 'new' => 2, 'canceled' => 0],
            $growth['2026-04']
        );
        $this->assertSame(0, $growth['2025-07']['new']);
    }
}
