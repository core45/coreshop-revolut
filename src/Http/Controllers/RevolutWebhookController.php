<?php

declare(strict_types=1);

namespace Core45\Revolut\Http\Controllers;

use App\Models\Order;
use Core45\Revolut\Actions\ConfirmRevolutPayment;
use Core45\Revolut\Contracts\RevolutClient;
use Core45\Revolut\DTO\RevolutWebhook;
use Core45\Revolut\Enums\ConfirmationResult;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\Models\RevolutRefund;
use Core45\Revolut\RevolutPaymentMethod;
use Core45\Revolut\Services\RevolutSignatureVerifier;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The Revolut webhook endpoint. The body only says which order to look at; whether it is
 * paid is decided by ConfirmRevolutPayment.
 *
 * 1. body larger than MAX_BODY_BYTES                   413, before anything is computed
 * 2. signature invalid or timestamp stale              400, warning at most once a minute
 * 3. not an ORDER_COMPLETED event with an order id     204
 * 4. a refund this shop made                           204, info
 * 5. no such order                                     204, warning
 * 6. not a recorded payment attempt                    204, info; critical if it was one
 * 7. order soft-deleted                                204, critical; info if already recorded
 * 8. Revolut API error                                 503, error, so Revolut sends it again
 * 9. any ConfirmationResult                            204
 *
 * A refund is a Revolut order of its own and reports through the same event. Its reference is
 * the idempotency key of the refund, not the order uuid.
 *
 * Everything a repeated delivery cannot change is acknowledged. Valid deliveries are never
 * throttled. Never log the raw body, the signature header or an idempotency key.
 */
final class RevolutWebhookController extends Controller
{
    /** An event is a few hundred bytes. */
    private const int MAX_BODY_BYTES = 65536;

    private const int SIGNATURE_WARNING_SECONDS = 60;

    public function __invoke(
        Request $request,
        RevolutSignatureVerifier $verifier,
        RevolutPaymentMethod $paymentMethod,
        ConfirmRevolutPayment $confirmPayment,
        RevolutClient $client,
    ): Response {
        if ((int) $request->headers->get('Content-Length', '0') > self::MAX_BODY_BYTES
            || strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            return response()->noContent(413);
        }

        if (!$verifier->isValid($request)) {
            // Anyone can call this address, so refused calls must not fill the log.
            if (Cache::add('revolut:webhook:signature-warning', true, self::SIGNATURE_WARNING_SECONDS)) {
                Log::warning('Revolut webhook: signature verification failed');
            }

            return response()->noContent(400);
        }

        // Every decision below reads the signed bytes, never request input.
        $payload = json_decode($request->getContent(), true);
        $payload = is_array($payload) ? $payload : [];
        $revolutOrderId = $this->stringOrNull($payload['order_id'] ?? null);

        if (($payload['event'] ?? null) !== RevolutWebhook::ORDER_COMPLETED || $revolutOrderId === null) {
            return response()->noContent();
        }

        $reference = $this->stringOrNull($payload['merchant_order_ext_ref'] ?? null);
        $refund = $this->findRefund($reference, $revolutOrderId);

        if ($refund instanceof RevolutRefund) {
            Log::info('Revolut webhook: a refund made by the shop is completed', [
                'order' => $refund->orderNumber(),
                'revolut_order_id' => $revolutOrderId,
            ]);

            return response()->noContent();
        }

        $order = $this->findOrder($reference, $revolutOrderId);

        if (!$order instanceof Order) {
            Log::warning('Revolut webhook: no matching order', ['revolut_order_id' => $revolutOrderId]);

            return response()->noContent();
        }

        $context = ['order' => $order->uuid, 'revolut_order_id' => $revolutOrderId];

        if (!array_key_exists($revolutOrderId, $paymentMethod->attemptsFor($order))) {
            try {
                $isLostAttempt = $this->isLostAttempt($order, $revolutOrderId, $client);
            } catch (RevolutApiException $exception) {
                return $this->retryLater($exception, $context);
            }

            if ($isLostAttempt) {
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

            $confirmPayment->reportDeletedOrder($order, $revolutOrderId);

            return response()->noContent();
        }

        try {
            $result = $confirmPayment->handle($order, $revolutOrderId);
        } catch (RevolutApiException $exception) {
            return $this->retryLater($exception, $context);
        }

        if (in_array($result, [ConfirmationResult::NotPaid, ConfirmationResult::Declined], true)) {
            Log::warning('Revolut webhook: order reported as completed, but the API shows no payment to confirm', $context);
        }

        return response()->noContent();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function retryLater(RevolutApiException $exception, array $context): Response
    {
        // The client logs failed calls, but not a missing key or an answer without an id.
        Log::error('Revolut webhook: the payment could not be checked, waiting for the next delivery', [
            ...$context,
            'message' => $exception->getMessage(),
        ]);

        return response()->noContent(503);
    }

    /**
     * By its Revolut id, or by its reference while the answer that names the id is not saved.
     */
    private function findRefund(?string $reference, string $revolutOrderId): ?RevolutRefund
    {
        $query = RevolutRefund::query()->where('refund_id', $revolutOrderId);

        if ($reference !== null) {
            $query->orWhere('idempotency_key', $reference);
        }

        return $query->first();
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
     * A payment of this order that `orders.data` does not hold any more, for example because
     * staff saved an older copy of the order. The order may name a newer attempt by now, or be
     * paid with it, so for any other id Revolut is asked what it is.
     *
     * @throws RevolutApiException
     */
    private function isLostAttempt(Order $order, string $revolutOrderId, RevolutClient $client): bool
    {
        if (ConfirmRevolutPayment::recordedOrderId($order) === $revolutOrderId) {
            return false;
        }

        if ($order->payment_gateway_name === RevolutPaymentMethod::GATEWAY
            && $order->payment_gateway_order_id === $revolutOrderId) {
            return !$order->paid;
        }

        $remote = $client->getOrder($revolutOrderId);

        return $remote->isPaid() && !$remote->isFullyRefunded() && $remote->reference === $order->uuid;
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
