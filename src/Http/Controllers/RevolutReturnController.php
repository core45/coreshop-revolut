<?php

declare(strict_types=1);

namespace Core45\Revolut\Http\Controllers;

use App\Models\Order;
use Core45\Payments\Support\OrderReturnReference;
use Core45\Revolut\Actions\ConfirmRevolutPayment;
use Core45\Revolut\Enums\ConfirmationResult;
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

        $notice = $order->paid ? null : $this->confirmOpenAttempts($order, $paymentMethod, $confirmPayment);

        if ($notice === null) {
            return redirect()->to(OrderReturnReference::localizedRoute(
                (string) config('payments-core.routes.checkout_success', 'front.checkout.payment.success'),
                $order,
            ));
        }

        return $this->toPayPage($order, $notice);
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
     * Newest first, until the order is paid. Whether it is paid is read from the refreshed
     * order, not from the ConfirmationResult: the webhook may have confirmed it meanwhile, and
     * a recorded payment does not mean that the order is still marked paid.
     *
     * Attempts of the other environment are left out: the current keys cannot see them.
     *
     * @return RevolutPayController::NOTICE_*|null what to tell the customer, null when the order is paid
     */
    private function confirmOpenAttempts(
        Order $order,
        RevolutPaymentMethod $paymentMethod,
        ConfirmRevolutPayment $confirmPayment,
    ): ?string {
        $needsStaff = false;
        $inProgress = false;

        foreach (array_reverse($paymentMethod->attemptsFor($order), true) as $revolutOrderId => $attempt) {
            if ($attempt['closed'] || !$paymentMethod->isOfThisEnvironment($attempt)) {
                continue;
            }

            $result = null;

            try {
                $result = $confirmPayment->handle($order, $revolutOrderId);
            } catch (\Throwable $exception) {
                // Also errors of payment listeners, which run after the payment was saved.
                report($exception);
            }

            $order->refresh();

            if ($order->paid) {
                return null;
            }

            $needsStaff = $needsStaff || $result === ConfirmationResult::Rejected;
            $inProgress = $inProgress
                || ($result !== ConfirmationResult::Declined && $this->isOpen($order, $revolutOrderId, $paymentMethod));
        }

        return match (true) {
            $needsStaff, $this->hasRecordedPayment($order, $paymentMethod) => RevolutPayController::NOTICE_RECORDED,
            $inProgress => RevolutPayController::NOTICE_PROCESSING,
            default => RevolutPayController::NOTICE_FAILED,
        };
    }

    /**
     * Whether an unpaid order still holds a recorded payment: staff set it back to unpaid.
     */
    private function hasRecordedPayment(Order $order, RevolutPaymentMethod $paymentMethod): bool
    {
        $recordedId = ConfirmRevolutPayment::recordedOrderId($order);

        return $recordedId !== null && $this->isOpen($order, $recordedId, $paymentMethod);
    }

    /**
     * ConfirmRevolutPayment closes an attempt that can never pay the order any more.
     */
    private function isOpen(Order $order, string $revolutOrderId, RevolutPaymentMethod $paymentMethod): bool
    {
        $attempt = $paymentMethod->attemptsFor($order)[$revolutOrderId] ?? null;

        return $attempt !== null && !$attempt['closed'] && $paymentMethod->isOfThisEnvironment($attempt);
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
