<?php

declare(strict_types=1);

namespace Core45\Revolut\Actions;

use App\Models\Order;
use Core45\Payments\Actions\MarkOrderAsPaid;
use Core45\Payments\Enums\LatePaymentReason;
use Core45\Revolut\Contracts\RevolutClient;
use Core45\Revolut\DTO\RevolutOrder;
use Core45\Revolut\Enums\ConfirmationResult;
use Core45\Revolut\Enums\RevolutOrderState;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\RevolutPaymentMethod;
use Core45\Revolut\Support\PaymentReview;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The single check that decides whether a Revolut payment pays an order. The webhook, the
 * return page and the reconcile command all go through it.
 *
 * What it decides on comes from the Merchant API and the order row, never from the caller.
 * The amount and currency checks read a refreshed row, not a locked one; only the "already paid"
 * and late-payment checks inside MarkOrderAsPaid hold the lock. An order edited in between
 * stays paid and is reported. Never call this inside a transaction: MarkOrderAsPaid sends its
 * event after its own commit.
 *
 * An attempt that can never pay the order any more (cancelled, failed or fully refunded at
 * Revolut) is closed on the way.
 */
final readonly class ConfirmRevolutPayment
{
    /** How long a payment for an already paid order is not reported again. */
    private const int REPORTED_DAYS = 30;

    public function __construct(
        private RevolutClient $client,
        private RevolutPaymentMethod $paymentMethod,
        private MarkOrderAsPaid $markOrderAsPaid,
    ) {}

    /**
     * @param  bool  $repeatReport  whether to log again that a paid order got this payment too
     *
     * @throws RevolutApiException when Revolut cannot be asked; nothing was decided
     */
    public function handle(Order $order, string $revolutOrderId, bool $repeatReport = false): ConfirmationResult
    {
        $attempt = $this->paymentMethod->attemptsFor($order)[$revolutOrderId] ?? null;

        if ($attempt === null) {
            return ConfirmationResult::Rejected;
        }

        if (!$this->paymentMethod->isOfThisEnvironment($attempt)) {
            Log::warning('Revolut: the payment attempt belongs to another environment, not confirmed', [
                'order' => $order->uuid,
                'revolut_order_id' => $revolutOrderId,
            ]);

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

        if (in_array($remote->state, [RevolutOrderState::Cancelled, RevolutOrderState::Failed], true)
            || ($remote->isPaid() && $remote->isFullyRefunded())) {
            $this->paymentMethod->closeAttempt($order, $revolutOrderId);
        }

        if (!$remote->isPaid()) {
            // Only while pending: a declined payment does not end the Revolut order.
            return $remote->state === RevolutOrderState::Pending && $remote->isDeclined()
                ? ConfirmationResult::Declined
                : ConfirmationResult::NotPaid;
        }

        // The order may have changed while Revolut was answering.
        $order->refresh();

        $recorded = $this->recordedResult($order, $remote, $repeatReport);

        if ($recorded !== null) {
            return $recorded;
        }

        $failedCheck = $this->failedCheck($order, $remote, $attempt);

        if ($failedCheck !== null) {
            return $this->reject($order, $remote, $attempt, $failedCheck);
        }

        return $this->confirm($order, $remote, $attempt, $repeatReport);
    }

    /**
     * @param  array{token: string, amount: int, currency: string, created_at: string, closed: bool, sandbox: bool}  $attempt
     */
    private function confirm(Order $order, RevolutOrder $remote, array $attempt, bool $repeatReport): ConfirmationResult
    {
        $earlierReview = PaymentReview::storedOn($order);

        try {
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
        } catch (\Throwable $exception) {
            // A listener of the payment event runs after the commit, so the payment may be
            // recorded all the same, and the next delivery would only find a replay.
            try {
                $order->refresh();

                if ($order->paid && self::recordedOrderId($order) === $remote->id) {
                    $this->logHeldPayment($order, $remote, PaymentReview::reasonSince($earlierReview, $order));
                    $this->logChangedOrder($order, $remote);
                }
            } catch (\Throwable $refreshException) {
                report($refreshException);
            }

            throw $exception;
        }

        if (!$confirmed) {
            // handle() leaves the model as it was when another worker was first.
            $order->refresh();

            return $this->recordedResult($order, $remote, $repeatReport)
                ?? $this->reject($order, $remote, $attempt, 'order_deleted');
        }

        Log::info('Revolut: payment accepted', $this->context($order, $remote));

        $this->logHeldPayment($order, $remote, PaymentReview::reasonSince($earlierReview, $order));
        $this->logChangedOrder($order, $remote);

        return ConfirmationResult::Confirmed;
    }

    /**
     * MarkOrderAsPaid locks the row after the amounts were compared, so the order may have been
     * edited in between. $order holds the row as it was stored with the payment. The money has
     * been taken, so the payment stays recorded.
     */
    private function logChangedOrder(Order $order, RevolutOrder $remote): void
    {
        $orderAmount = $this->orderAmount($order);
        $orderCurrency = $this->paymentMethod->orderCurrency($order);

        if ($orderAmount !== $remote->amount || $orderCurrency !== $remote->currency) {
            Log::critical('Revolut: the order changed while its payment was being recorded, compare the amounts', [
                ...$this->context($order, $remote),
                'order_amount' => $orderAmount,
                'order_currency' => $orderCurrency,
            ]);
        }
    }

    /**
     * The money has been taken, so a late payment is recorded too, but its order is not
     * fulfilled until staff decide.
     */
    private function logHeldPayment(Order $order, RevolutOrder $remote, ?LatePaymentReason $heldFor): void
    {
        if ($heldFor instanceof LatePaymentReason) {
            Log::error('Revolut: late payment held for review, accept or refund the order', [
                ...$this->context($order, $remote),
                'condition' => $heldFor->value,
            ]);
        }
    }

    /**
     * The first check the payment fails, or null when it pays the order.
     *
     * @param  array{token: string, amount: int, currency: string, created_at: string, closed: bool, sandbox: bool}  $attempt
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
     * @param  array{token: string, amount: int, currency: string, created_at: string, closed: bool, sandbox: bool}  $attempt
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
     * The Revolut order id of the payment recorded on $order, whether or not the order is
     * still marked paid.
     *
     * Reads `revolut_payment`, not `payment_gateway_order_id`: the column names the newest
     * attempt even when the order was paid in another way.
     */
    public static function recordedOrderId(Order $order): ?string
    {
        $payment = ((array) $order->data)['revolut_payment'] ?? null;
        $recordedId = is_array($payment) ? ($payment['order_id'] ?? null) : null;

        return is_string($recordedId) ? $recordedId : null;
    }

    /**
     * The result when this payment is already recorded, was fully refunded, or the order is
     * paid in another way; null when the payment is still to be confirmed.
     *
     * A recorded payment counts even on an unpaid order: staff may set a refunded order back
     * to unpaid, and its old payment must not pay it again. A fully refunded payment pays
     * nothing, because the shop no longer holds the money.
     */
    private function recordedResult(Order $order, RevolutOrder $remote, bool $repeatReport): ?ConfirmationResult
    {
        $recordedId = self::recordedOrderId($order);

        if ($recordedId === $remote->id) {
            if ($order->paid) {
                Log::info('Revolut: payment was already recorded', $this->context($order, $remote));
            } else {
                Log::warning('Revolut: payment was already recorded, but the order is set to unpaid; not confirmed again', $this->context($order, $remote));
            }

            return ConfirmationResult::AlreadyPaid;
        }

        if ($remote->isPaid() && $remote->isFullyRefunded()) {
            Log::warning('Revolut: the payment was fully refunded, not confirmed', [
                ...$this->context($order, $remote),
                'refunded_amount' => $remote->refundedAmount,
            ]);

            return ConfirmationResult::NotPaid;
        }

        if (!$order->paid) {
            return null;
        }

        $this->reportPaidOrder($order, $remote, $recordedId, $repeatReport);

        return ConfirmationResult::SecondPayment;
    }

    /**
     * Logs once per payment that a paid order got this one too: the webhook, the return page and
     * every reconcile run come here.
     *
     * Without a recorded Revolut payment the order was marked paid by hand or by another
     * gateway. Staff may have done that because they saw this very payment, so the log must
     * not tell them to refund it.
     */
    private function reportPaidOrder(Order $order, RevolutOrder $remote, ?string $recordedId, bool $repeatReport): void
    {
        $isFirst = Cache::add('revolut:reported:'.($recordedId ?? 'none').':'.$remote->id, true, now()->addDays(self::REPORTED_DAYS));

        if (!$isFirst && !$repeatReport) {
            return;
        }

        if ($recordedId === null) {
            Log::critical(
                'Revolut: payment completed for an order that was marked paid in another way, check whether it is the same money before you refund it',
                $this->context($order, $remote),
            );

            return;
        }

        Log::critical('Revolut: second payment for an already paid order, refund it', [
            ...$this->context($order, $remote),
            'recorded_revolut_order_id' => $recordedId,
        ]);
    }

    /**
     * Logs once per payment that it was made for a deleted order. Such a payment is never
     * confirmed, so the webhook and every reconcile run come here instead.
     *
     * @param  bool  $repeatReport  whether to log it again
     */
    public function reportDeletedOrder(Order $order, string $revolutOrderId, bool $repeatReport = false): void
    {
        $isFirst = Cache::add('revolut:reported:deleted:'.$revolutOrderId, true, now()->addDays(self::REPORTED_DAYS));

        if ($isFirst || $repeatReport) {
            Log::critical('Revolut: payment completed for a deleted order, refund it or restore the order', [
                'order' => $order->uuid,
                'revolut_order_id' => $revolutOrderId,
            ]);
        }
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
