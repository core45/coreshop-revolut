<?php

declare(strict_types=1);

/*
 * Shown to staff under the title "Bramka płatnicza odrzuciła zwrot.", so every text has to
 * say by itself whether money was sent and what to do next.
 */
return [

    'running' => 'Nic nie wysłano. Trwa właśnie inny zwrot dla tego zamówienia. Odczekaj minutę, odśwież stronę i spróbuj ponownie.',
    'not_refundable' => 'Nic nie wysłano. To zamówienie nie ma płatności Revolut Pay, którą można zwrócić przy użyciu obecnych kluczy Revolut.',
    'invalid_amount' => 'Nic nie wysłano. Kwota musi być większa od zera.',
    'full_only' => 'Nic nie wysłano. Klient zapłacił w walucie :currency, więc możliwy jest tylko zwrot całości. Pozostaw w polu kwoty pełną wartość zamówienia.',
    'unavailable' => 'Teraz nic nie wysłano. Nie udało się zapytać Revolut o tę płatność. Spróbuj ponownie później. (:reason)',
    'nothing_left' => 'Nic nie wysłano. Cała płatność została już zwrócona albo zwrot jest w drodze.',
    'too_much' => 'Nic nie wysłano. Z tej płatności można zwrócić jeszcze tylko :remaining.',

    'declined' => 'Revolut odrzucił zwrot :amount. Klient nie otrzymał pieniędzy. Powód: :reason. Usuń przyczynę i zleć zwrot ponownie.',
    'no_reason' => 'nie podano powodu',
    'rejected' => 'Revolut nie przyjął zwrotu :amount. Klient nie otrzymał pieniędzy. (:reason)',

    'unknown' => 'Wynik zwrotu :amount jest nieznany. Pieniądze mogą być już w drodze. Kliknij ponownie „Zwrot płatności” i podaj tę samą kwotę: sklep nie wyśle pieniędzy dwa razy. Jeśli przycisk zniknął, zwrot dotarł do Revolut. Nie wykonuj tego zwrotu ręcznie w Revolut. (:reason)',
    'internal_error' => 'błąd sklepu, szczegóły w logu',
    'unfinished' => 'Teraz nic nie wysłano. Wynik wcześniejszego zwrotu :amount jest nadal nieznany i te pieniądze mogą być już w drodze. Najpierw kliknij ponownie „Zwrot płatności” i podaj tę samą kwotę co wtedy. Nie wykonuj tego zwrotu ręcznie w Revolut.',
    'too_old' => 'Teraz nic nie wysłano. Wynik wcześniejszego zwrotu :amount jest nadal nieznany, a na bezpieczne powtórzenie jest już za późno. Sklep nadal pyta Revolut i pozna wynik 3 dni po pierwszej próbie. Spróbuj ponownie po tym czasie. Nie wykonuj tego zwrotu ręcznie w Revolut.',
    'already_sent' => 'Teraz nic nie wysłano. Wcześniejszy zwrot :amount, którego wynik był nieznany, dotarł do Revolut, więc nie trzeba go powtarzać. Tylko jeśli chcesz zwrócić kolejne :amount, kliknij „Zwrot płatności” jeszcze raz.',

];
