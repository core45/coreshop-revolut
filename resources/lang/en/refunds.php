<?php

declare(strict_types=1);

/*
 * Shown to staff under the title "The payment gateway rejected the refund.", so every text
 * has to say by itself whether money was sent and what to do next.
 */
return [

    'running' => 'Nothing was sent. Another refund for this order is running now. Wait a minute, reload the page and try again.',
    'not_refundable' => 'Nothing was sent. This order has no Revolut Pay payment that can be refunded with the current Revolut keys.',
    'invalid_amount' => 'Nothing was sent. The amount must be higher than zero.',
    'full_only' => 'Nothing was sent. The customer paid in :currency, so only a full refund is possible. Leave the whole order total in the amount field.',
    'unavailable' => 'Nothing was sent now. Revolut could not be asked about this payment. Try again later. (:reason)',
    'nothing_left' => 'Nothing was sent. The whole payment is already refunded, or the refund is on its way.',
    'too_much' => 'Nothing was sent. Only :remaining of this payment can still be refunded.',

    'declined' => 'Revolut declined the refund of :amount. The customer did not get the money. Reason: :reason. Remove the cause and refund again.',
    'no_reason' => 'no reason given',
    'rejected' => 'Revolut did not accept the refund of :amount. The customer did not get the money. (:reason)',

    'unknown' => 'The result of the refund of :amount is unknown. The money may already be on its way. Press Refund payment again with the same amount: the shop will not send the money twice. If the button is gone, Revolut has the refund. Do not make this refund in Revolut by hand. (:reason)',
    'internal_error' => 'shop error, see the log',
    'unfinished' => 'Nothing was sent now. The result of an earlier refund of :amount is still unknown, and that money may already be on its way. First press Refund payment again with the same amount as then. Do not make this refund in Revolut by hand.',
    'too_old' => 'Nothing was sent now. The result of an earlier refund of :amount is still unknown, and it is too late to repeat it safely. The shop keeps asking Revolut and will know the result 3 days after the first try. Try again then. Do not make this refund in Revolut by hand.',
    'already_sent' => 'Nothing was sent now. The earlier refund of :amount, whose result was unknown, has reached Revolut, so you do not need to repeat it. Only if you want to refund another :amount, press Refund payment once more.',

];
