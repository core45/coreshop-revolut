<?php

declare(strict_types=1);

namespace Core45\Revolut\Console;

use App\Models\Order;
use Core45\Payments\Enums\PaymentMethodId;
use Core45\Revolut\Actions\ConfirmRevolutPayment;
use Core45\Revolut\Actions\RefundRevolutPayment;
use Core45\Revolut\Contracts\RevolutClient;
use Core45\Revolut\DTO\RevolutOrder;
use Core45\Revolut\Enums\ConfirmationResult;
use Core45\Revolut\Enums\RefundState;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\Models\RevolutRefund;
use Core45\Revolut\RevolutPaymentMethod;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Asks Revolut about unpaid orders, for webhooks that never arrived, and about refunds that
 * are not finished. It never sends a refund.
 *
 * Whether a payment pays an order is decided by ConfirmRevolutPayment alone.
 */
final class ReconcileRevolutPaymentsCommand extends Command
{
    private const int REJECTION_DAYS = 30;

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
        $query = RevolutRefund::query()
            ->whereIn('state', [RefundState::Requested, RefundState::Processing])
            ->where('sandbox', (bool) config('revolut.sandbox'));

        if ($uuid !== null) {
            $query->whereIn('order_id', Order::query()->withTrashed()->where('uuid', $uuid)->select('id'));
        }

        $checked = 0;
        $completed = 0;
        $failed = 0;

        foreach ($query->lazyById() as $refund) {
            $checked++;

            try {
                $refundPayment->settle($refund);

                $completed += $refund->state === RefundState::Completed ? 1 : 0;
                $failed += $refund->state === RefundState::Failed ? 1 : 0;
                $this->line(sprintf('Order %s: refund of %s is %s.', $refund->orderNumber(), $refund->formattedAmount(), $refund->state->value));
            } catch (\Throwable $exception) {
                report($exception);
                $this->warnAbout($refund->orderNumber(), 'refund check failed', $exception);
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
                    $result = $this->reconcileAttempt($order, $attemptId, $uuid !== null, $client, $paymentMethod, $confirmPayment);
                    $confirmed += $result === ConfirmationResult::Confirmed ? 1 : 0;
                    $orderFailed = $orderFailed || $result === ConfirmationResult::Rejected;
                } catch (\Throwable $exception) {
                    report($exception);
                    $orderFailed = true;
                    $this->warnAbout((string) $order->uuid, 'payment check failed', $exception);
                }
            }

            $failed += $orderFailed ? 1 : 0;
        }

        return sprintf('Checked %d, confirmed %d, failed %d.', $checked, $confirmed, $failed);
    }

    /**
     * Without attempts made in the other environment, which the current keys cannot see, and
     * without the one recorded as the order's payment: staff may have set the order back to
     * unpaid after a refund.
     *
     * @return list<string>
     */
    private function openAttemptIds(Order $order, RevolutPaymentMethod $paymentMethod): array
    {
        $recordedId = ConfirmRevolutPayment::recordedOrderId($order);
        $open = array_filter($paymentMethod->attemptsFor($order), static fn (array $attempt): bool => !$attempt['closed']
            && $attempt['sandbox'] === (bool) config('revolut.sandbox'));

        return array_values(array_filter(
            array_map(strval(...), array_keys($open)),
            static fn (string $attemptId): bool => $attemptId !== $recordedId,
        ));
    }

    /**
     * ConfirmRevolutPayment also closes an attempt that can never pay the order any more. One
     * that Revolut does not know is closed here.
     *
     * @param  bool  $repeatRejection  whether to log a mismatch again that is known already
     *
     * @throws RevolutApiException
     */
    private function reconcileAttempt(
        Order $order,
        string $attemptId,
        bool $repeatRejection,
        RevolutClient $client,
        RevolutPaymentMethod $paymentMethod,
        ConfirmRevolutPayment $confirmPayment,
    ): ConfirmationResult {
        $rejectionKey = $this->rejectionKey($order, $attemptId);

        try {
            $result = !$repeatRejection && Cache::has($rejectionKey) && $this->isStillPaid($client->getOrder($attemptId), $attemptId)
                ? ConfirmationResult::Rejected
                : $confirmPayment->handle($order, $attemptId);
        } catch (RevolutApiException $exception) {
            if ($exception->httpStatus !== 404) {
                throw $exception;
            }

            Log::warning('Revolut reconcile: payment attempt not found at Revolut, closed', [
                'order' => $order->uuid,
                'revolut_order_id' => $attemptId,
            ]);
            $paymentMethod->closeAttempt($order, $attemptId);

            return ConfirmationResult::NotPaid;
        }

        // Also rejected: an answer about another order, which says nothing about this one.
        if ($result === ConfirmationResult::Rejected && $this->isStillPaid($client->getOrder($attemptId), $attemptId)) {
            Cache::put($rejectionKey, true, now()->addDays(self::REJECTION_DAYS));
        }

        if ($result === ConfirmationResult::Rejected || $result === ConfirmationResult::SecondPayment) {
            $this->error(sprintf('Order %s: payment %s needs a person, see the log.', $order->uuid, $attemptId));
        }

        if ($result === ConfirmationResult::Confirmed) {
            $this->line(sprintf('Order %s confirmed (%s).', $order->uuid, $attemptId));
        }

        return $result;
    }

    /**
     * Remembers a payment that does not match its order, so its critical log entry is not
     * written again every 15 minutes. Changing what the order costs makes it a new question.
     */
    private function rejectionKey(Order $order, string $attemptId): string
    {
        return 'revolut:rejected:'.sha1(implode('|', [
            $attemptId,
            (string) $order->total,
            (string) $order->total_in_currency,
            (string) $order->currency_code,
        ]));
    }

    private function isStillPaid(RevolutOrder $remote, string $attemptId): bool
    {
        return $remote->id === $attemptId
            && $remote->isPaid() && $remote->refundedAmount < (int) $remote->amount;
    }

    /**
     * A RevolutApiException message carries no secrets. Any other message may hold query
     * bindings, so it goes to the log through report() only.
     */
    private function warnAbout(string $orderNumber, string $what, \Throwable $exception): void
    {
        $this->warn(sprintf(
            'Order %s: %s (%s)',
            $orderNumber,
            $what,
            $exception instanceof RevolutApiException ? $exception->getMessage() : $exception::class.', see the log',
        ));
    }
}
