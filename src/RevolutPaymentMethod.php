<?php

declare(strict_types=1);

namespace Core45\Revolut;

use App\Models\Order;
use Core45\Payments\AbstractPaymentMethod;
use Core45\Payments\Enums\PaymentMethodId;
use Core45\Revolut\Exceptions\RevolutApiException;

/**
 * Revolut Pay, payment method ID 14.
 */
final class RevolutPaymentMethod extends AbstractPaymentMethod
{
    public function getId(): int
    {
        return PaymentMethodId::Revolut->value;
    }

    public function getName(): string
    {
        return __('revolut::messages.name');
    }

    public function getRemarks(): string
    {
        return __('revolut::messages.remarks');
    }

    public function isOnline(): bool
    {
        return true;
    }

    public function requiresExternalRedirect(): bool
    {
        return true;
    }

    /**
     * Gated here and not only in the package defaults, because host config overrides those.
     */
    public function isActive(): bool
    {
        return parent::isActive() && RevolutServiceProvider::isConfigured();
    }

    public function showOnFrontend(): bool
    {
        return parent::showOnFrontend() && RevolutServiceProvider::isConfigured();
    }

    /**
     * @return array<string>
     */
    public function getSupportedCurrencies(): array
    {
        /** @var array<string> $currencies */
        $currencies = config('revolut.supported_currencies', ['PLN']);

        return $currencies;
    }

    /**
     * The amount to charge, in the smallest unit of the order's own currency.
     *
     * `orders.total` is in the shop's BASE currency; a foreign-currency order keeps the
     * charged amount in `total_in_currency`. There is no fallback from the second to the
     * first: that would charge the base-currency number in another currency.
     *
     * @throws RevolutApiException when there is no amount of at least 1 to charge
     */
    public function chargeableAmount(Order $order): int
    {
        $base = strtoupper((string) config('money.defaultCurrency', 'PLN'));

        $amount = $this->orderCurrency($order) === $base
            ? (int) $order->total
            : (int) $order->total_in_currency;

        if ($amount < 1) {
            throw new RevolutApiException('Order has no positive amount to charge in its own currency.');
        }

        return $amount;
    }

    public function orderCurrency(Order $order): string
    {
        return strtoupper((string) ($order->currency_code ?: config('money.defaultCurrency', 'PLN')));
    }
}
