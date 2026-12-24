<?php

namespace Tests\Unit\Models;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_get_by_key_returns_the_default_for_a_missing_key(): void
    {
        $this->assertNull(Setting::getByKey('invoice_footer'));
        $this->assertSame('Thank you', Setting::getByKey('invoice_footer', 'Thank you'));
    }

    public function test_set_by_key_creates_the_setting_as_a_string(): void
    {
        $setting = Setting::setByKey('invoice_due_days', 14);

        $this->assertSame('14', $setting->fresh()->value);
        $this->assertSame('14', Setting::getByKey('invoice_due_days', 30));
    }

    public function test_set_by_key_updates_an_existing_setting(): void
    {
        $created = Setting::setByKey('invoice_footer', 'First');
        $updated = Setting::setByKey('invoice_footer', 'Second');

        $this->assertSame($created->id, $updated->id);
        $this->assertSame(1, Setting::query()->where('key', 'invoice_footer')->count());
        $this->assertSame('Second', Setting::getByKey('invoice_footer'));
    }

    public function test_null_values_are_stored_as_null(): void
    {
        Setting::setByKey('invoice_footer', 'Footer');
        Setting::setByKey('invoice_footer', null);

        $this->assertNull(Setting::query()->where('key', 'invoice_footer')->sole()->value);
        $this->assertNull(Setting::getByKey('invoice_footer', 'fallback'));
    }
}
