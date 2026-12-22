<?php

declare(strict_types=1);

namespace Core45\Revolut\DTO;

/**
 * A registered webhook. The signing secret is only present when the API returns it.
 */
final readonly class RevolutWebhook
{
    /** The only event the shop acts on. */
    public const string ORDER_COMPLETED = 'ORDER_COMPLETED';

    /**
     * @param  list<string>  $events
     */
    public function __construct(
        public string $id,
        public string $url,
        public array $events = [],
        public ?string $signingSecret = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromResponse(array $payload): self
    {
        $events = is_array($payload['events'] ?? null) ? $payload['events'] : [];
        $secret = $payload['signing_secret'] ?? null;

        return new self(
            id: is_string($payload['id'] ?? null) ? $payload['id'] : '',
            url: is_string($payload['url'] ?? null) ? $payload['url'] : '',
            events: array_values(array_filter($events, is_string(...))),
            signingSecret: is_string($secret) && $secret !== '' ? $secret : null,
        );
    }
}
