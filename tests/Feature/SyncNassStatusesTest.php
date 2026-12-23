<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use LeviLabs\LaravelNass\Models\NassGatewayPayment;
use LeviLabs\LaravelNass\Models\NassWalletTransaction;

it('reaches every pending gateway payment even when the first one keeps failing', function () {
    NassGatewayPayment::query()->create(['order_id' => 'ORD-STUCK', 'status' => 'pending']);
    NassGatewayPayment::query()->create(['order_id' => 'ORD-PAID', 'status' => 'pending']);

    Http::fake([
        '*/auth/merchant/login' => Http::response(['access_token' => 'gateway-token']),
        '*/transaction/ORD-STUCK/checkStatus' => Http::response(['message' => 'Not found'], 404),
        '*/transaction/ORD-PAID/checkStatus' => Http::response(['data' => ['orderId' => 'ORD-PAID', 'responseCode' => '00', 'actionCode' => '0']]),
    ]);

    $this->travel(1)->minutes();
    $this->artisan('nass:sync-gateway-statuses', ['--limit' => 1])->assertSuccessful();
    $this->travel(1)->minutes();
    $this->artisan('nass:sync-gateway-statuses', ['--limit' => 1])->assertSuccessful();

    expect(NassGatewayPayment::query()->where('order_id', 'ORD-PAID')->value('status'))->toBe('completed');
});

it('reaches every pending wallet transaction even when the first one keeps failing', function () {
    NassWalletTransaction::query()->create(['transaction_id' => 'TX-STUCK', 'order_id' => 'W-1', 'status' => 'pending']);
    NassWalletTransaction::query()->create(['transaction_id' => 'TX-PAID', 'order_id' => 'W-2', 'status' => 'pending']);

    Http::fake([
        '*/login' => Http::response(['responseCode' => 0, 'data' => ['access_token' => 'wallet-token']]),
        '*/checkTransaction' => fn ($request) => $request['data']['transactionId'] === 'TX-PAID'
            ? Http::response(['responseCode' => 0, 'data' => ['transactionId' => 'TX-PAID', 'transactionStatus' => 'SUCCESS']])
            : Http::response(['message' => 'Not found'], 404),
    ]);

    $this->travel(1)->minutes();
    $this->artisan('nass:sync-wallet-statuses', ['--limit' => 1])->assertSuccessful();
    $this->travel(1)->minutes();
    $this->artisan('nass:sync-wallet-statuses', ['--limit' => 1])->assertSuccessful();

    expect(NassWalletTransaction::query()->where('transaction_id', 'TX-PAID')->value('status'))->toBe('completed');
});
