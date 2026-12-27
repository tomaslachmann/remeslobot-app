<?php

namespace App\Domain\Actions;

/**
 * Akce, jejíž vstup v záznamu příkazu nese osobní údaje člověka (#1570, ADR 0040): jméno, kontakt, adresu nebo volný
 * text o něm. Akce sama říká, která pole to jsou; při výmazu člověka je krok výmazu její domény vyprázdní přes
 * {@see InvocationInput::redact()} a zbytek vstupu (ID, stavy, verze) zůstane jako auditní stopa. Na rozdíl od
 * {@see ForgettableInput} se nevyprazdňuje celý vstup. Akce, jejíž důvod odmítnutí takový text cituje, má navíc značku
 * {@see PersonalReason}; žádný test to nepozná, hlídá to review. Nositele schvaluje review: seznam hlídá `ForgettableInputTest`.
 */
interface PersonalInput extends Action
{
    /**
     * Veřejné vlastnosti akce (klíče vstupu nejvyšší úrovně), které nesou osobní údaje.
     *
     * @return non-empty-list<string>
     */
    public static function personalInput(): array;
}
