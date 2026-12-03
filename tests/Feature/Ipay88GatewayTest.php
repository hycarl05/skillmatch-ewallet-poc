<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Training;
use App\Models\User;
use App\Payments\Gateways\Ipay88Gateway;
use App\Payments\Ipay88\MockIpay88Server;
use App\Payments\RefundResult;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** iPay88 redirect flow against the local mock: request signature, backend callback, requery. */
class Ipay88GatewayTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIG = ['merchant_code' => 'M00001', 'merchant_key' => 'test-key', 'signature_type' => 'SHA256'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        config([
            'skillmatch.gateways.ipay88.entry_url' => null,
            'skillmatch.gateways.ipay88.requery_url' => null,
            'skillmatch.gateways.ipay88.merchant_code' => self::CONFIG['merchant_code'],
            'skillmatch.gateways.ipay88.merchant_key' => self::CONFIG['merchant_key'],
            'skillmatch.gateways.ipay88.signature_type' => 'SHA256',
        ]);
    }

    public function test_checkout_sends_the_buyer_to_a_signed_form_for_the_entry_page(): void
    {
        $order = $this->buy();
        $payment = $order->payments()->first();

        $this->assertStringStartsWith("SM{$payment->id}-", $payment->gateway_reference);
        $this->assertSame(route('ipay88.redirect', $payment), $payment->checkout_url);

        $fields = app(Ipay88Gateway::class)->paymentRequestFields($payment);
        $amount = Ipay88Gateway::formatAmount($order->amount_sen);
        $this->assertSame($amount, $fields['Amount']);
        $this->assertSame(
            hash('sha256', 'test-key'.'M00001'.$payment->gateway_reference.str_replace(['.', ','], '', $amount).'MYR'),
            $fields['Signature'],
        );

        $this->get($payment->checkout_url)->assertOk()
            ->assertSee('action="'.route('ipay88-mock.entry').'"', false)
            ->assertSee('value="'.$fields['Signature'].'"', false);
    }

    public function test_successful_payment_posts_the_backend_callback_and_marks_the_order_paid(): void
    {
        $order = $this->buy();
        $fields = $this->requestFields($order);

        $this->post(route('ipay88-mock.entry'), $fields)->assertOk()->assertSee('Request signature verified');

        $this->post(route('ipay88-mock.complete'), ['request' => $fields, 'payment_id' => '16', 'outcome' => 'success', 'duplicate' => 1])
            ->assertOk()
            ->assertSee('Backend callback 1: merchant replied', false)
            ->assertSee('RECEIVEOK')
            ->assertSee('action="'.$fields['ResponseURL'].'"', false);

        $order->refresh();
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertStringStartsWith('T', $order->payments()->value('gateway_payment_id'));
        // FPX placeholder fee: 1.5%, at least RM0.60.
        $this->assertSame(max(60, (int) round($order->amount_sen * 0.015)), $order->payments()->value('gateway_fee_sen'));
    }

    public function test_tampered_amount_is_rejected_on_the_entry_page(): void
    {
        $fields = $this->requestFields($this->buy());
        $fields['Amount'] = '1.00';

        $this->post(route('ipay88-mock.entry'), $fields)->assertStatus(400)->assertSee('Signature not match');
    }

    public function test_backend_callback_with_a_bad_signature_is_rejected(): void
    {
        $order = $this->buy();
        $response = $this->mockResponse($order, 'success');
        $response['Signature'] = str_repeat('0', 64);

        $this->post('/api/webhooks/ipay88', $response)->assertStatus(401);
        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);
    }

    public function test_response_signature_covers_the_payment_id(): void
    {
        $order = $this->buy();
        $response = $this->mockResponse($order, 'success');
        $response['PaymentId'] = '2'; // signed as 16

        $this->post('/api/webhooks/ipay88', $response)->assertStatus(401);
    }

    public function test_verified_callback_is_acknowledged_with_receiveok_even_when_repeated(): void
    {
        $order = $this->buy();
        $response = $this->mockResponse($order, 'success');

        $this->post('/api/webhooks/ipay88', $response)->assertOk()->assertSeeText('RECEIVEOK');
        $this->post('/api/webhooks/ipay88', $response)->assertOk()->assertSeeText('RECEIVEOK');
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    public function test_missed_backend_callback_is_settled_by_requery(): void
    {
        $order = $this->buy();
        $fields = $this->requestFields($order);
        $this->post(route('ipay88-mock.entry'), $fields)->assertOk();
        $this->post(route('ipay88-mock.complete'), ['request' => $fields, 'payment_id' => '538', 'outcome' => 'success', 'skip_backend' => 1])->assertOk();

        $this->assertSame(OrderStatus::PendingPayment, $order->fresh()->status);

        // The browser comes back (POST, no CSRF token) and the order page asks iPay88.
        $this->post(route('payment.return', $order->payments()->first()))->assertRedirect();
        $this->as($order->buyer)->getJson("/api/orders/{$order->id}")->assertOk()->assertJsonPath('status', 'paid');
    }

    public function test_declined_payment_is_marked_failed_by_requery(): void
    {
        $order = $this->buy();
        $fields = $this->requestFields($order);
        $this->post(route('ipay88-mock.entry'), $fields)->assertOk();
        $this->post(route('ipay88-mock.complete'), ['request' => $fields, 'payment_id' => '2', 'outcome' => 'fail'])
            ->assertOk()->assertSee('No backend callback');

        $this->as($order->buyer)->getJson("/api/orders/{$order->id}")->assertOk()->assertJsonPath('status', 'failed');
    }

    public function test_cancelled_payment_stays_pending(): void
    {
        $order = $this->buy();
        $fields = $this->requestFields($order);
        $this->post(route('ipay88-mock.entry'), $fields)->assertOk();
        $this->post(route('ipay88-mock.complete'), ['request' => $fields, 'payment_id' => '16', 'outcome' => 'cancel'])->assertOk();

        $this->as($order->buyer)->getJson("/api/orders/{$order->id}")->assertOk()->assertJsonPath('status', 'pending_payment');
    }

    public function test_requery_answers(): void
    {
        $server = app(MockIpay88Server::class);
        $order = $this->buy();
        $fields = $this->requestFields($order);

        $this->assertSame('Record not found', $server->requery('M00001', $fields['RefNo'], $fields['Amount']));
        $server->open($fields);
        $this->assertSame('Payment Pending', $server->requery('M00001', $fields['RefNo'], $fields['Amount']));
        $this->assertSame('Incorrect amount', $server->requery('M00001', $fields['RefNo'], '1.00'));
        $this->assertSame('Invalid parameters', $server->requery('M00001', '', $fields['Amount']));
    }

    public function test_real_mode_requeries_over_http(): void
    {
        config([
            'skillmatch.gateways.ipay88.entry_url' => 'https://ipay88.test/epayment/entry.asp',
            'skillmatch.gateways.ipay88.requery_url' => 'https://ipay88.test/epayment/enquiry.asp',
        ]);
        Http::fake(['ipay88.test/*' => Http::response("00\r\n")]);

        $payment = $this->buy()->payments()->first();
        $result = app(Ipay88Gateway::class)->paymentStatus($payment);

        $this->assertSame('paid', $result->status);
        Http::assertSent(fn ($r) => $r['RefNo'] === $payment->gateway_reference && $r['MerchantCode'] === 'M00001');
        $this->get(route('ipay88.redirect', $payment))->assertSee('action="https://ipay88.test/epayment/entry.asp"', false);
        $this->post(route('ipay88-mock.entry'), [])->assertNotFound();
    }

    public function test_refund_is_manual(): void
    {
        $payment = $this->buy()->payments()->first();

        $this->assertSame(RefundResult::MANUAL_REQUIRED, app(Ipay88Gateway::class)->refund($payment, 100, 'k')->status);
    }

    public function test_amounts_are_formatted_and_parsed_without_floats(): void
    {
        $this->assertSame('1,278.99', Ipay88Gateway::formatAmount(127899));
        $this->assertSame('1.05', Ipay88Gateway::formatAmount(105));
        $this->assertSame(127899, Ipay88Gateway::toSen('1,278.99'));
        $this->assertSame(127899, Ipay88Gateway::toSen('1278.99'));
        $this->assertNull(Ipay88Gateway::toSen('1278.9'));
        $this->assertNull(Ipay88Gateway::toSen('12,78.99'));
    }

    public function test_hmac_sha512_signature_type(): void
    {
        $config = ['signature_type' => 'HMACSHA512'] + self::CONFIG;

        $this->assertSame(
            hash_hmac('sha512', 'test-keyM00001SM1-ABC100MYR', 'test-key'),
            Ipay88Gateway::requestSignature($config, 'SM1-ABC', '1.00', 'MYR'),
        );
    }

    private function mockResponse(Order $order, string $outcome): array
    {
        $fields = $this->requestFields($order);

        return app(MockIpay88Server::class)->complete($fields, '16', $outcome);
    }

    private function requestFields(Order $order): array
    {
        return app(Ipay88Gateway::class)->paymentRequestFields($order->payments()->first());
    }

    private function buy(): Order
    {
        $training = Training::where('title', 'like', 'Laravel for Beginners%')->firstOrFail();

        $id = $this->as(User::where('name', 'like', 'Aisyah%')->firstOrFail())->postJson('/api/orders', [
            'training_id' => $training->id,
            'gateway' => 'ipay88',
            'payout_mode' => 'deferred',
        ])->assertCreated()->json('order.id');

        return Order::findOrFail($id);
    }

    private function as(User $user): static
    {
        return $this->withHeader('X-Demo-User', (string) $user->id);
    }
}
