<?php

namespace App\Domain\BusinessRegister;

/**
 * Port registru ekonomických subjektů (CONTEXT: Registr firem). Skutečný je ARES
 * ({@see Drivers\Ares\AresRegister}), v testech fake ({@see Drivers\Fake\FakeBusinessRegister}).
 *
 * Výpadek ani timeout registru nevyhazuje: vrátí {@see LookupStatus::Unavailable}, aby
 * volající mohl nabídnout jinou cestu.
 */
interface BusinessRegister
{
    public function findByIco(Ico $ico): Lookup;

    /**
     * Hledání podle obchodního jména. Dotaz jde do registru beze změny: kód ho nerozkládá ani
     * neupravuje (ADR 0041), co je jméno a co IČO, rozhodne volající.
     *
     * @param  int  $limit  nejvýš tolik shod ve výsledku
     */
    public function searchByName(string $query, int $limit): Lookup;
}
