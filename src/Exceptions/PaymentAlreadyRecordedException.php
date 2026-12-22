<?php

declare(strict_types=1);

namespace Core45\Revolut\Exceptions;

/**
 * The order is unpaid, but a Revolut payment that was not fully refunded is recorded on it.
 */
final class PaymentAlreadyRecordedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('A Revolut payment is already recorded on this order.');
    }
}
