<?php

/*
|--------------------------------------------------------------------------
| SkillMatch e-wallet PoC settings
|--------------------------------------------------------------------------
|
| All money is stored as integer sen (RM1.00 = 100). Never use floats.
|
*/

return [

    // SkillMatch's commission on every training sale, in percent of the training price.
    'platform_fee_percent' => (float) env('SKILLMATCH_PLATFORM_FEE_PERCENT', 10),

    'skillpoints' => [
        // How many sen one SkillPoint is worth as a discount. 1 = 100 points per RM1.
        'sen_per_point' => (int) env('SKILLPOINTS_SEN_PER_POINT', 1),

        // Points earned per RM1 paid, credited when the buyer confirms the training.
        'earn_per_ringgit' => (int) env('SKILLPOINTS_EARN_PER_RINGGIT', 1),

        // Design decision for the PoC: the SkillPoints discount is paid out of
        // SkillMatch's commission, so the trainer's share never shrinks.
        // That means the discount can never be bigger than the platform fee.
    ],

    // Days after the trainer marks a training complete before the order is
    // confirmed automatically (deferred payout mode only).
    'auto_confirm_days' => (int) env('SKILLMATCH_AUTO_CONFIRM_DAYS', 3),

    'refunds' => [
        // How long after confirming a training the buyer can still ask for a
        // refund. Before confirmation they can always ask. SkillMatch approves
        // every request, and can refund at any time itself.
        'request_window_days' => (int) env('SKILLMATCH_REFUND_WINDOW_DAYS', 14),

        // The most a buyer can ask back, in % of what they paid, by how far the
        // order has gone (refunds already made count towards it). SkillMatch
        // can still refund more itself, e.g. when the trainer was at fault.
        'buyer_max_percent' => [
            'paid' => (int) env('SKILLMATCH_REFUND_MAX_BEFORE_COMPLETION', 100),
            'completed' => (int) env('SKILLMATCH_REFUND_MAX_AFTER_COMPLETION', 50),
            'confirmed' => (int) env('SKILLMATCH_REFUND_MAX_AFTER_COMPLETION', 50),
        ],

        // The gateway keeps its processing fee when money is refunded. Each
        // refund carries its share of that fee (fee x refunded / paid), paid by:
        //   buyer      - changed their mind: deducted from what they get back
        //   trainer    - trainer cancelled or didn't deliver: owed by the
        //                trainer, kept from their next payout
        //   skillmatch - goodwill: SkillMatch absorbs it
        'fee_paid_by' => ['buyer', 'trainer', 'skillmatch'],
    ],

    // Gateway used when the checkout request doesn't name one.
    'default_gateway' => env('PAYMENT_GATEWAY', 'fake'),

    /*
    | Payout modes
    | - instant:  the gateway splits the payment at collection time and pays
    |             trainers straight away (Billplz / ToyyibPay split payment).
    | - deferred: the trainer's share is held until the training is completed
    |             and confirmed, then paid out (Stripe Connect / Xendit
    |             xenPlatform / CHIP Collect + Send style).
    */
    'gateways' => [
        'fake' => [
            'class' => App\Payments\Gateways\FakeGateway::class,
            'payout_modes' => ['instant', 'deferred'], // the simulator can show both
            'secret' => env('FAKE_GATEWAY_SECRET', 'local-fake-gateway-secret'),
            // Simulated processing fee, so fee rules can be tried locally.
            'fee_percent' => (float) env('FAKE_GATEWAY_FEE_PERCENT', 3),
            'fee_fixed_sen' => (int) env('FAKE_GATEWAY_FEE_FIXED_SEN', 100),
        ],
        'billplz' => [
            'class' => App\Payments\Gateways\BillplzGateway::class,
            'payout_modes' => ['instant'], // split is configured on the collection, done at collection time
            'sandbox' => (bool) env('BILLPLZ_SANDBOX', true),
            'api_key' => env('BILLPLZ_API_KEY'),
            'x_signature' => env('BILLPLZ_X_SIGNATURE'),
            'collection_id' => env('BILLPLZ_COLLECTION_ID'),
        ],
        'chip' => [
            'class' => App\Payments\Gateways\ChipGateway::class,
            'payout_modes' => ['deferred'], // collect into SkillMatch's CHIP balance, pay out later with CHIP Send
            'base_url' => env('CHIP_BASE_URL', 'https://gate.chip-in.asia/api/v1'),
            'brand_id' => env('CHIP_BRAND_ID'),
            'secret_key' => env('CHIP_SECRET_KEY'),
            // PEM for verifying callback signatures. Empty: fetched from CHIP's
            // GET /public_key/ and cached for a day.
            'public_key' => env('CHIP_PUBLIC_KEY'),
            // Public address for CHIP's callbacks when this app's own has a port
            // (CHIP rejects those), e.g. a tunnel: https://abc.example/api/webhooks/chip
            'callback_url' => env('CHIP_CALLBACK_URL'),
            // With CHIP_SECRET_KEY empty, the local mock plays CHIP (no account needed).
            'mock_brand_id' => 'mock-brand',
            // Mock only: simulated fees by payment method, from CHIP's published
            // pricing (chip-in.asia/pricing, checked Dec 2026). Confirm your rates.
            'mock_fees' => [
                'fpx' => ['fixed_sen' => (int) env('CHIP_MOCK_FEE_FPX_SEN', 100)],
                'fpx_b2b1' => ['fixed_sen' => (int) env('CHIP_MOCK_FEE_FPX_B2B1_SEN', 200)],
                'card' => ['percent' => (float) env('CHIP_MOCK_FEE_CARD_PERCENT', 2.0)],
                // Placeholder: CHIP's e-wallet rate wasn't on the pricing page.
                'ewallet' => ['percent' => (float) env('CHIP_MOCK_FEE_EWALLET_PERCENT', 1.5)],
            ],
        ],
        'leanx' => [
            'class' => App\Payments\Gateways\LeanxGateway::class,
            'payout_modes' => ['deferred'], // collected into SkillMatch's LeanX account, paid out later
            'base_url' => env('LEANX_BASE_URL', 'https://api.leanx.dev'), // production: https://api.leanx.io
            'auth_token' => env('LEANX_AUTH_TOKEN'),
            'hash_key' => env('LEANX_HASH_KEY'),   // verifies callbacks; signs requests when X-Signature is on
            'uuid' => env('LEANX_UUID'),           // only needed for X-Signature
            'x_signature' => (bool) env('LEANX_X_SIGNATURE', false),
            'collection_uuid' => env('LEANX_COLLECTION_UUID'),
            'default_phone' => env('LEANX_DEFAULT_PHONE', '0123456789'),
        ],
        'ipay88' => [
            'class' => App\Payments\Gateways\Ipay88Gateway::class,
            'payout_modes' => ['deferred'], // collected into SkillMatch's iPay88 account, settled to its bank, paid out later
            // Empty entry_url = the local mock (no iPay88 account needed). For
            // the real iPay88, set the URLs from the integration guide and the
            // merchant code and key iPay88 gives you.
            'entry_url' => env('IPAY88_ENTRY_URL'),
            'requery_url' => env('IPAY88_REQUERY_URL'),
            'merchant_code' => env('IPAY88_MERCHANT_CODE', 'M00001'),
            'merchant_key' => env('IPAY88_MERCHANT_KEY', 'mock-merchant-key'),
            'signature_type' => env('IPAY88_SIGNATURE_TYPE', 'SHA256'), // SHA256 or HMACSHA512
            'default_phone' => env('IPAY88_DEFAULT_PHONE', '0123456789'),
            // Mock only: simulated fees by channel. iPay88 publishes no rate
            // card; card and FPX are the SME-plan rates reported by third-party
            // sites (Dec 2026), not confirmed by iPay88. iPay88 also reportedly
            // charges ~RM488 setup and ~RM500 a year, which aren't booked here.
            // Put the rates from your iPay88 quote.
            'mock_fees' => [
                'card' => ['percent' => (float) env('IPAY88_MOCK_FEE_CARD_PERCENT', 2.7), 'min_sen' => 0],
                'fpx' => ['percent' => (float) env('IPAY88_MOCK_FEE_FPX_PERCENT', 2.6), 'min_sen' => (int) env('IPAY88_MOCK_FEE_FPX_MIN_SEN', 60)],
                // Placeholder: no reported e-wallet rate found.
                'ewallet' => ['percent' => (float) env('IPAY88_MOCK_FEE_EWALLET_PERCENT', 2.6), 'min_sen' => 0],
            ],
        ],
        'stripe' => [
            'class' => App\Payments\Gateways\StripeGateway::class,
            'payout_modes' => ['deferred'], // separate charges and transfers: held in SkillMatch's Stripe balance until confirmed
            'payout_provider' => 'stripe',  // Connect transfers to the trainer's Express account
            'publishable_key' => env('STRIPE_KEY'),
            'secret_key' => env('STRIPE_SECRET_KEY'),
            'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        ],
    ],

    // Payout provider used to pay trainers in deferred mode.
    'payout_provider' => env('PAYOUT_PROVIDER', 'fake'),

];
