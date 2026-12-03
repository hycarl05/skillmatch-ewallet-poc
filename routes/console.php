<?php

use App\Services\OrderService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;

Artisan::command('orders:auto-confirm', function (OrderService $orders) {
    $count = $orders->autoConfirmDue();
    $this->info("Auto-confirmed {$count} order(s).");
})->purpose('Confirm completed trainings the buyer has not confirmed within the auto-confirm window');

Artisan::command('leanx:collection {title=SkillMatch trainings}', function (string $title) {
    $config = config('skillmatch.gateways.leanx');
    if (empty($config['auth_token'])) {
        $this->error('Set LEANX_AUTH_TOKEN in .env first.');

        return 1;
    }

    $http = Http::baseUrl($config['base_url'])->acceptJson()->withHeaders(['auth-token' => $config['auth_token']]);

    $merchant = $http->post('/api/v1/merchant/validate')->json();
    if ((int) ($merchant['response_code'] ?? 0) !== 2000) {
        $this->error('LeanX rejected the auth token: '.($merchant['description'] ?? 'no response'));

        return 1;
    }
    $this->info('Connected as '.($merchant['data']['merchant-name'] ?? 'unknown merchant'));

    $response = $http->post('/api/v1/merchant/create-payment-collection', [
        'title' => $title,
        'description' => 'SkillMatch training purchases',
        'enable_billing_address' => false,
    ])->json();

    $uuid = $response['data']['collection_uuid'] ?? null;
    if (! $uuid) {
        $this->error('Could not create the collection: '.($response['description'] ?? 'no response'));

        return 1;
    }

    $this->info("Put this in .env:\nLEANX_COLLECTION_UUID={$uuid}");
})->purpose('Check the LeanX credentials and create the payment collection bills are made under');

Schedule::command('orders:auto-confirm')->hourly();
