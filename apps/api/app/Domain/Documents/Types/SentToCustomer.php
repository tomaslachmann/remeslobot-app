<?php

namespace App\Domain\Documents\Types;

use App\Domain\Documents\Document;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;

/**
 * Typ dokladu, který se po vystavení posílá zákazníkovi zprávou s odkazem do portálu (faktura #277, dobropis #1447):
 * řekne, kterou šablonou, a její tvrzení složí z vystaveného dokladu. Touž šablonou pošle doklad karta „Vystavit
 * a poslat“ i karta „Poslat znovu?“ (#1512); cesta zprávy se podle typu dokladu nevětví, typ bez tohoto rozhraní se
 * zákazníkovi neposílá.
 */
interface SentToCustomer
{
    /** Jméno šablony zprávy s vystaveným dokladem tohoto typu (modul registru šablon zpráv s odkazem do portálu). */
    public function issuedTemplate(): string;

    /**
     * Tvrzení té šablony z vystaveného dokladu `$document` (částky a čísla z dokladu, ne z karty). Čte ve firmě
     * z kontextu volajícího.
     *
     * @return list<TemplateClaim>
     */
    public function issuedClaims(Document $document): array;

    /**
     * Doklad tohoto typu ve 4. pádě ve větě karty, která ho posílá zákazníkovi (#1512): „fakturu“ v „Poslat zákazníkovi
     * znovu fakturu 2026000001 (Jan Novák) SMS?“. Vlastní kontrakt, nezávislý na větě tisku
     * ({@see DocumentType::printedReference()}), ať změna tisku tiše nezmění kartu.
     */
    public function sentReference(): string;
}
