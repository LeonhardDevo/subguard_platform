<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class TokenRefreshTest extends TestCase
{
    use RefreshDatabase;

    public function test_refresh_issues_a_new_token_for_the_same_user(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $token = auth('api')->login($user);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/auth/refresh');

        $response->assertOk()
            ->assertJsonPath('message', 'Token refreshed')
            ->assertJsonPath('data.token_type', 'bearer')
            ->assertJsonPath('data.expires_in', config('jwt.ttl') * 60)
            ->assertJsonPath('data.user.email', 'owner@example.com');

        $newToken = $response->json('data.token');
        $this->assertIsString($newToken);
        $this->assertNotSame($token, $newToken);
        $this->assertSame($user->id, JWTAuth::setToken($newToken)->toUser()->id);
    }

    public function test_refreshed_token_replaces_the_old_one(): void
    {
        $user = User::factory()->create();
        $token = auth('api')->login($user);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/auth/refresh')
            ->assertOk();

        $this->assertFalse(JWTAuth::setToken($token)->check());
    }

    public function test_refresh_requires_authentication(): void
    {
        $this->postJson('/api/auth/refresh')->assertStatus(401);
    }
}
