<?php

namespace Tests\Feature\Api;

use App\Models\Plan;
use App\Models\User;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Stripe\BillingPortal\Session as PortalSession;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\Customer as StripeCustomer;
use Stripe\Price as StripePrice;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create([
            'name' => 'Owner Name',
            'email' => 'owner@example.com',
        ]);
        $this->token = auth('api')->login($this->user);
    }

    private function authHeader(): array
    {
        return ['Authorization' => "Bearer {$this->token}"];
    }

    private function checkoutPayload(Plan $plan): array
    {
        return [
            'plan_id' => $plan->id,
            'success_url' => 'https://app.example.com/checkout/success',
            'cancel_url' => 'https://app.example.com/checkout/cancel',
        ];
    }

    private function expectNoStripeCalls(): void
    {
        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('createCustomer');
            $mock->shouldNotReceive('createPrice');
            $mock->shouldNotReceive('createCheckoutSession');
            $mock->shouldNotReceive('createCustomerPortalSession');
        });
    }

    public function test_checkout_creates_the_stripe_customer_and_price_before_the_session(): void
    {
        $plan = Plan::factory()->create(['user_id' => $this->user->id]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($plan) {
            $mock->shouldReceive('createCustomer')
                ->once()
                ->with([
                    'name' => 'Owner Name',
                    'email' => 'owner@example.com',
                    'metadata' => ['user_id' => $this->user->id],
                ])
                ->andReturn(StripeCustomer::constructFrom(['id' => 'cus_checkout_1']));
            $mock->shouldReceive('createPrice')
                ->once()
                ->with(Mockery::on(fn (Plan $argument) => $argument->is($plan)))
                ->andReturn(StripePrice::constructFrom(['id' => 'price_checkout_1']));
            $mock->shouldReceive('createCheckoutSession')
                ->once()
                ->with(
                    'cus_checkout_1',
                    'price_checkout_1',
                    'https://app.example.com/checkout/success',
                    'https://app.example.com/checkout/cancel',
                    ['user_id' => $this->user->id, 'plan_id' => $plan->id]
                )
                ->andReturn(CheckoutSession::constructFrom([
                    'id' => 'cs_test_1',
                    'url' => 'https://checkout.example.test/pay/cs_test_1',
                ]));
        });

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/checkout/subscription', $this->checkoutPayload($plan));

        $response->assertOk()
            ->assertJsonPath('message', 'Checkout session created')
            ->assertJsonPath('data.session_id', 'cs_test_1')
            ->assertJsonPath('data.url', 'https://checkout.example.test/pay/cs_test_1');

        $this->assertSame('cus_checkout_1', $this->user->fresh()->stripe_customer_id);
        $this->assertSame('price_checkout_1', $plan->fresh()->stripe_price_id);
    }

    public function test_checkout_reuses_existing_stripe_identifiers(): void
    {
        $this->user->update(['stripe_customer_id' => 'cus_existing_1']);
        $plan = Plan::factory()->create([
            'user_id' => $this->user->id,
            'stripe_price_id' => 'price_existing_1',
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($plan) {
            $mock->shouldNotReceive('createCustomer');
            $mock->shouldNotReceive('createPrice');
            $mock->shouldReceive('createCheckoutSession')
                ->once()
                ->with(
                    'cus_existing_1',
                    'price_existing_1',
                    'https://app.example.com/checkout/success',
                    'https://app.example.com/checkout/cancel',
                    ['user_id' => $this->user->id, 'plan_id' => $plan->id]
                )
                ->andReturn(CheckoutSession::constructFrom([
                    'id' => 'cs_test_2',
                    'url' => 'https://checkout.example.test/pay/cs_test_2',
                ]));
        });

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/checkout/subscription', $this->checkoutPayload($plan));

        $response->assertOk()
            ->assertJsonPath('data.session_id', 'cs_test_2');
    }

    public function test_checkout_is_forbidden_for_another_owners_plan(): void
    {
        $this->expectNoStripeCalls();
        $foreignPlan = Plan::factory()->create(['user_id' => User::factory()->create()->id]);

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/checkout/subscription', $this->checkoutPayload($foreignPlan));

        $response->assertStatus(403);
        $this->assertNull($this->user->fresh()->stripe_customer_id);
        $this->assertNull($foreignPlan->fresh()->stripe_price_id);
    }

    public function test_checkout_validates_its_input(): void
    {
        $this->expectNoStripeCalls();
        $plan = Plan::factory()->create(['user_id' => $this->user->id]);

        $this->withHeaders($this->authHeader())
            ->postJson('/api/checkout/subscription', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['plan_id', 'success_url', 'cancel_url']);

        $this->withHeaders($this->authHeader())
            ->postJson('/api/checkout/subscription', [
                'plan_id' => $plan->id + 1000,
                'success_url' => 'not-a-url',
                'cancel_url' => 'https://app.example.com/checkout/cancel',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['plan_id', 'success_url'])
            ->assertJsonMissingValidationErrors(['cancel_url']);
    }

    public function test_checkout_requires_authentication(): void
    {
        $plan = Plan::factory()->create(['user_id' => $this->user->id]);

        $this->postJson('/api/checkout/subscription', $this->checkoutPayload($plan))
            ->assertStatus(401);

        $this->postJson('/api/checkout/portal', ['return_url' => 'https://app.example.com/account'])
            ->assertStatus(401);
    }

    public function test_portal_validates_the_return_url(): void
    {
        $this->expectNoStripeCalls();

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/checkout/portal', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['return_url']);
    }

    public function test_portal_requires_a_stripe_customer(): void
    {
        $this->expectNoStripeCalls();

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/checkout/portal', ['return_url' => 'https://app.example.com/account']);

        $response->assertStatus(400)
            ->assertJsonPath('message', 'No Stripe customer found');
    }

    public function test_portal_returns_the_customer_portal_url(): void
    {
        $this->user->update(['stripe_customer_id' => 'cus_existing_2']);

        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldReceive('createCustomerPortalSession')
                ->once()
                ->with('cus_existing_2', 'https://app.example.com/account')
                ->andReturn(PortalSession::constructFrom([
                    'id' => 'bps_test_1',
                    'url' => 'https://billing.example.test/session/bps_test_1',
                ]));
        });

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/checkout/portal', ['return_url' => 'https://app.example.com/account']);

        $response->assertOk()
            ->assertJsonPath('message', 'Customer portal session created')
            ->assertJsonPath('data.url', 'https://billing.example.test/session/bps_test_1');
    }
}
