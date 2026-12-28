<?php

namespace App\Domain\Rules\Authorization;

/**
 * Kdo a co na úkonu schválil ({@see Act}, ADR 0051). Na původci úkonu nic nemění ({@see Initiator}). Další druhy
 * souhlasu (běžné schválení karty členem, schválení dohodou) přidá etapa, která je začne číst.
 */
enum Consent: string
{
    /**
     * Člen firmy pustil právě tenhle jeden úkon, i když ho jeho vlastní dohoda zakazuje (ADR 0051: jednorázová výjimka;
     * zakladatel 22. 12. 2026: „Tahle jedna zpráva odejde (Doporučeno)“). Dohoda platí dál.
     */
    case MemberException = 'member_exception';
}
