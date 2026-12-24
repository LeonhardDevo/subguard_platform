<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_check_reports_every_service_as_up(): void
    {
        $this->freezeTime();
        Storage::fake('local');

        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertExactJson([
                'status' => 'healthy',
                'timestamp' => now()->toISOString(),
                'services' => [
                    'database' => ['status' => 'up'],
                    'cache' => ['status' => 'up'],
                    'storage' => ['status' => 'up'],
                ],
            ]);

        Storage::disk('local')->assertMissing('health_check.tmp');
    }

    public function test_health_check_is_public(): void
    {
        Storage::fake('local');

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'healthy');
    }

    public function test_health_check_is_degraded_when_storage_is_unavailable(): void
    {
        Storage::shouldReceive('disk')
            ->with('local')
            ->andThrow(new RuntimeException('Disk is read-only'));

        $response = $this->getJson('/api/health');

        $response->assertStatus(503)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('services.database.status', 'up')
            ->assertJsonPath('services.cache.status', 'up')
            ->assertJsonPath('services.storage.status', 'down')
            ->assertJsonPath('services.storage.error', 'Disk is read-only');
    }
}
