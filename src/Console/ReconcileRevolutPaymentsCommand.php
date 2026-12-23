<?php

declare(strict_types=1);

namespace Core45\Revolut\Console;

use App\Models\Order;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Core45\Revolut\Actions\ConfirmRevolutPayment;
use Core45\Revolut\Actions\RefundRevolutPayment;
use Core45\Revolut\Contracts\RevolutClient;
use Core45\Revolut\DTO\RevolutOrder;
use Core45\Revolut\Enums\ConfirmationResult;
use Core45\Revolut\Enums\RefundState;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\Models\RevolutRefund;
use Core45\Revolut\RevolutPaymentMethod;
use Core45\Revolut\RevolutServiceProvider;
use Core45\Revolut\Support\PaymentReview;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Asks Revolut about open payment attempts, for webhooks that never arrived, and about refunds
 * that are not finished. It never sends a refund.
 *
 * Whether a payment pays an order is decided by ConfirmRevolutPayment alone.
 */
final class ReconcileRevolutPaymentsCommand extends Command
{
    private const int REJECTION_DAYS = 30;

    protected $signature = 'revolut:reconcile
        {order? : Order uuid}
        {--hours= : Only payments started in the last hours, default revolut.reconcile_hours}';

    protected $description = 'Check open Revolut Pay payments (missed webhooks), and follow unfinished refunds';

    public function handle(
        RevolutClient $client,
        RevolutPaymentMethod $paymentMethod,
        ConfirmRevolutPayment $confirmPayment,
        RefundRevolutPayment $refundPayment,
    ): int {
        $argument = $this->argument('order');
        $uuid = is_string($argument) && $argument !== '' ? $argument : null;

        $this->warnAboutSandboxOnProduction();

        $paymentSummary = $this->reconcilePayments($uuid, $client, $paymentMethod, $confirmPayment);
        $refundSummary = $this->reconcileRefunds($uuid, $refundPayment);

        if ($refundSummary !== null) {
            $this->info($refundSummary);
        }

        $this->info($paymentSummary);

        return self::SUCCESS;
    }

    /**
     * The checkout hides the method without a word. The scheduler runs this every 15 minutes,
     * so the log gets it once a day.
     */
    private function warnAboutSandboxOnProduction(): void
    {
        if (!RevolutServiceProvider::isSandboxOnProduction()) {
            return;
        }

        $text = 'Revolut: sandbox mode is on in a production app, so Revolut Pay is hidden and live payments are not checked. Set REVOLUT_SANDBOX=false.';
        $this->warn($text);

        if (Cache::add('revolut:sandbox-on-production', true, now()->addDay())) {
            Log::warning($text);
        }
    }

