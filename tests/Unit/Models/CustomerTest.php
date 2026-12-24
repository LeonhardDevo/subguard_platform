<?php

namespace Tests\Unit\Models;

use App\Models\Customer;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_scopes_select_matching_customers(): void
    {
        $active = Customer::factory()->active()->create();
        $blocked = Customer::factory()->blocked()->create();
        Customer::factory()->create(['status' => 'inactive']);

        $this->assertEquals([$active->id], Customer::active()->pluck('id')->all());
        $this->assertEquals([$blocked->id], Customer::blocked()->pluck('id')->all());
    }

    public function test_for_user_scope_limits_customers_to_one_owner(): void
    {
        $owner = User::factory()->create();
        $own = Customer::factory()->count(2)->create(['user_id' => $owner->id]);
        Customer::factory()->create();

        $this->assertEqualsCanonicalizing(
            $own->pluck('id')->all(),
            Customer::forUser($owner->id)->pluck('id')->all()
        );
        $this->assertEqualsCanonicalizing($own->pluck('id')->all(), $owner->customers->pluck('id')->all());
    }

    public function test_active_subscription_returns_the_active_one(): void
    {
        $customer = Customer::factory()->create();
        Subscription::factory()->canceled()->create(['customer_id' => $customer->id]);
        $active = Subscription::factory()->create(['customer_id' => $customer->id]);

        $this->assertTrue($customer->activeSubscription()->is($active));
        $this->assertTrue($customer->user->is(User::query()->findOrFail($customer->user_id)));
    }

    public function test_active_subscription_is_null_without_an_active_one(): void
    {
        $customer = Customer::factory()->create();
        Subscription::factory()->canceled()->create(['customer_id' => $customer->id]);
        Subscription::factory()->trialing()->create(['customer_id' => $customer->id]);

        $this->assertNull($customer->activeSubscription());
    }
}
