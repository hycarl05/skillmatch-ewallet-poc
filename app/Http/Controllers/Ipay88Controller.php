<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Payments\Gateways\Ipay88Gateway;
use App\Payments\Ipay88\MockIpay88Server;
use Illuminate\Http\Request;

/**
 * iPay88 pages:
 *  - redirect: our page that POSTs the signed payment request to iPay88
 *    (the real entry page, or the mock below);
 *  - mock entry / complete: the local stand-in for iPay88's payment page.
 */
class Ipay88Controller extends Controller
{
    public function redirect(Payment $payment, Ipay88Gateway $gateway)
    {
        abort_unless($payment->gateway === 'ipay88', 404);

        if ($payment->status !== 'pending') {
            return redirect()->route('payment.return', ['payment' => $payment->id]);
        }

        return view('ipay88.redirect', [
            'action' => $gateway->entryUrl(),
            'fields' => $gateway->paymentRequestFields($payment),
            'mock' => $gateway->usesMock(),
        ]);
    }

    /** Mock of iPay88's entry page: check the request, then show the payment page. */
    public function mockEntry(Request $request, MockIpay88Server $server)
    {
        abort_unless(app(Ipay88Gateway::class)->usesMock(), 404);

        $fields = array_map(fn ($v) => (string) $v, $request->only(MockIpay88Server::REQUEST_FIELDS));

        if ($error = $server->validateRequest($fields)) {
            return response()->view('ipay88.mock-error', ['error' => $error, 'fields' => $fields], 400);
        }

        $server->open($fields);

        return view('ipay88.mock-pay', [
            'fields' => $fields,
            'methods' => MockIpay88Server::METHODS,
            // A PaymentId in the request preselects the method, like on iPay88.
            'selected' => isset(MockIpay88Server::METHODS[$fields['PaymentId'] ?? '']) ? $fields['PaymentId'] : '16',
        ]);
    }

    /** The buyer chose an outcome: post the backend callback, then send the browser back. */
    public function mockComplete(Request $request, MockIpay88Server $server)
    {
        abort_unless(app(Ipay88Gateway::class)->usesMock(), 404);

        $fields = array_map(fn ($v) => (string) $v, (array) $request->input('request', []));
        $choice = $request->validate([
            'outcome' => ['required', 'in:success,fail,cancel'],
            'payment_id' => ['required', 'in:'.implode(',', array_keys(MockIpay88Server::METHODS))],
        ]);

        // The page could have been edited: check the request again, like iPay88 would.
        if ($error = $server->validateRequest($fields)) {
            return response()->view('ipay88.mock-error', ['error' => $error, 'fields' => $fields], 400);
        }

        $response = $server->complete($fields, $choice['payment_id'], $choice['outcome']);

        // This mock posts the backend callback for successful payments only;
        // failures reach the merchant through the browser return and requery.
        $backend = [];
        if ($choice['outcome'] === 'success' && ($fields['BackendURL'] ?? '') !== '' && ! $request->boolean('skip_backend')) {
            $backend[] = $server->postBackend($fields['BackendURL'], $response);
            if ($request->boolean('duplicate')) {
                $backend[] = $server->postBackend($fields['BackendURL'], $response); // iPay88 retries
            }
        }

        return view('ipay88.mock-return', [
            'action' => $fields['ResponseURL'],
            'response' => $response,
            'backend' => $backend,
            'skipped' => $choice['outcome'] === 'success' && $request->boolean('skip_backend'),
        ]);
    }
}
