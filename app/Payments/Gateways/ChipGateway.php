<?php

namespace App\Payments\Gateways;

use App\Models\Order;
use App\Models\Payment;
use App\Payments\CheckoutSession;
use App\Payments\ChecksPaymentStatus;
use App\Payments\Chip\MockChipServer;
use App\Payments\InvalidWebhookSignature;
use App\Payments\PaymentGateway;
use App\Payments\RefundResult;
use App\Payments\ReportsProcessingFee;
use App\Payments\WebhookResult;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * CHIP Collect. Use test keys from the CHIP portal for sandbox testing.
 * With CHIP_SECRET_KEY empty, API calls go to the local mock
 * (MockChipServer) instead, so the flow works without a CHIP account.
 *
 * Money lands in SkillMatch's CHIP balance and trainers are paid later
 * (deferred mode). Paying them would use CHIP Send, which needs a CHIP Send
 * account opened by CHIP; until then payouts go through the fake provider.
 * Note: in this model the money sits in SkillMatch's balance for a while,
 * which the company must be comfortable with.
 */
class ChipGateway implements ChecksPaymentStatus, PaymentGateway, ReportsProcessingFee
{
    public function name(): string
    {
        return 'chip';
    }

    public function usesMock(): bool
    {
        return empty(config('skillmatch.gateways.chip.secret_key'));
    }

    public function createCheckout(Order $order, Payment $payment, string $callbackUrl, string $returnUrl): CheckoutSession
    {
        $order->loadMissing('buyer', 'training');

        [$status, $response] = $this->api('POST', '/purchases/', [
            'brand_id' => $this->brandId(),
            'reference' => $order->reference,
            'client' => ['email' => $order->buyer->email, 'full_name' => $order->buyer->name],
            'purchase' => [
                'currency' => 'MYR',
                'products' => [['name' => mb_substr($order->training->title, 0, 256), 'price' => $payment->amount_sen]],
            ],
            'success_callback' => $callbackUrl,
            'success_redirect' => $returnUrl,
            'failure_redirect' => $returnUrl,
            'cancel_redirect' => $returnUrl,
        ]);

        if ($status >= 300 || empty($response['id']) || empty($response['checkout_url'])) {
            throw new RuntimeException("CHIP create purchase failed ({$status}): ".json_encode($response));
        }

        return new CheckoutSession($response['id'], $response['checkout_url']);
    }

    public function parseWebhook(Request $request): WebhookResult
    {
        $body = $request->getContent();
        $signature = base64_decode((string) $request->header('X-Signature'), true);
        $publicKey = $this->publicKey();

        if (! $signature || ! $publicKey || openssl_verify($body, $signature, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            throw new InvalidWebhookSignature('CHIP signature mismatch');
        }

        return self::purchaseResult(json_decode($body, true) ?: []);
    }

    /** Backup for a missed callback: GET the purchase and read its status. */
    public function paymentStatus(Payment $payment): ?WebhookResult
    {
        if (! $payment->gateway_reference) {
            return null;
        }

        [$status, $purchase] = $this->api('GET', "/purchases/{$payment->gateway_reference}/");
        if ($status === 404) {
            return null;
        }
        if ($status >= 300) {
            throw new RuntimeException("CHIP purchase status check failed ({$status})");
        }

        return self::purchaseResult($purchase, 'status-check:');
    }

    public function refund(Payment $payment, int $amountSen, string $idempotencyKey, array $metadata = []): RefundResult
    {
        [$status, $response] = $this->api('POST', "/purchases/{$payment->gateway_reference}/refund/", ['amount' => $amountSen]);

        if ($status >= 300) {
            return new RefundResult(RefundResult::FAILED, message: 'CHIP refund failed: '.json_encode($response));
        }

        return new RefundResult(RefundResult::SUCCEEDED, $response['id'] ?? null);
    }

    /**
     * Mock only: a simulated fee by payment method. The real fee comes from
     * CHIP's statements, so this is null with real keys.
     */
    public function processingFee(Payment $payment): ?int
    {
        if (! $this->usesMock() || ! $payment->gateway_reference) {
            return null;
        }

        $channel = app(MockChipServer::class)->channelFor($payment->gateway_reference);
        $fee = config("skillmatch.gateways.chip.mock_fees.{$channel}");
        if (! $fee) {
            return null;
        }

        $sen = (int) round($payment->amount_sen * (float) ($fee['percent'] ?? 0) / 100) + (int) ($fee['fixed_sen'] ?? 0);

        return min($payment->amount_sen, $sen);
    }

    /** A CHIP purchase object (callback body or GET /purchases/{id}/) as a WebhookResult. */
    public static function purchaseResult(array $purchase, string $eventPrefix = ''): WebhookResult
    {
        $status = (string) ($purchase['status'] ?? '');

        return new WebhookResult(
            reference: (string) ($purchase['id'] ?? ''),
            // CHIP's PurchaseStatus values (docs.chip-in.asia/openapi/chip-collect.yaml).
            status: match ($status) {
                // Paid, then moved on: card clearing and settlement, refunds and
                // chargebacks all come after the money was taken.
                'paid', 'cleared', 'settled', 'pending_refund', 'refunded', 'chargeback' => WebhookResult::PAID,
                // Payment is no longer possible.
                'cancelled', 'expired', 'released' => WebhookResult::FAILED,
                // Everything else can still be paid. That includes 'error' and
                // 'blocked': they mark one failed attempt (declined card, low
                // balance, fraud check), and the buyer can try again on the same
                // checkout page.
                default => WebhookResult::PENDING,
            },
            amountSen: isset($purchase['purchase']['total']) ? (int) $purchase['purchase']['total'] : null,
            eventKey: $eventPrefix.($purchase['id'] ?? '').':'.$status,
            payload: $purchase,
        );
    }

    /**
     * One CHIP API call: to CHIP with real keys, otherwise to the local mock.
     * The mock is called directly, not over HTTP: PHP's built-in server
     * handles one request at a time, so calling ourselves would hang.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function api(string $method, string $path, array $body = []): array
    {
        if ($this->usesMock()) {
            return app(MockChipServer::class)->handle($method, $path, $body);
        }

        $config = $this->config();
        $request = Http::withToken($config['secret_key'])->acceptJson()->timeout(20);
        $url = rtrim($config['base_url'], '/').$path;
        $response = $method === 'GET' ? $request->get($url) : $request->post($url, $body);

        return [$response->status(), $response->json() ?? []];
    }

    private function publicKey(): string
    {
        return $this->usesMock()
            ? app(MockChipServer::class)->publicKey()
            : (string) config('skillmatch.gateways.chip.public_key');
    }

    private function brandId(): string
    {
        return $this->usesMock()
            ? (string) (config('skillmatch.gateways.chip.brand_id') ?: config('skillmatch.gateways.chip.mock_brand_id'))
            : $this->config()['brand_id'];
    }

    private function config(): array
    {
        $config = config('skillmatch.gateways.chip');

        foreach (['brand_id', 'secret_key'] as $key) {
            if (empty($config[$key])) {
                throw new RuntimeException('CHIP is not configured: set CHIP_'.strtoupper($key).' in .env');
            }
        }

        return $config;
    }
}
