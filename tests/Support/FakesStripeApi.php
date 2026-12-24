<?php

namespace Tests\Support;

use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Stripe\Stripe;

trait FakesStripeApi
{
    /**
     * Configure a placeholder API key and route every Stripe SDK call to an in-memory client.
     */
    protected function fakeStripeApi(): FakeStripeHttpClient
    {
        config(['services.stripe.secret' => 'test_key']);

        $client = new FakeStripeHttpClient;
        ApiRequestor::setHttpClient($client);

        $this->beforeApplicationDestroyed(function () {
            ApiRequestor::setHttpClient(CurlClient::instance());
            Stripe::setApiKey(null);
        });

        return $client;
    }
}
