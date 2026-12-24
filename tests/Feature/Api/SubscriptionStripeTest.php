<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Stripe\BillingPortal\Session as PortalSession;
use Stripe\Customer as StripeCustomer;
use Stripe\Price as StripePrice;
use Stripe\Subscription as StripeSubscription;
use Tests\TestCase;

class SubscriptionStripeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'test_key']);

        $this->user = User::factory()->create();
        $this->token = auth('api')->login($this->user);
    }

    private function authHeader(): array
    {
        return ['Authorization' => "Bearer {$this->token}"];
    }

    public function test_creating_a_subscription_provisions_the_customer_price_and_subscription_in_stripe(): void
    {
        $customer = Customer::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Jane Roe',
            'email' => 'jane.roe@example.com',
        ]);
        $plan = Plan::factory()->create(['user_id' => $this->user->id, 'trial_days' => 14]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($plan) {
            $mock->shouldReceive('createCustomer')
                ->once()
                ->with(['name' => 'Jane Roe', 'email' => 'jane.roe@example.com'])
                ->andReturn(StripeCustomer::constructFrom(['id' => 'cus_created_1']));
            $mock->shouldReceive('createPrice')
                ->once()
                ->with(Mockery::on(fn (Plan $argument) => $argument->is($plan)))
                ->andReturn(StripePrice::constructFrom(['id' => 'price_created_1']));
            $mock->shouldReceive('createSubscription')
                ->once()
                ->with('cus_created_1', 'price_created_1', 14)
                ->andReturn(StripeSubscription::constructFrom(['id' => 'sub_created_1']));
        });

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/subscriptions', [
                'customer_id' => $customer->id,
                'plan_id' => $plan->id,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'trialing')
            ->assertJsonPath('data.provider_subscription_id', 'sub_created_1');

        $this->assertSame('cus_created_1', $customer->fresh()->stripe_customer_id);
        $this->assertSame('price_created_1', $plan->fresh()->stripe_price_id);
        $this->assertDatabaseHas('subscriptions', [
            'customer_id' => $customer->id,
            'plan_id' => $plan->id,
            'provider_subscription_id' => 'sub_created_1',
            'status' => 'trialing',
        ]);
    }

    public function test_creating_a_subscription_reuses_existing_stripe_identifiers(): void
    {
        $customer = Customer::factory()->create([
            'user_id' => $this->user->id,
            'stripe_customer_id' => 'cus_existing_1',
        ]);
        $plan = Plan::factory()->create([
            'user_id' => $this->user->id,
            'trial_days' => 0,
            'stripe_price_id' => 'price_existing_1',
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('createCustomer');
            $mock->shouldNotReceive('createPrice');
            $mock->shouldReceive('createSubscription')
                ->once()
                ->with('cus_existing_1', 'price_existing_1', 0)
                ->andReturn(StripeSubscription::constructFrom(['id' => 'sub_created_2']));
        });

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/subscriptions', [
                'customer_id' => $customer->id,
                'plan_id' => $plan->id,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.provider_subscription_id', 'sub_created_2');
    }

    public function test_stripe_failure_is_reported_and_no_subscription_is_stored(): void
    {
        $customer = Customer::factory()->create([
            'user_id' => $this->user->id,
            'stripe_customer_id' => 'cus_existing_2',
        ]);
        $plan = Plan::factory()->create([
            'user_id' => $this->user->id,
            'stripe_price_id' => 'price_existing_2',
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldReceive('createSubscription')
                ->once()
                ->andThrow(new RuntimeException('No such price'));
        });

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/subscriptions', [
                'customer_id' => $customer->id,
                'plan_id' => $plan->id,
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Failed to create Stripe subscription: No such price');
        $this->assertSame(0, Subscription::query()->count());
    }

    public function test_canceling_a_subscription_cancels_it_in_stripe(): void
    {
        $this->freezeSecond();
        $subscription = Subscription::factory()->create([
            'customer_id' => Customer::factory()->create(['user_id' => $this->user->id])->id,
            'plan_id' => Plan::factory()->create(['user_id' => $this->user->id])->id,
            'provider_subscription_id' => 'sub_to_cancel_1',
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldReceive('cancelSubscription')
                ->once()
                ->with('sub_to_cancel_1')
                ->andReturn(StripeSubscription::constructFrom(['id' => 'sub_to_cancel_1', 'status' => 'canceled']));
        });

        $response = $this->withHeaders($this->authHeader())
            ->putJson("/api/subscriptions/{$subscription->id}/cancel", ['reason' => 'Switching provider']);

        $response->assertOk()
            ->assertJsonPath('data.status', 'canceled')
            ->assertJsonPath('data.cancel_reason', 'Switching provider');

        $subscription->refresh();
        $this->assertSame('canceled', $subscription->status);
        $this->assertTrue(now()->equalTo($subscription->canceled_at));
    }

    public function test_canceling_a_subscription_without_a_provider_id_does_not_contact_stripe(): void
    {
        $subscription = Subscription::factory()->create([
            'customer_id' => Customer::factory()->create(['user_id' => $this->user->id])->id,
            'plan_id' => Plan::factory()->create(['user_id' => $this->user->id])->id,
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('cancelSubscription');
        });

        $response = $this->withHeaders($this->authHeader())
            ->putJson("/api/subscriptions/{$subscription->id}/cancel");

        $response->assertOk()
            ->assertJsonPath('data.status', 'canceled')
            ->assertJsonPath('data.cancel_reason', null);
    }

    public function test_portal_session_requires_a_valid_return_url(): void
    {
        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/subscriptions/portal', ['return_url' => 'not-a-url']);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['return_url']);
    }

    public function test_portal_session_requires_a_linked_stripe_customer(): void
    {
        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('createBillingPortalSession');
        });

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/subscriptions/portal', ['return_url' => 'https://app.example.com/billing']);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'No Stripe customer account linked to your account.');
    }

    public function test_portal_session_returns_the_stripe_portal_url(): void
    {
        $this->user->update(['stripe_customer_id' => 'cus_owner_1']);

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldReceive('createBillingPortalSession')
                ->once()
                ->with('cus_owner_1', 'https://app.example.com/billing')
                ->andReturn(PortalSession::constructFrom([
                    'id' => 'bps_test_1',
                    'url' => 'https://billing.example.test/session/bps_test_1',
                ]));
        });

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/subscriptions/portal', ['return_url' => 'https://app.example.com/billing']);

        $response->assertOk()
            ->assertJsonPath('message', 'Portal session created.')
            ->assertJsonPath('data.url', 'https://billing.example.test/session/bps_test_1');
    }

    public function test_portal_session_hides_stripe_errors_from_the_client(): void
    {
        $this->user->update(['stripe_customer_id' => 'cus_owner_2']);

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldReceive('createBillingPortalSession')
                ->once()
                ->andThrow(new RuntimeException('No such customer: cus_owner_2'));
        });

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/subscriptions/portal', ['return_url' => 'https://app.example.com/billing']);

        $response->assertStatus(500)
            ->assertJsonPath('message', 'Unable to launch billing portal. Please try again later.');
        $this->assertStringNotContainsString('cus_owner_2', $response->getContent());
    }
}
