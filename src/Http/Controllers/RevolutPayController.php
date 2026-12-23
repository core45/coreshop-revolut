<?php

declare(strict_types=1);

namespace Core45\Revolut\Http\Controllers;

use App\Models\Order;
use Core45\Payments\Enums\PaymentMethodId;
use Core45\Payments\Support\OrderReturnReference;
use Core45\Revolut\Actions\StartRevolutPayment;
use Core45\Revolut\Enums\RevolutOrderState;
use Core45\Revolut\Exceptions\PaymentAlreadyRecordedException;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\RevolutPaymentMethod;
use Core45\Revolut\Support\PayableOrder;
use Core45\Revolut\Support\PaymentPageLink;
use Core45\Revolut\Support\RevolutApi;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;

/**
 * The page with the Revolut Pay button, and the endpoint the button calls.
 *
 * The Revolut order is created on the click, not when the page opens. Both answer a request
 * without the signed reference of the order like one for an unknown order.
 */
final class RevolutPayController extends Controller
{
    public const string NOTICE_PROCESSING = 'processing';

    /** The shop holds a payment that does not pay the order by itself: a person has to act. */
    public const string NOTICE_RECORDED = 'recorded';

    public const string NOTICE_FAILED = 'failed';

    public const string NOTICE_CANCELLED = 'cancelled';

    /**
     * Languages the Revolut web SDK accepts. Any other one is sent as `auto`.
     */
    private const array SDK_LOCALES = [
        'en', 'en-US', 'nl', 'fr', 'de', 'cs', 'it', 'lt', 'pl', 'pt', 'es',
        'hu', 'sk', 'ja', 'sv', 'bg', 'ro', 'ru', 'el', 'hr', 'tr',
    ];

