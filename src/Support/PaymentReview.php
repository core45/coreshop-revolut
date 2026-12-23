<?php

declare(strict_types=1);

namespace Core45\Revolut\Support;

use App\Models\Order;
use Core45\Payments\Enums\LatePaymentReason;

/**
 * Tells whether MarkOrderAsPaid held the payment it has just recorded.
 *
 * It stores the reason on the order and keeps it there after staff decide. A reason alone can
 * therefore belong to an earlier payment of the same order, so the review stored before the
 * payment is compared with the one stored after it.
 */
final class PaymentReview
{
    /**
     * The review stored on $order, whatever its state. Read it before the payment is recorded.
     */
    public static function storedOn(Order $order): mixed
    {
        return ((array) $order->data)[LatePaymentReason::DATA_KEY] ?? null;
    }

    /**
     * Why the payment recorded since then is held, or null when it was on time.
     *
     * @param  mixed  $earlierReview  what storedOn() returned before the payment was recorded
     */
    public static function reasonSince(mixed $earlierReview, Order $order): ?LatePaymentReason
    {
        return self::storedOn($order) === $earlierReview ? null : LatePaymentReason::recordedOn($order);
    }
}