    /**
     * No look-back window: a refund can be made long after the order. Orders set back to
     * unpaid or deleted count too, because Revolut may still be working on their refund.
     *
     * A refund the log has asked a person to look for is checked once a day only.
     * RefundRevolutPayment::settle() touches its row, so `updated_at` is the last check.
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
        } else {
            $query->where(static fn (Builder $query): Builder => $query
                ->whereNull('reported_at')
                ->orWhere('updated_at', '<=', now()->subDay()));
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
     * Only its attempts decide whether an order is looked at. One that is paid already, or was
     * moved to another payment method, may still get the money of an open attempt. So may a
     * deleted one, whose payment is reported and never confirmed.
     *
     * The window counts from the attempt, because an old order can be paid today. Recording an
     * attempt touches the order, so `updated_at` leaves out the orders without a new one.
     *
     * @return string the summary line
     */
    private function reconcilePayments(?string $uuid, RevolutClient $client, RevolutPaymentMethod $paymentMethod, ConfirmRevolutPayment $confirmPayment): string
    {
        $hours = $this->option('hours');
        $window = is_numeric($hours) ? (int) $hours : (int) config('revolut.reconcile_hours', 336);
        $since = $uuid === null ? CarbonImmutable::now()->subHours($window) : null;

        $query = Order::query()->withTrashed()->whereNotNull('data->'.RevolutPaymentMethod::ATTEMPTS_KEY);

        if ($since === null) {
            $query->where('uuid', $uuid);
        } else {
            $query->where('updated_at', '>=', $since);
        }

        $checked = 0;
        $confirmed = 0;
        $failed = 0;

        foreach ($query->lazyById() as $order) {
            $attemptIds = $this->openAttemptIds($order, $since, $paymentMethod);

            if ($attemptIds === []) {
                continue;
            }

            $checked++;
            $orderFailed = false;

            foreach ($attemptIds as $attemptId) {
                try {
                    $result = $this->reconcileAttempt($order, $attemptId, $uuid !== null, $client, $paymentMethod, $confirmPayment);
                    $confirmed += $result === ConfirmationResult::Confirmed ? 1 : 0;
                    $orderFailed = $orderFailed || $this->needsPerson($result);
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
     * without the one recorded as the order's payment: it is known already, also when staff set
     * the order back to unpaid after a refund.
     *
     * @return list<string>
     */
    private function openAttemptIds(Order $order, ?CarbonImmutable $since, RevolutPaymentMethod $paymentMethod): array
    {
        $recordedId = ConfirmRevolutPayment::recordedOrderId($order);
        $open = array_filter($paymentMethod->attemptsFor($order), fn (array $attempt): bool => !$attempt['closed']
            && $paymentMethod->isOfThisEnvironment($attempt)
            && ($since === null || $this->isSince($attempt['created_at'], $since)));

        return array_values(array_filter(
            array_map(strval(...), array_keys($open)),
            static fn (string $attemptId): bool => $attemptId !== $recordedId,
        ));
    }

    /**
     * An attempt whose age cannot be read is looked at: it may have been paid.
     */
    private function isSince(string $createdAt, CarbonImmutable $since): bool
    {
        try {
            return CarbonImmutable::parse($createdAt)->greaterThanOrEqualTo($since);
        } catch (InvalidFormatException) {
            return true;
        }
    }

    private function needsPerson(ConfirmationResult $result): bool
    {
        return in_array($result, [ConfirmationResult::Rejected, ConfirmationResult::SecondPayment], true);
    }

    /**
     * ConfirmRevolutPayment also closes an attempt that can never pay the order any more. One
     * that Revolut does not know is closed here.
     *
     * @param  bool  $repeatReport  whether to log a problem again that is known already
     *
     * @throws RevolutApiException
     */
    private function reconcileAttempt(
        Order $order,
        string $attemptId,
        bool $repeatReport,
        RevolutClient $client,
        RevolutPaymentMethod $paymentMethod,
        ConfirmRevolutPayment $confirmPayment,
    ): ConfirmationResult {
        $rejectionKey = $this->rejectionKey($order, $attemptId);
        $earlierReview = PaymentReview::storedOn($order);

        try {
            if ($order->trashed() && $this->isStillPaid($client->getOrder($attemptId), $attemptId)) {
                $confirmPayment->reportDeletedOrder($order, $attemptId, $repeatReport);
                $result = ConfirmationResult::Rejected;
            } else {
                $result = !$repeatReport && Cache::has($rejectionKey) && $this->isStillPaid($client->getOrder($attemptId), $attemptId)
                    ? ConfirmationResult::Rejected
                    : $confirmPayment->handle($order, $attemptId, $repeatReport);
            }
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

        // Also rejected: an answer about another order, which says nothing about this one, and
        // a deleted order, whose payment has to be confirmed once the order is restored.
        if ($result === ConfirmationResult::Rejected && !$order->trashed()
            && $this->isStillPaid($client->getOrder($attemptId), $attemptId)) {
            Cache::put($rejectionKey, true, now()->addDays(self::REJECTION_DAYS));
        }

        if ($this->needsPerson($result)) {
            $this->error(sprintf('Order %s: payment %s needs a person, see the log.', $order->uuid, $attemptId));
        }

        if ($result === ConfirmationResult::Confirmed) {
            PaymentReview::reasonSince($earlierReview, $order) === null
                ? $this->line(sprintf('Order %s confirmed (%s).', $order->uuid, $attemptId))
                : $this->warn(sprintf('Order %s paid too late, held for review (%s).', $order->uuid, $attemptId));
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
