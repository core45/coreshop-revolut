@extends('layouts.front')

@section('content')
    <section class="max-w-screen-md mx-auto w-full px-4 pt-28 pb-12">
        <h1 class="text-2xl font-medium">{{ __('revolut::messages.pay.heading') }}</h1>

        @if ($notice)
            <div role="status" class="mt-4 p-3 rounded border border-blue-200 bg-blue-50 text-blue-800">
                {{ $notice }}
            </div>
        @endif

        <dl class="mt-6 space-y-2">
            <div class="flex flex-wrap justify-between gap-3">
                <dt class="opacity-80">{{ __('revolut::messages.pay.order') }}</dt>
                <dd class="font-medium break-all">{{ $order->uuid }}</dd>
            </div>
            <div class="flex flex-wrap justify-between gap-3">
                <dt class="opacity-80">{{ __('revolut::messages.pay.amount') }}</dt>
                <dd class="font-medium">{{ $formattedAmount }}</dd>
            </div>
        </dl>

        @if ($canCheckAgain)
            <p class="mt-6">
                <a href="{{ $successUrl }}" class="inline-block px-5 py-2 rounded bg-buynow font-medium">
                    {{ __('revolut::messages.pay.check_again') }}
                </a>
            </p>
        @elseif ($hasButton)
            <div id="revolut-pay-error" role="alert" hidden class="mt-4 p-3 rounded border border-red-300 bg-red-50 text-red-800"></div>
            <noscript>
                <p class="mt-4 p-3 rounded border border-red-300 bg-red-50 text-red-800">{{ __('revolut::messages.pay.no_script') }}</p>
            </noscript>
            <div id="revolut-pay" class="mt-6"></div>
        @endif

        <p class="mt-6">
            <a href="{{ $orderUrl }}" class="underline">{{ __('revolut::messages.pay.back_to_order') }}</a>
        </p>
    </section>
@endsection

@if ($hasButton)
    @push('scripts')
        <script src="{{ $sdkUrl }}/embed.js"></script>
        <script>
            // A page restored by the back button may hold an old token and an outdated order.
            window.addEventListener('pageshow', (event) => {
                if (event.persisted) { window.location.reload(); }
            });

            (async () => {
                const unavailable = @js(__('revolut::messages.pay.unavailable'));
                const box = document.getElementById('revolut-pay-error');
                const fail = (message) => { box.textContent = message; box.hidden = false; };
                let hasPaymentStarted = false;

                const createOrder = async () => {
                    box.hidden = true;
                    hasPaymentStarted = false;

                    let response;
                    try {
                        response = await fetch(@js($attemptUrl), {
                            method: 'POST',
                            headers: { 'X-CSRF-TOKEN': @js(csrf_token()), Accept: 'application/json' },
                        });
                    } catch (error) {
                        fail(unavailable);
                        throw error;
                    }

                    const body = await response.json().catch(() => ({}));

                    if (response.ok && body.redirect) {
                        window.location.assign(body.redirect);
                        return new Promise(() => {});
                    }

                    if (response.ok && body.token) {
                        hasPaymentStarted = true;
                        return { publicId: body.token };
                    }

                    // Any other status is answered by the framework, in English.
                    const translated = [404, 409, 502].includes(response.status) ? body.message : null;
                    fail(response.status === 419 ? @js(__('revolut::messages.pay.expired')) : (translated || unavailable));
                    throw new Error('Revolut Pay attempt failed with status ' + response.status);
                };

                if (!window.RevolutCheckout) { return fail(unavailable); }

                try {
                    const { revolutPay } = await window.RevolutCheckout.payments({
                        publicToken: @js($publicKey),
                        locale: @js($locale),
                    });

                    // A rejected mount() does not throw, it only sends this event. A message from createOrder is
                    // more specific, so it stays.
                    revolutPay.on('payment', (event) => {
                        if (event.type !== 'error' || !box.hidden) { return; }

                        fail(hasPaymentStarted ? @js(__('revolut::messages.return.failed')) : unavailable);
                    });

                    revolutPay.mount(document.getElementById('revolut-pay'), {
                        currency: @js($currency),
                        totalAmount: @js($amount),
                        createOrder,
                        redirectUrls: {
                            success: @js($successUrl),
                            failure: @js($failureUrl),
                            cancel: @js($cancelUrl),
                        },
                    });
                } catch (error) {
                    fail(unavailable);
                }
            })();
        </script>
    @endpush
@endif
