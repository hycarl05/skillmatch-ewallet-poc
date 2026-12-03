<?php

namespace App\Payments\Gateways;

use App\Models\Order;
use App\Models\Payment;
use App\Payments\AcknowledgesWebhooks;
use App\Payments\CheckoutSession;
use App\Payments\ChecksPaymentStatus;
use App\Payments\InvalidWebhookSignature;
use App\Payments\Ipay88\MockIpay88Server;
use App\Payments\PaymentGateway;
use App\Payments\RefundResult;
use App\Payments\ReportsProcessingFee;
use App\Payments\WebhookResult;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * iPay88 (Malaysia) hosted payment page, following its redirect integration:
 *
 *  1. We render a form that POSTs the payment request (MerchantCode, RefNo,
 *     Amount, Currency, Signature, ResponseURL, BackendURL, ...) to iPay88's
 *     entry page. There is no "create bill" API: the browser carries it.
 *  2. The buyer pays on iPay88. iPay88 POSTs the result to BackendURL
 *     (server to server, retried until we answer "RECEIVEOK") and sends the
 *     browser back to ResponseURL with the same fields.
 *  3. A missed or failed callback is settled by Requery (enquiry), which
 *     answers "00" for a successful payment.
 *
 * Signatures (SHA256, hex):
 *   request:  MerchantKey + MerchantCode + RefNo + Amount + Currency
 *   response: MerchantKey + MerchantCode + PaymentId + RefNo + Amount + Currency + Status
 * Amount is written without "." or "," ("1,278.99" → "127899").
 *
 * With IPAY88_ENTRY_URL empty, the entry and requery pages are the local mock
 * (MockIpay88Server). Set the official URLs and your merchant code and key to
 * use the real iPay88. The money lands in SkillMatch's iPay88 account and is
 * settled to its bank, so trainers are paid later (deferred mode).
 */
class Ipay88Gateway implements AcknowledgesWebhooks, ChecksPaymentStatus, PaymentGateway, ReportsProcessingFee
{
    public const SIGNATURE_TYPES = ['SHA256', 'HMACSHA512'];

    public function name(): string
    {
        return 'ipay88';
    }

    public function createCheckout(Order $order, Payment $payment, string $callbackUrl, string $returnUrl): CheckoutSession
    {
        $this->config();

        // RefNo: unique per payment attempt (iPay88 allows 30 characters).
        $refNo = 'SM'.$payment->id.'-'.Str::upper(Str::random(6));

        // Our own page renders the auto-submitting form to iPay88.
        return new CheckoutSession($refNo, route('ipay88.redirect', ['payment' => $payment->id]));
    }

    /**
     * The fields our redirect page POSTs to iPay88's entry page.
     *
     * @return array<string, string>
     */
    public function paymentRequestFields(Payment $payment): array
    {
        $config = $this->config();
        $order = $payment->order()->with('buyer', 'training')->firstOrFail();
        $amount = self::formatAmount($payment->amount_sen);

        return [
            'MerchantCode' => $config['merchant_code'],
            'PaymentId' => '', // empty: the buyer picks a method on iPay88's page
            'RefNo' => (string) $payment->gateway_reference,
            'Amount' => $amount,
            'Currency' => 'MYR',
            'ProdDesc' => Str::limit("{$order->training->title} ({$order->reference})", 100, ''),
            'UserName' => $order->buyer->name,
            'UserEmail' => $order->buyer->email,
            // The PoC's users have no phone number; iPay88 requires one.
            'UserContact' => $order->buyer->phone ?? $config['default_phone'],
            'Remark' => $order->reference,
            'Lang' => 'UTF-8',
            'SignatureType' => $config['signature_type'],
            'Signature' => self::requestSignature($config, (string) $payment->gateway_reference, $amount, 'MYR'),
            'ResponseURL' => route('payment.return', ['payment' => $payment->id]),
            'BackendURL' => route('webhooks.handle', ['gateway' => 'ipay88']),
        ];
    }

