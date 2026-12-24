<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create([
            'email' => 'owner@example.com',
            'password' => Hash::make('old-password-1'),
        ]);
    }

    private function resetPayload(string $token, array $overrides = []): array
    {
        return $overrides + [
            'token' => $token,
            'email' => 'owner@example.com',
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ];
    }

    private function assertPasswordUnchanged(): void
    {
        $this->assertTrue(Hash::check('old-password-1', $this->user->fresh()->password));
    }

    public function test_password_can_be_reset_with_a_valid_token(): void
    {
        $token = Password::createToken($this->user);

        $response = $this->postJson('/api/auth/reset-password', $this->resetPayload($token));

        $response->assertOk()
            ->assertJsonPath('message', 'Password reset successful');

        $user = $this->user->fresh();
        $this->assertTrue(Hash::check('new-password-1', $user->password));
        $this->assertFalse(Hash::check('old-password-1', $user->password));
    }

    public function test_new_password_replaces_the_old_one_for_login(): void
    {
        $token = Password::createToken($this->user);

        $this->postJson('/api/auth/reset-password', $this->resetPayload($token))->assertOk();

        $this->assertTrue(auth('api')->validate(['email' => 'owner@example.com', 'password' => 'new-password-1']));
        $this->assertFalse(auth('api')->validate(['email' => 'owner@example.com', 'password' => 'old-password-1']));
    }

    public function test_reset_token_is_consumed_by_a_successful_reset(): void
    {
        $token = Password::createToken($this->user);
        $this->assertTrue(Password::tokenExists($this->user, $token));

        $this->postJson('/api/auth/reset-password', $this->resetPayload($token))->assertOk();

        $this->assertFalse(Password::tokenExists($this->user->fresh(), $token));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'owner@example.com']);
    }

    public function test_reset_fails_with_an_invalid_token(): void
    {
        $token = Password::createToken($this->user);

        $response = $this->postJson('/api/auth/reset-password', $this->resetPayload('not-the-issued-token'));

        $response->assertStatus(400)
            ->assertJsonPath('message', 'Password reset failed');
        $this->assertPasswordUnchanged();
        $this->assertTrue(Password::tokenExists($this->user, $token));
    }

    public function test_reset_fails_for_an_unknown_email(): void
    {
        $token = Password::createToken($this->user);

        $response = $this->postJson('/api/auth/reset-password', $this->resetPayload($token, [
            'email' => 'nobody@example.com',
        ]));

        $response->assertStatus(400)
            ->assertJsonPath('message', 'Password reset failed');
        $this->assertPasswordUnchanged();
    }

    public function test_reset_validates_required_fields(): void
    {
        $response = $this->postJson('/api/auth/reset-password', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['token', 'email', 'password']);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function invalidResetInput(): array
    {
        return [
            'password too short' => [['password' => 'short', 'password_confirmation' => 'short'], 'password'],
            'confirmation mismatch' => [['password_confirmation' => 'different-password-1'], 'password'],
            'malformed email' => [['email' => 'not-an-email'], 'email'],
        ];
    }

    #[DataProvider('invalidResetInput')]
    public function test_reset_rejects_invalid_input(array $overrides, string $invalidField): void
    {
        $token = Password::createToken($this->user);

        $response = $this->postJson('/api/auth/reset-password', $this->resetPayload($token, $overrides));

        $response->assertStatus(422)
            ->assertJsonValidationErrors([$invalidField]);
        $this->assertPasswordUnchanged();
    }
}
