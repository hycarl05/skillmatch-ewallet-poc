<?php

namespace Tests\Unit;

use App\Models\Payment;
use App\Payments\Gateways\StripeGateway;
use App\Payments\WebhookResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\StripeClient;

/**
 * How a Checkout Session read from Stripe's API maps to a payment status.
 * Stripe's HTTP client is stubbed, so nothing leaves the machine.
 */
class StripePaymentStatusTest extends TestCase
{
    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    public static function sessions(): array
    {
        return [
            'card paid' => ['complete', 'paid', WebhookResult::PAID],
            'FPX completed, bank not confirmed yet' => ['complete', 'unpaid', WebhookResult::PENDING],
            'still on the checkout page' => ['open', 'unpaid', WebhookResult::PENDING],
            'expired' => ['expired', 'unpaid', WebhookResult::FAILED],
        ];
    }

    #[DataProvider('sessions')]
    public function test_session_maps_to_status(string $sessionStatus, string $paymentStatus, string $expected): void
    {
        $session = ['id' => 'cs_test_1', 'object' => 'checkout.session', 'status' => $sessionStatus, 'payment_status' => $paymentStatus, 'amount_total' => 45000, 'payment_intent' => 'pi_test_1'];
        ApiRequestor::setHttpClient(new class($session) implements ClientInterface
        {
            public function __construct(private array $session) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                return [json_encode($this->session), 200, []];
            }
        });

        $result = (new StripeGateway(new StripeClient('sk_test_dummy')))->paymentStatus(new Payment(['gateway_reference' => 'cs_test_1']));

        $this->assertSame($expected, $result->status);
        $this->assertSame('cs_test_1', $result->reference);
        $this->assertSame(45000, $result->amountSen);
        $this->assertSame('pi_test_1', $result->gatewayPaymentId);
    }
}
