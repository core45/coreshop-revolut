<?php

declare(strict_types=1);

/*
 * Shown to staff under the title "The payment gateway rejected the refund.", so every text
 * has to say by itself whether money was sent and what to do next. `:number` is what to type
 * in the amount field, which takes minor units: 10000 for 100,00.
 */
return [

    'running' => 'Nothing was sent. Another refund for this order is running now. Wait a minute, reload the page and try again.',
    'not_refundable' => 'Nothing was sent. This order has no Revolut Pay payment that can be refunded with the current Revolut keys.',
    'invalid_amount' => 'Nothing was sent. The amount must be higher than zero.',
    'full_only' => 'Nothing was sent. The customer paid in :currency, so only a full refund is possible. Enter :number in the amount field, which is the whole order total.',
    'unavailable' => 'Nothing was sent now. Revolut could not be asked about this payment. Try again later. (:reason)',
    'nothing_left' => 'Nothing was sent. The whole payment is already refunded, or the refund is on its way.',
    'too_much' => 'Nothing was sent. Only :remaining of this payment can still be refunded. Enter :number or less in the amount field.',

    'declined' => 'Revolut declined the refund of :amount. The customer did not get the money. Reason: :reason. Remove the cause and refund again.',
    'no_reason' => 'no reason given',
    'rejected' => 'Revolut did not accept the refund of :amount. The customer did not get the money. (:reason)',

    'unknown' => 'The result of the refund of :amount is unknown. The money may already be on its way. Press Refund payment again and enter :number in the amount field: the shop will not send the money twice. If the button is gone, Revolut has the refund. Do not make this refund in the Revolut panel. (:reason)',
    'no_answer' => 'no answer from Revolut',
    'unclear_answer' => 'unclear answer from Revolut',
    'internal_error' => 'shop error, see the log',
    'unfinished' => 'Reload the page first. Nothing was sent now. The result of an earlier refund of :amount is still unknown, and that money may already be on its way. After reloading, press Refund payment and enter :number in the amount field: the shop will not send the money twice. Do not make this refund in the Revolut panel.',
    'not_checked' => 'Nothing was sent now. The result of an earlier refund of :amount is still unknown, and Revolut could not be asked about it right now. Try again in a few minutes. Do not make this refund in the Revolut panel. If this message is still here tomorrow, contact the person who runs the shop\'s server. (:reason)',
    'too_old' => 'Nothing was sent now. The result of an earlier refund of :amount is still unknown, and it is too late to repeat it safely. The shop keeps asking Revolut. Try again after :until; if the result is still unknown then, you will read here what to do. Until then do not make this refund in the Revolut panel.',
    'check_revolut' => 'Nothing was sent now. The shop could not find out what happened to the refund of :amount made on :date. Open this payment in the Revolut panel and check whether that money was returned. If it was not, make the refund there. Make any other refund for this order there too.',
    'already_sent' => 'Nothing was sent now. The earlier refund of :amount, whose result was unknown, has reached Revolut, so do not repeat it. If you want to refund another :amount, you can do it here after :until.',

];