    /** Where the payment form is posted: iPay88's entry page, or the mock. */
    public function entryUrl(): string
    {
        return $this->config()['entry_url'] ?: route('ipay88-mock.entry');
    }

    public function usesMock(): bool
    {
        return empty(config('skillmatch.gateways.ipay88.entry_url'));
    }

    /** iPay88's backend POST (and the same fields on the browser return). */
    public function parseWebhook(Request $request): WebhookResult
    {
        $config = $this->config();
        $data = $request->only(['MerchantCode', 'PaymentId', 'RefNo', 'Amount', 'Currency', 'Remark', 'TransId', 'AuthCode', 'Status', 'ErrDesc', 'Signature', 'CCName', 'CCNo', 'S_bankname', 'S_country']);
        $data = array_map(fn ($v) => (string) $v, $data);

        if (($data['MerchantCode'] ?? '') !== $config['merchant_code']) {
            throw new InvalidWebhookSignature('iPay88 callback is for another merchant code');
        }

        $expected = self::responseSignature($config, $data['PaymentId'] ?? '', $data['RefNo'] ?? '', $data['Amount'] ?? '', $data['Currency'] ?? '', $data['Status'] ?? '');
        if (! hash_equals($expected, strtolower($data['Signature'] ?? ''))) {
            throw new InvalidWebhookSignature('iPay88 callback signature mismatch');
        }

        $status = ($data['Status'] ?? '') === '1' ? WebhookResult::PAID : WebhookResult::FAILED;

        return new WebhookResult(
            reference: $data['RefNo'] ?? '',
            status: $status,
            amountSen: $status === WebhookResult::PAID ? self::toSen($data['Amount'] ?? null) : null,
            eventKey: ($data['TransId'] ?: $data['RefNo']).':'.$data['Status'],
            payload: $data,
            gatewayPaymentId: ($data['TransId'] ?? '') !== '' ? $data['TransId'] : null,
            message: ($data['ErrDesc'] ?? '') !== '' ? $data['ErrDesc'] : null,
        );
    }

    /** iPay88 re-posts the backend callback until the reply body is exactly "RECEIVEOK". */
    public function webhookAcknowledgement(string $outcome): Response
    {
        return response('RECEIVEOK', 200, ['Content-Type' => 'text/plain']);
    }

    /** Requery: iPay88 answers with a short plain-text status. */
    public function paymentStatus(Payment $payment): ?WebhookResult
    {
        if (! $payment->gateway_reference) {
            return null;
        }

        $config = $this->config();
        $amount = self::formatAmount($payment->amount_sen);
        $answer = $this->requery($config['merchant_code'], $payment->gateway_reference, $amount);

        $status = match ($answer) {
            '00' => WebhookResult::PAID,
            'Payment Fail' => WebhookResult::FAILED,
            default => null, // Payment Pending, Record not found, Haven't Paid, ...
        };

        if ($answer === 'Incorrect amount' || $answer === 'Invalid parameters') {
            Log::warning('iPay88 requery refused', ['payment' => $payment->id, 'answer' => $answer]);
        }

        if ($status === null) {
            return null;
        }

        return new WebhookResult(
            reference: $payment->gateway_reference,
            status: $status,
            // "00" means paid in full: requery already checked the amount.
            amountSen: $status === WebhookResult::PAID ? $payment->amount_sen : null,
            eventKey: "requery:{$payment->gateway_reference}:{$answer}",
            payload: ['requery' => $answer],
        );
    }

    public function refund(Payment $payment, int $amountSen, string $idempotencyKey, array $metadata = []): RefundResult
    {
        return new RefundResult(
            RefundResult::MANUAL_REQUIRED,
            message: 'iPay88 has no refund API for this integration. Request the refund in the iPay88 merchant portal.',
        );
    }

