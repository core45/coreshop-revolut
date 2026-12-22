<?php

declare(strict_types=1);

namespace Core45\Revolut\Actions;

use App\Models\Order;
use Carbon\CarbonInterface;
use Core45\Revolut\Contracts\RevolutClient;
use Core45\Revolut\DTO\RevolutOrder;
use Core45\Revolut\Enums\RefundState;
use Core45\Revolut\Enums\RevolutOrderState;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\Models\RevolutRefund;
use Core45\Revolut\Support\RevolutApi;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sends refunds and follows them until Revolut reports the final result.
 *
 * Every refund is saved as `requested` before it is sent, so a request whose answer is lost
 * is known afterwards. Such a refund is looked up at Revolut by its idempotency key, which is
 * also its order reference there. While its result is unknown, nothing new is sent. Exception
 * messages are shown to staff as they are.
 */
final readonly class RefundRevolutPayment
{
    /**
     * A refund with an unknown result is sent again, with its original key, only while it is
     * younger than this. Revolut does not document how long it remembers a key, and a
     * forgotten key would refund twice.
     */
    private const int RESEND_HOURS = 24;

    /**
     * How long the amount of a refund whose result was unknown is refused afterwards. Staff
     * were told to repeat it, and may do so after it has gone through.
     */
    private const int REPEAT_GUARD_HOURS = 24;

    /**
     * RESEND_HOURS plus the 2 days Revolut takes at most, and a day to spare. A refund that
     * Revolut does not know by now can be given up.
     */
    private const int FINAL_HOURS = 96;

    public function __construct(private RevolutClient $client) {}

    /**
     * Whether $order has something to refund. Sends no request.
     */
    public function isPossible(Order $order): bool
    {
        $payment = $this->payment($order);

        if (!$order->paid || $payment === null) {
            return false;
        }

        // An unknown refund may cover the whole payment, and staff must be able to repeat it.
        return $payment['amount'] > $this->savedAmount($payment['order_id'])
            || $this->unknownRefunds($payment['order_id'])->exists();
    }

    /**
     * Refunds $amount to the customer.
     *
     * @param  int  $amount  in minor units of the shop's base currency. `orders.total` or more
     *                       means everything that is left of the payment.
     *
     * @throws RevolutApiException when nothing was sent, or the refund was refused, or its
     *                             result is unknown
     */
    public function handle(Order $order, int $amount): void
    {
        $lock = $this->lock($order->id);

        if (!$lock->get()) {
            throw $this->error('running');
        }

        try {
            $this->refund($order, $amount);
        } finally {
            $lock->release();
        }
    }

    /**
     * Finds out what became of an unfinished refund. Never sends money.
     *
     * @throws RevolutApiException when Revolut cannot be asked; the refund stays as it is
     */
    public function settle(RevolutRefund $refund): void
    {
        $lock = $this->lock($refund->order_id);

        // A refund is being sent right now; the next run looks at its result.
        if (!$lock->get()) {
            return;
        }

        try {
            $refund->refresh();
            $this->ask($refund);
        } finally {
            // The reconcile command reads from this when a reported refund was last checked.
            if ($refund->reported_at !== null) {
                $refund->touch();
            }

            $lock->release();
        }
    }

    /**
     * @throws RevolutApiException
     */
    private function ask(RevolutRefund $refund): void
    {
        if ($refund->state === RefundState::Processing) {
            $this->follow($refund);

            return;
        }

        if ($refund->state === RefundState::Requested) {
            try {
                $this->resolve($refund);
            } catch (\Throwable $exception) {
                $this->reportUnresolved($refund, $exception);

                throw $exception;
            }

            $this->reportUnresolved($refund);
        }
    }

    private function refund(Order $order, int $amount): void
    {
        $order->refresh();
        $payment = $this->payment($order);

        if (!$order->paid || $payment === null) {
            throw $this->error('not_refundable');
        }

        if ($amount < 1) {
            throw $this->error('invalid_amount');
        }

        $isFull = $amount >= (int) $order->total;

        if (!$isFull && !$this->isBaseCurrency($payment['currency'])) {
            throw $this->error('full_only', ['currency' => $payment['currency'], 'number' => (string) $order->total]);
        }

        $this->refuseRepeatOfSentRefund($payment['order_id'], $amount, $isFull);

        if ($this->finishUnknown($order, $payment['order_id'], $amount, $isFull)) {
            return;
        }

        try {
            $refundedAtRevolut = $this->read($payment['order_id'])->refundedAmount;
        } catch (RevolutApiException $exception) {
            report($exception);

            throw $this->error('unavailable', ['reason' => $this->neutralReason($exception)], $exception);
        }

        $this->send($order, $this->open($order, $payment, $amount, $isFull, $refundedAtRevolut), isRepeated: false);
    }

    /**
     * Staff were told to repeat a refund with an unknown result, and meanwhile it went
     * through. Taking the repetition for a new refund would pay twice, whoever makes it.
     *
     * @throws RevolutApiException
     */
    private function refuseRepeatOfSentRefund(string $paymentId, int $amount, bool $isFull): void
    {
        $sent = RevolutRefund::query()
            ->where('payment_id', $paymentId)
            ->where('was_unknown', true)
            ->whereIn('state', [RefundState::Processing, RefundState::Completed])
            ->where('resolved_at', '>', now()->subHours(self::REPEAT_GUARD_HOURS))
            ->latest('resolved_at')
            ->get()
            ->first(fn (RevolutRefund $refund): bool => $this->isRepeatOf($refund, $amount, $isFull));

        if ($sent !== null) {
            throw $this->error('already_sent', [
                'amount' => $sent->formattedAmount(),
                'until' => $this->formatTime($sent->resolved_at?->addHours(self::REPEAT_GUARD_HOURS)),
            ]);
        }
    }

    /**
     * Deals with refunds whose result is unknown, before any new one.
     *
     * @return bool whether the refund staff asked for is done with
     *
     * @throws RevolutApiException while an unknown refund stands in the way
     */
    private function finishUnknown(Order $order, string $paymentId, int $amount, bool $isFull): bool
    {
        foreach ($this->unknownRefunds($paymentId)->oldest('id')->get() as $refund) {
            $isRepeat = $this->isRepeatOf($refund, $amount, $isFull);
            $this->resolveOrRefuse($refund);

            if ($refund->state === RefundState::Requested) {
                $this->refuseLateRepeat($refund);

                if (!$isRepeat) {
                    throw $this->error('unfinished', [
                        'amount' => $refund->formattedAmount(),
                        'number' => $this->numberToEnter($order, $refund),
                    ]);
                }

                $this->send($order, $refund, isRepeated: true);

                return true;
            }

            if ($isRepeat && $refund->state !== RefundState::Failed) {
                return true;
            }
        }

        return false;
    }

    /**
     * Nothing may be sent, and no conclusion drawn, after a lookup that failed.
     *
     * @throws RevolutApiException when the refund could not be looked up
     */
    private function resolveOrRefuse(RevolutRefund $refund): void
    {
        try {
            $this->resolve($refund);
        } catch (RevolutApiException $exception) {
            report($exception);

            throw $this->error('not_checked', [
                'amount' => $refund->formattedAmount(),
                'reason' => $this->neutralReason($exception),
            ], $exception);
        }
    }

    /**
     * @throws RevolutApiException when the original key is too old to be sent again
     */
    private function refuseLateRepeat(RevolutRefund $refund): void
    {
        if ($refund->isOlderThanHours(self::FINAL_HOURS)) {
            throw $this->error('check_revolut', [
                'amount' => $refund->formattedAmount(),
                'date' => $this->formatTime($refund->sent_at),
            ]);
        }

        if ($refund->isOlderThanHours(self::RESEND_HOURS)) {
            throw $this->error('too_old', [
                'amount' => $refund->formattedAmount(),
                'until' => $this->formatTime($refund->sent_at->addHours(self::FINAL_HOURS)),
            ]);
        }
    }

    /**
     * Two full refunds are the same request even when the order total changed in between.
     */
    private function isRepeatOf(RevolutRefund $refund, int $amount, bool $isFull): bool
    {
        return ($isFull && $refund->is_full) || $amount === $refund->amount;
    }

    /**
     * Saves a new refund as `requested`.
     *
     * Everything is decided while the order row is locked, so two processes cannot both open
     * one, even if the cache lock was lost.
     *
     * @param  array{order_id: string, amount: int, currency: string}  $payment
     *
     * @throws RevolutApiException when less is left than asked for
     */
    private function open(Order $order, array $payment, int $amount, bool $isFull, int $refundedAtRevolut): RevolutRefund
    {
        return DB::transaction(function () use ($order, $payment, $amount, $isFull, $refundedAtRevolut): RevolutRefund {
            Order::query()->withTrashed()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($this->unknownRefunds($payment['order_id'])->exists()) {
                throw $this->error('running');
            }

            $remaining = $payment['amount'] - max($refundedAtRevolut, $this->savedAmount($payment['order_id']));

            if ($remaining < 1) {
                throw $this->error('nothing_left');
            }

            // A full refund never sends more than the amount staff confirmed: the order total
            // may have been lowered after the payment. In another currency the two do not compare.
            $toSend = match (true) {
                !$this->isBaseCurrency($payment['currency']) => $remaining,
                $isFull => min($amount, $remaining),
                default => $amount,
            };

            if ($toSend > $remaining) {
                throw $this->error('too_much', [
                    'remaining' => RevolutRefund::formatAmount($remaining, $payment['currency']),
                    'number' => (string) $remaining,
                ]);
            }

            return RevolutRefund::query()->create([
                'order_id' => $order->id,
                'payment_id' => $payment['order_id'],
                'idempotency_key' => (string) Str::uuid(),
                'amount' => $toSend,
                'currency' => $payment['currency'],
                'is_full' => $isFull,
                'sandbox' => (bool) config('revolut.sandbox'),
                'state' => RefundState::Requested,
                'sent_at' => now(),
            ]);
        });
    }

    /**
     * @param  bool  $isRepeated  whether the same request may have reached Revolut before
     *
     * @throws RevolutApiException unless Revolut accepted the refund
     */
    private function send(Order $order, RevolutRefund $refund, bool $isRepeated): void
    {
        try {
            $remote = $this->client->refund($refund->payment_id, $refund->amount, $refund->currency, $refund->idempotency_key);
            $state = $this->stateOf($remote);
            $this->save($refund, $state, $isRepeated, $remote->id, $remote->declineReason);
        } catch (\Throwable $exception) {
            // A refused repetition says nothing about the first request.
            if (!$isRepeated && $this->isRefusal($exception)) {
                $this->save($refund, RefundState::Failed, wasUnknown: false, reason: $exception->getMessage());

                throw $this->error('rejected', [
                    'amount' => $refund->formattedAmount(),
                    'reason' => $exception->getMessage(),
                ], $exception);
            }

            report($exception);

            throw $this->error('unknown', [
                'amount' => $refund->formattedAmount(),
                'number' => $this->numberToEnter($order, $refund),
                'reason' => $this->neutralReason($exception),
            ], $exception);
        }

        if ($state === RefundState::Failed) {
            throw $this->error('declined', [
                'amount' => $refund->formattedAmount(),
                'reason' => $remote->declineReason ?? (string) __('revolut::refunds.no_reason'),
            ]);
        }
    }

    /**
     * Whether Revolut answered that it did not take the request. 408 and 409 do not say so.
     */
    private function isRefusal(\Throwable $exception): bool
    {
        $status = $exception instanceof RevolutApiException ? $exception->httpStatus : null;

        return $status !== null && $status >= 400 && $status < 500 && !in_array($status, [408, 409], true);
    }

    /**
     * Completed is checked first: an earlier declined try does not undo a finished refund.
     */
    private function stateOf(RevolutOrder $remote): RefundState
    {
        return match (true) {
            $remote->state === RevolutOrderState::Completed => RefundState::Completed,
            $remote->isDeclined() => RefundState::Failed,
            default => RefundState::Processing,
        };
    }

    /**
     * Stores the state of a refund Revolut has named.
     *
     * @throws RevolutApiException
     */
    private function follow(RevolutRefund $refund): void
    {
        $remote = $this->read((string) $refund->refund_id);
        $state = $this->stateOf($remote);

        if ($state !== $refund->state) {
            $this->saveFound($refund, $state, $refund->was_unknown, $remote->id, $remote->declineReason);
        }
    }

    /**
     * Looks up a refund whose answer was lost, and gives it up only when it is old, Revolut
     * does not know it, and no refunded money is left unexplained.
     *
     * @throws RevolutApiException
     */
    private function resolve(RevolutRefund $refund): void
    {
        $remote = $this->find($refund);

        if ($remote !== null) {
            $this->saveFound($refund, $this->stateOf($remote), true, $remote->id, $remote->declineReason);

            return;
        }

        if ($refund->isOlderThanHours(self::FINAL_HOURS) && !$this->hasUnexplainedMoney($refund)) {
            $this->saveFound($refund, RefundState::Failed, true, reason: 'not found at Revolut');
        }
    }

    /**
     * The refund as Revolut knows it, or null when Revolut has none with this key. A refund
     * saved in another row is passed over, because the two are not the same money.
     *
     * @throws RevolutApiException also when only other refunds or a declined one are found,
     *                             but Revolut returned more money than the shop can explain
     */
    private function find(RevolutRefund $refund): ?RevolutOrder
    {
        $declined = null;
        $hasKnown = false;

        foreach ($this->client->findOrders($refund->idempotency_key) as $listed) {
            // The list leaves out the payments, and only they tell that a refund was declined.
            $found = $this->read($listed->id);

            // Revolut does not promise to return the reference, so only another one is refused.
            if (!in_array($found->reference ?? $listed->reference, [null, $refund->idempotency_key], true)) {
                throw new RevolutApiException('Revolut found an order with another reference');
            }

            if ($this->isSavedElsewhere($refund, $found->id)) {
                $hasKnown = true;

                continue;
            }

            if (!$this->isAnswerAbout($refund, $found)) {
                throw new RevolutApiException('Revolut found an order that is not the refund asked for');
            }

            if ($this->stateOf($found) !== RefundState::Failed) {
                return $found;
            }

            $declined = $found;
        }

        if ($hasKnown && $this->hasUnexplainedMoney($refund)) {
            throw new RevolutApiException('Revolut found only other refunds, but returned more money than they explain');
        }

        return $declined;
    }

    private function isSavedElsewhere(RevolutRefund $refund, string $refundId): bool
    {
        return RevolutRefund::query()->where('refund_id', $refundId)->whereKeyNot($refund->id)->exists();
    }

    private function isAnswerAbout(RevolutRefund $refund, RevolutOrder $found): bool
    {
        return $found->type === 'refund'
            && $found->relatedOrderId === $refund->payment_id
            && $found->amount === $refund->amount
            && $found->currency === $refund->currency;
    }

    /**
     * Whether Revolut counts more as refunded than the refunds known to be completed. One in
     * progress may be counted or not, so it explains nothing yet.
     *
     * @throws RevolutApiException
     */
    private function hasUnexplainedMoney(RevolutRefund $refund): bool
    {
        $explained = (int) RevolutRefund::query()
            ->where('payment_id', $refund->payment_id)
            ->where('state', RefundState::Completed)
            ->sum('amount');

        return $this->read($refund->payment_id)->refundedAmount > $explained;
    }

    /**
     * Logs once that a person has to look for this refund. While the lookup fails, nobody can
     * tell whether the money was returned, so the log asks once a day to repair the lookup.
     * That does not count as reported: the refund may still need a person afterwards.
     *
     * A RevolutApiException message carries no secrets. Any other may hold query bindings.
     */
    private function reportUnresolved(RevolutRefund $refund, ?\Throwable $lookupError = null): void
    {
        if ($refund->state !== RefundState::Requested || !$refund->isOlderThanHours(self::FINAL_HOURS)) {
            return;
        }

        $context = [
            'order' => $refund->orderNumber(),
            'amount' => $refund->amount,
            'currency' => $refund->currency,
        ];

        if ($lookupError !== null) {
            if (Cache::add('revolut:refund-lookup-failed:'.$refund->id, true, now()->addDay())) {
                Log::error('Revolut: the result of a refund is still unknown, because the lookup at Revolut failed; repair the lookup, do not refund by hand', [
                    ...$context,
                    'error' => $lookupError instanceof RevolutApiException ? $lookupError->getMessage() : $lookupError::class,
                ]);
            }

            return;
        }

        if (RevolutRefund::query()->whereKey($refund->id)->whereNull('reported_at')->update(['reported_at' => now()]) === 1) {
            Log::error('Revolut: the result of a refund is still unknown, check it in the Revolut panel', $context);
        }
    }

    /**
     * @throws RevolutApiException
     */
    private function read(string $revolutOrderId): RevolutOrder
    {
        $remote = $this->client->getOrder($revolutOrderId);

        if ($remote->id !== $revolutOrderId) {
            throw new RevolutApiException('Revolut answered with another order');
        }

        return $remote;
    }

    /**
     * The payment recorded on the order, or null when the current keys cannot refund it.
     *
     * @return array{order_id: string, amount: int, currency: string}|null
     */
    private function payment(Order $order): ?array
    {
        $payment = ((array) $order->data)['revolut_payment'] ?? null;

        if (!is_array($payment) || ($payment['sandbox'] ?? null) !== (bool) config('revolut.sandbox')) {
            return null;
        }

        $orderId = $payment['order_id'] ?? null;
        $amount = $payment['amount'] ?? null;
        $currency = $payment['currency'] ?? null;

        if (!is_string($orderId) || $orderId === '' || !is_int($amount) || !is_string($currency)) {
            return null;
        }

        return ['order_id' => $orderId, 'amount' => $amount, 'currency' => strtoupper($currency)];
    }

    private function isBaseCurrency(string $currency): bool
    {
        return $currency === strtoupper((string) config('money.defaultCurrency', 'PLN'));
    }

    /**
     * What the shop sent back of this payment, or may have sent. An order that was refunded
     * and paid again has refunds of the older payment too.
     */
    private function savedAmount(string $paymentId): int
    {
        return (int) RevolutRefund::query()
            ->where('payment_id', $paymentId)
            ->where('state', '!=', RefundState::Failed)
            ->sum('amount');
    }

    /**
     * @return Builder<RevolutRefund>
     */
    private function unknownRefunds(string $paymentId): Builder
    {
        return RevolutRefund::query()
            ->where('payment_id', $paymentId)
            ->where('state', RefundState::Requested);
    }

    /**
     * Saves a result found by asking. Nobody is waiting for it, so a failure goes to the log.
     */
    private function saveFound(RevolutRefund $refund, RefundState $state, bool $wasUnknown, ?string $refundId = null, ?string $reason = null): void
    {
        if ($this->save($refund, $state, $wasUnknown, $refundId, $reason) && $state === RefundState::Failed) {
            Log::error('Revolut: refund failed, the customer did not get the money', [
                'order' => $refund->orderNumber(),
                'amount' => $refund->amount,
                'currency' => $refund->currency,
                'reason' => $reason ?? 'no reason given',
            ]);
        }
    }

    /**
     * Saves a result unless the refund changed in the meantime.
     *
     * @return bool whether it was saved
     */
    private function save(RevolutRefund $refund, RefundState $state, bool $wasUnknown, ?string $refundId = null, ?string $reason = null): bool
    {
        $values = [
            'state' => $state,
            'was_unknown' => $wasUnknown,
            'refund_id' => $refundId ?? $refund->refund_id,
            'reason' => $state === RefundState::Failed && $reason !== null ? Str::limit($reason, 250, '') : null,
        ];

        if ($refund->state === RefundState::Requested) {
            $values['resolved_at'] = now();
        }

        $isSaved = RevolutRefund::query()->whereKey($refund->id)->where('state', $refund->state)->update($values) === 1;
        $refund->refresh();

        return $isSaved;
    }

    /**
     * What staff have to enter in the amount field to repeat $refund. A full refund, also of
     * another currency, is asked for with the order total: the form accepts nothing higher,
     * and handle() takes nothing lower for a full one.
     */
    private function numberToEnter(Order $order, RevolutRefund $refund): string
    {
        $isPartial = !$refund->is_full && $this->isBaseCurrency($refund->currency);

        return (string) ($isPartial ? $refund->amount : $order->total);
    }

    /**
     * Why there is no clear answer, for people. The technical message is in the log.
     */
    private function neutralReason(\Throwable $exception): string
    {
        return (string) __('revolut::refunds.'.match (true) {
            $exception->getPrevious() instanceof ConnectionException => 'no_answer',
            $exception instanceof RevolutApiException && $exception->httpStatus !== null => 'unclear_answer',
            default => 'internal_error',
        });
    }

    /**
     * In the time zone of the shop, which is named because staff may live in another one.
     */
    private function formatTime(?CarbonInterface $time): string
    {
        return (string) $time?->setTimezone((string) config('app.timezone', 'UTC'))->format('d.m.Y H:i T');
    }

    private function lock(int $orderId): Lock
    {
        return Cache::lock('revolut:refund:'.$orderId, RevolutApi::lockSeconds());
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function error(string $text, array $replace = [], ?\Throwable $previous = null): RevolutApiException
    {
        return new RevolutApiException((string) __('revolut::refunds.'.$text, $replace), previous: $previous);
    }
}
