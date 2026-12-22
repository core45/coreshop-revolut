<?php

declare(strict_types=1);

namespace Core45\Revolut\Actions;

use App\Models\Order;
use Carbon\CarbonImmutable;
use Core45\Revolut\Contracts\RevolutClient;
use Core45\Revolut\DTO\RevolutOrder;
use Core45\Revolut\DTO\SavedRefund;
use Core45\Revolut\Enums\RefundState;
use Core45\Revolut\Enums\RevolutOrderState;
use Core45\Revolut\Exceptions\RevolutApiException;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sends refunds and follows them until Revolut reports the final result.
 *
 * Every refund is saved as `requested` before it is sent, so a request whose answer is lost
 * is known afterwards. While it is unclear whether such a request moved money, nothing new
 * is sent. Exception messages are shown to staff as they are.
 */
final class RefundRevolutPayment
{
    /**
     * A refund with an unknown result is sent again, with its original key, only while it is
     * younger than this. Revolut does not document how long it remembers a key, and a
     * forgotten key would refund twice.
     */
    private const int RESEND_HOURS = 24;

    /**
     * Revolut finishes a refund within 2 days, and a request is repeated for RESEND_HOURS at
     * most. After this many hours Revolut counts it as refunded, or it never happened.
     */
    private const int FINAL_HOURS = 72;

    private const int LOCK_SECONDS = 60;

    private const string REFUNDS_KEY = 'revolut_refunds';

    public function __construct(private readonly RevolutClient $client) {}

