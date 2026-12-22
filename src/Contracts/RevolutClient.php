<?php

declare(strict_types=1);

namespace Core45\Revolut\Contracts;

use Core45\Revolut\DTO\RevolutOrder;
use Core45\Revolut\DTO\RevolutWebhook;
use Core45\Revolut\Exceptions\RevolutApiException;

/**
 * The part of the Revolut Merchant API this gateway uses.
 *
 * Every method throws RevolutApiException when the call fails. Nothing is retried.
 */
interface RevolutClient
{
    /**
     * @param  array<string, mixed>  $payload  from RevolutOrderPayload::for()
     *
     * @throws RevolutApiException
     */
    public function createOrder(array $payload): RevolutOrder;

    /**
     * @throws RevolutApiException
     */
    public function getOrder(string $orderId): RevolutOrder;

    /**
     * @throws RevolutApiException
     */
    public function cancelOrder(string $orderId): RevolutOrder;

    /**
     * Returns the new refund order. A declined refund is not an exception: check isDeclined().
     *
     * @param  int  $amount  in minor units
     *
     * @throws RevolutApiException
     */
    public function refund(string $orderId, int $amount, string $currency, string $idempotencyKey): RevolutOrder;

    /**
     * @param  list<string>  $events
     *
     * @throws RevolutApiException
     */
    public function createWebhook(string $url, array $events): RevolutWebhook;

    /**
     * The list carries no signing secrets; use getWebhook() for one.
     *
     * @return list<RevolutWebhook>
     *
     * @throws RevolutApiException
     */
    public function listWebhooks(): array;

    /**
     * @throws RevolutApiException
     */
    public function getWebhook(string $webhookId): RevolutWebhook;
}
