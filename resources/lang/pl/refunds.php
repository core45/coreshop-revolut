<?php

declare(strict_types=1);

/*
 * Shown to staff under the title "Bramka płatnicza odrzuciła zwrot.", so every text has to
 * say by itself whether money was sent and what to do next. `:number` is what to type in the
 * amount field, which takes minor units: 10000 for 100,00.
 */
return [

    'running' => 'Nic nie wysłano. Trwa właśnie inny zwrot dla tego zamówienia. Odczekaj minutę, odśwież stronę i spróbuj ponownie.',
    'not_refundable' => 'Nic nie wysłano. To zamówienie nie ma płatności Revolut Pay, którą można zwrócić przy użyciu obecnych kluczy Revolut.',
    'invalid_amount' => 'Nic nie wysłano. Kwota musi być większa od zera.',
    'full_only' => 'Nic nie wysłano. Klient zapłacił w walucie :currency, więc możliwy jest tylko zwrot całości. Wpisz :number w polu kwoty, czyli pełną wartość zamówienia.',
    'unavailable' => 'Teraz nic nie wysłano. Nie udało się zapytać Revolut o tę płatność. Spróbuj ponownie później. (:reason)',
    'nothing_left' => 'Nic nie wysłano. Cała płatność została już zwrócona albo zwrot jest w drodze.',
    'too_much' => 'Nic nie wysłano. Z tej płatności można zwrócić jeszcze tylko :remaining. Wpisz w polu kwoty najwyżej :number.',

    'declined' => 'Revolut odrzucił zwrot kwoty :amount. Klient nie otrzymał pieniędzy. Powód: :reason. Usuń przyczynę i zleć zwrot ponownie.',
    'no_reason' => 'nie podano powodu',
    'rejected' => 'Revolut nie przyjął zwrotu kwoty :amount. Klient nie otrzymał pieniędzy. (:reason)',

    'unknown' => 'Wynik zwrotu kwoty :amount jest nieznany. Pieniądze mogą być już w drodze. Kliknij ponownie „Zwrot płatności” i wpisz :number w polu kwoty: sklep nie wyśle pieniędzy dwa razy. Jeśli przycisk zniknął, zwrot dotarł do Revolut. Nie wykonuj tego zwrotu w panelu Revolut. (:reason)',
    'no_answer' => 'brak odpowiedzi z Revolut',
    'unclear_answer' => 'niejasna odpowiedź z Revolut',
    'internal_error' => 'błąd sklepu, szczegóły w logu',
    'unfinished' => 'Najpierw odśwież stronę. Teraz nic nie wysłano. Wynik wcześniejszego zwrotu kwoty :amount jest nadal nieznany i te pieniądze mogą być już w drodze. Po odświeżeniu kliknij „Zwrot płatności” i wpisz :number w polu kwoty: sklep nie wyśle pieniędzy dwa razy. Nie wykonuj tego zwrotu w panelu Revolut.',
    'not_checked' => 'Teraz nic nie wysłano. Wynik wcześniejszego zwrotu kwoty :amount jest nadal nieznany i nie udało się teraz sprawdzić go w Revolut. Spróbuj ponownie za kilka minut. Nie wykonuj tego zwrotu w panelu Revolut. Jeśli jutro nadal zobaczysz ten komunikat, skontaktuj się z osobą, która zajmuje się serwerem sklepu. (:reason)',
    'too_old' => 'Teraz nic nie wysłano. Wynik wcześniejszego zwrotu kwoty :amount jest nadal nieznany, a na bezpieczne powtórzenie jest już za późno. Sklep nadal pyta Revolut. Spróbuj ponownie po :until; jeśli wynik nadal będzie nieznany, przeczytasz tutaj, co zrobić. Do tego czasu nie wykonuj tego zwrotu w panelu Revolut.',
    'check_revolut' => 'Teraz nic nie wysłano. Sklep nie zdołał ustalić, co się stało ze zwrotem kwoty :amount z :date. Otwórz tę płatność w panelu Revolut i sprawdź, czy te pieniądze zostały zwrócone. Jeśli nie, wykonaj zwrot tam. Każdy inny zwrot dla tego zamówienia również wykonaj w panelu Revolut.',
    'already_sent' => 'Teraz nic nie wysłano. Wcześniejszy zwrot kwoty :amount, którego wynik był nieznany, dotarł do Revolut, więc nie powtarzaj go. Jeśli chcesz zwrócić kolejne :amount, możesz to zrobić tutaj po :until.',

];
