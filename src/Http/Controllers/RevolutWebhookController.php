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
 * 4. not a recorded payment attempt (e.g. a refund)    204, info
 * 5. order soft-deleted                                204, critical
 * 6. Revolut API error                                 503, so Revolut sends the event again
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
            Log::info('Revolut webhook: not a recorded payment attempt', $context);

            return response()->noContent();
        }

        if ($order->trashed()) {
            Log::critical('Revolut webhook: payment completed for a deleted order, refund it or restore the order', $context);

            return response()->noContent();
        }

        try {
            $result = $confirmPayment->handle($order, $revolutOrderId);
        } catch (RevolutApiException) {
            // The client has already logged the error.
            return response()->noContent(503);
        }

        if ($result === ConfirmationResult::NotPaid) {
            Log::warning('Revolut webhook: order reported as completed, but the API does not show it as paid', $context);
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

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
