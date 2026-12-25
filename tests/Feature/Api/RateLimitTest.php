<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    private ?string $ownerToken = null;

    /**
     * Send the same request $times times and return the status codes in order.
     */
    private function statuses(int $times, callable $request): array
    {
        $statuses = [];

        for ($i = 0; $i < $times; $i++) {
            /** @var TestResponse $response */
            $response = $request();
            $statuses[] = $response->getStatusCode();
        }

        return $statuses;
    }

    /**
     * A JWT request as a new client process would send it: the application instance is shared by
     * every request of a test, so the user authenticated by the previous request is forgotten first.
     */
    private function authenticatedGet(string $uri, ?string $token = null): TestResponse
    {
        $this->ownerToken ??= JWTAuth::fromUser(User::factory()->create(['role' => 'owner']));

        auth()->forgetUser();

        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? $this->ownerToken)])->getJson($uri);
    }

    private function assertLimitedAfter(int $limit, callable $request): void
    {
        $statuses = $this->statuses($limit + 1, $request);

        $this->assertNotContains(
            429,
            array_slice($statuses, 0, $limit),
            "A request was rejected before the declared limit of {$limit} per minute."
        );
        $this->assertSame(429, $statuses[$limit], "Request number {$limit} + 1 was not rejected.");
    }

    public function test_login_allows_five_requests_per_minute(): void
    {
        $this->assertLimitedAfter(5, fn () => $this->postJson('/api/auth/login', []));
    }

    public function test_register_and_login_share_the_five_requests_per_minute(): void
    {
        $statuses = array_merge(
            $this->statuses(3, fn () => $this->postJson('/api/auth/register', [])),
            $this->statuses(3, fn () => $this->postJson('/api/auth/login', [])),
        );

        $this->assertSame([422, 422, 422, 422, 422, 429], $statuses);
    }

    public function test_forgot_password_allows_three_requests_per_minute(): void
    {
        $this->assertLimitedAfter(3, fn () => $this->postJson('/api/auth/forgot-password', []));
    }

    public function test_reset_password_allows_three_requests_per_minute(): void
    {
        $this->assertLimitedAfter(3, fn () => $this->postJson('/api/auth/reset-password', []));
    }

    public function test_stripe_webhook_allows_thirty_requests_per_minute(): void
    {
        $this->assertLimitedAfter(30, fn () => $this->postJson('/api/webhooks/stripe', []));
    }

    public function test_requests_to_one_public_route_do_not_use_up_the_limit_of_another(): void
    {
        $this->statuses(5, fn () => $this->postJson('/api/auth/login', []));
        $this->postJson('/api/auth/login', [])->assertStatus(429);

        $this->assertSame([422, 422, 422], $this->statuses(3, fn () => $this->postJson('/api/auth/forgot-password', [])));
        $this->assertSame([422, 422, 422], $this->statuses(3, fn () => $this->postJson('/api/auth/reset-password', [])));
        $this->postJson('/api/webhooks/stripe', [])->assertStatus(400);
    }

    public function test_authenticated_routes_allow_sixty_requests_per_minute(): void
    {
        $this->assertLimitedAfter(60, fn () => $this->authenticatedGet('/api/plans'));
    }

    public function test_admin_routes_allow_sixty_requests_per_minute(): void
    {
        $token = JWTAuth::fromUser(User::factory()->create(['role' => 'admin']));

        $this->assertLimitedAfter(60, fn () => $this->authenticatedGet('/api/admin/2fa/status', $token));
    }

    public function test_other_api_requests_do_not_use_up_the_login_limit(): void
    {
        $this->assertSame(array_fill(0, 10, 200), $this->statuses(10, fn () => $this->authenticatedGet('/api/plans')));

        $this->assertLimitedAfter(5, fn () => $this->postJson('/api/auth/login', []));
    }

    public function test_routes_without_their_own_limit_allow_sixty_requests_per_minute(): void
    {
        Storage::fake('local');

        $this->assertLimitedAfter(60, fn () => $this->getJson('/api/health'));
    }
}
