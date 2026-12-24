<?php

namespace Tests\Unit\Models;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_log_records_the_action_against_the_model_and_user(): void
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->create(['user_id' => $user->id]);

        $log = AuditLog::log(
            'customer.updated',
            $customer,
            ['name' => 'Old Name'],
            ['name' => 'New Name'],
            $user->id
        )->fresh();

        $this->assertSame('customer.updated', $log->action);
        $this->assertSame(['name' => 'Old Name'], $log->old_values);
        $this->assertSame(['name' => 'New Name'], $log->new_values);
        $this->assertTrue($log->user->is($user));
        $this->assertTrue($log->auditable->is($customer));
        $this->assertEquals([$log->id], $user->auditLogs->pluck('id')->all());
    }

    public function test_log_without_a_user_or_values_stores_nulls(): void
    {
        $customer = Customer::factory()->create();

        $log = AuditLog::log('customer.deleted', $customer)->fresh();

        $this->assertNull($log->user_id);
        $this->assertNull($log->user);
        $this->assertNull($log->old_values);
        $this->assertNull($log->new_values);
        $this->assertSame(Customer::class, $log->auditable_type);
        $this->assertSame($customer->id, $log->auditable_id);
    }
}
