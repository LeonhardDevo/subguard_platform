<?php

namespace Tests\Unit\Models;

use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_scopes_select_matching_invoices(): void
    {
        $paid = Invoice::factory()->create(['status' => 'paid']);
        $overdue = Invoice::factory()->create(['status' => 'overdue', 'paid_at' => null]);
        Invoice::factory()->create(['status' => 'draft', 'paid_at' => null]);

        $this->assertEquals([$paid->id], Invoice::paid()->pluck('id')->all());
        $this->assertEquals([$overdue->id], Invoice::overdue()->pluck('id')->all());
    }

    public function test_casts_amount_and_dates(): void
    {
        $invoice = Invoice::factory()->create([
            'amount' => 99.9,
            'due_date' => '2026-05-01',
            'paid_at' => '2026-05-02 09:15:00',
        ])->fresh();

        $this->assertSame('99.90', $invoice->amount);
        $this->assertSame('2026-05-01', $invoice->due_date->toDateString());
        $this->assertSame('2026-05-02 09:15:00', $invoice->paid_at->toDateTimeString());
    }
}