    public function show(Request $request, RevolutPaymentMethod $paymentMethod, string $order): Response|RedirectResponse
    {
        if (!PaymentPageLink::isValid($request, $order)) {
            return $this->toCheckoutFailed(null);
        }

        $paidOrder = PayableOrder::paid($order);

        if ($paidOrder instanceof Order) {
            return redirect()->to($this->checkoutSuccessUrl($paidOrder));
        }

        $notice = $request->query('notice');
        $hasButton = !in_array($notice, [self::NOTICE_PROCESSING, self::NOTICE_RECORDED], true);
        // Without the button nothing new is paid, so the method does not have to be active.
        $model = $hasButton ? PayableOrder::find($order) : PayableOrder::unpaid($order);

        if (!$model instanceof Order) {
            // Never sign a reference for an order of another payment method.
            return $this->toCheckoutFailed(Order::query()
                ->where('uuid', $order)
                ->where('payment_method_id', PaymentMethodId::Revolut->value)
                ->first());
        }

        try {
            $amount = $paymentMethod->chargeableAmount($model);
        } catch (RevolutApiException $exception) {
            report($exception);

            return $this->toCheckoutFailed($model);
        }

        $this->useLanguageOf($model);

        $currency = $paymentMethod->orderCurrency($model);
        $locale = str_replace('_', '-', app()->getLocale());
        $cancelUrl = route('revolut.return.failure', ['reason' => self::NOTICE_CANCELLED]);

        // no-store: the page holds a CSRF token.
        return response()->view('revolut::pay', [
            'order' => $model,
            'orderUrl' => $this->orderUrl($model),
            'formattedAmount' => $this->formatAmount($amount, $currency),
            'notice' => match ($notice) {
                self::NOTICE_PROCESSING => __('revolut::messages.pay.processing'),
                self::NOTICE_RECORDED => __('revolut::messages.pay.recorded'),
                self::NOTICE_FAILED => __('revolut::messages.return.failed'),
                self::NOTICE_CANCELLED => __('revolut::messages.return.cancelled'),
                default => null,
            },
            'hasButton' => $hasButton,
            'canCheckAgain' => $notice === self::NOTICE_PROCESSING,
            'sdkUrl' => RevolutApi::baseUrl(),
            'publicKey' => (string) config('revolut.public_key'),
            'locale' => in_array($locale, self::SDK_LOCALES, true) ? $locale : 'auto',
            'amount' => $amount,
            'currency' => $currency,
            'attemptUrl' => PaymentPageLink::to('revolut.attempt', $model),
            'successUrl' => OrderReturnReference::appendTo(route('revolut.return.success'), $model),
            'failureUrl' => OrderReturnReference::appendTo(route('revolut.return.failure'), $model),
            'cancelUrl' => OrderReturnReference::appendTo($cancelUrl, $model),
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * 200 {token} to pay with, 200 {redirect} when the order is paid or its payment is completed,
     * 409 while it is in progress or already recorded on the order, 404 when the order cannot be paid or the signed
     * reference is missing, 502 when Revolut cannot be asked.
     */
    public function attempt(Request $request, StartRevolutPayment $startPayment, string $order): JsonResponse
    {
        if (!PaymentPageLink::isValid($request, $order)) {
            return $this->notPayable(null);
        }

        $this->useLanguageOf(Order::query()->where('uuid', $order)->first());

        $model = PayableOrder::find($order);

        if (!$model instanceof Order) {
            return $this->notPayable($order);
        }

        try {
            $remote = $startPayment->handle($model);
        } catch (PaymentAlreadyRecordedException) {
            return response()->json(['message' => __('revolut::messages.pay.recorded')], 409);
        } catch (RevolutApiException|LockTimeoutException $exception) {
            // Paid or cancelled while this request was running.
            if (!PayableOrder::find($order) instanceof Order) {
                return $this->notPayable($order);
            }

            report($exception);

            return response()->json(['message' => __('revolut::messages.pay.unavailable')], 502);
        }

        return match ($remote->state) {
            RevolutOrderState::Completed => response()->json([
                'redirect' => OrderReturnReference::appendTo(route('revolut.return.success'), $model),
            ]),
            RevolutOrderState::Processing, RevolutOrderState::Authorised => response()->json([
                'message' => __('revolut::messages.pay.processing'),
            ], 409),
            default => response()->json(['token' => $remote->token]),
        };
    }

    /**
     * An order paid in another tab leads to its confirmation, like opening the page again does.
     */
    private function notPayable(?string $uuid): JsonResponse
    {
        $paidOrder = $uuid === null ? null : PayableOrder::paid($uuid);

        if ($paidOrder instanceof Order) {
            return response()->json(['redirect' => $this->checkoutSuccessUrl($paidOrder)]);
        }

        return response()->json(['message' => __('revolut::messages.pay.not_payable')], 404);
    }

    private function checkoutSuccessUrl(Order $order): string
    {
        return OrderReturnReference::localizedRoute(
            (string) config('payments-core.routes.checkout_success', 'front.checkout.payment.success'),
            $order,
        );
    }

    /**
     * With the signed reference when there is a Revolut order to name, so a customer without a session still
     * reaches the order.
     */
    private function toCheckoutFailed(?Order $order): RedirectResponse
    {
        $routeName = (string) config('payments-core.routes.checkout_failed', 'front.checkout.payment.failed');

        return $order instanceof Order
            ? redirect()->to(OrderReturnReference::localizedRoute($routeName, $order))
            : redirect()->route($routeName);
    }

    /**
     * These routes have no language in their URL, so the page uses the one the order was
     * placed in.
     */
    private function useLanguageOf(?Order $order): void
    {
        $locale = $order?->locale;

        if (is_string($locale) && array_key_exists($locale, LaravelLocalization::getSupportedLocales())) {
            LaravelLocalization::setLocale($locale);
        }
    }

    private function orderUrl(Order $order): string
    {
        $url = OrderReturnReference::appendTo(route('front.order.show', ['uuid' => $order->uuid]), $order);
        $localizedUrl = LaravelLocalization::getLocalizedURL(app()->getLocale(), $url);

        return is_string($localizedUrl) ? $localizedUrl : $url;
    }

    /**
     * European format, for example `1 234,05 PLN`, without going through a float.
     */
    private function formatAmount(int $amount, string $currency): string
    {
        return sprintf('%s,%02d %s', number_format(intdiv($amount, 100), 0, ',', ' '), $amount % 100, $currency);
    }
}
