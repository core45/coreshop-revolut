<?php

declare(strict_types=1);

namespace Core45\Revolut\Actions;

use App\Models\Order;
use Core45\Revolut\Contracts\RevolutClient;
use Core45\Revolut\DTO\RevolutOrder;
use Core45\Revolut\Enums\RevolutOrderState;
use Core45\Revolut\Exceptions\PaymentAlreadyRecordedException;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\RevolutPaymentMethod;
use Core45\Revolut\Support\PayableOrder;
use Core45\Revolut\Support\RevolutOrderPayload;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Finds or creates the one Revolut order a shop order can be paid with. Two tabs or a
 * double click get the same one, so the customer cannot pay twice.
 */
final class StartRevolutPayment
{
    private const int MIN_LOCK_SECONDS = 60;

    private const int LOCK_WAIT_SECONDS = 10;

    public function __construct(
        private readonly RevolutClient $client,
        private readonly RevolutPaymentMethod $paymentMethod,
    ) {}

    /**
     * The returned order is pending and can be paid with its token, or its payment is
     * already processing, authorised or completed.
     *
     * @throws PaymentAlreadyRecordedException when the shop already holds a payment for it
     * @throws RevolutApiException when the order cannot be paid, or Revolut cannot be asked
     * @throws LockTimeoutException when another request keeps the order locked
     */
    public function handle(Order $order): RevolutOrder
    {
        // Longer than the API calls made under it, so a slow answer cannot let a second one in.
        $lockSeconds = max(self::MIN_LOCK_SECONDS, 5 * (int) config('revolut.timeout', 10));

        return Cache::lock('revolut:attempt:'.$order->id, $lockSeconds)
            ->block(self::LOCK_WAIT_SECONDS, fn (): RevolutOrder => $this->start($order));
    }

    private function start(Order $order): RevolutOrder
    {
        // The caller's model may be older than the lock.
        $order->refresh();
        $this->ensurePayable($order);

        $amount = $this->paymentMethod->chargeableAmount($order);
        $currency = $this->paymentMethod->orderCurrency($order);

        $current = $this->openAttempt($order, $amount, $currency);

        if ($current instanceof RevolutOrder) {
            return $current;
        }

        $created = $this->client->createOrder(RevolutOrderPayload::for($order, $amount, $currency));
        $this->paymentMethod->recordAttempt($order, $created, $amount, $currency);

        // The order may have been paid or cancelled while Revolut was answering.
        $this->ensurePayable($order);

        return $created;
    }

    /**
     * Checks every attempt that is not closed, newest first, and leaves at most one of them
     * payable. Normally there is only one.
     *
     * @throws RevolutApiException when an attempt cannot be read or cancelled; creating
     *                             another one then could let the customer pay twice
     */
    private function openAttempt(Order $order, int $amount, string $currency): ?RevolutOrder
    {
        $reusable = null;

        foreach (array_reverse($this->paymentMethod->attemptsFor($order), true) as $revolutOrderId => $attempt) {
            if ($attempt['sandbox'] !== (bool) config('revolut.sandbox')) {
                $this->skipOtherEnvironment($order, $revolutOrderId);

                continue;
            }

            $remote = $attempt['closed'] ? null : $this->read($order, $revolutOrderId);

            if (!$remote instanceof RevolutOrder) {
                continue;
            }

            switch ($remote->state) {
                case RevolutOrderState::Processing:
                case RevolutOrderState::Authorised:
                    return $remote;

                case RevolutOrderState::Completed:
                    if ($this->isFullyRefunded($remote)) {
                        $this->paymentMethod->closeAttempt($order, $revolutOrderId);
                        break;
                    }

                    if ($this->isRecorded($order, $revolutOrderId)) {
                        throw new PaymentAlreadyRecordedException;
                    }

                    return $remote;

                case RevolutOrderState::Cancelled:
                case RevolutOrderState::Failed:
                    $this->paymentMethod->closeAttempt($order, $revolutOrderId);
                    break;

                case RevolutOrderState::Pending:
                    // ConfirmRevolutPayment compares both amounts, so both have to match.
                    $matches = $remote->token !== null
                        && $remote->amount === $amount
                        && $remote->currency === $currency
                        && $attempt['amount'] === $amount
                        && $attempt['currency'] === $currency;

                    if (!$reusable instanceof RevolutOrder && $matches) {
                        $reusable = $remote;
                    } else {
                        $this->cancel($order, $revolutOrderId);
                    }

                    break;

                default:
                    throw new RevolutApiException('Revolut order '.$revolutOrderId.' has an unknown state.');
            }
        }

        return $reusable;
    }

    /**
     * The current keys cannot see an attempt made in the other environment, so it is neither
     * asked about nor closed. If it is the recorded payment, the order is paid all the same.
     */
    private function skipOtherEnvironment(Order $order, string $revolutOrderId): void
    {
        if ($this->isRecorded($order, $revolutOrderId)) {
            throw new PaymentAlreadyRecordedException;
        }
    }

    /**
     * Null when Revolut does not know the order. It cannot be paid any more and is closed,
     * unless it is the recorded payment: that one was made, whatever Revolut answers now.
     */
    private function read(Order $order, string $revolutOrderId): ?RevolutOrder
    {
        try {
            return $this->client->getOrder($revolutOrderId);
        } catch (RevolutApiException $exception) {
            if ($exception->httpStatus !== 404) {
                throw $exception;
            }
        }

        if ($this->isRecorded($order, $revolutOrderId)) {
            throw new PaymentAlreadyRecordedException;
        }

        $this->paymentMethod->closeAttempt($order, $revolutOrderId);

        return null;
    }

    private function cancel(Order $order, string $revolutOrderId): void
    {
        if ($this->client->cancelOrder($revolutOrderId)->state !== RevolutOrderState::Cancelled) {
            throw new RevolutApiException('Revolut order '.$revolutOrderId.' was not cancelled.');
        }

        $this->paymentMethod->closeAttempt($order, $revolutOrderId);
    }

    /**
     * Staff may set a paid order back to unpaid. Its payment still exists, so another Revolut
     * order would charge the customer twice.
     */
    private function isRecorded(Order $order, string $revolutOrderId): bool
    {
        return ConfirmRevolutPayment::recordedOrderId($order) === $revolutOrderId;
    }

    /**
     * The shop no longer holds the money, so the order may be paid again.
     */
    private function isFullyRefunded(RevolutOrder $remote): bool
    {
        return $remote->amount > 0 && $remote->refundedAmount >= $remote->amount;
    }

    private function ensurePayable(Order $order): void
    {
        if (!PayableOrder::find((string) $order->uuid) instanceof Order) {
            throw new RevolutApiException('Order '.$order->uuid.' cannot be paid with Revolut Pay now.');
        }
    }
}
