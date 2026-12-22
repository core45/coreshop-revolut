<?php

declare(strict_types=1);

namespace Core45\Revolut\Exceptions;

/**
 * A Revolut Merchant API call failed, or the data needed for one is missing.
 *
 * Carries the gateway's own error code and message, and distinguishes permanent
 * failures (bad credentials, validation) from transient ones worth retrying.
 */
final class RevolutApiException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $apiErrorCode = null,
        public readonly ?int $httpStatus = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function isRetryable(): bool
    {
        return $this->httpStatus !== null && $this->httpStatus >= 500;
    }
}