    /**
     * Mock only: a simulated fee by payment channel. The real iPay88 reports
     * fees in its settlement report, not by API, so this is null there.
     */
    public function processingFee(Payment $payment): ?int
    {
        if (! $this->usesMock() || ! $payment->gateway_reference) {
            return null;
        }

        $channel = app(MockIpay88Server::class)->channelFor($this->config()['merchant_code'], $payment->gateway_reference);
        $fee = config("skillmatch.gateways.ipay88.mock_fees.{$channel}");
        if (! $fee) {
            return null;
        }

        $sen = (int) round($payment->amount_sen * (float) $fee['percent'] / 100);

        return min($payment->amount_sen, max($sen, (int) ($fee['min_sen'] ?? 0)));
    }

    private function requery(string $merchantCode, string $refNo, string $amount): string
    {
        // The mock runs in this app. PHP's built-in server handles one request
        // at a time, so calling ourselves over HTTP would hang: ask it directly.
        if ($this->usesMock()) {
            return app(MockIpay88Server::class)->requery($merchantCode, $refNo, $amount);
        }

        return trim(Http::asForm()->timeout(20)->post($this->config()['requery_url'], [
            'MerchantCode' => $merchantCode,
            'RefNo' => $refNo,
            'Amount' => $amount,
        ])->throw()->body());
    }

    /** @param  array{merchant_key: string, merchant_code: string, signature_type: string}  $config */
    public static function requestSignature(array $config, string $refNo, string $amount, string $currency): string
    {
        return self::hash($config, $config['merchant_key'].$config['merchant_code'].$refNo.self::amountDigits($amount).$currency);
    }

    /** @param  array{merchant_key: string, merchant_code: string, signature_type: string}  $config */
    public static function responseSignature(array $config, string $paymentId, string $refNo, string $amount, string $currency, string $status): string
    {
        return self::hash($config, $config['merchant_key'].$config['merchant_code'].$paymentId.$refNo.self::amountDigits($amount).$currency.$status);
    }

    /** 127899 sen → "1,278.99", the way iPay88 expects the Amount field. */
    public static function formatAmount(int $sen): string
    {
        return number_format(intdiv($sen, 100)).'.'.str_pad((string) ($sen % 100), 2, '0', STR_PAD_LEFT);
    }

    /** "1,278.99" → 127899 sen, without going through a float. */
    public static function toSen(?string $amount): ?int
    {
        if (! preg_match('/^(\d{1,3}(?:,\d{3})*|\d+)\.(\d{2})$/', trim((string) $amount), $m)) {
            return null;
        }

        return (int) str_replace(',', '', $m[1]) * 100 + (int) $m[2];
    }

    private static function amountDigits(string $amount): string
    {
        return str_replace(['.', ','], '', $amount);
    }

    private static function hash(array $config, string $source): string
    {
        // HMACSHA512 is iPay88's newer signature type. Confirm the exact
        // source string in the integration guide iPay88 sends you.
        return match ($config['signature_type']) {
            'HMACSHA512' => hash_hmac('sha512', $source, $config['merchant_key']),
            default => hash('sha256', $source),
        };
    }

    private function config(): array
    {
        $config = config('skillmatch.gateways.ipay88');

        foreach (['merchant_code', 'merchant_key'] as $key) {
            if (empty($config[$key])) {
                throw new RuntimeException('iPay88 is not configured: set IPAY88_'.strtoupper($key).' in .env');
            }
        }
        if (! in_array($config['signature_type'], self::SIGNATURE_TYPES, true)) {
            throw new RuntimeException('IPAY88_SIGNATURE_TYPE must be SHA256 or HMACSHA512');
        }
        if (! empty($config['entry_url']) && empty($config['requery_url'])) {
            throw new RuntimeException('Set IPAY88_REQUERY_URL together with IPAY88_ENTRY_URL');
        }

        return $config;
    }
}
