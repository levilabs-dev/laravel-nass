<?php

declare(strict_types=1);

namespace LeviLabs\LaravelNass\Services\Gateway;

use Illuminate\Http\Request;
use LeviLabs\LaravelNass\Contracts\NassGatewayPaymentServiceContract;
use LeviLabs\LaravelNass\Data\Gateway\CreateTransactionData;
use LeviLabs\LaravelNass\Data\Gateway\GatewayCallbackData;
use LeviLabs\LaravelNass\Data\Gateway\TransactionCreatedData;
use LeviLabs\LaravelNass\Data\Gateway\TransactionStatusData;
use LeviLabs\LaravelNass\Events\Gateway\GatewayNotifyReceived;
use LeviLabs\LaravelNass\Events\Gateway\GatewayPaymentCompleted;
use LeviLabs\LaravelNass\Events\Gateway\GatewayPaymentCreated;
use LeviLabs\LaravelNass\Events\Gateway\GatewayPaymentFailed;
use LeviLabs\LaravelNass\Events\Gateway\GatewayPaymentStatusChecked;
use LeviLabs\LaravelNass\Exceptions\NassGatewayException;
use LeviLabs\LaravelNass\Services\Concerns\TalksToNassGateway;

final class NassGatewayPaymentService implements NassGatewayPaymentServiceContract
{
    use TalksToNassGateway;

    public function create(CreateTransactionData $transaction, ?string $merchant = null): TransactionCreatedData
    {
        if ($transaction->amount <= 0) {
            throw NassGatewayException::invalidAmount($transaction->amount);
        }

        $merchant ??= $this->defaultGatewayMerchant();
        $config = $this->gatewayMerchantConfig($merchant);

        $json = $this->gatewaySend(
            $merchant,
            'transaction creation',
            'post',
            'transaction',
            $transaction->toApiArray(
                (string) ($config['back_ref'] ?? ''),
                $config['notify_url'],
            ),
        );

        $data = $this->unwrapGatewayData($json);
        if (empty($data['url'])) {
            throw NassGatewayException::requestFailed(
                'transaction creation',
                null,
                is_string($json['message'] ?? null) ? $json['message'] : 'missing payment url',
            );
        }

        $created = TransactionCreatedData::fromGatewayResponse($transaction->orderId, $data);

        GatewayPaymentCreated::dispatch($created, $merchant);

        return $created;
    }

    public function status(string $orderId, ?string $merchant = null): TransactionStatusData
    {
        $merchant ??= $this->defaultGatewayMerchant();

        $json = $this->gatewaySend(
            $merchant,
            'transaction status',
            'get',
            'transaction/'.rawurlencode($orderId).'/checkStatus',
            idempotent: true,
        );

        $status = TransactionStatusData::fromGatewayResponse(
            $orderId,
            $this->unwrapGatewayData($json),
        );

        GatewayPaymentStatusChecked::dispatch($status, $merchant);

        if ($status->isApproved()) {
            GatewayPaymentCompleted::dispatch($status, $merchant);
        } elseif ($status->status->isTerminal()) {
            GatewayPaymentFailed::dispatch($status, $merchant);
        }

        return $status;
    }

    public function parseCallback(Request $request, ?string $merchant = null): GatewayCallbackData
    {
        $callback = GatewayCallbackData::fromRequest($request);

        GatewayNotifyReceived::dispatch($callback);

        if ($callback->orderId === null || $callback->orderId === '') {
            throw NassGatewayException::requestFailed('notify callback', null, 'missing orderId');
        }

        // The notification is unsigned, so the result comes from NASS itself.
        return GatewayCallbackData::fromStatus($this->status($callback->orderId, $merchant));
    }
}
