<?php

namespace App\Domain\Proposals\ContactJob;

use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Rooms\RoomMessage;

/** Port pro příjem zpráv (#137): karta „Které zakázky se to týká?“, aniž by příjem znal obsah otázky, který ji nese. */
interface ContactJobQuestion
{
    /**
     * Karta v místnosti zprávy `$message` kontaktní osoby. V místnosti čeká nejvýš jedna, ať přijde zpráv kolik chce.
     *
     * @param  non-empty-list<string>  $jobIds  zakázky, mezi kterými řemeslník vybírá, v pořadí tlačítek
     */
    public function card(RoomMessage $message, array $jobIds): RaiseProposal;

    /**
     * Ptá se už Bára na zprávy čekající v místnosti `$roomId` (i sloučené do ní)? Karta čeká, nebo je zodpovězená a exekutor
     * odpověď ještě neprovedl: ta vyřídí i zprávu, která přišla mezitím.
     */
    public function asked(string $roomId): bool;

    /** Místnost, na jejíž zprávy se ptá návrh `$proposalId`; `null`, když je to jiná karta. */
    public function roomOf(string $proposalId): ?string;
}
