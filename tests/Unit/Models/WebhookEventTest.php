<?php

namespace Tests\Unit\Models;

use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebhookEventTest extends TestCase
{
    use RefreshDatabase;

    private function event(string $id, string $status, int $attempts = 0): WebhookEvent
    {
        return WebhookEvent::create([
            'provider' => 'stripe',
            'provider_event_id' => $id,
            'event_type' => 'invoice.paid',
            'payload' => ['id' => $id, 'type' => 'invoice.paid'],
            'status' => $status,
            'attempts' => $attempts,
        ]);
    }

    public function test_status_scopes_select_matching_events(): void
    {
        $processed = $this->event('evt_processed', 'processed');
        $failed = $this->event('evt_failed', 'failed');
        $this->event('evt_received', 'received');

        $this->assertEquals([$processed->id], WebhookEvent::processed()->pluck('id')->all());
        $this->assertEquals([$failed->id], WebhookEvent::failed()->pluck('id')->all());
    }

    public function test_mark_processed_records_the_processing_time(): void
    {
        $this->freezeSecond();
        $event = $this->event('evt_processing', 'processing');

        $event->markProcessed();

        $event = $event->fresh();
        $this->assertSame('processed', $event->status);
        $this->assertTrue(now()->equalTo($event->processed_at));
    }

    public function test_mark_failed_stores_the_error_and_counts_the_attempt(): void
    {
        $event = $this->event('evt_failing', 'processing', 2);

        $event->markFailed('Subscription lookup failed');

        $event = $event->fresh();
        $this->assertSame('failed', $event->status);
        $this->assertSame('Subscription lookup failed', $event->error);
        $this->assertSame(3, $event->attempts);
        $this->assertNull($event->processed_at);
    }

    public function test_payload_is_cast_to_an_array(): void
    {
        $event = $this->event('evt_payload', 'received')->fresh();

        $this->assertSame(['id' => 'evt_payload', 'type' => 'invoice.paid'], $event->payload);
    }
}
