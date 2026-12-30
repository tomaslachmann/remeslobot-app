<?php

namespace App\Domain\Proposals\ContactJob;

use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Rooms\RoomMessage;

/** Port pro příjem zpráv (#137): karta „Které zakázky se to týká?“, aniž by příjem znal obsah otázky, který ji nese. */
interface ContactJobQuestion
{
    /**
     * Karta v místnosti zprávy `$message` kontaktní osoby. Na tutéž zprávu vznikne jen jednou, i když se od první žádosti
     * změnily zakázky.
     *
     * @param  non-empty-list<string>  $jobIds  zakázky, mezi kterými řemeslník vybírá, v pořadí tlačítek
     */
    public function card(RoomMessage $message, array $jobIds): RaiseProposal;

    /** Místnost, na jejíž zprávy se ptá návrh `$proposalId`; `null`, když je to jiná karta. */
    public function roomOf(string $proposalId): ?string;
}
