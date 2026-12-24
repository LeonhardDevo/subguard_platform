<?php

namespace Tests\Feature\Api;

use App\Models\Onboarding;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakesStripeApi;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

class OnboardingTest extends TestCase
{
    use FakesStripeApi;
    use RefreshDatabase;

    private User $user;

    private string $token;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.frontend_url' => 'https://app.example.com']);
        $this->stripe = $this->fakeStripeApi();

        $this->user = User::factory()->create(['email' => 'owner@example.com']);
        $this->token = auth('api')->login($this->user);
    }

    private function authHeader(): array
    {
        return ['Authorization' => "Bearer {$this->token}"];
    }

    private function queueAccountLink(string $url): void
    {
        $this->stripe->respondWith([
            'object' => 'account_link',
            'url' => $url,
            'expires_at' => 1790000000,
        ]);
    }

    public function test_stripe_connect_creates_an_express_account_and_returns_the_onboarding_link(): void
    {
        $this->stripe->respondWith(['id' => 'acct_new_1', 'object' => 'account']);
        $this->queueAccountLink('https://connect.example.test/setup/acct_new_1');

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/onboarding/stripe-connect');

        $onboarding = Onboarding::query()->where('user_id', $this->user->id)->sole();

        $response->assertOk()
            ->assertJsonPath('message', 'Stripe Connect onboarding initiated')
            ->assertJsonPath('data.onboarding_id', $onboarding->id)
            ->assertJsonPath('data.account_link_url', 'https://connect.example.test/setup/acct_new_1')
            ->assertJsonPath('data.expires_at', 1790000000);

        $this->assertSame('pending', $onboarding->status);
        $this->assertSame('acct_new_1', $onboarding->stripe_account_id);
        $this->assertSame('owner@example.com', $onboarding->stripe_account_email);

        $this->assertCount(2, $this->stripe->requests);

        $account = $this->stripe->requests[0];
        $this->assertSame('POST', $account['method']);
        $this->assertSame('/v1/accounts', $account['path']);
        $this->assertSame('express', $account['params']['type']);
        $this->assertSame('owner@example.com', $account['params']['email']);
        $this->assertSame('individual', $account['params']['business_type']);
        $this->assertSame(['user_id' => $this->user->id], $account['params']['metadata']);
        $this->assertEquals(
            ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]],
            $account['params']['capabilities']
        );

        $link = $this->stripe->requests[1];
        $this->assertSame('POST', $link['method']);
        $this->assertSame('/v1/account_links', $link['path']);
        $this->assertSame(
            [
                'account' => 'acct_new_1',
                'refresh_url' => 'https://app.example.com/onboarding?refresh=true',
                'return_url' => 'https://app.example.com/onboarding?account_id=acct_new_1',
                'type' => 'account_onboarding',
            ],
            $link['params']
        );
    }

    public function test_stripe_connect_reuses_the_account_of_an_unfinished_onboarding(): void
    {
        $onboarding = Onboarding::create([
            'user_id' => $this->user->id,
            'status' => 'pending',
            'stripe_account_id' => 'acct_existing_1',
            'stripe_account_email' => 'owner@example.com',
        ]);
        $this->queueAccountLink('https://connect.example.test/setup/acct_existing_1');

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/onboarding/stripe-connect');

        $response->assertOk()
            ->assertJsonPath('data.onboarding_id', $onboarding->id)
            ->assertJsonPath('data.account_link_url', 'https://connect.example.test/setup/acct_existing_1');

        $this->assertCount(1, $this->stripe->requests);
        $this->assertSame('/v1/account_links', $this->stripe->requests[0]['path']);
        $this->assertSame('acct_existing_1', $this->stripe->requests[0]['params']['account']);
        $this->assertSame(1, Onboarding::query()->where('user_id', $this->user->id)->count());
    }

    public function test_complete_marks_the_onboarding_connected_once_details_are_submitted(): void
    {
        $onboarding = Onboarding::create([
            'user_id' => $this->user->id,
            'status' => 'pending',
            'stripe_account_id' => 'acct_existing_2',
        ]);
        $this->stripe->respondWith([
            'id' => 'acct_existing_2',
            'object' => 'account',
            'details_submitted' => true,
            'capabilities' => ['card_payments' => 'active', 'transfers' => 'active'],
        ]);

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/onboarding/complete');

        $response->assertOk()
            ->assertJsonPath('message', 'Onboarding status updated')
            ->assertJsonPath('data.onboarding.id', $onboarding->id)
            ->assertJsonPath('data.onboarding.status', 'stripe_connected')
            ->assertJsonPath('data.onboarding.stripe_onboarding_complete', true)
            ->assertJsonPath('data.onboarding.stripe_capabilities_enabled', true);

        $onboarding->refresh();
        $this->assertSame('stripe_connected', $onboarding->status);
        $this->assertTrue($onboarding->stripe_onboarding_complete);
        $this->assertTrue($onboarding->stripe_capabilities_enabled);

        $this->assertCount(1, $this->stripe->requests);
        $this->assertSame('GET', $this->stripe->requests[0]['method']);
        $this->assertSame('/v1/accounts/acct_existing_2', $this->stripe->requests[0]['path']);
    }

    public function test_complete_keeps_the_onboarding_pending_until_details_are_submitted(): void
    {
        $onboarding = Onboarding::create([
            'user_id' => $this->user->id,
            'status' => 'pending',
            'stripe_account_id' => 'acct_existing_3',
        ]);
        $this->stripe->respondWith([
            'id' => 'acct_existing_3',
            'object' => 'account',
            'details_submitted' => false,
            'capabilities' => ['card_payments' => 'inactive', 'transfers' => 'inactive'],
        ]);

        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/onboarding/complete');

        $response->assertOk()
            ->assertJsonPath('data.onboarding.status', 'pending')
            ->assertJsonPath('data.onboarding.stripe_onboarding_complete', false)
            ->assertJsonPath('data.onboarding.stripe_capabilities_enabled', false);

        $onboarding->refresh();
        $this->assertSame('pending', $onboarding->status);
        $this->assertFalse($onboarding->stripe_onboarding_complete);
        $this->assertFalse($onboarding->stripe_capabilities_enabled);
    }

    public function test_complete_returns_404_when_onboarding_was_never_started(): void
    {
        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/onboarding/complete');

        $response->assertStatus(404);
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_status_is_empty_before_onboarding_starts(): void
    {
        $response = $this->withHeaders($this->authHeader())
            ->getJson('/api/onboarding/status');

        $response->assertOk()
            ->assertJsonPath('data.onboarding', null)
            ->assertJsonPath('data.is_complete', false);
    }

    public function test_status_reports_an_unfinished_onboarding(): void
    {
        $onboarding = Onboarding::create([
            'user_id' => $this->user->id,
            'status' => 'stripe_connected',
            'stripe_account_id' => 'acct_existing_4',
        ]);

        $response = $this->withHeaders($this->authHeader())
            ->getJson('/api/onboarding/status');

        $response->assertOk()
            ->assertJsonPath('data.onboarding.id', $onboarding->id)
            ->assertJsonPath('data.onboarding.status', 'stripe_connected')
            ->assertJsonPath('data.is_complete', false);
    }

    public function test_status_reports_a_completed_onboarding(): void
    {
        Onboarding::create([
            'user_id' => $this->user->id,
            'status' => 'completed',
            'stripe_account_id' => 'acct_existing_5',
        ]);

        $response = $this->withHeaders($this->authHeader())
            ->getJson('/api/onboarding/status');

        $response->assertOk()
            ->assertJsonPath('data.onboarding.status', 'completed')
            ->assertJsonPath('data.is_complete', true);
    }

    public function test_status_only_shows_the_authenticated_owners_onboarding(): void
    {
        Onboarding::create([
            'user_id' => User::factory()->create()->id,
            'status' => 'completed',
            'stripe_account_id' => 'acct_other_owner',
        ]);

        $response = $this->withHeaders($this->authHeader())
            ->getJson('/api/onboarding/status');

        $response->assertOk()
            ->assertJsonPath('data.onboarding', null)
            ->assertJsonPath('data.is_complete', false);
    }

    public function test_onboarding_endpoints_require_authentication(): void
    {
        $this->postJson('/api/onboarding/stripe-connect')->assertStatus(401);
        $this->postJson('/api/onboarding/complete')->assertStatus(401);
        $this->getJson('/api/onboarding/status')->assertStatus(401);

        $this->assertSame([], $this->stripe->requests);
    }
}
