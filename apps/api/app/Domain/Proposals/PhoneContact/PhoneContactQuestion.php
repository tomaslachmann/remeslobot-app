<?php

namespace App\Domain\Proposals\PhoneContact;

use App\Domain\Proposals\Actions\RaiseProposal;

/** Port pro příjem zpráv (#238): karta „Je to zákazník?“, aniž by příjem znal obsah otázky, který ji nese. */
interface PhoneContactQuestion
{
    /**
     * Karta v rozhovoru člena `$userId`. U jednoho čísla čeká nejvýš jedna, ať z něj přijde zpráv kolik chce (klíč skupiny).
     *
     * @param  string  $phone  číslo v E.164
     * @param  string  $heldId  zadržená zpráva, kvůli které se Bára ptá
     */
    public function card(string $userId, string $phone, string $heldId): RaiseProposal;

    /**
     * Ptá se už Bára na číslo? Karta čeká u aktivního člena, nebo je zodpovězená a exekutor odpověď ještě neprovedl: ta
     * vyřídí i zprávu, která přišla mezitím, takže druhá karta by se ptala zbytečně a pozdější odpověď na ni by škodila.
     */
    public function asked(string $phone): bool;

    /** Stáhne všechny čekající karty čísla: otázka už neplatí (firma ví, čí je, řemeslník odpověděl jinde, výmaz). */
    public function withdraw(string $phone): void;
}
