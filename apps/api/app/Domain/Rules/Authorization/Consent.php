<?php

namespace App\Domain\Rules\Authorization;

/**
 * Kdo a co na úkonu schválil ({@see Act}, ADR 0051). Na původci úkonu nic nemění ({@see Initiator}). Říká ho ten, kdo
 * úkon zakládá; úkon bez souhlasu je úkon, který nepustil nikdo (kód ho dělá jako následek události).
 */
enum Consent: string
{
    /**
     * Člen firmy úkon schválil nebo o něj sám řekl (karta, jeho pokyn, jeho vlastní zpráva). Dotaz „zeptej se“ je tím
     * zodpovězený; zákaz z dohody ho drží dál.
     */
    case Member = 'member';

    /**
     * Člen firmy pustil právě tenhle jeden úkon, i když ho jeho vlastní dohoda zakazuje (ADR 0051: jednorázová výjimka;
     * zakladatel 22. 12. 2026: „Tahle jedna zpráva odejde (Doporučeno)“). Dohoda platí dál.
     */
    case MemberException = 'member_exception';

    /**
     * Úkon nepustil člen, ale dohoda („jednej sama“). Takový souhlas platí, jen dokud dohody úkon dovolují: řekne-li
     * řemeslník mezitím „zeptej se“ nebo dohodu zruší, úkon, který ještě neproběhl, sám proběhnout nesmí.
     */
    case Agreement = 'agreement';

    /** Stačí tenhle souhlas k úkonu, o kterém dohody teď rozhodly `$execution`? */
    public function covers(Execution $execution): bool
    {
        return match ($this) {
            self::MemberException => true,
            self::Member => $execution !== Execution::Deny,
            self::Agreement => $execution === Execution::Allow,
        };
    }
}
