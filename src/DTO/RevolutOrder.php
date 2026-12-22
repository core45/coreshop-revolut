<?php

declare(strict_types=1);

namespace Core45\Revolut\DTO;

use Core45\Revolut\Enums\RevolutOrderState;

/**
 * An order as the Merchant API reports it. A refund is an order too, with type `refund`.
 */
final readonly class RevolutOrder
{
    public function __construct(
        public string $id,
        public ?string $token = null,
        public ?string $type = null,
        public ?RevolutOrderState $state = null,
        public ?int $amount = null,
        public ?string $currency = null,
        public ?string $reference = null,
        public int $refundedAmount = 0,
        public ?string $declineReason = null,
        private ?string $lastPaymentState = null,
        /** The refunded order; only a refund has one. */
        public ?string $relatedOrderId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromResponse(array $payload): self
    {
        $payments = is_array($payload['payments'] ?? null) ? $payload['payments'] : [];
        $lastPayment = end($payments);
        $lastPayment = is_array($lastPayment) ? $lastPayment : [];

        $merchantData = is_array($payload['merchant_order_data'] ?? null) ? $payload['merchant_order_data'] : [];
        $state = self::stringOrNull($payload['state'] ?? null);
        $currency = self::stringOrNull($payload['currency'] ?? null);

        return new self(
            id: self::stringOrNull($payload['id'] ?? null) ?? '',
            token: self::stringOrNull($payload['token'] ?? null),
            type: self::stringOrNull($payload['type'] ?? null),
            state: $state === null ? null : RevolutOrderState::tryFrom($state),
            amount: is_int($payload['amount'] ?? null) ? $payload['amount'] : null,
            currency: $currency === null ? null : strtoupper($currency),
            reference: self::stringOrNull($merchantData['reference'] ?? null),
            refundedAmount: is_int($payload['refunded_amount'] ?? null) ? $payload['refunded_amount'] : 0,
            declineReason: self::stringOrNull($lastPayment['decline_reason'] ?? null),
            lastPaymentState: self::stringOrNull($lastPayment['state'] ?? null),
            relatedOrderId: self::stringOrNull($payload['related_order_id'] ?? null),
        );
    }

    public function isPaid(): bool
    {
        return $this->type === 'payment' && $this->state === RevolutOrderState::Completed;
    }

    /**
     * Whether the shop no longer holds any of the money. It says nothing about the state or
     * type of the order; an order without an amount is never fully refunded.
     */
    public function isFullyRefunded(): bool
    {
        return $this->amount > 0 && $this->refundedAmount >= $this->amount;
    }

    /**
     * A declined Revolut Pay refund answers HTTP 200 with the order still `processing`,
     * so the last payment attempt counts as much as the order state.
     */
    public function isDeclined(): bool
    {
        return in_array($this->state, [RevolutOrderState::Failed, RevolutOrderState::Cancelled], true)
            || in_array($this->lastPaymentState, ['declined', 'failed'], true);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
