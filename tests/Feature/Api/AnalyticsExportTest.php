<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AnalyticsExportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-15 10:00:00'));

        $this->user = User::factory()->create(['name' => 'Report Owner']);
        $this->token = auth('api')->login($this->user);
    }

    private function authHeader(): array
    {
        return ['Authorization' => "Bearer {$this->token}"];
    }

    private function seedSubscriptions(): void
    {
        $plan = Plan::factory()->create([
            'user_id' => $this->user->id,
            'price' => 50.00,
            'interval' => 'monthly',
            'trial_days' => 0,
        ]);

        $subscriptions = Subscription::factory()->count(2)->create([
            'customer_id' => fn () => Customer::factory()->create(['user_id' => $this->user->id])->id,
            'plan_id' => $plan->id,
            'status' => 'active',
        ]);

        Payment::factory()->create([
            'subscription_id' => $subscriptions->first()->id,
            'amount' => 50.00,
            'commission_amount' => 0.50,
        ]);

        $otherOwner = User::factory()->create();
        $otherSubscription = Subscription::factory()->create([
            'customer_id' => Customer::factory()->create(['user_id' => $otherOwner->id])->id,
            'plan_id' => Plan::factory()->create([
                'user_id' => $otherOwner->id,
                'price' => 900.00,
                'interval' => 'monthly',
            ])->id,
        ]);
        Payment::factory()->create(['subscription_id' => $otherSubscription->id, 'amount' => 900.00]);
    }

    /**
     * @return array<string, string>
     */
    private function csvMetrics(string $csv): array
    {
        $rows = array_map('str_getcsv', preg_split('/\R/', trim($csv)));
        $this->assertSame(['metric', 'value'], array_shift($rows));

        return array_column($rows, 1, 0);
    }

    public function test_csv_export_contains_the_owners_dashboard_metrics(): void
    {
        $this->seedSubscriptions();

        $response = $this->withHeaders($this->authHeader())
            ->get('/api/analytics/dashboard/csv');

        $response->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="analytics-report.csv"');
        $this->assertStringStartsWith('text/csv', $response->headers->get('Content-Type'));

        $metrics = $this->csvMetrics($response->getContent());

        $this->assertSame(
            [
                'mrr',
                'arr',
                'active_subscribers',
                'churn_rate',
                'ltv',
                'total_revenue',
                'nrr',
                'expansion_mrr',
                'new_subscribers_this_month',
                'canceled_this_month',
                'total_commission',
                'trial_conversions_rate',
            ],
            array_keys($metrics)
        );
        $this->assertEquals(100.0, (float) $metrics['mrr']);
        $this->assertEquals(1200.0, (float) $metrics['arr']);
        $this->assertSame('2', $metrics['active_subscribers']);
        $this->assertEquals(0.0, (float) $metrics['churn_rate']);
        $this->assertEquals(50.0, (float) $metrics['ltv']);
        $this->assertEquals(50.0, (float) $metrics['total_revenue']);
        $this->assertEquals(100.0, (float) $metrics['nrr']);
        $this->assertEquals(0.0, (float) $metrics['expansion_mrr']);
        $this->assertSame('2', $metrics['new_subscribers_this_month']);
        $this->assertSame('0', $metrics['canceled_this_month']);
        $this->assertEquals(0.5, (float) $metrics['total_commission']);
        $this->assertEquals(0.0, (float) $metrics['trial_conversions_rate']);
    }

    public function test_csv_export_for_an_owner_without_data_is_all_zero(): void
    {
        $response = $this->withHeaders($this->authHeader())
            ->get('/api/analytics/dashboard/csv');

        $response->assertOk();

        $metrics = $this->csvMetrics($response->getContent());

        $this->assertEquals(0.0, (float) $metrics['mrr']);
        $this->assertSame('0', $metrics['active_subscribers']);
        $this->assertEquals(0.0, (float) $metrics['total_revenue']);
        $this->assertEquals(100.0, (float) $metrics['nrr']);
    }

    public function test_pdf_export_returns_a_pdf_document(): void
    {
        $this->seedSubscriptions();

        $response = $this->withHeaders($this->authHeader())
            ->get('/api/analytics/dashboard/pdf');

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename="analytics-report.pdf"');

        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('%%EOF', $response->getContent());
    }

    public function test_exports_require_authentication(): void
    {
        $this->getJson('/api/analytics/dashboard/csv')->assertStatus(401);
        $this->getJson('/api/analytics/dashboard/pdf')->assertStatus(401);
    }
}
