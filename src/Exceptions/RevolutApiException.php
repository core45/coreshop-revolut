<?php

declare(strict_types=1);

namespace Core45\Revolut\Exceptions;

/**
 * A Revolut Merchant API call failed, or the data needed for one is missing.
 *
 * Carries the gateway's own error code and message. After a connection error it does not carry
 * the original exception, because its message holds the address with the search parameters.
 */
final class RevolutApiException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $apiErrorCode = null,
        public readonly ?int $httpStatus = null,
        ?\Throwable $previous = null,
        public readonly bool $connectionFailed = false,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