    /**
     * Whether $order has something to refund. Sends no request.
     */
    public function isPossible(Order $order): bool
    {
        $payment = $this->payment($order);

        if (!$order->paid || $payment === null) {
            return false;
        }

        $refunds = $this->refundsOf($order, $payment['order_id']);

        // An unknown refund may cover the whole payment, and staff must be able to repeat it.
        return $payment['amount'] > $this->countedAmount($refunds)
            || $this->requested($refunds) !== null;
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
        $lock = $this->lock($order);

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
     * Finds out what became of the unfinished refunds. Never sends money.
     *
     * A refund that cannot be checked is reported and stays as it is.
     */
    public function settle(Order $order): void
    {
        $lock = $this->lock($order);

        // A refund is being sent right now; the next run looks at its result.
        if (!$lock->get()) {
            return;
        }

        try {
            $order->refresh();

            // Those with an id first: their results help to judge the others.
            [$named, $unnamed] = collect($this->unfinished($order))
                ->partition(static fn (SavedRefund $refund): bool => $refund->id !== null);

            foreach ($named as $refund) {
                $this->reportFailure(fn () => $this->follow($order, $refund));
            }

            foreach ($unnamed as $refund) {
                $this->reportFailure(fn () => $this->resolve(
                    $order,
                    $refund,
                    $this->read($refund->paymentId)->refundedAmount,
                ));
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Unfinished refunds the current keys can ask about.
     *
     * @return list<SavedRefund>
     */
    public function unfinished(Order $order): array
    {
        if ($this->payment($order) === null) {
            return [];
        }

        return array_values(array_filter(
            $this->savedRefunds($order),
            static fn (SavedRefund $refund): bool => $refund->isUnfinished(),
        ));
    }

    /**
     * @return array<string, SavedRefund> by idempotency key
     */
    public function savedRefunds(Order $order): array
    {
        $refunds = [];

        foreach ($this->storedEntries($order) as $key => $entry) {
            $refund = is_array($entry) ? SavedRefund::fromStored((string) $key, $entry) : null;

            if ($refund !== null) {
                $refunds[$refund->key] = $refund;
            }
        }

        return $refunds;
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
        $isBaseCurrency = $payment['currency'] === strtoupper((string) config('money.defaultCurrency', 'PLN'));

        if (!$isFull && !$isBaseCurrency) {
            throw $this->error('full_only', ['currency' => $payment['currency']]);
        }

        // A full refund never sends more than the amount staff confirmed: the order total may
        // have been lowered after the payment. In another currency the two do not compare.
        $amountFor = static fn (int $remaining): int => match (true) {
            !$isBaseCurrency => $remaining,
            $isFull => min($amount, $remaining),
            default => $amount,
        };

        $refundedAtRevolut = $this->refundedAtRevolut($payment['order_id']);

        if ($this->finishUnknown($order, $payment, $amountFor, $refundedAtRevolut)) {
            return;
        }

        $this->refuseRetryOfKnownRefund($order, $payment, $amountFor, $refundedAtRevolut);

        $this->send($order, $this->open($order, $payment, $amountFor, $refundedAtRevolut), isRepeated: false);
    }

    /**
     * Deals with a refund whose result is unknown, before any new one.
     *
     * @param  array{order_id: string, amount: int, currency: string}  $payment
     * @param  \Closure(int): int  $amountFor  the amount to refund when that much is left
     * @return bool whether the refund staff asked for is done with
     *
     * @throws RevolutApiException while the unknown refund stands in the way
     */
    private function finishUnknown(Order $order, array $payment, \Closure $amountFor, int $refundedAtRevolut): bool
    {
        $unknown = $this->requested($this->refundsOf($order, $payment['order_id']));

        if ($unknown === null) {
            return false;
        }

        $isSameAmount = $this->isRepeatOf($order, $payment, $unknown, $amountFor, $refundedAtRevolut);
        $resolved = $this->resolve($order, $unknown, $refundedAtRevolut);

        if ($resolved->state === RefundState::Failed) {
            return false;
        }

        if ($resolved->state !== RefundState::Requested) {
            if ($isSameAmount) {
                $this->save($order, $resolved->withResult($resolved->state));
            }

            return $isSameAmount;
        }

        if ($resolved->isOlderThanHours(self::RESEND_HOURS)) {
            throw $this->error('too_old', ['amount' => $resolved->formattedAmount()]);
        }

        if (!$isSameAmount) {
            throw $this->error('unfinished', ['amount' => $resolved->formattedAmount()]);
        }

        $this->send($order, $resolved, isRepeated: true);

        return true;
    }

    /**
     * Staff were told to repeat a refund with an unknown result, and meanwhile the reconcile
     * command found out that Revolut has it. Taking the repetition for a new refund would pay
     * twice.
     *
     * @param  array{order_id: string, amount: int, currency: string}  $payment
     * @param  \Closure(int): int  $amountFor
     *
     * @throws RevolutApiException once; after that staff know, and the same amount is a new refund
     */
    private function refuseRetryOfKnownRefund(Order $order, array $payment, \Closure $amountFor, int $refundedAtRevolut): void
    {
        foreach ($this->refundsOf($order, $payment['order_id']) as $refund) {
            if ($refund->retryExpected
                && $refund->counts()
                && $this->isRepeatOf($order, $payment, $refund, $amountFor, $refundedAtRevolut)
            ) {
                $this->save($order, $refund->withResult($refund->state));

                throw $this->error('already_sent', ['amount' => $refund->formattedAmount()]);
            }
        }
    }

    /**
     * Whether staff ask for the same amount as $refund. "All that is left" is taken as it was
     * without $refund, so repeating a full refund matches it.
     *
     * @param  array{order_id: string, amount: int, currency: string}  $payment
     * @param  \Closure(int): int  $amountFor
     */
    private function isRepeatOf(Order $order, array $payment, SavedRefund $refund, \Closure $amountFor, int $refundedAtRevolut): bool
    {
        $others = $this->countedAmount($this->refundsOf($order, $payment['order_id'], $refund));

        if ($refundedAtRevolut >= $refund->refundedElsewhere + $others + $refund->amount) {
            $refundedAtRevolut -= $refund->amount;
        }

        return $refund->amount === $amountFor($payment['amount'] - max($refundedAtRevolut, $others));
    }

    /**
     * Saves a new refund as `requested`.
     *
     * Everything is decided on the locked row, so two processes cannot both open one, even
     * if the cache lock was lost.
     *
     * @param  array{order_id: string, amount: int, currency: string}  $payment
     * @param  \Closure(int): int  $amountFor
     *
     * @throws RevolutApiException when less is left than asked for
     */
    private function open(Order $order, array $payment, \Closure $amountFor, int $refundedAtRevolut): SavedRefund
    {
        $refund = DB::transaction(function () use ($order, $payment, $amountFor, $refundedAtRevolut): SavedRefund {
            $locked = $this->lockedRow($order);
            $refunds = $this->refundsOf($locked, $payment['order_id']);

            if ($this->requested($refunds) !== null) {
                throw $this->error('running');
            }

            $counted = $this->countedAmount($refunds);
            $remaining = $payment['amount'] - max($refundedAtRevolut, $counted);

            if ($remaining < 1) {
                throw $this->error('nothing_left');
            }

            $amount = $amountFor($remaining);

            if ($amount > $remaining) {
                throw $this->error('too_much', ['remaining' => SavedRefund::formatAmount($remaining, $payment['currency'])]);
            }

            $refund = new SavedRefund(
                key: (string) Str::uuid(),
                id: null,
                paymentId: $payment['order_id'],
                amount: $amount,
                currency: $payment['currency'],
                state: RefundState::Requested,
                createdAt: CarbonImmutable::now(),
                refundedElsewhere: max(0, $refundedAtRevolut - $counted),
            );
            $this->store($locked, $refund);

            return $refund;
        });

        $order->refresh();

        return $refund;
    }

    /**
     * @param  bool  $isRepeated  whether the same request may have reached Revolut before
     *
     * @throws RevolutApiException unless Revolut accepted the refund
     */
    private function send(Order $order, SavedRefund $refund, bool $isRepeated): void
    {
        try {
            $remote = $this->client->refund($refund->paymentId, $refund->amount, $refund->currency, $refund->key);
            $state = $this->stateOf($remote);
            $this->save($order, $refund->withResult($state, $remote->id));
        } catch (\Throwable $exception) {
            // A refused repetition says nothing about the first request.
            if (!$isRepeated && $this->isRefusal($exception)) {
                $this->save($order, $refund->withResult(RefundState::Failed));

                throw $this->error('rejected', [
                    'amount' => $refund->formattedAmount(),
                    'reason' => $exception->getMessage(),
                ], $exception);
            }

            report($exception);

            // Only a RevolutApiException message is known to carry no query bindings.
            throw $this->error('unknown', [
                'amount' => $refund->formattedAmount(),
                'reason' => $exception instanceof RevolutApiException
                    ? $exception->getMessage()
                    : (string) __('revolut::refunds.internal_error'),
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
    private function follow(Order $order, SavedRefund $refund): void
    {
        $remote = $this->read((string) $refund->id);
        $state = $this->stateOf($remote);

        if ($state !== $refund->state) {
            $this->change(
                $order,
                $refund,
                $refund->withResult($state, retryExpected: $refund->retryExpected),
                $remote->declineReason ?? 'no reason given',
            );
        }
    }

    /**
     * A refund Revolut has not named shows only in the amount Revolut counts as refunded.
     * Saves what that amount proves; the refund stays as it is while it proves nothing.
     */
    private function resolve(Order $order, SavedRefund $refund, int $refundedAtRevolut): SavedRefund
    {
        $others = $this->refundsOf($order, $refund->paymentId, $refund);
        $completed = array_filter($others, static fn (SavedRefund $other): bool => $other->state === RefundState::Completed);
        $withoutOthers = $refund->refundedElsewhere + $refund->amount;

        // Other refunds in progress may be counted by Revolut or not. They are assumed to be
        // when looking for proof that this one arrived, and not to be when looking for proof
        // that it did not.
        $arrived = $refundedAtRevolut >= $withoutOthers + $this->countedAmount($others);
        $missing = $refundedAtRevolut < $withoutOthers + $this->countedAmount($completed);
        $isFinal = $refund->isOlderThanHours(self::FINAL_HOURS);

        $state = match (true) {
            $arrived => $isFinal ? RefundState::Completed : RefundState::Processing,
            $missing && $isFinal => RefundState::Failed,
            default => $refund->state,
        };

        if ($state === $refund->state) {
            return $refund;
        }

        return $this->change(
            $order,
            $refund,
            $refund->withResult($state, retryExpected: $refund->state === RefundState::Requested || $refund->retryExpected),
            'not counted as refunded by Revolut',
        );
    }

    /**
     * @throws RevolutApiException
     */
    private function refundedAtRevolut(string $paymentId): int
    {
        try {
            return $this->read($paymentId)->refundedAmount;
        } catch (RevolutApiException $exception) {
            report($exception);

            throw $this->error('unavailable', ['reason' => $exception->getMessage()], $exception);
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

    /**
     * The refunds of one payment. An order that was refunded and paid again has older ones.
     *
     * @return array<string, SavedRefund>
     */
    private function refundsOf(Order $order, string $paymentId, ?SavedRefund $except = null): array
    {
        return array_filter(
            $this->savedRefunds($order),
            static fn (SavedRefund $refund): bool => $refund->paymentId === $paymentId && $refund->key !== $except?->key,
        );
    }

    /**
     * @param  array<string, SavedRefund>  $refunds
     */
    private function requested(array $refunds): ?SavedRefund
    {
        return array_find($refunds, static fn (SavedRefund $refund): bool => $refund->state === RefundState::Requested);
    }

    /**
     * @param  array<string, SavedRefund>  $refunds
     */
    private function countedAmount(array $refunds): int
    {
        return array_sum(array_map(static fn (SavedRefund $refund): int => $refund->counts() ? $refund->amount : 0, $refunds));
    }

    /**
     * Saves a result found by asking, unless the refund changed in the meantime.
     *
     * @return SavedRefund the refund as it is stored now
     */
    private function change(Order $order, SavedRefund $from, SavedRefund $to, string $failureReason): SavedRefund
    {
        $changed = DB::transaction(function () use ($order, $from, $to): bool {
            $locked = $this->lockedRow($order);
            $current = $this->savedRefunds($locked)[$from->key] ?? null;

            if ($current?->state !== $from->state) {
                return false;
            }

            $this->store($locked, $to);

            return true;
        });

        $order->refresh();

        if (!$changed) {
            return $this->savedRefunds($order)[$from->key] ?? $from;
        }

        if ($to->state === RefundState::Failed) {
            Log::error('Revolut: refund failed, the customer did not get the money', [
                'order' => $order->uuid,
                'amount' => $to->amount,
                'currency' => $to->currency,
                'reason' => $failureReason,
            ]);
        }

        return $to;
    }

    private function save(Order $order, SavedRefund $refund): void
    {
        DB::transaction(fn () => $this->store($this->lockedRow($order), $refund));

        $order->refresh();
    }

    /**
     * Writes one refund into a locked row and leaves the rest of `orders.data` alone.
     */
    private function store(Order $locked, SavedRefund $refund): void
    {
        $locked->data = [
            ...(array) $locked->data,
            self::REFUNDS_KEY => [...$this->storedEntries($locked), $refund->key => $refund->toStored()],
        ];
        $locked->save();
    }

    /**
     * @return array<mixed>
     */
    private function storedEntries(Order $order): array
    {
        $stored = ((array) $order->data)[self::REFUNDS_KEY] ?? null;

        return is_array($stored) ? $stored : [];
    }

    private function lockedRow(Order $order): Order
    {
        return Order::query()->withTrashed()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
    }

    private function lock(Order $order): Lock
    {
        return Cache::lock("revolut:refund:{$order->id}", self::LOCK_SECONDS);
    }

    /**
     * @param  \Closure(): mixed  $check
     */
    private function reportFailure(\Closure $check): void
    {
        try {
            $check();
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function error(string $text, array $replace = [], ?\Throwable $previous = null): RevolutApiException
    {
        return new RevolutApiException((string) __('revolut::refunds.'.$text, $replace), previous: $previous);
    }
}
