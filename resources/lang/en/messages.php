<?php

declare(strict_types=1);

return [

    'name' => 'Revolut Pay',
    'remarks' => 'Pay with your Revolut account or card through Revolut Pay',

    'pay' => [
        'heading' => 'Pay with Revolut Pay',
        'order' => 'Order number',
        'amount' => 'Amount to pay',
        'processing' => 'We are confirming your payment. Please do not pay again. This may take a few minutes.',
        'recorded' => 'We already have a payment for this order. Please contact us.',
        'check_again' => 'Check again',
        'unavailable' => 'Revolut Pay is not available right now. Please try again in a few minutes.',
        'not_payable' => 'This order can no longer be paid here. Open the order page to see its status.',
        'expired' => 'This page has expired. Reload it and try again.',
        'no_script' => 'Revolut Pay needs JavaScript. Turn it on in your browser and reload the page.',
        'back_to_order' => 'Go to the order page',
    ],

    'return' => [
        'failed' => 'The payment was not completed. You can try again.',
        'cancelled' => 'You cancelled the payment. You can try again.',
    ],

];
