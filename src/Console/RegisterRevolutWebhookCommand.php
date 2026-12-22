<?php

declare(strict_types=1);

namespace Core45\Revolut\Console;

use Core45\Revolut\Contracts\RevolutClient;
use Core45\Revolut\DTO\RevolutWebhook;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\RevolutServiceProvider;
use Illuminate\Console\Command;

/**
 * Registers the shop's webhook at Revolut and shows its signing secret.
 *
 * The secret is printed for the operator to paste into `.env`; it is never written or
 * logged. Running the command again recovers a lost secret without a second webhook.
 */
final class RegisterRevolutWebhookCommand extends Command
{
    protected $signature = 'revolut:webhook {--list : Show the registered webhooks, without their secrets}';

    protected $description = 'Register the Revolut webhook and print its signing secret';

    public function handle(RevolutClient $client): int
    {
        try {
            return $this->option('list') ? $this->showWebhooks($client) : $this->register($client);
        } catch (RevolutApiException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function showWebhooks(RevolutClient $client): int
    {
        $webhooks = $client->listWebhooks();

        if ($webhooks === []) {
            $this->info('No webhooks are registered.');

            return self::SUCCESS;
        }

        $this->table(['ID', 'URL', 'Events'], array_map(
            fn (RevolutWebhook $webhook): array => [$webhook->id, $webhook->url, implode(', ', $webhook->events)],
            $webhooks,
        ));

        return self::SUCCESS;
    }

    private function register(RevolutClient $client): int
    {
        $url = (string) (config('revolut.webhook_url') ?: url(RevolutServiceProvider::WEBHOOK_PATH));

        if (!$this->isReachableUrl($url)) {
            $this->error('Revolut cannot call "'.$url.'". Set REVOLUT_WEBHOOK_URL to a public https address: with a public domain name (not localhost, .test, .local or an IP address) and no underscore in it.');

            return self::FAILURE;
        }

        $matches = collect($client->listWebhooks())
            ->filter(fn (RevolutWebhook $webhook): bool => $this->normaliseUrl($webhook->url) === $this->normaliseUrl($url));

        if ($matches->count() > 1) {
            $this->warn('More than one webhook is registered for this URL: '.$matches->pluck('id')->implode(', ').'. Delete the extra ones in Revolut.');
        }

        $existing = $matches->first(fn (RevolutWebhook $webhook): bool => in_array(RevolutWebhook::ORDER_COMPLETED, $webhook->events, true))
            ?? $matches->first();

        if ($existing === null) {
            $webhook = $client->createWebhook($url, [RevolutWebhook::ORDER_COMPLETED]);
            $this->info('Webhook registered for '.$url);
        } else {
            $webhook = $client->getWebhook($existing->id);
            $this->info('A webhook is already registered for '.$url);
        }

        if ($webhook->signingSecret === null) {
            $this->error('Revolut returned no signing secret for webhook '.$webhook->id.'.');

            return self::FAILURE;
        }

        $this->line('Add this line to your .env file:');
        $this->line('REVOLUT_WEBHOOK_SECRET='.$webhook->signingSecret);

        if (!in_array(RevolutWebhook::ORDER_COMPLETED, $webhook->events, true)) {
            $this->warn('Webhook '.$webhook->id.' does not send '.RevolutWebhook::ORDER_COMPLETED.'. Delete it in Revolut and run this command again.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function isReachableUrl(string $url): bool
    {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            return false;
        }

        $host = $this->host($url);
        $labels = explode('.', $host);
        $lastLabel = end($labels);

        // A numeric last label covers IPv4 addresses; IPv6 addresses have no dot or end in one.
        return count($labels) > 1
            && !ctype_digit($lastLabel)
            && !in_array($lastLabel, ['localhost', 'test', 'local'], true)
            && !str_contains($host, '_');
    }

    /**
     * The same address can be written with another case, a trailing dot or the default port.
     */
    private function normaliseUrl(string $url): string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $port = parse_url($url, PHP_URL_PORT);
        $query = parse_url($url, PHP_URL_QUERY);

        return $scheme.'://'.$this->host($url)
            .($port === null || $port === ($scheme === 'https' ? 443 : 80) ? '' : ':'.$port)
            .parse_url($url, PHP_URL_PATH)
            .($query === null ? '' : '?'.$query);
    }

    private function host(string $url): string
    {
        return strtolower(rtrim(trim((string) parse_url($url, PHP_URL_HOST), '[]'), '.'));
    }
}
