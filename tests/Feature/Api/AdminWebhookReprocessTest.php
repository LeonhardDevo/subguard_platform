<?php

namespace Tests\Feature\Api;

use App\Events\SubscriptionCanceled;
use App\Models\AuditLog;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\WebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class AdminWebhookReprocessTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->adminToken = auth('api')->login($this->admin);
    }

    private function authHeader(): array
    {
        return ['Authorization' => "Bearer {$this->adminToken}"];
    }

    private function webhookEvent(string $id, string $type, string $status, array $attributes = []): WebhookEvent
    {
        return WebhookEvent::create($attributes + [
            'provider' => 'stripe',
            'provider_event_id' => $id,
            'event_type' => $type,
            'payload' => ['id' => $id, 'object' => 'event', 'type' => $type],
            'status' => $status,
        ]);
    }

    public function test_admin_can_filter_webhook_events_by_type(): void
    {
        $this->webhookEvent('evt_paid_1', 'invoice.paid', 'processed');
        $this->webhookEvent('evt_failed_1', 'invoice.payment_failed', 'processed');

        $response = $this->withHeaders($this->authHeader())
            ->getJson('/api/admin/webhooks?event_type=invoice.payment_failed');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.provider_event_id', 'evt_failed_1');
    }

    public function test_admin_can_search_webhook_events(): void
    {
        $this->webhookEvent('evt_alpha_1', 'invoice.paid', 'processed');
        $this->webhookEvent('evt_beta_1', 'customer.subscription.deleted', 'processed');
        $this->webhookEvent('evt_gamma_1', 'invoice.paid', 'failed', ['error' => 'Card network timeout']);

        $this->withHeaders($this->authHeader())
            ->getJson('/api/admin/webhooks?search=evt_alpha')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.provider_event_id', 'evt_alpha_1');

        $this->withHeaders($this->authHeader())
            ->getJson('/api/admin/webhooks?search=subscription.deleted')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.provider_event_id', 'evt_beta_1');

        $this->withHeaders($this->authHeader())
            ->getJson('/api/admin/webhooks?search=network+timeout')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.provider_event_id', 'evt_gamma_1');
    }

    public function test_admin_can_page_through_webhook_events(): void
    {
        $this->webhookEvent('evt_page_1', 'invoice.paid', 'processed');
        $this->webhookEvent('evt_page_2', 'invoice.paid', 'processed');
        $this->webhookEvent('evt_page_3', 'invoice.paid', 'processed');

        $response = $this->withHeaders($this->authHeader())
            ->getJson('/api/admin/webhooks?per_page=2');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('per_page', 2)
            ->assertJsonPath('total', 3);
    }

    public function test_reprocessing_a_failed_event_runs_it_through_the_webhook_service(): void
    {
        Event::fake([SubscriptionCanceled::class]);
        $subscription = Subscription::factory()->create(['provider_subscription_id' => 'sub_reprocess_1']);
        $event = $this->webhookEvent('evt_reprocess_1', 'customer.subscription.deleted', 'failed', [
            'payload' => [
                'id' => 'evt_reprocess_1',
                'object' => 'event',
                'type' => 'customer.subscription.deleted',
                'data' => ['object' => ['id' => 'sub_reprocess_1', 'object' => 'subscription']],
            ],
            'error' => 'Previous failure',
            'attempts' => 1,
        ]);

        $response = $this->withHeaders($this->authHeader())
            ->postJson("/api/admin/webhooks/{$event->id}/reprocess");

        $response->assertOk()
            ->assertJsonPath('message', 'Webhook event re-processed successfully.')
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.error', null);

        $this->assertSame('canceled', $subscription->fresh()->status);
        $this->assertSame('canceled_by_stripe', $subscription->fresh()->cancel_reason);
        $this->assertSame(1, WebhookEvent::query()->where('provider_event_id', 'evt_reprocess_1')->count());
        Event::assertDispatchedTimes(SubscriptionCanceled::class, 1);

        $audit = AuditLog::query()->where('action', 'admin.webhook.reprocessed')->sole();
        $this->assertSame($this->admin->id, $audit->user_id);
        $this->assertSame($event->id, $audit->auditable_id);
        $this->assertSame(
            [
                'admin_id' => $this->admin->id,
                'event_type' => 'customer.subscription.deleted',
                'provider_event_id' => 'evt_reprocess_1',
            ],
            $audit->new_values
        );
    }

    public function test_failed_reprocessing_marks_the_event_failed_and_hides_the_cause(): void
    {
        $event = $this->webhookEvent('evt_reprocess_2', 'invoice.paid', 'failed', [
            'error' => 'Previous failure',
            'attempts' => 1,
        ]);

        $this->mock(WebhookService::class, function (MockInterface $mock) {
            $mock->shouldReceive('processEvent')
                ->once()
                ->andThrow(new RuntimeException('Connection refused by db-primary'));
        });

        $response = $this->withHeaders($this->authHeader())
            ->postJson("/api/admin/webhooks/{$event->id}/reprocess");

        $response->assertStatus(500)
            ->assertExactJson([
                'message' => 'Failed to re-process webhook event.',
                'error' => 'Reprocess failed',
            ]);

        $event->refresh();
        $this->assertSame('failed', $event->status);
        $this->assertSame('Connection refused by db-primary', $event->error);
        $this->assertSame(2, $event->attempts);

        $audit = AuditLog::query()->where('action', 'admin.webhook.reprocess_failed')->sole();
        $this->assertSame($this->admin->id, $audit->user_id);
        $this->assertSame(['admin_id' => $this->admin->id, 'error' => 'Reprocess failed'], $audit->new_values);
    }

    public function test_reprocessing_an_unknown_event_returns_404(): void
    {
        $event = $this->webhookEvent('evt_reprocess_3', 'invoice.paid', 'failed');
        $missingId = $event->id + 1000;

        $this->withHeaders($this->authHeader())
            ->postJson("/api/admin/webhooks/{$missingId}/reprocess")
            ->assertStatus(404);
    }

    public function test_owner_cannot_reprocess_webhook_events(): void
    {
        $event = $this->webhookEvent('evt_reprocess_4', 'invoice.paid', 'failed');
        $owner = User::factory()->create(['role' => 'owner']);
        $token = auth('api')->login($owner);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/admin/webhooks/{$event->id}/reprocess")
            ->assertStatus(403);

        $this->assertSame('failed', $event->fresh()->status);
    }
}
