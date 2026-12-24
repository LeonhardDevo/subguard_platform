<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class SubscriptionOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $otherOwner;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->otherOwner = User::factory()->create();
        $this->token = auth('api')->login($this->user);
    }

    private function authHeader(): array
    {
        return ['Authorization' => "Bearer {$this->token}"];
    }

    private function subscriptionOf(User $owner, array $attributes = []): Subscription
    {
        return Subscription::factory()->create($attributes + [
            'customer_id' => Customer::factory()->create(['user_id' => $owner->id])->id,
            'plan_id' => Plan::factory()->create(['user_id' => $owner->id])->id,
        ]);
    }

    private function expectNoStripeCalls(): void
    {
        config(['services.stripe.secret' => 'test_key']);

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('createCustomer');
            $mock->shouldNotReceive('createPrice');
            $mock->shouldNotReceive('createSubscription');
        });
    }

    public function test_cannot_subscribe_another_owners_customer(): void
    {
        $this->expectNoStripeCalls();
        $foreignCustomer = Customer::factory()->create(['user_id' => $this->otherOwner->id]);
        $plan = Plan::factory()->create(['user_id' => $this->user->id, 'trial_days' => 0]);

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/subscriptions', [
                'customer_id' => $foreignCustomer->id,
                'plan_id' => $plan->id,
            ]);

        $response->assertStatus(403);
        $this->assertSame(0, Subscription::query()->count());
        $this->assertNull($foreignCustomer->fresh()->stripe_customer_id);
    }

    public function test_cannot_subscribe_a_customer_to_another_owners_plan(): void
    {
        $this->expectNoStripeCalls();
        $customer = Customer::factory()->create(['user_id' => $this->user->id]);
        $foreignPlan = Plan::factory()->create(['user_id' => $this->otherOwner->id, 'trial_days' => 0]);

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/subscriptions', [
                'customer_id' => $customer->id,
                'plan_id' => $foreignPlan->id,
            ]);

        $response->assertStatus(403);
        $this->assertSame(0, Subscription::query()->count());
        $this->assertNull($foreignPlan->fresh()->stripe_price_id);
    }

    public function test_cannot_subscribe_another_owners_customer_to_their_own_plan(): void
    {
        $this->expectNoStripeCalls();
        $foreignCustomer = Customer::factory()->create(['user_id' => $this->otherOwner->id]);
        $foreignPlan = Plan::factory()->create(['user_id' => $this->otherOwner->id, 'trial_days' => 0]);

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/subscriptions', [
                'customer_id' => $foreignCustomer->id,
                'plan_id' => $foreignPlan->id,
            ]);

        $response->assertStatus(403);
        $this->assertSame(0, Subscription::query()->count());
    }

    public function test_can_view_own_subscription_with_its_relations(): void
    {
        $subscription = $this->subscriptionOf($this->user);
        $payment = Payment::factory()->create(['subscription_id' => $subscription->id]);

        $response = $this->withHeaders($this->authHeader())
            ->getJson("/api/subscriptions/{$subscription->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $subscription->id)
            ->assertJsonPath('data.customer.id', $subscription->customer_id)
            ->assertJsonPath('data.plan.id', $subscription->plan_id)
            ->assertJsonCount(1, 'data.payments')
            ->assertJsonPath('data.payments.0.id', $payment->id);
    }

    public function test_cannot_view_another_owners_subscription(): void
    {
        $subscription = $this->subscriptionOf($this->otherOwner);

        $response = $this->withHeaders($this->authHeader())
            ->getJson("/api/subscriptions/{$subscription->id}");

        $response->assertStatus(403);
    }

    public function test_viewing_a_missing_subscription_returns_404(): void
    {
        $subscription = $this->subscriptionOf($this->user);
        $missingId = $subscription->id + 1000;

        $response = $this->withHeaders($this->authHeader())
            ->getJson("/api/subscriptions/{$missingId}");

        $response->assertStatus(404);
    }

    public function test_cannot_cancel_another_owners_subscription(): void
    {
        $subscription = $this->subscriptionOf($this->otherOwner);

        $response = $this->withHeaders($this->authHeader())
            ->putJson("/api/subscriptions/{$subscription->id}/cancel", ['reason' => 'Not mine']);

        $response->assertStatus(403);

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertNull($subscription->canceled_at);
        $this->assertNull($subscription->cancel_reason);
    }

    public function test_list_never_includes_another_owners_subscriptions(): void
    {
        $own = $this->subscriptionOf($this->user);
        $this->subscriptionOf($this->otherOwner);

        $response = $this->withHeaders($this->authHeader())
            ->getJson('/api/subscriptions');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id);
    }

    public function test_can_filter_subscriptions_by_customer(): void
    {
        $first = $this->subscriptionOf($this->user);
        $this->subscriptionOf($this->user);

        $response = $this->withHeaders($this->authHeader())
            ->getJson("/api/subscriptions?customer_id={$first->customer_id}");

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.0.customer.id', $first->customer_id);
    }

    public function test_cancel_validates_the_reason_length(): void
    {
        $subscription = $this->subscriptionOf($this->user);

        $response = $this->withHeaders($this->authHeader())
            ->putJson("/api/subscriptions/{$subscription->id}/cancel", ['reason' => str_repeat('a', 501)]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);
        $this->assertSame('active', $subscription->fresh()->status);
    }
}
