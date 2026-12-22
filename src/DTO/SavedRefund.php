<?php

declare(strict_types=1);

namespace Core45\Revolut\DTO;

use Carbon\CarbonImmutable;
use Core45\Revolut\Enums\RefundState;

/**
 * One entry of `revolut_refunds` in `orders.data`, stored under its idempotency key.
 */
final readonly class SavedRefund
{
    /**
     * @param  string  $key  the idempotency key
     * @param  string|null  $id  the Revolut refund order, null until Revolut named it
     * @param  string  $paymentId  the Revolut order the money goes back from
     * @param  int  $amount  in minor units of $currency
     * @param  int  $refundedElsewhere  what Revolut counted as refunded when this refund was
     *                                  saved, minus the refunds the shop knew; at least this
     *                                  much was refunded in the Revolut dashboard
     * @param  bool  $retryExpected  staff were told that the result is unknown and that they
     *                               should press the button again, and do not know the result yet
     */
    public function __construct(
        public string $key,
        public ?string $id,
        public string $paymentId,
        public int $amount,
        public string $currency,
        public RefundState $state,
        public CarbonImmutable $createdAt,
        public int $refundedElsewhere = 0,
        public bool $retryExpected = false,
    ) {}

    /**
     * @param  array<mixed>  $entry
     * @return self|null null when the entry cannot be used
     */
    public static function fromStored(string $key, array $entry): ?self
    {
        $id = $entry['id'] ?? null;
        $paymentId = $entry['payment_id'] ?? null;
        $amount = $entry['amount'] ?? null;
        $currency = $entry['currency'] ?? null;
        $state = is_string($entry['state'] ?? null) ? RefundState::tryFrom($entry['state']) : null;
        $createdAt = $entry['created_at'] ?? null;

        if (!is_string($paymentId) || !is_int($amount) || !is_string($currency) || $state === null || !is_string($createdAt)) {
            return null;
        }

        return new self(
            key: $key,
            id: is_string($id) && $id !== '' ? $id : null,
            paymentId: $paymentId,
            amount: $amount,
            currency: $currency,
            state: $state,
            createdAt: CarbonImmutable::parse($createdAt),
            refundedElsewhere: is_int($entry['refunded_elsewhere'] ?? null) ? $entry['refunded_elsewhere'] : 0,
            retryExpected: ($entry['retry_expected'] ?? false) === true,
        );
    }

    /**
     * @return array{id: string|null, payment_id: string, amount: int, currency: string, state: string, created_at: string, refunded_elsewhere: int, retry_expected: bool}
     */
    public function toStored(): array
    {
        return [
            'id' => $this->id,
            'payment_id' => $this->paymentId,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'state' => $this->state->value,
            'created_at' => (string) $this->createdAt->toJSON(),
            'refunded_elsewhere' => $this->refundedElsewhere,
            'retry_expected' => $this->retryExpected,
        ];
    }

    public function withResult(RefundState $state, ?string $id = null, bool $retryExpected = false): self
    {
        return new self(
            key: $this->key,
            id: $id ?? $this->id,
            paymentId: $this->paymentId,
            amount: $this->amount,
            currency: $this->currency,
            state: $state,
            createdAt: $this->createdAt,
            refundedElsewhere: $this->refundedElsewhere,
            retryExpected: $retryExpected,
        );
    }

    /**
     * Whether the money is gone, on its way, or may be.
     */
    public function counts(): bool
    {
        return $this->state !== RefundState::Failed;
    }

    public function isUnfinished(): bool
    {
        return $this->state === RefundState::Requested || $this->state === RefundState::Processing;
    }

    public function isOlderThanHours(int $hours): bool
    {
        return $this->createdAt->addHours($hours)->isPast();
    }

    /**
     * For people, for example `250,00 PLN`.
     */
    public static function formatAmount(int $amount, string $currency): string
    {
        return number_format($amount / 100, 2, ',', ' ').' '.$currency;
    }

    public function formattedAmount(): string
    {
        return self::formatAmount($this->amount, $this->currency);
    }
}
