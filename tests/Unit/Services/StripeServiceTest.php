<?php

namespace Tests\Unit\Services;

use App\Models\Plan;
use App\Services\StripeService;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\Exception\CardException;
use Stripe\Exception\SignatureVerificationException;
use Tests\Support\FakesStripeApi;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

class StripeServiceTest extends TestCase
{
    use FakesStripeApi;

    private FakeStripeHttpClient $stripe;

    private StripeService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stripe = $this->fakeStripeApi();
        $this->service = new StripeService;
    }

    private function assertRequest(int $index, string $method, string $path): array
    {
        $this->assertArrayHasKey($index, $this->stripe->requests);
        $this->assertSame($method, $this->stripe->requests[$index]['method']);
        $this->assertSame($path, $this->stripe->requests[$index]['path']);

        return $this->stripe->requests[$index]['params'];
    }

    private function signatureHeader(string $payload, string $secret): string
    {
        $timestamp = time();

        return "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
    }

    public function test_creates_a_customer(): void
    {
        $this->stripe->respondWith(['id' => 'cus_test_1', 'object' => 'customer', 'email' => 'owner@example.com']);

        $customer = $this->service->createCustomer([
            'name' => 'Owner Name',
            'email' => 'owner@example.com',
            'metadata' => ['user_id' => 7],
        ]);

        $this->assertSame('cus_test_1', $customer->id);
        $this->assertCount(1, $this->stripe->requests);
        $this->assertSame(
            ['name' => 'Owner Name', 'email' => 'owner@example.com', 'metadata' => ['user_id' => 7]],
            $this->assertRequest(0, 'POST', '/v1/customers')
        );
    }

    public function test_creates_a_customer_without_metadata(): void
    {
        $this->stripe->respondWith(['id' => 'cus_test_2', 'object' => 'customer']);

        $this->service->createCustomer(['name' => 'Owner Name', 'email' => 'owner@example.com']);

        $this->assertSame([], $this->assertRequest(0, 'POST', '/v1/customers')['metadata']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function billingIntervals(): array
    {
        return [
            'monthly' => ['monthly', 'month'],
            'yearly' => ['yearly', 'year'],
            'weekly' => ['weekly', 'week'],
        ];
    }

    #[DataProvider('billingIntervals')]
    public function test_creates_a_product_and_a_recurring_price_for_a_plan(string $interval, string $stripeInterval): void
    {
        $this->stripe
            ->respondWith(['id' => 'prod_test_1', 'object' => 'product'])
            ->respondWith(['id' => 'price_test_1', 'object' => 'price']);

        $plan = new Plan([
            'name' => 'Pro',
            'description' => 'Everything in Basic, plus reports',
            'price' => 20.00,
            'currency' => 'USD',
            'interval' => $interval,
        ]);

        $price = $this->service->createPrice($plan);

        $this->assertSame('price_test_1', $price->id);
        $this->assertCount(2, $this->stripe->requests);
        $this->assertSame(
            ['name' => 'Pro', 'description' => 'Everything in Basic, plus reports'],
            $this->assertRequest(0, 'POST', '/v1/products')
        );
        $this->assertSame(
            [
                'product' => 'prod_test_1',
                'unit_amount' => 2000,
                'currency' => 'usd',
                'recurring' => ['interval' => $stripeInterval],
            ],
            $this->assertRequest(1, 'POST', '/v1/prices')
        );
    }

    public function test_product_description_falls_back_to_the_plan_name(): void
    {
        $this->stripe
            ->respondWith(['id' => 'prod_test_2', 'object' => 'product'])
            ->respondWith(['id' => 'price_test_2', 'object' => 'price']);

        $this->service->createPrice(new Plan([
            'name' => 'Starter',
            'price' => 5.00,
            'currency' => 'EUR',
            'interval' => 'monthly',
        ]));

        $this->assertSame('Starter', $this->assertRequest(0, 'POST', '/v1/products')['description']);
        $this->assertSame('eur', $this->assertRequest(1, 'POST', '/v1/prices')['currency']);
    }

    public static function pricesWithCents(): array
    {
        return [
            '19.99 USD' => ['19.99', 1999],
            '0.29 USD' => ['0.29', 29],
            '1.15 USD' => ['1.15', 115],
            '8.20 USD' => ['8.20', 820],
            '1234.56 USD' => ['1234.56', 123456],
        ];
    }

    #[DataProvider('pricesWithCents')]
    public function test_price_is_sent_to_stripe_as_the_exact_number_of_cents(string $price, int $cents): void
    {
        $this->stripe
            ->respondWith(['id' => 'prod_test_3', 'object' => 'product'])
            ->respondWith(['id' => 'price_test_3', 'object' => 'price']);

        $this->service->createPrice(new Plan([
            'name' => 'Pro',
            'price' => $price,
            'currency' => 'USD',
            'interval' => 'monthly',
        ]));

        $this->assertSame($cents, $this->assertRequest(1, 'POST', '/v1/prices')['unit_amount']);
    }

    public function test_creates_a_subscription_without_a_trial(): void
    {
        $this->stripe->respondWith(['id' => 'sub_test_1', 'object' => 'subscription', 'status' => 'incomplete']);

        $subscription = $this->service->createSubscription('cus_test_1', 'price_test_1');

        $this->assertSame('sub_test_1', $subscription->id);
        $this->assertSame(
            [
                'customer' => 'cus_test_1',
                'items' => [['price' => 'price_test_1']],
                'payment_behavior' => 'default_incomplete',
                'expand' => ['latest_invoice.payment_intent'],
            ],
            $this->assertRequest(0, 'POST', '/v1/subscriptions')
        );
    }

    public function test_creates_a_subscription_with_a_trial_period(): void
    {
        $this->stripe->respondWith(['id' => 'sub_test_2', 'object' => 'subscription', 'status' => 'trialing']);

        $this->service->createSubscription('cus_test_1', 'price_test_1', 14);

        $this->assertSame(14, $this->assertRequest(0, 'POST', '/v1/subscriptions')['trial_period_days']);
    }

    public function test_cancels_a_subscription(): void
    {
        $this->stripe
            ->respondWith(['id' => 'sub_test_1', 'object' => 'subscription', 'status' => 'active'])
            ->respondWith(['id' => 'sub_test_1', 'object' => 'subscription', 'status' => 'canceled']);

        $subscription = $this->service->cancelSubscription('sub_test_1');

        $this->assertSame('canceled', $subscription->status);
        $this->assertCount(2, $this->stripe->requests);
        $this->assertRequest(0, 'GET', '/v1/subscriptions/sub_test_1');
        $this->assertRequest(1, 'DELETE', '/v1/subscriptions/sub_test_1');
    }

    public function test_retries_an_invoice_payment(): void
    {
        $this->stripe
            ->respondWith(['id' => 'in_test_1', 'object' => 'invoice', 'status' => 'open'])
            ->respondWith(['id' => 'in_test_1', 'object' => 'invoice', 'status' => 'paid']);

        $invoice = $this->service->retryInvoicePayment('in_test_1');

        $this->assertSame('paid', $invoice->status);
        $this->assertCount(2, $this->stripe->requests);
        $this->assertRequest(0, 'GET', '/v1/invoices/in_test_1');
        $this->assertRequest(1, 'POST', '/v1/invoices/in_test_1/pay');
    }

    public function test_declined_invoice_payment_surfaces_the_stripe_error(): void
    {
        $this->stripe
            ->respondWith(['id' => 'in_test_1', 'object' => 'invoice', 'status' => 'open'])
            ->failWith('Your card was declined.');

        $this->expectException(CardException::class);
        $this->expectExceptionMessage('Your card was declined.');

        $this->service->retryInvoicePayment('in_test_1');
    }

    public function test_retrieves_a_customer(): void
    {
        $this->stripe->respondWith(['id' => 'cus_test_1', 'object' => 'customer', 'email' => 'owner@example.com']);

        $customer = $this->service->getCustomer('cus_test_1');

        $this->assertSame('owner@example.com', $customer->email);
        $this->assertRequest(0, 'GET', '/v1/customers/cus_test_1');
    }

    public function test_retrieves_a_subscription(): void
    {
        $this->stripe->respondWith([
            'id' => 'sub_test_1',
            'object' => 'subscription',
            'latest_invoice' => 'in_test_1',
        ]);

        $subscription = $this->service->getSubscription('sub_test_1');

        $this->assertSame('in_test_1', $subscription->latest_invoice);
        $this->assertRequest(0, 'GET', '/v1/subscriptions/sub_test_1');
    }

    public function test_creates_a_billing_portal_session(): void
    {
        $this->stripe->respondWith([
            'id' => 'bps_test_1',
            'object' => 'billing_portal.session',
            'url' => 'https://billing.example.test/session/bps_test_1',
        ]);

        $session = $this->service->createBillingPortalSession('cus_test_1', 'https://app.example.com/billing');

        $this->assertSame('https://billing.example.test/session/bps_test_1', $session->url);
        $this->assertSame(
            ['customer' => 'cus_test_1', 'return_url' => 'https://app.example.com/billing'],
            $this->assertRequest(0, 'POST', '/v1/billing_portal/sessions')
        );
    }

    public function test_billing_portal_session_can_use_a_portal_configuration(): void
    {
        $this->stripe->respondWith(['id' => 'bps_test_2', 'object' => 'billing_portal.session']);

        $this->service->createBillingPortalSession('cus_test_1', 'https://app.example.com/billing', 'bpc_test_1');

        $this->assertSame(
            'bpc_test_1',
            $this->assertRequest(0, 'POST', '/v1/billing_portal/sessions')['configuration']
        );
    }

    public function test_creates_a_customer_portal_session(): void
    {
        $this->stripe->respondWith([
            'id' => 'bps_test_3',
            'object' => 'billing_portal.session',
            'url' => 'https://billing.example.test/session/bps_test_3',
        ]);

        $session = $this->service->createCustomerPortalSession('cus_test_1', 'https://app.example.com/account');

        $this->assertSame('https://billing.example.test/session/bps_test_3', $session->url);
        $this->assertSame(
            ['customer' => 'cus_test_1', 'return_url' => 'https://app.example.com/account'],
            $this->assertRequest(0, 'POST', '/v1/billing_portal/sessions')
        );
    }

    public function test_customer_portal_session_can_use_a_portal_configuration(): void
    {
        $this->stripe->respondWith(['id' => 'bps_test_4', 'object' => 'billing_portal.session']);

        $this->service->createCustomerPortalSession('cus_test_1', 'https://app.example.com/account', 'bpc_test_2');

        $this->assertSame(
            'bpc_test_2',
            $this->assertRequest(0, 'POST', '/v1/billing_portal/sessions')['configuration']
        );
    }

    public function test_creates_a_subscription_checkout_session(): void
    {
        $this->stripe->respondWith([
            'id' => 'cs_test_1',
            'object' => 'checkout.session',
            'url' => 'https://checkout.example.test/pay/cs_test_1',
        ]);

        $session = $this->service->createCheckoutSession(
            'cus_test_1',
            'price_test_1',
            'https://app.example.com/success',
            'https://app.example.com/cancel',
            ['user_id' => 7, 'plan_id' => 3]
        );

        $this->assertSame('cs_test_1', $session->id);
        $this->assertSame('https://checkout.example.test/pay/cs_test_1', $session->url);
        $this->assertSame(
            [
                'customer' => 'cus_test_1',
                'payment_method_types' => ['card'],
                'line_items' => [['price' => 'price_test_1', 'quantity' => 1]],
                'mode' => 'subscription',
                'success_url' => 'https://app.example.com/success?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => 'https://app.example.com/cancel',
                'metadata' => ['user_id' => 7, 'plan_id' => 3],
            ],
            $this->assertRequest(0, 'POST', '/v1/checkout/sessions')
        );
    }

    public function test_creates_a_setup_intent(): void
    {
        $this->stripe->respondWith([
            'id' => 'seti_test_1',
            'object' => 'setup_intent',
            'client_secret' => 'seti_test_1_client_value',
        ]);

        $intent = $this->service->createSetupIntent('cus_test_1');

        $this->assertSame('seti_test_1', $intent->id);
        $this->assertSame(
            ['customer' => 'cus_test_1', 'payment_method_types' => ['card']],
            $this->assertRequest(0, 'POST', '/v1/setup_intents')
        );
    }

    public function test_constructs_a_webhook_event_from_a_correctly_signed_payload(): void
    {
        config(['services.stripe.webhook_secret' => 'test_webhook_signing_value']);
        $payload = json_encode([
            'id' => 'evt_test_1',
            'object' => 'event',
            'type' => 'customer.subscription.deleted',
            'data' => ['object' => ['id' => 'sub_test_1', 'object' => 'subscription']],
        ]);

        $event = $this->service->constructWebhookEvent(
            $payload,
            $this->signatureHeader($payload, 'test_webhook_signing_value')
        );

        $this->assertSame('evt_test_1', $event->id);
        $this->assertSame('customer.subscription.deleted', $event->type);
        $this->assertSame('sub_test_1', $event->data->object->id);
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_rejects_a_webhook_payload_signed_with_another_secret(): void
    {
        config(['services.stripe.webhook_secret' => 'test_webhook_signing_value']);
        $payload = json_encode(['id' => 'evt_test_2', 'object' => 'event', 'type' => 'invoice.paid']);

        $this->expectException(SignatureVerificationException::class);

        $this->service->constructWebhookEvent($payload, $this->signatureHeader($payload, 'some_other_value'));
    }

    public function test_rejects_a_webhook_payload_that_was_modified_after_signing(): void
    {
        config(['services.stripe.webhook_secret' => 'test_webhook_signing_value']);
        $payload = json_encode(['id' => 'evt_test_3', 'object' => 'event', 'type' => 'invoice.paid']);
        $header = $this->signatureHeader($payload, 'test_webhook_signing_value');

        $this->expectException(SignatureVerificationException::class);

        $this->service->constructWebhookEvent(str_replace('invoice.paid', 'invoice.voided', $payload), $header);
    }
}
