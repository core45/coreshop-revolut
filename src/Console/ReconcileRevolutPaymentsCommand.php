<?php

declare(strict_types=1);

namespace Core45\Revolut\Console;

use App\Models\Order;
use Core45\Payments\Enums\PaymentMethodId;
use Core45\Revolut\Actions\ConfirmRevolutPayment;
use Core45\Revolut\Contracts\RevolutClient;
use Core45\Revolut\Enums\ConfirmationResult;
use Core45\Revolut\Enums\RevolutOrderState;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\RevolutPaymentMethod;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Asks Revolut about unpaid orders, for webhooks that never arrived.
 *
 * It only finds out which attempts are worth confirming or closing. Whether a payment pays
 * an order is decided by ConfirmRevolutPayment alone.
 */
final class ReconcileRevolutPaymentsCommand extends Command
{
    protected $signature = 'revolut:reconcile
        {order? : Order uuid}
        {--hours= : Look-back window, default revolut.reconcile_hours}';

    protected $description = 'Confirm unpaid Revolut Pay orders that Revolut reports as paid (missed webhooks)';

    public function handle(RevolutClient $client, RevolutPaymentMethod $paymentMethod, ConfirmRevolutPayment $confirmPayment): int
    {
        $uuid = $this->argument('order');
        $this->reconcilePayments(is_string($uuid) && $uuid !== '' ? $uuid : null, $client, $paymentMethod, $confirmPayment);

        return self::SUCCESS;
    }

    private function reconcilePayments(?string $uuid, RevolutClient $client, RevolutPaymentMethod $paymentMethod, ConfirmRevolutPayment $confirmPayment): void
    {
        $hours = $this->option('hours');
        $window = is_numeric($hours) ? (int) $hours : (int) config('revolut.reconcile_hours', 336);

        $query = Order::query()
            ->where('paid', false)
            ->where('payment_method_id', PaymentMethodId::Revolut->value)
            ->where('payment_gateway_name', RevolutPaymentMethod::GATEWAY);

        if ($uuid !== null) {
            $query->where('uuid', $uuid);
        } else {
            $query->where('created_at', '>=', now()->subHours($window));
        }

        $checked = 0;
        $confirmed = 0;
        $failed = 0;

        foreach ($query->lazyById() as $order) {
            $attemptIds = $this->openAttemptIds($order, $paymentMethod);

            if ($attemptIds === []) {
                continue;
            }

            $checked++;
            $orderFailed = false;

            foreach ($attemptIds as $attemptId) {
                try {
                    if ($this->reconcileAttempt($order, $attemptId, $client, $paymentMethod, $confirmPayment)) {
                        $confirmed++;
                    }
                } catch (\Throwable $exception) {
                    report($exception);
                    $orderFailed = true;
                    $this->warnAbout($order, 'payment check failed', $exception);
                }
            }

            $failed += $orderFailed ? 1 : 0;
        }

        $this->info(sprintf('Checked %d, confirmed %d, failed %d.', $checked, $confirmed, $failed));
    }

    /**
     * Without the attempt that is recorded as the order's payment: staff may have set the
     * order back to unpaid after a refund.
     *
     * @return list<string>
     */
    private function openAttemptIds(Order $order, RevolutPaymentMethod $paymentMethod): array
    {
        $recordedId = ConfirmRevolutPayment::recordedOrderId($order);
        $open = array_filter($paymentMethod->attemptsFor($order), static fn (array $attempt): bool => !$attempt['closed']);

        return array_values(array_filter(
            array_map(strval(...), array_keys($open)),
            static fn (string $attemptId): bool => $attemptId !== $recordedId,
        ));
    }

    /**
     * @return bool whether the attempt confirmed the order now
     *
     * @throws RevolutApiException
     */
    private function reconcileAttempt(Order $order, string $attemptId, RevolutClient $client, RevolutPaymentMethod $paymentMethod, ConfirmRevolutPayment $confirmPayment): bool
    {
        try {
            $remote = $client->getOrder($attemptId);
        } catch (RevolutApiException $exception) {
            if ($exception->httpStatus !== 404) {
                throw $exception;
            }

            Log::warning('Revolut reconcile: payment attempt not found at Revolut, closed', [
                'order' => $order->uuid,
                'revolut_order_id' => $attemptId,
            ]);
            $paymentMethod->closeAttempt($order, $attemptId);

            return false;
        }

        if ($remote->id === $attemptId && in_array($remote->state, [RevolutOrderState::Cancelled, RevolutOrderState::Failed], true)) {
            $paymentMethod->closeAttempt($order, $attemptId);

            return false;
        }

        if (!$remote->isPaid()) {
            return false;
        }

        // It can never pay the order any more, so it is closed here without a second request.
        if ($remote->id === $attemptId && $remote->amount > 0 && $remote->refundedAmount >= $remote->amount) {
            Log::warning('Revolut reconcile: the payment was fully refunded, attempt closed', [
                'order' => $order->uuid,
                'revolut_order_id' => $attemptId,
                'refunded_amount' => $remote->refundedAmount,
            ]);
            $paymentMethod->closeAttempt($order, $attemptId);

            return false;
        }

        $result = $confirmPayment->handle($order, $attemptId);

        if ($result === ConfirmationResult::SecondPayment || $result === ConfirmationResult::Rejected) {
            $this->error(sprintf('Order %s: payment %s needs a person, see the log.', $order->uuid, $attemptId));
        }

        if ($result !== ConfirmationResult::Confirmed) {
            return false;
        }

        $this->line(sprintf('Order %s confirmed (%s).', $order->uuid, $attemptId));

        return true;
    }

    /**
     * A RevolutApiException message carries no secrets. Any other message may hold query
     * bindings, so it goes to the log through report() only.
     */
    private function warnAbout(Order $order, string $what, \Throwable $exception): void
    {
        $this->warn(sprintf(
            'Order %s: %s (%s)',
            $order->uuid,
            $what,
            $exception instanceof RevolutApiException ? $exception->getMessage() : $exception::class.', see the log',
        ));
    }
}
