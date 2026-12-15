<?php

namespace App\Domain\Rooms\Outbound\Origins;

use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Původ odchozí zprávy (CONTEXT: Původ zprávy; ADR 0041) jako modul v podsložce `Origins`
 * registrovaný pod {@see RoomsServiceProvider::ORIGINS}. Jméno je hodnota {@see InitiatedBy}
 * v `room_messages.initiated_by`. Odchozí zprávy se podle původu nevětví, jen se ho ptají,
 * které pevné hranice zpráva nese.
 */
interface MessageOrigin extends Named
{
    /** Drží zprávu tiché hodiny firmy a pevná zeď 22:00–06:00? */
    public function heldByQuietHours(): bool;

    /** Počítá se zpráva do stropu zahajovaných zpráv témuž zákazníkovi za den? */
    public function countsTowardLimit(): bool;

    /** Přeověří se zpráva těsně před odesláním (může mezitím přestat platit)? */
    public function rechecked(): bool;

    /**
     * Zastaví zprávu zákaz kontaktu (#1038)? Zákazník, který řekl „nepište mi“, od Báry nedostane nic, co mu
     * píše sama, ani šablonu; odpověď na to, co sám napsal, a zprávu řemeslníka ano.
     */
    public function stoppedByContactRefusal(): bool;

    /**
     * Zastaví zprávu dohoda „nikdy nezahajuj“ (#260)? Dohoda mluví o zprávách, které Bára zahajuje sama; odpověď na to,
     * co zákazník napsal, předání a zprávu řemeslníka nedrží.
     */
    public function stoppedByAgreement(): bool;

    /**
     * Začíná zpráva nové téma, takže zákazníka pozdraví? Pozdrav přidá převzetí, jinak by ho s představením dostal dvakrát (#720),
     * a jen před šablonu: text od modelu pozdraví sám (#2033, {@see ClaimMessage}).
     */
    public function greets(): bool;

    /**
     * Kryje zpráva starší zprávy zákazníka, takže po ní nečekají na odpověď (shrnutí po přiřazení
     * místnosti, {@see MessageOrigins::answering()})? Každý původ to musí říct sám (#529).
     */
    public function answersCustomer(): bool;

    /**
     * Je zpráva textem řemeslníka (#1211)? Diktát řemeslníka, který parťák učesal a řemeslník schválil, je jeho
     * zpráva: nese jeho jméno a oznámení AI nemá. Odpověď parťáka zákazníkovi řemeslníkova není.
     */
    public function writtenByTradesman(): bool;
}
