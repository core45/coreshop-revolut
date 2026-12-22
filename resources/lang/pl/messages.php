<?php

declare(strict_types=1);

return [

    'name' => 'Revolut Pay',
    'remarks' => 'Zapłać z konta Revolut lub kartą za pomocą Revolut Pay',

    'pay' => [
        'heading' => 'Zapłać z Revolut Pay',
        'order' => 'Numer zamówienia',
        'amount' => 'Do zapłaty',
        'processing' => 'Potwierdzamy Twoją płatność. Prosimy, nie płać ponownie. Może to potrwać kilka minut.',
        'recorded' => 'Mamy już płatność za to zamówienie. Skontaktuj się z nami.',
        'check_again' => 'Sprawdź ponownie',
        'unavailable' => 'Płatność Revolut Pay jest chwilowo niedostępna. Spróbuj ponownie za kilka minut.',
        'not_payable' => 'Tego zamówienia nie można już tutaj opłacić. Jego status sprawdzisz na stronie zamówienia.',
        'expired' => 'Ta strona wygasła. Odśwież ją i spróbuj ponownie.',
        'no_script' => 'Revolut Pay wymaga JavaScriptu. Włącz go w przeglądarce i odśwież stronę.',
        'back_to_order' => 'Przejdź do strony zamówienia',
    ],

    'return' => [
        'failed' => 'Płatność nie została zrealizowana. Możesz spróbować ponownie.',
        'cancelled' => 'Płatność została anulowana. Możesz spróbować ponownie.',
    ],

];
