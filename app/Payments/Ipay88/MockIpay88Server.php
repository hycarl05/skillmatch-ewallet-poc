<?php

namespace App\Payments\Ipay88;

use App\Http\Controllers\WebhookController;
use App\Payments\Gateways\Ipay88Gateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Plays the iPay88 side of the integration, so the whole flow can be tried
 * without an iPay88 account: it checks the payment request like iPay88 does,
 * remembers each transaction, answers requery, and builds the signed
 * response that goes to BackendURL and ResponseURL.
 *
 * It knows the merchant key because iPay88 does too. It is not iPay88:
 * passing here does not prove the real integration works.
 */
class MockIpay88Server
{
    /**
     * Payment methods the mock offers. The IDs are for the demo only; use the
     * PaymentId list in the integration guide iPay88 gives you.
     */
    public const METHODS = [
        '2' => ['name' => 'Credit / debit card (MYR)', 'channel' => 'card', 'bank' => 'Visa / Mastercard'],
        '16' => ['name' => 'FPX online banking', 'channel' => 'fpx', 'bank' => 'Maybank2u'],
        '20' => ['name' => 'CIMB Clicks', 'channel' => 'fpx', 'bank' => 'CIMB Bank'],
        '538' => ['name' => "Touch 'n Go eWallet", 'channel' => 'ewallet', 'bank' => "Touch 'n Go"],
        '210' => ['name' => 'Boost', 'channel' => 'ewallet', 'bank' => 'Boost'],
    ];

    public const REQUEST_FIELDS = ['MerchantCode', 'PaymentId', 'RefNo', 'Amount', 'Currency', 'ProdDesc', 'UserName', 'UserEmail', 'UserContact', 'Remark', 'Lang', 'SignatureType', 'Signature', 'ResponseURL', 'BackendURL'];

    /**
     * The error iPay88 would show for this payment request, or null if it's valid.
     *
     * @param  array<string, mixed>  $fields
     */
    public function validateRequest(array $fields): ?string
    {
        $config = $this->config();

        foreach (['MerchantCode', 'RefNo', 'Amount', 'Currency', 'ProdDesc', 'UserName', 'UserEmail', 'UserContact', 'Signature', 'ResponseURL'] as $required) {
            if (trim((string) ($fields[$required] ?? '')) === '') {
                return "Invalid parameters ({$required} is missing)";
            }
        }

        if ($fields['MerchantCode'] !== $config['merchant_code']) {
            return 'Invalid Merchant';
        }
        if (strlen($fields['RefNo']) > 30) {
            return 'Invalid parameters (RefNo is longer than 30 characters)';
        }
        if ($fields['Currency'] !== 'MYR') {
            return 'Invalid parameters (Currency must be MYR for this merchant)';
        }
        if (Ipay88Gateway::toSen($fields['Amount']) === null || Ipay88Gateway::toSen($fields['Amount']) < 100) {
            return 'Invalid parameters (Amount must look like 1,278.99 and be at least 1.00)';
        }

        $type = ($fields['SignatureType'] ?? '') ?: 'SHA256';
        if (! in_array($type, Ipay88Gateway::SIGNATURE_TYPES, true)) {
            return 'Invalid parameters (SignatureType)';
        }

        $expected = Ipay88Gateway::requestSignature(['signature_type' => $type] + $config, $fields['RefNo'], $fields['Amount'], $fields['Currency']);
        if (! hash_equals($expected, strtolower((string) $fields['Signature']))) {
            return 'Signature not match';
        }

        if (($this->transaction($fields['MerchantCode'], $fields['RefNo'])['status'] ?? null) === '1') {
            return 'Duplicate reference number (this RefNo was already paid)';
        }

        return null;
    }

    /** iPay88 has the request: until the buyer finishes, requery says it's pending. */
    public function open(array $fields): void
    {
        $existing = $this->transaction($fields['MerchantCode'], $fields['RefNo']);

        $this->store($fields['MerchantCode'], $fields['RefNo'], [
            'status' => $existing['status'] ?? 'pending',
            'amount' => $fields['Amount'],
            'payment_id' => $existing['payment_id'] ?? null,
        ]);
    }

