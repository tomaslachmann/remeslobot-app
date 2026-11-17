<?php

namespace App\Domain\Company\SpendingCaps;

use App\Domain\Company\Persona\AssistantPersona;
use App\Support\Registry\Named;
use App\Support\Time\LocalDate;

/**
 * Hranice útraty firmy za kalendářní měsíc (CONTEXT: Strop útraty, návrh §1.6, #1120): 80 %
 * tvrdého stropu, měkký a tvrdý strop. Modul v registru {@see SpendThresholds}; hlídání útraty se
 * podle hranice nevětví. Nová hranice = nový modul a registrace.
 */
interface SpendThreshold extends Named
{
    /** Od kolika haléřů útraty za měsíc hranice platí, včetně (rozhodnutí zakladatele k #1129). */
    public function hellers(): int;

    /**
     * Co udělá systém, když útrata firmy `$hellers` v měsíci `$month` hranici dosáhla. Volá se po
     * každém placeném volání modelu, dokud hranice platí, mimo kontext firmy: musí být idempotentní.
     *
     * @return bool jestli firmě patří oznámení hranice
     */
    public function reached(string $companyId, LocalDate $month, int $hellers): bool;

    /** Jedna věta Báry do rozhovoru člena firmy, nejvýš jednou za měsíc a hranici. */
    public function notice(AssistantPersona $persona): string;
}
