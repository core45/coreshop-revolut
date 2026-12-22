<?php

declare(strict_types=1);

namespace Core45\Revolut\Console;

use App\Models\Order;
use Core45\Payments\Enums\PaymentMethodId;
use Core45\Revolut\Actions\ConfirmRevolutPayment;
use Core45\Revolut\Actions\RefundRevolutPayment;
use Core45\Revolut\Contracts\RevolutClient;
use Core45\Revolut\Enums\ConfirmationResult;
use Core45\Revolut\Enums\RefundState;
use Core45\Revolut\Enums\RevolutOrderState;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\RevolutPaymentMethod;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Asks Revolut about unpaid orders, for webhooks that never arrived, and about refunds that
 * are not finished. It never sends a refund.
 *
 * It only finds out which attempts are worth confirming or closing. Whether a payment pays
 * an order is decided by ConfirmRevolutPayment alone.
 */
final class ReconcileRevolutPaymentsCommand extends Command
{
    protected $signature = 'revolut:reconcile
        {order? : Order uuid}
        {--hours= : Look-back window, default revolut.reconcile_hours}';

    protected $description = 'Confirm unpaid Revolut Pay orders that Revolut reports as paid (missed webhooks), and follow unfinished refunds';

    public function handle(
        RevolutClient $client,
        RevolutPaymentMethod $paymentMethod,
        ConfirmRevolutPayment $confirmPayment,
        RefundRevolutPayment $refundPayment,
    ): int {
        $argument = $this->argument('order');
        $uuid = is_string($argument) && $argument !== '' ? $argument : null;

        $paymentSummary = $this->reconcilePayments($uuid, $client, $paymentMethod, $confirmPayment);
        $refundSummary = $this->reconcileRefunds($uuid, $refundPayment);

        if ($refundSummary !== null) {
            $this->info($refundSummary);
        }

        $this->info($paymentSummary);

        return self::SUCCESS;
    }

    /**
     * No look-back window: a refund can be made long after the order. Orders set back to
     * unpaid or deleted count too, because Revolut may still be working on their refund.
     *
     * @return string|null the summary line, null when there was nothing to check
     */
    private function reconcileRefunds(?string $uuid, RefundRevolutPayment $refundPayment): ?string
    {
        $query = Order::query()->withTrashed()->whereNotNull('data->revolut_refunds');

        if ($uuid !== null) {
            $query->where('uuid', $uuid);
        }

        $checked = 0;
        $completed = 0;
        $failed = 0;

        foreach ($query->lazyById() as $order) {
            $unfinished = $refundPayment->unfinished($order);

            if ($unfinished === []) {
                continue;
            }

            $checked += count($unfinished);

            try {
                $refundPayment->settle($order);
            } catch (\Throwable $exception) {
                report($exception);
                $this->warnAbout($order, 'refund check failed', $exception);

                continue;
            }

            $saved = $refundPayment->savedRefunds($order);

            foreach ($unfinished as $refund) {
                $state = ($saved[$refund->key] ?? $refund)->state;
                $completed += $state === RefundState::Completed ? 1 : 0;
                $failed += $state === RefundState::Failed ? 1 : 0;

                $this->line(sprintf('Order %s: refund of %s is %s.', $order->uuid, $refund->formattedAmount(), $state->value));
            }
        }

        return $checked === 0
            ? null
            : sprintf('Refunds checked %d, completed %d, failed %d.', $checked, $completed, $failed);
    }

    /**
     * @return string the summary line
     */
    private function reconcilePayments(?string $uuid, RevolutClient $client, RevolutPaymentMethod $paymentMethod, ConfirmRevolutPayment $confirmPayment): string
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

        return sprintf('Checked %d, confirmed %d, failed %d.', $checked, $confirmed, $failed);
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
