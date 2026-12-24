<?php

namespace Tests\Unit\Models;

use App\Models\Onboarding;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OnboardingTest extends TestCase
{
    use RefreshDatabase;

    private function onboarding(string $status, array $attributes = []): Onboarding
    {
        return Onboarding::create($attributes + [
            'user_id' => User::factory()->create()->id,
            'status' => $status,
        ]);
    }

    public function test_status_scopes_select_matching_onboardings(): void
    {
        $pending = $this->onboarding('pending');
        $connected = $this->onboarding('stripe_connected');
        $completed = $this->onboarding('completed');

        $this->assertEquals([$pending->id], Onboarding::pending()->pluck('id')->all());
        $this->assertEquals([$connected->id], Onboarding::stripeConnected()->pluck('id')->all());
        $this->assertEquals([$completed->id], Onboarding::completed()->pluck('id')->all());
    }

    public function test_status_helpers_reflect_progress(): void
    {
        $pending = new Onboarding(['status' => 'pending']);
        $connected = new Onboarding(['status' => 'stripe_connected']);
        $completed = new Onboarding(['status' => 'completed']);

        $this->assertFalse($pending->isCompleted());
        $this->assertFalse($pending->isStripeConnected());

        $this->assertFalse($connected->isCompleted());
        $this->assertTrue($connected->isStripeConnected());

        $this->assertTrue($completed->isCompleted());
        $this->assertTrue($completed->isStripeConnected());
    }

    public function test_belongs_to_its_user(): void
    {
        $user = User::factory()->create();
        $onboarding = $this->onboarding('pending', ['user_id' => $user->id]);

        $this->assertTrue($onboarding->user->is($user));
        $this->assertTrue($user->onboarding->is($onboarding));
    }

    public function test_casts_flags_and_metadata(): void
    {
        $onboarding = $this->onboarding('stripe_connected', [
            'stripe_account_id' => 'acct_cast_test',
            'stripe_onboarding_complete' => 1,
            'stripe_capabilities_enabled' => 0,
            'metadata' => ['country' => 'US'],
        ])->fresh();

        $this->assertTrue($onboarding->stripe_onboarding_complete);
        $this->assertFalse($onboarding->stripe_capabilities_enabled);
        $this->assertSame(['country' => 'US'], $onboarding->metadata);
    }
}