    /**
     * The buyer finished on the payment page. Returns the signed response
     * iPay88 posts to BackendURL and ResponseURL.
     *
     * @param  'success'|'fail'|'cancel'  $outcome
     * @return array<string, string>
     */
    public function complete(array $fields, string $paymentId, string $outcome): array
    {
        $config = ['signature_type' => ($fields['SignatureType'] ?? '') ?: 'SHA256'] + $this->config();
        $method = self::METHODS[$paymentId] ?? self::METHODS['16'];
        $status = $outcome === 'success' ? '1' : '0';
        $transId = 'T'.str_pad((string) random_int(0, 9_999_999_999), 10, '0', STR_PAD_LEFT);
        $isCard = $method['channel'] === 'card';

        $response = [
            'MerchantCode' => $fields['MerchantCode'],
            'PaymentId' => $paymentId,
            'RefNo' => $fields['RefNo'],
            'Amount' => $fields['Amount'],
            'Currency' => $fields['Currency'],
            'Remark' => (string) ($fields['Remark'] ?? ''),
            'TransId' => $transId,
            'AuthCode' => $status === '1' && $isCard ? (string) random_int(100000, 999999) : '',
            'Status' => $status,
            'ErrDesc' => match ($outcome) {
                'success' => '',
                'cancel' => 'Customer Cancel Transaction',
                default => 'Transaction declined by bank',
            },
            'Signature' => Ipay88Gateway::responseSignature($config, $paymentId, $fields['RefNo'], $fields['Amount'], $fields['Currency'], $status),
            'CCName' => $isCard ? Str::upper((string) $fields['UserName']) : '',
            'CCNo' => $isCard ? '411111XXXXXX1111' : '',
            'S_bankname' => $method['bank'],
            'S_country' => 'MY',
        ];

        // A buyer who cancels never paid: requery keeps saying "not paid".
        $this->store($fields['MerchantCode'], $fields['RefNo'], [
            'status' => $outcome === 'cancel' ? 'pending' : $status,
            'amount' => $fields['Amount'],
            'payment_id' => $paymentId,
            'trans_id' => $transId,
        ]);

        return $response;
    }

    /**
     * POST the response to BackendURL like iPay88 does, and return the
     * merchant's reply (iPay88 retries until it is "RECEIVEOK").
     */
    public function postBackend(string $backendUrl, array $response): string
    {
        $ours = route('webhooks.handle', ['gateway' => 'ipay88']);

        try {
            if (rtrim($backendUrl, '/') === rtrim($ours, '/')) {
                // Same app: call the controller directly. PHP's built-in
                // server handles one request at a time, so HTTP would hang.
                $reply = App::call(WebhookController::class, [
                    'gateway' => 'ipay88',
                    'request' => Request::create($backendUrl, 'POST', $response),
                ]);

                return trim((string) $reply->getContent());
            }

            return trim(Http::asForm()->timeout(10)->post($backendUrl, $response)->body());
        } catch (Throwable $e) {
            return 'error: '.$e->getMessage();
        }
    }

    /** Requery (enquiry): the plain-text answers iPay88 documents. */
    public function requery(string $merchantCode, string $refNo, string $amount): string
    {
        if ($merchantCode === '' || $refNo === '' || $amount === '') {
            return 'Invalid parameters';
        }

        $transaction = $this->transaction($merchantCode, $refNo);
        if (! $transaction) {
            return 'Record not found';
        }
        if (Ipay88Gateway::toSen($transaction['amount']) !== Ipay88Gateway::toSen($amount)) {
            return 'Incorrect amount';
        }

        return match ($transaction['status']) {
            '1' => '00',
            '0' => 'Payment Fail',
            default => 'Payment Pending',
        };
    }

    /** card / fpx / ewallet, for the simulated fee; null before the buyer chose. */
    public function channelFor(string $merchantCode, string $refNo): ?string
    {
        $paymentId = $this->transaction($merchantCode, $refNo)['payment_id'] ?? null;

        return $paymentId ? (self::METHODS[$paymentId]['channel'] ?? null) : null;
    }

    public function transaction(string $merchantCode, string $refNo): ?array
    {
        return Cache::get($this->key($merchantCode, $refNo));
    }

    private function store(string $merchantCode, string $refNo, array $transaction): void
    {
        Cache::put($this->key($merchantCode, $refNo), $transaction, now()->addDays(90));
    }

    private function key(string $merchantCode, string $refNo): string
    {
        return "ipay88-mock:{$merchantCode}:{$refNo}";
    }

    private function config(): array
    {
        return config('skillmatch.gateways.ipay88');
    }
}
