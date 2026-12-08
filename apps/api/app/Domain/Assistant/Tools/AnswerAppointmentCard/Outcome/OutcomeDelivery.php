<?php

namespace App\Domain\Assistant\Tools\AnswerAppointmentCard\Outcome;

/**
 * Jak dopadlo čekání na výsledek karty po odpovědi větou ({@see CardOutcomeWait}, #1821): co z toho nástroj řekne modelu.
 */
enum OutcomeDelivery
{
    /** Výsledek je v rozhovoru jako vstup tahu: běžící tah si ho vezme hned po tomhle kole nástrojů. */
    case Reported;

    /** Do stropu se nedočkal, nebo firma má odložené zpracování: výsledek spustí další tah, až přijde. */
    case Pending;

    /** Výsledek té karty do rozhovoru jako vstup tahu nepřijde (karta bez místa výsledku u něj): nečeká se. */
    case Unreported;
}
