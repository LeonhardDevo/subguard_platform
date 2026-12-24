<?php

namespace Tests\Support;

use LogicException;
use Stripe\HttpClient\ClientInterface;

/**
 * In-memory replacement for the Stripe SDK HTTP client.
 *
 * Records every request the SDK would send and answers with queued responses,
 * so no request ever leaves the process.
 */
class FakeStripeHttpClient implements ClientInterface
{
    /**
     * @var list<array{method: string, path: string, params: array<string, mixed>}>
     */
    public array $requests = [];

    /**
     * @var list<array{0: array<string, mixed>, 1: int}>
     */
    private array $responses = [];

    /**
     * Queue the next response returned to the SDK.
     *
     * @param  array<string, mixed>  $body
     */
    public function respondWith(array $body, int $status = 200): static
    {
        $this->responses[] = [$body, $status];

        return $this;
    }

    /**
     * Queue a Stripe API error response.
     */
    public function failWith(string $message, int $status = 402, string $type = 'card_error'): static
    {
        return $this->respondWith(['error' => ['message' => $message, 'type' => $type]], $status);
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->requests[] = [
            'method' => strtoupper($method),
            'path' => (string) parse_url($absUrl, PHP_URL_PATH),
            'params' => $params ?? [],
        ];

        if ($this->responses === []) {
            throw new LogicException("No fake Stripe response queued for {$method} {$absUrl}.");
        }

        [$body, $status] = array_shift($this->responses);

        return [json_encode($body), $status, []];
    }
}
