<?php

declare(strict_types=1);

namespace Core45\Revolut;

use App\Models\Order;
use Core45\Payments\AbstractPaymentMethod;
use Core45\Payments\Contracts\ProcessablePaymentMethodInterface;
use Core45\Payments\Contracts\RefundablePaymentMethodInterface;
use Core45\Payments\Enums\PaymentMethodId;
use Core45\Revolut\Actions\RefundRevolutPayment;
use Core45\Revolut\DTO\RevolutOrder;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\Support\PaymentPageLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Revolut Pay, payment method ID 14.
 */
final class RevolutPaymentMethod extends AbstractPaymentMethod implements ProcessablePaymentMethodInterface, RefundablePaymentMethodInterface
{
    /** The value of `orders.payment_gateway_name`. */
    public const string GATEWAY = 'revolut';

    /** The key of the payment attempts in `orders.data`. */
    public const string ATTEMPTS_KEY = 'revolut_attempts';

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
        return parent::isActive() && $this->isUsable();
    }

    public function showOnFrontend(): bool
    {
        return parent::showOnFrontend() && $this->isUsable();
    }

    private function isUsable(): bool
    {
        return RevolutServiceProvider::isConfigured() && !RevolutServiceProvider::isSandboxOnProduction();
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
     * Sends the customer to the payment page of this package. The Revolut order is created
     * there, when the customer clicks the button.
     */
    public function processPayment(Order $order): RedirectResponse
    {
        $this->storeOrderSessionId($order);

        return new RedirectResponse(PaymentPageLink::to('revolut.pay', $order));
    }

    /**
     * @throws RevolutApiException with a text for staff, unless Revolut accepted the refund
     */
    public function refund(Order $order, int $amount): bool
    {
        app(RefundRevolutPayment::class)->handle($order, $amount);

        return true;
    }

    public function canRefund(Order $order): bool
    {
        return app(RefundRevolutPayment::class)->isPossible($order);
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

    /**
     * Payment attempts this shop started, keyed by Revolut order id, oldest first. Entries
     * that cannot be used are left out.
     *
     * Sorted by `created_at`, because MySQL does not keep the key order of a JSON column.
     *
     * @return array<string, array{token: string, amount: int, currency: string, created_at: string, closed: bool, sandbox: bool}>
     */
    public function attemptsFor(Order $order): array
    {
        $attempts = [];

        foreach ($this->storedAttempts($order) as $revolutOrderId => $attempt) {
            $token = $attempt['token'] ?? null;
            $amount = $attempt['amount'] ?? null;
            $currency = $attempt['currency'] ?? null;
            $createdAt = $attempt['created_at'] ?? null;

            if (!is_string($token) || $token === '' || !is_int($amount) || !is_string($currency)) {
                continue;
            }

            $attempts[$revolutOrderId] = [
                'token' => $token,
                'amount' => $amount,
                'currency' => strtoupper($currency),
                'created_at' => is_string($createdAt) ? $createdAt : '',
                'closed' => ($attempt['closed'] ?? false) === true,
                'sandbox' => is_bool($attempt['sandbox'] ?? null) ? $attempt['sandbox'] : (bool) config('revolut.sandbox'),
            ];
        }

        uasort($attempts, static fn (array $a, array $b): int => strcmp($a['created_at'], $b['created_at']));

        return $attempts;
    }

    /**
     * Whether an attempt from attemptsFor() was made with the keys in use now. The current keys
     * cannot see any other attempt, and a sandbox attempt never counts on a live shop.
     *
     * @param  array{sandbox: bool, ...}  $attempt
     */
    public function isOfThisEnvironment(array $attempt): bool
    {
        return $attempt['sandbox'] === (bool) config('revolut.sandbox')
            && !RevolutServiceProvider::isSandboxOnProduction();
    }

    /**
     * Saves $remote as an open attempt and as the order's current gateway order. This also
     * touches the order's `updated_at`, by which `revolut:reconcile` finds it.
     *
     * @param  int  $amount  the amount asked for, in minor units of $currency
     *
     * @throws RevolutApiException when Revolut sent no token to pay the attempt with
     */
    public function recordAttempt(Order $order, RevolutOrder $remote, int $amount, string $currency): void
    {
        if ($remote->token === null) {
            throw new RevolutApiException('Revolut returned an order without a token.');
        }

        $attempt = [
            'token' => $remote->token,
            'amount' => $amount,
            'currency' => strtoupper($currency),
            'created_at' => (string) now()->toJSON(),
            'closed' => false,
            'sandbox' => (bool) config('revolut.sandbox'),
        ];

        $this->updateAttempts($order, static function (Order $locked, array $attempts) use ($remote, $attempt): array {
            // A webhook may have confirmed an earlier attempt meanwhile; keep the id that paid.
            if (!$locked->paid) {
                $locked->payment_gateway_name = self::GATEWAY;
                $locked->payment_gateway_order_id = $remote->id;
            }

            $attempts[$remote->id] = $attempt;

            return $attempts;
        });
    }

    /**
     * Marks an attempt as cancelled or failed at Revolut, so it is not asked about again.
     * An unknown id changes nothing.
     */
    public function closeAttempt(Order $order, string $revolutOrderId): void
    {
        $this->updateAttempts($order, static function (Order $locked, array $attempts) use ($revolutOrderId): array {
            if (isset($attempts[$revolutOrderId])) {
                $attempts[$revolutOrderId]['closed'] = true;
            }

            return $attempts;
        });
    }

    /**
     * Changes the stored attempts on a locked, freshly read row, then refreshes $order. The
     * passed model may be older than the row, and other code keeps its own keys in `data`.
     *
     * @param  \Closure(Order, array<string, array<string, mixed>>): array<string, array<string, mixed>>  $change
     */
    private function updateAttempts(Order $order, \Closure $change): void
    {
        DB::transaction(function () use ($order, $change): void {
            $locked = Order::query()->withTrashed()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $before = $this->storedAttempts($locked);
            $after = $change($locked, $before);

            if ($after !== $before) {
                $locked->data = [...(array) $locked->data, self::ATTEMPTS_KEY => $after];
            }

            // Model events of a deleted order could give its products back. KeepRevolutOrderData is not needed: the row is fresh.
            $locked->trashed() ? $locked->saveQuietly() : $locked->save();
        });

        $order->refresh();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function storedAttempts(Order $order): array
    {
        $attempts = ((array) $order->data)[self::ATTEMPTS_KEY] ?? null;

        return is_array($attempts) ? array_filter($attempts, is_array(...)) : [];
    }
}
