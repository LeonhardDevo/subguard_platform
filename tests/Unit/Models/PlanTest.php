<?php

namespace Tests\Unit\Models;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_scope_excludes_inactive_plans(): void
    {
        $active = Plan::factory()->create();
        Plan::factory()->inactive()->create();

        $this->assertEquals([$active->id], Plan::active()->pluck('id')->all());
    }

    public function test_for_user_scope_limits_plans_to_one_owner(): void
    {
        $owner = User::factory()->create();
        $own = Plan::factory()->create(['user_id' => $owner->id]);
        Plan::factory()->create();

        $this->assertEquals([$own->id], Plan::forUser($owner->id)->pluck('id')->all());
        $this->assertEquals([$own->id], $owner->plans->pluck('id')->all());
        $this->assertTrue($own->user->is($owner));
    }

    public function test_formatted_price_combines_currency_and_amount(): void
    {
        $plan = new Plan(['currency' => 'usd', 'price' => 1234.5]);

        $this->assertSame('USD 1,234.50', $plan->formatted_price);
    }

    public function test_subscriptions_relationship_and_casts(): void
    {
        $plan = Plan::factory()->create([
            'price' => 19,
            'trial_days' => '14',
            'is_active' => 1,
            'features' => ['Priority support', 'API access'],
        ]);
        $subscription = Subscription::factory()->create(['plan_id' => $plan->id]);

        $plan = $plan->fresh();

        $this->assertEquals([$subscription->id], $plan->subscriptions->pluck('id')->all());
        $this->assertSame('19.00', $plan->price);
        $this->assertSame(14, $plan->trial_days);
        $this->assertTrue($plan->is_active);
        $this->assertSame(['Priority support', 'API access'], $plan->features);
    }
}
