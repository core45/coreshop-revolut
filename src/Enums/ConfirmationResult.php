<?php

declare(strict_types=1);

namespace Core45\Revolut\Enums;

/**
 * What ConfirmRevolutPayment found out about one payment attempt.
 */
enum ConfirmationResult
{
    /** The payment was recorded now, also when it was late and its order is held for review. */
    case Confirmed;

    /**
     * This payment is already recorded on the order. It does not say that the order is
     * marked paid now: staff may have set it back to unpaid. Read `$order->paid` for that.
     */
    case AlreadyPaid;

    /**
     * The order was already paid by another payment or marked paid by hand, so a person has to
     * decide whether this payment is refunded.
     */
    case SecondPayment;

    /** Revolut does not report the attempt as paid, or the payment was fully refunded. */
    case NotPaid;

    /**
     * The last payment was declined. The Revolut order is still pending, so the customer can
     * try again.
     */
    case Declined;

    /** The attempt is unknown or of another environment, or its payment does not match the order. */
    case Rejected;
}
