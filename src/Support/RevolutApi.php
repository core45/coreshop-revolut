<?php

declare(strict_types=1);

namespace Core45\Revolut\Support;

/**
 * What the configuration says about the Merchant API, for everything that depends on it.
 */
final class RevolutApi
{
    private const int MIN_LOCK_SECONDS = 60;

    private const int DEFAULT_TIMEOUT_SECONDS = 10;

    /**
     * The host of the environment in use, without a trailing slash. It serves the API and the
     * script of the payment page.
     */
    public static function baseUrl(): string
    {
        $url = config('revolut.sandbox') ? config('revolut.sandbox_url') : config('revolut.production_url');

        return rtrim((string) $url, '/');
    }

    /**
     * How long to lock an order while Revolut is asked about it: longer than the API calls made
     * under the lock, so a slow answer cannot let a second request in.
     */
    public static function lockSeconds(): int
    {
        return max(self::MIN_LOCK_SECONDS, 5 * self::timeoutSeconds());
    }

    /**
     * How long to wait for one answer. Zero would mean no limit, so an empty or invalid setting
     * gives the default.
     */
    public static function timeoutSeconds(): int
    {
        $seconds = (int) config('revolut.timeout');

        return $seconds > 0 ? $seconds : self::DEFAULT_TIMEOUT_SECONDS;
    }
}
