<?php

namespace App\Domain\Rules\Authorization;

/** Kdo úkon zahájil ({@see Act}, ADR 0051). Člena firmy a systém přidá etapa, která je začne číst. */
enum ActInitiator
{
    /** Bára sama: z myšlení, nebo úkon, o kterém brána rozhoduje, jestli ho smí provést bez ptaní. */
    case Assistant;

    /** Zákazník napsal nebo volal a úkon je odpověď jemu. */
    case Customer;
}
