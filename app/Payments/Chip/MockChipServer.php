<?php

namespace App\Payments\Chip;

use App\Http\Controllers\WebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Plays CHIP Collect locally, so the CHIP flow can be tried without CHIP keys.
 * It answers the same API calls ChipGateway makes (create purchase, get
 * purchase, refund, public key), hosts a checkout page, and signs its
 * success callback with an RSA key the way CHIP does (X-Signature: base64
 * RSA-SHA256 of the body), so the real signature check runs.
 *
 * It is not CHIP: passing here does not prove the real integration works.
 */
class MockChipServer
{
    /** Statuses in which the buyer can still pay on the checkout page. */
    private const PAYABLE = ['created', 'error'];

    /** Payment methods on the mock checkout page. */
    public const METHODS = [
        'fpx' => ['name' => 'FPX online banking (personal)', 'channel' => 'fpx'],
        'fpx_b2b1' => ['name' => 'FPX corporate banking (B2B1)', 'channel' => 'fpx_b2b1'],
        'card' => ['name' => 'Credit / debit card', 'channel' => 'card'],
        'ewallet' => ['name' => 'E-wallet', 'channel' => 'ewallet'],
    ];

    /**
     * Handle one API call the way CHIP's REST API would.
     *
     * @return array{0: int, 1: array<string, mixed>} HTTP status and JSON body
     */
    public function handle(string $method, string $path, array $body = []): array
    {
        $path = '/'.trim($path, '/').'/';

        return match (true) {
            $method === 'POST' && $path === '/purchases/' => $this->createPurchase($body),
            $method === 'GET' && (bool) preg_match('#^/purchases/([\w-]+)/$#', $path, $m) => $this->getPurchase($m[1]),
            $method === 'POST' && (bool) preg_match('#^/purchases/([\w-]+)/refund/$#', $path, $m) => $this->refund($m[1], $body),
            $method === 'GET' && $path === '/public_key/' => [200, ['public_key' => $this->publicKey()]],
            default => [404, ['detail' => 'Not found.']],
        };
    }

    /** The buyer finished on the checkout page. Returns where CHIP sends the browser. */
    public function finish(string $id, string $method, string $outcome, bool $sendCallback = true, bool $duplicate = false): array
    {
        $purchase = $this->find($id);
        // Like CHIP, a failed attempt ('error') leaves the purchase payable.
        if (! $purchase || ! in_array($purchase['status'], self::PAYABLE, true)) {
            throw new RuntimeException('This purchase is not waiting for payment.');
        }

        $purchase['status'] = match ($outcome) {
            'success' => 'paid',
            'cancel' => 'cancelled',
            default => 'error',
        };
        // Newest attempt first, as CHIP lists them.
        $purchase['transaction_data'] = [
            'payment_method' => $method,
            'attempts' => [[
                'successful' => $outcome === 'success',
                'error' => $outcome === 'fail' ? ['code' => 'declined', 'message' => 'Transaction declined by bank'] : null,
            ], ...($purchase['transaction_data']['attempts'] ?? [])],
        ];
        if ($outcome === 'success') {
            $purchase['payment'] = ['amount' => $purchase['purchase']['total'], 'currency' => 'MYR', 'paid_on' => now()->timestamp];
        }
        $purchase['updated_on'] = now()->timestamp;
        $this->save($purchase);

        // CHIP calls success_callback for paid purchases only. Failures reach
        // the merchant through the redirect and a purchase status check.
        $callbacks = [];
        if ($outcome === 'success' && $sendCallback && ! empty($purchase['success_callback'])) {
            $callbacks[] = $this->postCallback($purchase);
            if ($duplicate) {
                $callbacks[] = $this->postCallback($purchase); // CHIP retries callbacks
            }
        }

        return [
            'redirect' => match ($outcome) {
                'success' => $purchase['success_redirect'] ?? null,
                'cancel' => $purchase['cancel_redirect'] ?? null,
                default => $purchase['failure_redirect'] ?? null,
            },
            'callbacks' => $callbacks,
        ];
    }

    public function find(string $id): ?array
    {
        return Cache::get("chip-mock:purchase:{$id}");
    }

    /** card / fpx / ..., for the simulated fee; null before the buyer paid. */
    public function channelFor(string $id): ?string
    {
        $method = $this->find($id)['transaction_data']['payment_method'] ?? null;

        return $method ? (self::METHODS[$method]['channel'] ?? null) : null;
    }

    /** Sign a body like CHIP: base64 of an RSA-SHA256 signature. */
    public function sign(string $body): string
    {
        openssl_sign($body, $signature, $this->keyPair()['private'], OPENSSL_ALGO_SHA256);

        return base64_encode($signature);
    }

    public function publicKey(): string
    {
        return $this->keyPair()['public'];
    }

