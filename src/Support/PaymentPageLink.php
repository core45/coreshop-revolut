<?php

declare(strict_types=1);

namespace Core45\Revolut\Support;

use App\Models\Order;
use Core45\Payments\Support\OrderReturnReference;
use Illuminate\Http\Request;

/**
 * The customer's link to the payment page of one order: the page opens only with the signed
 * reference of the order in its path.
 */
final class PaymentPageLink
{
    /**
     * `order` is also the name of the route parameter, so route() alone would leave it out of the
     * query string, where OrderReturnReference::resolve() reads it.
     *
     * @param  array<string, string>  $parameters
     */
    public static function to(string $routeName, Order $order, array $parameters = []): string
    {
        return OrderReturnReference::appendTo(route($routeName, ['order' => $order->uuid, ...$parameters]), $order);
    }

    /**
     * @param  string  $uuid  the order in the path
     */
    public static function isValid(Request $request, string $uuid): bool
    {
        return OrderReturnReference::resolve($request)?->uuid === $uuid;
    }
}
