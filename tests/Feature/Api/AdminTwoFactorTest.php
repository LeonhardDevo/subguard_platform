<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\GeneratesTotpCodes;
use Tests\TestCase;

class AdminTwoFactorTest extends TestCase
{
    use GeneratesTotpCodes;
    use RefreshDatabase;

    /**
     * An 80-bit key: its encrypted form fits the 255 character two_factor_secret column.
     */
    private const RAW_KEY = '1234567890';

    private const SECRET = 'GEZDGNBVGY3TQOJQ';

    private const ALREADY_ENABLED = 'Two-factor authentication is already enabled. Disable it first to set up a new secret.';

    private User $admin;

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'email' => 'admin+2fa@example.com',
        ]);
        $this->adminToken = auth('api')->login($this->admin);
    }

    private function authHeader(): array
    {
        return ['Authorization' => "Bearer {$this->adminToken}"];
    }

    private function enableTwoFactorForAdmin(): void
    {
        $this->admin->enableTwoFactor(self::SECRET);
        $this->admin->confirmTwoFactor();
    }

    private function validCode(): string
    {
        return $this->totpCode(self::RAW_KEY);
    }

    private function invalidCode(): string
    {
        return $this->invalidTotpCode(self::RAW_KEY);
    }

    public function test_setup_returns_a_new_secret_and_provisioning_url(): void
    {
        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/admin/2fa/setup');

        $response->assertOk()
            ->assertJsonStructure(['secret', 'otpauth_url']);

        $secret = $response->json('secret');
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $this->assertSame(
            'otpauth://totp/SubGuard:admin%2B2fa%40example.com?secret='.$secret.'&issuer=SubGuard',
            $response->json('otpauth_url')
        );

        $this->assertFalse($this->admin->fresh()->hasTwoFactorEnabled());
    }

    public function test_status_reports_two_factor_disabled_by_default(): void
    {
        $response = $this->withHeaders($this->authHeader())
            ->getJson('/api/admin/2fa/status');

        $response->assertOk()
            ->assertJsonPath('data.two_factor_enabled', false);
    }

    public function test_confirm_rejects_an_invalid_code(): void
    {
        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/admin/2fa/confirm', [
                'secret' => self::SECRET,
                'code' => $this->invalidCode(),
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Invalid two-factor code.');

        $this->assertFalse($this->admin->fresh()->hasTwoFactorEnabled());
    }

    public function test_confirm_requires_the_secret(): void
    {
        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/admin/2fa/confirm', [
                'code' => $this->validCode(),
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Secret is required.');

        $this->assertFalse($this->admin->fresh()->hasTwoFactorEnabled());
    }

    public function test_confirm_validates_the_code_format(): void
    {
        foreach ([null, '12345', '1234567', 'abcdef', '12 456'] as $code) {
            $response = $this->withHeaders($this->authHeader())
                ->postJson('/api/admin/2fa/confirm', [
                    'secret' => self::SECRET,
                    'code' => $code,
                ]);

            $response->assertStatus(422)
                ->assertJsonValidationErrors(['code']);
        }

        $this->assertFalse($this->admin->fresh()->hasTwoFactorEnabled());
    }

    public function test_admin_routes_require_a_code_once_two_factor_is_enabled(): void
    {
        $this->enableTwoFactorForAdmin();

        $response = $this->withHeaders($this->authHeader())
            ->getJson('/api/admin/users');

        $response->assertStatus(401)
            ->assertJsonPath('message', 'Two-factor authentication code required.');
    }

    public function test_admin_routes_reject_an_invalid_two_factor_code(): void
    {
        $this->enableTwoFactorForAdmin();

        $response = $this->withHeaders($this->authHeader() + ['X-2FA-Code' => $this->invalidCode()])
            ->getJson('/api/admin/users');

        $response->assertStatus(401)
            ->assertJsonPath('message', 'Two-factor authentication code is invalid.');
    }

    public function test_admin_routes_accept_a_valid_two_factor_code(): void
    {
        $this->enableTwoFactorForAdmin();
        User::factory()->create(['role' => 'owner', 'email' => 'owner@example.com']);

        $response = $this->withHeaders($this->authHeader() + ['X-2FA-Code' => $this->validCode()])
            ->getJson('/api/admin/users');

        $response->assertOk()
            ->assertJsonPath('data.0.email', 'owner@example.com');
    }

    public function test_status_reports_two_factor_enabled_when_called_with_a_valid_code(): void
    {
        $this->enableTwoFactorForAdmin();

        $response = $this->withHeaders($this->authHeader() + ['X-2FA-Code' => $this->validCode()])
            ->getJson('/api/admin/2fa/status');

        $response->assertOk()
            ->assertJsonPath('data.two_factor_enabled', true);
    }

    public function test_disable_turns_two_factor_off_with_a_valid_code(): void
    {
        $this->enableTwoFactorForAdmin();

        $response = $this->withHeaders($this->authHeader() + ['X-2FA-Code' => $this->validCode()])
            ->postJson('/api/admin/2fa/disable', ['code' => $this->validCode()]);

        $response->assertOk()
            ->assertJsonPath('message', 'Two-factor authentication has been disabled.');

        $admin = $this->admin->fresh();
        $this->assertFalse($admin->hasTwoFactorEnabled());
        $this->assertNull($admin->two_factor_secret);
        $this->assertNull($admin->two_factor_confirmed_at);
    }

    public function test_disable_rejects_an_invalid_code(): void
    {
        $this->enableTwoFactorForAdmin();

        $response = $this->withHeaders($this->authHeader() + ['X-2FA-Code' => $this->validCode()])
            ->postJson('/api/admin/2fa/disable', ['code' => $this->invalidCode()]);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Invalid two-factor code.');

        $this->assertTrue($this->admin->fresh()->hasTwoFactorEnabled());
    }

    public function test_disable_is_a_no_op_when_two_factor_was_never_enabled(): void
    {
        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/admin/2fa/disable', ['code' => '123456']);

        $response->assertOk()
            ->assertJsonPath('message', 'Two-factor authentication has been disabled.');

        $this->assertFalse($this->admin->fresh()->hasTwoFactorEnabled());
    }

    public function test_disable_validates_the_code_format(): void
    {
        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/admin/2fa/disable', ['code' => 'abc']);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    }

    public function test_enabled_secret_is_stored_encrypted(): void
    {
        $this->freezeSecond();
        $this->enableTwoFactorForAdmin();

        $admin = $this->admin->fresh();
        $this->assertTrue($admin->hasTwoFactorEnabled());
        $this->assertNotSame(self::SECRET, $admin->two_factor_secret);
        $this->assertSame(self::SECRET, decrypt($admin->two_factor_secret));
        $this->assertTrue(now()->equalTo($admin->two_factor_confirmed_at));
    }

    public function test_confirm_stores_a_160_bit_secret_like_the_one_setup_issues(): void
    {
        $response = $this->withHeaders($this->authHeader())
            ->postJson('/api/admin/2fa/confirm', [
                'secret' => self::TOTP_SECRET,
                'code' => $this->totpCode(),
            ]);

        $response->assertOk()
            ->assertJsonPath('message', 'Two-factor authentication has been enabled.');

        $admin = $this->admin->fresh();
        $this->assertTrue($admin->hasTwoFactorEnabled());
        $this->assertSame(self::TOTP_SECRET, decrypt($admin->two_factor_secret));

        $this->withHeaders($this->authHeader() + ['X-2FA-Code' => $this->totpCode()])
            ->getJson('/api/admin/users')
            ->assertOk();
    }

    public function test_two_factor_secret_column_has_no_length_limit(): void
    {
        $this->assertSame('text', Schema::getColumnType('users', 'two_factor_secret'));
    }

    public function test_setup_is_reachable_without_a_code_header_when_two_factor_is_enabled(): void
    {
        $this->enableTwoFactorForAdmin();

        $this->withHeaders($this->authHeader())
            ->postJson('/api/admin/2fa/setup')
            ->assertOk()
            ->assertJsonStructure(['secret', 'otpauth_url']);
    }

    public function test_confirm_is_reachable_without_a_code_header_when_two_factor_is_enabled(): void
    {
        $this->enableTwoFactorForAdmin();

        $this->withHeaders($this->authHeader())
            ->postJson('/api/admin/2fa/confirm', [
                'secret' => self::SECRET,
                'code' => $this->invalidCode(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', self::ALREADY_ENABLED);
    }

    public function test_confirm_cannot_replace_an_active_secret_with_the_token_alone(): void
    {
        $this->enableTwoFactorForAdmin();
        $storedSecret = $this->admin->fresh()->two_factor_secret;

        $this->withHeaders($this->authHeader())
            ->postJson('/api/admin/2fa/confirm', [
                'secret' => self::TOTP_SECRET,
                'code' => $this->totpCode(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', self::ALREADY_ENABLED);

        $admin = $this->admin->fresh();
        $this->assertTrue($admin->hasTwoFactorEnabled());
        $this->assertSame($storedSecret, $admin->two_factor_secret);
        $this->assertSame(self::SECRET, decrypt($admin->two_factor_secret));

        $this->withHeaders($this->authHeader() + ['X-2FA-Code' => $this->validCode()])
            ->getJson('/api/admin/users')
            ->assertOk();
    }

    public function test_confirm_does_not_replace_an_active_secret_even_with_a_valid_code_header(): void
    {
        $this->enableTwoFactorForAdmin();

        $this->withHeaders($this->authHeader() + ['X-2FA-Code' => $this->validCode()])
            ->postJson('/api/admin/2fa/confirm', [
                'secret' => self::TOTP_SECRET,
                'code' => $this->totpCode(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', self::ALREADY_ENABLED);

        $this->assertSame(self::SECRET, decrypt($this->admin->fresh()->two_factor_secret));
    }

    public function test_a_new_secret_can_be_confirmed_after_disabling_with_the_current_code(): void
    {
        $this->enableTwoFactorForAdmin();

        $this->withHeaders($this->authHeader())
            ->postJson('/api/admin/2fa/disable', ['code' => $this->validCode()])
            ->assertOk();

        $this->withHeaders($this->authHeader())
            ->postJson('/api/admin/2fa/confirm', [
                'secret' => self::TOTP_SECRET,
                'code' => $this->totpCode(),
            ])
            ->assertOk();

        $admin = $this->admin->fresh();
        $this->assertTrue($admin->hasTwoFactorEnabled());
        $this->assertSame(self::TOTP_SECRET, decrypt($admin->two_factor_secret));
    }

    public function test_disable_needs_only_the_code_in_the_request_body(): void
    {
        $this->enableTwoFactorForAdmin();

        $this->withHeaders($this->authHeader())
            ->postJson('/api/admin/2fa/disable', ['code' => $this->validCode()])
            ->assertOk()
            ->assertJsonPath('message', 'Two-factor authentication has been disabled.');

        $this->assertFalse($this->admin->fresh()->hasTwoFactorEnabled());
    }

    public function test_disable_without_a_code_header_still_rejects_an_invalid_code(): void
    {
        $this->enableTwoFactorForAdmin();

        $this->withHeaders($this->authHeader())
            ->postJson('/api/admin/2fa/disable', ['code' => $this->invalidCode()])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Invalid two-factor code.');

        $this->assertTrue($this->admin->fresh()->hasTwoFactorEnabled());
    }

    public function test_status_still_requires_a_code_header_when_two_factor_is_enabled(): void
    {
        $this->enableTwoFactorForAdmin();

        $this->withHeaders($this->authHeader())
            ->getJson('/api/admin/2fa/status')
            ->assertStatus(401)
            ->assertJsonPath('message', 'Two-factor authentication code required.');
    }

    public function test_non_admin_cannot_use_two_factor_endpoints(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $token = auth('api')->login($owner);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/admin/2fa/setup');

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Forbidden. Admin access required.');
    }
}
