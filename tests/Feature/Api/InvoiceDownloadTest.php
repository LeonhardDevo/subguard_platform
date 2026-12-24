<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InvoiceDownloadTest extends TestCase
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

    private function invoiceFor(User $owner, array $attributes = []): Invoice
    {
        $subscription = Subscription::factory()->create([
            'customer_id' => Customer::factory()->create(['user_id' => $owner->id])->id,
            'plan_id' => Plan::factory()->create(['user_id' => $owner->id])->id,
        ]);

        return Invoice::factory()->create($attributes + [
            'subscription_id' => $subscription->id,
            'payment_id' => null,
            'number' => 'INV-202606-0042',
        ]);
    }

    public function test_download_generates_and_returns_the_invoice_pdf(): void
    {
        $invoice = $this->invoiceFor($this->user);

        $response = $this->withHeaders($this->authHeader())
            ->get("/api/invoices/{$invoice->id}/download");

        $response->assertOk()
            ->assertDownload('INV-202606-0042.pdf');
        $this->assertStringStartsWith('%PDF-', $response->streamedContent());

        $this->assertSame('invoices/INV-202606-0042.pdf', $invoice->fresh()->pdf_path);
        Storage::disk('s3')->assertExists('invoices/INV-202606-0042.pdf');
    }

    public function test_download_serves_the_stored_pdf_when_one_exists(): void
    {
        Storage::disk('s3')->put('invoices/INV-202606-0042.pdf', 'stored invoice bytes');
        $invoice = $this->invoiceFor($this->user, ['pdf_path' => 'invoices/INV-202606-0042.pdf']);

        $response = $this->withHeaders($this->authHeader())
            ->get("/api/invoices/{$invoice->id}/download");

        $response->assertOk()
            ->assertDownload('INV-202606-0042.pdf');
        $this->assertSame('stored invoice bytes', $response->streamedContent());
    }

    public function test_cannot_download_another_owners_invoice(): void
    {
        $invoice = $this->invoiceFor(User::factory()->create());

        $response = $this->withHeaders($this->authHeader())
            ->getJson("/api/invoices/{$invoice->id}/download");

        $response->assertStatus(404)
            ->assertJsonPath('message', 'Invoice not found');

        $this->assertNull($invoice->fresh()->pdf_path);
        Storage::disk('s3')->assertMissing('invoices/INV-202606-0042.pdf');
    }

    public function test_downloading_a_missing_invoice_returns_404(): void
    {
        $invoice = $this->invoiceFor($this->user);
        $missingId = $invoice->id + 1000;

        $this->withHeaders($this->authHeader())
            ->getJson("/api/invoices/{$missingId}/download")
            ->assertStatus(404)
            ->assertJsonPath('message', 'Invoice not found');
    }

    public function test_download_requires_authentication(): void
    {
        $invoice = $this->invoiceFor($this->user);

        $this->getJson("/api/invoices/{$invoice->id}/download")->assertStatus(401);
    }
}
