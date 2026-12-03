<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Refund;
use App\Models\Training;
use App\Models\User;
use App\Payments\Chip\MockChipServer;
use App\Payments\Gateways\ChipGateway;
use App\Payments\InvalidWebhookSignature;
use App\Services\OrderService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** CHIP Collect against the local mock (RSA-signed callbacks, status check, refunds), plus real-mode HTTP calls. */
class ChipGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        config([
            'skillmatch.gateways.chip.brand_id' => null,
            'skillmatch.gateways.chip.secret_key' => null,
            'skillmatch.gateways.chip.public_key' => null,
        ]);
    }

    public function test_checkout_creates_a_purchase_on_the_mock(): void
    {
        $order = $this->buy();
        $payment = $order->payments()->first();
        $purchase = app(MockChipServer::class)->find($payment->gateway_reference);

        $this->assertSame('created', $purchase['status']);
        $this->assertSame($order->amount_sen, $purchase['purchase']['total']);
        $this->assertSame(route('chip-mock.checkout', ['id' => $payment->gateway_reference]), $payment->checkout_url);
        $this->assertStringEndsWith('/api/webhooks/chip', $purchase['success_callback']);

        $this->get($payment->checkout_url)->assertOk()->assertSee('CHIP Collect checkout (mock)');
    }

    public function test_paying_sends_a_signed_callback_and_marks_the_order_paid_once(): void
    {
        $order = $this->buy();
        $id = $order->payments()->value('gateway_reference');

        $this->post(route('chip-mock.pay', ['id' => $id]), ['method' => 'fpx', 'outcome' => 'success', 'duplicate' => 1])
            ->assertOk()
            ->assertSee('Success callback 1', false)
            ->assertSee('200 {&quot;result&quot;:&quot;paid&quot;}', false)
            ->assertSee('200 {&quot;result&quot;:&quot;duplicate&quot;}', false);

        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $this->assertSame(100, $order->payments()->value('gateway_fee_sen')); // FPX: RM1 flat
    }

    public function test_callback_signed_with_another_key_is_rejected(): void
    {
        $order = $this->buy();
        $purchase = app(MockChipServer::class)->find($order->payments()->value('gateway_reference'));
        $purchase['status'] = 'paid';
        $body = json_encode($purchase);

        [$other] = $this->keyPair();
        openssl_sign($body, $forged, $other, OPENSSL_ALGO_SHA256);

        $this->call('POST', '/api/webhooks/chip', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => base64_encode($forged)], content: $body)
            ->assertStatus(401);
        $this->call('POST', '/api/webhooks/chip', server: ['CONTENT_TYPE' => 'application/json'], content: $body)->assertStatus(401);

        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
    }

    public function test_missed_callback_is_settled_by_the_status_check(): void
    {
        $order = $this->buy();
        $id = $order->payments()->value('gateway_reference');

        $this->post(route('chip-mock.pay', ['id' => $id]), ['method' => 'card', 'outcome' => 'success', 'skip_callback' => 1])
            ->assertOk()->assertSee('Callback skipped');
        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);

        $this->as($order->buyer)->getJson("/api/orders/{$order->id}")->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame((int) round($order->amount_sen * 0.02), $order->payments()->value('gateway_fee_sen')); // card 2%
    }

    public function test_a_declined_attempt_leaves_the_order_payable_and_a_retry_pays_it(): void
    {
        $order = $this->buy();
        $id = $order->payments()->value('gateway_reference');

        $this->post(route('chip-mock.pay', ['id' => $id]), ['method' => 'fpx', 'outcome' => 'fail'])
            ->assertOk()->assertSee('No success callback');

        // CHIP reports 'error' for one failed attempt; the purchase can still be paid.
        $this->as($order->buyer)->getJson("/api/orders/{$order->id}")->assertOk()->assertJsonPath('status', 'pending_payment');
        $this->assertSame('pending', $order->payments()->value('status'));

        $this->post(route('chip-mock.pay', ['id' => $id]), ['method' => 'card', 'outcome' => 'success'])->assertOk();

        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $this->assertCount(2, app(MockChipServer::class)->find($id)['transaction_data']['attempts']);
    }

    public function test_cancelled_purchase_turns_failed_through_the_status_check(): void
    {
        $order = $this->buy();
        $id = $order->payments()->value('gateway_reference');

        $this->post(route('chip-mock.pay', ['id' => $id]), ['method' => 'fpx', 'outcome' => 'cancel'])->assertOk();

        $this->as($order->buyer)->getJson("/api/orders/{$order->id}")->assertOk()->assertJsonPath('status', 'failed');
    }

    /** Every CHIP PurchaseStatus, from docs.chip-in.asia/openapi/chip-collect.yaml. */
    public static function purchaseStatuses(): array
    {
        return [
            'created' => ['created', 'pending'],
            'sent' => ['sent', 'pending'],
            'viewed' => ['viewed', 'pending'],
            'one failed attempt' => ['error', 'pending'],
            'attempt blocked by fraud check' => ['blocked', 'pending'],
            'overdue but payable' => ['overdue', 'pending'],
            'hold' => ['hold', 'pending'],
            'preauthorized' => ['preauthorized', 'pending'],
            'pending_execute' => ['pending_execute', 'pending'],
            'pending_charge' => ['pending_charge', 'pending'],
            'pending_capture' => ['pending_capture', 'pending'],
            'pending_release' => ['pending_release', 'pending'],
            'paid' => ['paid', 'paid'],
            'card cleared after payment' => ['cleared', 'paid'],
            'card settled after payment' => ['settled', 'paid'],
            'refund in progress' => ['pending_refund', 'paid'],
            'refunded' => ['refunded', 'paid'],
            'chargeback' => ['chargeback', 'paid'],
            'cancelled' => ['cancelled', 'failed'],
            'expired' => ['expired', 'failed'],
            'hold released' => ['released', 'failed'],
        ];
    }

    #[DataProvider('purchaseStatuses')]
    public function test_every_chip_status_maps_to_the_right_result(string $chipStatus, string $expected): void
    {
        $this->assertSame($expected, ChipGateway::purchaseResult(['id' => 'p1', 'status' => $chipStatus])->status);
    }

    public function test_missed_callback_on_a_settled_card_payment_is_settled_by_the_status_check(): void
    {
        $order = $this->buy();
        $id = $order->payments()->value('gateway_reference');

        $this->post(route('chip-mock.pay', ['id' => $id]), ['method' => 'card', 'outcome' => 'success', 'skip_callback' => 1])->assertOk();

        // By the time the status check runs, CHIP has moved the card payment on to 'settled'.
        Cache::put("chip-mock:purchase:{$id}", ['status' => 'settled'] + app(MockChipServer::class)->find($id), now()->addDay());

        $this->as($order->buyer)->getJson("/api/orders/{$order->id}")->assertOk()->assertJsonPath('status', 'paid');
    }

    public function test_purchase_cannot_be_paid_twice(): void
    {
        $order = $this->buy();
        $id = $order->payments()->value('gateway_reference');

        $this->post(route('chip-mock.pay', ['id' => $id]), ['method' => 'fpx', 'outcome' => 'success'])->assertOk();
        $this->post(route('chip-mock.pay', ['id' => $id]), ['method' => 'fpx', 'outcome' => 'success'])->assertSessionHasErrors('purchase');
    }

    public function test_refunds_go_through_the_mock_api(): void
    {
        $order = $this->buy();
        $payment = $order->payments()->first();
        $mock = app(MockChipServer::class);

        // Not paid yet: CHIP refuses.
        $this->assertSame('failed', app(ChipGateway::class)->refund($payment, 100, 'k1')->status);

        $this->post(route('chip-mock.pay', ['id' => $payment->gateway_reference]), ['method' => 'fpx', 'outcome' => 'success']);

        $this->as($this->admin())->postJson("/api/orders/{$order->id}/refunds", ['amount_sen' => 1000, 'reason' => 'One session cancelled'])->assertOk();
        $this->assertSame('succeeded', Refund::latest('id')->value('status'));
        $this->assertSame('refunded', $mock->find($payment->gateway_reference)['status']); // CHIP: full or partial
        $this->assertSame(1000, $mock->find($payment->gateway_reference)['refunded_amount']);

        // The booked refund matches what CHIP refunded, so the next one goes through.
        $this->as($this->admin())->postJson("/api/orders/{$order->id}/refunds", ['amount_sen' => $payment->amount_sen - 1000, 'reason' => 'The rest'])->assertOk();
        $this->assertSame('succeeded', Refund::latest('id')->value('status'));
        $this->assertSame($payment->amount_sen, $mock->find($payment->gateway_reference)['refunded_amount']);
    }

    public function test_retrying_a_refund_that_chip_made_despite_a_timeout_does_not_refund_twice(): void
    {
        $this->useRealKeys();
        $paid = fn (int $refundable) => ['id' => 'pur_1', 'status' => 'paid', 'purchase' => ['total' => 45000], 'refundable_amount' => $refundable];
        Http::fake([
            'chip.test/api/v1/purchases/' => Http::response(['id' => 'pur_1', 'checkout_url' => 'https://chip.test/p/pur_1/'], 201),
            'chip.test/api/v1/purchases/pur_1/' => Http::sequence()
                ->push($paid(45000))  // check before the first attempt: nothing refunded yet
                ->push($paid(0)),     // check before the retry: CHIP did refund after all
            'chip.test/api/v1/purchases/pur_1/refund/' => Http::failedConnection(), // CHIP refunds, but the reply never arrives
        ]);

        $order = $this->buy();
        $payment = $order->payments()->first();
        $this->assertSame(45000, $payment->amount_sen);
        app(OrderService::class)->applyWebhook('chip', ChipGateway::purchaseResult($paid(45000)));
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);

        $this->as($this->admin())->postJson("/api/orders/{$order->id}/refunds", ['amount_sen' => 45000, 'reason' => 'Cancelled'])->assertOk();
        $refund = Refund::latest('id')->firstOrFail();
        $this->assertSame('failed', $refund->status);

        $this->as($this->admin())->postJson("/api/refunds/{$refund->id}/retry")->assertOk();
        $refund->refresh();
        $this->assertSame('manual_required', $refund->status);
        $this->assertStringContainsString('RM 450.00', $refund->failure_reason);

        // The refund was posted to CHIP once, never on the retry.
        $this->assertCount(1, Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/purchases/pur_1/refund/')));

        $this->as($this->admin())->postJson("/api/refunds/{$refund->id}/mark-sent", ['reference' => 'chip-refund-1'])->assertOk();
        $this->assertSame('succeeded', $refund->fresh()->status);
    }

    public function test_mock_rejects_a_bad_purchase_request(): void
    {
        [$status, $body] = app(MockChipServer::class)->handle('POST', '/purchases/', [
            'brand_id' => 'someone-else',
            'client' => ['email' => 'not-an-email'],
            'purchase' => ['products' => [['name' => 'x', 'price' => 12.5]]],
        ]);

        $this->assertSame(400, $status);
        $this->assertArrayHasKey('brand_id', $body);
        $this->assertArrayHasKey('client', $body);
        $this->assertArrayHasKey('purchase', $body);
    }

    public function test_real_keys_call_chip_over_http(): void
    {
        $this->useRealKeys();
        Http::fake([
            'chip.test/api/v1/purchases/' => Http::response(['id' => 'pur_1', 'checkout_url' => 'https://chip.test/p/pur_1/'], 201),
            'chip.test/api/v1/purchases/pur_1/' => Http::response(['id' => 'pur_1', 'status' => 'paid', 'purchase' => ['total' => 45000]]),
        ]);

        $order = $this->buy();
        $payment = $order->payments()->first();
        $this->assertSame('https://chip.test/p/pur_1/', $payment->checkout_url);

        $result = app(ChipGateway::class)->paymentStatus($payment);
        $this->assertSame('paid', $result->status);
        $this->assertNull(app(ChipGateway::class)->processingFee($payment));
        $this->get(route('chip-mock.checkout', ['id' => 'pur_1']))->assertNotFound();

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://chip.test/api/v1/purchases/'
            && $r->hasHeader('Authorization', 'Bearer sk-test')
            && $r['brand_id'] === 'brand-123');
    }

    public function test_a_callback_url_with_a_port_stops_checkout_with_a_clear_error(): void
    {
        $this->useRealKeys();
        Http::fake();
        URL::forceRootUrl('http://127.0.0.1:8000');

        $this->as(User::where('name', 'like', 'Aisyah%')->firstOrFail())->postJson('/api/orders', [
            'training_id' => Training::where('title', 'like', 'Laravel for Beginners%')->firstOrFail()->id,
            'gateway' => 'chip',
            'payout_mode' => 'deferred',
        ])->assertUnprocessable()->assertJsonPath('errors.gateway.0', fn (string $m) => str_contains($m, 'CHIP_CALLBACK_URL'));

        Http::assertNothingSent();
    }

    public function test_chip_callback_url_sends_callbacks_to_a_public_address(): void
    {
        $this->useRealKeys();
        config(['skillmatch.gateways.chip.callback_url' => 'https://tunnel.example/api/webhooks/chip']);
        Http::fake(['chip.test/api/v1/purchases/' => Http::response(['id' => 'pur_1', 'checkout_url' => 'https://chip.test/p/pur_1/'], 201)]);
        URL::forceRootUrl('http://127.0.0.1:8000');

        $this->buy();

        Http::assertSent(fn (HttpRequest $r) => $r['success_callback'] === 'https://tunnel.example/api/webhooks/chip'
            && str_starts_with($r['success_redirect'], 'http://127.0.0.1:8000/'));
    }

    public function test_the_public_key_is_fetched_from_chip_and_cached(): void
    {
        $this->useRealKeys();
        [$private, $public] = $this->keyPair();
        Http::fake(['chip.test/api/v1/public_key/' => Http::response(json_encode($public), 200, ['Content-Type' => 'application/json'])]);

        $gateway = app(ChipGateway::class);
        $this->assertSame('paid', $gateway->parseWebhook($this->signedCallback($private))->status);
        $this->assertSame('paid', $gateway->parseWebhook($this->signedCallback($private))->status);

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer sk-test'));
    }

    public function test_a_rotated_public_key_is_fetched_again_but_forgeries_cannot_flood_chip(): void
    {
        $this->useRealKeys();
        [, $oldPublic] = $this->keyPair();
        [$newPrivate, $newPublic] = $this->keyPair();
        [$forger] = $this->keyPair();
        Http::fake(['chip.test/api/v1/public_key/' => Http::sequence()
            ->push(json_encode($oldPublic), 200, ['Content-Type' => 'application/json'])
            ->push(json_encode($newPublic), 200, ['Content-Type' => 'application/json'])]);

        $gateway = app(ChipGateway::class);
        $this->assertSame('paid', $gateway->parseWebhook($this->signedCallback($newPrivate))->status);
        Http::assertSentCount(2);

        try {
            $gateway->parseWebhook($this->signedCallback($forger));
            $this->fail('A forged callback was accepted.');
        } catch (InvalidWebhookSignature) {
        }
        Http::assertSentCount(2);
    }

    public function test_an_unreachable_public_key_endpoint_rejects_the_callback(): void
    {
        $this->useRealKeys();
        [$private] = $this->keyPair();
        Http::fake(['chip.test/api/v1/public_key/' => Http::response(['detail' => 'Invalid token'], 401)]);

        $this->expectExceptionMessage('CHIP_PUBLIC_KEY');
        app(ChipGateway::class)->parseWebhook($this->signedCallback($private));
    }

    /** Real-mode keys against a fake CHIP, served from a public address (CHIP refuses ports). */
    private function useRealKeys(): void
    {
        config([
            'skillmatch.gateways.chip.brand_id' => 'brand-123',
            'skillmatch.gateways.chip.secret_key' => 'sk-test',
            'skillmatch.gateways.chip.base_url' => 'https://chip.test/api/v1',
        ]);
        URL::forceRootUrl('https://skillmatch.test');
    }

    /** @return array{0: \OpenSSLAsymmetricKey, 1: string} */
    private function keyPair(): array
    {
        // OpenSSL needs a config file to make keys; Windows PHP often has none.
        $cnf = storage_path('framework/cache/test-openssl.cnf');
        file_put_contents($cnf, "[req]\ndistinguished_name = dn\n[dn]\n");
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $cnf]);
        unlink($cnf);

        return [$key, openssl_pkey_get_details($key)['key']];
    }

    private function signedCallback(\OpenSSLAsymmetricKey $private): Request
    {
        $body = json_encode(['id' => 'pur_1', 'status' => 'paid', 'purchase' => ['total' => 45000]]);
        openssl_sign($body, $signature, $private, OPENSSL_ALGO_SHA256);

        return Request::create('/api/webhooks/chip', 'POST', server: ['HTTP_X_SIGNATURE' => base64_encode($signature)], content: $body);
    }

    private function buy(): Order
    {
        $training = Training::where('title', 'like', 'Laravel for Beginners%')->firstOrFail();

        $id = $this->as(User::where('name', 'like', 'Aisyah%')->firstOrFail())->postJson('/api/orders', [
            'training_id' => $training->id,
            'gateway' => 'chip',
            'payout_mode' => 'deferred',
        ])->assertCreated()->json('order.id');

        return Order::findOrFail($id);
    }

    private function admin(): User
    {
        return User::where('role', 'platform')->firstOrFail();
    }

    private function as(User $user): static
    {
        return $this->withHeader('X-Demo-User', (string) $user->id);
    }
}
