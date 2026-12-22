<?php

declare(strict_types=1);

namespace Core45\Revolut\Services;

use Core45\Revolut\Contracts\RevolutClient;
use Core45\Revolut\DTO\RevolutOrder;
use Core45\Revolut\DTO\RevolutWebhook;
use Core45\Revolut\Exceptions\RevolutApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Revolut Merchant API over HTTP, authorised with the secret key.
 *
 * Nothing is retried: creating an order is not idempotent, and a refund is only safe
 * to send again with its original key, which the caller owns.
 */
final class HttpRevolutClient implements RevolutClient
{
    public function createOrder(array $payload): RevolutOrder
    {
        return $this->toOrder($this->call(
            'createOrder',
            fn (PendingRequest $request): Response => $request->post($this->url('api/orders'), $payload),
        ));
    }

    public function getOrder(string $orderId): RevolutOrder
    {
        $url = $this->url('api/orders/'.$this->segment($orderId));

        return $this->toOrder($this->call('getOrder', fn (PendingRequest $request): Response => $request->get($url)));
    }

    public function cancelOrder(string $orderId): RevolutOrder
    {
        $url = $this->url('api/orders/'.$this->segment($orderId).'/cancel');

        // send() rather than post(): the endpoint takes no body, and post() would send `[]`.
        return $this->toOrder($this->call('cancelOrder', fn (PendingRequest $request): Response => $request->send('POST', $url)));
    }

    public function findOrders(string $reference): array
    {
        if ($reference === '') {
            throw new RevolutApiException('Revolut order reference is empty');
        }

        $orders = $this->call(
            'findOrders',
            fn (PendingRequest $request): Response => $request->get($this->url('api/orders'), [
                'merchant_order_data_reference' => $reference,
            ]),
        )->json('orders');

        // An unrecognised body must not read as "no such refund": that could send money twice.
        if (!is_array($orders) || !array_is_list($orders)) {
            throw new RevolutApiException('Revolut findOrders returned an unexpected response');
        }

        return array_map(function (mixed $data): RevolutOrder {
            $order = RevolutOrder::fromResponse(is_array($data) ? $data : []);

            return $order->id !== '' ? $order : throw new RevolutApiException('Revolut returned no order id');
        }, $orders);
    }

    public function refund(string $orderId, int $amount, string $currency, string $idempotencyKey): RevolutOrder
    {
        if ($amount < 1) {
            throw new RevolutApiException('Revolut refund amount must be greater than zero');
        }

        $url = $this->url('api/orders/'.$this->segment($orderId).'/refund');

        return $this->toOrder($this->call(
            'refund',
            fn (PendingRequest $request): Response => $request
                ->withHeader('Idempotency-Key', $idempotencyKey)
                ->post($url, [
                    'amount' => $amount,
                    'currency' => $currency,
                    'merchant_order_data' => ['reference' => $idempotencyKey],
                ]),
        ));
    }

    public function createWebhook(string $url, array $events): RevolutWebhook
    {
        return $this->toWebhook((array) $this->call(
            'createWebhook',
            fn (PendingRequest $request): Response => $request->post($this->url('api/webhooks'), [
                'url' => $url,
                'events' => $events,
            ]),
        )->json());
    }

    public function listWebhooks(): array
    {
        $response = $this->call(
            'listWebhooks',
            fn (PendingRequest $request): Response => $request->get($this->url('api/webhooks')),
        );

        $webhooks = $response->json('webhooks');

        if ($webhooks === null && str_starts_with(ltrim($response->body()), '[')) {
            $webhooks = $response->json();
        }

        // An unrecognised body must not read as "nothing registered": that would create duplicates.
        if (!is_array($webhooks) || !array_is_list($webhooks)) {
            throw new RevolutApiException('Revolut listWebhooks returned an unexpected response');
        }

        return array_map($this->toWebhook(...), array_values(array_filter($webhooks, is_array(...))));
    }

    public function getWebhook(string $webhookId): RevolutWebhook
    {
        $url = $this->url('api/webhooks/'.$this->segment($webhookId));

        return $this->toWebhook((array) $this->call('getWebhook', fn (PendingRequest $request): Response => $request->get($url))->json());
    }

    /**
     * @param  callable(PendingRequest): Response  $send
     * @return Response a successful response carrying a JSON array or object
     *
     * @throws RevolutApiException
     */
    private function call(string $context, callable $send): Response
    {
        $secretKey = (string) config('revolut.secret_key');

        if ($secretKey === '') {
            throw new RevolutApiException('Revolut secret key is not configured');
        }

        $request = Http::withToken($secretKey)
            ->withHeader('Revolut-Api-Version', (string) config('revolut.api_version'))
            ->acceptJson()
            ->timeout((int) config('revolut.timeout', 10));

        try {
            $response = $send($request);
        } catch (ConnectionException $exception) {
            Log::error('Revolut API error', [
                'context' => $context,
                'status' => null,
                'message' => 'connection error',
            ]);

            throw new RevolutApiException('Revolut '.$context.' failed: connection error', previous: $exception);
        }

        if (!$response->successful()) {
            $this->fail($response, $context);
        }

        if (!is_array($response->json())) {
            Log::error('Revolut API error', [
                'context' => $context,
                'status' => $response->status(),
                'message' => 'unexpected response',
            ]);

            throw new RevolutApiException(
                'Revolut '.$context.' returned an unexpected response',
                httpStatus: $response->status(),
            );
        }

        return $response;
    }

    /**
     * Log and throw with Revolut's own error detail: never the request, headers or raw body.
     *
     * @throws RevolutApiException
     */
    private function fail(Response $response, string $context): never
    {
        $code = $response->json('code');
        $code = (is_string($code) && $code !== '') || is_int($code) ? (string) $code : null;

        $message = $response->json('message');
        $message = is_string($message) && $message !== '' ? $message : $response->reason();
        // Revolut may echo a rejected value back, and the customer email is one of them.
        $message = (string) preg_replace('/[^\s@<>"\']+@[^\s@<>"\',;]+/', '[email]', $message);

        $errorId = $response->json('errorId');

        Log::error('Revolut API error', [
            'context' => $context,
            'status' => $response->status(),
            'code' => $code,
            'message' => $message,
            'error_id' => is_string($errorId) ? $errorId : null,
        ]);

        throw new RevolutApiException(
            'Revolut '.$context.' failed: '.$message,
            apiErrorCode: $code,
            httpStatus: $response->status(),
        );
    }

    /**
     * An empty id would silently turn the call into one on the collection endpoint.
     *
     * @throws RevolutApiException
     */
    private function segment(string $id): string
    {
        if ($id === '') {
            throw new RevolutApiException('Revolut id is empty');
        }

        return rawurlencode($id);
    }

    private function url(string $path): string
    {
        $base = config('revolut.sandbox') ? config('revolut.sandbox_url') : config('revolut.production_url');

        return rtrim((string) $base, '/').'/'.$path;
    }

    private function toOrder(Response $response): RevolutOrder
    {
        $order = RevolutOrder::fromResponse((array) $response->json());

        if ($order->id === '') {
            throw new RevolutApiException('Revolut returned no order id');
        }

        return $order;
    }

    /**
     * @param  array<mixed>  $data
     */
    private function toWebhook(array $data): RevolutWebhook
    {
        $webhook = RevolutWebhook::fromResponse($data);

        if ($webhook->id === '') {
            throw new RevolutApiException('Revolut returned no webhook id');
        }

        return $webhook;
    }
}
