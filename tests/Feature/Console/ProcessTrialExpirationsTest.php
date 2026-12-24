<?php

namespace Tests\Feature\Console;

use App\Events\SubscriptionCanceled;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ProcessTrialExpirationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Event::fake([SubscriptionCanceled::class]);
    }

    public function test_expired_trial_without_a_payment_method_is_canceled(): void
    {
        $subscription = Subscription::factory()->trialing()->create([
            'next_billing_date' => now()->subDays(2),
        ]);

        $this->artisan('subscriptions:process-trial-expirations')
            ->expectsOutput('Processed 1 trial expirations.')
            ->assertExitCode(0);

        $subscription->refresh();
        $this->assertSame('canceled', $subscription->status);
        $this->assertSame('trial_expired_no_payment', $subscription->cancel_reason);
        $this->assertTrue(now()->equalTo($subscription->canceled_at));

        Event::assertDispatchedTimes(SubscriptionCanceled::class, 1);
        Event::assertDispatched(
            SubscriptionCanceled::class,
            fn (SubscriptionCanceled $event) => $event->subscription->is($subscription)
        );
    }

    public function test_expired_trial_with_a_provider_subscription_becomes_active(): void
    {
        $subscription = Subscription::factory()->trialing()->create([
            'next_billing_date' => now()->subDays(2),
            'provider_subscription_id' => 'sub_trial_paid',
        ]);

        $this->artisan('subscriptions:process-trial-expirations')
            ->expectsOutput('Processed 1 trial expirations.')
            ->assertExitCode(0);

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertNull($subscription->canceled_at);
        $this->assertNull($subscription->cancel_reason);

        Event::assertNotDispatched(SubscriptionCanceled::class);
    }

    public function test_running_trials_and_other_subscriptions_are_left_alone(): void
    {
        $runningTrial = Subscription::factory()->trialing()->create([
            'next_billing_date' => now()->addDays(5),
        ]);
        $active = Subscription::factory()->create([
            'next_billing_date' => now()->subDays(2),
        ]);
        $pastDue = Subscription::factory()->pastDue()->create([
            'next_billing_date' => now()->subDays(2),
        ]);

        $this->artisan('subscriptions:process-trial-expirations')
            ->expectsOutput('Processed 0 trial expirations.')
            ->assertExitCode(0);

        $this->assertSame('trialing', $runningTrial->fresh()->status);
        $this->assertSame('active', $active->fresh()->status);
        $this->assertSame('past_due', $pastDue->fresh()->status);

        Event::assertNotDispatched(SubscriptionCanceled::class);
    }

    public function test_processes_every_expired_trial_in_one_run(): void
    {
        $canceled = Subscription::factory()->trialing()->create([
            'next_billing_date' => now()->subDay(),
        ]);
        $converted = Subscription::factory()->trialing()->create([
            'next_billing_date' => now()->subWeek(),
            'provider_subscription_id' => 'sub_trial_converted',
        ]);

        $this->artisan('subscriptions:process-trial-expirations')
            ->expectsOutput('Processed 2 trial expirations.')
            ->assertExitCode(0);

        $this->assertSame('canceled', $canceled->fresh()->status);
        $this->assertSame('active', $converted->fresh()->status);

        Event::assertDispatchedTimes(SubscriptionCanceled::class, 1);
    }
}
