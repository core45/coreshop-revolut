<?php

declare(strict_types=1);

namespace Core45\Revolut\Listeners;

use App\Models\Order;

/**
 * Keeps the payment attempts and the recorded payment when an order is saved with older
 * `data`. The order form shows that column as text and writes it back as it was when the
 * page opened.
 *
 * It compares with the stored row, because the model being saved can be just as old.
 * Attempts can only be added or closed. The payment changes only when another recorded
 * attempt pays the order. Everything else in the column is left as it was given.
 *
 * The row lock lasts until the save only inside a transaction, as in MarkOrderAsPaid and
 * RevolutPaymentMethod. A plain save() has none, so there it is an ordinary read, and a change
 * made between that read and the update is still lost.
 */
final class KeepRevolutOrderData
{
    private const string ATTEMPTS = 'revolut_attempts';

    private const string PAYMENT = 'revolut_payment';

    public function handle(Order $order): void
    {
        if (!$order->isDirty('data')) {
            return;
        }

        $row = Order::query()->withTrashed()->toBase()->where('id', $order->getKey())->lockForUpdate()->first(['data', 'paid']);
        $stored = is_string($row?->data) ? json_decode($row->data, true) : null;

        if (!is_array($stored) || array_intersect_key($stored, [self::ATTEMPTS => true, self::PAYMENT => true]) === []) {
            return;
        }

        $given = (array) $order->data;
        $kept = $given;

        if (is_array($stored[self::ATTEMPTS] ?? null)) {
            $kept[self::ATTEMPTS] = $this->mergeAttempts($stored[self::ATTEMPTS], $given[self::ATTEMPTS] ?? null);
        }

        if (is_array($stored[self::PAYMENT] ?? null) && !$this->isNewPayment($order, (bool) $row->paid, $stored, $kept)) {
            $kept[self::PAYMENT] = $stored[self::PAYMENT];
        }

        if ($kept !== $given) {
            $order->data = $kept;
        }
    }

    /**
     * A stored attempt stays as it is; of the given one only `closed` counts.
     *
     * @param  array<mixed>  $stored
     * @return array<mixed>
     */
    private function mergeAttempts(array $stored, mixed $given): array
    {
        $given = is_array($given) ? $given : [];
        $merged = array_replace($given, $stored);

        foreach ($stored as $revolutOrderId => $attempt) {
            if (is_array($attempt) && ($given[$revolutOrderId]['closed'] ?? false) === true) {
                $merged[$revolutOrderId]['closed'] = true;
            }
        }

        return $merged;
    }

    /**
     * Whether this save marks the unpaid order paid with another attempt, as MarkOrderAsPaid
     * does after a refunded order was set back to unpaid.
     *
     * @param  array<mixed>  $stored
     * @param  array<mixed>  $kept
     */
    private function isNewPayment(Order $order, bool $wasPaid, array $stored, array $kept): bool
    {
        $payment = $kept[self::PAYMENT] ?? null;
        $revolutOrderId = is_array($payment) ? ($payment['order_id'] ?? null) : null;

        return !$wasPaid
            && $order->paid
            && is_string($revolutOrderId)
            && $revolutOrderId !== ($stored[self::PAYMENT]['order_id'] ?? null)
            && $revolutOrderId === $order->payment_gateway_order_id
            && isset($kept[self::ATTEMPTS][$revolutOrderId]);
    }
}
