<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceListTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $token;

    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->token = auth('api')->login($this->user);
        $this->subscription = $this->subscriptionOf($this->user);
    }

    private function authHeader(): array
    {
        return ['Authorization' => "Bearer {$this->token}"];
    }

    private function subscriptionOf(User $owner): Subscription
    {
        return Subscription::factory()->create([
            'customer_id' => Customer::factory()->create(['user_id' => $owner->id])->id,
            'plan_id' => Plan::factory()->create(['user_id' => $owner->id])->id,
        ]);
    }

    private function invoice(string $number, float $amount, string $status, ?Subscription $subscription = null): Invoice
    {
        return Invoice::factory()->create([
            'subscription_id' => ($subscription ?? $this->subscription)->id,
            'payment_id' => null,
            'number' => $number,
            'amount' => $amount,
            'status' => $status,
            'paid_at' => $status === 'paid' ? now() : null,
        ]);
    }

    public function test_can_filter_invoices_by_status(): void
    {
        $this->invoice('INV-202606-0001', 10.00, 'paid');
        $overdue = $this->invoice('INV-202606-0002', 20.00, 'overdue');

        $response = $this->withHeaders($this->authHeader())
            ->getJson('/api/invoices?status=overdue');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $overdue->id)
            ->assertJsonPath('data.0.status', 'overdue');
    }

    public function test_can_sort_invoices_by_amount(): void
    {
        $this->invoice('INV-202606-0001', 30.00, 'paid');
        $this->invoice('INV-202606-0002', 10.00, 'paid');
        $this->invoice('INV-202606-0003', 20.00, 'paid');

        $ascending = $this->withHeaders($this->authHeader())
            ->getJson('/api/invoices?sort_by=amount&sort_dir=asc');
        $descending = $this->withHeaders($this->authHeader())
            ->getJson('/api/invoices?sort_by=amount&sort_dir=desc');

        $ascending->assertOk();
        $this->assertSame(
            ['INV-202606-0002', 'INV-202606-0003', 'INV-202606-0001'],
            array_column($ascending->json('data'), 'number')
        );
        $this->assertSame(
            ['INV-202606-0001', 'INV-202606-0003', 'INV-202606-0002'],
            array_column($descending->json('data'), 'number')
        );
    }

    public function test_list_only_contains_the_owners_invoices_with_customer_and_plan(): void
    {
        $own = $this->invoice('INV-202606-0001', 10.00, 'paid');
        $this->invoice('INV-202606-0002', 99.00, 'paid', $this->subscriptionOf(User::factory()->create()));

        $response = $this->withHeaders($this->authHeader())
            ->getJson('/api/invoices');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id)
            ->assertJsonPath('data.0.subscription.customer.id', $this->subscription->customer_id)
            ->assertJsonPath('data.0.subscription.plan.id', $this->subscription->plan_id);
    }

    public function test_per_page_limits_the_page_size(): void
    {
        $this->invoice('INV-202606-0001', 10.00, 'paid');
        $this->invoice('INV-202606-0002', 20.00, 'paid');
        $this->invoice('INV-202606-0003', 30.00, 'paid');

        $response = $this->withHeaders($this->authHeader())
            ->getJson('/api/invoices?per_page=2&sort_by=number&sort_dir=asc');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('total', 3)
            ->assertJsonPath('per_page', 2)
            ->assertJsonPath('data.0.number', 'INV-202606-0001');
    }
}
