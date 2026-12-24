<?php

namespace Tests\Feature\Api;

use App\Events\SubscriptionCanceled;
use App\Models\Subscription;
use App\Models\WebhookEvent;
use App\Services\StripeService;
use App\Services\WebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use RuntimeException;
use Stripe\Event as StripeEvent;
use Stripe\Exception\UnexpectedValueException;
use Tests\TestCase;

class StripeWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNING_VALUE = 'test_webhook_signing_value';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.webhook_secret' => self::SIGNING_VALUE]);
        Event::fake([SubscriptionCanceled::class]);
    }

    private function subscriptionDeletedPayload(string $eventId, string $providerSubscriptionId): string
    {
        return json_encode([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'customer.subscription.deleted',
            'data' => [
                'object' => [
                    'id' => $providerSubscriptionId,
                    'object' => 'subscription',
                    'status' => 'canceled',
                ],
            ],
        ]);
    }

    private function postSignedWebhook(string $payload, string $signingValue = self::SIGNING_VALUE): TestResponse
    {
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $signingValue);

        return $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $payload);
    }

    public function test_correctly_signed_event_is_verified_and_processed(): void
    {
        $subscription = Subscription::factory()->create(['provider_subscription_id' => 'sub_signed_1']);

        $response = $this->postSignedWebhook($this->subscriptionDeletedPayload('evt_signed_1', 'sub_signed_1'));

        $response->assertOk()
            ->assertExactJson(['status' => 'processed']);

        $subscription->refresh();
        $this->assertSame('canceled', $subscription->status);
        $this->assertSame('canceled_by_stripe', $subscription->cancel_reason);

        $webhookEvent = WebhookEvent::query()->where('provider_event_id', 'evt_signed_1')->sole();
        $this->assertSame('processed', $webhookEvent->status);
        $this->assertSame('customer.subscription.deleted', $webhookEvent->event_type);

        Event::assertDispatchedTimes(SubscriptionCanceled::class, 1);
    }

    public function test_redelivered_event_is_acknowledged_without_being_processed_twice(): void
    {
        Subscription::factory()->create(['provider_subscription_id' => 'sub_signed_2']);
        $payload = $this->subscriptionDeletedPayload('evt_signed_2', 'sub_signed_2');

        $this->postSignedWebhook($payload)->assertOk();
        $this->postSignedWebhook($payload)
            ->assertOk()
            ->assertExactJson(['status' => 'processed']);

        $this->assertSame(1, WebhookEvent::query()->where('provider_event_id', 'evt_signed_2')->count());
        Event::assertDispatchedTimes(SubscriptionCanceled::class, 1);
    }

    public function test_event_signed_with_the_wrong_secret_is_rejected(): void
    {
        $subscription = Subscription::factory()->create(['provider_subscription_id' => 'sub_signed_3']);

        $response = $this->postSignedWebhook(
            $this->subscriptionDeletedPayload('evt_signed_3', 'sub_signed_3'),
            'some_other_value'
        );

        $response->assertStatus(400)
            ->assertExactJson(['error' => 'Invalid signature']);

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame(0, WebhookEvent::query()->count());
        Event::assertNotDispatched(SubscriptionCanceled::class);
    }

    public function test_unparseable_event_is_rejected_as_a_webhook_error(): void
    {
        $this->mock(StripeService::class, function (MockInterface $mock) {
            $mock->shouldReceive('constructWebhookEvent')
                ->once()
                ->andThrow(new UnexpectedValueException('Invalid payload'));
        });
        $this->mock(WebhookService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('processEvent');
        });

        $response = $this->withHeaders(['Stripe-Signature' => 'signature'])
            ->postJson('/api/webhooks/stripe', []);

        $response->assertStatus(400)
            ->assertExactJson(['error' => 'Webhook error']);
    }

    public function test_processing_failure_is_reported_so_stripe_retries_the_delivery(): void
    {
        $event = StripeEvent::constructFrom(['id' => 'evt_failing_1', 'type' => 'invoice.paid']);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event) {
            $mock->shouldReceive('constructWebhookEvent')
                ->once()
                ->andReturn($event);
        });
        $this->mock(WebhookService::class, function (MockInterface $mock) use ($event) {
            $mock->shouldReceive('processEvent')
                ->once()
                ->with($event)
                ->andThrow(new RuntimeException('Database unavailable'));
        });

        $response = $this->withHeaders(['Stripe-Signature' => 'signature'])
            ->postJson('/api/webhooks/stripe', []);

        $response->assertStatus(500)
            ->assertExactJson(['error' => 'Processing failed']);
    }
}
