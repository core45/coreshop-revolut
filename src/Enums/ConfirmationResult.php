<?php

declare(strict_types=1);

namespace Core45\Revolut\Enums;

/**
 * What ConfirmRevolutPayment found out about one payment attempt.
 */
enum ConfirmationResult
{
    /** The payment was recorded now. */
    case Confirmed;

    /** The same payment was recorded before. */
    case AlreadyPaid;

    /** The order was already paid by something else; this payment has to be refunded. */
    case SecondPayment;

    /** Revolut does not report the attempt as paid. */
    case NotPaid;

    /** The attempt is unknown, or its payment does not match the order. */
    case Rejected;
}
