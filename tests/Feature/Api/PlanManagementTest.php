<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PlanService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlanManagementTest extends TestCase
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

    public function test_can_view_own_plan(): void
    {
        $plan = Plan::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Pro',
            'price' => 49.00,
            'interval' => 'yearly',
            'trial_days' => 7,
        ]);

        $response = $this->withHeaders($this->authHeader())
            ->getJson("/api/plans/{$plan->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $plan->id)
            ->assertJsonPath('data.name', 'Pro')
            ->assertJsonPath('data.price', '49.00')
            ->assertJsonPath('data.interval', 'yearly')
            ->assertJsonPath('data.trial_days', 7);
    }

    public function test_can_filter_plans_by_active_state(): void
    {
        $active = Plan::factory()->create(['user_id' => $this->user->id]);
        $inactive = Plan::factory()->inactive()->create(['user_id' => $this->user->id]);

        $this->withHeaders($this->authHeader())
            ->getJson('/api/plans?is_active=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $active->id);

        $this->withHeaders($this->authHeader())
            ->getJson('/api/plans?is_active=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inactive->id);
    }

    public function test_can_search_plans_by_part_of_the_name_in_any_letter_case(): void
    {
        $pro = Plan::factory()->create(['user_id' => $this->user->id, 'name' => 'Pro Monthly']);
        $proYearly = Plan::factory()->create(['user_id' => $this->user->id, 'name' => 'PRO yearly']);
        Plan::factory()->create(['user_id' => $this->user->id, 'name' => 'Starter']);
        Plan::factory()->create(['name' => 'Pro of another owner']);

        $response = $this->withHeaders($this->authHeader())
            ->getJson('/api/plans?search=pro&sort_by=id&sort_dir=asc');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $pro->id)
            ->assertJsonPath('data.1.id', $proYearly->id);

        $this->withHeaders($this->authHeader())
            ->getJson('/api/plans?search=enterprise')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_plan_with_active_subscriptions_cannot_be_deleted(): void
    {
        $plan = Plan::factory()->create(['user_id' => $this->user->id]);
        Subscription::factory()->create([
            'customer_id' => Customer::factory()->create(['user_id' => $this->user->id])->id,
            'plan_id' => $plan->id,
            'status' => 'active',
        ]);

        $response = $this->withHeaders($this->authHeader())
            ->deleteJson("/api/plans/{$plan->id}");

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Cannot delete a plan with active subscriptions');
        $this->assertDatabaseHas('plans', ['id' => $plan->id]);
    }

    public static function inactiveSubscriptionStatuses(): array
    {
        return [
            'canceled' => ['canceled'],
            'past due' => ['past_due'],
            'trialing' => ['trialing'],
        ];
    }

    #[DataProvider('inactiveSubscriptionStatuses')]
    public function test_plan_with_other_subscriptions_is_refused_without_database_error_text(string $status): void
    {
        $plan = Plan::factory()->create(['user_id' => $this->user->id]);
        Subscription::factory()->create([
            'customer_id' => Customer::factory()->create(['user_id' => $this->user->id])->id,
            'plan_id' => $plan->id,
            'status' => $status,
        ]);

        $response = $this->withHeaders($this->authHeader())
            ->deleteJson("/api/plans/{$plan->id}");

        $response->assertStatus(422)
            ->assertExactJson(['message' => 'Cannot delete a plan that has subscriptions']);
        $this->assertDatabaseHas('plans', ['id' => $plan->id]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'plan.deleted']);
    }

    public function test_unexpected_database_error_on_delete_is_not_shown_to_the_client(): void
    {
        config(['app.debug' => false]);
        $plan = Plan::factory()->create(['user_id' => $this->user->id]);

        $this->mock(PlanService::class, function (MockInterface $mock) {
            $mock->shouldReceive('delete')
                ->once()
                ->andThrow(new QueryException(
                    'pgsql',
                    'delete from "plans" where "id" = ?',
                    [1],
                    new PDOException('SQLSTATE[08006] could not connect to server')
                ));
        });

        $response = $this->withHeaders($this->authHeader())
            ->deleteJson("/api/plans/{$plan->id}");

        $response->assertStatus(500)
            ->assertExactJson(['message' => 'Server Error']);
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertStringNotContainsString('delete from', $response->getContent());
    }

    public function test_cannot_delete_another_owners_plan(): void
    {
        $foreignPlan = Plan::factory()->create();

        $this->withHeaders($this->authHeader())
            ->deleteJson("/api/plans/{$foreignPlan->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('plans', ['id' => $foreignPlan->id]);
    }
}
