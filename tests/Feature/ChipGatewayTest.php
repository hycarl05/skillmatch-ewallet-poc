<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Training;
use App\Models\User;
use App\Payments\Chip\MockChipServer;
use App\Payments\Gateways\ChipGateway;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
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

        $cnf = storage_path('framework/cache/test-openssl.cnf');
        file_put_contents($cnf, "[req]\ndistinguished_name = dn\n[dn]\n");
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $cnf]);
        openssl_sign($body, $forged, $other, OPENSSL_ALGO_SHA256);
        unlink($cnf);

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

    public function test_declined_payment_turns_failed_through_the_status_check(): void
    {
        $order = $this->buy();
        $id = $order->payments()->value('gateway_reference');

        $this->post(route('chip-mock.pay', ['id' => $id]), ['method' => 'fpx', 'outcome' => 'fail'])
            ->assertOk()->assertSee('No success callback');

        $this->as($order->buyer)->getJson("/api/orders/{$order->id}")->assertOk()->assertJsonPath('status', 'failed');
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
        $gateway = app(ChipGateway::class);

        // Not paid yet: CHIP refuses.
        $this->assertSame('failed', $gateway->refund($payment, 100, 'k1')->status);

        $this->post(route('chip-mock.pay', ['id' => $payment->gateway_reference]), ['method' => 'fpx', 'outcome' => 'success']);

        $this->assertSame('succeeded', $gateway->refund($payment, 1000, 'k2')->status);
        $this->assertSame('partially_refunded', app(MockChipServer::class)->find($payment->gateway_reference)['status']);
        $this->assertSame('failed', $gateway->refund($payment, $payment->amount_sen, 'k3')->status); // more than what's left
        $this->assertSame('succeeded', $gateway->refund($payment, $payment->amount_sen - 1000, 'k4')->status);
        $this->assertSame('refunded', app(MockChipServer::class)->find($payment->gateway_reference)['status']);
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
        config([
            'skillmatch.gateways.chip.brand_id' => 'brand-123',
            'skillmatch.gateways.chip.secret_key' => 'sk-test',
            'skillmatch.gateways.chip.base_url' => 'https://chip.test/api/v1',
        ]);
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

    private function as(User $user): static
    {
        return $this->withHeader('X-Demo-User', (string) $user->id);
    }
}
