<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Jobs\Actions\OpenEnquiry;

/**
 * Nástroj, který v tahu zakládá poptávku akcí {@see OpenEnquiry}: nová poptávka (#445), podržení
 * termínu (#345 G5) a uložení adresy bez zakázky (#866). Pod jakým klíčem idempotence, říká nástroj
 * sám; podle něj se po vrácení přiřazení dohledá poptávka založená ve smíšeném tahu (#738).
 *
 * Rozhraní řídí i připomínku zápisu poptávky (#1197, ADR 0041): když takový nástroj v tahu uspěje a tah zápis
 * ještě nemá, výsledek připomene zápis přepsat (`ToolCalls::tally()`). Platí to i pro termín a adresu u zakázky,
 * která už existuje; nástroj u poptávky bez tohoto rozhraní by připomínku nespustil.
 */
interface OpensEnquiry extends TurnTool
{
    /** Klíč idempotence akce {@see OpenEnquiry}, kterou volání s klíčem `$callKey` zakládá poptávku. */
    public function enquiryKey(string $callKey): string;
}
