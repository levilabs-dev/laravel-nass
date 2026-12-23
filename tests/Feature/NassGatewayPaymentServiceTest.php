<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use LeviLabs\LaravelNass\Data\Gateway\CreateTransactionData;
use LeviLabs\LaravelNass\Exceptions\NassGatewayException;
use LeviLabs\LaravelNass\Facades\NassGatewayPayment;
use LeviLabs\LaravelNass\Models\NassGatewayPayment as NassGatewayPaymentModel;

it('creates a portal transaction and persists it', function () {
    Http::fake([
        'uat-gateway.nass.iq:9746/auth/merchant/login' => Http::response([
            'success' => true,
            'data' => ['access_token' => 'gateway-token'],
        ]),
        'uat-gateway.nass.iq:9746/transaction' => Http::response([
            'success' => true,
            'data' => [
                'url' => 'https://3dsecure.nass.iq/gateway/pay',
                'pSign' => 'abc123',
                'transactionParams' => ['ORDER' => 'ORD-1'],
            ],
        ]),
    ]);

    $created = NassGatewayPayment::create(new CreateTransactionData(
        orderId: 'ORD-1',
        orderDesc: 'Test order',
        amount: 150.0,
    ));

    expect($created->paymentUrl)->toBe('https://3dsecure.nass.iq/gateway/pay')
        ->and($created->pSign)->toBe('abc123');

    expect(NassGatewayPaymentModel::query()->where('order_id', 'ORD-1')->exists())->toBeTrue();
});

it('checks gateway transaction status', function () {
    Http::fake([
        'uat-gateway.nass.iq:9746/auth/merchant/login' => Http::response([
            'data' => ['access_token' => 'gateway-token'],
        ]),
        'uat-gateway.nass.iq:9746/transaction/ORD-2/checkStatus' => Http::response([
            'success' => true,
            'data' => [
                'orderId' => 'ORD-2',
                'responseCode' => '00',
                'actionCode' => '0',
                'statusMsg' => 'Approved',
                'rrn' => 'RRN123',
            ],
        ]),
    ]);

    $status = NassGatewayPayment::status('ORD-2');

    expect($status->isApproved())->toBeTrue()
        ->and($status->rrn)->toBe('RRN123');
});

it('caches gateway access tokens between requests', function () {
    Http::fake([
        'uat-gateway.nass.iq:9746/auth/merchant/login' => Http::response([
            'access_token' => 'cached-token',
        ]),
        'uat-gateway.nass.iq:9746/transaction/ORD-3/checkStatus' => Http::response([
            'data' => ['orderId' => 'ORD-3', 'responseCode' => '05', 'actionCode' => '1'],
        ]),
    ]);

    NassGatewayPayment::status('ORD-3');
    NassGatewayPayment::status('ORD-3');

    Http::assertSentCount(3);
});

it('fetches a new token once when the cached one is rejected', function () {
    Cache::put('nass.gateway.token.default', 'expired-token', 600);

    Http::fake([
        '*/auth/merchant/login' => Http::response(['access_token' => 'fresh-token']),
        '*/transaction/ORD-4/checkStatus' => fn ($request) => $request->hasHeader('Authorization', 'Bearer fresh-token')
            ? Http::response(['data' => ['orderId' => 'ORD-4', 'responseCode' => '00', 'actionCode' => '0']])
            : Http::response(['message' => 'Unauthorized'], 401),
    ]);

    expect(NassGatewayPayment::status('ORD-4')->isApproved())->toBeTrue();
});

it('throws when the gateway accepts the order without a payment url', function () {
    Http::fake([
        '*/auth/merchant/login' => Http::response(['access_token' => 'gateway-token']),
        '*/transaction' => Http::response(['success' => false, 'message' => 'Duplicate order']),
    ]);

    NassGatewayPayment::create(new CreateTransactionData(orderId: 'ORD-5', orderDesc: 'Test', amount: 150.0));
})->throws(NassGatewayException::class, 'Duplicate order');

it('stores payment urls longer than 255 characters', function () {
    expect(Schema::getColumnType('nass_gateway_payments', 'payment_url'))->toBe('text')
        ->and(Schema::getColumnType('nass_wallet_transactions', 'checkout_url'))->toBe('text')
        ->and(Schema::getColumnType('nass_wallet_transactions', 'wallet_token'))->toBe('text');
});

it('encodes the order id in the status url', function () {
    Http::fake([
        '*/auth/merchant/login' => Http::response(['access_token' => 'gateway-token']),
        '*' => Http::response(['data' => []]),
    ]);

    NassGatewayPayment::status('ORD/../6?x=1');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/transaction/ORD%2F..%2F6%3Fx%3D1/checkStatus'));
});

it('retries status checks but never a transaction creation', function () {
    config()->set('nass.gateway.http.retry_times', 3);
    config()->set('nass.gateway.http.retry_sleep_ms', 0);

    Http::fake([
        '*/auth/merchant/login' => Http::response(['access_token' => 'gateway-token']),
        '*/transaction' => Http::response(['message' => 'Server error'], 500),
        '*/transaction/ORD-7/checkStatus' => Http::sequence()
            ->push(['message' => 'Server error'], 500)
            ->push(['data' => ['orderId' => 'ORD-7', 'responseCode' => '00', 'actionCode' => '0']]),
    ]);

    expect(fn () => NassGatewayPayment::create(new CreateTransactionData(orderId: 'ORD-7', orderDesc: 'Test', amount: 150.0)))
        ->toThrow(NassGatewayException::class);
    expect(Http::recorded(fn ($request) => str_ends_with($request->url(), '/transaction')))->toHaveCount(1)
        ->and(NassGatewayPayment::status('ORD-7')->isApproved())->toBeTrue();
});
