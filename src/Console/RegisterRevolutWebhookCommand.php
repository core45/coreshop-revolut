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
    private const string EVENT = 'ORDER_COMPLETED';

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
            $this->error('Revolut cannot call "'.$url.'". Set REVOLUT_WEBHOOK_URL to a public https address: no localhost, no IP address and no underscore in the host name.');

            return self::FAILURE;
        }

        $existing = collect($client->listWebhooks())->first(fn (RevolutWebhook $webhook): bool => $webhook->url === $url);

        if ($existing === null) {
            $webhook = $client->createWebhook($url, [self::EVENT]);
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

        if (!in_array(self::EVENT, $webhook->events, true)) {
            $this->warn('Webhook '.$webhook->id.' does not send '.self::EVENT.'. Delete it in Revolut and run this command again.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function isReachableUrl(string $url): bool
    {
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return false;
        }

        $host = strtolower(rtrim(trim((string) parse_url($url, PHP_URL_HOST), '[]'), '.'));

        return $host !== ''
            && $host !== 'localhost'
            && !str_ends_with($host, '.localhost')
            && !str_contains($host, '_')
            && filter_var($host, FILTER_VALIDATE_IP) === false;
    }
}
