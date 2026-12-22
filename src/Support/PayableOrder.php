<?php

declare(strict_types=1);

namespace Core45\Revolut\Support;

use App\Enums\OrderStatus;
use App\Models\Order;
use Core45\Payments\Enums\PaymentMethodId;
use Core45\Revolut\RevolutPaymentMethod;
use Illuminate\Database\Eloquent\Builder;

/**
 * Looks up Revolut orders by uuid. A CANCELLED or REFUNDED order is never found: it is not
 * going to be fulfilled, paid or not.
 */
final class PayableOrder
{
    /**
     * An order that may take a new payment now.
     */
    public static function find(string $uuid): ?Order
    {
        $paymentMethod = app(RevolutPaymentMethod::class);

        if (!$paymentMethod->isActive()) {
            return null;
        }

        $order = self::unpaid($uuid);

        if (!$order instanceof Order) {
            return null;
        }

        $currencies = $paymentMethod->getSupportedCurrencies();

        // An empty list means every currency, as in AbstractPaymentMethod::supportsCurrency().
        return $currencies === [] || in_array($paymentMethod->orderCurrency($order), $currencies, true)
            ? $order
            : null;
    }

    /**
     * An unpaid order, also while the method is switched off: a payment that was started
     * before may still arrive.
     *
     * An order whose loyalty points were already given back is refused. The customer may
     * have spent them since, so paying now would drive the balance negative.
     */
    public static function unpaid(string $uuid): ?Order
    {
        return self::query($uuid)
            ->where('paid', false)
            ->where(fn (Builder $query): Builder => $query
                ->where('loyalty_points_spent', '<=', 0)
                ->orWhereNull('loyalty_points_returned_at'))
            ->first();
    }

    public static function paid(string $uuid): ?Order
    {
        return self::query($uuid)->where('paid', true)->first();
    }

    /**
     * status_id is nullable and SQL `NOT IN` drops NULL rows, hence the explicit whereNull().
     *
     * @return Builder<Order>
     */
    private static function query(string $uuid): Builder
    {
        return Order::query()
            ->where('uuid', $uuid)
            ->where('payment_method_id', PaymentMethodId::Revolut->value)
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('status_id')
                ->orWhereNotIn('status_id', [OrderStatus::CANCELLED->value, OrderStatus::REFUNDED->value]));
    }
}
