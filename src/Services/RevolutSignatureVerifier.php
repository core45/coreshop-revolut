<?php

declare(strict_types=1);

namespace Core45\Revolut\Services;

use Illuminate\Http\Request;

/**
 * Verifies that a webhook was signed by Revolut and is recent.
 *
 * The signature is `v1=` plus the hex HMAC-SHA256 of `v1.{timestamp}.{raw body}`. While a
 * secret is being rotated the header holds several comma-separated signatures; one match
 * is enough.
 */
final class RevolutSignatureVerifier
{
    public function isValid(Request $request): bool
    {
        $secret = config('revolut.webhook_secret');

        if (!is_string($secret) || blank($secret)) {
            return false;
        }

        $timestamp = (string) $request->headers->get('Revolut-Request-Timestamp');

        if (!$this->isRecent($timestamp)) {
            return false;
        }

        $expected = 'v1='.hash_hmac('sha256', 'v1.'.$timestamp.'.'.$request->getContent(), $secret);

        return array_any(
            explode(',', (string) $request->headers->get('Revolut-Signature')),
            static fn (string $signature): bool => hash_equals($expected, trim($signature)),
        );
    }

    /**
     * The timestamp is in milliseconds and may be off by the tolerance in both directions.
     */
    private function isRecent(string $timestamp): bool
    {
        $toleranceMs = (int) config('revolut.webhook_tolerance', 300) * 1000;

        return ctype_digit($timestamp)
            && abs(now()->getTimestampMs() - (int) $timestamp) <= $toleranceMs;
    }
}
