<?php

namespace App\Domain\Rules\Authorization;

/**
 * Kdo úkon zahájil ({@see Act}, ADR 0051). Schválení ho nemění: kdo a co schválil, nese {@see Consent}. Člena firmy
 * a systém přidá etapa, která je začne číst.
 */
enum Initiator: string
{
    /** Bára sama: z myšlení, kartou, kterou založila, nebo úkon, o kterém brána rozhoduje, jestli ho smí provést bez ptaní. */
    case Assistant = 'assistant';

    /** Zákazník napsal nebo volal a úkon je odpověď jemu. */
    case Customer = 'customer';
}
