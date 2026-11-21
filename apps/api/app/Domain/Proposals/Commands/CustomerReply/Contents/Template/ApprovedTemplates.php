<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents\Template;

/**
 * Port: šablona schválené odpovědi zákazníkovi ověřená znovu při schválení (#227). Řemeslník schválil zprávu ze
 * šablony s tvrzeními (třeba „ozvu se do …“ k termínu, který čeká na něj); než odejde, musí tvrzení pořád platit a
 * šablona z aktuálních hodnot musí vyjít přesně jako text, který na kartě viděl. Implementuje ho modul Assistant
 * (katalog šablon myšlení a ověření tvrzení jsou jeho), ať Proposals nezávisí na tazích.
 */
interface ApprovedTemplates
{
    /**
     * Proč odpověď `$reply` (`text`, `template`, `ids`) z karty `$proposalId` neodejde, nebo `null`.
     *
     * @param  array<string, mixed>  $reply
     */
    public function refusal(string $companyId, string $proposalId, array $reply): ?string;
}
