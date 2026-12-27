<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents\Template;

use Carbon\CarbonImmutable;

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

    /**
     * Klíč a platnost zprávy z odpovědi `$reply` schválené karty `$proposalId` pod klíčem příkazu `$key`, stejně jako
     * při provedení: klíč nese záznam, podle kterého zprávu zastaví přeověření (ID termínu), platnost je lhůta šablony.
     * Volá se až po {@see refusal()} bez důvodu.
     *
     * @param  array<string, mixed>  $reply
     * @return array{key: string, valid_until: CarbonImmutable|null}
     */
    public function delivery(string $companyId, string $proposalId, string $key, array $reply): array;

    /**
     * Zakázka záznamu, o kterém šablona odpovědi `$reply` mluví, nebo `null` (#137). Čte ve firmě volajícího.
     *
     * @param  array<string, mixed>  $reply
     */
    public function jobId(array $reply): ?string;
}
