<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Types\DecisionCardType;

/**
 * Port: denní strop karet, které řemeslníkovi založí myšlení parťáka (#248, zakladatel 18. 11. 2026: „Denní strop
 * karet, např. 5 (Recommended)“; zbytek jde do večerní porady). Hlídá se tam, kde karta vzniká ({@see RaiseProposal}),
 * ať ho chytí každá cesta z tahu (otázka, schválení po bráně, karta z nástroje), ne výčet nástrojů. Co je karta, řekne
 * druh návrhu ({@see DecisionCardType}); jestli je tah myslící, ví jen modul Assistant, který port implementuje.
 * Karty, které zakládá kód bez tahu (odchozí zprávy a termíny: „Poslat i tak“, „Poslat znovu?“, víkendové připomínky, otázky z termínů), do stropu nepatří, aby je strop potichu nezahodil (rozhodnutí orchestrátora 22. 11. 2026).
 */
interface TurnCardCap
{
    /** Kód odmítnutí karty nad stropem. */
    public const string CODE = 'daily_card_cap';

    /**
     * V transakci založení karty z tahu `$turnId`: když je to myslící tah a dnešní strop karet firmy je plný, odmítne
     * ji. Pod zámkem firmy, takže dva souběžné tahy na hranici strop nepřetáhnou.
     *
     * @throws Rejection s kódem {@see self::CODE}; text je pro model tahu
     */
    public function admit(string $turnId, ActionContext $context): void;

    /** Po odmítnutí stropem: věc z tahu `$turnId` dostane večerní porada (vlastní akce, odmítnutí nic nezapíše). */
    public function overflow(Actor $actor, string $turnId): void;
}
