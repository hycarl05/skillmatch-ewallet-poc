<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Training;
use App\Models\User;
use App\Payments\Gateways\LeanxGateway;
use App\Payments\WebhookResult;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** LeanX checkout, signed callbacks and the status check. LeanX's API is faked. */
class LeanxGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const HASH_KEY = 'test-hash-key';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        config([
            'skillmatch.gateways.leanx.auth_token' => 'LP-TEST|uuid|token',
            'skillmatch.gateways.leanx.hash_key' => self::HASH_KEY,
            'skillmatch.gateways.leanx.collection_uuid' => 'CL-TEST-LNP',
            'skillmatch.gateways.leanx.x_signature' => false,
        ]);
    }

    public function test_checkout_creates_a_bill_and_sends_the_buyer_to_leanx(): void
    {
        Http::fake(['api.leanx.dev/*' => Http::response($this->billResponse())]);

        $order = $this->buy();
        $payment = $order->payments()->first();

        $this->assertStringStartsWith("SM{$payment->id}-", $payment->gateway_reference);
        $this->assertSame('https://payment.leanx.dev/collection?id=abc', $payment->checkout_url);

        Http::assertSent(function (HttpRequest $request) use ($payment, $order) {
            return str_starts_with($request->url(), 'https://api.leanx.dev/api/v1/merchant/create-bill-page?invoice_no=')
                && $request->hasHeader('auth-token', 'LP-TEST|uuid|token')
                && $request['collection_uuid'] === 'CL-TEST-LNP'
                && $request['invoice_ref'] === $payment->gateway_reference
                && abs($request['amount'] - $order->amount_sen / 100) < 0.001
                && str_ends_with($request['callback_url'], '/api/webhooks/leanx');
        });
    }

    public function test_checkout_fails_cleanly_when_leanx_refuses(): void
    {
        Http::fake(['api.leanx.dev/*' => Http::response(['response_code' => 8411, 'description' => 'Collection UUID Not Exist'])]);

        $this->startCheckout()->assertStatus(422)->assertJsonPath('errors.gateway.0', fn ($m) => str_contains($m, 'Collection UUID Not Exist'));
    }

    public function test_signed_callback_marks_the_order_paid_once(): void
    {
        Http::fake(['api.leanx.dev/*' => Http::response($this->billResponse())]);
        $order = $this->buy();
        $reference = $order->payments()->value('gateway_reference');

        $body = ['data' => $this->jwt($this->callbackPayload($reference, $order->amount_sen)), 'response_code' => 2100];

        $this->postJson('/api/webhooks/leanx', $body)->assertOk()->assertJson(['result' => 'paid']);
        $this->postJson('/api/webhooks/leanx', $body)->assertOk()->assertJson(['result' => 'duplicate']);

        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    public function test_callback_signed_with_another_key_is_rejected(): void
    {
        Http::fake(['api.leanx.dev/*' => Http::response($this->billResponse())]);
        $order = $this->buy();
        $reference = $order->payments()->value('gateway_reference');

        $forged = $this->jwt($this->callbackPayload($reference, $order->amount_sen), 'someone-elses-key');

        $this->postJson('/api/webhooks/leanx', ['data' => $forged])->assertStatus(401);
        $this->postJson('/api/webhooks/leanx', ['data' => 'not-a-jwt'])->assertStatus(401);
        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
    }

    public function test_viewing_the_order_asks_leanx_when_the_callback_never_came(): void
    {
        Http::fake(['api.leanx.dev/*' => Http::sequence()
            ->push($this->billResponse())
            ->push(['response_code' => 2000, 'description' => 'SUCCESS', 'data' => ['transaction_details' => [
                'invoice_no' => 'BP123', 'invoice_status' => 'SUCCESS', 'amount' => '450.00',
            ]]]),
        ]);
        $order = $this->buy();

        $this->as($order->buyer)->getJson("/api/orders/{$order->id}")->assertOk()->assertJsonPath('status', 'paid');

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/api/v1/merchant/manual-checking-transaction?invoice_no='));
    }

    public function test_status_check_treats_record_not_found_as_still_pending(): void
    {
        Http::fake(['api.leanx.dev/*' => Http::response(['response_code' => 2111, 'description' => 'Record Not Found'])]);

        $payment = new \App\Models\Payment(['gateway_reference' => 'SM1-ABCDEF']);

        $this->assertNull(app(LeanxGateway::class)->paymentStatus($payment));
    }

    public function test_x_signature_headers_are_sent_when_enabled(): void
    {
        config(['skillmatch.gateways.leanx.x_signature' => true, 'skillmatch.gateways.leanx.uuid' => 'merchant-uuid']);
        Http::fake(['api.leanx.dev/*' => Http::response($this->billResponse())]);

        $this->buy();

        Http::assertSent(function (HttpRequest $request) {
            $expected = LeanxGateway::requestSignature(
                'POST', 'merchant-uuid', '/api/v1/merchant/create-bill-page',
                (int) $request->header('x-timestamp')[0], 'LP-TEST|uuid|token', $request->header('x-nonce')[0], self::HASH_KEY,
            );

            return $request->header('x-signature')[0] === $expected;
        });
    }

    public static function statuses(): array
    {
        return [
            ['SUCCESS', WebhookResult::PAID],
            ['success', WebhookResult::PAID],
            ['FAILED', WebhookResult::FAILED],
            ['PENDING', WebhookResult::PENDING],
            ['ACTIVE', WebhookResult::PENDING],
            [null, WebhookResult::PENDING],
        ];
    }

    #[DataProvider('statuses')]
    public function test_status_mapping(?string $leanx, string $expected): void
    {
        $this->assertSame($expected, LeanxGateway::mapStatus($leanx));
    }

    public function test_ringgit_strings_convert_to_sen_without_floats(): void
    {
        $this->assertSame(45620, LeanxGateway::toSen('456.20'));
        $this->assertSame(45620, LeanxGateway::toSen('456.2'));
        $this->assertSame(11900, LeanxGateway::toSen(119.0));
        $this->assertSame(500, LeanxGateway::toSen('5'));
        $this->assertNull(LeanxGateway::toSen('abc'));
    }

    private function buy(): Order
    {
        $id = $this->startCheckout()->assertCreated()->json('order.id');

        return Order::findOrFail($id);
    }

    private function startCheckout()
    {
        $training = Training::where('title', 'like', 'Laravel for Beginners%')->firstOrFail();

        return $this->as(User::where('name', 'like', 'Aisyah%')->firstOrFail())->postJson('/api/orders', [
            'training_id' => $training->id,
            'gateway' => 'leanx',
            'payout_mode' => 'deferred',
        ]);
    }

    private function as(User $user): static
    {
        return $this->withHeader('X-Demo-User', (string) $user->id);
    }

    private function billResponse(): array
    {
        return ['response_code' => 2000, 'description' => 'SUCCESS', 'data' => [
            'collection_uuid' => 'CL-TEST-LNP',
            'redirect_url' => 'https://payment.leanx.dev/collection?id=abc',
            'bill_no' => 'ignored',
        ]];
    }

    private function callbackPayload(string $reference, int $amountSen): array
    {
        return [
            'invoice_no' => 'BP1701155880uBMwB9q0',
            'client_data' => ['merchant_invoice_no' => $reference],
            'invoice_status' => 'SUCCESS',
            'amount' => sprintf('%d.%02d', intdiv($amountSen, 100), $amountSen % 100),
            'fpx_transaction_id' => 'FPX123',
        ];
    }

    private function jwt(array $payload, string $key = self::HASH_KEY): string
    {
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $head = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = $b64(json_encode($payload));

        return "{$head}.{$body}.".$b64(hash_hmac('sha256', "{$head}.{$body}", $key, true));
    }
}
