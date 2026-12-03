<?php

namespace App\Payments\Gateways;

use App\Models\Order;
use App\Models\Payment;
use App\Payments\CheckoutSession;
use App\Payments\ChecksPaymentStatus;
use App\Payments\InvalidWebhookSignature;
use App\Payments\PaymentGateway;
use App\Payments\RefundResult;
use App\Payments\WebhookResult;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * LeanX hosted payment page. Sandbox: https://api.leanx.dev (docs.leanx.io).
 *
 * We name each bill ourselves (`invoice_ref`, also sent as `invoice_no`), and
 * that name is the payment's gateway_reference. The callback is a JWT signed
 * with the Hash Key (HS256). LeanX only sends it for successful payments, so
 * failures and missed callbacks come from the status check.
 *
 * The money lands in SkillMatch's LeanX account, so trainers are paid later
 * (deferred mode). Real payouts would use LeanX Payout; the PoC uses the fake
 * payout provider.
 */
class LeanxGateway implements ChecksPaymentStatus, PaymentGateway
{
    // invoice_status values that mean the buyer won't pay this bill. Anything
    // not listed here or as success stays pending: LeanX documents only a few.
    private const FAILED_STATUSES = ['FAILED', 'FAIL', 'CANCELLED', 'CANCELED', 'EXPIRED', 'REJECTED', 'UNSUCCESSFUL'];

    private const SUCCESS_STATUSES = ['SUCCESS', 'SUCCESSFUL', 'PAID'];

    private const RECORD_NOT_FOUND = 2111;

    public function name(): string
    {
        return 'leanx';
    }

    public function createCheckout(Order $order, Payment $payment, string $callbackUrl, string $returnUrl): CheckoutSession
    {
        $config = $this->config();
        $order->loadMissing('buyer');

        // Unique per payment attempt, so a retried checkout never reuses a bill.
        $invoice = 'SM'.$payment->id.'-'.Str::upper(Str::random(6));
        $path = '/api/v1/merchant/create-bill-page';

        $response = $this->client('POST', $path)
            ->withQueryParameters(['invoice_no' => $invoice])
            ->post($path, [
                'collection_uuid' => $config['collection_uuid'],
                // LeanX takes ringgit as a decimal. Money stays in sen everywhere
                // else; this float only exists in the request body.
                'amount' => round($payment->amount_sen / 100, 2),
                'invoice_ref' => $invoice,
                'redirect_url' => $returnUrl,
                'callback_url' => $callbackUrl,
                'full_name' => $order->buyer->name,
                'email' => $order->buyer->email,
                // The PoC's users have no phone number; LeanX requires one.
                'phone_number' => $order->buyer->phone ?? $config['default_phone'],
            ])
            ->throw()
            ->json();

        $this->assertSuccess($response, 'create bill');

        $url = $response['data']['redirect_url'] ?? null;
        if (! $url || $url === $returnUrl) {
            throw new RuntimeException('LeanX did not return a payment page URL');
        }

        return new CheckoutSession($invoice, $url);
    }

    public function parseWebhook(Request $request): WebhookResult
    {
        $jwt = (string) $request->input('data', '');
        $data = self::decodeJwt($jwt, (string) $this->config()['hash_key']);

        $reference = (string) ($data['client_data']['merchant_invoice_no'] ?? $data['invoice_no'] ?? '');
        $status = self::mapStatus($data['invoice_status'] ?? null);

        return new WebhookResult(
            reference: $reference,
            status: $status,
            amountSen: $status === WebhookResult::PAID ? self::toSen($data['amount'] ?? null) : null,
            eventKey: implode(':', [$data['invoice_no'] ?? $reference, $data['invoice_status'] ?? '', $data['fpx_transaction_id'] ?? '']),
            payload: $data,
            gatewayPaymentId: isset($data['invoice_no']) ? (string) $data['invoice_no'] : null,
        );
    }

    public function paymentStatus(Payment $payment): ?WebhookResult
    {
        if (! $payment->gateway_reference) {
            return null;
        }

        $path = '/api/v1/merchant/manual-checking-transaction';
        $response = $this->client('POST', $path)
            ->withQueryParameters(['invoice_no' => $payment->gateway_reference])
            ->post($path)
            ->json();

        // The buyer hasn't paid yet, so LeanX has no transaction for this bill.
        if ((int) ($response['response_code'] ?? 0) === self::RECORD_NOT_FOUND) {
            return null;
        }

        $this->assertSuccess($response, 'status check');

        $details = $response['data']['transaction_details'] ?? [];
        $status = self::mapStatus($details['invoice_status'] ?? null);

        return new WebhookResult(
            reference: $payment->gateway_reference,
            status: $status,
            amountSen: $status === WebhookResult::PAID ? self::toSen($details['amount'] ?? null) : null,
            eventKey: "status-check:{$payment->gateway_reference}:".($details['invoice_status'] ?? ''),
            payload: $response,
            gatewayPaymentId: isset($details['invoice_no']) ? (string) $details['invoice_no'] : null,
        );
    }

