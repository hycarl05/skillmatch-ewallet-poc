<?php

namespace App\Payments;

use Symfony\Component\HttpFoundation\Response;

/**
 * A gateway that expects a specific reply to a verified webhook, e.g. iPay88
 * keeps re-posting its backend callback until the body is "RECEIVEOK".
 * Gateways without this get the default JSON reply.
 */
interface AcknowledgesWebhooks
{
    /** @param  string  $outcome  what applying the webhook did (paid, duplicate, ignored, ...) */
    public function webhookAcknowledgement(string $outcome): Response;
}
