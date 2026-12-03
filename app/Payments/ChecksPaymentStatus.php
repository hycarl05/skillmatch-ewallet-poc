<?php

namespace App\Payments;

use App\Models\Payment;

/**
 * A gateway we can ask directly whether a payment went through: the backup
 * for a webhook that never arrived (e.g. `stripe listen` wasn't running).
 * The answer comes from the gateway's API, never from the browser.
 */
interface ChecksPaymentStatus
{
    /** The payment's status at the gateway, in the same shape as a webhook; null if unknown. */
    public function paymentStatus(Payment $payment): ?WebhookResult;
}
