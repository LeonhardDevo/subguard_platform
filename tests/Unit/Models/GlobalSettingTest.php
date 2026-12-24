<?php

namespace Tests\Unit\Models;

use App\Models\GlobalSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GlobalSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_known_settings_are_returned_with_their_types(): void
    {
        GlobalSetting::setByKey('platform_commission_rate', '2.5');
        GlobalSetting::setByKey('default_free_tier_limit', '75');
        GlobalSetting::setByKey('maintenance_mode', true);
        GlobalSetting::setByKey('stripe_mock_mode', '1');

        $this->assertSame(2.5, GlobalSetting::getByKey('platform_commission_rate'));
        $this->assertSame(75, GlobalSetting::getByKey('default_free_tier_limit'));
        $this->assertTrue(GlobalSetting::getByKey('maintenance_mode'));
        $this->assertTrue(GlobalSetting::getByKey('stripe_mock_mode'));

        GlobalSetting::setByKey('maintenance_mode', false);
        GlobalSetting::setByKey('stripe_mock_mode', '0');

        $this->assertFalse(GlobalSetting::getByKey('maintenance_mode'));
        $this->assertFalse(GlobalSetting::getByKey('stripe_mock_mode'));
    }

    public function test_missing_known_settings_fall_back_to_built_in_defaults(): void
    {
        GlobalSetting::query()->delete();

        $this->assertSame(1.0, GlobalSetting::getByKey('platform_commission_rate'));
        $this->assertSame(50, GlobalSetting::getByKey('default_free_tier_limit'));
        $this->assertFalse(GlobalSetting::getByKey('maintenance_mode'));
        $this->assertFalse(GlobalSetting::getByKey('stripe_mock_mode'));
    }

    public function test_missing_custom_setting_returns_the_given_default(): void
    {
        $this->assertNull(GlobalSetting::getByKey('support_email'));
        $this->assertSame('support@example.com', GlobalSetting::getByKey('support_email', 'support@example.com'));
    }

    public function test_custom_settings_are_converted_from_their_stored_strings(): void
    {
        GlobalSetting::setByKey('signup_enabled', true);
        GlobalSetting::setByKey('beta_features', false);
        GlobalSetting::setByKey('max_plans', 12);
        GlobalSetting::setByKey('tax_rate', 7.25);
        GlobalSetting::setByKey('support_email', 'support@example.com');
        GlobalSetting::setByKey('banner_text', null);

        $this->assertTrue(GlobalSetting::getByKey('signup_enabled'));
        $this->assertFalse(GlobalSetting::getByKey('beta_features'));
        $this->assertSame(12, GlobalSetting::getByKey('max_plans'));
        $this->assertSame(7.25, GlobalSetting::getByKey('tax_rate'));
        $this->assertSame('support@example.com', GlobalSetting::getByKey('support_email'));
        $this->assertNull(GlobalSetting::getByKey('banner_text', 'fallback'));
    }

    public function test_set_by_key_stores_strings_and_updates_in_place(): void
    {
        $created = GlobalSetting::setByKey('signup_enabled', true);
        $updated = GlobalSetting::setByKey('signup_enabled', false);

        $this->assertSame($created->id, $updated->id);
        $this->assertSame(1, GlobalSetting::query()->where('key', 'signup_enabled')->count());
        $this->assertSame('false', GlobalSetting::query()->where('key', 'signup_enabled')->value('value'));
    }
}
