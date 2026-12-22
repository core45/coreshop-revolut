<?php

declare(strict_types=1);

namespace Core45\Revolut\Http\Controllers;

use App\Models\Order;
use Core45\Revolut\Actions\ConfirmRevolutPayment;
use Core45\Revolut\Enums\ConfirmationResult;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\RevolutPaymentMethod;
use Core45\Revolut\Services\RevolutSignatureVerifier;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

/**
 * The Revolut webhook endpoint. The body only says which order to look at; whether it is
 * paid is decided by ConfirmRevolutPayment.
 *
 * 1. signature invalid or timestamp stale              400
 * 2. not an ORDER_COMPLETED event with an order id     204
 * 3. no such order                                     204, warning
 * 4. not a recorded payment attempt (e.g. a refund)    204, info; critical if it was one
 * 5. order soft-deleted                                204, critical; info if already recorded
 * 6. Revolut API error                                 503, error, so Revolut sends it again
 * 7. any ConfirmationResult                            204
 *
 * Everything a repeated delivery cannot change is acknowledged. Never log the raw body or
 * the signature header.
 */
final class RevolutWebhookController extends Controller
{
    private const string ORDER_COMPLETED = 'ORDER_COMPLETED';

    public function __invoke(
        Request $request,
        RevolutSignatureVerifier $verifier,
        RevolutPaymentMethod $paymentMethod,
        ConfirmRevolutPayment $confirmPayment,
    ): Response {
        if (!$verifier->isValid($request)) {
            Log::warning('Revolut webhook: signature verification failed');

            return response()->noContent(400);
        }

        // Every decision below reads the signed bytes, never request input.
        $payload = json_decode($request->getContent(), true);
        $payload = is_array($payload) ? $payload : [];
        $revolutOrderId = $this->stringOrNull($payload['order_id'] ?? null);

        if (($payload['event'] ?? null) !== self::ORDER_COMPLETED || $revolutOrderId === null) {
            return response()->noContent();
        }

        $order = $this->findOrder($this->stringOrNull($payload['merchant_order_ext_ref'] ?? null), $revolutOrderId);

        if (!$order instanceof Order) {
            Log::warning('Revolut webhook: no matching order', ['revolut_order_id' => $revolutOrderId]);

            return response()->noContent();
        }

        $context = ['order' => $order->uuid, 'revolut_order_id' => $revolutOrderId];

        if (!array_key_exists($revolutOrderId, $paymentMethod->attemptsFor($order))) {
            if ($this->isLostAttempt($order, $revolutOrderId)) {
                Log::critical('Revolut webhook: payment completed for an attempt that is no longer recorded, check the order', $context);
            } else {
                Log::info('Revolut webhook: not a recorded payment attempt', $context);
            }

            return response()->noContent();
        }

        if ($order->trashed()) {
            if (ConfirmRevolutPayment::recordedOrderId($order) === $revolutOrderId) {
                Log::info('Revolut webhook: payment of a deleted order was already recorded', $context);

                return response()->noContent();
            }

            Log::critical('Revolut webhook: payment completed for a deleted order, refund it or restore the order', $context);

            return response()->noContent();
        }

        try {
            $result = $confirmPayment->handle($order, $revolutOrderId);
        } catch (RevolutApiException $exception) {
            // The client logs failed calls, but not a missing key or an answer without an id.
            Log::error('Revolut webhook: the payment could not be checked, waiting for the next delivery', [
                ...$context,
                'message' => $exception->getMessage(),
            ]);

            return response()->noContent(503);
        }

        if (in_array($result, [ConfirmationResult::NotPaid, ConfirmationResult::Declined], true)) {
            Log::warning('Revolut webhook: order reported as completed, but the API shows no payment to confirm', $context);
        }

        return response()->noContent();
    }

    /**
     * By the order uuid sent as the merchant reference, else by the newest attempt's id.
     */
    private function findOrder(?string $reference, string $revolutOrderId): ?Order
    {
        $order = $reference === null
            ? null
            : Order::query()->withTrashed()->where('uuid', $reference)->first();

        return $order ?? Order::query()
            ->withTrashed()
            ->where('payment_gateway_name', RevolutPaymentMethod::GATEWAY)
            ->where('payment_gateway_order_id', $revolutOrderId)
            ->first();
    }

    /**
     * The order still names this attempt as its current one, but `orders.data` does not hold
     * it any more, for example because staff saved an older copy of the order.
     */
    private function isLostAttempt(Order $order, string $revolutOrderId): bool
    {
        return !$order->paid
            && $order->payment_gateway_name === RevolutPaymentMethod::GATEWAY
            && $order->payment_gateway_order_id === $revolutOrderId
            && ConfirmRevolutPayment::recordedOrderId($order) !== $revolutOrderId;
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
