<?php

declare(strict_types=1);

namespace Core45\Revolut\Support;

use App\Models\Country;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Collection;

/**
 * Builds the body of `POST /api/orders` for a shop order.
 *
 * `redirect_url` is deliberately absent: it would override the separate success,
 * failure and cancel URLs the payment page sets.
 */
final class RevolutOrderPayload
{
    private const int MAX_LINES = 250;

    private const int MAX_NAME_LENGTH = 250;

    private const int MAX_ADDRESS_LENGTH = 100;

    /**
     * @param  int  $amount  the amount to charge, in minor units of $currency
     * @return array<string, mixed>
     */
    public static function for(Order $order, int $amount, string $currency): array
    {
        $items = $order->allItems()->orderBy('id')->get();
        $email = trim((string) $order->contact_email);

        $payload = [
            'amount' => $amount,
            'currency' => $currency,
            'capture_mode' => 'automatic',
            'expire_pending_after' => (string) config('revolut.pending_expiry'),
            'merchant_order_data' => ['reference' => (string) $order->uuid],
        ];

        if ($email !== '') {
            $payload['customer'] = ['email' => $email];
        }

        $lines = self::lineItems($items, $amount);

        if ($lines !== []) {
            $payload['line_items'] = $lines;
        }

        $shipping = self::shipping($order, $items, $email);

        if ($shipping !== null) {
            $payload['shipping'] = $shipping;
        }

        return $payload;
    }

    /**
     * Revolut requires the lines to add up to the order amount exactly. Order items are
     * stored in the base currency and before order-level discounts, so every line is
     * scaled to its share of $amount. All shares are rounded down and the last line takes
     * the difference, which keeps every line at zero or more.
     *
     * @param  Collection<int, OrderItem>  $items
     * @return list<array<string, mixed>>
     */
    private static function lineItems(Collection $items, int $amount): array
    {
        $priced = $items
            ->filter(fn (OrderItem $item): bool => self::lineValue($item) > 0)
            ->values();

        if ($priced->isEmpty() || $priced->count() > self::MAX_LINES) {
            return [];
        }

        $sum = (int) $priced->sum(fn (OrderItem $item): int => self::lineValue($item));
        $remaining = $amount;
        $lines = [];

        foreach ($priced as $index => $item) {
            $total = $index === $priced->count() - 1
                ? $remaining
                : intdiv(self::lineValue($item) * $amount, $sum);
            $remaining -= $total;

            $lines[] = self::line($item, $total);
        }

        return $lines;
    }

    private static function lineValue(OrderItem $item): int
    {
        return $item->gross_price * (int) $item->quantity;
    }

    /**
     * When the scaled total does not divide evenly by the quantity, the line is sent as
     * one unit named "2 x ...", because a unit price must be a whole number of minor units.
     *
     * @return array<string, mixed>
     */
    private static function line(OrderItem $item, int $total): array
    {
        $quantity = (int) $item->quantity;
        $name = trim((string) $item->item_name) ?: (trim((string) $item->sku) ?: 'Item');

        if ($total % $quantity !== 0) {
            $name = $quantity.' x '.$name;
            $quantity = 1;
        }

        return [
            'name' => mb_substr($name, 0, self::MAX_NAME_LENGTH),
            'type' => $item->requiresPhysicalFulfilment() ? 'physical' : 'service',
            'quantity' => ['value' => $quantity],
            'unit_price_amount' => intdiv($total, $quantity),
            'total_amount' => $total,
        ];
    }

    /**
     * The delivery address, only for orders with something to ship and only when complete.
     *
     * @param  Collection<int, OrderItem>  $items
     * @return array<string, mixed>|null
     */
    private static function shipping(Order $order, Collection $items, string $email): ?array
    {
        if (!$items->contains(fn (OrderItem $item): bool => $item->requiresPhysicalFulfilment())) {
            return null;
        }

        // The shipping_* columns are set together, and only for an alternative delivery address.
        $alternative = filled($order->shipping_street);
        $countryId = $order->getAttribute('shipping_country_id') ?: $order->getAttribute('country_id');

        $address = [
            'street_line_1' => self::addressField($alternative ? $order->shipping_street : $order->getAttribute('street')),
            'city' => self::addressField($alternative ? $order->shipping_city : $order->getAttribute('city')),
            'postcode' => self::addressField($alternative ? $order->shipping_postal_code : $order->getAttribute('postal_code')),
            'country_code' => strtoupper(trim((string) Country::query()->whereKey($countryId)->value('short_code'))),
        ];

        if (in_array('', $address, true) || preg_match('/^[A-Z]{2}$/', $address['country_code']) !== 1) {
            return null;
        }

        return $email === ''
            ? ['address' => $address]
            : ['address' => $address, 'contact' => ['email' => $email]];
    }

    private static function addressField(mixed $value): string
    {
        return mb_substr(trim((string) $value), 0, self::MAX_ADDRESS_LENGTH);
    }
}
