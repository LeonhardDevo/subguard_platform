<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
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

    /**
     * The reset link from the only message the array mailer has recorded.
     */
    private function sentResetLink(): string
    {
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        $email = $messages->first()->getOriginalMessage();
        $this->assertSame('owner@example.com', $email->getTo()[0]->getAddress());

        $this->assertSame(
            1,
            preg_match('~https://app\.example\.com/reset-password\?\S+~', $email->getTextBody(), $matches),
            'The message does not contain a reset link.'
        );

        return $matches[0];
    }

    public function test_forgot_password_emails_a_reset_link_to_the_frontend(): void
    {
        config(['auth.reset_url' => 'https://app.example.com/reset-password']);

        $response = $this->postJson('/api/auth/forgot-password', ['email' => 'owner@example.com']);

        $response->assertOk()
            ->assertJsonPath('message', 'If the email exists, a reset link has been sent.');

        parse_str((string) parse_url($this->sentResetLink(), PHP_URL_QUERY), $query);

        $this->assertSame('owner@example.com', $query['email']);
        $this->assertTrue(Password::tokenExists($this->user, $query['token']));
    }

    public function test_token_from_the_emailed_link_resets_the_password(): void
    {
        config(['auth.reset_url' => 'https://app.example.com/reset-password']);

        $this->postJson('/api/auth/forgot-password', ['email' => 'owner@example.com'])->assertOk();

        parse_str((string) parse_url($this->sentResetLink(), PHP_URL_QUERY), $query);

        $this->postJson('/api/auth/reset-password', $this->resetPayload($query['token']))
            ->assertOk()
            ->assertJsonPath('message', 'Password reset successful');

        $this->assertTrue(Hash::check('new-password-1', $this->user->fresh()->password));
    }

    public function test_forgot_password_gives_the_same_answer_for_an_unknown_email_and_sends_nothing(): void
    {
        $response = $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@example.com']);

        $response->assertOk()
            ->assertJsonPath('message', 'If the email exists, a reset link has been sent.');

        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public static function invalidForgotPasswordPayloads(): array
    {
        return [
            'missing email' => [[]],
            'malformed email' => [['email' => 'not-an-email']],
        ];
    }

    #[DataProvider('invalidForgotPasswordPayloads')]
    public function test_forgot_password_requires_a_valid_email(array $payload): void
    {
        $this->postJson('/api/auth/forgot-password', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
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
