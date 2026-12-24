<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerDetailsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->token = auth('api')->login($this->user);
    }

    private function authHeader(): array
    {
        return ['Authorization' => "Bearer {$this->token}"];
    }

    public function test_can_view_own_customer_with_subscriptions_and_plans(): void
    {
        $customer = Customer::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Jane Roe',
            'email' => 'jane.roe@example.com',
        ]);
        $plan = Plan::factory()->create(['user_id' => $this->user->id, 'name' => 'Pro']);
        $subscription = Subscription::factory()->create([
            'customer_id' => $customer->id,
            'plan_id' => $plan->id,
        ]);

        $response = $this->withHeaders($this->authHeader())
            ->getJson("/api/customers/{$customer->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $customer->id)
            ->assertJsonPath('data.name', 'Jane Roe')
            ->assertJsonPath('data.email', 'jane.roe@example.com')
            ->assertJsonCount(1, 'data.subscriptions')
            ->assertJsonPath('data.subscriptions.0.id', $subscription->id)
            ->assertJsonPath('data.subscriptions.0.plan.id', $plan->id)
            ->assertJsonPath('data.subscriptions.0.plan.name', 'Pro');
    }

    public function test_customer_without_subscriptions_has_an_empty_list(): void
    {
        $customer = Customer::factory()->create(['user_id' => $this->user->id]);

        $this->withHeaders($this->authHeader())
            ->getJson("/api/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.subscriptions', []);
    }

    public function test_viewing_a_missing_customer_returns_404(): void
    {
        $customer = Customer::factory()->create(['user_id' => $this->user->id]);
        $missingId = $customer->id + 1000;

        $this->withHeaders($this->authHeader())
            ->getJson("/api/customers/{$missingId}")
            ->assertStatus(404);
    }

    public function test_changes_to_a_customer_are_recorded_in_the_audit_log(): void
    {
        $customer = Customer::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Old Name',
            'email' => 'jane.roe@example.com',
        ]);

        $this->withHeaders($this->authHeader())
            ->putJson("/api/customers/{$customer->id}", [
                'name' => 'New Name',
                'email' => 'jane.roe@example.com',
            ])
            ->assertOk();

        $log = $this->user->auditLogs()->where('action', 'customer.updated')->sole();
        $this->assertSame('Old Name', $log->old_values['name']);
        $this->assertSame('New Name', $log->new_values['name']);
        $this->assertTrue($log->auditable->is($customer));
    }
}
