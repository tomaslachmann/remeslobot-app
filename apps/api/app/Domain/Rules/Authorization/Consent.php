<?php

namespace App\Domain\Rules\Authorization;

/**
 * Kdo a co na úkonu schválil ({@see Act}, ADR 0051). Na původci úkonu nic nemění ({@see Initiator}). Úkon bez souhlasu
 * je úkon, o kterém to odesílatel neřekl; běžné schválení karty členem přidá etapa, která ho začne číst.
 */
enum Consent: string
{
    /**
     * Člen firmy pustil právě tenhle jeden úkon, i když ho jeho vlastní dohoda zakazuje (ADR 0051: jednorázová výjimka;
     * zakladatel 22. 12. 2026: „Tahle jedna zpráva odejde (Doporučeno)“). Dohoda platí dál.
     */
    case MemberException = 'member_exception';

    /**
     * Úkon nepustil člen, ale dohoda („jednej sama“). Takový souhlas platí, jen dokud dohody úkon dovolují: řekne-li
     * řemeslník mezitím výslovně „zeptej se“, úkon, který ještě neproběhl, sám proběhnout nesmí.
     */
    case Agreement = 'agreement';
}
