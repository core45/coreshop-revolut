<?php

declare(strict_types=1);

namespace Core45\Revolut\Http\Controllers;

use App\Models\Order;
use Core45\Payments\Support\OrderReturnReference;
use Core45\Revolut\Actions\ConfirmRevolutPayment;
use Core45\Revolut\Exceptions\RevolutApiException;
use Core45\Revolut\RevolutPaymentMethod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Where the customer's browser lands after Revolut.
 *
 * Opening these URLs proves nothing. Only a valid signed reference is acted on, and only
 * ConfirmRevolutPayment decides whether the order is paid. The `_rp_oid` parameter Revolut
 * appends can be forged and is ignored.
 */
final class RevolutReturnController extends Controller
{
    public function success(
        Request $request,
        RevolutPaymentMethod $paymentMethod,
        ConfirmRevolutPayment $confirmPayment,
    ): RedirectResponse {
        $order = OrderReturnReference::resolve($request);

        // Not the success page: it tells the customer that the purchase is complete.
        if (!$order instanceof Order) {
            return $this->toCheckoutFailed();
        }

        if (!$order->paid) {
            $this->confirmOpenAttempts($order, $paymentMethod, $confirmPayment);
        }

        if ($order->paid) {
            return redirect()->to(OrderReturnReference::localizedRoute(
                (string) config('payments-core.routes.checkout_success', 'front.checkout.payment.success'),
                $order,
            ));
        }

        return $this->toPayPage($order, $this->hasRecordedPayment($order, $paymentMethod)
            ? RevolutPayController::NOTICE_RECORDED
            : RevolutPayController::NOTICE_PROCESSING);
    }

    /**
     * Also the cancel URL, with `?reason=cancelled`.
     */
    public function failure(Request $request): RedirectResponse
    {
        $order = OrderReturnReference::resolve($request);

        if (!$order instanceof Order) {
            return $this->toCheckoutFailed();
        }

        return $this->toPayPage($order, $request->query('reason') === RevolutPayController::NOTICE_CANCELLED
            ? RevolutPayController::NOTICE_CANCELLED
            : RevolutPayController::NOTICE_FAILED);
    }

    /**
     * Newest first, until the order is paid. The result is read from the refreshed order,
     * not from the ConfirmationResult: the webhook may have confirmed it meanwhile, and a
     * recorded payment does not mean that the order is still marked paid.
     */
    private function confirmOpenAttempts(
        Order $order,
        RevolutPaymentMethod $paymentMethod,
        ConfirmRevolutPayment $confirmPayment,
    ): void {
        foreach (array_reverse($paymentMethod->attemptsFor($order), true) as $revolutOrderId => $attempt) {
            if ($attempt['closed']) {
                continue;
            }

            try {
                $confirmPayment->handle($order, $revolutOrderId);
            } catch (RevolutApiException $exception) {
                report($exception);
            }

            $order->refresh();

            if ($order->paid) {
                return;
            }
        }
    }

    /**
     * Whether an unpaid order still holds a recorded payment: staff set it back to unpaid.
     * The recorded attempt is closed once it is fully refunded and a new one was started.
     */
    private function hasRecordedPayment(Order $order, RevolutPaymentMethod $paymentMethod): bool
    {
        $recorded = $paymentMethod->attemptsFor($order)[ConfirmRevolutPayment::recordedOrderId($order) ?? ''] ?? null;

        return $recorded !== null && !$recorded['closed'];
    }

    private function toPayPage(Order $order, string $notice): RedirectResponse
    {
        return redirect()->to(OrderReturnReference::appendTo(
            route('revolut.pay', ['order' => $order->uuid, 'notice' => $notice]),
            $order,
        ));
    }

    private function toCheckoutFailed(): RedirectResponse
    {
        return redirect()->route((string) config('payments-core.routes.checkout_failed', 'front.checkout.payment.failed'));
    }
}
