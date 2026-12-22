<?php

declare(strict_types=1);

namespace Core45\Revolut\Actions;

use App\Models\Order;
use Core45\Payments\Actions\MarkOrderAsPaid;
use Core45\Revolut\Contracts\RevolutClient;
use Core45\Revolut\DTO\RevolutOrder;
use Core45\Revolut\Enums\ConfirmationResult;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\RevolutPaymentMethod;
use Core45\Revolut\Support\LatePaymentCondition;
use Illuminate\Support\Facades\Log;

/**
 * The single check that decides whether a Revolut payment pays an order. The webhook, the
 * return page and the reconcile command all go through it.
 *
 * Everything it decides on comes from the Merchant API and the locked order row, never
 * from the caller. Never call it inside a transaction: MarkOrderAsPaid sends its event
 * after its own commit.
 */
final class ConfirmRevolutPayment
{
    public function __construct(
        private readonly RevolutClient $client,
        private readonly RevolutPaymentMethod $paymentMethod,
        private readonly MarkOrderAsPaid $markOrderAsPaid,
    ) {}

    /**
     * @throws RevolutApiException when Revolut cannot be asked; nothing was decided
     */
    public function handle(Order $order, string $revolutOrderId): ConfirmationResult
    {
        $attempt = $this->paymentMethod->attemptsFor($order)[$revolutOrderId] ?? null;

        if ($attempt === null) {
            return ConfirmationResult::Rejected;
        }

        $remote = $this->client->getOrder($revolutOrderId);

        if ($remote->id !== $revolutOrderId) {
            Log::error('Revolut: the API answered with another order, nothing confirmed', [
                'order' => $order->uuid,
                'revolut_order_id' => $revolutOrderId,
            ]);

            return ConfirmationResult::Rejected;
        }

        if (!$remote->isPaid()) {
            return ConfirmationResult::NotPaid;
        }

        // The order may have changed while Revolut was answering.
        $order->refresh();

        if ($order->paid) {
            return $this->alreadyPaid($order, $remote);
        }

        $failedCheck = $this->failedCheck($order, $remote, $attempt);

        if ($failedCheck !== null) {
            return $this->reject($order, $remote, $attempt, $failedCheck);
        }

        return $this->confirm($order, $remote, $attempt);
    }

    /**
     * @param  array{token: string, amount: int, currency: string, created_at: string, closed: bool}  $attempt
     */
    private function confirm(Order $order, RevolutOrder $remote, array $attempt): ConfirmationResult
    {
        // Read before handle(), which marks the model paid; reported only once it records.
        $latePaymentCondition = LatePaymentCondition::for($order);

        $confirmed = $this->markOrderAsPaid->handle($order, RevolutPaymentMethod::GATEWAY, [
            'payment_gateway_order_id' => $remote->id,
            'data' => [
                'revolut_payment' => [
                    'order_id' => $remote->id,
                    'amount' => $attempt['amount'],
                    'currency' => $attempt['currency'],
                    'sandbox' => (bool) config('revolut.sandbox'),
                ],
            ],
        ]);

        if (!$confirmed) {
            // handle() leaves the model as it was when another worker was first.
            $order->refresh();

            return $order->paid
                ? $this->alreadyPaid($order, $remote)
                : $this->reject($order, $remote, $attempt, 'order_deleted');
        }

        Log::info('Revolut: payment accepted', $this->context($order, $remote));

        if ($latePaymentCondition !== null) {
            // The money has been taken, so the payment stays recorded, but someone has to
            // look at the order and its stock.
            Log::error('Revolut: late payment recorded as paid, check the order and its stock', [
                ...$this->context($order, $remote),
                'condition' => $latePaymentCondition,
            ]);
        }

        return ConfirmationResult::Confirmed;
    }

    /**
     * The first check the payment fails, or null when it pays the order.
     *
     * @param  array{token: string, amount: int, currency: string, created_at: string, closed: bool}  $attempt
     */
    private function failedCheck(Order $order, RevolutOrder $remote, array $attempt): ?string
    {
        return match (true) {
            $order->trashed() => 'order_deleted',
            $remote->reference !== $order->uuid => 'reference',
            $remote->currency !== $attempt['currency'] => 'attempt_currency',
            $remote->amount !== $attempt['amount'] => 'attempt_amount',
            $remote->currency !== $this->paymentMethod->orderCurrency($order) => 'order_currency',
            $remote->amount !== $this->orderAmount($order) => 'order_amount',
            default => null,
        };
    }

    /**
     * An order without an amount to charge cannot match a payment, and asking again would
     * not change that.
     */
    private function orderAmount(Order $order): ?int
    {
        try {
            return $this->paymentMethod->chargeableAmount($order);
        } catch (RevolutApiException) {
            return null;
        }
    }

    /**
     * The customer has paid and the order is not marked paid, so a person has to act.
     *
     * @param  array{token: string, amount: int, currency: string, created_at: string, closed: bool}  $attempt
     */
    private function reject(Order $order, RevolutOrder $remote, array $attempt, string $failedCheck): ConfirmationResult
    {
        Log::critical('Revolut: completed payment does not match the order, not marked paid', [
            ...$this->context($order, $remote),
            'failed_check' => $failedCheck,
            'attempt_amount' => $attempt['amount'],
            'attempt_currency' => $attempt['currency'],
            'order_amount' => $this->orderAmount($order),
            'order_currency' => $this->paymentMethod->orderCurrency($order),
        ]);

        return ConfirmationResult::Rejected;
    }

    /**
     * Compares with `revolut_payment`, not `payment_gateway_order_id`: the column names the
     * newest attempt even when the order was paid in another way.
     */
    private function alreadyPaid(Order $order, RevolutOrder $remote): ConfirmationResult
    {
        $payment = ((array) $order->data)['revolut_payment'] ?? null;
        $recordedId = is_array($payment) ? ($payment['order_id'] ?? null) : null;

        if ($recordedId === $remote->id) {
            Log::info('Revolut: payment was already recorded', $this->context($order, $remote));

            return ConfirmationResult::AlreadyPaid;
        }

        Log::critical('Revolut: second payment for an already paid order, refund it', [
            ...$this->context($order, $remote),
            'recorded_revolut_order_id' => $recordedId,
        ]);

        return ConfirmationResult::SecondPayment;
    }

    /**
     * @return array{order: string|null, revolut_order_id: string, paid_amount: int|null, paid_currency: string|null}
     */
    private function context(Order $order, RevolutOrder $remote): array
    {
        return [
            'order' => $order->uuid,
            'revolut_order_id' => $remote->id,
            'paid_amount' => $remote->amount,
            'paid_currency' => $remote->currency,
        ];
    }
}
