<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use LeviLabs\LaravelNass\Data\Gateway\GatewayCallbackData;
use LeviLabs\LaravelNass\Events\Gateway\GatewayNotifyReceived;
use LeviLabs\LaravelNass\Events\Gateway\GatewayPaymentCompleted;
use LeviLabs\LaravelNass\Exceptions\NassGatewayException;
use LeviLabs\LaravelNass\Facades\NassGatewayPayment;
use LeviLabs\LaravelNass\Models\NassGatewayPayment as NassGatewayPaymentModel;

/**
 * @param  array<string, mixed>  $status
 */
function fakeGatewayStatus(string $orderId, array $status): void
{
    Http::fake([
        '*/auth/merchant/login' => Http::response(['data' => ['access_token' => 'gateway-token']]),
        "*/transaction/{$orderId}/checkStatus" => Http::response(['data' => ['orderId' => $orderId, ...$status]]),
    ]);
}

function approvedNotification(string $orderId): Request
{
    return Request::create('/notify', 'POST', [
        'responseCode' => '00',
        'actionCode' => '0',
        'orderId' => $orderId,
        'rrn' => 'RRN-FROM-BODY',
    ]);
}

it('confirms an approved callback against the status endpoint', function () {
    Event::fake([GatewayNotifyReceived::class, GatewayPaymentCompleted::class]);
    fakeGatewayStatus('ORD-99', ['responseCode' => '00', 'actionCode' => '0', 'rrn' => 'RRN-99']);

    $callback = NassGatewayPayment::parseCallback(approvedNotification('ORD-99'));

    expect($callback)->toBeInstanceOf(GatewayCallbackData::class)
        ->and($callback->isApproved())->toBeTrue()
        ->and($callback->rrn)->toBe('RRN-99');

    Event::assertDispatched(GatewayNotifyReceived::class);
    Event::assertDispatchedTimes(GatewayPaymentCompleted::class, 1);
});

it('does not trust a forged approval', function () {
    fakeGatewayStatus('ORD-66', ['responseCode' => '05', 'actionCode' => '1']);

    $callback = NassGatewayPayment::parseCallback(approvedNotification('ORD-66'));

    expect($callback->isApproved())->toBeFalse()
        ->and(NassGatewayPaymentModel::query()->where('status', 'completed')->exists())->toBeFalse();
});

it('confirms the callback with the merchant it belongs to', function () {
    config()->set('nass.gateway.merchants.second', [
        ...config('nass.gateway.merchants.default'),
        'base_url' => 'https://second.nass.test',
    ]);
    fakeGatewayStatus('ORD-77', ['responseCode' => '00', 'actionCode' => '0']);

    NassGatewayPayment::parseCallback(approvedNotification('ORD-77'), 'second');

    Http::assertSent(fn ($request) => $request->url() === 'https://second.nass.test/transaction/ORD-77/checkStatus');
    expect(NassGatewayPaymentModel::query()->value('merchant'))->toBe('second');
});

it('rejects a callback without an order id', function () {
    NassGatewayPayment::parseCallback(Request::create('/notify', 'POST', ['responseCode' => '00', 'actionCode' => '0']));
})->throws(NassGatewayException::class, 'missing orderId');