    private function createPurchase(array $body): array
    {
        $errors = [];
        if (($body['brand_id'] ?? '') !== $this->brandId()) {
            $errors['brand_id'] = [['message' => 'Invalid brand_id.', 'code' => 'invalid']];
        }
        if (! filter_var($body['client']['email'] ?? null, FILTER_VALIDATE_EMAIL)) {
            $errors['client'] = ['email' => [['message' => 'Enter a valid email address.', 'code' => 'invalid']]];
        }
        $products = $body['purchase']['products'] ?? [];
        if (! is_array($products) || $products === []) {
            $errors['purchase'] = ['products' => [['message' => 'This field is required.', 'code' => 'required']]];
        }
        foreach ((array) $products as $product) {
            if (! is_int($product['price'] ?? null) || $product['price'] < 0 || ($product['name'] ?? '') === '') {
                $errors['purchase'] = ['products' => [['message' => 'Each product needs a name and an integer price in sen.', 'code' => 'invalid']]];
            }
        }
        if (($body['purchase']['currency'] ?? 'MYR') !== 'MYR') {
            $errors['purchase']['currency'] = [['message' => 'Currency not supported for this brand.', 'code' => 'invalid']];
        }
        if ($errors) {
            return [400, $errors];
        }

        $total = array_sum(array_map(fn ($p) => $p['price'] * (int) ($p['quantity'] ?? 1), $products));
        if ($total < 100) {
            return [400, ['purchase' => ['total' => [['message' => 'Minimum amount is RM1.00.', 'code' => 'min_value']]]]];
        }

        $id = (string) Str::uuid();
        $purchase = [
            'id' => $id,
            'type' => 'purchase',
            'status' => 'created',
            'brand_id' => $body['brand_id'],
            'reference' => (string) ($body['reference'] ?? ''),
            'client' => $body['client'],
            'purchase' => ['currency' => 'MYR', 'products' => $products, 'total' => $total],
            'payment' => null,
            'transaction_data' => ['payment_method' => null, 'attempts' => []],
            'refunded_amount' => 0,
            'success_callback' => $body['success_callback'] ?? null,
            'success_redirect' => $body['success_redirect'] ?? null,
            'failure_redirect' => $body['failure_redirect'] ?? null,
            'cancel_redirect' => $body['cancel_redirect'] ?? null,
            'checkout_url' => route('chip-mock.checkout', ['id' => $id]),
            'is_test' => true,
            'created_on' => now()->timestamp,
            'updated_on' => now()->timestamp,
        ];
        $this->save($purchase);

        return [201, $purchase];
    }

    private function getPurchase(string $id): array
    {
        $purchase = $this->find($id);
        if (! $purchase) {
            return [404, ['detail' => 'Not found.']];
        }

        // Like CHIP: how much of a paid purchase can still be refunded.
        $purchase['refundable_amount'] = in_array($purchase['status'], ['paid', 'refunded'], true)
            ? $purchase['purchase']['total'] - $purchase['refunded_amount']
            : 0;

        return [200, $purchase];
    }

    private function refund(string $id, array $body): array
    {
        $purchase = $this->find($id);
        if (! $purchase) {
            return [404, ['detail' => 'Not found.']];
        }
        if (! in_array($purchase['status'], ['paid', 'refunded'], true)) {
            return [400, ['__all__' => [['message' => "Purchase in status '{$purchase['status']}' can't be refunded.", 'code' => 'invalid_status']]]];
        }

        $remaining = $purchase['purchase']['total'] - $purchase['refunded_amount'];
        $amount = $body['amount'] ?? $remaining; // no amount = refund the rest
        if (! is_int($amount) || $amount < 1 || $amount > $remaining) {
            return [400, ['amount' => [['message' => "Amount must be between 1 and {$remaining}.", 'code' => 'invalid']]]];
        }

        $purchase['refunded_amount'] += $amount;
        $purchase['status'] = 'refunded'; // CHIP uses 'refunded' for full and partial refunds
        $purchase['updated_on'] = now()->timestamp;
        $this->save($purchase);

        return [200, [
            'id' => (string) Str::uuid(),
            'type' => 'payment',
            'payment_type' => 'refund',
            'related_to' => ['type' => 'purchase', 'id' => $id],
            'amount' => $amount,
            'currency' => 'MYR',
            'is_test' => true,
        ]];
    }

    /** POST the purchase to success_callback with CHIP's signature; returns the merchant's reply. */
    private function postCallback(array $purchase): string
    {
        $url = $purchase['success_callback'];
        $body = json_encode($purchase);
        $signature = $this->sign($body);

        try {
            if (rtrim($url, '/') === rtrim(route('webhooks.handle', ['gateway' => 'chip']), '/')) {
                // Same app: call the controller directly. PHP's built-in
                // server handles one request at a time, so HTTP would hang.
                $reply = App::call(WebhookController::class, [
                    'gateway' => 'chip',
                    'request' => Request::create($url, 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => $signature], content: $body),
                ]);

                return $reply->getStatusCode().' '.trim((string) $reply->getContent());
            }

            $reply = Http::withHeaders(['X-Signature' => $signature])->withBody($body, 'application/json')->timeout(10)->post($url);

            return $reply->status().' '.trim($reply->body());
        } catch (Throwable $e) {
            return 'error: '.$e->getMessage();
        }
    }

    private function save(array $purchase): void
    {
        Cache::put("chip-mock:purchase:{$purchase['id']}", $purchase, now()->addDays(90));
    }

    private function brandId(): string
    {
        return (string) (config('skillmatch.gateways.chip.brand_id') ?: config('skillmatch.gateways.chip.mock_brand_id'));
    }

    /**
     * The mock's RSA key pair, made once and kept in the cache.
     *
     * @return array{private: string, public: string}
     */
    private function keyPair(): array
    {
        return Cache::rememberForever('chip-mock:keypair', function () {
            // OpenSSL needs a config file to make keys; Windows PHP often has
            // none, so give it a minimal one.
            $cnf = storage_path('framework/cache/chip-mock-openssl-'.Str::random(8).'.cnf');
            file_put_contents($cnf, "[req]\ndistinguished_name = dn\n[dn]\n");

            try {
                $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $cnf];
                $key = openssl_pkey_new($options);
                if (! $key || ! openssl_pkey_export($key, $private, null, $options)) {
                    throw new RuntimeException('Could not create the CHIP mock signing key: '.openssl_error_string());
                }

                return ['private' => $private, 'public' => openssl_pkey_get_details($key)['key']];
            } finally {
                @unlink($cnf);
            }
        });
    }
}
