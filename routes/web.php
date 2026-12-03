<?php

use App\Http\Controllers\ChipMockController;
use App\Http\Controllers\FakeGatewayController;
use App\Http\Controllers\Ipay88Controller;
use App\Http\Controllers\PaymentReturnController;
use Illuminate\Support\Facades\Route;

// Local gateway simulator's hosted payment page.
Route::get('fake-gateway/{payment}', [FakeGatewayController::class, 'show'])->name('fake-gateway.show');
Route::post('fake-gateway/{payment}', [FakeGatewayController::class, 'complete'])->name('fake-gateway.complete');

// iPay88: our page that posts the signed payment request to iPay88, and the
// local mock of iPay88's entry page (used while IPAY88_ENTRY_URL is empty).
Route::get('ipay88/redirect/{payment}', [Ipay88Controller::class, 'redirect'])->name('ipay88.redirect');
Route::post('ipay88-mock/epayment/entry.asp', [Ipay88Controller::class, 'mockEntry'])->name('ipay88-mock.entry');
Route::post('ipay88-mock/epayment/complete', [Ipay88Controller::class, 'mockComplete'])->name('ipay88-mock.complete');

// CHIP mock's hosted checkout page (used while CHIP_SECRET_KEY is empty).
Route::get('chip-mock/checkout/{id}', [ChipMockController::class, 'show'])->name('chip-mock.checkout');
Route::post('chip-mock/checkout/{id}', [ChipMockController::class, 'pay'])->name('chip-mock.pay');

// Where gateways send the buyer's browser back to. POST for iPay88, which
// returns the browser with a form post.
Route::match(['get', 'post'], 'payment/return/{payment}', PaymentReturnController::class)->name('payment.return');

// Everything else is the React app.
Route::view('/{any?}', 'app')->where('any', '(?!api/|up$).*');
