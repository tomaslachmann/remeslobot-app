<?php

namespace App\Domain\Proposals\Types;

/**
 * Karta, jejíž obsah jsou slova zákazníka (poznámka od zákazníka `customer_note`, #1995): Hlídač je dostane ve složce
 * pod vlastním klíčem, ne jako znění karty, ať nevypadají jako Bářina otázka (#1158). Schopnost má druh návrhu, který
 * ji předá obsahu karty, i obsah sám; kdo ji nemá, slova zákazníka nenese.
 */
interface CarriesCustomerWords
{
    /**
     * Slova zákazníka na kartě s obsahem `$payload`; `null`, když je obsah nenese nebo jsou vymazaná (#907).
     *
     * @param  array<string, mixed>  $payload  uložený obsah
     */
    public function customerWords(array $payload): ?string;
}