    public function refund(Payment $payment, int $amountSen, string $idempotencyKey, array $metadata = []): RefundResult
    {
        return new RefundResult(
            RefundResult::MANUAL_REQUIRED,
            message: 'LeanX has no refund API. Send the money back with a LeanX payout or from the LeanX portal.',
        );
    }

    /**
     * Verify an HS256 JWT with the Hash Key and return its payload.
     *
     * @throws InvalidWebhookSignature
     */
    public static function decodeJwt(string $jwt, string $key): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3 || $key === '') {
            throw new InvalidWebhookSignature('LeanX callback is not a JWT');
        }

        [$header64, $payload64, $signature64] = $parts;
        $header = json_decode(self::base64UrlDecode($header64), true);
        if (($header['alg'] ?? null) !== 'HS256') {
            throw new InvalidWebhookSignature('LeanX callback JWT is not HS256');
        }

        $expected = hash_hmac('sha256', "{$header64}.{$payload64}", $key, true);
        if (! hash_equals($expected, self::base64UrlDecode($signature64))) {
            throw new InvalidWebhookSignature('LeanX callback JWT signature mismatch');
        }

        $payload = json_decode(self::base64UrlDecode($payload64), true);
        if (! is_array($payload)) {
            throw new InvalidWebhookSignature('LeanX callback JWT payload is not JSON');
        }

        return $payload;
    }

    /** X-Signature message: METHOD|UUID|PATH|TIMESTAMP|AUTH_TOKEN|NONCE, HMAC-SHA256 with the Hash Key. */
    public static function requestSignature(string $method, string $uuid, string $path, int $timestamp, string $authToken, string $nonce, string $key): string
    {
        return hash_hmac('sha256', implode('|', [$method, $uuid, $path, $timestamp, $authToken, $nonce]), $key);
    }

    public static function mapStatus(mixed $status): string
    {
        $status = Str::upper(trim((string) $status));

        return match (true) {
            in_array($status, self::SUCCESS_STATUSES, true) => WebhookResult::PAID,
            in_array($status, self::FAILED_STATUSES, true) => WebhookResult::FAILED,
            default => WebhookResult::PENDING,
        };
    }

    /** "456.20" or 456.2 ringgit → 45620 sen, without going through a float. */
    public static function toSen(mixed $amount): ?int
    {
        if ($amount === null || $amount === '') {
            return null;
        }

        $amount = is_float($amount) ? number_format($amount, 2, '.', '') : trim((string) $amount);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $amount, $m)) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    private function client(string $method, string $path): PendingRequest
    {
        $config = $this->config();
        $headers = ['auth-token' => $config['auth_token']];

        // Only when X-Signature is turned on for the API key in the LeanX portal.
        if ($config['x_signature']) {
            $timestamp = time();
            $nonce = (string) Str::uuid();
            $headers += [
                'x-signature' => self::requestSignature($method, (string) $config['uuid'], $path, $timestamp, $config['auth_token'], $nonce, (string) $config['hash_key']),
                'x-timestamp' => (string) $timestamp,
                'x-nonce' => $nonce,
            ];
        }

        return Http::baseUrl($config['base_url'])->acceptJson()->asJson()->withHeaders($headers)->timeout(20);
    }

    private function assertSuccess(?array $response, string $what): void
    {
        $code = (int) ($response['response_code'] ?? 0);
        if ($code !== 2000) {
            $description = $response['description'] ?? 'no description';
            throw new RuntimeException("LeanX {$what} failed ({$code}: {$description})");
        }
    }

    private static function base64UrlDecode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true);
    }

    private function config(): array
    {
        $config = config('skillmatch.gateways.leanx');

        $required = ['auth_token', 'hash_key', 'collection_uuid'];
        if ($config['x_signature'] ?? false) {
            $required[] = 'uuid';
        }

        foreach ($required as $key) {
            if (empty($config[$key])) {
                throw new RuntimeException('LeanX is not configured: set LEANX_'.strtoupper($key).' in .env');
            }
        }

        return $config;
    }
}
